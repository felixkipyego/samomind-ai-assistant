#!/bin/sh
# Repair test: a shop with 1,500 pages on one build, whose Samomind source
# holds an unfinished run from before. The owner clicks Sync now (the old
# build skips the items before the stored cursor and still says "Complete").
# Then the files are replaced by the new build, the way an update does, and
# nobody clicks anything: the plugin must repair by itself through the
# scheduler, send every item once and show true numbers.
#
# Run from the plugin root, after `composer build`:
#   sh tests/smoke/repair-after-update.sh OLD.zip NEW.zip [SHOTS_DIR]
# With SHOTS_DIR it also takes a picture of the Sync card before and after
# (needs PW_DIR, a folder with playwright-core installed, and a Chromium).
#
# It makes its own wp-env project in a temporary folder (not this repo) and
# destroys it when it ends. Stop the repo's own wp-env first.
set -eu

if [ "$#" -lt 2 ]; then
	echo "Usage: sh tests/smoke/repair-after-update.sh OLD.zip NEW.zip [SHOTS_DIR]" >&2
	exit 2
fi

HERE=$(cd "$(dirname "$0")" && pwd)
OLD_ZIP=$(cd "$(dirname "$1")" && pwd)/$(basename "$1")
NEW_ZIP=$(cd "$(dirname "$2")" && pwd)/$(basename "$2")
SHOTS="${3:-}"
WORK=$(mktemp -d "${TMPDIR:-/tmp}/samomind-repair.XXXXXX")
WP_ENV="npx --yes @wordpress/env@10"
SLUG="samomind-ai-assistant"

cleanup() {
	cd "$WORK" && echo y | $WP_ENV destroy >/dev/null 2>&1 || true
	cd / && rm -rf "$WORK"
}
trap cleanup EXIT

in_container() {
	if $WP_ENV run tests-cli "$@" >"$WORK/out" 2>&1; then status=0; else status=$?; fi
	grep -v "EBADENGINE\|npm warn\|^[[:space:]]*package:\|^[[:space:]]*required:\|^[[:space:]]*current:\|^}\|^$\|^ℹ\|^✔" "$WORK/out" || true
	return "$status"
}

wp() {
	in_container wp "$@"
}

# Run a script; the stand-in server is a must-use plugin, so it is already loaded.
run_step() {
	wp eval-file "smoke/$1"
}

shot() {
	[ -n "$SHOTS" ] || return 0
	PW_DIR="$PW_DIR" node "$HERE/repair/shot.mjs" "$1" "$SHOTS/$2" || echo "no picture: $2"
}

echo "== Install the old build"
unzip -q "$OLD_ZIP" -d "$WORK"
mkdir -p "$WORK/smoke" "$WORK/mu"
cp "$HERE"/repair/before.php "$HERE"/repair/after-start.php "$HERE"/repair/after-end.php "$WORK/smoke/"
cp "$HERE"/repair/mock-server.php "$WORK/mu/"
cat >"$WORK/.wp-env.json" <<'JSON'
{
  "core": null,
  "plugins": [ "./samomind-ai-assistant" ],
  "mappings": { "smoke": "./smoke", "wp-content/mu-plugins": "./mu" },
  "config": { "WP_DEBUG": true, "WP_DEBUG_LOG": true, "WP_DEBUG_DISPLAY": false }
}
JSON
cd "$WORK"
$WP_ENV start >"$WORK/start.log" 2>&1 || { tail -5 "$WORK/start.log"; exit 1; }
echo "old version: $(wp plugin get "$SLUG" --field=version)"

echo "== Step 1: 1,500 pages, an unfinished server run, then Sync now on the old build"
run_step before.php
shot "http://localhost:8889/wp-admin/admin.php?page=samomind-status" before.png

echo "== Replace the files, as an update does (no activation)"
UNPACKED="$WORK/new"
mkdir -p "$UNPACKED"
unzip -q "$NEW_ZIP" -d "$UNPACKED"
find "${WORK:?}/$SLUG" -mindepth 1 -delete
cp -R "$UNPACKED/$SLUG/." "$WORK/$SLUG/"
echo "new version: $(wp plugin get "$SLUG" --field=version)"

echo "== Step 2: the new build loads, nobody clicks anything"
run_step after-start.php

echo "== The scheduler runs the repair in the background"
n=0
while [ "$n" -lt 40 ]; do
	wp cron event run --due-now >/dev/null || true
	state=$(wp eval 'echo SAMOMIND()->sync->get_progress()["state"] . ":" . SAMOMIND()->sync->get_progress()["checked"];')
	echo "  $state"
	case "$state" in *complete:*) break ;; esac
	n=$((n + 1))
done

echo "== Step 3: every item is there and the numbers add up"
run_step after-end.php
shot "http://localhost:8889/wp-admin/admin.php?page=samomind-status" after.png

echo "== Errors in the debug log that name this plugin"
wp eval 'echo file_exists( WP_CONTENT_DIR . "/debug.log" ) ? file_get_contents( WP_CONTENT_DIR . "/debug.log" ) : "";' >"$WORK/log.txt" || true
if grep -i "samomind\|fatal" "$WORK/log.txt" >/dev/null 2>&1; then
	grep -i "samomind\|fatal" "$WORK/log.txt" | head -20
	echo "FAIL  the debug log has errors from this plugin"
	exit 1
fi
echo "ok    none"
echo "REPAIR TEST PASSED"
