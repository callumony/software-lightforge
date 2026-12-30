/** Google Tag Manager module: what is requested, when, and what the data layer contains. Google is replaced by a stub. */
import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import type { Browser, Page } from 'playwright';
import { createSite, debugIssues, destroySite, wpOk, type SiteState } from '../../src/verify/env.ts';
import { adminContext, launchBrowser } from '../../src/verify/browser.ts';
import { REPO_ROOT } from '../../src/paths.ts';

let site: SiteState, browser: Browser, screen: Page;

/** Copies only what this test needs, so unfinished work in other modules cannot affect it. */
function install(s: SiteState): void {
  const from = path.join(REPO_ROOT, 'wp/site-tools');
  const to = path.join(s.root, 'wp-content/plugins/liteforge-site-tools');
  for (const p of ['liteforge-site-tools.php', 'includes', 'modules/consent', 'modules/gtm', 'build/admin', 'build/consent-admin', 'build/consent-banner', 'build/consent-settings', 'build/gtm-admin', 'build/gtm-view']) fs.cpSync(path.join(from, p), path.join(to, p), { recursive: true });
}

const api = (p: string, data?: unknown) => screen.evaluate(([url, body]) => (window as any).wp.apiFetch({ path: `/liteforge/v1/${url}`, ...(body ? { method: 'POST', data: body } : {}) }).then((r: unknown) => ({ ok: true, r }), (e: any) => ({ ok: false, r: e })), [p, data] as const) as Promise<{ ok: boolean; r: any }>;
const save = async (data: unknown, module = 'gtm') => { const r = await api(`settings/${module}`, data); assert.ok(r.ok, r.r.message); return r.r; };
const diagnostics = async () => (await api('gtm/diagnostics')).r;

/** Opens the home page in a fresh context. `requests` lists everything asked of any host but the site. */
async function visitor(opts: { gpc?: boolean; path?: string; js?: boolean } = {}): Promise<{ p: Page; requests: string[] }> {
  const ctx = await browser.newContext({ javaScriptEnabled: opts.js !== false });
  const requests: string[] = [];
  await ctx.route((u) => u.hostname !== '127.0.0.1', (r) => {
    requests.push(r.request().url());
    return new URL(r.request().url()).hostname === 'www.googletagmanager.com'
      ? r.fulfill({ contentType: 'text/javascript', body: "window.google_tag_manager={};document.cookie='_ga=1; path=/';document.cookie='_ga_X1=1; path=/';document.cookie='_gcl_au=1; path=/';window.stubRan=(window.stubRan||0)+1;" })
      : r.abort();
  });
  if (opts.gpc) await ctx.addInitScript(() => Object.defineProperty(Navigator.prototype, 'globalPrivacyControl', { value: true, configurable: true }));
  const p = await ctx.newPage();
  await open(p, opts.path);
  return { p, requests };
}
async function open(p: Page, at = '/'): Promise<void> {
  await p.goto(site.url + at);
  // Clicks are measured, not followed. The module listens in the capture phase, before this.
  await p.evaluate(() => document.addEventListener('click', (e) => { if ((e.target as Element).closest('a')) e.preventDefault(); })).catch(() => {});
}
/** The data layer with gtag calls written as arrays. */
const layer = (p: Page) => p.evaluate(() => ((window as any).dataLayer ?? []).map((e: any) => (Object.prototype.toString.call(e) === '[object Arguments]' ? [...e] : { ...e }))) as Promise<any[]>;
const events = async (p: Page) => (await layer(p)).filter((e) => String(e.event).startsWith('lfst_'));
const choose = (p: Page, a: string, scope = '.lfst-consent-banner') => p.click(`${scope} [data-lfst-consent-action="${a}"]`);
const settle = (p: Page) => p.waitForTimeout(400);
const cookies = async (p: Page) => (await p.context().cookies()).map((c) => c.name).sort();
const loadedOnce = (p: Page) => p.waitForFunction(() => (window as any).stubRan === 1);
const ID = 'GTM-ABC1234';

before(async () => {
  site = await createSite({ id: 't-gtm', kadence: false });
  install(site);
  // Stands in for a theme that carries its own snippet.
  fs.writeFileSync(path.join(site.root, 'wp-content/mu-plugins/t-duplicate.php'), `<?php
add_action( 'wp_head', function () {
	if ( get_option( 't_duplicate' ) ) {
		echo "<script>(function(w,d,s,l,i){w[l]=w[l]||[];var j=d.createElement(s);j.src='https://www.googletagmanager.com/gtm.js?id='+i;d.head.appendChild(j);})(window,document,'script','dataLayer','GTM-OTHER99');</script>";
	}
} );`);
  const content = `<!-- wp:html --><p>We removed gtag('config') and googletagmanager.com/gtm.js?id=GTM-TEXT01 from this text.</p>
<a id="cta" class="wp-block-button__link" href="/contact/?email=jane@example.com&token=s3cret#frag">Call Jane on +1 (555) 010-9999 or jane@example.com</a>
<a id="mail" class="wp-block-button__link" href="mailto:jane@example.com?subject=Hi"><span>Write to us</span></a>
<a id="tel" class="wp-block-button__link" href="tel:+15550109999">Phone</a>
<a id="plainmail" href="mailto:jane@example.com">Mail</a>
<a id="file" href="/files/price-list%20jane%40example.com.PDF?user=jane">List</a>
<a id="out" href="https://user:pass@partner.example/u/jane%40example.com/5550109999?ref=s3cret#x">Partner</a>
<a id="inside" href="/about/">About</a>
<form><input name="email" value="field@example.com"><button id="submit" class="wp-element-button" type="submit" onclick="return false">Send</button></form><!-- /wp:html -->`;
  const id = await wpOk(site, ['post', 'create', '--user=1', '--post_type=page', '--post_status=publish', '--post_title=Home', '--porcelain', `--post_content=${content}`]);
  await wpOk(site, ['option', 'update', 'show_on_front', 'page']);
  await wpOk(site, ['option', 'update', 'page_on_front', id]);
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  browser = await launchBrowser();
  screen = await (await adminContext(browser, site)).newPage();
  await screen.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=gtm`);
  await screen.waitForSelector('#lfst-gtm-diagnostics');
});
after(async () => { await browser?.close(); await destroySite('t-gtm'); });

test('without a container nothing is printed', async () => {
  const { p, requests } = await visitor();
  assert.deepEqual(await layer(p), []);
  assert.equal(await p.locator('.lfst-consent-banner').count(), 0);
  assert.deepEqual(requests, []);
  assert.equal((await diagnostics()).reason, 'empty');
  await p.context().close();
});

test('settings reject wrong IDs, environments and cookies, and need an administrator', async () => {
  const bad = async (data: unknown, message: RegExp) => { const r = await api('settings/gtm', data); assert.equal(r.ok, false, JSON.stringify(data)); assert.match(r.r.message, message); };
  for (const id of ['GTM-', 'GTM-AB', 'ABC1234', "GTM-ABC1234');alert(1)//", 'GTM-ABC 1234', '<script src="https://www.googletagmanager.com/gtm.js?id=GTM-ABC1234">']) await bad({ container_id: id }, /must be GTM-/);
  await bad({ container_id: 'G-ABC1234567' }, /not of a container/);
  await bad({ environment_auth: 'abcdefghijkl' }, /both environment values/);
  await bad({ environment_auth: 'abcdefghijkl&x=1', environment_name: 'env-3' }, /not valid/);
  await bad({ categories: [] }, /Select what your tags are for/);
  await bad({ cookies_analytics: ['*'] }, /not a usable cookie name/);
  for (const [p, method] of [['settings/gtm', 'POST'], ['gtm/diagnostics', 'GET'], ['gtm/scan', 'POST']]) assert.equal((await fetch(`${site.url}/wp-json/liteforge/v1/${p}`, { method })).status, 401);
  assert.equal((await save({ container_id: ' gtm-abc1234 ' })).container_id, ID);
  // A value that reaches the database some other way is checked again before use.
  await wpOk(site, ['option', 'patch', 'update', 'lfst_gtm', 'container_id', 'GTM-"><script>']);
  assert.equal((await diagnostics()).reason, 'invalid');
  assert.doesNotMatch(await (await fetch(site.url)).text(), /lfst-gtm/);
  await save({ container_id: ID });
});

test('no request before a choice, after rejection or without JavaScript', async () => {
  const { p, requests } = await visitor();
  await settle(p);
  const first = await layer(p);
  assert.deepEqual(first[0], ['consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied', functionality_storage: 'denied', personalization_storage: 'denied', security_storage: 'granted' }]);
  assert.ok(!first.some((e) => e.event === 'gtm.js'));
  await p.click('#cta');
  await choose(p, 'reject');
  await settle(p);
  assert.deepEqual(await events(p), []);
  await open(p);
  await settle(p);
  await p.click('#cta');
  assert.deepEqual(await events(p), []);
  assert.deepEqual(requests, []);
  assert.deepEqual(await cookies(p), ['lfst_consent']);
  const html = await (await fetch(site.url)).text();
  assert.doesNotMatch(html, /googletagmanager\.com\/ns\.html/);
  const plain = await visitor({ js: false });
  assert.deepEqual(plain.requests, []);
  await plain.p.context().close();
  await p.context().close();
});

test('grant loads the container once, after defaults and update; reload repeats it; withdrawal stops it', async () => {
  const { p, requests } = await visitor();
  await choose(p, 'accept');
  await loadedOnce(p);
  const kinds = (l: any[]) => l.map((e) => (Array.isArray(e) ? `${e[0]} ${e[1]}` : e.event));
  assert.deepEqual(kinds(await layer(p)), ['consent default', 'set ads_data_redaction', 'consent update', 'gtm.js', 'lfst_consent_change']);
  assert.deepEqual((await layer(p))[2][2], { analytics_storage: 'granted', ad_storage: 'granted', ad_user_data: 'granted', ad_personalization: 'granted', functionality_storage: 'denied', personalization_storage: 'denied', security_storage: 'granted' });
  assert.deepEqual(requests, [`https://www.googletagmanager.com/gtm.js?id=${ID}`]);
  await open(p);
  await loadedOnce(p);
  assert.deepEqual(kinds(await layer(p)), ['consent default', 'set ads_data_redaction', 'consent update', 'gtm.js']);
  assert.equal(requests.length, 2);
  assert.ok((await cookies(p)).includes('_ga_X1'));

  // Record what the page was told before it reloads.
  await p.evaluate(() => addEventListener('pagehide', () => sessionStorage.setItem('last', JSON.stringify((window as any).dataLayer.slice(-2).map((e: any) => (e.event ? e : [...e]))))));
  await p.click('.lfst-consent-footer button');
  await Promise.all([p.waitForNavigation(), choose(p, 'reject', 'dialog')]);
  await settle(p);
  const [update, change] = JSON.parse((await p.evaluate(() => sessionStorage.getItem('last')))!);
  assert.equal(update[1], 'update');
  assert.equal(update[2].analytics_storage, 'denied');
  assert.equal(update[2].ad_user_data, 'denied');
  assert.deepEqual(change, { event: 'lfst_consent_change', consent_functional: false, consent_analytics: false, consent_marketing: false });
  assert.equal(requests.length, 2, 'the reload after withdrawal asks Google for nothing');
  assert.deepEqual(await cookies(p), ['lfst_consent']);
  await p.context().close();
});

test('allowing analytics only keeps advertising denied; Global Privacy Control does the same', async () => {
  const { p } = await visitor();
  await choose(p, 'customize');
  await p.check('dialog input[value=analytics]');
  await choose(p, 'save', 'dialog');
  await loadedOnce(p);
  const g = await visitor({ gpc: true });
  await choose(g.p, 'accept');
  await loadedOnce(g.p);
  for (const page of [p, g.p]) {
    const update = (await layer(page)).find((e) => e[1] === 'update')[2];
    assert.deepEqual([update.analytics_storage, update.ad_storage, update.ad_user_data, update.ad_personalization], ['granted', 'denied', 'denied', 'denied']);
    await page.context().close();
  }
  await save({ categories: ['marketing'] });
  const m = await visitor({ gpc: true });
  await settle(m.p);
  assert.deepEqual(m.requests, []);
  assert.equal(await m.p.locator('.lfst-consent-banner').count(), 0);
  await m.p.context().close();
  await save({ categories: ['analytics', 'marketing'] });
});

test('events carry no personal data', async () => {
  const { p } = await visitor();
  await choose(p, 'accept');
  await loadedOnce(p);
  for (const id of ['cta', 'mail', 'tel', 'plainmail', 'file', 'out', 'inside', 'submit']) await p.click(`#${id}`);
  await p.evaluate(() => {
    const fire = (detail: unknown) => document.dispatchEvent(new CustomEvent('lfst:form-success', { detail }));
    fire({ formId: 'contact-1', email: 'field@example.com', values: { phone: '+15550109999' } });
    fire({ formId: 'jane@example.com' });
    fire(null);
  });
  const sent = (await events(p)).slice(1);
  const host = new URL(site.url).host;
  assert.deepEqual(sent, [
    { event: 'lfst_cta_click', cta_text: 'Call Jane on [removed] or [removed]', link_url: `http://${host}/contact/` },
    { event: 'lfst_cta_click', cta_text: 'Write to us', link_url: 'mailto:' },
    { event: 'lfst_cta_click', cta_text: 'Phone', link_url: 'tel:' },
    { event: 'lfst_file_download', file_name: 'price-list [removed]', file_extension: 'pdf', link_url: `http://${host}/files/price-list [removed]` },
    { event: 'lfst_outbound_click', link_domain: 'partner.example', link_url: 'https://partner.example/u/[removed]/[removed]' },
    { event: 'lfst_form_success', form_id: 'contact-1' },
    { event: 'lfst_form_success', form_id: '' },
    { event: 'lfst_form_success', form_id: '' },
  ]);
  assert.doesNotMatch(JSON.stringify(await layer(p)), /jane@|field@|555|s3cret|user=|pass|\?/i);
  await save({ events: ['form_success'] });
  await open(p);
  await loadedOnce(p);
  await p.click('#cta');
  assert.deepEqual(await events(p), []);
  await save({ events: ['cta_click', 'file_download', 'outbound_link', 'form_success', 'consent_change'] });
  await p.context().close();
});

test('advanced mode loads before consent with denied defaults, and the diagnostics say so', async () => {
  await save({ load_mode: 'before', environment_auth: 'abc_DEF-12345', environment_name: 'env-3' });
  const { p, requests } = await visitor();
  await loadedOnce(p);
  assert.deepEqual(requests, [`https://www.googletagmanager.com/gtm.js?id=${ID}&gtm_auth=abc_DEF-12345&gtm_preview=env-3&gtm_cookies_win=x`]);
  const l = await layer(p);
  assert.equal(l[0][1], 'default');
  assert.ok(l.findIndex((e) => e.event === 'gtm.js') > 0 && !l.some((e) => e[1] === 'update'));
  const text = JSON.stringify((await diagnostics()).problems);
  assert.match(text, /loads before consent/);
  assert.match(text, /test environment env-3/);
  await save({ load_mode: 'after', environment_auth: '', environment_name: '' });
  await p.context().close();
});

test('a second install is refused in the browser, found by the home page check, and by plugin', async () => {
  assert.deepEqual((await api('gtm/scan', {})).r.scan.found, [], 'page text and our own scripts are not tags');
  await wpOk(site, ['option', 'update', 't_duplicate', '1']);
  const { p, requests } = await visitor();
  await choose(p, 'accept');
  await settle(p);
  assert.deepEqual(requests, ['https://www.googletagmanager.com/gtm.js?id=GTM-OTHER99']);
  await p.context().close();

  const d = (await api('gtm/scan', {})).r;
  assert.deepEqual(d.scan.found, ['gtm.js (GTM-OTHER99)']);
  assert.equal(d.loads, false);
  assert.equal(d.reason, 'markup');
  assert.doesNotMatch(await (await fetch(site.url)).text(), /lfst-gtm/);

  await save({ allow_duplicate: true });
  const both = await visitor();
  await choose(both.p, 'accept');
  await settle(both.p);
  assert.equal(both.requests.length, 2);
  await both.p.context().close();
  await save({ allow_duplicate: false });
  await wpOk(site, ['option', 'delete', 't_duplicate']);
  assert.equal((await api('gtm/scan', {})).r.loads, true);

  const active = await wpOk(site, ['option', 'get', 'active_plugins', '--format=json']);
  const activate = (more: string[]) => wpOk(site, ['option', 'update', 'active_plugins', JSON.stringify([...JSON.parse(active), ...more]), '--format=json']);
  await activate(['google-analytics-for-wordpress/googleanalytics.php']);
  assert.match(JSON.stringify((await diagnostics()).problems), /MonsterInsights/);
  await activate(['google-site-kit/google-site-kit.php']);
  assert.equal((await diagnostics()).loads, true, 'Site Kit without a tag is no conflict');
  await wpOk(site, ['option', 'update', 'googlesitekit_active_modules', '["analytics-4"]', '--format=json']);
  assert.equal((await diagnostics()).reason, 'plugin');
  await wpOk(site, ['option', 'delete', 'googlesitekit_active_modules']);
  await activate([]);
});

test('without the Consent feature, or with only a notice, nothing loads and the screen says why', async () => {
  await save({ mode: 'notice' }, 'consent');
  assert.equal((await diagnostics()).reason, 'mode');
  const { p, requests } = await visitor();
  await p.click('[data-lfst-consent-action=dismiss]');
  await open(p);
  await settle(p);
  assert.deepEqual(requests, []);
  assert.deepEqual((await api('consent/status')).r.services.filter((s: any) => s.category !== 'necessary').map((s: any) => s.id), ['gtm-analytics', 'gtm-marketing'], 'still listed, so the Consent screen can warn');
  await save({ mode: 'auto' }, 'consent');

  assert.ok((await api('modules', { enabled: ['gtm'] })).ok);
  await screen.reload();
  await screen.waitForSelector('.lfst-panel .components-notice:has-text("The Consent feature is off")');
  const html = await (await fetch(site.url)).text();
  assert.doesNotMatch(html, /lfst-gtm|dataLayer|googletagmanager\.com\/gtm\.js\?id=GTM-ABC/);
  assert.ok((await api('modules', { enabled: ['gtm', 'consent'] })).ok);
  await p.context().close();
});

test('admin panel saves, explains what loads and runs the check', async () => {
  await screen.reload();
  await screen.waitForSelector('#lfst-gtm-diagnostics');
  await screen.getByLabel('Container ID').fill('UA-12345-1');
  await screen.click('.lfst-form button[type=submit]');
  await screen.waitForSelector('.lfst-panel > .components-notice.is-error:has-text("not of a container")');
  await screen.getByLabel('Container ID').fill('GTM-NEW5678');
  await screen.click('.lfst-form button[type=submit]');
  await screen.waitForSelector('td:has-text("Container GTM-NEW5678 is requested")');
  await screen.waitForSelector('td:has-text("noscript iframe is left out on purpose")');
  await screen.click('text=Check the home page for other Google tags');
  await screen.waitForSelector('text=No other Google tag was found');
});

// The update check cannot reach WordPress.org from a test site; nothing else may be logged.
test('no PHP notices', () => assert.deepEqual(debugIssues(site).filter((l) => !l.includes('wp_update_')), []));
