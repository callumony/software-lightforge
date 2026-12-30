import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { after, before, test } from 'node:test';
import type { Browser, BrowserContext, Page } from 'playwright';
import { REPO_ROOT } from '../../src/paths.ts';
import { adminContext, launchBrowser } from '../../src/verify/browser.ts';
import { createSite, debugIssues, destroySite, wp, wpOk, type SiteState } from '../../src/verify/env.ts';

const ID = 't-trash';
let site: SiteState;
let browser: Browser;
const sessions = new Map<string, { ctx: BrowserContext; nonce: string }>();
const person = (name = site.adminUser) => sessions.get(name)!;

const content = (...p: string[]) => path.join(site.root, 'wp-content', ...p);
const bin = (...p: string[]) => content('lfst-trash', ...p);
let evals = 0;
/** Runs PHP as the administrator in a web request, which is much faster than WP-CLI. */
async function php(code: string): Promise<string> {
  const file = `eval-${evals++}.php`;
  fs.writeFileSync(path.join(site.dir, file), `<?php ${code}`);
  const r = await fetch(`${site.url}/?tt_run=${file}`);
  const text = await r.text();
  if (r.status !== 200 || !text.endsWith('~done')) throw new Error(`PHP failed: ${code.slice(0, 200)}\n${text.slice(-500)}\n${debugIssues(site).at(-1)}`);
  return text.slice(0, -5).trim();
}
const json = async (code: string) => JSON.parse((await php(code)).split('\n').at(-1)!);

async function signIn(name: string, pass: string): Promise<void> {
  const ctx = await adminContext(browser, { ...site, adminUser: name, adminPass: pass });
  sessions.set(name, { ctx, nonce: await (await ctx.request.get(`${site.url}/wp-admin/admin-ajax.php?action=rest-nonce`)).text() });
}
async function rest(method: string, route: string, data?: object, who = site.adminUser): Promise<{ status: number; body: any }> {
  const { ctx, nonce } = person(who);
  const r = await ctx.request.fetch(`${site.url}/wp-json${route}`, { method, headers: { 'X-WP-Nonce': nonce, Accept: 'application/json' }, data });
  return { status: r.status(), body: await r.json().catch(() => null) };
}
interface Row { id: string; type: string; typeLabel: string; name: string; by: string; daysLeft: number | null; size: number | null; busy: boolean; canRestore: boolean }
const list = async (query = '', who?: string) => (await rest('GET', `/liteforge/v1/trash?per_page=50${query}`, undefined, who)).body as { items: Row[]; total: number; types: { value: string; count: number }[]; problem: string; now: number; days: number; overdue: boolean };
/** First match. Undefined at run time when nothing matches. */
const row = async (name: string) => (await list(`&search=${encodeURIComponent(name)}`)).items[0] as Row;
const act = async (action: 'restore' | 'delete', items: string[], more: object = {}, who?: string) => (await rest('POST', `/liteforge/v1/trash/${action}`, { items, ...more }, who)).body as { id: string; status: string; messages: string[] }[];
const preview = async (id: string) => (await rest('GET', `/liteforge/v1/trash/preview?items[]=${id}`)).body[0] as { removes: string[]; keeps: string[]; uninstall: boolean };
const restored = { status: 'restored', messages: [] as string[] };
const one = async (...args: Parameters<typeof act>) => { const r = (await act(...args))[0]!; return { status: r.status, messages: r.messages }; };

function makePlugin(slug: string, extra: Record<string, string> = {}, header = `/* Plugin Name: ${slug} plugin\nVersion: 1.2 */`): void {
  const dir = content('plugins', slug);
  fs.mkdirSync(path.join(dir, 'lib'), { recursive: true });
  fs.writeFileSync(path.join(dir, `${slug}.php`), `<?php ${header}\nupdate_option( '${slug}_ran', 1 );`);
  fs.writeFileSync(path.join(dir, 'lib/run.php'), '<?php echo "EXECUTED";');
  fs.writeFileSync(path.join(dir, 'lib/data.txt'), 'plain data');
  fs.writeFileSync(path.join(dir, '.htaccess'), 'Require all granted');
  for (const [f, c] of Object.entries(extra)) fs.writeFileSync(path.join(dir, f), c);
}
let updatesNonce = '';
/** Deletes a plugin the way the Plugins screen does. */
async function deletePlugin(file: string): Promise<any> {
  const { ctx } = person();
  updatesNonce ||= /"ajax_nonce":"(\w+)"/.exec(await (await ctx.request.get(`${site.url}/wp-admin/plugins.php`)).text())![1]!;
  const r = await ctx.request.post(`${site.url}/wp-admin/admin-ajax.php`, { form: { action: 'delete-plugin', _ajax_nonce: updatesNonce, slug: path.dirname(file), plugin: file } });
  return r.json();
}
const slots = () => (fs.existsSync(bin()) ? fs.readdirSync(bin()).filter((n) => /^[0-9a-f]{32}$/.test(n)) : []);
const records = () => json(`global $wpdb; echo wp_json_encode( array_map( fn( $r ) => array( 'data' => json_decode( $r->data, true ) ) + (array) $r, $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}lfst_trash ORDER BY id" ) ) );`) as Promise<any[]>;
const walk = (dir: string): string[] => fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? walk(path.join(dir, e.name)) : [path.join(dir, e.name)]));

before(async () => {
  site = await createSite({ id: ID, kadence: false });
  const from = path.join(REPO_ROOT, 'wp/site-tools');
  for (const p of ['liteforge-site-tools.php', 'includes', 'modules/trash', 'build/admin', 'build/trash-admin']) fs.cpSync(path.join(from, p), content('plugins/liteforge-site-tools', p), { recursive: true });
  fs.writeFileSync(content('mu-plugins/trash-test.php'), `<?php
add_action( 'init', function () {
  register_taxonomy( 'shelf', 'post', array( 'public' => true, 'show_in_rest' => true, 'hierarchical' => true ) );
  register_post_type( 'recipe', array( 'public' => true, 'show_in_rest' => true, 'label' => 'Recipes' ) );
  register_nav_menus( array( 'top' => 'Top bar' ) );
} );
add_action( 'wp_loaded', function () {
  if ( ! isset( $_GET['tt_run'] ) ) return;
  wp_set_current_user( 1 );
  ( function () { require dirname( ABSPATH ) . '/' . basename( $_GET['tt_run'] ); } )();
  exit( '~done' );
} );
add_filter( 'lfst_trash_types', fn( $t ) => $t + array( 'redirect' => array( 'label' => 'Redirect', 'capability' => 'edit_pages' ) ) );
add_filter( 'lfst_restore_record', function ( $r, $type, $id, $data ) {
  if ( 'redirect' !== $type ) return $r;
  if ( get_option( 'tt_redirect_' . $id ) ) return new WP_Error( 'taken', 'Another redirect uses this address.' );
  return update_option( 'tt_redirect_' . $id, $data );
}, 10, 4 );
add_filter( 'lfst_purge_record', function ( $ok, $type, $id ) { if ( 'redirect' === $type ) update_option( 'tt_purged', $id ); return $ok; }, 10, 3 );
`);
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  for (const [n, role] of [['ed', 'editor'], ['au', 'author'], ['co', 'contributor']] as const) await wpOk(site, ['user', 'create', n, `${n}@example.test`, `--role=${role}`, `--user_pass=${n}-pass`]);
  browser = await launchBrowser();
  await signIn(site.adminUser, site.adminPass);
  for (const n of ['ed', 'au', 'co']) await signIn(n, `${n}-pass`);
});
after(async () => { await browser?.close(); await destroySite(ID); });

test('a page comes back with its number, address, status, comments, homepage role and untouched HTML', async () => {
  const ids = await json(`
    $parent = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Services' ) );
    $id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Bread & rolls', 'post_name' => 'bread', 'post_parent' => $parent, 'post_content' => '<!-- wp:html --><iframe src="https://example.com/x"></iframe><!-- /wp:html --> C:\\\\\\\\dir' ) );
    wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_content' => 'Lovely', 'comment_approved' => 1 ) );
    echo wp_json_encode( array( 'id' => $id, 'parent' => $parent, 'content' => get_post( $id )->post_content ) );`);
  // An editor without unfiltered_html would normally strip the iframe while only changing the status.
  await php(`$u = get_user_by( 'login', 'ed' ); $u->add_cap( 'unfiltered_html', false );`);
  assert.equal((await rest('DELETE', `/wp/v2/pages/${ids.id}`, undefined, 'ed')).status, 200);
  const item = await row('Bread & rolls');
  assert.deepEqual([item.id, item.type, item.typeLabel, item.by, item.daysLeft, item.size], [`post-${ids.id}`, 'post:page', 'Page', 'ed', 30, null]);
  assert.deepEqual(await one('restore', [item.id], {}, 'ed'), restored);
  // The homepage. WordPress lets only administrators delete it, and only they get to set it again.
  await php(`$u = get_user_by( 'login', 'ed' ); $u->remove_cap( 'unfiltered_html' ); update_option( 'show_on_front', 'page' ); update_option( 'page_on_front', ${ids.id} ); wp_trash_post( ${ids.id} );`);
  assert.equal(await php(`echo get_option( 'page_on_front' );`), '0');
  assert.match((await one('restore', [item.id], {}, 'ed')).messages[0]!, /Only an administrator can give it that role again/);
  assert.deepEqual(await one('restore', [item.id]), restored);
  const now = await json(`$p = get_post( ${ids.id} ); echo wp_json_encode( array( $p->post_status, $p->post_name, $p->post_parent, $p->post_content, get_option( 'page_on_front' ), get_option( 'show_on_front' ), get_comments( array( 'post_id' => $p->ID, 'status' => 'approve', 'count' => true ) ), get_post_meta( $p->ID ) ) );`);
  assert.deepEqual(now, ['publish', 'bread', ids.parent, ids.content, String(ids.id), 'page', 1, []]);
  await php(`update_option( 'show_on_front', 'posts' ); update_option( 'page_on_front', 0 );`);
});

test('restore reports a taken address, a missing parent and a passed date, and changes nothing until told', async () => {
  const ids = await json(`
    $make = fn( $a ) => wp_insert_post( $a + array( 'post_type' => 'page', 'post_status' => 'publish' ) );
    $parent = $make( array( 'post_title' => 'Old parent' ) );
    $child = $make( array( 'post_title' => 'Lost child', 'post_name' => 'lost', 'post_parent' => $parent ) );
    $post = wp_insert_post( array( 'post_title' => 'Later', 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + 60 ) ) );
    $about = $make( array( 'post_title' => 'About us', 'post_name' => 'about' ) );
    foreach ( array( $child, $post, $about ) as $id ) wp_trash_post( $id );
    global $wpdb;
    $wpdb->delete( $wpdb->posts, array( 'ID' => $parent ) );
    $wpdb->update( $wpdb->posts, array( 'post_date' => '2020-01-01 00:00:00', 'post_date_gmt' => '2020-01-01 00:00:00' ), array( 'ID' => $post ) );
    $new = $make( array( 'post_title' => 'New about', 'post_name' => 'about' ) );
    echo wp_json_encode( compact( 'child', 'post', 'about', 'new' ) );`);
  const keys = [ids.child, ids.post, ids.about].map((i) => `post-${i}`);
  const asked = await act('restore', keys);
  assert.deepEqual(asked.map((r) => r.status), ['conflict', 'conflict', 'conflict']);
  assert.match(asked[0]!.messages[0]!, /parent page no longer exists/);
  assert.match(asked[1]!.messages[0]!, /date it was scheduled for has passed/);
  assert.match(asked[2]!.messages[0]!, /uses the address “about”\. This will use “about-2”/);
  assert.deepEqual(await json(`echo wp_json_encode( array_map( 'get_post_status', array( ${ids.child}, ${ids.post}, ${ids.about} ) ) );`), ['trash', 'trash', 'trash']);
  assert.deepEqual((await act('restore', keys, { accept: true })).map((r) => r.status), ['restored', 'restored', 'restored']);
  assert.deepEqual(await json(`echo wp_json_encode( array( get_post( ${ids.child} )->post_parent, get_post_status( ${ids.post} ), get_post( ${ids.about} )->post_name, get_post( ${ids.new} )->post_name ) );`), [0, 'draft', 'about-2', 'about']);
});

const upload = (name: string, parent = 0) => `( function () {
  require_once ABSPATH . 'wp-admin/includes/image.php';
  $im = imagecreatetruecolor( 1200, 900 ); ob_start(); imagejpeg( $im ); $f = wp_upload_bits( '${name}.jpg', null, ob_get_clean() );
  $id = wp_insert_attachment( array( 'post_title' => '${name}', 'post_mime_type' => 'image/jpeg' ), $f['file'], ${parent} );
  wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $f['file'] ) );
  return $id; } )()`;
const mediaFiles = async (name: string) => walk(content('uploads')).map((f) => path.basename(f)).filter((f) => f.startsWith(`${name}.`) || f.startsWith(`${name}-`));

test('media goes to the trash from the media window, REST and the list, and keeps its files', async () => {
  const [a, b, c] = await json(`echo wp_json_encode( array( ${upload('oven')}, ${upload('table')}, ${upload('window')} ) );`);
  const all = (await mediaFiles('oven')).length;
  assert.ok(all >= 4, 'sizes were generated');
  const { ctx } = person();
  const page = await ctx.newPage();
  await page.goto(`${site.url}/wp-admin/upload.php?item=${a}`);
  let asked = '';
  page.on('dialog', (d) => { asked = d.message(); d.accept(); });
  await page.getByRole('button', { name: 'Move to trash' }).click();
  await page.waitForResponse((r) => r.url().includes('admin-ajax.php') && (r.request().postData() ?? '').includes('action=delete-post'));
  assert.match(asked, /^Move to the trash\? You can restore it from the Trash screen for 30 days\.$/);
  await page.goto(`${site.url}/wp-admin/upload.php?mode=list`);
  asked = '';
  await page.locator(`#post-${b}`).hover();
  await Promise.all([page.waitForURL(/deleted=1/), page.locator(`#post-${b} .submitdelete`).click()]);
  assert.match(asked, /^Move to the trash\?/);
  await page.getByText('Media file moved to the trash.').first().waitFor();
  await page.close();
  assert.equal((await rest('DELETE', `/wp/v2/media/${c}?force=true`)).status, 200);
  const items = (await list('&type=post:attachment')).items;
  assert.deepEqual(items.map((i) => i.id).sort(), [a, b, c].map((i) => `post-${i}`).sort());
  assert.ok(items.every((i) => i.size! > 1000 && i.by === site.adminUser));
  assert.equal((await mediaFiles('oven')).length, all);
  assert.deepEqual((await act('restore', items.map((i) => i.id))).map((r) => r.status), ['restored', 'restored', 'restored']);
  assert.deepEqual(await json(`echo wp_json_encode( array( get_post( ${a} )->post_status, get_post( ${a} )->post_name, count( wp_get_attachment_metadata( ${a} )['sizes'] ) > 2 ) );`), ['inherit', 'oven', true]);
  // Without force, both ways.
  assert.equal((await rest('DELETE', `/wp/v2/media/${c}`)).status, 200);
  await php(`wp_delete_attachment( ${b} );`);
  assert.deepEqual(await json(`echo wp_json_encode( array( get_post( ${b} )->post_status, get_post( ${c} )->post_status ) );`), ['trash', 'trash']);
  await act('restore', [`post-${b}`, `post-${c}`]);
});

test('permanent deletion takes only that item: used images, shared files and paths outside uploads stay', async () => {
  fs.writeFileSync(content('secret.txt'), 'keep');
  const ids = await json(`
    $img = ${upload('hero')}; $plain = ${upload('crust')};
    $page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Gallery', 'post_content' => '<!-- wp:image {"id":' . $img . ',"sizeSlug":"large"} --><figure><img class="wp-image-' . $img . '" src="x"/></figure><!-- /wp:image -->' ) );
    wp_update_post( array( 'ID' => $img, 'post_parent' => $page ) );
    $twin = wp_insert_attachment( array( 'post_title' => 'Twin', 'post_mime_type' => 'image/jpeg' ), get_attached_file( $img ) );
    $bad = wp_insert_attachment( array( 'post_title' => 'Bad', 'post_mime_type' => 'text/plain' ) );
    update_post_meta( $bad, '_wp_attached_file', '../secret.txt' );
    foreach ( array( $page, $bad ) as $id ) wp_trash_post( $id );
    echo wp_json_encode( compact( 'img', 'plain', 'page', 'twin', 'bad' ) );`);
  let p = await preview(`post-${ids.page}`);
  assert.ok(p.keeps.some((k) => /separate items in the Media Library: hero\.jpg/.test(k)), JSON.stringify(p));
  assert.deepEqual(await one('delete', [`post-${ids.page}`]), { status: 'deleted', messages: [] });
  assert.equal(await php(`echo get_post( ${ids.img} )->post_status;`), 'inherit');

  const before = await mediaFiles('hero');
  await php(`$p = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Uses hero', 'post_content' => '<img class="wp-image-${ids.img}" src="x">' ) ); wp_trash_post( ${ids.img} );`);
  p = await preview(`post-${ids.img}`);
  assert.ok(p.keeps.some((k) => /^hero\.jpg, because another Media Library item uses the same file$/.test(k)), JSON.stringify(p));
  assert.ok(p.keeps.some((k) => /Content that uses this file: Uses hero\./.test(k)));
  assert.equal(p.removes.filter((r) => /^hero-\d+x\d+\.jpg \(/.test(r)).length, before.length - 1);
  assert.equal((await one('delete', [`post-${ids.img}`])).status, 'deleted');
  assert.deepEqual(await mediaFiles('hero'), ['hero.jpg']);
  assert.ok((await mediaFiles('crust')).length >= 4);

  p = await preview(`post-${ids.bad}`);
  assert.ok(p.keeps.some((k) => /secret\.txt, because it is not a plain file inside the uploads folder/.test(k)), JSON.stringify(p));
  assert.equal((await one('delete', [`post-${ids.bad}`])).status, 'deleted');
  assert.equal(fs.readFileSync(content('secret.txt'), 'utf8'), 'keep');
  await php(`wp_delete_attachment( ${ids.twin} );`);
  await one('delete', [`post-${ids.twin}`]);
  assert.deepEqual(await mediaFiles('hero'), []);
  assert.equal(await php(`global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id IN ( ${ids.img}, ${ids.page}, ${ids.twin}, ${ids.bad} )" );`), '0');
});

test('templates, navigation, patterns, custom types and comments go to the trash when deletion is forced', async () => {
  const ids = await json(`
    $t = wp_insert_post( array( 'post_type' => 'wp_template_part', 'post_status' => 'publish', 'post_title' => 'My header', 'post_name' => 'my-header', 'post_content' => 'x' ) );
    wp_set_object_terms( $t, get_stylesheet(), 'wp_theme' );
    $mk = fn( $type, $title ) => wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => $title, 'post_content' => 'x' ) );
    $post = $mk( 'post', 'Talk' );
    $comment = wp_insert_comment( array( 'comment_post_ID' => $post, 'comment_author' => 'Ann', 'comment_content' => 'First!', 'comment_approved' => 1 ) );
    echo wp_json_encode( array( 'part' => $t, 'theme' => get_stylesheet(), 'nav' => $mk( 'wp_navigation', 'Main nav' ), 'block' => $mk( 'wp_block', 'Promo' ), 'recipe' => $mk( 'recipe', 'Rye' ), 'comment' => $comment ) );`);
  for (const route of [`template-parts/${ids.theme}//my-header`, `navigation/${ids.nav}`, `blocks/${ids.block}`, `recipe/${ids.recipe}`, `comments/${ids.comment}`]) {
    const r = await rest('DELETE', `/wp/v2/${route}?force=true`);
    assert.equal(r.status, 200, `${route} ${JSON.stringify(r.body)}`);
  }
  const keys = [`post-${ids.part}`, `post-${ids.nav}`, `post-${ids.block}`, `post-${ids.recipe}`, `comment-${ids.comment}`];
  const shown = (await list()).items.map((i) => i.id);
  assert.ok(keys.every((k) => shown.includes(k)), shown.join());
  assert.equal((await row('First!')).name, 'Ann: First!');
  assert.deepEqual((await act('restore', keys)).map((r) => [r.status, r.messages]), keys.map(() => ['restored', []]));
  assert.deepEqual(await json(`echo wp_json_encode( array( get_block_template( '${ids.theme}//my-header', 'wp_template_part' )->wp_id, get_post_status( ${ids.nav} ), get_post_status( ${ids.recipe} ), get_comment( ${ids.comment} )->comment_approved ) );`), [ids.part, 'publish', 'publish', '1']);
  // WP-CLI: the first forced deletion goes to the trash and says so, the second is permanent.
  assert.match(await wpOk(site, ['post', 'delete', String(ids.recipe), '--force']), /Moved to the trash instead of deleting: Rye/);
  assert.equal(await php(`echo get_post_status( ${ids.recipe} );`), 'trash');
  await wpOk(site, ['post', 'delete', String(ids.recipe), '--force']);
  assert.equal(await php(`echo get_post_status( ${ids.recipe} ) ? 'there' : 'gone';`), 'gone');
});

test('a category comes back with its number, meta, parent, children, posts and menu item', async () => {
  const ids = await json(`
    $grand = wp_insert_term( 'Food', 'category' )['term_id'];
    $term = wp_insert_term( 'News & more', 'category', array( 'parent' => $grand, 'slug' => 'news', 'description' => 'All <b>news</b>' ) );
    $child = wp_insert_term( 'Local', 'category', array( 'parent' => $term['term_id'] ) )['term_id'];
    add_term_meta( $term['term_id'], 'colour', array( 'a' => 'ünï', 'b' => 1.0 ) ); add_term_meta( $term['term_id'], 'tag', 'x' ); add_term_meta( $term['term_id'], 'tag', 'y' );
    $only = wp_insert_post( array( 'post_title' => 'Only news', 'post_status' => 'publish', 'post_category' => array( $term['term_id'] ) ) );
    $both = wp_insert_post( array( 'post_title' => 'Both', 'post_status' => 'publish', 'post_category' => array( $term['term_id'], $grand ) ) );
    $menu = wp_create_nav_menu( 'Side' );
    $item = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'taxonomy', 'menu-item-object' => 'category', 'menu-item-object-id' => $term['term_id'], 'menu-item-status' => 'publish' ) );
    echo wp_json_encode( compact( 'grand', 'child', 'only', 'both', 'menu', 'item' ) + $term );`);
  const state = `$t = get_term( ${ids.term_id}, 'category' ); $c = fn( $p ) => wp_list_pluck( wp_get_object_terms( $p, 'category', array( 'orderby' => 'term_id' ) ), 'term_id' );
    echo wp_json_encode( array( $t ? array( $t->term_id, $t->term_taxonomy_id, $t->slug, $t->name, $t->description, $t->parent, $t->count ) : null, $t ? get_term_meta( ${ids.term_id} ) : null, get_term( ${ids.child} )->parent, $c( ${ids.only} ), $c( ${ids.both} ), get_post_status( ${ids.item} ), get_term( ${ids.grand} )->count ) );`;
  const original = await json(state);
  assert.equal(original[0][6], 2);
  assert.equal((await rest('DELETE', `/wp/v2/categories/${ids.term_id}?force=true`)).status, 200);
  const gone = await json(state);
  assert.deepEqual([gone[0], gone[2], gone[3], gone[5]], [null, ids.grand, [1], 'trash']);
  const item = await row('News & more');
  assert.deepEqual([item.type, item.typeLabel], ['term:category', 'Category']);
  assert.equal((await list()).items.filter((i) => i.type === 'post:nav_menu_item').length, 0, 'its menu item is not listed separately');
  assert.deepEqual(await one('restore', [item.id], {}, 'ed'), restored);
  assert.deepEqual(await json(state), original);
  assert.equal(await wpOk(site, ['term', 'list', 'category', '--search=News', '--format=count']), '1');
});

test('term conflicts: number and address reused, parent gone, deleted family, plugin off', async () => {
  const make = `$mk = fn( $n, $p = 0 ) => wp_insert_term( $n, 'shelf', array( 'parent' => $p ) );`;
  const ids = await json(`${make} global $wpdb;
    $a = $mk( 'Jam' ); add_term_meta( $a['term_id'], 'k', 'v' ); $post = wp_insert_post( array( 'post_title' => 'Jar', 'post_status' => 'publish' ) ); wp_set_object_terms( $post, $a['term_id'], 'shelf' );
    wp_delete_term( $a['term_id'], 'shelf' );
    $wpdb->insert( $wpdb->terms, array( 'term_id' => $a['term_id'], 'name' => 'Squatter', 'slug' => 'jam' ) );
    $wpdb->insert( $wpdb->term_taxonomy, array( 'term_taxonomy_id' => $a['term_taxonomy_id'], 'term_id' => $a['term_id'], 'taxonomy' => 'shelf', 'description' => '' ) );
    $p = $mk( 'Top' )['term_id']; $c = $mk( 'Inner', $p )['term_id'];
    wp_delete_term( $p, 'shelf' ); wp_delete_term( $c, 'shelf' );
    echo wp_json_encode( array( 'a' => $a['term_id'], 'post' => $post, 'p' => $p, 'c' => $c ) );`);
  const jam = (await row('Jam')).id;
  const asked = await one('restore', [jam]);
  assert.equal(asked.status, 'conflict');
  assert.match(asked.messages[0]!, new RegExp(`Its number, ${ids.a}, now belongs to something else`));
  assert.match(asked.messages[1]!, /“jam”\. This will use “jam-2”/);
  assert.equal((await one('restore', [jam], { accept: true })).status, 'restored');
  const t = await json(`$t = get_term_by( 'slug', 'jam-2', 'shelf' ); echo wp_json_encode( array( $t->term_id !== ${ids.a}, $t->name, get_term_meta( $t->term_id, 'k', true ), wp_get_object_terms( ${ids.post}, 'shelf', array( 'fields' => 'ids' ) ) === array( $t->term_id ), get_term( ${ids.a} )->name ) );`);
  assert.deepEqual(t, [true, 'Jam', 'v', true, 'Squatter']);

  const inner = (await row('Inner')).id;
  assert.match((await one('restore', [inner])).messages[0]!, /parent no longer exists, so it will be at the top level/);
  assert.deepEqual(await one('restore', [(await row('Top')).id]), restored);
  assert.deepEqual(await one('restore', [inner]), restored);
  assert.equal(await php(`echo get_term( ${ids.c}, 'shelf' )->parent;`), String(ids.p));

  await php(`register_taxonomy( 'ghost', 'post', array( 'public' => true ) ); $t = wp_insert_term( 'Phantom', 'ghost' ); wp_delete_term( $t['term_id'], 'ghost' );`);
  const ghost = await row('Phantom');
  assert.match((await one('restore', [ghost.id])).messages[0]!, /adds “ghost” is off/);
  assert.equal((await one('delete', [ghost.id])).status, 'deleted');
});

test('a category deletion that stops half way is undone', async () => {
  const ids = await json(`
    $t = wp_insert_term( 'Half gone', 'shelf' ); add_term_meta( $t['term_id'], 'k', 'v' ); $c = wp_insert_term( 'Half child', 'shelf', array( 'parent' => $t['term_id'] ) )['term_id'];
    $p = wp_insert_post( array( 'post_title' => 'Half post', 'post_status' => 'publish' ) ); wp_set_object_terms( $p, $t['term_id'], 'shelf' );
    echo wp_json_encode( array( 't' => $t['term_id'], 'c' => $c, 'p' => $p ) );`);
  const state = `clean_term_cache( ${ids.t}, 'shelf' ); echo wp_json_encode( array( (bool) get_term( ${ids.t}, 'shelf' ), get_term_meta( ${ids.t}, 'k', true ), get_term( ${ids.c}, 'shelf' )->parent, wp_get_object_terms( ${ids.p}, 'shelf', array( 'fields' => 'ids' ) ) ) );`;
  await php(`add_action( 'delete_term_taxonomy', fn() => exit( '~done' ) ); wp_delete_term( ${ids.t}, 'shelf' );`);
  assert.deepEqual(await json(state), [true, '', 0, []]);
  assert.equal((await row('Half gone')).busy, true);
  await php(`global $wpdb; $wpdb->query( "UPDATE {$wpdb->prefix}lfst_trash SET changed = 1 WHERE state = 'moving'" );`);
  assert.equal(await row('Half gone'), undefined);
  assert.deepEqual(await json(state), [true, 'v', ids.t, [ids.t]]);
});

test('a menu comes back with its items and place', async () => {
  const ids = await json(`
    $m = wp_create_nav_menu( 'Main menu' );
    $i = array(); foreach ( array( 'One', 'Two' ) as $n ) $i[] = wp_update_nav_menu_item( $m, 0, array( 'menu-item-title' => $n, 'menu-item-url' => home_url( "/$n" ), 'menu-item-status' => 'publish' ) );
    set_theme_mod( 'nav_menu_locations', array( 'top' => $m ) );
    echo wp_json_encode( compact( 'm', 'i' ) );`);
  await wpOk(site, ['menu', 'delete', 'main-menu', `--user=${site.adminUser}`]);
  assert.equal(await php(`echo wp_get_nav_menu_object( ${ids.m} ) ? 'there' : 'gone';`), 'gone');
  const item = await row('Main menu');
  assert.equal(item.typeLabel, 'Menu');
  assert.ok((await preview(item.id)).removes.includes('2 menu items'));
  assert.deepEqual(await one('restore', [item.id]), restored);
  assert.deepEqual(await json(`echo wp_json_encode( array( wp_list_pluck( wp_get_nav_menu_items( ${ids.m} ), 'ID' ), get_nav_menu_locations()['top'] ) );`), [ids.i, ids.m]);
  // A second menu takes the place, then the first is deleted for good with its items.
  await php(`wp_delete_nav_menu( ${ids.m} ); set_theme_mod( 'nav_menu_locations', array( 'top' => wp_create_nav_menu( 'Main menu' ) ) );`);
  const again = await row('Main menu');
  const asked = await one('restore', [again.id]);
  assert.match(asked.messages.join(' '), /“main-menu-2”.*“Top bar” now shows another menu/);
  assert.equal((await one('delete', [again.id])).status, 'deleted');
  assert.equal(await php(`echo count( array_filter( array( ${ids.i.join()} ), 'get_post' ) );`), '0');
});

test('a deleted plugin keeps its data, cannot run in the bin and comes back switched off', async () => {
  makePlugin('alpha', { 'uninstall.php': `<?php delete_option( 'alpha_data' );` });
  fs.mkdirSync(content('languages/plugins'), { recursive: true });
  for (const f of ['alpha-de_DE.mo', 'alpha-de_DE.po', 'alpha-pro-de_DE.po']) fs.writeFileSync(content('languages/plugins', f), 'x');
  await wpOk(site, ['option', 'update', 'alpha_data', 'precious']);
  const tree = walk(content('plugins/alpha')).map((f) => path.relative(content('plugins'), f)).sort();
  // Left on the list of active plugins, as happens when files are removed by hand.
  await php(`update_option( 'active_plugins', array_merge( get_option( 'active_plugins' ), array( 'alpha/other.php' ) ) );`);
  const r = await deletePlugin('alpha/alpha.php');
  assert.equal(r.success, true, JSON.stringify(r));
  assert.ok(!fs.existsSync(content('plugins/alpha')));
  assert.equal(await wpOk(site, ['option', 'get', 'alpha_data']), 'precious');
  assert.deepEqual(fs.readdirSync(content('languages/plugins')), ['alpha-pro-de_DE.po']);
  const item = await row('alpha plugin');
  assert.deepEqual([item.type, item.name, item.by], ['package:plugin', 'alpha plugin 1.2', site.adminUser]);
  assert.ok(item.size! > 50);

  const slot = slots()[0]!;
  const files = walk(bin(slot, 'item')).map((f) => path.basename(f));
  assert.ok(files.every((f) => !/\.php$|^\.htaccess$/.test(f)), files.join());
  // This test server ignores .htaccess, so these requests show what protects other servers.
  assert.ok(!(await (await fetch(`${site.url}/wp-content/lfst-trash/${slot}/item/lib/run.php`)).text()).includes('EXECUTED'));
  assert.equal((await (await fetch(`${site.url}/wp-content/lfst-trash/`)).text()).trim(), '');
  assert.match(fs.readFileSync(bin('.htaccess'), 'utf8'), /Require all denied/);

  await php(`update_option( 'active_plugins', array_merge( get_option( 'active_plugins' ), array( 'alpha/alpha.php' ) ) ); delete_option( 'alpha_ran' );`);
  assert.deepEqual(await one('restore', [item.id]), restored);
  assert.deepEqual(walk(content('plugins/alpha')).map((f) => path.relative(content('plugins'), f)).sort(), tree);
  assert.equal(await wpOk(site, ['plugin', 'get', 'alpha', '--field=status']), 'inactive');
  assert.equal((await wp(site, ['option', 'get', 'alpha_ran'])).code, 1, 'its code did not run');
  assert.deepEqual(fs.readdirSync(content('languages/plugins')).sort(), ['alpha-de_DE.mo', 'alpha-de_DE.po', 'alpha-pro-de_DE.po']);
  assert.deepEqual(slots(), []);
});

test('an installed plugin is never overwritten, and its data is safe from an old copy', async () => {
  assert.equal((await rest('DELETE', '/wp/v2/plugins/alpha/alpha')).status, 200);
  makePlugin('alpha', { 'new.txt': 'new' });
  const item = await row('alpha plugin');
  const p = await preview(item.id);
  assert.equal(p.uninstall, false);
  assert.ok(p.keeps.some((k) => /installed again/.test(k)));
  assert.match((await one('delete', [item.id], { uninstall: true })).messages[0]!, /^Nothing was deleted/);
  assert.match((await one('restore', [item.id])).messages[0]!, /“alpha” is installed again.*“alpha-restored”/);
  assert.equal((await one('restore', [item.id], { accept: true })).status, 'restored');
  assert.ok(fs.existsSync(content('plugins/alpha/new.txt')) && fs.existsSync(content('plugins/alpha-restored/uninstall.php')));
  for (const d of ['alpha', 'alpha-restored']) fs.rmSync(content('plugins', d), { recursive: true });
});

test('uninstall runs only on request, and a routine that fails or exits leaves the plugin in the trash', async () => {
  makePlugin('beta', { 'uninstall.php': `<?php if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit; delete_option( 'beta_data' ); wp_delete_post( (int) get_option( 'beta_post' ), true );` });
  makePlugin('gamma', { 'uninstall.php': '<?php exit;' });
  makePlugin('delta', { 'uninstall.php': `<?php throw new Exception( 'no database' );` });
  makePlugin('omega', { 'uninstall.php': `<?php delete_option( 'beta_data' );` });
  await php(`update_option( 'beta_data', 1 ); update_option( 'beta_post', wp_insert_post( array( 'post_title' => 'Beta owned', 'post_status' => 'publish' ) ) );`);
  for (const p of ['beta', 'gamma', 'delta', 'omega']) assert.equal((await deletePlugin(`${p}/${p}.php`)).success, true);
  assert.equal((await one('delete', [(await row('omega')).id])).status, 'deleted');
  assert.equal(await wpOk(site, ['option', 'get', 'beta_data']), '1', 'deleting without the choice keeps data');

  const beta = await row('beta plugin');
  assert.equal((await preview(beta.id)).uninstall, true);
  assert.deepEqual(await one('delete', [beta.id], { uninstall: true }), { status: 'deleted', messages: [] });
  assert.equal(await php(`echo wp_json_encode( array( get_option( 'beta_data' ), get_post( (int) get_option( 'beta_post' ) ) ) );`), '[false,null]');

  const gamma = await row('gamma plugin');
  await rest('POST', '/liteforge/v1/trash/delete', { items: [gamma.id], uninstall: true });
  assert.equal((await row('gamma plugin')).busy, false);
  assert.ok(!fs.existsSync(content('plugins/gamma')));
  const delta = await row('delta plugin');
  assert.match((await one('delete', [delta.id], { uninstall: true })).messages[0]!, /stopped with an error: no database/);
  assert.deepEqual(await one('restore', [delta.id]), restored);
  assert.ok(fs.existsSync(content('plugins/delta/uninstall.php')));
  assert.equal((await one('delete', [gamma.id])).status, 'deleted');
  assert.deepEqual(slots(), []);
});

test('an interrupted plugin move ends with the plugin whole in one place', async () => {
  const age = (id: number, state: string) => `global $wpdb; $wpdb->update( $wpdb->prefix . 'lfst_trash', array( 'state' => '${state}', 'changed' => time() - 3600 ), array( 'id' => ${id} ) );`;
  makePlugin('move');
  await deletePlugin('move/move.php');
  const [rec] = (await records()).filter((r) => r.object_id === 'move/move.php');
  const live = content('plugins/move');
  const stored = bin(rec.data.token, 'item');

  // Stopped straight after the rename: the files are in the bin.
  await php(age(rec.id, 'moving'));
  assert.equal((await row('move plugin')).busy, false);
  assert.ok(fs.existsSync(stored));

  // Still running: nobody else can act on it.
  await php(`global $wpdb; $wpdb->update( $wpdb->prefix . 'lfst_trash', array( 'state' => 'restoring', 'changed' => time() ), array( 'id' => ${rec.id} ) );`);
  assert.equal((await row('move plugin')).busy, true);
  assert.match((await one('restore', [`record-${rec.id}`])).messages[0]!, /already being restored or deleted/);

  // Stopped while restoring by copy: half a plugin under a hidden name.
  fs.cpSync(path.join(stored, 'lib'), content('plugins/.lfst-partial-move/lib'), { recursive: true });
  await php(age(rec.id, 'restoring'));
  assert.equal((await row('move plugin')).busy, false);
  assert.ok(!fs.existsSync(content('plugins/.lfst-partial-move')) && !fs.existsSync(live) && fs.existsSync(stored));

  // Stopped during uninstall, with the files back in the plugins folder.
  fs.renameSync(stored, live);
  await php(age(rec.id, 'uninstalling'));
  assert.equal((await row('move plugin')).busy, false);
  assert.ok(!fs.existsSync(live) && fs.existsSync(stored));
  assert.deepEqual(await one('restore', [`record-${rec.id}`]), restored);

  // Stopped while copying into the bin: the original is whole, so the record goes.
  await php(`${age(0, '')} $wpdb->insert( $wpdb->prefix . 'lfst_trash', array( 'kind' => 'package', 'type' => 'plugin', 'object_id' => 'move/move.php', 'label' => 'Half', 'data' => '${JSON.stringify({ ...rec.data, token: 'a'.repeat(32) })}', 'deleted' => time(), 'changed' => 1, 'state' => 'moving' ) );`);
  fs.mkdirSync(bin('a'.repeat(32), '.lfst-partial-item'), { recursive: true });
  assert.equal(await row('Half'), undefined);
  assert.ok(fs.existsSync(path.join(live, 'move.php')) && !fs.existsSync(bin('a'.repeat(32))));

  // Different disks: a rename is impossible, so files are copied, checked and then removed.
  const r = await json(`$f = new ReflectionMethod( 'Liteforge\\SiteTools\\Trash\\Files', 'move_by_copy' ); echo wp_json_encode( $f->invoke( null, WP_PLUGIN_DIR . '/move', WP_CONTENT_DIR . '/moved' ) );`);
  assert.equal(r, true);
  assert.ok(!fs.existsSync(live) && fs.existsSync(content('moved/lib/run.php')));
  assert.deepEqual(fs.readdirSync(content('plugins')).filter((n) => n.startsWith('.lfst')), []);
  fs.rmSync(content('moved'), { recursive: true });
});

test('hostile records and links cannot reach outside the bin', async () => {
  fs.mkdirSync(content('victim'), { recursive: true });
  fs.writeFileSync(content('victim/keep.txt'), 'keep');
  const token = 'b'.repeat(32);
  fs.mkdirSync(bin(token, 'item'), { recursive: true });
  fs.symlinkSync(content('victim'), bin(token, 'item', 'link'), 'junction');
  const good = { file: 'evil/evil.php', path: 'evil', token, version: '1', uninstall: true, uninstalled: false };
  const cases = [{ token: '../victim' }, { token: `${token}/../../victim` }, { path: '../victim', file: '../victim/keep.txt' }, { path: '..', file: '../x.php' }, { path: 'evil', file: 'other/evil.php' }, { path: 'C:/victim', file: 'C:/victim/x.php' }, { path: ['x'] }, { token: `${token}\n` }];
  await php(`global $wpdb; foreach ( json_decode( base64_decode( '${Buffer.from(JSON.stringify(cases.map((c) => ({ ...good, ...c })))).toString('base64')}' ), true ) as $i => $d ) $wpdb->insert( $wpdb->prefix . 'lfst_trash', array( 'kind' => 'package', 'type' => 'plugin', 'object_id' => 'x', 'label' => "Hostile $i", 'data' => wp_json_encode( $d ), 'deleted' => time(), 'changed' => time(), 'state' => 'ready' ) );`);
  const items = (await list('&search=Hostile')).items.map((i) => i.id);
  assert.equal(items.length, cases.length);
  for (const [action, more] of [['restore', { accept: true }], ['delete', {}], ['delete', { uninstall: true }]] as const) {
    for (const r of await act(action, items, more)) assert.deepEqual([r.status, r.messages], ['error', ['The saved record is damaged, so nothing was changed.']]);
  }
  assert.equal(fs.readFileSync(content('victim/keep.txt'), 'utf8'), 'keep');
  await php(`global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}lfst_trash" ); $wpdb->insert( $wpdb->prefix . 'lfst_trash', array( 'kind' => 'package', 'type' => 'plugin', 'object_id' => 'evil/evil.php', 'label' => 'Linked', 'data' => '${JSON.stringify(good)}', 'deleted' => time(), 'changed' => time(), 'state' => 'ready' ) );`);
  assert.equal((await one('delete', [(await row('Linked')).id])).status, 'deleted');
  assert.ok(!fs.existsSync(bin(token)));
  assert.equal(fs.readFileSync(content('victim/keep.txt'), 'utf8'), 'keep', 'the link was removed, not followed');

  // A plugin that is itself a link is left for the owner, and so is what it points to.
  fs.writeFileSync(content('victim/victim.php'), '<?php /* Plugin Name: Victim */');
  fs.symlinkSync(content('victim'), content('plugins/victim'), 'junction');
  const r = await deletePlugin('victim/victim.php');
  assert.equal(r.success, false);
  assert.match(r.data.errorMessage, /^Nothing was deleted, because .* is a link/);
  assert.ok(fs.existsSync(content('victim/keep.txt')) && fs.existsSync(content('plugins/victim')));
  fs.rmSync(content('plugins/victim'));
  fs.rmSync(content('victim'), { recursive: true });
});

test('themes, WP-CLI plugin commands and a server without direct file access', async () => {
  const dir = content('themes/paper');
  fs.mkdirSync(dir);
  fs.writeFileSync(path.join(dir, 'style.css'), '/* Theme Name: Paper\nVersion: 3 */');
  fs.writeFileSync(path.join(dir, 'index.php'), '<?php');
  await php(`update_option( 'theme_mods_paper', array( 'a' => 1 ) );`);
  await wpOk(site, ['theme', 'delete', 'paper', `--user=${site.adminUser}`]);
  assert.ok(!fs.existsSync(dir));
  const item = await row('Paper');
  assert.deepEqual([item.type, item.name], ['package:theme', 'Paper 3']);
  assert.deepEqual(await one('restore', [item.id]), restored);
  assert.ok(fs.existsSync(path.join(dir, 'index.php')));
  await php(`foreach ( array( 'theme', 'file', 'plugin', 'misc' ) as $f ) require_once ABSPATH . "wp-admin/includes/$f.php"; delete_theme( 'paper' );`);
  const again = await row('Paper');
  assert.ok((await preview(again.id)).removes.includes('Its Customizer settings'));
  assert.equal((await one('delete', [again.id])).status, 'deleted');
  assert.equal((await wp(site, ['option', 'get', 'theme_mods_paper'])).code, 1);

  makePlugin('cli', { 'uninstall.php': `<?php delete_option( 'cli_data' );` });
  await wpOk(site, ['option', 'update', 'cli_data', '1']);
  await wpOk(site, ['plugin', 'delete', 'cli']);
  assert.ok(!fs.existsSync(content('plugins/cli')));
  const cli = await row('cli plugin');
  assert.equal(cli.by, 'Command line or automatic');
  assert.deepEqual(await one('restore', [cli.id]), restored);
  await wpOk(site, ['plugin', 'uninstall', 'cli']);
  assert.equal((await wp(site, ['option', 'get', 'cli_data'])).code, 1);
  const cli2 = await row('cli plugin');
  assert.match((await one('restore', [cli2.id])).messages[0]!, /saved data was removed before/);
  await one('delete', [cli2.id]);

  makePlugin('ftp', { 'uninstall.php': `<?php update_option( 'ftp_uninstalled', 1 ); foreach ( get_posts( 'title=FTP owned' ) as $p ) wp_delete_post( $p->ID, true );` });
  await php(`wp_insert_post( array( 'post_title' => 'FTP owned', 'post_status' => 'publish' ) );`);
  const mu = content('mu-plugins/ftp.php');
  fs.writeFileSync(mu, `<?php add_filter( 'filesystem_method', fn() => 'ftpext' );`);
  assert.match((await list()).problem, /only lets WordPress change plugin and theme files through FTP or SSH/);
  // WP-CLI always uses direct access, so this has to be a web request.
  await assert.rejects(php(`foreach ( array( 'plugin', 'file' ) as $f ) require_once ABSPATH . "wp-admin/includes/$f.php"; delete_plugins( array( 'ftp/ftp.php' ) );`), /through FTP or SSH/);
  fs.rmSync(mu);
  assert.ok(fs.existsSync(content('plugins/ftp/ftp.php')));
  assert.equal((await wp(site, ['option', 'get', 'ftp_uninstalled'])).code, 1);
  // The setting gives WordPress its own behaviour back.
  assert.equal((await rest('POST', '/liteforge/v1/settings/trash', { packages: false })).status, 200);
  assert.equal((await deletePlugin('ftp/ftp.php')).success, true);
  assert.equal(await wpOk(site, ['option', 'get', 'ftp_uninstalled']), '1');
  assert.equal(await row('ftp plugin'), undefined);
  assert.equal(await row('FTP owned'), undefined, 'a plugin that cleans up after itself is not second-guessed');
  await rest('POST', '/liteforge/v1/settings/trash', { packages: true });
});

test('other modules store and restore records through the filters', async () => {
  const data = { from: '/old', to: 'https://x.test/?a=1&b="2"', n: [1, 2.5, null, true], 'ünï': '\\slash' };
  const encoded = Buffer.from(JSON.stringify(data)).toString('base64');
  const send = (type: string, id: string, value: string) => php(`echo wp_json_encode( apply_filters( 'lfst_trash_record', false, ${type}, ${id}, '<b>/old</b> redirect', ${value} ) );`);
  const value = `json_decode( base64_decode( '${encoded}' ), true )`;
  assert.equal(await send(`'redirect'`, '7', value), 'true');
  assert.equal(await send(`'redirect'`, '8', `array( 'x' => new stdClass() )`), 'false', 'objects would not come back the same');
  assert.equal(await send(`'redirect'`, '8', `array( 'x' => "\\xff" )`), 'false');
  const item = await row('/old redirect');
  assert.deepEqual([item.name, item.typeLabel, item.type], ['/old redirect', 'Redirect', 'module:redirect']);
  assert.ok((await list('', 'ed')).items.some((i) => i.id === item.id), 'the module set edit_pages');
  assert.deepEqual(await one('restore', [item.id], {}, 'ed'), restored);
  assert.deepEqual(await json(`echo wp_json_encode( get_option( 'tt_redirect_7' ) );`), data);

  await send(`'redirect'`, '7', value);
  const taken = await row('/old redirect');
  assert.deepEqual(await one('restore', [taken.id]), { status: 'error', messages: ['Another redirect uses this address.'] });
  assert.equal((await one('delete', [taken.id])).status, 'deleted');
  assert.equal(await wpOk(site, ['option', 'get', 'tt_purged']), '7');

  await send(`'mystery'`, `'a'`, `array()`);
  const mystery = (await list('&type=module:mystery')).items[0]!;
  assert.match((await one('restore', [mystery.id])).messages[0]!, /The feature this came from is turned off/);
  assert.ok(!(await list('', 'ed')).items.some((i) => i.id === mystery.id), 'administrators only unless a module says otherwise');
  await one('delete', [mystery.id]);
});

test('people see and change only what they may', async () => {
  assert.equal((await fetch(`${site.url}/wp-json/liteforge/v1/trash`)).status, 401);
  assert.equal((await fetch(`${site.url}/wp-json/liteforge/v1/trash/empty`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: '{"before":9999999999}' })).status, 401);
  makePlugin('locked');
  await deletePlugin('locked/locked.php');
  const ids = await json(`
    $u = fn( $n ) => get_user_by( 'login', $n )->ID;
    $mk = function ( $who, $status, $title ) use ( $u ) { $id = wp_insert_post( array( 'post_title' => $title, 'post_status' => $status, 'post_author' => $u( $who ) ) ); wp_trash_post( $id ); return $id; };
    $t = wp_insert_term( 'Secret shelf', 'shelf' ); wp_delete_term( $t['term_id'], 'shelf' );
    echo wp_json_encode( array( 'ed' => $mk( 'ed', 'publish', 'Editors post' ), 'au' => $mk( 'au', 'publish', 'Authors post' ), 'co' => $mk( 'co', 'draft', 'Contributors draft' ), 'copub' => $mk( 'co', 'publish', 'Contributors published' ) ) );`);
  const names = async (who: string) => (await list('', who)).items.map((i) => i.name).filter((n) => /post$|draft$|published$|shelf$|locked/.test(n)).sort();
  assert.deepEqual(await names('co'), ['Contributors draft']);
  assert.deepEqual(await names('au'), ['Authors post']);
  assert.deepEqual(await names('ed'), ['Authors post', 'Contributors draft', 'Contributors published', 'Editors post', 'Secret shelf']);
  const plugin = (await row('locked plugin')).id;
  const shelf = (await row('Secret shelf')).id;
  const denied = ['This is not in the trash any more, or you are not allowed to change it.'];
  for (const [who, key] of [['co', `post-${ids.ed}`], ['co', `post-${ids.copub}`], ['au', `post-${ids.ed}`], ['au', shelf], ['ed', plugin], ['co', 'post-999999']] as const) {
    for (const action of ['restore', 'delete'] as const) assert.deepEqual(await one(action, [key], { accept: true }, who), { status: 'error', messages: denied }, `${who} ${action} ${key}`);
    assert.equal((await rest('GET', `/liteforge/v1/trash/preview?items[]=${key}`, undefined, who)).body[0].error, denied[0]);
  }
  for (const items of [['post-1 OR 1=1'], ['record--1'], ['user-1'], [], Array(51).fill('post-1')]) assert.equal((await rest('POST', '/liteforge/v1/trash/delete', { items })).status, 400);
  assert.equal((await rest('GET', `/liteforge/v1/trash?type=${encodeURIComponent("post:x' OR 1=1")}`)).status, 400);
  assert.equal((await rest('POST', '/liteforge/v1/trash/empty', { before: 9999999999, skip: ["post-1') OR 1=1 --"] })).status, 400);
  // Emptying removes only what that person may delete.
  const { now } = await list('', 'co');
  assert.equal((await rest('POST', '/liteforge/v1/trash/empty', { before: now }, 'co')).body.deleted, 1);
  assert.deepEqual(await json(`echo wp_json_encode( array_map( fn( $i ) => (bool) get_post( $i ), array( ${ids.ed}, ${ids.au}, ${ids.co}, ${ids.copub} ) ) );`), [true, true, false, true]);
  // Without the right to publish, a published item can only come back as a draft.
  await php(`get_role( 'author' )->remove_cap( 'publish_posts' );`);
  assert.match((await one('restore', [`post-${ids.au}`], {}, 'au')).messages[0]!, /not allowed to publish, so it will be a draft/);
  await php(`get_role( 'author' )->add_cap( 'publish_posts' );`);
  const page = await person('ed').ctx.newPage();
  await page.goto(`${site.url}/wp-admin/admin.php?page=lfst-trash`);
  await page.getByRole('rowheader', { name: 'Secret shelf' }).waitFor();
  assert.equal(await page.getByText('locked plugin').count(), 0);
  await page.close();
});

test('the schedule deletes at 30 days and not before, in batches, without running uninstall routines', async () => {
  await php(`foreach ( get_posts( array( 'post_type' => 'any', 'post_status' => 'trash', 'numberposts' => -1 ) ) as $p ) wp_delete_post( $p->ID, true ); global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}lfst_trash" );`);
  for (const s of slots()) fs.rmSync(bin(s), { recursive: true });
  makePlugin('old', { 'uninstall.php': `<?php update_option( 'old_uninstalled', 1 );` });
  await deletePlugin('old/old.php');
  const ids = await json(`global $wpdb;
    $mk = function ( $age ) { $id = wp_insert_post( array( 'post_title' => "Age $age", 'post_status' => 'publish' ) ); wp_trash_post( $id ); update_post_meta( $id, '_wp_trash_meta_time', time() - $age ); return $id; };
    $wpdb->query( "UPDATE {$wpdb->prefix}lfst_trash SET deleted = " . ( time() - 31 * DAY_IN_SECONDS ) );
    $c = wp_insert_comment( array( 'comment_post_ID' => 1, 'comment_content' => 'old', 'comment_approved' => 1 ) ); wp_trash_comment( $c ); update_comment_meta( $c, '_wp_trash_meta_time', time() - 31 * DAY_IN_SECONDS );
    $none = $mk( 5 ); delete_post_meta( $none, '_wp_trash_meta_time' );
    echo wp_json_encode( array( 'exact' => $mk( 30 * DAY_IN_SECONDS ), 'early' => $mk( 30 * DAY_IN_SECONDS - 600 ), 'c' => $c, 'none' => $none ) );`);
  const items = (await list()).items;
  const left = (id: number) => items.find((i) => i.id === `post-${id}`)!.daysLeft;
  assert.deepEqual([left(ids.exact), left(ids.early), left(ids.none)], [0, 1, null]);
  assert.equal(await php(`echo has_action( 'wp_scheduled_delete', 'wp_scheduled_delete' ) ? 'core' : 'ours';`), 'ours');
  await wpOk(site, ['cron', 'event', 'run', 'lfst_trash_purge']);
  assert.deepEqual(await json(`echo wp_json_encode( array( (bool) get_post( ${ids.exact} ), (bool) get_post( ${ids.early} ), (bool) get_comment( ${ids.c} ), (bool) get_post( ${ids.none} ), get_option( 'old_uninstalled' ) ) );`), [false, true, false, true, false]);
  assert.deepEqual(slots(), []);

  await php(`foreach ( range( 1, 45 ) as $n ) { $id = wp_insert_post( array( 'post_title' => "Batch $n", 'post_status' => 'publish' ) ); wp_trash_post( $id ); update_post_meta( $id, '_wp_trash_meta_time', time() - 9 * DAY_IN_SECONDS ); }`);
  assert.equal((await rest('POST', '/liteforge/v1/settings/trash', { days: 0 })).status, 400);
  assert.equal((await rest('POST', '/liteforge/v1/settings/trash', { days: 7 })).body.days, 7);
  const waiting = async () => (await list('&search=Batch')).total;
  await wpOk(site, ['cron', 'event', 'run', 'lfst_trash_purge']);
  assert.equal(await waiting(), 26, 'the early post and 19 of these');
  await wpOk(site, ['cron', 'event', 'run', 'lfst_trash_purge_more']);
  await wpOk(site, ['cron', 'event', 'run', 'lfst_trash_purge_more']);
  assert.equal(await waiting(), 0);
  await rest('POST', '/liteforge/v1/settings/trash', { days: 30 });
});

test('the trash works whatever wp-config.php says about it', async () => {
  const config = path.join(site.root, 'wp-config.php');
  const original = fs.readFileSync(config, 'utf8');
  for (const extra of [`define( 'EMPTY_TRASH_DAYS', 0 );`, `define( 'MEDIA_TRASH', true );`]) {
    fs.writeFileSync(config, original.replace('<?php', `<?php ${extra}`));
    const [post, image] = await json(`echo wp_json_encode( array( wp_insert_post( array( 'post_title' => 'Const', 'post_status' => 'publish', 'post_name' => 'const' ) ), ${upload('const')} ) );`);
    await php(`wp_delete_post( ${post} ); wp_delete_attachment( ${image}, true );`);
    assert.deepEqual(await json(`echo wp_json_encode( array( get_post( ${post} )->post_status, get_post( ${image} )->post_status ) );`), ['trash', 'trash'], extra);
    assert.deepEqual((await act('restore', [`post-${post}`, `post-${image}`])).map((r) => r.status), ['restored', 'restored']);
    assert.equal(await php(`echo get_post_status( ${post} ) . get_post( ${post} )->post_name;`), 'publishconst');
    await php(`foreach ( array( ${post}, ${image} ) as $i ) { wp_delete_post( $i, true ); wp_delete_post( $i, true ); }`);
    assert.deepEqual(await mediaFiles('const'), []);
  }
  fs.writeFileSync(config, original);
});

test('the screen searches, filters, restores in bulk, asks about conflicts, previews and empties', async () => {
  await php(`foreach ( get_posts( array( 'post_type' => 'any', 'post_status' => 'trash', 'numberposts' => -1 ) ) as $p ) wp_delete_post( $p->ID, true );
    $mk = fn( $t, $n, $type = 'page' ) => wp_insert_post( array( 'post_type' => $type, 'post_title' => $t, 'post_name' => $n, 'post_status' => 'publish' ) );
    foreach ( array( 'Tea', 'Coffee', 'Clash', 'Milk' ) as $t ) wp_trash_post( $mk( $t, strtolower( $t ) ) );
    wp_trash_post( $mk( '<img src=x onerror=alert(1)>Juice', 'juice', 'post' ) ); $mk( 'New clash', 'clash' );`);
  const { ctx } = person();
  const page: Page = await ctx.newPage();
  const errors: string[] = [];
  page.on('pageerror', (e) => errors.push(e.message));
  page.on('dialog', (d) => { errors.push(`dialog ${d.message()}`); d.dismiss(); });
  await page.goto(`${site.url}/wp-admin/admin.php?page=lfst-trash`);
  const head = (name: string | RegExp) => page.getByRole('rowheader', { name, exact: true });
  await head('Tea').waitFor();
  await head('Juice').waitFor();
  await page.getByLabel('Type', { exact: true }).selectOption('post:post');
  await head('Tea').waitFor({ state: 'detached' });
  await page.getByLabel('Type', { exact: true }).selectOption('');
  await head('Tea').waitFor();
  await page.getByRole('searchbox').fill('coff');
  await head('Tea').waitFor({ state: 'detached' });
  await head('Coffee').waitFor();
  await page.getByRole('searchbox').fill('');
  for (const n of ['Tea', 'Coffee', 'Clash']) await page.getByRole('checkbox', { name: `Select ${n}`, exact: true }).check();
  await page.getByRole('button', { name: 'Restore selected' }).click();
  const dialog = page.getByRole('dialog');
  await dialog.getByText('This will use “clash-2”.').waitFor();
  await page.getByText('2 items restored.').first().waitFor();
  await dialog.getByRole('button', { name: 'Restore with these changes' }).click();
  await page.getByText('1 item restored.').first().waitFor();
  await head('Milk').waitFor();
  await page.getByRole('button', { name: 'Delete Milk permanently' }).click();
  await dialog.getByText('The item, its settings and its links to categories and menus').waitFor();
  await dialog.getByRole('button', { name: 'Delete permanently' }).click();
  await page.getByText('1 item deleted permanently.').first().waitFor();
  await page.getByRole('button', { name: 'Empty trash' }).click();
  await dialog.getByRole('button', { name: 'Empty trash' }).click();
  await page.getByText('The trash is empty.').waitFor();
  assert.deepEqual(errors, []);
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=trash`);
  await page.getByText('The trash is empty.').waitFor();
  await page.getByLabel('Days to keep deleted items').fill('45');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.getByText('Changes saved.').first().waitFor();
  assert.equal((await list()).days, 45);
  await rest('POST', '/liteforge/v1/settings/trash', { days: 30 });
  assert.deepEqual(errors, []);
  await page.close();
});

test('it behaves the same inside a theme', async () => {
  const theme = content('themes/embed');
  fs.mkdirSync(path.join(theme, 'templates'), { recursive: true });
  fs.writeFileSync(path.join(theme, 'style.css'), '/* Theme Name: Embed */');
  fs.writeFileSync(path.join(theme, 'templates/index.html'), '<!-- wp:post-title /-->');
  fs.writeFileSync(path.join(theme, 'functions.php'), `<?php require_once __DIR__ . '/site-tools/includes/embed.php';`);
  fs.cpSync(content('plugins/liteforge-site-tools'), path.join(theme, 'site-tools'), { recursive: true });
  await wpOk(site, ['plugin', 'deactivate', 'liteforge-site-tools']);
  assert.equal(await php(`echo wp_next_scheduled( 'lfst_trash_purge' ) ? 'yes' : 'no';`), 'no');
  await wpOk(site, ['theme', 'activate', 'embed']);
  await fetch(site.url);
  assert.equal(await php(`echo LFST_IN_THEME ? 'theme' : 'plugin', wp_next_scheduled( 'lfst_trash_purge' ) ? ' yes' : ' no';`), 'theme yes');
  makePlugin('epsilon');
  const ids = await json(`$t = wp_insert_term( 'Embedded', 'category' ); echo wp_json_encode( array( ${upload('embedded')}, $t['term_id'] ) );`);
  assert.equal((await rest('DELETE', `/wp/v2/media/${ids[0]}?force=true`)).status, 200);
  assert.equal((await rest('DELETE', `/wp/v2/categories/${ids[1]}?force=true`)).status, 200);
  assert.equal((await deletePlugin('epsilon/epsilon.php')).success, true);
  const items = (await list()).items;
  assert.deepEqual(items.map((i) => i.type).sort(), ['package:plugin', 'post:attachment', 'term:category']);
  assert.deepEqual((await act('restore', items.map((i) => i.id))).map((r) => [r.status, r.messages]), items.map(() => ['restored', []]));
  assert.equal(await php(`echo get_term( ${ids[1]} )->name . get_post( ${ids[0]} )->post_status;`), 'Embeddedinherit');
  assert.ok(fs.existsSync(content('plugins/epsilon/epsilon.php')));
  const page = await person().ctx.newPage();
  await page.goto(`${site.url}/wp-admin/admin.php?page=lfst-trash`);
  await page.getByText('The trash is empty.').waitFor();
  await page.close();
});

test('on a network, plugins need a super admin, and stay off on every site', async () => {
  await wpOk(site, ['core', 'multisite-convert', '--title=Net']);
  const config = path.join(site.root, 'wp-config.php');
  const host = new URL(site.url).host;
  fs.writeFileSync(config, fs.readFileSync(config, 'utf8').replace('<?php', `<?php define( 'MULTISITE', true ); define( 'SUBDOMAIN_INSTALL', false ); define( 'DOMAIN_CURRENT_SITE', '${host}' ); define( 'PATH_CURRENT_SITE', '/' ); define( 'SITE_ID_CURRENT_SITE', 1 ); define( 'BLOG_ID_CURRENT_SITE', 1 );`));
  await wpOk(site, ['site', 'create', '--slug=two', `--url=${host}`]);
  makePlugin('net');
  const out = await json(`
    foreach ( array( 'plugin', 'file' ) as $f ) require_once ABSPATH . "wp-admin/includes/$f.php";
    $bin = 'Liteforge\\SiteTools\\Trash\\Bin';
    $owner = get_user_by( 'login', 'ed' ); $owner->set_role( 'administrator' );
    update_blog_option( 2, 'active_plugins', array( 'net/net.php' ) );
    $out = array( delete_plugins( array( 'net/net.php' ) ), file_exists( WP_PLUGIN_DIR . '/net' ) );
    $key = $bin::page( array( 'search' => 'net plugin' ), 1, 5 )['items'][0]['id'];
    wp_set_current_user( $owner->ID );
    $out[] = $bin::page( array( 'type' => 'package:plugin' ), 1, 5 )['total']; $out[] = $bin::restore( $key, true )['status']; $out[] = $bin::delete( $key, false )['status'];
    wp_set_current_user( 1 );
    $out[] = $bin::restore( $key, true )['status']; $out[] = get_blog_option( 2, 'active_plugins' );
    switch_to_blog( 2 );
    wp_trash_post( wp_insert_post( array( 'post_title' => 'Second site', 'post_status' => 'publish' ) ) );
    $out[] = $bin::page( array( 'search' => 'Second site' ), 1, 5 )['total'];
    restore_current_blog();
    $out[] = $bin::page( array( 'search' => 'Second site' ), 1, 5 )['total'];
    echo wp_json_encode( $out );`);
  assert.deepEqual(out, [true, false, 0, 'error', 'error', 'restored', [], 1, 0]);
});

test('no PHP notices were logged', () => assert.deepEqual(debugIssues(site), []));
