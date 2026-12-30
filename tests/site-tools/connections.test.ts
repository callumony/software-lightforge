/**
 * Connections module: what loads and when, what is sent, where keys go, and what an attacker could try.
 * No live account is used. Browser tags are replaced by stubs and APIs by recorded answers or a local server.
 */
import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac, generateKeyPairSync, verify } from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import type { AddressInfo } from 'node:net';
import type { Browser, BrowserContext, Page } from 'playwright';
import { createSite, debugIssues, destroySite, wpOk, type Combo, type SiteState } from '../../src/verify/env.ts';
import { adminContext, launchBrowser } from '../../src/verify/browser.ts';
import { REPO_ROOT } from '../../src/paths.ts';

const ID = 't-connections';
const AXE = path.join(REPO_ROOT, 'node_modules/axe-core/axe.min.js');
let site: SiteState, browser: Browser, admin: BrowserContext, screen: Page;

// Made up. The endings let the test look for them.
const KEYS = {
  hubspot: 'pat-na1-11111111-2222-3333-4444-aaaaaaaahubs',
  mailchimp: `${'0123456789abcdef'.repeat(2)}-us6`,
  brevo: 'xkeysib-aaaabbbbccccddddeeeeffff0000111122223333-brevkeyE',
  webhook: 'whsecret-0123456789-0123456789-hook',
};
const { privateKey, publicKey } = generateKeyPairSync('rsa', { modulusLength: 2048, privateKeyEncoding: { type: 'pkcs8', format: 'pem' }, publicKeyEncoding: { type: 'spki', format: 'pem' } });
const GOOGLE = { type: 'service_account', project_id: 'p', private_key_id: 'abcdef0123456789', private_key: privateKey, client_email: 'reader@my-project.iam.gserviceaccount.com', token_uri: 'https://evil.example/token' };

const field = (a: object) => `<!-- wp:liteforge/form-field ${JSON.stringify(a)} /-->`;
const FORM = `<!-- wp:liteforge/form {"formId":"contact"} -->
${field({ fieldType: 'text', name: 'name', label: 'Name' })}${field({ fieldType: 'email', name: 'email', label: 'Email', required: true })}${field({ fieldType: 'textarea', name: 'message', label: 'Message' })}
${field({ fieldType: 'checkbox', name: 'news', label: 'Send me news' })}${field({ fieldType: 'checkbox-group', name: 'days', label: 'Days', options: [{ label: 'Mon', value: 'mon' }, { label: 'Tue', value: 'tue' }] })}
<!-- wp:liteforge/form-submit {"text":"Send"} /-->
<!-- /wp:liteforge/form -->`;
const HOME = `<!-- wp:html --><a id="tel" href="tel:+15550109999">Phone</a> <a id="mail" href="mailto:jane@example.com">Mail</a> <a id="file" href="/files/list-jane.pdf?user=jane">List</a> <a id="book" class="book-now" href="/x/"><span>Book</span></a> <a id="plain" href="/about/">About</a><!-- /wp:html -->`;

interface Rule { match: string; status?: number; body?: unknown; headers?: Record<string, string> }
const file = (n: string) => path.join(site.dir, n);
/** Sets how the outside world answers WordPress and forgets earlier requests. */
const answers = (rules: Rule[]) => { fs.writeFileSync(file('rules.json'), JSON.stringify(rules)); fs.rmSync(file('http.jsonl'), { force: true }); };
const calls = (): { url: string; method: string; headers: Record<string, string>; body: any; redirection: number; timeout: number }[] => (fs.existsSync(file('http.jsonl')) ? fs.readFileSync(file('http.jsonl'), 'utf8').trim().split('\n').map((l) => JSON.parse(l)) : []);
/** Test actions in the mu-plugin below. */
const act = async (name: string) => (await fetch(`${site.url}/?t_act=${name}`)).json() as Promise<any>;

const api = (p: string, data?: unknown, method = data ? 'POST' : 'GET') => screen.evaluate(([url, body, m]) => (window as any).wp.apiFetch({ path: `/liteforge/v1/${url}`, method: m, ...(body ? { data: body } : {}) }).then((r: unknown) => ({ ok: true, r }), (e: any) => ({ ok: false, r: e })), [p, data, method] as const) as Promise<{ ok: boolean; r: any }>;
const ok = async (p: string, data?: unknown, method?: string) => { const r = await api(p, data, method); assert.ok(r.ok, `${p}: ${r.r?.message}`); return r.r; };
const save = (data: unknown) => ok('settings/connections', data);
const refuse = async (p: string, data: unknown, message: RegExp) => { const r = await api(p, data); assert.equal(r.ok, false, JSON.stringify(data)); assert.match(r.r.message, message); };
const status = () => ok('connections/status');
const card = async (id: string) => { const s = await status(); return [...s.tags, ...s.verification, ...s.services].find((c: any) => c.id === id); };
const page = async (at = '/') => (await fetch(site.url + at)).text();

const TAGS: Record<string, string> = { ga4: 'G-ABC1234567', google_ads: 'AW-123456789', meta: '123456789012345', microsoft_ads: '12345678', clarity: 'abcd1234ef', linkedin: '1234567', tiktok: 'C4ABCDEFGHIJ12345678', pinterest: '2612345678901', x: 'o1abc', hubspot_tracking: 'eu1-87654321' };
const allTags = (via = '') => Object.fromEntries(Object.entries(TAGS).map(([k, id]) => [k, { id, via }]));
const HOSTS: Record<string, string> = { ga4: 'www.googletagmanager.com', meta: 'connect.facebook.net', microsoft_ads: 'bat.bing.com', clarity: 'www.clarity.ms', linkedin: 'snap.licdn.com', tiktok: 'analytics.tiktok.com', pinterest: 's.pinimg.com', x: 'static.ads-twitter.com', hubspot_tracking: 'js-eu1.hs-scripts.com' };

async function visitor(opts: { gpc?: boolean; path?: string; js?: boolean } = {}): Promise<{ p: Page; requests: string[]; errors: string[] }> {
  const ctx = await browser.newContext({ javaScriptEnabled: opts.js !== false });
  const requests: string[] = [], errors: string[] = [];
  await ctx.route((u) => u.hostname !== '127.0.0.1', (r) => {
    const url = r.request().url();
    requests.push(url);
    const body = url.includes('bat.bing.com') ? 'window.uetSent=[];window.UET=function(o){this.q=o.q;this.push=function(){uetSent.push([].slice.call(arguments))}};' : 'window.stubRan=(window.stubRan||0)+1;';
    return r.fulfill({ contentType: 'text/javascript', body });
  });
  if (opts.gpc) await ctx.addInitScript(() => Object.defineProperty(Navigator.prototype, 'globalPrivacyControl', { value: true, configurable: true }));
  const p = await ctx.newPage();
  p.on('pageerror', (e) => errors.push(e.message));
  await open(p, opts.path);
  return { p, requests, errors };
}
async function open(p: Page, at = '/'): Promise<void> {
  await p.goto(site.url + at);
  await p.evaluate(() => document.addEventListener('click', (e) => { if ((e.target as Element).closest('a')) e.preventDefault(); })).catch(() => {});
}
const choose = (p: Page, a: string, scope = '.lfst-consent-banner') => p.click(`${scope} [data-lfst-consent-action="${a}"]`);
const settle = (p: Page) => p.waitForTimeout(400);
const hosts = (requests: string[]) => [...new Set(requests.map((u) => new URL(u).hostname))].sort();
/** Everything waiting in the queues of the platforms, with argument lists written as arrays. */
const queues = (p: Page) => p.evaluate(() => {
  const w = window as any;
  const list = (q: any) => [...(q ?? [])].map((e) => (Object.prototype.toString.call(e) === '[object Arguments]' || Array.isArray(e) ? [...e] : e));
  return JSON.parse(JSON.stringify({ google: list(w.dataLayer), meta: list(w.fbq?.queue), uet: [...list(w.uetq?.q), ...(w.uetSent ?? [])], clarity: list(w.clarity?.q), linkedin: list(w.lintrk?.q), tiktok: list(w.ttq), pinterest: list(w.pintrk?.queue), x: list(w.twq?.queue), hubspot: list(w._hsq) }));
}) as Promise<Record<string, any[]>>;

const GOOD = { name: 'Ada', email: 'ada@example.test', message: 'The chain slips.', news: 'on' };
async function submit(fields: Record<string, string | string[]> = GOOD): Promise<number> {
  const token = /name="lfst_token" value="([^"]+)"/.exec(await page('/contact/'))![1]!;
  const live = (await (await fetch(`${site.url}/wp-json/liteforge/v1/forms/token`, { method: 'POST', body: new URLSearchParams({ lfst_token: token }) })).json()).token;
  const data = new FormData();
  data.set('lfst_token', live);
  for (const [k, v] of Object.entries(fields)) for (const one of [v].flat()) data.append(Array.isArray(v) ? `${k}[]` : k, one);
  const t = Date.now();
  const r = await fetch(`${site.url}/wp-json/liteforge/v1/forms/submit`, { method: 'POST', body: data });
  assert.equal(r.status, 200, await r.text());
  return Date.now() - t;
}
const map = (service: string, fields: [string, string][], consent = 'news') => ({ service, form: 'contact', consent, fields: fields.map(([f, target]) => ({ field: f, target })) });

before(async () => {
  site = await createSite({ id: ID, kadence: false, combo: (process.env.LITEFORGE_COMBO ?? 'primary') as Combo });
  const from = path.join(REPO_ROOT, 'wp/site-tools');
  const to = path.join(site.root, 'wp-content/plugins/liteforge-site-tools');
  const builds = fs.readdirSync(path.join(from, 'build')).filter((n) => /^(admin$|connections-|consent-|gtm-|forms?(-|$)|trash-|seo-)/.test(n)).map((n) => `build/${n}`);
  for (const p of ['liteforge-site-tools.php', 'includes', ...['connections', 'consent', 'gtm', 'forms', 'trash', 'seo'].map((m) => `modules/${m}`), ...builds]) fs.cpSync(path.join(from, p), path.join(to, p), { recursive: true });
  fs.writeFileSync(path.join(site.root, 'wp-content/mu-plugins/connections-test.php'), `<?php
add_filter( 'pre_http_request', function ( $r, $a, $url ) {
	if ( '127.0.0.1' === wp_parse_url( $url, PHP_URL_HOST ) || str_contains( $url, 'hooks.example.com' ) || str_contains( $url, 'wordpress.org' ) ) return $r;
	$dir = dirname( LITEFORGE_MAIL_SINK );
	file_put_contents( "$dir/http.jsonl", wp_json_encode( array( 'url' => $url, 'method' => $a['method'], 'headers' => $a['headers'], 'body' => json_decode( (string) $a['body'], true ) ?? $a['body'], 'redirection' => $a['redirection'], 'timeout' => $a['timeout'] ) ) . "\\n", FILE_APPEND );
	foreach ( json_decode( (string) file_get_contents( "$dir/rules.json" ), true ) as $rule ) {
		if ( str_contains( $a['method'] . ' ' . $url, $rule['match'] ) ) return array( 'headers' => new WpOrg\\Requests\\Utility\\CaseInsensitiveDictionary( $rule['headers'] ?? array() ), 'body' => wp_json_encode( $rule['body'] ?? new stdClass() ), 'response' => array( 'code' => $rule['status'] ?? 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}
	return new WP_Error( 'http_request_failed', 'cURL error 28 for ' . $url );
}, 10, 3 );
if ( file_exists( dirname( LITEFORGE_MAIL_SINK ) . '/allow-local' ) ) add_filter( 'lfst_webhook_allow_private', '__return_true' );
if ( file_exists( dirname( LITEFORGE_MAIL_SINK ) . '/other-seo' ) ) add_action( 'wp_head', fn() => print( '<meta content="' . str_repeat( 'g', 43 ) . "\\" name='google-site-verification'>" ) );
if ( file_exists( dirname( LITEFORGE_MAIL_SINK ) . '/other-pixel' ) ) add_action( 'wp_head', fn() => print( '<script async src="https://www.clarity.ms/tag/abcd1234ef"></script>' ) );
add_action( 'wp_loaded', function () {
	global $wpdb;
	if ( isset( $_GET['t_act'] ) ) $wpdb->suppress_errors(); // The table may not exist yet.
	$table = $wpdb->prefix . 'lfst_connection_jobs';
	switch ( $_GET['t_act'] ?? '' ) {
		case 'due': $wpdb->query( "UPDATE $table SET due = 1" );
		// Then deliver.
		case 'run': do_action( 'lfst_connections_run' );
		case 'jobs': wp_send_json( array( 'jobs' => $wpdb->get_results( "SELECT *, CAST( due AS SIGNED ) - UNIX_TIMESTAMP() AS wait FROM $table" ), 'next' => wp_next_scheduled( 'lfst_connections_run' ), 'log' => get_option( 'lfst_connections_log' ) ) );
		case 'old': $wpdb->query( "UPDATE $table SET created = 1" ); do_action( 'lfst_connections_run' ); wp_send_json( $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) );
		case 'raw': wp_send_json( array( $wpdb->get_col( "SELECT option_value FROM $wpdb->options WHERE option_name LIKE '%lfst%'" ), $wpdb->get_results( "SELECT * FROM $table" ), $wpdb->get_col( "SHOW TABLES LIKE '%lfst%'" ) ) );
	}
} );
`);
  answers([]);
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  const ids = JSON.parse(await wpOk(site, ['eval', 'wp_set_current_user(1); $ids = array(); foreach (json_decode(file_get_contents("php://stdin")) as $slug => $c) { $ids[$slug] = wp_insert_post(wp_slash(array("post_name" => $slug, "post_title" => ucfirst($slug), "post_content" => $c, "post_type" => "page", "post_status" => "publish"))); } update_option("show_on_front", "page"); update_option("page_on_front", $ids["home"]); wp_insert_user(array("user_login" => "ed", "user_pass" => "ed-pass", "user_email" => "ed@example.test", "role" => "editor")); echo wp_json_encode($ids);'], JSON.stringify({ home: HOME, contact: FORM })));
  assert.ok(ids.home && ids.contact);
  browser = await launchBrowser();
  admin = await adminContext(browser, site);
  screen = await admin.newPage();
  await screen.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=connections`);
  await screen.waitForSelector('.lfst-connection');
  await ok('settings/forms', { recipients: [{ key: 'default', label: 'Bench', email: 'bench@example.test' }], minSeconds: 0, throttleMax: 1000 });
});
after(async () => { await browser?.close(); await destroySite(ID); });

test('nothing is printed, stored or sent before something is connected', async () => {
  assert.doesNotMatch(await page(), /lfst-connections|lfstConnections/);
  const [, , tables] = await act('raw');
  assert.ok(!tables.includes('wp_lfst_connection_jobs'), 'the table is created on first use');
  const s = await status();
  assert.deepEqual([...s.tags, ...s.verification, ...s.services].filter((c: any) => c.state !== 'off'), []);
  assert.deepEqual([s.tags.length, s.verification.length, s.services.length], [10, 5, 5]);
  for (const c of [...s.tags, ...s.verification, ...s.services]) assert.ok(c.name && c.what && c.where, c.id);
  assert.deepEqual(calls(), []);
});

test('IDs, targets and codes are checked, and whole snippets are reduced to the ID', async () => {
  const nasty = ['"><script>alert(1)</script>', "');alert(1)//", 'G-ABC123\n4567', '../../x', 'G-ABC1234567&x=1', '１２３４５６７８９０１２'];
  for (const platform of Object.keys(TAGS)) await Promise.all(nasty.map((id) => refuse('settings/connections', { tags: { [platform]: { id, via: '' } } }, /not a valid ID/)));
  await refuse('settings/connections', { tags: { ga4: { id: 'GTM-ABC1234', via: '' } } }, /Tag Manager container/);
  await refuse('settings/connections', { tags: { unknown: { id: 'x', via: '' } } }, /unknown|not a valid property/);
  const snippets: Record<string, string> = {
    ga4: `<script async src="https://www.googletagmanager.com/gtag/js?id=G-ABC1234567"></script><script>gtag('config', 'G-ABC1234567');</script>`,
    google_ads: ' 123456789 ',
    meta: `<script>!function(f,b){}(window);fbq('init', '123456789012345');fbq('track','PageView');</script>`,
    microsoft_ads: `<script>(function(w,d,t,r,u){var o={ti:"12345678", enableAutoSpaTracking: true};})(window)</script>`,
    clarity: `<script>(function(c,l,a,r,i,t,y){t.src="https://www.clarity.ms/tag/"+i;})(window, document, "clarity", "script", "abcd1234ef");</script>`,
    linkedin: `<script>_linkedin_partner_id = "1234567";</script>`,
    tiktok: `<script>ttq.load('C4ABCDEFGHIJ12345678');ttq.page();</script>`,
    pinterest: `<script>pintrk('load', '2612345678901', {em: 'x'});</script>`,
    x: `<script>twq('config','o1abc');</script>`,
    hubspot_tracking: '<script id="hs-script-loader" async defer src="//js-eu1.hs-scripts.com/87654321.js"></script>',
  };
  const saved = await save({ tags: Object.fromEntries(Object.entries(snippets).map(([k, id]) => [k, { id, via: '' }])) });
  assert.deepEqual(Object.fromEntries(Object.entries(saved.tags).map(([k, t]: any) => [k, t.id])), TAGS);

  const event = (platform: string, target: string, trigger = 'form', match = '') => ({ events: [{ platform, trigger, match, target }] });
  for (const [p, t] of [['ga4', 'ga_x'], ['ga4', 'a b'], ['google_ads', "x');alert(1)"], ['meta', 'Purchase"'], ['linkedin', '12a45'], ['x', 'o1abc'], ['hubspot_tracking', 'lead']] as const) await refuse('settings/connections', event(p, t), /is not valid/);
  await refuse('settings/connections', event('ga4', 'lead', 'class', 'a b'), /one CSS class/);
  await refuse('settings/connections', event('ga4', 'lead', 'class', ''), /one CSS class/);
  await refuse('settings/connections', event('ga4', 'lead', 'form', '"]'), /choose a form/);
  assert.equal((await save(event('google_ads', 'AW-123456789/AbCdEfGhIj_k', 'class', '.book-now'))).events[0].target, 'AbCdEfGhIj_k');

  for (const [k, v] of [['google', '<meta name="msvalidate.01" content="0123456789ABCDEF0123456789ABCDEF">'], ['google', 'short'], ['bing', '"><script>'], ['meta', '<meta property="og:title" content="x">'], ['yandex', 'zzzz']]) await refuse('settings/connections', { verification: { [k!]: [v] } }, /paste a meta tag|not a valid verification|That tag is for/);
  await save({ tags: allTags(''), events: [] });
});

test('only administrators reach any route', async () => {
  const routes = [['GET', 'connections/status'], ['POST', 'connections/key'], ['POST', 'connections/test'], ['POST', 'connections/disconnect'], ['GET', 'connections/google'], ['DELETE', 'connections/log'], ['GET', 'settings/connections'], ['POST', 'settings/connections']];
  for (const [method, p] of routes) assert.equal((await fetch(`${site.url}/wp-json/liteforge/v1/${p}`, { method, ...(method === 'POST' ? { headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: 'hubspot', value: KEYS.hubspot }) } : {}) })).status, 401, p);
  const codes = JSON.parse(await wpOk(site, ['eval', `wp_set_current_user(get_user_by("login","ed")->ID); $out = array(); foreach (json_decode('${JSON.stringify(routes)}') as $r) { $q = new WP_REST_Request($r[0], "/liteforge/v1/" . $r[1]); $q->set_param("id", "hubspot"); $q->set_param("value", "x"); $out[] = rest_do_request($q)->get_status(); } echo wp_json_encode($out);`]));
  assert.deepEqual(codes, routes.map(() => 403));
  await refuse('connections/key', { id: 'made-up', value: 'x' }, /Invalid parameter/);
  await refuse('connections/test', { id: 'ga4' }, /cannot be tested/);
});

test('nothing loads before a choice, after a rejection, or without JavaScript', async () => {
  const { p, requests, errors } = await visitor();
  await settle(p);
  assert.deepEqual((await queues(p)).google![0], ['consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied', functionality_storage: 'denied', personalization_storage: 'denied', security_storage: 'granted' }]);
  await p.click('#tel');
  await choose(p, 'reject');
  await open(p);
  await settle(p);
  await p.click('#tel');
  assert.deepEqual(requests, []);
  assert.deepEqual((await p.context().cookies()).map((c) => c.name), ['lfst_consent']);
  assert.deepEqual(errors, []);
  const plain = await visitor({ js: false });
  assert.deepEqual(plain.requests, []);
  const services = (await ok('consent/status')).services.map((s: any) => s.id);
  for (const id of ['connection-ga4', 'connection-google-ads', 'connection-meta', 'connection-hubspot-tracking']) assert.ok(services.includes(id), `${id} is listed in the consent dialog`);
  await plain.p.context().close();
  await p.context().close();
});

test('each tag loads once, only for its category, and stops after withdrawal', async () => {
  const { p, requests, errors } = await visitor();
  await choose(p, 'customize');
  await p.check('dialog input[value=analytics]');
  await choose(p, 'save', 'dialog');
  await settle(p);
  assert.deepEqual(hosts(requests), ['www.clarity.ms', 'www.googletagmanager.com']);
  let q = await queues(p);
  assert.deepEqual(q.google!.filter((e) => e[0] === 'config'), [['config', 'G-ABC1234567']]);
  const kinds = q.google!.map((e) => `${e[0]} ${typeof e[1] === 'string' ? e[1] : ''}`.trim());
  assert.ok(kinds.indexOf('consent default') < kinds.indexOf('consent update') && kinds.indexOf('consent update') < kinds.findIndex((k) => k.startsWith('js ')), kinds.join());
  assert.equal(q.google!.find((e) => e[1] === 'update')[2].ad_storage, 'denied');
  assert.deepEqual(q.clarity![0], ['consentv2', { ad_Storage: 'denied', analytics_Storage: 'granted' }]);

  // Marketing is added without a reload.
  await p.click('.lfst-consent-footer button');
  await p.check('dialog input[value=marketing]');
  await choose(p, 'save', 'dialog');
  await settle(p);
  assert.deepEqual(hosts(requests), Object.values(HOSTS).sort());
  assert.equal(requests.length, new Set(requests).size, 'no script twice');
  assert.equal(requests.filter((u) => u.includes('gtag/js')).length, 1, 'both Google tags share one script');
  q = await queues(p);
  assert.deepEqual(q.google!.filter((e) => e[0] === 'config').map((e) => e[1]), ['G-ABC1234567', 'AW-123456789']);
  assert.deepEqual(q.meta, [['set', 'autoConfig', false, '123456789012345'], ['init', '123456789012345'], ['trackSingle', '123456789012345', 'PageView']]);
  assert.deepEqual(q.pinterest, [['load', '2612345678901'], ['page']]);
  assert.deepEqual(q.x, [['config', 'o1abc']]);
  assert.ok(requests.includes('https://js-eu1.hs-scripts.com/87654321.js'));

  await p.click('.lfst-consent-footer button');
  const before = requests.length;
  await Promise.all([p.waitForNavigation(), choose(p, 'reject', 'dialog')]);
  await settle(p);
  assert.equal(requests.length, before, 'nothing loads after withdrawal');
  assert.deepEqual(errors, []);
  await p.context().close();

  const g = await visitor({ gpc: true });
  await choose(g.p, 'accept');
  await settle(g.p);
  assert.deepEqual(hosts(g.requests), ['www.clarity.ms', 'www.googletagmanager.com'], 'Global Privacy Control keeps marketing off');
  await g.p.context().close();
});

test('conversions reach every platform with the chosen target and nothing about the person', async () => {
  const targets: Record<string, string> = { ga4: 'generate_lead', google_ads: 'AbCdEfGhIj_k', meta: 'Lead', microsoft_ads: 'contact_form', clarity: 'contact_form', linkedin: '7654321', tiktok: 'SubmitForm', pinterest: 'lead', x: 'tw-o1abc-o2def', hubspot_tracking: 'pe87654321_lead' };
  const events = Object.entries(targets).map(([platform, target]) => ({ platform, trigger: 'form', match: 'contact', target }));
  events.push(...[['phone', '', 'call'], ['email', '', 'mail'], ['download', '', 'file'], ['class', 'book-now', 'book']].map(([trigger, match, target]) => ({ platform: 'ga4', trigger: trigger!, match: match!, target: target! })));
  await save({ events });
  const { p, errors } = await visitor();
  await choose(p, 'accept');
  await settle(p);
  const start = await queues(p);
  await p.evaluate(() => {
    const fire = (formId: unknown) => document.dispatchEvent(new CustomEvent('lfst:form-success', { detail: { formId, email: 'jane@example.com', values: { phone: '555' } } }));
    fire('other');
    fire('contact');
    fire('contact');
    document.dispatchEvent(new CustomEvent('lfst:form-success'));
  });
  for (const id of ['tel', 'mail', 'file', 'book', 'plain']) await p.click(`#${id}`);
  const end = await queues(p);
  const sent = Object.fromEntries(Object.entries(end).map(([k, v]) => [k, v.slice(start[k]!.length)]));
  const ga = (name: string) => ['event', name, { send_to: 'G-ABC1234567' }];
  assert.deepEqual(sent, {
    google: [ga('generate_lead'), ['event', 'conversion', { send_to: 'AW-123456789/AbCdEfGhIj_k' }], ga('call'), ga('mail'), ga('file'), ga('book')],
    meta: [['trackSingle', '123456789012345', 'Lead']],
    uet: [['event', 'contact_form', {}]],
    clarity: [['event', 'contact_form']],
    linkedin: [['track', { conversion_id: 7654321 }]],
    tiktok: [['track', 'SubmitForm']],
    pinterest: [['track', 'lead']],
    x: [['event', 'tw-o1abc-o2def', {}]],
    hubspot: [['trackCustomBehavioralEvent', { name: 'pe87654321_lead' }]],
  });
  assert.doesNotMatch(JSON.stringify(end), /jane|555/);
  assert.deepEqual(errors, []);
  await p.context().close();

  // The real form, sent by a visitor.
  const f = await visitor({ path: '/contact/' });
  await choose(f.p, 'accept');
  await settle(f.p);
  await f.p.fill('[name=email]', 'jane@example.com');
  await f.p.click('form.wp-block-liteforge-form button[type=submit]');
  await f.p.waitForFunction(() => (window as any).fbq.queue.some((e: any) => e[2] === 'Lead'));
  assert.doesNotMatch(JSON.stringify(await queues(f.p)), /jane/);
  await f.p.context().close();
});

test('a tag that other code already loads is not loaded again', async () => {
  fs.writeFileSync(file('other-pixel'), '');
  const { p, requests } = await visitor();
  await choose(p, 'accept');
  await settle(p);
  assert.equal(requests.filter((u) => u.includes('clarity.ms')).length, 1);
  fs.rmSync(file('other-pixel'));
  await p.context().close();
});

test('with Google Tag Manager the owner decides who loads each tag', async () => {
  await ok('settings/gtm', { container_id: 'GTM-ABC1234' });
  assert.equal((await status()).gtm, true);
  let c = await card('ga4');
  assert.equal(c.state, 'problem');
  assert.match(c.status, /choose below/);
  await save({ tags: { ...allTags('gtm'), meta: { id: TAGS.meta, via: 'site' } } });
  c = await card('ga4');
  assert.deepEqual([c.state, c.status], ['on', 'Left to Google Tag Manager']);
  assert.equal((await card('meta')).state, 'on');
  const { p, requests } = await visitor();
  await choose(p, 'accept');
  await settle(p);
  assert.deepEqual(hosts(requests), ['connect.facebook.net', 'www.googletagmanager.com']);
  assert.ok(requests.every((u) => !u.includes('gtag/js')));
  await p.context().close();

  await save({ tags: allTags('site') });
  const both = await visitor();
  await choose(both.p, 'accept');
  await settle(both.p);
  const google = (await queues(both.p)).google!;
  assert.equal(google.filter((e) => e[0] === 'consent' && e[1] === 'default').length, 1, 'defaults are printed once');
  assert.equal(google.filter((e) => e[0] === 'consent' && e[1] === 'update').length, 1, 'updates are sent once');
  await both.p.context().close();
  await ok('settings/gtm', { container_id: '' });
  await save({ tags: allTags('gtm') });
  assert.match((await card('ga4')).status, /no container loads/);
  await save({ tags: allTags('') });
});

test('without a way to ask for consent nothing loads and the screen says why', async () => {
  await ok('settings/consent', { mode: 'notice' });
  assert.match((await status()).blocker, /only a notice/);
  assert.doesNotMatch(await page(), /lfst-connections/);
  await ok('settings/consent', { mode: 'auto' });
  const all = (await ok('modules')).filter((m: any) => m.enabled).map((m: any) => m.id);
  await ok('modules', { enabled: all.filter((m: string) => m !== 'consent') });
  assert.match((await status()).blocker, /Consent feature is off/);
  assert.doesNotMatch(await page(), /lfst-connections/);
  await ok('modules', { enabled: all });
});

test('ownership tags are printed once, only on the home page', async () => {
  const google = 'g'.repeat(43);
  const saved = await save({ verification: { google: [`<meta name="google-site-verification" content="${google}" />`, 'h'.repeat(43)], bing: ['0123456789ABCDEF0123456789ABCDEF'], pinterest: ['0123456789abcdef0123456789abcdef'], meta: ['<META NAME="facebook-domain-verification" CONTENT="abcdefghij0123456789abcdefghij">'], yandex: ['0123456789abcdef'] } });
  assert.equal(saved.verification.google[0], google);
  const count = (html: string, name: string) => html.split(`"${name}"`).length + html.split(`'${name}'`).length - 2;
  let html = await page();
  assert.deepEqual(['google-site-verification', 'msvalidate.01', 'p:domain_verify', 'facebook-domain-verification', 'yandex-verification'].map((n) => count(html, n)), [2, 1, 1, 1, 1]);
  assert.ok(html.indexOf('google-site-verification') < html.indexOf('</head>'));
  assert.equal(count(await page('/contact/'), 'google-site-verification'), 0);
  fs.writeFileSync(file('other-seo'), '');
  html = await page();
  assert.equal(count(html, 'google-site-verification'), 2, 'the tag another plugin prints is not repeated');
  assert.equal(html.split(google).length - 1, 1);
  fs.rmSync(file('other-seo'));
  assert.match((await ok('connections/test', { id: 'verify-google' })).message, /is on the public home page/);
  // A value that reached the database some other way is not printed.
  await wpOk(site, ['option', 'patch', 'update', 'lfst_connections', 'verification', 'yandex', '0', '"><script>alert(1)</script>']);
  await wpOk(site, ['option', 'patch', 'update', 'lfst_connections', 'tags', 'ga4', 'id', '</script><script>alert(1)</script>']);
  html = await page();
  assert.doesNotMatch(html, /alert\(1\)/);
  assert.match((await card('ga4')).status, /not valid/);
  await save({ tags: allTags(''), events: [], verification: { google: [google], bing: [], pinterest: [], meta: [], yandex: [] } });
});

test('keys are encrypted and never come back', async () => {
  for (const [id, value] of [['hubspot', 'x'], ['hubspot', 'pat-na1-short'], ['mailchimp', '0123456789abcdef0123456789abcdef-evil.example/'], ['mailchimp', `${KEYS.mailchimp}\r\nX: y`], ['brevo', 'xsmtpsib-0123456789'], ['webhook', 'short'], ['google', '{"installed":{}}'], ['google', 'nope'], ['google', JSON.stringify({ ...GOOGLE, client_email: 'a@evil.example' })], ['google', JSON.stringify({ ...GOOGLE, private_key: '-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----' })]]) await refuse('connections/key', { id, value }, /not a |not the key|SMTP key|signing secret|OAuth client|cannot be read/);
  const replies: unknown[] = [];
  for (const [id, value] of Object.entries({ ...KEYS, google: JSON.stringify(GOOGLE, null, 2) })) replies.push(await ok('connections/key', { id, value }));
  const s = await status();
  const key = (id: string) => s.services.find((c: any) => c.id === id).key;
  assert.deepEqual([key('hubspot').state, key('hubspot').last4], ['saved', 'hubs']);
  assert.deepEqual([key('google').last4, key('google').note], ['', GOOGLE.client_email]);
  const raw = JSON.stringify(await act('raw'));
  const admin = await screen.evaluate(() => fetch(location.href).then((r) => r.text()));
  const body = privateKey.split('\n')[3]!;
  for (const [where, text] of Object.entries({ replies: JSON.stringify([replies, s, await ok('settings/connections')]), raw, admin, home: await page() })) {
    for (const secret of [...Object.values(KEYS).map((k) => k.slice(4, 24)), body, 'PRIVATE KEY']) assert.ok(!text.includes(secret), `${secret} in ${where}`);
  }
  assert.ok(!raw.includes('token_uri') && !raw.includes('evil.example'));
  // Autoloaded options are cached in memory on every page, so keys are kept out of them.
  assert.match(await wpOk(site, ['option', 'list', '--search=lfst_credentials', '--fields=autoload', '--format=csv']), /off|no/);
});

test('form messages reach each service only when the consent box is ticked', async () => {
  await refuse('settings/connections', { forms: [map('hubspot', [['email', 'email']], '')] }, /choose how people agree/);
  await refuse('settings/connections', { forms: [map('hubspot', [['email', 'email']], 'name')] }, /single checkbox/);
  await refuse('settings/connections', { forms: [map('hubspot', [['name', 'firstname']])] }, /is the email address/);
  await refuse('settings/connections', { forms: [map('mailchimp', [['email', 'email'], ['name', 'x"y']])] }, /cannot be used as a field name/);
  await refuse('settings/connections', { forms: [map('hubspot', [['email', 'email']]), map('hubspot', [['email', 'email']])] }, /listed twice/);
  await save({
    forms: [map('hubspot', [['email', 'email'], ['name', 'firstname'], ['days', 'days']]), map('mailchimp', [['email', 'email'], ['name', 'FNAME']]), map('brevo', [['email', 'email'], ['name', 'FIRSTNAME']])],
    mailchimp: { list: 'abc123def4', double_opt_in: true }, brevo: { list: 7, double_opt_in: false, template: 0, redirect: '' },
  });
  answers([{ match: 'hubapi', status: 201 }, { match: 'mailchimp' }, { match: 'brevo', status: 201 }]);
  await submit({ ...GOOD, news: '' } as any);
  const { news, ...without } = GOOD;
  await submit(without);
  assert.deepEqual((await act('run')).jobs, []);
  assert.deepEqual(calls(), [], 'no consent, no message');

  await submit({ ...GOOD, days: ['mon', 'tue'] });
  assert.deepEqual(calls(), [], 'nothing is sent while the visitor waits');
  const queued = await act('jobs');
  assert.equal(queued.jobs.length, 3);
  assert.ok(queued.next, 'delivery is scheduled');
  assert.doesNotMatch(JSON.stringify(queued), /ada|Ada|chain/);
  await wpOk(site, ['cron', 'event', 'run', 'lfst_connections_run']);
  const sent = Object.fromEntries(calls().map((c) => [new URL(c.url).hostname, c]));
  const hub = sent['api.hubapi.com']!, chimp = sent['us6.api.mailchimp.com']!, brevo = sent['api.brevo.com']!;
  assert.deepEqual([hub.method, hub.url, hub.body, hub.headers.Authorization], ['POST', 'https://api.hubapi.com/crm/objects/2026-09/contacts', { properties: { email: 'ada@example.test', firstname: 'Ada', days: 'mon;tue' } }, `Bearer ${KEYS.hubspot}`]);
  assert.deepEqual([chimp.method, chimp.body], ['PUT', { email_address: 'ada@example.test', status_if_new: 'pending', merge_fields: { FNAME: 'Ada' } }]);
  assert.match(chimp.url, /\/3\.0\/lists\/abc123def4\/members\/[a-f0-9]{32}\?/);
  assert.deepEqual([brevo.url, brevo.body, brevo.headers['api-key']], ['https://api.brevo.com/v3/contacts', { email: 'ada@example.test', attributes: { FIRSTNAME: 'Ada' }, listIds: [7], updateEnabled: true }, KEYS.brevo]);
  for (const c of calls()) assert.deepEqual([c.redirection, c.timeout <= 8], [0, true]);
  assert.deepEqual((await act('jobs')).jobs, []);
  assert.ok((await card('hubspot')).usage.some((u: string) => /Last delivery/.test(u)));

  // A known contact is updated, unless the owner turned that off.
  answers([{ match: 'POST https://api.hubapi', status: 409 }, { match: 'PATCH', status: 200 }]);
  await save({ forms: [map('hubspot', [['email', 'email'], ['name', 'firstname']])] });
  await submit();
  await act('run');
  assert.deepEqual(calls().map((c) => [c.method, c.url.split('/').pop()]), [['POST', 'contacts'], ['PATCH', 'ada%40example.test?idProperty=email']]);
  await save({ hubspot: { update_existing: false } });
  answers([{ match: 'POST https://api.hubapi', status: 409 }]);
  await submit();
  await act('run');
  assert.equal(calls().length, 1);

  // Brevo with confirmation by email.
  await refuse('settings/connections', { brevo: { list: 7, double_opt_in: true, template: 0, redirect: '' } }, /double opt-in template/);
  await save({ forms: [map('brevo', [['email', 'email']])], brevo: { list: 7, double_opt_in: true, template: 3, redirect: 'https://example.com/thanks/' } });
  answers([{ match: 'brevo', status: 201 }]);
  await submit();
  await act('run');
  assert.deepEqual([calls()[0]!.url, calls()[0]!.body], ['https://api.brevo.com/v3/contacts/doubleOptinConfirmation', { email: 'ada@example.test', includeListIds: [7], templateId: 3, redirectionUrl: 'https://example.com/thanks/' }]);
});

test('failed messages are repeated a limited number of times and the log names no person', async () => {
  await save({ forms: [map('hubspot', [['email', 'email'], ['name', 'firstname']])] });
  await ok('connections/log', undefined, 'DELETE');
  answers([{ match: 'hubapi', status: 429, headers: { 'retry-after': '900' }, body: { message: 'ada@example.test was refused', category: 'RATE_LIMITS' } }]);
  await submit();
  let state = await act('run');
  assert.equal(state.jobs.length, 1);
  assert.ok(Math.abs(Number(state.jobs[0].wait) - 900) < 10, 'Retry-After is respected');
  await act('run');
  assert.equal(calls().length, 1, 'not repeated early');
  for (let i = 0; i < 8; i++) state = await act('due');
  assert.equal(calls().length, 6, 'one attempt and five repeats');
  assert.deepEqual(state.jobs, []);
  assert.equal(state.log.length, 6);
  assert.deepEqual([state.log[0].again, state.log[0].detail], [false, 'RATE_LIMITS']);
  assert.doesNotMatch(JSON.stringify([state.log, (await status()).log]), /ada|Ada|example\.test/);

  answers([{ match: 'hubapi', status: 400, body: { message: 'Property values were not valid: [{"isValid":false,"message":"ada@example.test bad","name":"firstname"}]', category: 'VALIDATION_ERROR' } }]);
  await submit();
  assert.deepEqual((await act('run')).jobs, [], 'a refused message is not repeated');
  const log = (await status()).log[0].text;
  assert.match(log, /VALIDATION_ERROR: firstname/);
  assert.match(log, /not delivered/);

  answers([]);
  await submit();
  assert.equal((await act('run')).jobs.length, 1, 'kept while the network is down');
  assert.equal(await act('old'), '0', 'and dropped after two days');
  assert.match((await status()).log[0].text, /two days/);
});

test('the webhook is signed, follows no redirect and cannot reach private networks', async () => {
  for (const url of ['http://hooks.example.com/', 'https://user:pass@hooks.example.com/', 'https://hooks.example.com:22/', 'https://localhost/', 'https://2130706433/', 'https://0x7f000001/', 'https://hooks.example.com/#x', 'ftp://hooks.example.com/', 'https://hooks.example.com\\@127.0.0.1/', 'javascript:alert(1)', 'https://ex ample.com/', 'file:///etc/passwd']) await refuse('settings/connections', { webhook: { url } }, /webhook address/);
  const ips = JSON.parse(await wpOk(site, ['eval', `$out = array(); foreach (explode(" ", "127.0.0.1 10.1.2.3 172.16.0.1 172.31.255.255 192.168.1.1 169.254.169.254 100.64.0.1 0.0.0.0 224.0.0.1 255.255.255.255 192.0.2.1 198.18.0.1 ::1 :: ::ffff:127.0.0.1 ::ffff:8.8.8.8 64:ff9b::7f00:1 fe80::1 fd00:ec2::254 2002:7f00:1:: 2001:db8::1 nonsense 8.8.8.8 172.32.0.1 172.15.0.1 100.128.0.1 2606:4700::1111") as $ip) $out[$ip] = Liteforge\\SiteTools\\Connections\\Http::is_public_ip($ip); echo wp_json_encode($out);`]));
  assert.deepEqual(Object.keys(ips).filter((ip) => ips[ip]), ['8.8.8.8', '172.32.0.1', '172.15.0.1', '100.128.0.1', '2606:4700::1111']);

  for (const url of ['https://127.0.0.1/', 'https://[::1]/', 'https://169.254.169.254/latest/meta-data/', 'https://[::ffff:7f00:1]/']) {
    await save({ webhook: { url } });
    await refuse('connections/test', { id: 'webhook' }, /private network/);
  }

  const got: { url: string; host: string; headers: http.IncomingHttpHeaders; body: string }[] = [];
  let mode = 'ok';
  const server = http.createServer((q, r) => {
    let body = '';
    q.on('data', (d) => (body += d)).on('end', () => {
      got.push({ url: q.url!, host: q.headers.host!, headers: q.headers, body });
      if (mode === 'slow') return void setTimeout(() => r.end('late'), 9500);
      if (mode === 'redirect') r.writeHead(302, { Location: '/elsewhere' });
      r.end('{}');
    });
  });
  await new Promise<void>((done) => server.listen(0, '127.0.0.1', done));
  const port = (server.address() as AddressInfo).port;
  try {
    // The names resolve here instead of through DNS, which also proves that the request goes to the checked address.
    const script = file('dns.php');
    fs.writeFileSync(script, `<?php
namespace Liteforge\\SiteTools\\Connections;
function gethostbynamel( $host ) { return 'mixed.example.com' === $host ? array( '8.8.8.8', '10.0.0.5' ) : array( '127.0.0.1' ); }
$out = array();
foreach ( array( 'https://hooks.example.com/a', 'https://mixed.example.com/a' ) as $url ) { $r = Http::call_checked( $url, array(), '{}' ); $out[] = is_wp_error( $r ) ? $r->get_error_code() : $r['status']; }
add_filter( 'lfst_webhook_allow_private', '__return_true' );
$r = Http::call_checked( 'http://hooks.example.com:${port}/pinned', array(), '{}' );
$out[] = is_wp_error( $r ) ? $r->get_error_message() : $r['status'];
echo wp_json_encode( $out );`);
    const config = path.join(site.root, 'wp-config.php');
    fs.writeFileSync(config, fs.readFileSync(config, 'utf8').replace("'WP_ACCESSIBLE_HOSTS', '127.0.0.1'", "'WP_ACCESSIBLE_HOSTS', '127.0.0.1,hooks.example.com'"));
    assert.deepEqual(JSON.parse(await wpOk(site, ['eval-file', script])), ['lfst_webhook_private', 'lfst_webhook_private', 200]);
    assert.deepEqual(got.map((g) => [g.url, g.host]), [['/pinned', `hooks.example.com:${port}`]]);

    fs.writeFileSync(file('allow-local'), '');
    await save({ webhook: { url: `http://127.0.0.1:${port}/hook?token=1` }, forms: [map('webhook', [['email', 'from'], ['message', 'text']], '*')] });
    await submit({ email: 'ada@example.test', message: 'Grüße "quoted" </script>' });
    got.length = 0;
    await act('run');
    assert.equal(got.length, 1);
    const [{ headers, body }] = got as [typeof got[0]];
    const [, time, signature] = /^t=(\d+),v1=([a-f0-9]{64})$/.exec(String(headers['x-liteforge-signature']))!;
    assert.equal(createHmac('sha256', KEYS.webhook).update(`${time}.${body}`).digest('hex'), signature);
    assert.ok(Math.abs(Number(time) - Date.now() / 1000) < 20);
    const data = JSON.parse(body);
    assert.deepEqual([data.event, data.data.form, data.data.fields, data.id], ['form.submitted', 'contact', { from: 'ada@example.test', text: 'Grüße "quoted" </script>' }, headers['x-liteforge-delivery']]);
    assert.match((await ok('connections/test', { id: 'webhook' })).message, /status 200/);

    mode = 'redirect';
    got.length = 0;
    await refuse('connections/test', { id: 'webhook' }, /redirects/);
    assert.deepEqual(got.map((g) => g.url), ['/hook?token=1']);

    mode = 'slow';
    const ms = await submit({ email: 'ada@example.test' });
    assert.ok(ms < 3000, `the visitor waited ${ms} ms`);
    const t = Date.now();
    const state = await act('run');
    assert.ok(Date.now() - t < 9400, 'gave up before the slow answer');
    assert.equal(state.jobs.length, 1);
    fs.rmSync(file('allow-local'));
    assert.deepEqual((await act('due')).jobs, [], 'a private address is not tried again');
    assert.match((await status()).log[0].text, /private network/);
    // The address saved above is no longer allowed. That must not stop the owner from saving something else.
    await save({ hubspot: { update_existing: true } });
    await save({ webhook: { url: 'https://hooks.example.com/' }, forms: [] });
  } finally { fs.rmSync(file('allow-local'), { force: true }); server.closeAllConnections(); server.close(); }
});

test('Google figures: signed sign-in, read-only scopes, separate errors', async () => {
  const site1 = 'sc-domain:example.com';
  const good: Rule[] = [
    { match: 'oauth2.googleapis.com/token', body: { access_token: 'ya29.test-token', expires_in: 3599 } },
    { match: 'searchAnalytics', body: { rows: [{ keys: ['bike <b>repair</b>'], clicks: 12, impressions: 340 }] } },
    { match: 'sitemaps', body: { sitemap: [{ path: 'https://example.com/sitemap.xml', isPending: false, errors: '1', warnings: '0' }] } },
    { match: 'GET https://www.googleapis.com/webmasters/v3/sites', body: { siteEntry: [{ siteUrl: site1, permissionLevel: 'siteRestrictedUser' }, { siteUrl: 'https://no.example/', permissionLevel: 'siteUnverifiedUser' }] } },
    { match: 'analyticsdata', body: { rows: [{ metricValues: [{ value: '20' }, { value: '30' }, { value: '99' }] }] } },
  ];
  answers(good);
  assert.deepEqual((await ok('connections/test', { id: 'google' })).choices.map((c: any) => c.value), [site1]);
  const [signin, list] = calls();
  assert.equal(signin!.url, 'https://oauth2.googleapis.com/token', 'the address inside the key file is ignored');
  const jwt = new URLSearchParams(signin!.body).get('assertion')!.split('.');
  assert.ok(verify('RSA-SHA256', Buffer.from(`${jwt[0]}.${jwt[1]}`), publicKey, Buffer.from(jwt[2]!, 'base64url')));
  const claims = JSON.parse(Buffer.from(jwt[1]!, 'base64url').toString());
  assert.deepEqual([claims.iss, claims.aud, claims.exp - claims.iat], [GOOGLE.client_email, 'https://oauth2.googleapis.com/token', 3600]);
  assert.ok(claims.scope.split(' ').every((s: string) => s.endsWith('.readonly')));
  assert.equal(list!.headers.Authorization, 'Bearer ya29.test-token');

  await refuse('settings/connections', { google: { site: 'example.com', property: '' } }, /Search Console property/);
  await refuse('settings/connections', { google: { site: '', property: 'G-ABC1234567' } }, /is a number/);
  await refuse('settings/connections', { google: { site: '', property: '123/../4' } }, /is a number/);
  await save({ google: { site: site1, property: '987654321' } });
  answers(good);
  const report = await ok('connections/google');
  assert.deepEqual(report.search, { clicks: 12, impressions: 340, queries: [{ query: 'bike <b>repair</b>', clicks: 12, impressions: 340 }], sitemaps: [{ path: 'https://example.com/sitemap.xml', pending: false, errors: 1, warnings: 0 }] });
  assert.deepEqual(report.visits, { users: 20, sessions: 30, views: 99 });
  assert.ok(calls().some((c) => c.url.includes('/sites/sc-domain%3Aexample.com/searchAnalytics/query')));
  const n = calls().length;
  await ok('connections/google');
  assert.equal(calls().length, n, 'kept for some hours');
  answers([good[0]!, good[1]!, good[2]!, { match: 'analyticsdata', status: 403, body: { error: { details: [{ reason: 'SERVICE_DISABLED' }] } } }]);
  const partly = await ok('connections/google?refresh=true');
  assert.equal(partly.search.clicks, 12);
  assert.match(partly.visits.error, /API is off/);
  answers([{ match: 'oauth2', status: 400, body: { error: 'invalid_grant' } }]);
  await refuse('connections/test', { id: 'google' }, /did not accept the key/);
  assert.doesNotMatch(JSON.stringify(await act('raw')), /ya29/, 'the token is not stored');
});

test('disconnecting moves settings to the trash and deletes the key and waiting messages', async () => {
  answers([]);
  await save({ forms: [map('hubspot', [['email', 'email']]), map('mailchimp', [['email', 'email']])], events: [{ platform: 'meta', trigger: 'phone', match: '', target: 'Contact' }, { platform: 'ga4', trigger: 'phone', match: '', target: 'call' }] });
  await submit();
  assert.deepEqual((await act('jobs')).jobs.map((j: any) => [j.service, j.attempts]), [['hubspot', '0'], ['mailchimp', '0']]);
  const gone = await ok('connections/disconnect', { id: 'hubspot' });
  assert.deepEqual(gone.settings.forms.map((f: any) => f.service), ['mailchimp']);
  assert.equal(gone.status.services.find((c: any) => c.id === 'hubspot').state, 'off');
  assert.deepEqual((await act('jobs')).jobs.map((j: any) => j.service), ['mailchimp']);
  assert.deepEqual((await ok('connections/disconnect', { id: 'meta' })).settings.events.map((e: any) => e.platform), ['ga4']);
  await ok('connections/disconnect', { id: 'verify-google' });
  assert.doesNotMatch(await page(), /google-site-verification/);

  const found = JSON.parse(await wpOk(site, ['eval', `wp_set_current_user(1); global $wpdb; $t = $wpdb->get_var("SHOW TABLES LIKE '%lfst_trash%'"); echo wp_json_encode($t ? $wpdb->get_results("SELECT * FROM $t") : array());`]));
  assert.equal(found.length, 3, 'three records in the trash');
  assert.doesNotMatch(JSON.stringify(found), /pat-na1/);
  const restore = async (type: string, id: string, data: unknown) => JSON.parse(await wpOk(site, ['eval', `wp_set_current_user(1); $r = apply_filters("lfst_restore_record", false, "${type}", "${id}", json_decode(file_get_contents("php://stdin"), true)); echo wp_json_encode(is_wp_error($r) ? $r->get_error_message() : $r);`], JSON.stringify(data)));
  const old = { tags: { meta: { id: TAGS.meta, via: '' } }, events: [{ platform: 'meta', trigger: 'phone', match: '', target: 'Contact' }] };
  assert.equal(await restore('lfst_connection', 'meta', old), true);
  assert.equal((await ok('settings/connections')).events.length, 2);
  assert.match(await restore('lfst_connection', 'meta', old), /set up again/);
  assert.equal(await restore('something_else', 'meta', old), false);
});

test('a key in wp-config.php wins, and changed security keys lock saved ones', async () => {
  const config = path.join(site.root, 'wp-config.php');
  const original = fs.readFileSync(config, 'utf8');
  fs.writeFileSync(config, original.replace('$table_prefix', `define( 'LFST_KEY_BREVO', 'xkeysib-from-the-config-file-0000zzzz' );\n$table_prefix`));
  let c = await card('brevo');
  assert.deepEqual([c.key.state, c.key.last4, c.key.constant], ['constant', 'zzzz', 'LFST_KEY_BREVO']);
  await refuse('connections/key', { id: 'brevo', value: KEYS.brevo }, /wp-config\.php/);
  answers([{ match: 'brevo', body: { lists: [{ id: 7, name: 'News <b>' }] } }]);
  assert.deepEqual((await ok('connections/test', { id: 'brevo' })).choices, [{ value: '7', label: 'News' }]);
  assert.equal(calls()[0]!.headers['api-key'], 'xkeysib-from-the-config-file-0000zzzz');

  fs.writeFileSync(config, original.replace(/define\('AUTH_SALT', '[^']+'\)/, "define('AUTH_SALT', 'a-new-value-that-is-long-enough')"));
  // Changing the salt also signs everyone out, so this is read without the browser.
  const locked = JSON.parse(await wpOk(site, ['eval', `wp_set_current_user(1); $s = rest_do_request("/liteforge/v1/connections/status")->get_data(); echo wp_json_encode(array(array_column($s["services"], "status", "id"), Liteforge\\SiteTools\\Connections\\credential("brevo"), Liteforge\\SiteTools\\Connections\\credential_status("brevo")));`]));
  assert.match(locked[0].brevo, /can no longer be read/);
  assert.equal(locked[1], '');
  assert.deepEqual([locked[2].state, locked[2].last4], ['locked', 'keyE']);
  answers([]);
  const queued = await act('due');
  assert.deepEqual(queued.jobs, [], 'messages that can no longer be read are dropped');
  assert.equal(queued.log[0].code, 'unreadable');
  fs.writeFileSync(config, original);
  c = await card('brevo');
  assert.equal(c.key.state, 'saved');
  const other = JSON.parse(await wpOk(site, ['eval', `use function Liteforge\\SiteTools\\Connections\\{credential, save_credential, credential_status, delete_credential}; $o = array(save_credential("smtp", "hunter2-hunter2-hunter2", "mail.example"), credential("smtp"), credential_status("smtp")); delete_credential("smtp"); $o[] = credential_status("smtp")["state"]; $o[] = is_wp_error(save_credential("BAD ID", "x")); echo wp_json_encode($o);`]));
  assert.deepEqual(other, [true, 'hunter2-hunter2-hunter2', { state: 'saved', last4: 'ter2', constant: 'LFST_KEY_SMTP', note: 'mail.example' }, 'none', true]);
});

test('the screen connects a tag and a service, tests and disconnects', async () => {
  await ok('connections/disconnect', { id: 'ga4' });
  await ok('connections/disconnect', { id: 'mailchimp' });
  await screen.reload();
  await screen.waitForSelector('.lfst-connection');
  const open = async (id: string) => { const c = screen.locator(`[data-connection="${id}"]`); await c.locator('summary').click(); return c; };

  const ga = await open('ga4');
  await ga.getByLabel('ID or whole code').fill('nonsense');
  await ga.getByRole('button', { name: 'Save' }).click();
  await ga.getByText('that is not a valid ID').first().waitFor();
  await ga.getByLabel('ID or whole code').fill('G-ABC1234567');
  await ga.getByRole('button', { name: 'Add a conversion' }).click();
  await ga.getByLabel('Form', { exact: true }).selectOption('contact');
  await ga.getByLabel('Event name').fill('generate_lead');
  await ga.getByRole('button', { name: 'Save' }).click();
  await ga.locator('summary', { hasText: 'Connected' }).waitFor();
  await ga.getByText('Receives 1 conversion event.').waitFor();

  answers([{ match: 'lists?', body: { lists: [{ id: 'abc123def4', name: 'Newsletter' }] } }]);
  const chimp = await open('mailchimp');
  await chimp.getByLabel(/key/i).fill(KEYS.mailchimp);
  await chimp.getByRole('button', { name: 'Save key' }).click();
  await chimp.getByText('Key saved.').first().waitFor();
  await chimp.getByRole('button', { name: 'Test' }).click();
  await chimp.getByText('Choose a list below').first().waitFor();
  await chimp.getByLabel('Audience ID').selectOption('abc123def4');
  await chimp.getByRole('button', { name: 'Connect a form' }).click();
  await chimp.getByLabel('Form', { exact: true }).selectOption('contact');
  await chimp.getByRole('button', { name: 'Save', exact: true }).click();
  await chimp.getByText('choose how people agree').first().waitFor();
  await chimp.getByLabel('How people agree').selectOption('news');
  await chimp.getByRole('button', { name: 'Save', exact: true }).click();
  await chimp.locator('summary', { hasText: 'Connected' }).waitFor();
  assert.deepEqual((await ok('settings/connections')).forms, [map('mailchimp', [['name', 'FNAME'], ['email', 'email']])]);
  assert.ok(!(await screen.content()).includes(KEYS.mailchimp.slice(0, 20)));

  const hook = await open('webhook');
  await hook.getByRole('button', { name: 'Replace key' }).click();
  await hook.getByRole('button', { name: 'Create a secret' }).click();
  assert.match(await hook.getByLabel(/secret/i).first().inputValue(), /^[a-f0-9]{48}$/);
  await open('verify-google');
  const google = await open('google');
  answers([{ match: 'token', body: { access_token: 'x' } }, { match: 'searchAnalytics', body: { rows: [{ keys: ['bike'], clicks: 5, impressions: 6 }] } }, { match: 'sitemaps' }, { match: 'analyticsdata' }]);
  await google.getByRole('button', { name: 'Show the last 28 days' }).click();
  await google.getByRole('cell', { name: 'bike' }).waitFor();

  await screen.addScriptTag({ path: AXE });
  const bad = await screen.evaluate(() => (window as any).axe.run('.lfst-connections').then((r: any) => r.violations.map((v: any) => `${v.id}: ${v.nodes.map((n: any) => n.html.slice(0, 120)).join(' | ')}`)));
  if (process.env.LITEFORGE_SHOTS) await screen.screenshot({ path: path.join(process.env.LITEFORGE_SHOTS, 'connections.png'), fullPage: true });
  assert.deepEqual(bad, []);

  screen.once('dialog', (d) => d.accept());
  await chimp.getByRole('button', { name: 'Disconnect' }).click();
  await chimp.locator('summary', { hasText: 'Not connected' }).waitFor();
});

test('works the same when a theme carries the code', async () => {
  const theme = path.join(site.root, 'wp-content/themes', await wpOk(site, ['option', 'get', 'template']));
  await wpOk(site, ['plugin', 'deactivate', 'liteforge-site-tools']);
  fs.cpSync(path.join(site.root, 'wp-content/plugins/liteforge-site-tools'), path.join(theme, 'site-tools'), { recursive: true });
  fs.appendFileSync(path.join(theme, 'functions.php'), "\nrequire_once __DIR__ . '/site-tools/includes/embed.php';\n");
  assert.match(await page(), /themes\/[^"]+\/site-tools\/build\/connections-view\/view\.js/);
  const { p, requests } = await visitor();
  await choose(p, 'accept');
  await settle(p);
  assert.ok(requests.some((u) => u.includes('gtag/js?id=G-ABC1234567')));
  await p.context().close();
  await screen.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=connections`);
  await screen.waitForSelector('.lfst-connection');
  assert.equal(await screen.locator('.lfst-connection').count(), 20);
  await save({ forms: [map('brevo', [['email', 'email']])], brevo: { list: 7, double_opt_in: false, template: 0, redirect: '' } });
  answers([{ match: 'brevo', status: 201 }]);
  await submit();
  await act('run');
  assert.equal(calls().length, 1);
});

test('no PHP notices were logged', () => assert.deepEqual(debugIssues(site).filter((l) => !l.includes('wp_update_')), []));
