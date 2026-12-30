import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { parse } from 'parse5';
import type { Browser, BrowserContext } from 'playwright';
import { REPO_ROOT } from '../../src/paths.ts';
import { adminContext, launchBrowser, openEditor } from '../../src/verify/browser.ts';
import { createSite, debugIssues, destroySite, wpOk, type SiteState } from '../../src/verify/env.ts';

const HOSTILE = 'Rye <b>bread</b> "quoted" \u2028 & more </script><script>window.pwned=1</script><!-- ?';
let site: SiteState;
let browser: Browser;
let admin: BrowserContext;
let ids: Record<string, number>;

/** Copies only the module under test, so unfinished modules cannot affect the result. */
function installPlugin(): void {
  const src = path.join(REPO_ROOT, 'wp/site-tools');
  const dest = path.join(site.root, 'wp-content/plugins/liteforge-site-tools');
  for (const f of ['liteforge-site-tools.php', 'includes', 'modules/schema', 'build/admin', 'build/schema-admin', 'build/schema-editor']) fs.cpSync(path.join(src, f), path.join(dest, f), { recursive: true });
}

const mu = (name: string) => path.join(site.root, 'wp-content/mu-plugins', name);
let evals = 0;
async function php(code: string): Promise<string> {
  const file = path.join(site.dir, `eval-${evals++}.php`);
  fs.writeFileSync(file, `<?php ${code}`);
  return wpOk(site, ['eval-file', file]);
}
const json = (v: unknown) => `json_decode( base64_decode( '${Buffer.from(JSON.stringify(v)).toString('base64')}' ), true )`;
async function settings(values: object): Promise<void> {
  assert.equal(await php(`$r = Liteforge\\SiteTools\\Settings::update( Liteforge\\SiteTools\\Plugin::module( 'schema' ), ${json(values)} ); echo is_wp_error( $r ) ? $r->get_error_message() : 'ok';`), 'ok');
}
const override = (id: number, value: object) => php(`update_post_meta( ${id}, '_lfst_schema', wp_slash( ${json(value)} ) );`);

type Node = Record<string, any>;
interface PageGraph { scripts: string[]; nodes: Node[]; html: string; get(type: string): Node | undefined }
/** Reads JSON-LD the way a crawler does: real HTML parsing, then JSON.parse of each script. */
async function graph(url: string): Promise<PageGraph> {
  const html = await (await fetch(url.startsWith('http') ? url : site.url + url)).text();
  const scripts: string[] = [];
  const nodes: Node[] = [];
  const walk = (n: any): void => {
    const attrs = Object.fromEntries((n.attrs ?? []).map((a: any) => [a.name, a.value]));
    if (n.tagName === 'script' && attrs.type === 'application/ld+json') {
      const data = JSON.parse(n.childNodes[0].value);
      scripts.push(attrs.class ?? '');
      if (attrs.class === 'lfst-schema') { assert.equal(data['@context'], 'https://schema.org'); nodes.push(...data['@graph']); }
    }
    for (const c of n.childNodes ?? []) walk(c);
  };
  walk(parse(html));
  return { scripts, nodes, html, get: (type) => nodes.find((n) => [n['@type']].flat().includes(type)) };
}
const ours = (g: PageGraph) => g.scripts.filter((s) => s === 'lfst-schema').length;

async function api(ctx: BrowserContext, data: object, route = 'schema/preview'): Promise<{ status: number; body: any }> {
  const nonce = await (await ctx.request.get(`${site.url}/wp-admin/admin-ajax.php?action=rest-nonce`)).text();
  const res = await ctx.request.post(`${site.url}/wp-json/liteforge/v1/${route}`, { data, headers: { 'X-WP-Nonce': nonce } });
  return { status: res.status(), body: await res.json() };
}
const has = (body: any, level: string, pattern: RegExp) => body.issues.some((i: any) => i.level === level && pattern.test(i.message));

const pane = (n: number, q: string, a: string) => `<!-- wp:kadence/pane {"id":${n},"uniqueID":"p_${n}"} --><div class="wp-block-kadence-pane kt-accordion-pane kt-accordion-pane-${n} kt-panep_${n}"><div class="kt-accordion-header-wrap"><button class="kt-blocks-accordion-header kt-acccordion-button-label-show" type="button"><span class="kt-blocks-accordion-title-wrap"><span class="kt-blocks-accordion-title">${q}</span></span><span class="kt-blocks-accordion-icon-trigger"></span></button></div><div class="kt-accordion-panel"><div class="kt-accordion-panel-inner"><!-- wp:paragraph --><p>${a}</p><!-- /wp:paragraph --></div></div></div><!-- /wp:kadence/pane -->`;
const accordion = (faq: boolean, ...panes: string[]) => `<!-- wp:kadence/accordion {"uniqueID":"a_1","paneCount":${panes.length}${faq ? ',"faqSchema":true' : ''}} --><div class="wp-block-kadence-accordion alignnone"><div class="kt-accordion-wrap kt-accordion-ida_1"><div class="kt-accordion-inner-wrap">${panes.join('')}</div></div></div><!-- /wp:kadence/accordion -->`;
const details = (q: string, a: string) => `<!-- wp:details --><details class="wp-block-details"><summary>${q}</summary><!-- wp:paragraph --><p>${a}</p><!-- /wp:paragraph --></details><!-- /wp:details -->`;
const coreAccordion = `<!-- wp:accordion --><div class="wp-block-accordion"><!-- wp:accordion-item --><div class="wp-block-accordion-item"><!-- wp:accordion-heading --><h3 class="wp-block-accordion-heading"><button type="button" class="wp-block-accordion-heading__toggle"><span class="wp-block-accordion-heading__toggle-title">Is parking free?</span><span class="wp-block-accordion-heading__toggle-icon" aria-hidden="true">+</span></button></h3><!-- /wp:accordion-heading --><!-- wp:accordion-panel --><div role="region" class="wp-block-accordion-panel"><!-- wp:paragraph --><p>Yes, <a class="x" onclick="y()" href="/map">behind the shop</a>.</p><!-- /wp:paragraph --></div><!-- /wp:accordion-panel --></div><!-- /wp:accordion-item --></div><!-- /wp:accordion -->`;

before(async () => {
  site = await createSite({ id: 't-schema' });
  installPlugin();
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  await wpOk(site, ['option', 'update', 'blogname', "Fern & Hollow's"]);
  const content = {
    faq: accordion(false, pane(1, 'Do you <strong>deliver</strong>?', 'Yes, within 10 km.'), pane(2, 'Specifications', 'Not a question.')) + details('When are you open?', 'Every day.') + coreAccordion,
    kfaq: accordion(true, pane(1, 'Do you deliver?', 'Yes, within 10 km.')),
    hostile: `<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->${details(HOSTILE.replaceAll('<', '&lt;'), 'Safe &lt;/script&gt;&lt;script&gt;window.pwned=2&lt;/script&gt;')}`,
    contact: '<!-- wp:paragraph --><p>Call (604) 555-0100 or visit 12 Alder St., Burnaby V5A 1A1.</p><!-- /wp:paragraph -->',
    product: '<!-- wp:paragraph --><p>Oak stool, $1,299.00. Rated 4.5 by 12 people.</p><!-- /wp:paragraph -->',
  };
  ids = JSON.parse(await php(`
    $c = ${json(content)};
    $p = fn( $a ) => wp_insert_post( wp_slash( $a + array( 'post_status' => 'publish', 'post_type' => 'page', 'post_author' => 1 ) ), true );
    kses_remove_filters();
    $ids['parent'] = $p( array( 'post_title' => 'About', 'post_name' => 'about', 'post_content' => 'About us.' ) );
    $ids['child'] = $p( array( 'post_title' => 'Team', 'post_name' => 'team', 'post_parent' => $ids['parent'], 'post_content' => 'Team.' ) );
    foreach ( array( 'faq', 'kfaq', 'contact', 'product' ) as $k ) { $ids[ $k ] = $p( array( 'post_title' => ucfirst( $k ), 'post_name' => $k, 'post_content' => $c[ $k ] ) ); }
    $ids['locked'] = $p( array( 'post_title' => 'Locked', 'post_name' => 'locked', 'post_type' => 'post', 'post_password' => 'x', 'post_content' => $c['faq'] ) );
    $ids['post'] = $p( array( 'post_title' => 'Rye bread', 'post_name' => 'rye', 'post_type' => 'post', 'post_excerpt' => 'A dense loaf.', 'post_content' => 'Bread.', 'post_date' => '2024-03-05 10:00:00' ) );
    $ids['hostile'] = $p( array( 'post_title' => ${json(HOSTILE)}, 'post_name' => 'hostile', 'post_type' => 'post', 'post_content' => $c['hostile'] ) );
    $ids['edit'] = $p( array( 'post_title' => 'Editable', 'post_name' => 'editable', 'post_type' => 'post', 'post_content' => $c['contact'] ) );
    foreach ( array( 'price' => '1299.00', 'rating' => '4.5', 'reviews' => '12', '_secret' => 'hidden-value' ) as $k => $v ) { add_post_meta( $ids['product'], $k, $v ); }
    wp_create_user( 'contrib', 'contrib-pass', 'c@example.test' ); ( new WP_User( get_user_by( 'login', 'contrib' )->ID ) )->set_role( 'contributor' );
    flush_rewrite_rules();
    echo wp_json_encode( $ids );`));
  browser = await launchBrowser();
  admin = await adminContext(browser, site);
});

after(async () => {
  await browser?.close();
  if (!process.env.KEEP) await destroySite('t-schema');
});

test('each kind of page has one valid graph with stable identifiers', async () => {
  const home = `${site.url}/`;
  const front = await graph('/');
  assert.equal(ours(front), 1);
  assert.equal(front.get('Organization')?.['@id'], `${home}#organization`);
  assert.equal(front.get('Organization')?.name, "Fern & Hollow's");
  assert.equal(front.get('WebSite')?.['@id'], `${home}#website`);
  assert.deepEqual(front.get('WebSite')?.publisher, { '@id': `${home}#organization` });
  assert.equal(front.get('WebPage')?.['@id'], `${home}#webpage`);
  assert.equal(front.get('BreadcrumbList'), undefined);

  const post = await graph('/rye/');
  assert.equal(ours(post), 1);
  const url = `${site.url}/rye/`;
  const article = post.get('BlogPosting')!;
  assert.equal(article['@id'], `${url}#article`);
  assert.equal(article.headline, 'Rye bread');
  assert.equal(article.description, 'A dense loaf.');
  assert.match(article.datePublished, /^2024-03-05T10:00:00\+00:00$/);
  assert.equal(article.author.name, 'lfadmin');
  assert.deepEqual(article.publisher, { '@id': `${home}#organization` });
  assert.deepEqual(article.isPartOf, { '@id': `${url}#webpage` });

  const child = await graph('/about/team/');
  const items = child.get('BreadcrumbList')!.itemListElement;
  assert.deepEqual(items.map((i: Node) => [i.position, i.name, i.item]), [[1, 'Home', home], [2, 'About', `${site.url}/about/`], [3, 'Team', `${site.url}/about/team/`]]);
  assert.equal(child.get('BlogPosting'), undefined);

  for (const p of ['/category/uncategorized/', '/author/lfadmin/', '/?s=bread']) {
    const g = await graph(p);
    assert.equal(ours(g), 1, p);
    const unique = g.nodes.map((n) => n['@id']);
    assert.equal(new Set(unique).size, unique.length, p);
  }
  assert.equal(ours(await graph('/no-such-page/')), 0);
  assert.deepEqual((await graph('/rye/')).nodes, post.nodes);
});

test('hostile text cannot leave the script element', async () => {
  const g = await graph('/hostile/');
  assert.equal(ours(g), 1);
  const raw = g.html.match(/<script[^>]*class="lfst-schema"[^>]*>([\s\S]*?)<\/script>/)![1];
  assert.doesNotMatch(raw, /[<>]/);
  assert.match(g.get('BlogPosting')!.headline, /^Rye bread "quoted" & more/);
  assert.match(JSON.stringify(g.get('FAQPage')), /window\.pwned=2/);
  const page = await admin.newPage();
  await page.goto(`${site.url}/hostile/`);
  const parsed = await page.evaluate(() => ({ graph: JSON.parse(document.querySelector('.lfst-schema')!.textContent!), fromUs: document.querySelectorAll('.lfst-schema').length }));
  assert.equal(parsed.fromUs, 1);
  assert.ok(parsed.graph['@graph'].length >= 4);
  await page.close();
});

test('questions come from accordion blocks', async () => {
  const faq = (await graph('/faq/')).get('FAQPage')!;
  assert.equal(faq['@id'], `${site.url}/faq/#webpage`);
  assert.deepEqual(faq.mainEntity.map((q: Node) => q.name), ['Do you deliver?', 'When are you open?', 'Is parking free?']);
  assert.equal(faq.mainEntity[0].acceptedAnswer.text, '<p>Yes, within 10 km.</p>');
  assert.equal(faq.mainEntity[2].acceptedAnswer.text, '<p>Yes, <a href="/map">behind the shop</a>.</p>');
  await settings({ faq: 'all' });
  assert.equal((await graph('/faq/')).get('FAQPage')!.mainEntity.length, 4);
  await settings({ faq: 'off' });
  assert.equal((await graph('/faq/')).get('FAQPage'), undefined);
  await settings({ faq: 'questions' });
});

test('Kadence FAQ data is not repeated and can be taken over', async () => {
  const g = await graph('/kfaq/');
  assert.equal(g.get('FAQPage'), undefined);
  assert.equal((g.html.match(/"@type":\s*"FAQPage"/g) ?? []).length, 1);
  assert.equal((await api(admin, { post: ids.kfaq })).body.owners.FAQPage, 'Kadence Accordion');
  await settings({ replaceKadenceFaq: true });
  const own = await graph('/kfaq/');
  assert.equal(own.scripts.length, 1);
  assert.equal(own.get('FAQPage')!.mainEntity.length, 1);
  await settings({ replaceKadenceFaq: false });
});

test('protected content stays out of the graph', async () => {
  const g = await graph('/locked/');
  assert.deepEqual([g.get('BlogPosting'), g.get('FAQPage')], [undefined, undefined]);
  assert.doesNotMatch(JSON.stringify(g.nodes), /deliver|10 km/);
});

test('page overrides change, add and remove items', async () => {
  await override(ids.post, { Article: { subtype: 'NewsArticle', fields: { headline: { value: 'Custom headline' }, description: { value: '' } } }, BreadcrumbList: { mode: 'off' } });
  let g = await graph('/rye/');
  assert.equal(g.get('NewsArticle')!.headline, 'Custom headline');
  assert.equal(g.get('NewsArticle')!.description, undefined);
  assert.equal(g.get('BreadcrumbList'), undefined);
  assert.equal(g.get('WebPage')!.breadcrumb, undefined);
  await override(ids.post, { Article: { mode: 'off' } });
  g = await graph('/rye/');
  assert.equal(g.get('NewsArticle') ?? g.get('BlogPosting'), undefined);
  await php(`delete_post_meta( ${ids.post}, '_lfst_schema' );`);
});

const business = { id: 'shop', type: 'LocalBusiness', subtype: 'Store', scope: 'front', fields: {
  telephone: { value: '+1 604 555 0100' }, address: { props: { streetAddress: { value: '12 Alder Street' }, addressLocality: { value: 'Burnaby' }, postalCode: { value: 'V5A 1A1' }, addressCountry: { value: 'ca' } } },
  geo: { props: { latitude: { value: '49.24966' }, longitude: { value: '-122.98' } } },
  openingHoursSpecification: { items: [{ props: { dayOfWeek: { items: [{ value: 'Monday' }, { value: 'Tuesday' }] }, opens: { value: '09:00' }, closes: { value: '17:30' } } }] },
} };
const organization = { id: 'organization', type: 'Organization', subtype: '', scope: 'front', fields: { sameAs: { items: [{ value: 'https://social.example/fern' }, { value: 'javascript:alert(1)' }] } } };

test('a business with the same name merges into the organization, with full details only where asked', async () => {
  await settings({ entities: [organization, business] });
  const front = await graph('/');
  const matches = front.nodes.filter((n) => n.name === "Fern & Hollow's" && n['@type'] !== 'WebSite' && n['@type'] !== 'WebPage');
  assert.equal(matches.length, 1);
  const shop = matches[0]!;
  assert.equal(shop['@type'], 'Store');
  assert.equal(shop['@id'], `${site.url}/#organization`);
  assert.equal(shop.sameAs, 'https://social.example/fern');
  assert.equal(shop.address.addressCountry, 'CA');
  assert.equal(shop.geo.latitude, 49.24966);
  assert.deepEqual(shop.openingHoursSpecification, { '@type': 'OpeningHoursSpecification', dayOfWeek: ['Monday', 'Tuesday'], opens: '09:00', closes: '17:30' });

  const other = (await graph('/about/')).get('Organization')!;
  assert.deepEqual([other['@id'], other.telephone, other.address], [`${site.url}/#organization`, undefined, undefined]);
  await override(ids.contact, { LocalBusiness: { mode: 'on', fields: { priceRange: { value: '$10 to $25' } } } });
  const contact = (await graph('/contact/')).get('Store')!;
  assert.deepEqual([contact['@id'], contact.telephone, contact.priceRange], [`${site.url}/#organization`, '+1 604 555 0100', '$10 to $25']);
});

test('phone and address are compared with visible text', async () => {
  const shown = await api(admin, { post: ids.contact, pageText: 'Header' });
  assert.equal(shown.status, 200);
  assert.equal(shown.body.checked, 'page');
  assert.ok(!has(shown.body, 'warning', /phone number|address part/), JSON.stringify(shown.body.issues));
  const front = await api(admin, { post: 0, pageText: 'Nothing about contact details' });
  assert.ok(has(front.body, 'warning', /phone number \+1 604 555 0100/));
  assert.ok(has(front.body, 'warning', /address part "12 Alder Street"/));
  assert.ok(has(front.body, 'error', /Profile links/));
  assert.ok(has(front.body, 'recommendation', /5 decimal places/));
});

const product = { Product: { mode: 'on', fields: {
  offers: { props: { price: { bind: 'post_meta', arg: 'price' }, priceCurrency: { value: 'cad' }, availability: { value: 'InStock' } } },
  aggregateRating: { props: { ratingValue: { bind: 'post_meta', arg: 'rating' }, reviewCount: { bind: 'post_meta', arg: 'reviews' } } },
} } };

test('products print only real offers and ratings', async () => {
  await override(ids.product, product);
  const g = (await graph('/product/')).get('Product')!;
  assert.deepEqual(g.offers, { '@type': 'Offer', price: '1299.00', priceCurrency: 'CAD', availability: 'https://schema.org/InStock' });
  assert.deepEqual(g.aggregateRating, { '@type': 'AggregateRating', ratingValue: 4.5, reviewCount: 12 });
  assert.ok(!(await api(admin, { post: ids.product })).body.issues.some((i: any) => i.code === 'not_visible'));

  const changed = await api(admin, { post: ids.product, content: '<!-- wp:paragraph --><p>Oak stool, $999.</p><!-- /wp:paragraph -->' });
  assert.ok(has(changed.body, 'warning', /price 1299\.00/));
  assert.ok(has(changed.body, 'warning', /average rating 4\.5/));

  const typed = await api(admin, { post: ids.product, override: { Product: { mode: 'on', fields: { ...product.Product.fields, aggregateRating: { props: { ratingValue: { value: '5' }, reviewCount: { value: '900' } } } } } } });
  assert.equal(typed.body.graph.find((n: Node) => n['@type'] === 'Product').aggregateRating, undefined);

  const noPrice = await api(admin, { post: ids.product, override: { Product: { mode: 'on', fields: { offers: { props: { availability: { value: 'InStock' } } } } } } });
  assert.equal(noPrice.body.graph.some((n: Node) => n['@type'] === 'Product'), false);
  assert.equal(noPrice.body.states.Product, 'held');
  assert.ok(has(noPrice.body, 'error', /Price is required/));

  const secret = await api(admin, { post: ids.product, override: { Product: { mode: 'on', fields: { ...product.Product.fields, sku: { bind: 'post_meta', arg: '_secret' } } } } });
  assert.doesNotMatch(JSON.stringify(secret.body), /hidden-value/);
});

test('questions that are not on the page are reported', async () => {
  const r = await api(admin, { post: ids.faq, override: { FAQPage: { mode: 'on', fields: { mainEntity: { items: [{ props: { name: { value: 'Invisible question?' }, answer: { value: 'Nope' } } }, { props: { name: { value: 'When are you open?' }, answer: { value: 'Only on Sundays' } } }] } } } } });
  assert.ok(has(r.body, 'warning', /question "Invisible question\?"/));
  assert.ok(!has(r.body, 'warning', /Do you deliver/));
  const duplicate = await api(admin, { post: ids.faq, otherTypes: [{ type: 'FAQPage', source: 'theme-faq' }] });
  assert.ok(has(duplicate.body, 'warning', /also outputs FAQPage \(theme-faq\)/));
});

test('types owned by another plugin are left to it', async () => {
  fs.writeFileSync(mu('stub-seo.php'), `<?php define( 'WPSEO_VERSION', '99' ); add_action( 'wp_head', function () { echo '<script type="application/ld+json" class="yoast-schema-graph">{"@context":"https://schema.org","@graph":[{"@type":"WebPage","@id":"' . esc_url( home_url( '/' ) ) . '"}]}</script>'; } );`);
  const g = await graph('/rye/');
  assert.deepEqual(g.scripts, ['yoast-schema-graph']);
  assert.deepEqual((await graph('/faq/')).nodes.map((n) => n['@type']), ['FAQPage']);
  const r = await api(admin, { post: ids.post });
  assert.equal(r.body.owners.Article, 'Yoast SEO');
  assert.equal(r.body.states.Article, 'owned');
  await settings({ ignoreProviders: ['yoast'] });
  assert.equal(ours(await graph('/rye/')), 1);
  await settings({ ignoreProviders: [] });
  fs.rmSync(mu('stub-seo.php'));
});

test('the graph filter can add items without repeating identifiers', async () => {
  fs.writeFileSync(mu('stub-filter.php'), `<?php add_filter( 'lfst_schema_graph', function ( $nodes, $context ) { $nodes[] = array( '@type' => 'WebPage', '@id' => $context->url . '#webpage', 'keywords' => 'added' ); return $nodes; }, 10, 2 );`);
  const pages = (await graph('/about/')).nodes.filter((n) => n['@type'] === 'WebPage');
  assert.equal(pages.length, 1);
  assert.equal(pages[0]!.keywords, 'added');
  fs.rmSync(mu('stub-filter.php'));
});

test('REST refuses people without permission and malformed input', async () => {
  const preview = `${site.url}/wp-json/liteforge/v1/schema/preview`;
  const anonymous = (data: object) => fetch(preview, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) });
  assert.equal((await anonymous({ post: ids.post })).status, 401);
  assert.equal((await anonymous({})).status, 401);
  const contributor = await adminContext(browser, { ...site, adminUser: 'contrib', adminPass: 'contrib-pass' });
  assert.equal((await api(contributor, { post: ids.post })).status, 403);
  assert.equal((await api(contributor, {})).status, 403);
  assert.equal((await api(contributor, { entities: [] }, 'settings/schema')).status, 403);
  await contributor.close();
  assert.equal((await api(admin, { post: ids.post, override: { Article: { mode: 'maybe' } } })).status, 400);
  assert.equal((await api(admin, { post: ids.post, override: { Bogus: { mode: 'on' } } })).status, 400);
  assert.equal((await api(admin, { entities: [{ id: 'x', type: 'Spaceship' }] }, 'settings/schema')).status, 400);
  const open = await (await fetch(`${site.url}/wp-json/wp/v2/pages/${ids.product}`)).json() as any;
  assert.equal(JSON.stringify(open.meta ?? {}).includes('post_meta'), false);
});

test('the editor panel saves a page override and shows it again', async () => {
  let page = await openEditor(admin, site, `post.php?post=${ids.edit}&action=edit`);
  const openPanel = async () => {
    await page.evaluate(() => {
      const w = (window as any).wp.data;
      w.dispatch('core/edit-post').openGeneralSidebar('edit-post/document');
      if (!w.select('core/editor').isEditorPanelOpened('lfst-schema/lfst-schema')) w.dispatch('core/editor').toggleEditorPanelOpened('lfst-schema/lfst-schema');
    });
    await page.getByRole('button', { name: 'Edit fields: Article' }).click();
  };
  await openPanel();
  const dialog = page.getByRole('dialog', { name: 'Article' });
  await dialog.getByLabel('Headline (required)').selectOption('value');
  await dialog.getByLabel('Headline value').fill('Set in the editor');
  await dialog.getByText('"headline": "Set in the editor"').waitFor();
  await dialog.getByText('Valid markup does not guarantee a rich result.').waitFor();
  if (process.env.SHOTS) await page.screenshot({ path: path.join(process.env.SHOTS, 'editor.png') });
  await page.keyboard.press('Escape');
  await page.evaluate(() => (window as any).wp.data.dispatch('core/editor').savePost());
  assert.equal(await page.evaluate(() => (window as any).wp.data.select('core/editor').didPostSaveRequestSucceed()), true);
  await page.close();
  assert.equal((await graph('/editable/')).get('BlogPosting')!.headline, 'Set in the editor');

  page = await openEditor(admin, site, `post.php?post=${ids.edit}&action=edit`);
  await openPanel();
  assert.equal(await page.getByRole('dialog', { name: 'Article' }).getByLabel('Headline value').inputValue(), 'Set in the editor');
  await page.close();
});

test('the admin panel edits site items with a live preview', async () => {
  const page = await admin.newPage();
  const errors: string[] = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=schema`);
  await page.getByRole('button', { name: 'Organization (organization)' }).click();
  const name = page.getByLabel('Name (required)').first();
  await name.selectOption('value');
  await page.getByLabel('Name value').first().fill('Renamed Ltd');
  const preview = page.getByLabel('JSON-LD preview');
  await preview.filter({ hasText: 'Renamed Ltd' }).waitFor();
  // The shop keeps the site name, so it is a separate item now, and its phone is not on the home page.
  await page.getByText('The phone number +1 604 555 0100 is not in the visible text of this page.').waitFor();
  await page.getByText('Facts were compared with the text of the saved page.').waitFor();
  if (process.env.SHOTS) await page.screenshot({ path: path.join(process.env.SHOTS, 'admin.png'), fullPage: true });
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.getByText('Changes saved.').first().waitFor();
  assert.equal((await graph('/')).get('Organization')!.name, 'Renamed Ltd');
  assert.deepEqual(errors, []);
  await page.close();
});

test('nothing was logged', () => {
  // Offline update checks and parallel first requests to Kadence log entries that have nothing to do with this module.
  assert.deepEqual(debugIssues(site).filter((l) => l.trim() && !/wp_update_(plugins|themes)\(\)|kb_optimizer/.test(l)), []);
});
