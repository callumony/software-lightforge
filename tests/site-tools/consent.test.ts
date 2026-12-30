/** Consent module: banner, dialog, storage, gating, withdrawal and permissions in a real browser. */
import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import type { Browser, BrowserContext, Page } from 'playwright';
import { createSite, debugIssues, destroySite, wpOk, type SiteState } from '../../src/verify/env.ts';
import { adminContext, launchBrowser, openEditor } from '../../src/verify/browser.ts';
import { REPO_ROOT } from '../../src/paths.ts';

const AXE = fs.readFileSync(path.join(REPO_ROOT, 'node_modules/axe-core/axe.min.js'), 'utf8');
let site: SiteState, browser: Browser, admin: BrowserContext, screen: Page;

/** Copies only what this test needs, so unfinished work in other modules cannot affect it. */
function install(s: SiteState): void {
  const from = path.join(REPO_ROOT, 'wp/site-tools');
  const to = path.join(s.root, 'wp-content/plugins/liteforge-site-tools');
  for (const p of ['liteforge-site-tools.php', 'includes', 'modules/consent', 'build/admin', 'build/consent-admin', 'build/consent-banner', 'build/consent-settings']) fs.cpSync(path.join(from, p), path.join(to, p), { recursive: true });
}

const api = (p: string, data?: unknown) => screen.evaluate(([url, body]) => (window as any).wp.apiFetch({ path: url, ...(body ? { method: 'POST', data: body } : {}) }).then((r: unknown) => ({ ok: true, r }), (e: any) => ({ ok: false, r: e })), [p, data] as const) as Promise<{ ok: boolean; r: any }>;
const save = async (data: unknown) => { const r = await api('/liteforge/v1/settings/consent', data); assert.ok(r.ok, r.r.message); return r.r; };

const SERVICES = [
  { name: 'Stats <b>x</b>', provider: 'Example', category: 'analytics', purpose: 'Counts visits', cookies: ['_ga', '_ga_*'], duration: '1 year' },
  { name: 'Ads', provider: 'Example Ads', category: 'marketing', purpose: 'Advertising', cookies: ['_ad', 'wordpress_*'], duration: '30 days' },
];

async function visitor(opts: { gpc?: boolean } & Parameters<Browser['newContext']>[0] = {}): Promise<Page> {
  const { gpc, ...rest } = opts;
  const ctx = await browser.newContext(rest);
  if (gpc) await ctx.addInitScript(() => Object.defineProperty(Navigator.prototype, 'globalPrivacyControl', { value: true, configurable: true }));
  const page = await ctx.newPage();
  await page.goto(`${site.url}/gated/`);
  return page;
}
const ran = (p: Page) => p.evaluate(() => (window as any).ran ?? []);
const state = (p: Page) => p.evaluate(() => (window as any).lfstConsent.get());
const cookies = async (p: Page) => (await p.context().cookies()).map((c) => c.name).sort();
const banner = (p: Page) => p.locator('.lfst-consent-banner');
const act = (p: Page, a: string, scope = '.lfst-consent-banner') => p.click(`${scope} [data-lfst-consent-action="${a}"]`);

before(async () => {
  site = await createSite({ id: 't-consent', kadence: false });
  install(site);
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  const gate = (cat: string, name: string) => `<script type="text/plain" data-lfst-consent="${cat}" data-kept="1">(window.ran = window.ran || []).push('${name}' + document.currentScript.dataset.kept); document.cookie = '_${name}=1; path=/'; document.cookie = '_${name}_ABC=1; path=/gated/';</script>`;
  await wpOk(site, ['post', 'create', '--user=1', '--post_type=page', '--post_status=publish', '--post_name=gated', '--post_title=Gated',
    `--post_content=<!-- wp:html --><p>Text</p>${gate('analytics', 'ga')}${gate('marketing', 'ad')}${gate('analytics marketing', 'both')}<!-- /wp:html -->`]);
  await wpOk(site, ['post', 'create', '--user=1', '--post_type=page', '--post_status=publish', '--post_name=block', '--post_title=Block', '--post_content=<!-- wp:liteforge/consent-settings {"label":"Change <i>choice</i>"} /-->']);
  browser = await launchBrowser();
  admin = await adminContext(browser, site);
  screen = await admin.newPage();
  await screen.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=consent`);
  await screen.waitForSelector('.lfst-consent-admin');
});
after(async () => { await browser?.close(); await destroySite('t-consent'); });

test('nothing loads while nothing needs consent, and the owner can always show the banner', async () => {
  const html = await (await fetch(`${site.url}/gated/`)).text();
  assert.doesNotMatch(html, /lfst-consent-template|consent-banner/);
  assert.doesNotMatch(await (await fetch(`${site.url}/block/`)).text(), /lfst-consent-open/);
  await save({ mode: 'consent' });
  assert.match(await (await fetch(`${site.url}/gated/`)).text(), /lfst-consent-template/);
  await save({ mode: 'auto' });
});

test('cookie notice: automatic, dismissible, accessible, remembered, and replaced by the banner when a service is added', async () => {
  const p = await visitor();
  assert.equal(await p.evaluate(() => 'lfstConsent' in window), false);
  await save({ notice_enabled: true, notice_text: 'Only <b>essential</b> cookies.', policy_url: `${site.url}/block/` });
  await p.reload();
  await banner(p).waitFor();
  assert.match(await banner(p).innerText(), /Only\s+essential\s+cookies\./);
  assert.equal(await p.getAttribute('.is-notice a', 'href'), `${site.url}/block/`);
  assert.equal(await p.locator('dialog, .lfst-consent-open').count(), 0);
  await p.evaluate(AXE);
  assert.deepEqual(await p.evaluate(() => (window as any).axe.run('.lfst-consent-banner').then((r: any) => r.violations.map((v: any) => v.id))), []);
  await p.keyboard.press('Tab');
  await p.keyboard.press('Tab');
  await p.keyboard.press('Enter');
  assert.equal(await banner(p).count(), 0);
  assert.deepEqual(await cookies(p), ['lfst_consent']);
  await p.reload();
  await p.waitForFunction(() => (window as any).lfstConsent);
  assert.equal(await banner(p).count(), 0);
  await save({ services: SERVICES });
  await p.reload();
  await banner(p).waitFor();
  assert.equal(await p.locator('.is-notice').count(), 0, 'dismissing the notice does not answer the consent question');
  assert.equal((await state(p)).analytics, false);
  await p.context().close();
});

test('notice and off modes block optional services, and the admin is warned', async () => {
  const p = await visitor();
  await act(p, 'accept');
  await p.waitForFunction(() => (window as any).ran?.length === 3);
  const html = async () => (await fetch(`${site.url}/gated/`)).text();
  const before = await (async () => { await save({ mode: 'notice' }); return html(); })();
  assert.equal(before, await html());
  await p.reload();
  await banner(p).waitFor();
  assert.deepEqual(await ran(p), [], 'an earlier grant does not count while only a notice is shown');
  assert.ok(!(await cookies(p)).includes('_ga'));
  await act(p, 'dismiss');
  assert.equal(await p.evaluate(() => (window as any).lfstConsent.has('analytics')), false);
  assert.deepEqual(await ran(p), []);
  await screen.reload();
  await screen.waitForSelector('.lfst-consent-admin .is-warning:has-text("is not consent"):has-text("Stats x")');
  await save({ mode: 'off' });
  await p.reload();
  assert.equal(await p.locator('#lfst-consent-template').count(), 0);
  assert.deepEqual(await ran(p), []);
  await save({ mode: 'auto', notice_enabled: false, notice_text: '', policy_url: '', services: [] });
  await p.context().close();
});

test('settings reject hostile and unusable input, and need an administrator', async () => {
  const bad = async (data: unknown, message: RegExp) => { const r = await api('/liteforge/v1/settings/consent', data); assert.equal(r.ok, false); assert.match(r.r.message, message); };
  await bad({ color_background: 'red;}', color_text: '#000' }, /hex values/);
  await bad({ color_background: '#ffffff', color_text: '#eeeeee' }, /contrast of 1\.2:1/);
  await bad({ services: [{ name: '', category: 'analytics' }] }, /no name/);
  await bad({ services: [{ name: 'X', category: 'analytics', cookies: ['*'] }] }, /not a usable cookie name/);
  await bad({ services: [{ name: 'X', category: 'other' }] }, /category/);
  await bad({ policy_version: ' ' }, /policy version/);
  for (const [p, method] of [['settings/consent', 'POST'], ['settings/consent', 'GET'], ['consent/status', 'GET']]) assert.equal((await fetch(`${site.url}/wp-json/liteforge/v1/${p}`, { method })).status, 401);
  const saved = await save({ services: SERVICES, banner_title: '<script>alert(1)</script>Choices' });
  assert.equal(saved.banner_title, 'Choices');
  assert.equal(saved.services[0].name, 'Stats x');
  const status = (await api('/liteforge/v1/consent/status')).r;
  assert.deepEqual(status.categories, ['analytics', 'marketing']);
});

test('HTML is identical for every visitor', async () => {
  const get = async (cookie: string) => (await fetch(`${site.url}/gated/`, { headers: { cookie, 'sec-gpc': cookie ? '1' : '0' } })).text();
  assert.equal(await get(''), await get(`lfst_consent=${encodeURIComponent(JSON.stringify({ v: '1', t: Date.now(), c: { analytics: true, marketing: true } }))}`));
});

test('banner: nothing runs before a choice, equal buttons, no layout shift, accessible', async () => {
  const p = await visitor();
  await banner(p).waitFor();
  assert.deepEqual(await ran(p), []);
  assert.deepEqual(await cookies(p), []);
  assert.equal((await state(p)).decided, false);
  const looks = await p.$$eval('.lfst-consent-banner button', (bs) => bs.map((b) => { const s = getComputedStyle(b); const r = b.getBoundingClientRect(); return [s.color, s.backgroundColor, s.fontSize, s.fontWeight, s.borderColor, Math.round(r.width), Math.round(r.height)].join(); }));
  assert.equal(looks.length, 3);
  assert.equal(new Set(looks).size, 1, looks.join(' | '));
  const shift = await p.evaluate(() => new Promise<number>((done) => { let sum = 0; new PerformanceObserver((l) => l.getEntries().forEach((e: any) => { sum += e.value; })).observe({ type: 'layout-shift', buffered: true }); setTimeout(() => done(sum), 300); }));
  // The theme's web font moves its menu by a few pixels. Content pushed by a banner would score far above this.
  assert.ok(shift < 0.001, String(shift));
  await p.evaluate(AXE);
  const axe = (sel: string) => p.evaluate((s) => (window as any).axe.run(s).then((r: any) => r.violations.map((v: any) => v.id)), sel);
  assert.deepEqual(await axe('.lfst-consent-banner'), []);
  await act(p, 'customize');
  await p.waitForTimeout(250);
  assert.deepEqual(await axe('.lfst-consent-dialog'), []);
  assert.equal(await p.isChecked('dialog input[value=analytics]'), false);
  await p.context().close();
});

test('banner fits a small screen and reduced motion has no animation', async () => {
  const p = await visitor({ viewport: { width: 320, height: 480 }, reducedMotion: 'reduce' });
  const box = (await banner(p).boundingBox())!;
  assert.ok(box.x >= 0 && box.x + box.width <= 320 && box.height <= 361);
  assert.equal(await p.evaluate(() => document.documentElement.scrollWidth), 320);
  await act(p, 'customize');
  assert.equal(await p.$eval('dialog', (d) => getComputedStyle(d).animationName), 'none');
  await p.context().close();
});

test('accept runs gated scripts in order, survives a reload and does not ask again', async () => {
  const p = await visitor();
  await p.evaluate(() => { (window as any).seen = []; document.addEventListener('lfst:consent', (e: any) => (window as any).seen.push(['event', e.detail.analytics])); (window as any).lfstConsent.onChange((s: any, b: any) => (window as any).seen.push(['callback', s.analytics, b.analytics])); });
  await act(p, 'accept');
  await p.waitForFunction(() => (window as any).ran?.length === 3);
  assert.deepEqual(await ran(p), ['ga1', 'ad1', 'both1']);
  assert.deepEqual(await p.evaluate(() => (window as any).seen), [['callback', true, false], ['event', true]]);
  assert.equal(await banner(p).count(), 0);
  await p.waitForFunction(() => document.querySelector('[role=status].lfst-consent-sr')!.textContent!.includes('saved'));
  await p.reload();
  await p.waitForFunction(() => (window as any).ran?.length === 3);
  assert.equal(await banner(p).count(), 0);
  const c = (await p.context().cookies()).find((x) => x.name === 'lfst_consent')!;
  assert.equal(c.sameSite, 'Lax');
  const value = JSON.parse(decodeURIComponent(c.value));
  assert.equal(value.v, '1');
  assert.ok(Math.abs(Date.now() - value.t) < 60000);
  assert.ok(Math.abs(c.expires - Date.now() / 1000 - 180 * 86400) < 120);

  // Withdrawal: listed cookies go, protected ones stay, scripts are gone after the automatic reload.
  await p.evaluate(() => { document.cookie = 'wordpress_test=1; path=/'; document.cookie = 'keepme=1; path=/'; });
  assert.ok((await cookies(p)).includes('_ga_ABC'));
  await p.click('.lfst-consent-footer button');
  assert.equal(await p.isChecked('dialog input[value=analytics]'), true);
  await Promise.all([p.waitForNavigation(), act(p, 'reject', 'dialog')]);
  await p.waitForFunction(() => (window as any).lfstConsent?.get().decided);
  assert.deepEqual(await ran(p), []);
  const left = await cookies(p);
  assert.ok(!left.some((n) => /^_(ga|ad)$|^_ga_/.test(n)), left.join());
  assert.ok(left.includes('wordpress_test') && left.includes('keepme'));
  await p.waitForFunction(() => document.querySelector('[role=status].lfst-consent-sr')!.textContent!.includes('saved'));
  await p.context().close();
});

test('reject keeps everything off after a reload; customize allows one category', async () => {
  const p = await visitor();
  await act(p, 'reject');
  await p.reload();
  assert.equal(await banner(p).count(), 0);
  assert.deepEqual(await ran(p), []);
  assert.deepEqual(await cookies(p), ['lfst_consent']);
  await p.click('.lfst-consent-footer button');
  await p.check('dialog input[value=analytics]');
  await act(p, 'save', 'dialog');
  await p.waitForFunction(() => (window as any).ran?.length === 1);
  assert.deepEqual(await ran(p), ['ga1']);
  assert.deepEqual((({ functional, analytics, marketing }) => ({ functional, analytics, marketing }))(await state(p)), { functional: false, analytics: true, marketing: false });
  await p.context().close();
});

test('a new policy version, an expired choice and a damaged cookie all ask again', async () => {
  const p = await visitor();
  await act(p, 'accept');
  await save({ policy_version: '2' });
  await p.reload();
  await banner(p).waitFor();
  assert.deepEqual(await ran(p), []);
  const set = (value: string) => p.context().addCookies([{ name: 'lfst_consent', value, url: site.url }]);
  const at = (days: number) => encodeURIComponent(JSON.stringify({ v: '2', t: Date.now() - days * 86400000, c: { analytics: true, marketing: true } }));
  for (const [value, asks] of [[at(181), true], [at(179), false], [at(-5), true], ['%7Bbroken', true], [encodeURIComponent('{"v":"2","t":1}'), true]] as const) {
    await set(value);
    await p.reload();
    await p.waitForFunction(() => (window as any).lfstConsent);
    assert.equal(await banner(p).count(), asks ? 1 : 0, value);
  }
  await save({ policy_version: '1' });
  await p.context().close();
});

test('keyboard: first in tab order, focus stays in the dialog, Escape returns it', async () => {
  const p = await visitor();
  const focus = () => p.evaluate(() => (document.activeElement as HTMLElement).dataset.lfstConsentAction ?? document.activeElement!.id ?? document.activeElement!.tagName);
  await p.keyboard.press('Tab');
  assert.equal(await focus(), 'accept');
  await p.keyboard.press('Tab');
  await p.keyboard.press('Tab');
  assert.equal(await focus(), 'customize');
  await p.keyboard.press('Enter');
  assert.equal(await focus(), 'lfst-consent-dialog-title');
  for (let i = 0; i < 14; i++) {
    await p.keyboard.press('Tab');
    // The browser may pass through its own toolbar, which reports <body>, but never the page behind the dialog.
    assert.ok(await p.evaluate(() => document.activeElement === document.body || !!document.activeElement!.closest('dialog')));
  }
  await p.keyboard.press('Escape');
  assert.equal(await p.locator('dialog[open]').count(), 0);
  assert.equal(await focus(), 'customize');
  assert.equal((await state(p)).decided, false);
  await p.keyboard.press('Escape');
  assert.equal(await banner(p).count(), 0);
  assert.deepEqual(await ran(p), []);
  assert.equal((await state(p)).decided, false);
  const opener = p.locator('.lfst-consent-footer button');
  await opener.focus();
  await p.keyboard.press('Enter');
  await p.keyboard.press('Escape');
  assert.equal(await opener.evaluate((b) => b === document.activeElement), true);
  await p.context().close();
});

test('Global Privacy Control keeps marketing off even after Accept all', async () => {
  const p = await visitor({ gpc: true });
  await act(p, 'customize');
  assert.equal(await p.isDisabled('dialog input[value=marketing]'), true);
  assert.equal(await p.isVisible('[data-lfst-consent-gpc]'), true);
  await act(p, 'accept', 'dialog');
  await p.waitForFunction(() => (window as any).ran?.length);
  assert.deepEqual(await ran(p), ['ga1']);
  await save({ services: [SERVICES[1]] });
  await p.context().clearCookies();
  await p.reload();
  assert.equal(await banner(p).count(), 0, 'the signal already answers the only question');
  assert.deepEqual(await ran(p), []);
  await save({ services: SERVICES });
  await p.context().close();
});

test('withdrawing in one tab stops the other', async () => {
  const a = await visitor();
  await act(a, 'accept');
  const b = await a.context().newPage();
  await b.goto(`${site.url}/gated/`);
  await b.click('.lfst-consent-footer button');
  await Promise.all([b.waitForNavigation(), act(b, 'reject', 'dialog')]);
  await Promise.all([a.waitForNavigation(), a.evaluate(() => document.dispatchEvent(new Event('visibilitychange')))]);
  await a.waitForFunction(() => (window as any).lfstConsent);
  assert.deepEqual(await ran(a), []);
  await a.context().close();
});

test('block replaces the footer link, escapes its label and opens the dialog; editor accepts it', async () => {
  const p = await (await browser.newContext()).newPage();
  await p.goto(`${site.url}/block/`);
  assert.equal(await p.locator('.lfst-consent-open').count(), 1);
  assert.equal(await p.locator('.lfst-consent-footer').count(), 0);
  assert.equal(await p.textContent('.lfst-consent-open'), 'Change <i>choice</i>');
  await act(p, 'reject');
  await p.click('.lfst-consent-open');
  assert.equal(await p.locator('dialog[open]').count(), 1);
  await p.context().close();
  const id = await wpOk(site, ['post', 'list', '--post_type=page', '--name=block', '--field=ID']);
  const editor = await openEditor(admin, site, `post.php?post=${id}&action=edit`);
  await editor.waitForFunction(() => (window as any).wp.data.select('core/block-editor').getBlocks().length === 1);
  assert.deepEqual(await editor.evaluate(() => (window as any).wp.data.select('core/block-editor').getBlocks().map((b: any) => [b.name, b.isValid])), [['liteforge/consent-settings', true]]);
  await editor.close();
});

test('admin panel edits services and reports errors', async () => {
  await screen.reload();
  await screen.waitForSelector('.lfst-consent-admin table');
  await screen.click('text=Add a service');
  const last = screen.locator('.lfst-consent-service').last();
  await screen.click('.lfst-form button[type=submit]');
  await screen.waitForSelector('.lfst-panel > .components-notice.is-error');
  assert.match((await screen.textContent('.lfst-panel > .components-notice.is-error'))!, /Service 3 has no name/);
  await last.getByLabel('Name', { exact: true }).fill('Maps');
  await last.getByLabel('Category').selectOption('functional');
  await last.getByLabel('Cookies, one per line').fill('map_a\nmap_b\n');
  await screen.click('.lfst-form button[type=submit]');
  await screen.waitForSelector('.lfst-consent-admin td:has-text("map_a, map_b")');
});

// The update check cannot reach WordPress.org from a test site; nothing else may be logged.
test('no PHP notices', () => assert.deepEqual(debugIssues(site).filter((l) => !l.includes('wp_update_')), []));
