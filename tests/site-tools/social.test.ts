import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { parse } from 'parse5';
import type { Browser, BrowserContext } from 'playwright';
import sharp from 'sharp';
import { REPO_ROOT } from '../../src/paths.ts';
import { adminContext, blockExternal, launchBrowser } from '../../src/verify/browser.ts';
import { createSite, debugIssues, destroySite, wpOk, type SiteState } from '../../src/verify/env.ts';

const TITLE = `Rye & "wheat" + 100% <b>`;
let site: SiteState;
let browser: Browser;
let admin: BrowserContext;
let ids: Record<string, number>;
let evals = 0;

async function php(code: string): Promise<string> {
  const file = path.join(site.dir, `eval-${evals++}.php`);
  fs.writeFileSync(file, `<?php ${code}`);
  return wpOk(site, ['eval-file', file]);
}
const settings = (id: string, values: object) => php(`$r = Liteforge\\SiteTools\\Settings::update( Liteforge\\SiteTools\\Plugin::module( '${id}' ), json_decode( '${JSON.stringify(values)}', true ) ); echo is_wp_error( $r ) ? 'ERROR ' . $r->get_error_message() : 'ok';`);
async function meta(url: string): Promise<Record<string, string[]>> {
  const out: Record<string, string[]> = {};
  const walk = (n: any): void => {
    const a = Object.fromEntries((n.attrs ?? []).map((x: any) => [x.name, x.value]));
    if (n.tagName === 'meta' && (a.name || a.property)) (out[a.property ?? a.name] ??= []).push(a.content);
    for (const c of n.childNodes ?? []) walk(c);
  };
  walk(parse(await (await fetch(site.url + url)).text()));
  return out;
}

before(async () => {
  site = await createSite({ id: 't-social', kadence: false });
  const src = path.join(REPO_ROOT, 'wp/site-tools');
  const dest = path.join(site.root, 'wp-content/plugins/liteforge-site-tools');
  for (const f of ['liteforge-site-tools.php', 'includes', 'modules/seo', 'modules/social', ...fs.readdirSync(path.join(src, 'build')).filter((d) => /^(admin$|seo-|social-)/.test(d)).map((d) => `build/${d}`)]) {
    fs.cpSync(path.join(src, f), path.join(dest, f), { recursive: true });
  }
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  const image = async (name: string, width: number, height: number) => {
    const file = path.join(site.dir, name);
    await sharp({ create: { width, height, channels: 3, background: '#a63' } }).webp().toFile(file);
    return Number(await wpOk(site, ['media', 'import', file, `--alt=${name} alt`, '--porcelain']));
  };
  const [wide, square] = [await image('wide.webp', 1200, 630), await image('square.webp', 400, 400)];
  const share = '<!-- wp:liteforge/share {"networks":["facebook","x","linkedin","pinterest","reddit","whatsapp","bluesky","mastodon","email","copy","native"],"mastodonServer":"evil.example/x?"} /-->';
  ids = JSON.parse(await php(`
    $p = fn( $a ) => wp_insert_post( wp_slash( $a ) + array( 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => 1 ), true );
    $ids = array( 'wide' => ${wide}, 'square' => ${square} );
    $ids['rye'] = $p( array( 'post_title' => base64_decode( '${Buffer.from(TITLE.replace('<b>', '&lt;b&gt;')).toString('base64')}' ), 'post_name' => 'rye', 'post_content' => '<!-- wp:paragraph --><p>Dense loaf.</p><!-- /wp:paragraph -->${share}' ) );
    $ids['empty'] = $p( array( 'post_title' => 'Empty', 'post_name' => 'empty', 'post_type' => 'page', 'post_content' => '<!-- wp:liteforge/share {"networks":["native"],"display":"icon"} /-->' ) );
    set_post_thumbnail( $ids['rye'], ${square} );
    echo wp_json_encode( $ids );`));
  browser = await launchBrowser();
  // The first admin page compiles WordPress and can outlast the navigation timeout on a busy machine.
  admin = await adminContext(browser, site).catch(() => adminContext(browser, site));
});
after(async () => {
  await browser?.close();
  await destroySite('t-social');
});

test('site defaults are managed on one screen', async () => {
  const page = await admin.newPage();
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=social`);
  await page.getByRole('button', { name: 'Choose image' }).click();
  const library = page.getByRole('tab', { name: 'Media Library' });
  await library.click();
  await page.locator(`.attachment[data-id="${ids.wide}"]`).click();
  await page.getByRole('button', { name: 'Use this image' }).click();
  await page.locator('.lfst-image img').waitFor();
  await page.getByRole('textbox', { name: 'Default title suffix' }).fill('| Bakery');
  await page.getByRole('textbox', { name: 'Default description' }).fill('Bread & more');
  await page.getByRole('textbox', { name: 'X username' }).fill('https://x.com/bakery');
  await page.getByRole('textbox', { name: 'Facebook app ID (optional)' }).fill('123abc');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.getByText('The Facebook app ID contains only numbers.').first().waitFor();
  await page.getByRole('textbox', { name: 'Facebook app ID (optional)' }).fill('123');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.getByText('Changes saved.').first().waitFor();
  assert.equal(await page.getByRole('textbox', { name: 'X username' }).inputValue(), 'bakery');
  await page.close();
  assert.match(await settings('social', { locale: 'english' }), /^ERROR Enter the language and region like this: en_US\./);
  assert.match(await settings('social', { x_handle: 'not a handle' }), /^ERROR Enter the X username/);
  assert.match(await settings('social', { default_image: ids.rye }), /^ERROR Choose a JPEG/);
});

test('metadata per page type, with fallbacks', async () => {
  let m = await meta('/rye/');
  assert.deepEqual(m['og:title'], [`${TITLE} | Bakery`]);
  assert.deepEqual([m['og:type'], m['og:description'], m['og:url'], m['og:locale'], m['fb:app_id'], m['twitter:site']], [['article'], ['Dense loaf.'], [`${site.url}/rye/`], ['en_US'], ['123'], ['@bakery']]);
  assert.match(m['og:image']?.[0] ?? '', /square.*\.webp$/);
  assert.deepEqual([m['og:image:width'], m['og:image:type'], m['og:image:alt'], m['twitter:card']], [['400'], ['image/webp'], ['square.webp alt'], ['summary']]);
  assert.match(m['article:published_time']?.[0] ?? '', /^\d{4}-\d\d-\d\dT.*\+00:00$/);

  m = await meta('/empty/');
  assert.deepEqual([m['og:type'], m['og:description'], m['twitter:card']], [['website'], ['Bread & more'], ['summary_large_image']]);
  assert.match(m['og:image']?.[0] ?? '', /wide.*\.webp$/);
  assert.equal(m['article:published_time'], undefined);

  m = await meta('/');
  assert.deepEqual([m['og:title'], m['og:url']], [['Liteforge verification'], [`${site.url}/`]]);
  assert.deepEqual((await meta('/author/lfadmin/'))['og:type'], ['profile']);
  assert.equal((await meta('/none/'))['og:title'], undefined);
});

test('SEO values are used while that module is on and ignored while it is off', async () => {
  await php(`do_action( 'lfst_import_seo', ${ids.empty}, array( 'title' => 'SEO title', 'description' => 'SEO text', 'canonical' => 'https://example.com/main', 'social_image_id' => ${ids.square} ) );`);
  let m = await meta('/empty/');
  assert.deepEqual([m['og:title'], m['og:description'], m['og:url'], m['twitter:card']], [['SEO title'], ['SEO text'], ['https://example.com/main'], ['summary']]);
  await php(`do_action( 'lfst_import_seo', ${ids.empty}, array( 'social_title' => '"><script>alert(1)</script>Social', 'social_description' => 'Social "text"' ) );`);
  m = await meta('/empty/');
  assert.deepEqual([m['og:title'], m['twitter:title'], m['og:description']], [['">Social'], ['">Social'], ['Social "text"']]);

  await php(`Liteforge\\SiteTools\\Plugin::set_enabled( array( 'social' ) );`);
  m = await meta('/empty/');
  assert.deepEqual([m['og:title'], m['og:description'], m['og:url'], m.description], [['Empty | Bakery'], ['Bread & more'], [`${site.url}/empty/`], undefined]);
  await php(`Liteforge\\SiteTools\\Plugin::set_enabled( array( 'seo', 'social' ) );`);
  await php(`do_action( 'lfst_import_seo', ${ids.empty}, array( 'canonical' => '' ) );`);
});

test('settings reject visitors without permission', async () => {
  const url = `${site.url}/wp-json/liteforge/v1/settings/social`;
  assert.equal((await fetch(url)).status, 401);
  assert.equal((await fetch(url, { method: 'POST', headers: { 'content-type': 'application/json' }, body: '{"x_handle":"evil"}' })).status, 401);
});

test('share links are encoded, labelled and make no requests', async () => {
  const ctx = await browser.newContext({ permissions: ['clipboard-read', 'clipboard-write'] });
  const external = await blockExternal(ctx);
  const page = await ctx.newPage();
  await page.goto(`${site.url}/rye/`);
  const links = await page.locator('.wp-block-liteforge-share a').evaluateAll((all) => all.map((a) => ({ href: (a as HTMLAnchorElement).getAttribute('href')!, rel: (a as HTMLAnchorElement).rel, target: (a as HTMLAnchorElement).target })));
  const url = `${site.url}/rye/`;
  const title = `${TITLE} | Bakery`;
  const parsed = links.map((l) => new URL(l.href));
  assert.deepEqual(parsed.map((u) => u.host || u.protocol), ['www.facebook.com', 'x.com', 'www.linkedin.com', 'www.pinterest.com', 'www.reddit.com', 'wa.me', 'bsky.app', 'mastodon.social', 'mailto:']);
  const q = (i: number) => Object.fromEntries(new URLSearchParams(parsed[i]!.search.replaceAll('+', '%2B')));
  assert.deepEqual(q(0), { u: url });
  assert.deepEqual(q(1), { url, text: title });
  assert.deepEqual(q(2), { url });
  assert.equal(q(3).url, url);
  assert.match(q(3).media ?? '', /square.*\.webp$/);
  assert.deepEqual(q(4), { url, title });
  for (const i of [5, 6, 7]) assert.deepEqual(q(i), { text: `${title} ${url}` });
  assert.deepEqual(q(8), { subject: title, body: `${title} ${url}` });
  for (const l of links.slice(0, 8)) assert.deepEqual([l.target, l.rel], ['_blank', 'noopener noreferrer nofollow']);
  await page.getByRole('link', { name: 'Share on Facebook (opens in a new tab)' }).waitFor();
  await page.getByRole('link', { name: 'Share by Email' }).waitFor();
  // The theme shows an avatar from Gravatar; the block must add nothing.
  assert.deepEqual(external.filter((u) => !u.includes('gravatar.com')), []);

  // Copy link, by keyboard, with the result announced.
  const status = page.locator('.lfst-share__status[role=status]');
  assert.equal(await status.textContent(), '');
  await page.getByRole('button', { name: 'Copy link' }).focus();
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.querySelector('.lfst-share__status')!.textContent === 'Link copied.');
  assert.equal(await page.evaluate(() => navigator.clipboard.readText()), url);

  // A refused copy shows the address instead of claiming success.
  await page.evaluate(() => { navigator.clipboard.writeText = () => Promise.reject(new Error('no')); document.execCommand = () => false; });
  await page.getByRole('button', { name: 'Copy link' }).click();
  await page.waitForFunction((u) => document.querySelector('.lfst-share__status')!.textContent === `The link could not be copied. Copy this address: ${u}`, url);
  await ctx.close();
});

test('device sharing falls back to copying, and nothing dead shows without JavaScript', async () => {
  const open = async (init: string, js = true) => {
    const ctx = await browser.newContext({ permissions: ['clipboard-read', 'clipboard-write'], javaScriptEnabled: js });
    await ctx.addInitScript(init);
    const page = await ctx.newPage();
    await page.goto(`${site.url}/empty/`);
    return page;
  };
  const native = await open(`Object.defineProperty(Navigator.prototype, 'share', { configurable: true, value: async (d) => { window.shared = d; } })`);
  await native.getByRole('button', { name: 'Share', exact: true }).click();
  assert.deepEqual(await native.evaluate(() => (window as any).shared), { title: `">Social`, url: `${site.url}/empty/` });
  await native.context().close();
  const fallback = await open(`Object.defineProperty(Navigator.prototype, 'share', { configurable: true, value: undefined })`);
  await fallback.getByRole('button', { name: 'Copy link' }).click();
  await fallback.getByText('Link copied.').waitFor();
  await fallback.context().close();
  const plain = await open('', false);
  assert.equal(await plain.getByRole('button', { name: /Share|Copy/ }).count(), 0);
  await plain.context().close();
});

test('the block looks right and passes axe', async () => {
  const ctx = await browser.newContext({ viewport: { width: 700, height: 900 } });
  const page = await ctx.newPage();
  await page.goto(`${site.url}/rye/`);
  if (process.env.LITEFORGE_SHOTS) await page.locator('.wp-block-liteforge-share').screenshot({ path: path.join(process.env.LITEFORGE_SHOTS, 'share.png') });
  await page.addScriptTag({ path: path.join(REPO_ROOT, 'node_modules/axe-core/axe.min.js') });
  const violations = await page.evaluate(async () => (await (window as any).axe.run('.wp-block-liteforge-share')).violations.map((v: any) => v.id));
  assert.deepEqual(violations, []);
  await ctx.close();
});

test('works the same when a theme carries the code', async () => {
  const theme = path.join(site.root, 'wp-content/themes', await wpOk(site, ['option', 'get', 'template']));
  await wpOk(site, ['plugin', 'deactivate', 'liteforge-site-tools']);
  fs.cpSync(path.join(site.root, 'wp-content/plugins/liteforge-site-tools'), path.join(theme, 'site-tools'), { recursive: true });
  fs.appendFileSync(path.join(theme, 'functions.php'), "\nrequire_once __DIR__ . '/site-tools/includes/embed.php';\n");
  assert.deepEqual((await meta('/rye/'))['og:title'], [`${TITLE} | Bakery`]);
  const html = await (await fetch(`${site.url}/rye/`)).text();
  const script = /src="([^"]+social-share\/view\.js[^"]*)"/.exec(html)?.[1];
  assert.match(script ?? '', /themes\/[a-z]+\/site-tools\/build/);
  assert.equal((await fetch(script!)).status, 200);
  const page = await admin.newPage();
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=social`);
  await page.getByRole('button', { name: 'Replace image' }).waitFor();
  assert.equal(await page.locator('#lfst-admin', { hasText: 'Site Tools' }).count(), 0);
  await page.close();
});

test('no PHP notices were logged', () => assert.deepEqual(debugIssues(site).filter((l) => !l.includes('wp_update_plugins()')), []));
