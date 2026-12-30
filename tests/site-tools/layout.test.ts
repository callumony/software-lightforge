/** Layout module: regions, three levels of overrides, collapse, widget bridge, editor panel and permissions. */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { after, before, test } from 'node:test';
import type { Browser, BrowserContext, Page } from 'playwright';
import { REPO_ROOT } from '../../src/paths.ts';
import { adminContext, launchBrowser, openEditor } from '../../src/verify/browser.ts';
import { createSite, debugIssues, destroySite, wpOk, type SiteState } from '../../src/verify/env.ts';

const ID = 't-layout';
const PLUGIN = path.join(REPO_ROOT, 'wp/site-tools');
const PARTS = ['liteforge-site-tools.php', 'includes', 'modules/layout', 'build/admin', 'build/region', 'build/layout-admin', 'build/layout-editor'];
const THEME = 'twentytwentyfive';

let site: SiteState;
let browser: Browser;
let admin: BrowserContext;
let auth: Record<string, string>;
let authorAuth: Record<string, string>;
let pageId = 0;
let otherId = 0;

const region = (slug: string) => `<!-- wp:liteforge/region {"region":"${slug}"} /-->`;
const para = (text: string) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;
const group = (cls: string, inner: string) => `<!-- wp:group {"className":"${cls}","layout":{"type":"default"}} --><div class="wp-block-group ${cls}">${inner}</div><!-- /wp:group -->`;
const TEMPLATE = region('header-utility')
  + group('lfst-layout', group('main-column', region('content-before') + '<!-- wp:post-content /-->' + region('content-after')) + region('sidebar-primary') + region('sidebar-secondary'))
  + group('lfst-footer-columns', region('footer-1') + region('footer-2') + region('footer-3') + region('footer-4'));

async function api(route: string, body?: unknown, headers = auth, method = body === undefined ? 'GET' : 'POST'): Promise<{ status: number; data: any }> {
  const r = await fetch(`${site.url}/wp-json${route}`, { method, headers: { 'Content-Type': 'application/json', ...headers }, body: body === undefined ? undefined : JSON.stringify(body) });
  return { status: r.status, data: await r.json() };
}
async function ok(route: string, body?: unknown): Promise<any> {
  const r = await api(route, body);
  assert.ok(r.status < 300, `${route}: ${r.status} ${JSON.stringify(r.data)}`);
  return r.data;
}
const settings = (values: object) => ok('/liteforge/v1/settings/layout', values);
const part = (slug: string, content: string) => ok('/wp/v2/template-parts', { slug, title: slug, area: 'uncategorized', content });
const appPassword = async (user: string) => ({ Authorization: `Basic ${Buffer.from(`${user}:${await wpOk(site, ['user', 'application-password', 'create', user, 'test', '--porcelain'])}`).toString('base64')}` });

/** Signs in, trying again when a busy machine makes the first dashboard request time out. */
const signIn = () => adminContext(browser, site).catch(() => adminContext(browser, site));

before(async () => {
  site = await createSite({ id: ID });
  const dest = path.join(site.root, 'wp-content/plugins/liteforge-site-tools');
  for (const p of PARTS) fs.cpSync(path.join(PLUGIN, p), path.join(dest, p), { recursive: true });
  // Application passwords need HTTPS outside local environments; the test site is plain HTTP on 127.0.0.1.
  fs.writeFileSync(path.join(site.root, 'wp-content/mu-plugins/test-auth.php'), "<?php add_filter( 'wp_is_application_passwords_available', '__return_true' );");
  await wpOk(site, ['theme', 'activate', THEME]);
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  await wpOk(site, ['user', 'create', 'writer', 'writer@example.test', '--role=author']);
  auth = await appPassword(site.adminUser);
  authorAuth = await appPassword('writer');
  pageId = (await ok('/wp/v2/pages', { title: 'One', status: 'publish', content: para('Page body') })).id;
  otherId = (await ok('/wp/v2/pages', { title: 'Two', status: 'publish', content: para('Other body') })).id;
  await ok(`/wp/v2/templates/${THEME}//page`, { content: TEMPLATE });
  browser = await launchBrowser();
  admin = await signIn();
  admin.setDefaultTimeout(60000);
}, { timeout: 400000 });

after(async () => {
  await browser?.close();
  await destroySite(ID);
});

async function view<T>(fn: (page: Page) => Promise<T>, id = pageId, viewport = { width: 1280, height: 900 }): Promise<T> {
  const ctx = await browser.newContext({ viewport });
  ctx.setDefaultTimeout(60000);
  const page = await ctx.newPage();
  await page.goto(`${site.url}/?page_id=${id}`);
  try { return await fn(page); } finally { await ctx.close(); }
}
const box = async (page: Page, selector: string) => (await page.locator(selector).boundingBox())!;
const bodyClass = (page: Page) => page.evaluate(() => document.body.className);

test('regions without content leave no markup and no gap', async () => {
  await view(async (page) => {
    assert.equal(await page.locator('.lfst-region').count(), 0);
    assert.equal(await page.locator('.lfst-footer-columns').isVisible(), false);
    const [layout, main] = [await box(page, '.lfst-layout'), await box(page, '.main-column')];
    assert.equal(Math.round(main.width), Math.round(layout.width));
    assert.doesNotMatch(await bodyClass(page), /has-lfst-/);
  });
});

test('template parts fill regions: created on the site, shipped by the theme, or blank', async () => {
  await part('sidebar-primary', para('Primary text'));
  await part('content-before', '<!-- wp:group {"layout":{"type":"default"}} --><div class="wp-block-group"><!-- wp:paragraph --><p>&nbsp;</p><!-- /wp:paragraph --></div><!-- /wp:group -->');
  fs.writeFileSync(path.join(site.root, `wp-content/themes/${THEME}/parts/footer-1.html`), para('Theme footer one'));
  await part('footer-3', para('Footer three'));
  // A region placed inside its own part must not loop.
  await part('footer-4', para('Footer four') + region('footer-4'));
  await view(async (page) => {
    assert.equal(await page.locator('.lfst-region').count(), 4);
    assert.equal(await page.locator('aside.lfst-region-sidebar-primary[aria-label="Primary sidebar"]').innerText(), 'Primary text');
    assert.equal(await page.locator('.lfst-region-content-before').count(), 0, 'a part with only blank text collapses');
    assert.equal(await page.locator('.lfst-region-footer-1').innerText(), 'Theme footer one');
    const [main, side] = [await box(page, '.main-column'), await box(page, '.lfst-region-sidebar-primary')];
    assert.ok(side.x >= main.x + main.width, 'right by default');
    assert.equal(Math.round(side.width), 300);
    const [one, three] = [await box(page, '.lfst-region-footer-1'), await box(page, '.lfst-region-footer-3')];
    assert.equal(Math.round(one.y), Math.round(three.y));
    assert.match(await bodyClass(page), /lfst-sidebar-right.*has-lfst-sidebar-primary/);
  });
});

test('the nearest level wins: site, then post type, then page', async () => {
  const state = (id: number) => view(async (page) => {
    const side = page.locator('.lfst-region-sidebar-primary');
    const found = await side.count();
    return {
      side: (await bodyClass(page)).match(/lfst-sidebar-(left|right|none)/)![1],
      width: found ? Math.round((await side.boundingBox())!.width) : 0,
      sticky: found ? await side.evaluate((e) => getComputedStyle(e).position) === 'sticky' : false,
      mobile: found ? (await side.getAttribute('class'))!.match(/is-mobile-(\w+)/)![1] : '',
      footer: await page.locator('.lfst-region-footer-3').count(),
    };
  }, id);

  await settings({ side: 'left', width: '250px', sticky: true, mobile: 'before', hidden: ['footer-3'] });
  assert.deepEqual(await state(pageId), { side: 'left', width: 250, sticky: true, mobile: 'before', footer: 0 });

  await settings({ postTypes: { page: { side: 'right', width: '200px', regions: { 'footer-3': 'show' } } } });
  assert.deepEqual(await state(pageId), { side: 'right', width: 200, sticky: true, mobile: 'before', footer: 1 });

  await ok(`/wp/v2/pages/${pageId}`, { meta: { _lfst_layout: { width: '10rem', sticky: 'off', mobile: 'after', regions: { 'footer-3': 'hide' } } } });
  assert.deepEqual(await state(pageId), { side: 'right', width: 160, sticky: false, mobile: 'after', footer: 0 });
  assert.deepEqual(await state(otherId), { side: 'right', width: 200, sticky: true, mobile: 'before', footer: 1 }, 'other pages keep the post type settings');

  await settings({ side: 'right', postTypes: { page: { side: 'none' } } });
  assert.equal((await state(otherId)).side, 'none');
  assert.equal((await state(otherId)).width, 0);
  await ok(`/wp/v2/pages/${pageId}`, { meta: { _lfst_layout: { side: 'left' } } });
  assert.equal((await state(pageId)).side, 'left', 'a page can bring a sidebar back');

  await ok(`/wp/v2/pages/${pageId}`, { meta: { _lfst_layout: null } });
  const stored = await settings({ side: 'right', width: '300px', sticky: false, mobile: 'after', hidden: [], postTypes: { page: { side: '', regions: { 'footer-1': '' } } } });
  assert.deepEqual(stored.postTypes, [], 'overrides that change nothing are not stored');
});

test('two sidebars take opposite sides, and small screens follow the chosen order', async () => {
  await part('sidebar-secondary', para('Secondary text'));
  await view(async (page) => {
    const [main, one, two] = [await box(page, '.main-column'), await box(page, '.lfst-region-sidebar-primary'), await box(page, '.lfst-region-sidebar-secondary')];
    assert.ok(two.x < main.x && main.x < one.x);
  });
  const phone = { width: 390, height: 844 };
  const order = () => view(async (page) => {
    const [main, side] = [await box(page, '.main-column'), page.locator('.lfst-region-sidebar-primary')];
    if (!(await side.isVisible())) return 'hidden';
    const b = (await side.boundingBox())!;
    assert.ok(b.x >= 0 && b.x + b.width <= 390 && b.width > 300);
    return b.y < main.y ? 'before' : 'after';
  }, pageId, phone);
  for (const mobile of ['before', 'after', 'hidden']) {
    await settings({ mobile });
    assert.equal(await order(), mobile);
  }
  await settings({ mobile: 'after' });
});

test('page settings are protected and validated', async () => {
  const meta = (value: unknown) => ({ meta: { _lfst_layout: value } });
  assert.equal((await api(`/wp/v2/pages/${pageId}`, meta({ side: 'left' }), {})).status, 401);
  assert.equal((await api(`/wp/v2/pages/${pageId}`, meta({ side: 'left' }), authorAuth)).status, 403);
  const own = await api('/wp/v2/posts', { title: 'Mine', status: 'draft', ...meta({ side: 'left' }) }, authorAuth);
  assert.equal(own.status, 201, 'authors can set the layout of their own posts');
  assert.deepEqual(own.data.meta._lfst_layout, { side: 'left' });
  for (const bad of [{ side: 'up' }, { width: '1px;background:url(//evil.test)' }, { regions: { nope: 'show' } }, { extra: 1 }, 'text']) {
    assert.equal((await api(`/wp/v2/pages/${pageId}`, meta(bad))).status, 400, JSON.stringify(bad));
  }
  // Values written past the REST API are cleaned as well.
  await wpOk(site, ['post', 'meta', 'update', String(pageId), '_lfst_layout', '{"width":"1px\\"><script>alert(1)</script>"}', '--format=json']);
  assert.doesNotMatch(await (await fetch(`${site.url}/?page_id=${pageId}`)).text(), /alert\(1\)/);
  await wpOk(site, ['post', 'meta', 'delete', String(pageId), '_lfst_layout']);

  assert.equal((await api('/liteforge/v1/settings/layout', { side: 'left' }, authorAuth)).status, 403);
  assert.equal((await api('/liteforge/v1/settings/layout', { width: 'wide' })).status, 400);
  assert.equal((await api('/liteforge/v1/layout/status', undefined, authorAuth)).status, 403);
  assert.equal((await api('/liteforge/v1/layout/status', undefined, {})).status, 401);
});

test('widget areas: off by default, then a real widget replaces the template part', async () => {
  const source = async (slug: string) => (await ok('/liteforge/v1/layout/status')).regions.find((r: any) => r.slug === slug);
  assert.equal((await source('sidebar-primary')).source, 'part');
  const before = await ok('/wp/v2/sidebars');
  assert.equal(before.some((s: any) => s.id.startsWith('lfst-')), false);

  await settings({ legacyWidgets: true });
  const areas = (await ok('/wp/v2/sidebars')).filter((s: any) => s.id.startsWith('lfst-'));
  assert.equal(areas.length, 9);
  assert.equal((await source('sidebar-primary')).source, 'part', 'an empty widget area does not hide the template part');

  await ok('/wp/v2/widgets', { sidebar: 'lfst-sidebar-primary', id_base: 'block', instance: { raw: { content: para('Widget text') + region('sidebar-primary') } } });
  assert.equal((await source('sidebar-primary')).source, 'widgets');
  assert.equal((await source('sidebar-primary')).widgets, 1);

  // The same through Appearance > Widgets, as a site owner would do it.
  const page = await admin.newPage();
  await page.goto(`${site.url}/wp-admin/widgets.php`, { waitUntil: 'domcontentloaded' });
  assert.ok(await page.locator('#menu-appearance a[href="widgets.php"]').count(), 'Widgets is listed under Appearance');
  await page.waitForFunction(() => (window as any).wp?.data?.select('core/block-editor')?.getBlocks().filter((b: any) => b.name === 'core/widget-area' && b.attributes.id.startsWith('lfst-')).length === 9);
  await page.evaluate(() => (window as any).wp.data.dispatch('core/preferences').set('core/edit-widgets', 'welcomeGuide', false));
  await page.getByRole('button', { name: 'Footer column 2' }).click();
  // A collapsed area has no inner block list yet, and mounting it would discard a block inserted before.
  await page.waitForFunction(() => {
    const s = (window as any).wp.data.select('core/block-editor');
    return s.getBlockListSettings(s.getBlocks().find((b: any) => b.attributes.id === 'lfst-footer-2').clientId);
  });
  await page.evaluate(() => {
    const { blocks, data } = (window as any).wp;
    const area = data.select('core/block-editor').getBlocks().find((b: any) => b.attributes.id === 'lfst-footer-2');
    data.dispatch('core/block-editor').insertBlock(blocks.createBlock('core/paragraph', { content: 'Added on the Widgets screen' }), 0, area.clientId);
  });
  const saved = page.waitForResponse((r) => r.url().includes('/sidebars/lfst-footer-2') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Update', exact: true }).click();
  assert.equal((await saved).status(), 200);
  await page.close();
  assert.equal((await source('footer-2')).source, 'widgets');

  await view(async (p) => {
    const side = p.locator('.lfst-region-sidebar-primary');
    assert.equal((await side.innerText()).trim(), 'Widget text', 'the region inside its own widget renders nothing');
    assert.equal(await side.locator('.widget_block').count(), 1);
    assert.equal((await p.locator('.lfst-region-footer-2').innerText()).trim(), 'Added on the Widgets screen');
  });

  await settings({ legacyWidgets: false });
  await view(async (p) => assert.equal(await p.locator('.lfst-region-sidebar-primary').innerText(), 'Primary text'));
});

test('settings screen: shows what is in use, creates a missing part and saves post type choices', async () => {
  await settings({ legacyWidgets: false });
  const page = await admin.newPage();
  const errors: string[] = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=layout`);
  const row = (slug: string) => page.locator(`tr[data-region="${slug}"]`);
  await row('sidebar-primary').waitFor({ timeout: 30000 });
  assert.match(await row('sidebar-primary').innerText(), /Template part\s+Edited on this site/);
  assert.match(await row('footer-1').innerText(), /From the theme/);
  assert.match(await row('content-after').innerText(), /Nothing\s+Not created/);
  await page.getByRole('button', { name: 'Create template part: After content' }).click();
  const edit = page.getByRole('link', { name: 'Edit template part: After content' });
  await edit.waitFor();
  const href = (await edit.getAttribute('href'))!;

  await page.getByRole('combobox', { name: 'Post type' }).selectOption('page');
  await page.getByRole('combobox', { name: 'Primary sidebar side' }).last().selectOption('left');
  await page.getByRole('button', { name: 'Save post type settings' }).click();
  await page.locator('.components-notice', { hasText: 'Changes saved.' }).first().waitFor();
  assert.deepEqual((await ok('/liteforge/v1/settings/layout')).postTypes, { page: { side: 'left' } });
  await settings({ postTypes: {} });

  await page.goto(href);
  await page.waitForFunction(() => (window as any).wp?.data?.select('core/editor')?.getCurrentPostId()?.endsWith?.('//content-after'), undefined, { timeout: 60000 });
  assert.deepEqual(errors, []);
  await page.close();
});

test('editor: page panel and region block save and reopen cleanly', async () => {
  let page = await openEditor(admin, site, `post.php?post=${pageId}&action=edit`);
  await page.evaluate(() => {
    const { data } = (window as any).wp;
    data.dispatch('core/edit-post').openGeneralSidebar('edit-post/document');
    const panel = 'lfst-layout/lfst-layout';
    if (!data.select('core/editor').isEditorPanelOpened(panel)) data.dispatch('core/editor').toggleEditorPanelOpened(panel);
  });
  const side = page.getByRole('combobox', { name: 'Primary sidebar side' });
  await side.waitFor({ timeout: 30000 });
  await side.selectOption('left');
  await page.getByRole('textbox', { name: 'Sidebar width' }).fill('22');
  await page.getByText('Not saved yet.').waitFor();
  await page.getByRole('textbox', { name: 'Sidebar width' }).fill('220px');
  await page.evaluate(() => {
    const { blocks, data } = (window as any).wp;
    data.dispatch('core/block-editor').insertBlock(blocks.createBlock('liteforge/region', { region: 'footer-1' }));
  });
  const canvas = page.frameLocator('iframe[name="editor-canvas"]');
  await canvas.locator('.wp-block-liteforge-region', { hasText: 'Theme footer one' }).first().waitFor({ timeout: 30000 });
  assert.equal(await page.evaluate(async () => { await (window as any).wp.data.dispatch('core/editor').savePost(); return (window as any).wp.data.select('core/editor').didPostSaveRequestSucceed(); }), true);
  await page.close();

  page = await openEditor(admin, site, `post.php?post=${pageId}&action=edit`);
  await page.waitForFunction(() => (window as any).wp.data.select('core/block-editor').getBlocks().length >= 2, undefined, { timeout: 30000 });
  const reopened = await page.evaluate(() => {
    const { data } = (window as any).wp;
    const list = data.select('core/block-editor').getBlocks();
    return { invalid: list.filter((b: any) => !b.isValid || b.name === 'core/missing').length, regions: list.filter((b: any) => b.name === 'liteforge/region').map((b: any) => b.attributes.region), meta: data.select('core/editor').getEditedPostAttribute('meta')._lfst_layout };
  });
  assert.deepEqual(reopened, { invalid: 0, regions: ['footer-1'], meta: { side: 'left', width: '220px' } });
  await page.close();
  await view(async (p) => assert.match(await bodyClass(p), /lfst-sidebar-left/));
});

test('works the same when a theme carries the code', async () => {
  await wpOk(site, ['plugin', 'deactivate', 'liteforge-site-tools']);
  const theme = path.join(site.root, 'wp-content/themes', (await wpOk(site, ['theme', 'list', '--status=active', '--field=name'])).trim());
  for (const part of PARTS) fs.cpSync(path.join(PLUGIN, part), path.join(theme, 'site-tools', part), { recursive: true });
  fs.appendFileSync(path.join(theme, 'functions.php'), "\nrequire get_template_directory() . '/site-tools/includes/embed.php';\n");
  await settings({ legacyWidgets: true });
  await view(async (page) => {
    assert.equal((await page.locator('.lfst-region-sidebar-primary').innerText()).trim(), 'Widget text');
    assert.match((await page.locator('#liteforge-region-style-css, #liteforge-region-style-inline-css').first().evaluate((e) => e.outerHTML)), /lfst-layout|themes/);
    assert.equal(await page.locator('.lfst-layout').evaluate((e) => getComputedStyle(e).display), 'flex');
  });
});

test('no PHP notices from the module', () => {
  assert.deepEqual(debugIssues(site).filter((l) => /liteforge-site-tools|lfst_/i.test(l)), []);
});
