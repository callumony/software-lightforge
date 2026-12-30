import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { parse } from 'parse5';
import type { Browser, BrowserContext, Page } from 'playwright';
import { REPO_ROOT } from '../../src/paths.ts';
import { adminContext, launchBrowser, openEditor } from '../../src/verify/browser.ts';
import { createSite, debugIssues, destroySite, wpOk, type SiteState } from '../../src/verify/env.ts';

const HOSTILE = `"><script>alert(1)</script>' onload=x`;
let site: SiteState;
let browser: Browser;
let admin: BrowserContext;
let ids: Record<string, number>;

/** Copies only the modules under test, so unfinished modules cannot affect the result. */
function installPlugin(): void {
  const src = path.join(REPO_ROOT, 'wp/site-tools');
  const dest = path.join(site.root, 'wp-content/plugins/liteforge-site-tools');
  for (const f of ['liteforge-site-tools.php', 'includes', 'modules/seo', 'modules/social', ...fs.readdirSync(path.join(src, 'build')).filter((d) => /^(admin$|seo-|social-)/.test(d)).map((d) => `build/${d}`)]) {
    fs.cpSync(path.join(src, f), path.join(dest, f), { recursive: true });
  }
}

const muDir = () => path.join(site.root, 'wp-content/mu-plugins');
let evals = 0;
async function php(code: string): Promise<string> {
  const file = path.join(site.dir, `eval-${evals++}.php`);
  fs.writeFileSync(file, `<?php ${code}`);
  return wpOk(site, ['eval-file', file]);
}

interface Head { titles: string[]; meta: Record<string, string[]>; canonical: string[]; robots: string; html: string; status: number; headers: Headers }
async function head(url: string): Promise<Head> {
  const res = await fetch(url.startsWith('http') ? url : site.url + url);
  const html = await res.text();
  const out: Head = { titles: [], meta: {}, canonical: [], robots: '', html, status: res.status, headers: res.headers };
  const walk = (n: any): void => {
    const a = Object.fromEntries((n.attrs ?? []).map((x: any) => [x.name, x.value]));
    if (n.tagName === 'title' && n.namespaceURI?.endsWith('xhtml')) out.titles.push(n.childNodes[0]?.value ?? '');
    if (n.tagName === 'meta' && (a.name || a.property)) (out.meta[a.property ?? a.name] ??= []).push(a.content);
    if (n.tagName === 'link' && a.rel === 'canonical') out.canonical.push(a.href);
    for (const c of n.childNodes ?? []) walk(c);
  };
  walk(parse(html));
  out.robots = out.meta.robots?.[0] ?? '';
  return out;
}
const settings = (id: string, values: object) => php(`$r = Liteforge\\SiteTools\\Settings::update( Liteforge\\SiteTools\\Plugin::module( '${id}' ), json_decode( '${JSON.stringify(values)}', true ) ); echo is_wp_error( $r ) ? 'ERROR ' . $r->get_error_message() : 'ok';`);

before(async () => {
  site = await createSite({ id: 't-seo', kadence: false });
  installPlugin();
  fs.writeFileSync(path.join(muDir(), 'books.php'), `<?php add_action( 'init', function () { register_post_type( 'book', array( 'public' => true, 'has_archive' => true, 'show_in_rest' => true, 'label' => 'Books', 'supports' => array( 'title', 'editor' ) ) ); } );`);
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  ids = JSON.parse(await php(`
    update_option( 'blogdescription', 'Fresh bread daily' );
    update_user_meta( 1, 'description', 'Bakes and writes.' );
    $p = fn( $a ) => wp_insert_post( $a + array( 'post_status' => 'publish', 'post_type' => 'page', 'post_author' => 1 ), true );
    $cat = wp_insert_term( 'Recipes & tips', 'category', array( 'description' => 'How to <b>bake</b>.' ) )['term_id'];
    $sub = wp_insert_term( 'Rye', 'category', array( 'parent' => $cat ) )['term_id'];
    $ids = array( 'cat' => $cat );
    $ids['about'] = $p( array( 'post_title' => 'About & us', 'post_name' => 'about', 'post_content' => '<!-- wp:heading --><h2>Heading</h2><!-- /wp:heading --><!-- wp:paragraph --><p>We bake bread every morning.</p><!-- /wp:paragraph -->' ) );
    $ids['team'] = $p( array( 'post_title' => 'Team', 'post_name' => 'team', 'post_parent' => $ids['about'], 'post_content' => 'One<!--nextpage-->Two' ) );
    $ids['custom'] = $p( array( 'post_title' => 'Custom', 'post_name' => 'custom' ) );
    $ids['hidden'] = $p( array( 'post_title' => 'Hidden', 'post_name' => 'hidden' ) );
    $ids['elsewhere'] = $p( array( 'post_title' => 'Elsewhere', 'post_name' => 'elsewhere' ) );
    $ids['secret'] = $p( array( 'post_title' => 'Secret', 'post_name' => 'secret', 'post_password' => 'x', 'post_content' => '<p>Private recipe text</p>' ) );
    $ids['draft'] = $p( array( 'post_title' => 'Draft', 'post_status' => 'draft' ) );
    $ids['post'] = $p( array( 'post_title' => 'Rye bread', 'post_name' => 'rye', 'post_type' => 'post', 'post_excerpt' => 'A dense loaf.', 'post_category' => array( $sub ), 'post_date' => '2024-03-05 10:00:00' ) );
    $ids['book'] = $p( array( 'post_title' => 'Baking book', 'post_name' => 'baking', 'post_type' => 'book' ) );
    wp_create_user( 'contrib', 'contrib-pass', 'c@example.test' ); ( new WP_User( get_user_by( 'login', 'contrib' )->ID ) )->set_role( 'contributor' );
    flush_rewrite_rules();
    echo wp_json_encode( $ids );`));
  browser = await launchBrowser();
  // The first admin page compiles WordPress and can outlast the navigation timeout on a busy machine.
  admin = await adminContext(browser, site).catch(() => adminContext(browser, site));
});
after(async () => {
  await browser?.close();
  await destroySite('t-seo');
});

test('each page type prints one title, description, canonical and robots tag', async () => {
  const cases: [string, string, string | undefined, string | undefined][] = [
    ['/', 'Liteforge verification - Fresh bread daily', 'Fresh bread daily', '/'],
    ['/about/', 'About & us - Liteforge verification', 'We bake bread every morning.', '/about/'],
    ['/about/team/2/', 'Team - Page 2 - Liteforge verification', 'One Two', '/about/team/2/'],
    ['/rye/', 'Rye bread - Liteforge verification', 'A dense loaf.', '/rye/'],
    ['/book/', 'Books - Liteforge verification', undefined, '/book/'],
    ['/book/baking/', 'Baking book - Liteforge verification', undefined, '/book/baking/'],
    ['/category/recipes-tips/', 'Recipes & tips - Liteforge verification', 'How to bake.', '/category/recipes-tips/'],
    ['/author/lfadmin/', 'lfadmin - Liteforge verification', 'Bakes and writes.', '/author/lfadmin/'],
    ['/2024/03/', 'March 2024 - Liteforge verification', undefined, '/2024/03/'],
    ['/?s=rye', 'Search results for “rye” - Liteforge verification', undefined, undefined],
    ['/missing-page/', 'Page not found - Liteforge verification', undefined, undefined],
  ];
  for (const [url, title, description, canonical] of cases) {
    const h = await head(url);
    assert.deepEqual(h.titles, [title], url);
    assert.deepEqual(h.meta.description, description === undefined ? undefined : [description], `${url} description`);
    assert.deepEqual(h.canonical, canonical === undefined ? [] : [site.url + canonical], `${url} canonical`);
    assert.equal(h.meta.robots?.length, 1, `${url} robots`);
    assert.equal(/noindex/.test(h.robots), url.includes('?s='), `${url} noindex`);
  }
  assert.equal((await head('/missing-page/')).status, 404);
  const secret = await head('/secret/');
  assert.equal(secret.meta.description, undefined);
  assert.ok(!secret.html.includes('Private recipe'));
});

test('templates apply, overrides win, and hostile values are escaped', async () => {
  assert.equal(await settings('seo', { separator: '|', templates: { 'post_type:page': { title: '%title% %sep% Bakery', description: 'About %title%: %excerpt%' }, search: { title: '%search% found' } } }), 'ok');
  let h = await head('/about/');
  assert.deepEqual(h.titles, ['About & us | Bakery']);
  assert.deepEqual(h.meta.description, ['About About & us: We bake bread every morning.']);
  // A visitor's search words are data, not a template.
  h = await head(`/?s=${encodeURIComponent('%sitename% "a" &lt;/title> <img src=x onerror=alert(1)>')}`);
  assert.deepEqual(h.titles, ['%sitename% "a" </title> found']);
  assert.ok(!h.html.includes('<img src=x'));

  await php(`update_post_meta( ${ids.custom}, 'lfst_seo_title', 'Own title 50% off' ); update_post_meta( ${ids.custom}, 'lfst_seo_description', 'Own description' ); update_post_meta( ${ids.custom}, 'lfst_seo_canonical', '/about/' ); update_post_meta( ${ids.custom}, 'lfst_seo_nofollow', true );`);
  h = await head('/custom/');
  assert.deepEqual([h.titles, h.meta.description, h.canonical], [['Own title 50% off'], ['Own description'], [`${site.url}/about/`]]);
  assert.match(h.robots, /nofollow/);
  assert.equal(await php(`echo wp_get_canonical_url( ${ids.custom} );`), `${site.url}/about/`);

  // Write past the sanitizers to prove output escaping on its own.
  await php(`global $wpdb; foreach ( array( 'title', 'description', 'canonical' ) as $k ) { $wpdb->update( $wpdb->postmeta, array( 'meta_value' => base64_decode( '${Buffer.from(HOSTILE).toString('base64')}' ) ), array( 'post_id' => ${ids.custom}, 'meta_key' => 'lfst_seo_' . $k ) ); }`);
  h = await head('/custom/');
  assert.deepEqual(h.titles, [HOSTILE]);
  assert.deepEqual(h.meta.description, [HOSTILE]);
  assert.ok(!h.html.includes('<script>alert(1)'));
  // And the sanitizers on their own.
  await php(`update_post_meta( ${ids.custom}, 'lfst_seo_title', wp_slash( base64_decode( '${Buffer.from(HOSTILE).toString('base64')}' ) ) ); update_post_meta( ${ids.custom}, 'lfst_seo_canonical', 'javascript:alert(1)' );`);
  assert.equal(await php(`echo get_post_meta( ${ids.custom}, 'lfst_seo_title', true ) . '~' . get_post_meta( ${ids.custom}, 'lfst_seo_canonical', true );`), `">' onload=x~`);

  assert.match(await settings('seo', { templates: { home: { title: '%titel%' } } }), /^ERROR %titel% is not a template variable\. Use one of these: %sep%, %title%/);
  assert.match(await settings('seo', { templates: { 'evil key': { title: 'x' } } }), /^ERROR/);
  assert.equal(await settings('seo', { separator: '-', templates: {} }), 'ok');
});

test('noindexed content and foreign canonicals leave the sitemap', async () => {
  const pages = async () => (await head('/wp-sitemap-posts-page-1.xml')).html;
  assert.match(await pages(), /\/hidden\/<[\s\S]*\/elsewhere\/</);
  await php(`update_post_meta( ${ids.hidden}, 'lfst_seo_noindex', true ); update_post_meta( ${ids.elsewhere}, 'lfst_seo_canonical', 'https://other.example/page' ); update_post_meta( ${ids.about}, 'lfst_seo_canonical', get_permalink( ${ids.about} ) );`);
  const xml = await pages();
  assert.ok(!xml.includes('/hidden/') && !xml.includes('/elsewhere/'));
  assert.ok(xml.includes('/about/<') && xml.includes('/about/team/'));
  const hidden = await head('/hidden/');
  assert.match(hidden.robots, /noindex/);
  assert.deepEqual(hidden.canonical, []);
  assert.deepEqual((await head('/elsewhere/')).canonical, ['https://other.example/page']);

  assert.equal(await settings('seo', { templates: { 'post_type:book': { noindex: true }, 'taxonomy:category': { noindex: true }, author: { noindex: true } } }), 'ok');
  const index = (await head('/wp-sitemap.xml')).html;
  assert.ok(index.includes('posts-page') && !/posts-book|taxonomies-category|users/.test(index), index);
  for (const url of ['/book/baking/', '/category/recipes-tips/', '/author/lfadmin/']) assert.match((await head(url)).robots, /noindex/, url);
  await settings('seo', { templates: {} });
});

test('another SEO plugin keeps ownership, and choosing Site Tools replaces its tags', async () => {
  const dir = path.join(site.root, 'wp-content/plugins/wordpress-seo');
  fs.mkdirSync(dir, { recursive: true });
  fs.writeFileSync(path.join(dir, 'wp-seo.php'), `<?php
/* Plugin Name: Fake Yoast */
define( 'WPSEO_VERSION', '99' );
add_filter( 'wp_sitemaps_enabled', '__return_false' );
add_filter( 'pre_get_document_title', fn() => 'Yoast title', 15 );
add_action( 'wp_head', function () {
  remove_action( 'wp_head', 'rel_canonical' );
  remove_action( 'wp_head', '_wp_render_title_tag', 1 );
  remove_action( 'wp_head', '_block_template_render_title_tag', 1 );
}, -9999 );
add_action( 'wp_head', function () { ?>
<title>Yoast title</title>
<script>var a = '<meta name="description" content="in script">';</script>
<meta name="description" content="Yoast > description" />
<link rel="canonical" href="https://yoast.example/" />
<meta property="og:title" content="Yoast og" />
<meta name="twitter:card" content="yoast" />
<?php }, 1 );`);
  await wpOk(site, ['plugin', 'activate', 'wordpress-seo']);
  let h = await head('/about/');
  assert.deepEqual([h.titles, h.meta.description, h.canonical, h.meta['og:title'], h.meta['twitter:card']], [['Yoast title'], ['Yoast > description'], ['https://yoast.example/'], ['Yoast og'], ['yoast']]);
  assert.equal(h.meta['og:url'], undefined);

  const page = await admin.newPage();
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=seo`);
  await page.getByText('Yoast SEO is active and controls this').first().waitFor();
  assert.equal(await page.getByText('Yoast SEO is active and controls this').count(), 5);
  await page.close();

  assert.equal(await settings('seo', { output_title: 'site-tools', output_description: 'site-tools', output_canonical: 'site-tools', output_robots: 'site-tools', output_sitemap: 'site-tools' }), 'ok');
  assert.equal(await settings('social', { output_open_graph: 'site-tools', output_x_card: 'site-tools' }), 'ok');
  h = await head('/about/');
  assert.deepEqual([h.titles, h.meta.description, h.canonical, h.meta['og:title'], h.meta['twitter:card'], h.meta.robots?.length], [['About & us - Liteforge verification'], ['We bake bread every morning.'], [`${site.url}/about/`], ['About & us'], ['summary'], 1]);
  assert.ok(h.html.includes(`var a = '<meta name="description" content="in script">'`));
  assert.equal((await head('/wp-sitemap.xml')).status, 200);

  await wpOk(site, ['plugin', 'deactivate', 'wordpress-seo']);
  await settings('seo', { output_title: 'auto', output_description: 'off', output_canonical: 'auto', output_robots: 'auto', output_sitemap: 'auto' });
  await settings('social', { output_open_graph: 'auto', output_x_card: 'auto' });
  assert.equal((await head('/about/')).meta.description, undefined);
  await settings('seo', { output_description: 'auto' });

  // A plugin that is not on the known list is caught while the page renders.
  const unknown = path.join(muDir(), 'unknown.php');
  fs.writeFileSync(unknown, `<?php add_action( 'wp_head', function () { echo "<meta content='Unknown' name='Description'>"; }, 30 );`);
  assert.deepEqual((await head('/about/')).meta.description, undefined);
  assert.deepEqual((await head('/about/')).meta.Description, ['Unknown']);
  fs.rmSync(unknown);
});

test('staging copies are noindexed without saving anything', async () => {
  const config = path.join(site.root, 'wp-config.php');
  const production = fs.readFileSync(config, 'utf8');
  fs.writeFileSync(config, production.replace('<?php', `<?php define( 'WP_ENVIRONMENT_TYPE', 'staging' );`));
  const h = await head('/about/');
  assert.match(h.robots, /noindex/);
  assert.equal(h.headers.get('x-robots-tag'), 'noindex');
  assert.equal((await head('/wp-sitemap.xml')).status, 404);
  assert.equal(await wpOk(site, ['option', 'get', 'blog_public']), '1');
  const page = await admin.newPage();
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=seo`);
  await page.locator('.components-notice__content', { hasText: 'This copy of the site is set to “staging”' }).waitFor();
  await page.close();
  fs.writeFileSync(config, production);
  const live = await head('/about/');
  assert.doesNotMatch(live.robots, /noindex/);
  assert.equal(live.headers.get('x-robots-tag'), null);

  const page2 = await admin.newPage();
  await page2.goto(`${site.url}/?page_id=${ids.draft}&preview=true`);
  assert.match(await page2.locator('meta[name=robots]').getAttribute('content') ?? '', /noindex/);
  await page2.close();
});

test('REST rejects people without permission', async () => {
  assert.equal((await fetch(`${site.url}/wp-json/liteforge/v1/settings/seo`)).status, 401);
  assert.equal((await fetch(`${site.url}/wp-json/wp/v2/pages/${ids.about}`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: '{"meta":{"lfst_seo_title":"x"}}' })).status, 401);
  const contributor = await adminContext(browser, { ...site, adminUser: 'contrib', adminPass: 'contrib-pass' });
  const page = await contributor.newPage();
  await page.goto(`${site.url}/wp-admin/profile.php`);
  const nonce = await (await contributor.request.get(`${site.url}/wp-admin/admin-ajax.php?action=rest-nonce`)).text();
  const post = (route: string, data: object) => contributor.request.post(`${site.url}/wp-json${route}`, { headers: { 'X-WP-Nonce': nonce }, data });
  assert.equal((await post(`/wp/v2/pages/${ids.about}`, { meta: { lfst_seo_title: 'x' } })).status(), 403);
  assert.equal((await post('/liteforge/v1/settings/seo', { separator: 'x' })).status(), 403);
  const own = await post('/wp/v2/posts', { title: 'Mine', meta: { lfst_seo_title: 'Allowed' } });
  assert.equal(own.status(), 201);
  assert.equal((await own.json()).meta.lfst_seo_title, 'Allowed');
  await contributor.close();
});

test('importer accepts converted metadata and cleans it', async () => {
  const out = JSON.parse(await php(`
    do_action( 'lfst_import_seo', ${ids.hidden}, array( 'title' => "It's <b>50%</b> \\\\ off", 'description' => array( 'bad' ), 'canonical' => get_permalink( ${ids.hidden} ), 'robots' => 'NoFollow', 'social_title' => 'S', 'social_image_id' => 999999, 'other' => 'x' ) );
    do_action( 'lfst_import_seo', 999999, array( 'title' => 'x' ) );
    echo wp_json_encode( array_filter( get_post_meta( ${ids.hidden} ), fn( $k ) => str_starts_with( $k, 'lfst_' ), ARRAY_FILTER_USE_KEY ) );`));
  assert.deepEqual(out, { lfst_seo_title: [`It's 50% \\ off`], lfst_seo_nofollow: ['1'], lfst_seo_social_title: ['S'] });
});

test('breadcrumb trail and block', async () => {
  await php(`
    foreach ( array( ${ids.team}, ${ids.post} ) as $id ) { wp_update_post( array( 'ID' => $id, 'post_content' => '<!-- wp:liteforge/breadcrumbs {"separator":"<i>"} /-->' ) ); }`);
  const nav = async (url: string) => /<nav[^>]*wp-block-liteforge-breadcrumbs[\s\S]*?<\/nav>/.exec((await head(url)).html)?.[0] ?? '';
  const team = await nav('/about/team/');
  assert.match(team, /aria-label="Breadcrumbs"/);
  assert.match(team, new RegExp(`<ol><li><a href="${site.url}/">Home</a></li><li>.*<a href="${site.url}/about/">About &amp; us</a></li><li>.*<span aria-current="page">Team</span></li></ol>`));
  assert.ok(team.includes('aria-hidden="true">&lt;i&gt;</span>'));
  assert.match(await nav('/rye/'), /Home.*Recipes &amp; tips.*Rye<\/a>.*aria-current="page">Rye bread/);
  assert.deepEqual(JSON.parse(await php(`echo wp_json_encode( Liteforge\\SiteTools\\Seo\\breadcrumb_trail( get_post( ${ids.book} ) ) );`)), [
    { label: 'Home', url: `${site.url}/`, current: false }, { label: 'Books', url: `${site.url}/book/`, current: false }, { label: 'Baking book', url: `${site.url}/book/baking/`, current: true },
  ]);
});

async function save(page: Page): Promise<void> {
  await page.evaluate(() => (window as any).wp.data.dispatch('core/editor').savePost());
  await page.waitForFunction(() => { const s = (window as any).wp.data.select('core/editor'); return !s.isSavingPost() && !s.isEditedPostDirty(); });
}

test('editor panel saves and reopens', async () => {
  const errors: string[] = [];
  let page = await openEditor(admin, site, `post.php?post=${ids.about}&action=edit`);
  page.on('pageerror', (e) => errors.push(e.message));
  await page.getByRole('button', { name: 'Search appearance' }).click();
  const preview = page.getByRole('group', { name: 'Search result preview' });
  await preview.getByText('About & us - Liteforge verification').waitFor();
  await preview.getByText('We bake bread every morning.').waitFor();
  await page.getByRole('textbox', { name: 'Title', exact: true }).fill('Our bakery');
  await page.getByRole('textbox', { name: 'Description', exact: true }).fill('d'.repeat(170));
  await preview.getByText('Our bakery').waitFor();
  await page.getByText('170 characters. Search engines usually cut this off after about 160.').waitFor();
  await page.getByRole('textbox', { name: 'Canonical address' }).fill('nonsense');
  await page.getByText('Enter a full address that starts with https://').waitFor();
  await page.getByRole('textbox', { name: 'Canonical address' }).fill('https://example.com/bakery');
  await page.getByRole('checkbox', { name: /noindex/ }).check();
  await preview.getByText('This page is set to stay out of search results.').waitFor();
  await page.getByRole('checkbox', { name: /noindex/ }).uncheck();
  await page.getByRole('button', { name: 'Social sharing' }).click();
  await page.getByRole('textbox', { name: 'Social title' }).fill('Shared bakery');
  await page.getByRole('group', { name: 'Social preview' }).getByText('Shared bakery').waitFor();
  await save(page);
  await page.close();
  const h = await head('/about/');
  assert.deepEqual([h.titles, h.canonical, h.meta['og:title']], [['Our bakery'], ['https://example.com/bakery'], ['Shared bakery']]);

  page = await openEditor(admin, site, `post.php?post=${ids.about}&action=edit`);
  page.on('pageerror', (e) => errors.push(e.message));
  const title = page.getByRole('textbox', { name: 'Title', exact: true });
  if (!await title.isVisible().catch(() => false)) {
    const toggle = page.getByRole('button', { name: 'Search appearance' });
    await toggle.waitFor();
    if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click();
  }
  await title.waitFor();
  assert.equal(await title.inputValue(), 'Our bakery');
  await page.close();
  assert.deepEqual(errors, []);
});

test('blocks insert, save and reopen without invalid blocks', async () => {
  let page = await openEditor(admin, site, `post.php?post=${ids.custom}&action=edit`);
  await page.evaluate(() => {
    const { blocks, data } = (window as any).wp;
    data.dispatch('core/block-editor').insertBlocks([blocks.createBlock('liteforge/breadcrumbs', { homeLabel: 'Start' }), blocks.createBlock('liteforge/share', { networks: ['facebook', 'copy'], label: 'Share' })]);
  });
  const canvas = page.frameLocator('iframe[name="editor-canvas"]');
  await canvas.getByText('Start').waitFor();
  await canvas.getByText('Facebook').waitFor();
  await canvas.getByText('Copy link').waitFor();
  await save(page);
  await page.close();
  page = await openEditor(admin, site, `post.php?post=${ids.custom}&action=edit`);
  const state = await page.waitForFunction(() => {
    const list = (window as any).wp.data.select('core/block-editor').getBlocks();
    return list.length ? list.map((b: any) => [b.name, b.isValid]) : null;
  });
  assert.deepEqual(await state.jsonValue(), [['liteforge/breadcrumbs', true], ['liteforge/share', true]]);
  await page.close();
  assert.match((await head('/custom/')).html, /<a href="[^"]+">Start<\/a>/);
});

test('settings screen saves templates', async () => {
  const page = await admin.newPage();
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=seo`);
  await page.locator('summary', { hasText: 'Books archive' }).click();
  const group = page.locator('details[open]', { hasText: 'Books archive' });
  await group.getByRole('textbox', { name: 'Title template' }).fill('All %title%');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.getByText('Changes saved.').first().waitFor();
  assert.deepEqual((await head('/book/')).titles, ['All Books']);
  await group.getByRole('textbox', { name: 'Title template' }).fill('%wrong%');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.getByText('%wrong% is not a template variable.').first().waitFor();
  await page.close();
});

test('no PHP notices were logged', () => assert.deepEqual(debugIssues(site).filter((l) => !l.includes('wp_update_plugins()')), []));
