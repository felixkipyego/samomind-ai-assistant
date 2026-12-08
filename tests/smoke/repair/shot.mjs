// Picture of one admin page of the repair test site (wp-env tests site, admin / password).
// Usage: PW_DIR=<folder with playwright-core> node shot.mjs URL OUT.png
import { createRequire } from 'node:module';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const require = createRequire( path.join( process.env.PW_DIR, 'x.js' ) );
const { chromium } = require( 'playwright-core' );

const cache = path.join( os.homedir(), 'Library/Caches/ms-playwright' );
const shell = fs.readdirSync( cache ).filter( ( d ) => d.startsWith( 'chromium_headless_shell-' ) ).sort().pop();
const base = path.join( cache, shell );
const exe = fs.readdirSync( base ).map( ( d ) => path.join( base, d, 'chrome-headless-shell' ) ).find( ( f ) => fs.existsSync( f ) );

const [ url, out ] = process.argv.slice( 2 );
const browser = await chromium.launch( { executablePath: exe } );
const page = await browser.newPage( { viewport: { width: 1280, height: 900 } } );
await page.goto( 'http://localhost:8889/wp-login.php' );
await page.fill( '#user_login', 'admin' );
await page.fill( '#user_pass', 'password' );
await page.click( '#wp-submit' );
await page.goto( url );
await page.waitForSelector( '#samomind-sync-progress' );
const card = page.locator( '#samomind-sync-progress' ).locator( 'xpath=ancestor::div[contains(@class,"samomind-card")]' );
await card.screenshot( { path: out } );
await browser.close();
