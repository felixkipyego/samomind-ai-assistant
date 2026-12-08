"""Check the plugin's examples against Samomind's own models and signing code, and print one
line per message: direction, message, model, PASS or FAIL with the reason. Exit code 1 if any
line fails.

Run it where Samomind's backend code and pydantic are installed (the backend image, or a
throwaway venv), with Samomind's backend on the path:

    docker run --rm -v "$SAMOMIND/backend:/work/backend:ro" -v "$PWD:/contract:ro" \
        -v "$PLUGIN:/plugin:ro" -w /work/backend widgetplatform-backend:dev \
        python /contract/validate.py --examples /contract/examples --plugin /plugin

No network, no database, no real key. See README.md.
"""
import argparse
import hashlib
import hmac
import json
import pathlib
import re
import sys
import typing

from pydantic import ValidationError

from app.features.woo_order_status import signing, texts
from app.features.woo_order_status import schemas as orders
from app.features.catalog_search import live_check
from app.features.catalog_search.connectors import wordpress as live_signing
from app.ingest import details as ingest_details
from app.ingest import push
from app.ingest import push_schemas as ingest
from app.install.schemas import PluginConnectRequest

SHOP_MODELS = {
    "PingResponse": orders.PingResponse,
    "StartResponse": orders.StartResponse,
    "VerifyResponse": orders.VerifyResponse,
    "RedeemResponse": orders.RedeemResponse,
    "LookupResponse": orders.LookupResponse,
    "ListResponse": orders.ListResponse,
    "InvalidSignatureBody": orders.InvalidSignatureBody,
    "AccountProof": orders.AccountProof,
}
REQUEST_MODELS = {
    "PingRequest": orders.PingRequest,
    "StartRequest": orders.StartRequest,
    "VerifyRequest": orders.VerifyRequest,
    "RedeemRequest": orders.RedeemRequest,
    "RedeemRequestV2": orders.RedeemRequestV2,
    "LookupRequest": orders.LookupRequest,
    "StartRequestV2": orders.StartRequestV2,
    "VerifyRequestV2": orders.VerifyRequestV2,
    "ListRequest": orders.ListRequest,
    "EndRequest": orders.EndRequest,
}
INGEST_MODELS = {
    "/api/v1/plugin/connect": ("PluginConnectRequest", PluginConnectRequest),
    "/api/v1/ingest/connect": ("PushConnectRequest", ingest.PushConnectRequest),
    "/api/v1/ingest/checkin": ("PushCheckinRequest", ingest.PushCheckinRequest),
    "/api/v1/ingest/documents": ("PushDocumentsRequest", ingest.PushDocumentsRequest),
    "/api/v1/ingest/documents/delete": ("PushDeleteRequest", ingest.PushDeleteRequest),
    "/api/v1/ingest/sync": ("PushSyncRequest", ingest.PushSyncRequest),
    "/api/v1/ingest/reconcile": ("PushReconcileRequest", ingest.PushReconcileRequest),
    "/api/v1/ingest/disconnect": ("PushDisconnectRequest", ingest.PushDisconnectRequest),
}

rows = []
CART_EXAMPLES = {}


def record(direction, message, model, problems, pending=None):
    """PASS, FAIL, or PENDING: fine as far as it can be checked, but Samomind's backend has no
    model for it yet (the catalog models come with Phase B of F-45)."""
    if problems:
        rows.append((direction, message, model, "FAIL", "; ".join(problems)))
    elif pending:
        rows.append((direction, message, model, "PENDING", pending))
    else:
        rows.append((direction, message, model, "PASS", ""))


def reason_of(error: ValidationError) -> str:
    first = error.errors()[0]
    where = ".".join(str(p) for p in first["loc"])
    return f"{where or 'body'}: {first['msg']} ({first['type']})"


def check_shop_answer(example):
    problems = []
    name, model_name = example["message"], example["model"]
    raw = example["body_raw"].encode()
    status = example["status"]

    if model_name:
        try:
            SHOP_MODELS[model_name].model_validate_json(raw)
        except ValidationError as error:
            problems.append(reason_of(error))
    elif status in (403, 429):
        try:
            code = json.loads(raw).get("code")
        except ValueError:
            code = None
        if code not in ("not_enabled", "rate_limited"):
            problems.append(f"403/429 body code is {code!r}, Samomind knows not_enabled and rate_limited")
    elif status == 400:
        # Samomind makes no use of a 400 body: it is a "bad_response" to its client. A valid
        # request never gets one, so this only shows the plugin's reply to a malformed call.
        pass

    if model_name == "InvalidSignatureBody":
        if example["signature"] is not None:
            problems.append("a failed-signature answer must not be signed")
    elif model_name != "AccountProof" and status != 400:
        ok = signing.response_is_valid(
            example["secret"], example["nonce"], status, raw, example["signature"]
        )
        if not ok:
            problems.append("response signature does not verify (nonce, status, body bytes)")

    if model_name == "StartResponse" and status != 202:
        problems.append(f"start answered {status}, Samomind accepts 200 or 202 and the design says 202")
    record("shop to Samomind", name, model_name or f"(status {status} body)", problems)


def check_proof(example):
    problems = []
    proof = json.loads(example["body_raw"])
    try:
        orders.AccountProof.model_validate(proof)
    except ValidationError as error:
        problems.append(reason_of(error))
    else:
        if not signing.proof_is_valid(example["secret"], proof["challenge"], proof["exp"], proof["sig"]):
            problems.append("sig is not HMAC-SHA256(secret, 'samomind-orders-v1-proof\\n1\\n<challenge>\\n<exp>')")
    record("shop to widget to Samomind", example["message"], "AccountProof", problems)


def check_plugin_request(example):
    problems = []
    path = example["path"]
    model_name, model = INGEST_MODELS[path]
    raw = example["body_raw"].encode()
    pending = None
    try:
        model.model_validate_json(raw)
    except ValidationError as error:
        if "-cart-" in example["message"] and only_cart_is_unknown(error):
            pending = "Samomind's backend has no capabilities.cart yet; it was checked against the contract's examples"
        elif "catalog" in example["message"] and only_catalog_is_unknown(error):
            pending = "Samomind's backend has no catalog fields yet; the catalog parts were checked against the contract"
        else:
            problems.append(reason_of(error))
    if "catalog" in example["message"]:
        problems += check_catalog_request(example, json.loads(raw), None)
    problems += check_details_request(example, json.loads(raw))
    if "-cart-" in example["message"]:
        problems += check_cart_request(example, json.loads(raw), CART_EXAMPLES)

    if path != "/api/v1/plugin/connect":
        headers = {k: v for k, v in example["headers"].items()}
        expected = push.sign(
            example["secret"],
            headers.get(push.HEADER_TIMESTAMP, ""),
            headers.get(push.HEADER_KEY_ID, ""),
            headers.get(push.HEADER_IDEMPOTENCY_KEY, ""),
            "POST",
            path,
            raw,
        )
        if headers.get(push.HEADER_SIGNATURE) != expected:
            problems.append("signature does not verify with Samomind's own signing function")
        if headers.get(push.HEADER_API_VERSION) not in push.SUPPORTED_API_VERSIONS:
            problems.append(f"API version header {headers.get(push.HEADER_API_VERSION)!r} is not supported")
        if not re.fullmatch(r"[\x21-\x7e]{8,128}", headers.get(push.HEADER_IDEMPOTENCY_KEY, "")):
            problems.append("Idempotency-Key is not 8 to 128 visible ASCII characters")
        if not re.fullmatch(r"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}", headers.get(push.HEADER_KEY_ID, "")):
            problems.append("key id is not a UUID")
    else:
        body = json.loads(raw)
        if not re.fullmatch(r"smc_[A-Z2-7]{32}", body.get("code", "")):
            problems.append("code is not smc_ and 32 base32 characters")
        if len(raw) > 4096:
            problems.append("body is over 4 KB")
    record("plugin to Samomind", example["message"], model_name, problems, pending)


# ---- the catalog (docs/CATALOG_CONTRACT.md), checked against the contract text ------------------
# Samomind's backend has no catalog models until Phase B of F-45 lands. Until then the catalog
# parts are checked here, from the contract, and the backend's own models are used as far as they
# go: a body that fails only because the backend does not know the catalog fields yet is PENDING.

CATALOG_PRICE = re.compile(r"^[0-9]+(\.[0-9]+)?$")


def catalog_derive_key(ingest_secret: str) -> bytes:
    return hmac.new(ingest_secret.encode(), b"samomind-catalog-live-v1", hashlib.sha256).digest()


def catalog_key_id(key: bytes) -> str:
    return "smck_" + hashlib.sha256(key).hexdigest()[:12]


def check_breaks(breaks, where):
    problems = []
    if breaks is None:
        return problems
    if set(breaks) != {"method", "bands"} or breaks["method"] not in ("whole_order", "per_band"):
        return [f"{where}: breaks needs method whole_order or per_band, and bands"]
    bands = breaks["bands"]
    if not 1 <= len(bands) <= 12:
        problems.append(f"{where}: {len(bands)} bands, the limit is 12")
    expected = 1
    for index, band in enumerate(bands):
        if set(band) != {"from", "to", "unit_price"}:
            problems.append(f"{where}: a band needs from, to and unit_price")
            break
        if band["from"] != expected:
            problems.append(f"{where}: band {index} starts at {band['from']}, expected {expected}")
        if not CATALOG_PRICE.match(band["unit_price"]):
            problems.append(f"{where}: unit_price {band['unit_price']!r} is not a decimal string")
        last = index == len(bands) - 1
        if last != (band["to"] is None):
            problems.append(f"{where}: only the last band has to: null")
        expected = (band["to"] or 0) + 1
    return problems


def check_qty_rules(rules, where):
    if rules is None:
        return []
    ok = (
        set(rules) == {"min", "max", "step"}
        and isinstance(rules["min"], int) and rules["min"] >= 1
        and isinstance(rules["step"], int) and rules["step"] >= 1
        and (rules["max"] is None or (isinstance(rules["max"], int) and rules["max"] >= rules["min"]))
    )
    return [] if ok else [f"{where}: qty_rules {rules!r} is not min, max (or null), step"]


def check_money(value, where):
    return [] if value is None or CATALOG_PRICE.match(value) else [f"{where}: {value!r} is not a decimal string"]


def check_catalog_part(part, title):
    problems = []
    keys = (
        "v type price regular_price sale_price price_on_request availability brand category_path tags sku gtin "
        "position image_url attributes options variants qty_rules breaks pricing_plugin variants_truncated"
    ).split()
    missing = [k for k in keys if k not in part and k != "qty_rules"]
    extra = [k for k in part if k not in keys and k != "category_paths"]
    if missing or extra:
        problems.append(f"{title}: missing {missing}, unknown {extra}")
    if part.get("v") != 1:
        problems.append(f"{title}: v must be 1")
    if part.get("type") not in ("simple", "variable", "grouped", "external"):
        problems.append(f"{title}: type {part.get('type')!r}")
    if part.get("availability") not in ("in_stock", "out_of_stock", "backorder"):
        problems.append(f"{title}: availability {part.get('availability')!r}")
    if part.get("pricing_plugin") not in ("tiered_pricing_table", "wpc_price_by_quantity", "none", "other"):
        problems.append(f"{title}: pricing_plugin {part.get('pricing_plugin')!r}")
    for field in ("price", "regular_price", "sale_price"):
        problems += check_money(part.get(field), f"{title}.{field}")
    if part.get("price") is None and part.get("type") != "grouped" and not part.get("price_on_request"):
        problems.append(f"{title}: no price needs price_on_request")
    if part.get("type") == "grouped" and (part.get("price") is not None or part.get("variants")):
        problems.append(f"{title}: a group has no price and no variants")
    if part.get("image_url") is not None and not part["image_url"].startswith("https://"):
        problems.append(f"{title}: image_url must be https")
    if part.get("gtin") is not None and not re.fullmatch(r"[0-9-]+", part["gtin"]):
        problems.append(f"{title}: gtin is digits and dashes only")
    attributes = part.get("attributes", [])
    if len(attributes) > 30 or any(len(a["values"]) > 20 or any(len(v) > 80 for v in a["values"]) for a in attributes):
        problems.append(f"{title}: attributes are over 30 x 20 x 80")
    variants = part.get("variants", [])
    if len(variants) > 100:
        problems.append(f"{title}: {len(variants)} variants, the limit is 100")
    option_names = [o["name"] for o in part.get("options", [])]
    for variant in variants:
        if list(variant["options"]) != option_names:
            problems.append(f"{title}: variant {variant['id']} needs exactly one value per option name")
        if not variant["url"].startswith("https://"):
            problems.append(f"{title}: variant url must be https")
        for field in ("price", "regular_price", "sale_price"):
            problems += check_money(variant.get(field), f"{title}.variants.{field}")
        problems += check_qty_rules(variant.get("qty_rules"), f"{title}.variants.qty_rules")
        problems += check_breaks(variant.get("breaks"), f"{title}.variants.breaks")
    problems += check_qty_rules(part.get("qty_rules"), f"{title}.qty_rules")
    problems += check_breaks(part.get("breaks"), f"{title}.breaks")
    if len(json.dumps(part).encode()) > 256 * 1024:
        problems.append(f"{title}: the catalog object is over 256 KB")
    if "stock" in json.dumps(part).lower().replace("in_stock", "").replace("out_of_stock", ""):
        problems.append(f"{title}: a field named for stock; the contract sends no stock quantities")
    return problems


def check_catalog_shop(shop, where):
    problems = []
    if set(shop) - {"currency", "price_format", "tax_display", "search_url_template"} or {"currency", "price_format", "tax_display"} - set(shop):
        problems.append(f"{where}: catalog_shop keys are {sorted(shop)}")
        return problems
    fmt = shop["price_format"]
    if set(fmt) != {"decimals", "decimal_sep", "thousand_sep", "symbol", "symbol_pos"}:
        problems.append(f"{where}: price_format keys are {sorted(fmt)}")
    elif fmt["symbol_pos"] not in ("left", "right", "left_space", "right_space"):
        problems.append(f"{where}: symbol_pos {fmt['symbol_pos']!r}")
    if shop["tax_display"] not in ("incl", "excl", "unknown"):
        problems.append(f"{where}: tax_display {shop['tax_display']!r}")
    template = shop.get("search_url_template")
    if template is not None and not (template.startswith("https://") and template.count("{q}") == 1):
        problems.append(f"{where}: search_url_template must be https with {{q}} exactly once")
    return problems


def check_catalog_request(example, body, model_error):
    """Catalog fields of a request the plugin sent."""
    problems = []
    path = example["path"]
    name = example["message"]
    if "catalog_shop" in body:
        problems += check_catalog_shop(body["catalog_shop"], name)
    capabilities = body.get("capabilities", {}).get("catalog")
    if capabilities is not None and capabilities.get("api") != 1:
        problems.append(f"{name}: capabilities.catalog.api must be 1")
    if capabilities is not None and set(capabilities) != {"api", "live_check", "pricing_plugin", "resend_done"}:
        problems.append(f"{name}: capabilities.catalog keys are {sorted(capabilities)}")
    for document in body.get("documents", []):
        if "catalog" in document:
            if document["kind"] != "product":
                problems.append(f"{name}: a catalog part on a {document['kind']}")
            problems += check_catalog_part(document["catalog"], f"{name} {document['title']}")
    if path.endswith("/documents") and any("catalog" in d for d in body.get("documents", [])) and "catalog_shop" not in body:
        problems.append(f"{name}: catalog parts need catalog_shop in the same request")
    return problems


def only_catalog_is_unknown(error: ValidationError) -> bool:
    """The backend refuses the body only because it has no catalog fields yet."""
    return all(
        e["type"] == "extra_forbidden" and any(str(p).startswith("catalog") for p in e["loc"])
        for e in error.errors()
    )


def check_catalog_answer(example):
    problems = []
    name = example["message"]
    status = example["status"]
    body = json.loads(example["body_raw"])
    if status == 401:
        if example["signature"] is not None or sorted(body) != ["code", "server_time"] or body["code"] != "invalid_signature":
            problems.append("a refused request is answered 401 with code and server_time, unsigned, as the order endpoints do")
    else:
        key = catalog_derive_key(example["secret"])
        message = f"samomind-catalog-v1-response\n{example['nonce']}\n{status}\n{example['body_raw']}".encode()
        expected = "v1=" + hmac.new(key, message, hashlib.sha256).hexdigest()
        if example["signature"] != expected:
            problems.append("response signature does not verify (derived key, label, nonce, status, body bytes)")
        if sorted(body) != ["items", "server_time"] or not isinstance(body["server_time"], int):
            problems.append("the body is items and server_time")
        for item in body.get("items", []):
            if not item.get("found") or not item.get("visible"):
                if item != {"id": item["id"], "found": False, "visible": False}:
                    problems.append(f"a gone or hidden item is id, found false, visible false: {item}")
                continue
            keys = {"id", "found", "visible", "price", "regular_price", "sale_price", "availability", "qty_rules", "breaks", "variants"}
            if set(item) - keys or {"id", "found", "visible", "price", "availability", "breaks", "variants"} - set(item):
                problems.append(f"item keys are {sorted(item)}")
            for field in ("price", "regular_price", "sale_price"):
                problems += check_money(item.get(field), f"item.{field}")
            problems += check_qty_rules(item.get("qty_rules"), "item.qty_rules")
            problems += check_breaks(item.get("breaks"), "item.breaks")
            for variant in item.get("variants", []):
                if set(variant) != {"id", "price", "regular_price", "sale_price", "availability", "breaks"}:
                    problems.append(f"variant keys are {sorted(variant)}")
                problems += check_breaks(variant.get("breaks"), "variant.breaks")
    if status != 401:
        # Samomind's own checks: the response model and the response signature.
        try:
            live_check.LiveResponse.model_validate(body)
        except ValidationError as error:
            problems.append("LiveResponse refuses it: " + reason_of(error))
        key = live_signing.derive_key(example["secret"])
        if not live_signing.response_is_valid(key, example["nonce"], status, example["body_raw"].encode(), example["signature"]):
            problems.append("Samomind's response_is_valid() refuses the signature")
    record("shop to Samomind", name, "LiveResponse and response_is_valid", problems)


def check_catalog_live_request(example):
    problems = []
    key = catalog_derive_key(example["secret"])
    key_id = catalog_key_id(key)
    if example["key_id"] != key_id:
        problems.append("key id is not smck_ and the first 12 hex characters of SHA-256(key)")
    message = (
        f"samomind-catalog-v1\n{example['timestamp']}\n{example['key_id']}\n{example['nonce']}"
        f"\nPOST {example['path']}\n{example['body_raw']}"
    ).encode()
    expected = "v1=" + hmac.new(key, message, hashlib.sha256).hexdigest()
    if example["headers"]["X-SamoMind-Catalog-Signature"] != expected:
        problems.append("signature does not follow the contract message")
    body = json.loads(example["body_raw"])
    if sorted(body) != ["ids", "request_id"] or len(body["ids"]) > 10 or not all(isinstance(i, str) for i in body["ids"]):
        problems.append("body is request_id and at most 10 ids as strings")
    # Samomind's own functions: the key, its id and the request signature.
    own_key = live_signing.derive_key(example["secret"])
    if example["key_id"] != live_signing.key_id_of(own_key):
        problems.append("Samomind's key_id_of() gives another key id")
    own = live_signing.sign_request(own_key, example["timestamp"], example["key_id"], example["nonce"], example["path"], example["body_raw"].encode())
    if example["headers"]["X-SamoMind-Catalog-Signature"] != own:
        problems.append("Samomind's sign_request() gives another signature")
    for header in (live_signing.HEADER_KEY_ID, live_signing.HEADER_TIMESTAMP, live_signing.HEADER_NONCE, live_signing.HEADER_SIGNATURE, live_signing.HEADER_VERSION):
        if header not in example["headers"]:
            problems.append("missing header " + header)
    record("Samomind to shop", example["message"], "sign_request and key_id_of", problems)


def check_catalog_static(plugin: pathlib.Path):
    """The plugin's catalog constants against the contract."""
    catalog = (plugin / "core/includes/classes/class-samomind-catalog.php").read_text()
    rest = (plugin / "core/includes/classes/class-samomind-catalog-rest.php").read_text()
    problems = []
    pricing = re.search(r"PRICING_PLUGINS\s*=\s*array\(([^)]*)\)", catalog)
    values = sorted(re.findall(r"'([a-z_]+)'", pricing.group(1))) if pricing else []
    if values != ["none", "other", "tiered_pricing_table", "wpc_price_by_quantity"]:
        problems.append(f"pricing_plugin values are {values}")
    for label in ("samomind-catalog-v1", "samomind-catalog-v1-response", "samomind-catalog-live-v1"):
        if f"'{label}'" not in rest:
            problems.append(f"label {label} is not in the plugin")
    if not re.search(r"WINDOW\s*=\s*120", rest) or not re.search(r"NONCE_TTL\s*=\s*300", rest) or not re.search(r"MAX_IDS\s*=\s*10", rest):
        problems.append("window 120, nonce 300 or ten ids are not as the contract says")
    record("plugin to Samomind", "catalog constants (labels, window, nonce, ids, pricing_plugin)", "contract 5.2 and 5.7", problems)


# ---- details v1 (docs/CATALOG_CONTRACT.md, SamoMind PUSH_INGESTION_DESIGN.md 5.8) -----------------
# SamoMind's own checker (app/ingest/details.py) runs on every details and tabs the plugin sends, and
# on the valid and invalid examples of the design. A drop is a mismatch: the plugin must never send
# what SamoMind would drop.


def screen_document(document):
    """The drop reasons SamoMind's checker finds in one pushed document."""
    result = ingest_details.screen(
        document.get("details"),
        document.get("tabs"),
        text_chars=len(document.get("text", "")),
        max_text_chars=200_000,
    )
    dropped = dict(result.dropped)
    catalog = document.get("catalog")
    if isinstance(catalog, dict) and "category_paths" in catalog:
        from collections import Counter

        counter = Counter()
        cleaned = ingest_details.clean_catalog_part(catalog, counter)
        dropped.update(dict(counter))
        if cleaned.get("category_paths") != catalog["category_paths"]:
            dropped["category_paths_changed"] = 1
    return result, dropped


def check_details_request(example, body):
    problems = []
    name = example["message"]
    path = example["path"]
    carries = False
    for document in body.get("documents", []):
        details = document.get("details")
        tabs = document.get("tabs")
        paths = (document.get("catalog") or {}).get("category_paths")
        if details is None and tabs is None and paths is None:
            continue
        carries = True
        result, dropped = screen_document(document)
        if dropped:
            problems.append(f"{document['title']}: SamoMind would drop {dropped}")
        if details is not None and len(result.details) != len(details):
            problems.append(f"{document['title']}: {len(details)} details sent, {len(result.details)} kept")
        if tabs is not None and len(result.tabs) != len(tabs):
            problems.append(f"{document['title']}: {len(tabs)} tabs sent, {len(result.tabs)} kept")
        if document.get("kind") != "product" and any(d["use"] != "text" for d in details or []):
            problems.append(f"{document['title']}: a detail on a {document['kind']} is not use text")
        if "category_paths" in (document.get("catalog") or {}) and "category_path" not in document["catalog"]:
            problems.append(f"{document['title']}: category_path must stay beside category_paths")
    if not name.startswith("plugin-catalog-details") and carries:
        problems.append(f"{name}: details, tabs or category paths on a request recorded without the handshake")
    if name.startswith("plugin-catalog-details-sync-ingest-documents") and not carries:
        problems.append(f"{name}: expected details, tabs and category paths")
    if path.endswith("/checkin") or path.endswith("/connect"):
        if "accepts" in body or "details" in body:
            problems.append(f"{name}: a request must not carry accepts, the response does")
    return problems


def check_details_examples(file: pathlib.Path):
    data = json.loads(file.read_text(encoding="utf-8"))
    problems = []
    for index, body in enumerate(data["valid"]):
        result, dropped = screen_document(body)
        if dropped:
            problems.append(f"valid example {index + 1}: dropped {dropped}")
        if len(result.details) != len(body.get("details", [])) or len(result.tabs) != len(body.get("tabs", [])):
            problems.append(f"valid example {index + 1}: not everything was kept")
    record("plugin to Samomind", "details v1: SamoMind's valid examples", "app.ingest.details.screen", problems)
    problems = []
    for index, case in enumerate(data["invalid"]):
        _, dropped = screen_document(case["body"])
        if sorted(dropped) != sorted(case["reasons"]):
            problems.append(f"invalid example {index + 1}: reasons are {sorted(dropped)}, SamoMind documents {sorted(case['reasons'])}")
    record("plugin to Samomind", "details v1: SamoMind's invalid examples", "app.ingest.details.screen", problems)


def check_details_static(plugin: pathlib.Path):
    """The plugin's limits and handshake word against SamoMind's module."""
    rules = (plugin / "core/includes/classes/class-samomind-details-rules.php").read_text()
    details = (plugin / "core/includes/classes/class-samomind-details.php").read_text()
    problems = []

    def const(name):
        match = re.search(rf"const {name}\s*=\s*(\d+);", rules)
        return int(match.group(1)) if match else None

    pairs = {
        "MAX_DETAILS": ingest_details.MAX_DETAILS,
        "MAX_NAME": ingest_details.MAX_DETAIL_NAME,
        "MAX_KEY": ingest_details.MAX_DETAIL_KEY,
        "MAX_VALUES": ingest_details.MAX_DETAIL_VALUES,
        "MAX_VALUE": ingest_details.MAX_DETAIL_VALUE,
        "MAX_SECTION": ingest_details.MAX_DETAIL_SECTION,
        "MAX_TABS": ingest_details.MAX_TABS,
        "MAX_TAB_TITLE": ingest_details.MAX_TAB_TITLE,
        "MAX_TAB_TEXT": ingest_details.MAX_TAB_TEXT,
        "MAX_PATHS": ingest_details.MAX_CATEGORY_PATHS,
        "MAX_PATH_NAMES": ingest_details.MAX_PATH_NAMES,
        "MAX_PATH_NAME": ingest_details.MAX_CATEGORY_NAME,
    }
    for name, expected in pairs.items():
        if const(name) != expected:
            problems.append(f"{name} is {const(name)}, SamoMind's limit is {expected}")
    word = re.search(r"const ACCEPTS = '([a-z0-9_]+)';", details)
    # SamoMind's accepts list holds one word per feature (details_v1, cart_v1): each word the plugin reads must be in it.
    cart = (plugin / "core/includes/classes/class-samomind-cart.php").read_text()
    cart_word = re.search(r"const ACCEPTS = '([a-z0-9_]+)';", cart)
    for name, found in (("details", word), ("cart", cart_word)):
        if not found or found.group(1) not in tuple(ingest.ACCEPTS):
            problems.append(f"the {name} handshake word is {found and found.group(1)!r}, SamoMind sends {ingest.ACCEPTS}")
    uses = re.search(r"USE_RANK\s*=\s*array\(([^)]*)\)", rules)
    if not uses or sorted(re.findall(r"'(\w+)'\s*=>", uses.group(1))) != sorted(ingest_details.USES):
        problems.append("the plugin's uses are not SamoMind's filter, text, code")
    for model in (ingest.PushConnectResponse, ingest.PushCheckinResponse):
        if "accepts" not in model.model_fields:
            problems.append(f"{model.__name__} has no accepts field")
    record("plugin to Samomind", "details v1 constants (limits, handshake word, uses)", "app.ingest.details", problems)


# ---- add to cart in the chat and the page item (docs/CATALOG_CONTRACT.md, "cart v1" and "page item") ----
# SamoMind's models do not carry `capabilities.cart` yet (its session builds them), so the plugin's
# requests that carry it are PENDING against the backend and are checked here against the contract's
# own examples, written out by make_requests.py.


def only_cart_is_unknown(error: ValidationError) -> bool:
    return all(
        e["type"] == "extra_forbidden" and "cart" in [str(p) for p in e["loc"]] for e in error.errors()
    )


def check_cart_request(example, body, cart_examples):
    problems = []
    cart = (body.get("capabilities") or {}).get("cart")
    if cart is None:
        return ["no capabilities.cart in a request recorded for the cart"]
    keys = {"api", "platform", "add_to_cart", "cart_url", "checkout_url", "store_api_url", "reason"}
    if set(cart) - keys:
        problems.append(f"unknown cart keys {sorted(set(cart) - keys)}")
    if cart.get("api") != 1 or cart.get("platform") != "woocommerce" or not isinstance(cart.get("add_to_cart"), bool):
        problems.append("api must be 1, platform woocommerce, add_to_cart a boolean")
    if cart.get("add_to_cart") is False and cart.get("reason") not in (
        "woocommerce_off", "store_api_missing", "no_cart_page", "no_checkout_page", "not_https", "other_host"
    ):
        problems.append(f"reason {cart.get('reason')!r} is not one of the contract's words")
    if cart.get("add_to_cart") is True and "reason" in cart:
        problems.append("a ready cart has no reason")
    site = body.get("site_url") or "https://shop.example"
    host = re.sub(r"^www\.", "", re.sub(r"^https?://([^/]+).*$", r"\1", site))
    for name in ("cart_url", "checkout_url", "store_api_url"):
        url = cart.get(name)
        if url is None:
            continue
        if not url.startswith("https://") or len(url) > 500:
            problems.append(f"{name} is not https or over 500 characters")
        elif re.sub(r"^www\.", "", re.sub(r"^https://([^/]+).*$", r"\1", url)) != host and not url.startswith("https://shop.example"):
            problems.append(f"{name} is not on the site's host")
    if cart.get("store_api_url") and not cart["store_api_url"].endswith("/wc/store/v1/"):
        problems.append("store_api_url must end with /wc/store/v1/")
    expected = cart_examples["ready"]["cart"] if cart.get("add_to_cart") else cart_examples["not_ready"]["cart"]
    if cart != expected:
        problems.append(f"the JSON is not the contract's example: {cart} != {expected}")
    return problems


def check_cart_static(plugin: pathlib.Path, cart_examples):
    """The page item rule and the handshake word in the plugin's code."""
    problems = []
    embed = (plugin / "core/includes/classes/class-samomind-embed.php").read_text()
    cart = (plugin / "core/includes/classes/class-samomind-cart.php").read_text()
    if cart_examples["page_item"]["attribute"] not in embed:
        problems.append("the widget tag does not get data-samomind-page-item")
    if "[A-Za-z0-9_-]{1,64}" not in embed:
        problems.append("the page item is not checked against [A-Za-z0-9_-]{1,64}")
    if "const ACCEPTS = 'cart_v1';" not in cart:
        problems.append("the handshake word is not cart_v1")
    record("plugin to Samomind", "cart v1 and page item constants", "contract (cart v1, page item)", problems)


def check_samomind_request(example):
    problems = []
    model = REQUEST_MODELS[example["model"]]
    raw = example["body_raw"].encode()
    try:
        model.model_validate_json(raw)
    except ValidationError as error:
        problems.append(reason_of(error))
    expected = signing.sign_request(
        example["secret"], example["timestamp"], example["key_id"], example["nonce"], example["path"], raw
    )
    if example["headers"][signing.HEADER_SIGNATURE] != expected:
        problems.append("the example is not signed the way Samomind signs")
    record("Samomind to shop", example["message"], example["model"], problems)


def php_returns(source: str, function: str):
    """The string literals a PHP method returns, read from the source."""
    match = re.search(r"function\s+" + function + r"\s*\([^)]*\)\s*\{(.*?)\n\t\}", source, re.S)
    return sorted(set(re.findall(r"return\s+'([a-z_]+)'\s*;", match.group(1)))) if match else []


def check_static(plugin: pathlib.Path):
    settings = (plugin / "core/includes/classes/class-samomind-orders-settings.php").read_text()
    lookup = (plugin / "core/includes/classes/class-samomind-orders-lookup.php").read_text()
    mail = (plugin / "core/includes/classes/class-samomind-orders-mail.php").read_text()
    auth = (plugin / "core/includes/classes/class-samomind-orders-auth.php").read_text()
    caps = ingest.PushOrdersCapabilities.model_fields

    reasons = php_returns(settings, "disabled_reason")
    problems = [f"reason {r!r} is not in REASON_SENTENCES" for r in reasons if r not in texts.REASON_SENTENCES]
    problems += [f"reason {r!r} is longer than 64" for r in reasons if len(r) > 64]
    if not reasons:
        problems.append("could not read the reasons from the plugin source")
    record("plugin to Samomind", "capabilities.orders.reason (all values)", "REASON_SENTENCES", problems)

    tracking = php_returns(lookup, "tracking_provider")
    allowed = set(typing.get_args(caps["tracking"].annotation))
    record(
        "plugin to Samomind",
        "capabilities.orders.tracking (all values)",
        "PushOrdersCapabilities.tracking",
        [f"{v!r} is not one of {sorted(allowed)}" for v in tracking if v not in allowed]
        or ([] if tracking else ["could not read the values from the plugin source"]),
    )

    dispatch = sorted(set(re.findall(r"'(shutdown|cron_fallback)'", mail)))
    inner = typing.get_args(caps["mail_dispatch"].annotation)
    allowed = {v for v in inner if isinstance(v, str)} or {
        v for part in inner for v in typing.get_args(part)
    }
    record(
        "plugin to Samomind",
        "capabilities.orders.mail_dispatch (all values)",
        "PushOrdersCapabilities.mail_dispatch",
        [] if dispatch and set(dispatch) <= allowed else [f"values {dispatch} are not all in {sorted(allowed)}"],
    )

    api = int(re.search(r"const\s+API_VERSION\s*=\s*(\d+)", settings).group(1))
    record(
        "plugin to Samomind",
        "capabilities.orders.api and ping api",
        "SUPPORTED_ORDERS_API",
        [] if api in texts.SUPPORTED_ORDERS_API else [f"{api} is not in {sorted(texts.SUPPORTED_ORDERS_API)}"],
    )

    plugin_limits = set(re.findall(r"'([a-z_]+)'\s*=>\s*array\(\s*\d+,\s*\d+,\s*\d+\s*\)", auth))
    server_limits = set(orders.ShopLimits.model_fields)
    problems = []
    if plugin_limits != server_limits:
        problems.append(f"plugin reads {sorted(plugin_limits)}, Samomind sends {sorted(server_limits)}")
    for name, default, low, high in re.findall(r"'([a-z_]+)'\s*=>\s*array\(\s*(\d+),\s*(\d+),\s*(\d+)\s*\)", auth):
        field = orders.ShopLimits.model_fields.get(name)
        if field is None:
            continue
        # The plugin's clamp range must lie inside what the model allows, or a value the shop
        # holds the limit to would be one Samomind could not have sent.
        ge = next((m.ge for m in field.metadata if hasattr(m, "ge")), None)
        le = next((m.le for m in field.metadata if hasattr(m, "le")), None)
        if ge is not None and int(low) < ge:
            problems.append(f"{name}: plugin floor {low} is below the model's {ge}")
        if le is not None and int(high) > le:
            problems.append(f"{name}: plugin ceiling {high} is above the model's {le}")
    record("Samomind to shop", "limits (names and ranges)", "ShopLimits", problems)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--examples", required=True)
    parser.add_argument("--plugin", required=True)
    args = parser.parse_args()
    root = pathlib.Path(args.examples)
    global CART_EXAMPLES
    CART_EXAMPLES = json.loads((root / "cart" / "cart-v1.json").read_text(encoding="utf-8"))

    for file in sorted((root / "samomind-to-plugin").glob("*.json")):
        check_samomind_request(json.loads(file.read_text(encoding="utf-8")))
    for file in sorted((root / "catalog").glob("*.json")):
        check_catalog_live_request(json.loads(file.read_text(encoding="utf-8")))
    for file in sorted((root / "plugin-to-samomind").glob("*.json")):
        example = json.loads(file.read_text(encoding="utf-8"))
        if example["message"].startswith("shop-account-proof"):
            check_proof(example)
        elif example["message"].startswith("shop-catalog"):
            check_catalog_answer(example)
        elif example["message"].startswith("shop-"):
            check_shop_answer(example)
        else:
            check_plugin_request(example)
    check_static(pathlib.Path(args.plugin))
    check_catalog_static(pathlib.Path(args.plugin))
    check_details_static(pathlib.Path(args.plugin))
    check_cart_static(pathlib.Path(args.plugin), CART_EXAMPLES)
    check_details_examples(root / "details" / "golive-examples.json")

    width = [max(len(r[i]) for r in rows) for i in range(3)]
    for direction, message, model, verdict, why in rows:
        print(f"{direction:<{width[0]}} | {message:<{width[1]}} | {model:<{width[2]}} | {verdict}" + (f" | {why}" if why else ""))
    failed = [r for r in rows if r[3] == "FAIL"]
    pending = [r for r in rows if r[3] == "PENDING"]
    print(f"\n{len(rows) - len(failed) - len(pending)} PASS, {len(failed)} FAIL, {len(pending)} PENDING")
    sys.exit(1 if failed else 0)


if __name__ == "__main__":
    main()
