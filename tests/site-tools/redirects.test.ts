import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import type { Browser, BrowserContext, Page } from 'playwright';
import { REPO_ROOT } from '../../src/paths.ts';
import { adminContext, launchBrowser } from '../../src/verify/browser.ts';
import { createSite, debugIssues, destroySite, wpOk, type Combo, type SiteState } from '../../src/verify/env.ts';

const PARTS = ['liteforge-site-tools.php', 'includes', 'modules/redirects', 'build/admin', 'build/redirects-admin'];
const BROWSER_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Firefox/140.0';
let site: SiteState;
let browser: Browser;
let admin: BrowserContext;
let page: Page;
let ids: Record<string, number>;

const copyTo = (dest: string) => { for (const f of PARTS) fs.cpSync(path.join(REPO_ROOT, 'wp/site-tools', f), path.join(dest, f), { recursive: true }); };

interface Reply { status: number; location: string | undefined; headers: http.IncomingHttpHeaders; body: string }
/** Sends the path exactly as written. fetch() would tidy it first. */
function req(target: string, o: { method?: string; headers?: Record<string, string> } = {}): Promise<Reply> {
  return new Promise((resolve, reject) => {
    const r = http.request({ host: '127.0.0.1', port: site.port, path: site.base + target, method: o.method ?? 'GET', headers: { Host: `127.0.0.1:${site.port}`, 'User-Agent': BROWSER_UA, ...o.headers } }, (res) => {
      const chunks: Buffer[] = [];
      res.on('data', (c) => chunks.push(c)).on('end', () => resolve({ status: res.statusCode!, location: res.headers.location, headers: res.headers, body: Buffer.concat(chunks).toString('utf8') }));
    });
    r.on('error', reject).end();
  });
}
const goes = async (from: string, to: string | null, status = 301, message = from) => {
  const r = await req(from);
  if (to === null) assert.equal(r.location, undefined, `${message} must not redirect, went to ${r.location}`);
  else assert.deepEqual([r.status, r.location], [status, /^https?:/.test(to) ? to : site.url + to], message);
};

let evals = 0;
/** Runs PHP inside the site. The endpoint exists only in this test's must-use plugin and is much faster than WP-CLI. */
async function php(code: string): Promise<string> {
  const file = path.join(site.dir, `eval-${++evals}.php`);
  fs.writeFileSync(file, `<?php use Liteforge\\SiteTools\\Redirects\\{Store,Rule,Path,Pattern,Csv,Matcher,Database_Source,Redirects,Missing_Log,Watcher}; ${code}`);
  const r = await fetch(`${site.url}/wp-admin/admin-ajax.php?action=test_eval&n=${evals}`);
  const text = await r.text();
  assert.equal(r.status, 200, text.slice(0, 500));
  return text;
}
const move = (id: number | undefined, change: string) => php(`wp_update_post( array( 'ID' => ${id}, ${change} ) );`);
const create = async (title: string, slug: string) => Number(await php(`echo wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => '${title}', 'post_name' => '${slug}' ) );`));
interface Result { ok: boolean; r: any }
const api = (p: string, data?: unknown, method = data ? 'POST' : 'GET') => page.evaluate(([url, body, m]) => (window as any).wp.apiFetch({ path: `/liteforge/v1${url}`, method: m, ...(body ? { data: body } : {}) }).then((r: unknown) => ({ ok: true, r }), (e: any) => ({ ok: false, r: e })), [p, data, method] as const) as Promise<Result>;
const save = (data: object) => api('/redirects', data);
const add = async (source: string, target: string, more: object = {}) => { const r = await save({ source, target, ...more }); assert.ok(r.ok, `${source}: ${JSON.stringify(r.r)}`); return r.r; };
const issues = async (data: object) => { const r = await save(data); assert.equal(r.ok, false, `${JSON.stringify(data)} was saved`); return r.r.data.issues as { code: string; level: string; message: string; fix?: any }[]; };
const refused = async (data: object, message: RegExp) => { const r = await save(data); assert.equal(r.ok, false, `${JSON.stringify(data)} was saved`); assert.match(r.r.message, message); };
const clear = () => php('global $wpdb; $wpdb->query( "TRUNCATE {$wpdb->prefix}lfst_redirects" ); $wpdb->query( "TRUNCATE {$wpdb->prefix}lfst_missing" ); delete_option( "lfst_redirects_offers" ); Store::rebuild();');
const list = async (query = '') => (await api(`/redirects${query}`)).r;

/** The PHP 8.1 build of the test environment lacks one extension and says so at every start. */
const notices = () => debugIssues(site).filter((l) => !/PHP Startup: Unable to load dynamic library/.test(l));

async function start(id: string, base = ''): Promise<void> {
  site = await createSite({ id, base, kadence: false, combo: (process.env.LFST_COMBO ?? 'primary') as Combo });
  copyTo(path.join(site.root, 'wp-content/plugins/liteforge-site-tools'));
  fs.writeFileSync(path.join(site.root, 'wp-content/mu-plugins/redirects-test.php'), `<?php
foreach ( array( 'wp_ajax_test_eval', 'wp_ajax_nopriv_test_eval' ) as $h ) { add_action( $h, function () { wp_set_current_user( 1 ); include ${JSON.stringify(`${site.dir.replaceAll('\\', '/')}/eval-`)} . (int) $_GET['n'] . '.php'; exit; } ); }
// Stands in for the trash bin module.
add_filter( 'lfst_trash_record', function ( $stored, $type, $id, $label, $data ) { if ( ! get_option( 'test_bin' ) ) { return $stored; } update_option( 'test_bin', compact( 'type', 'id', 'label', 'data' ) ); return true; }, 10, 5 );
if ( isset( $_SERVER['HTTP_X_COUNT'] ) ) {
  define( 'SAVEQUERIES', true );
  add_filter( 'do_parse_request', function ( $p ) { $GLOBALS['t0'] = hrtime( true ); return $p; }, 0 );
  add_filter( 'do_parse_request', function ( $p ) { global $wpdb; header( 'X-Lookup: ' . ( hrtime( true ) - $GLOBALS['t0'] ) / 1000 . ' ' . count( array_filter( $wpdb->queries, fn( $q ) => preg_match( '/FROM .wp_lfst_redirects/', $q[0] ) ) ) ); return $p; }, 2 );
}`);
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
}
async function openAdmin(query = ''): Promise<void> {
  // The first admin page compiles WordPress and can outlast the navigation timeout on a busy machine.
  admin ??= await adminContext(browser, site).catch(() => adminContext(browser, site));
  page ??= await admin.newPage();
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=redirects${query}`);
  await page.waitForFunction(() => (window as any).wp?.apiFetch);
}

before(async () => {
  await start('t-redirects');
  ids = JSON.parse(await php(`
    $p = fn( $a ) => wp_insert_post( $a + array( 'post_status' => 'publish', 'post_type' => 'page', 'post_author' => 1 ), true );
    $ids['about'] = $p( array( 'post_title' => 'About us', 'post_name' => 'about' ) );
    $ids['team'] = $p( array( 'post_title' => 'Team', 'post_name' => 'team', 'post_parent' => $ids['about'] ) );
    $ids['ada'] = $p( array( 'post_title' => 'Ada', 'post_name' => 'ada', 'post_parent' => $ids['team'] ) );
    $ids['contact'] = $p( array( 'post_title' => 'Contact', 'post_name' => 'contact' ) );
    $ids['draft'] = $p( array( 'post_title' => 'Plans', 'post_name' => 'plans', 'post_status' => 'draft' ) );
    $ids['post'] = $p( array( 'post_title' => 'News item', 'post_name' => 'news-item', 'post_type' => 'post' ) );
    wp_create_user( 'editor1', 'editor-pass', 'e@example.test' ); ( new WP_User( get_user_by( 'login', 'editor1' )->ID ) )->set_role( 'editor' );
    echo wp_json_encode( $ids );`));
  browser = await launchBrowser();
  await openAdmin();
});
after(async () => {
  await browser?.close();
  await destroySite('t-redirects');
  await destroySite('t-redirects-sub');
});

beforeEach(() => clear());

test('matches exact, wildcard and pattern addresses with every status', async () => {
  await add('/about.html', '', { postId: ids.about });
  for (const status of [302, 307, 308]) await add(`/s${status}`, '/contact/', { status });
  await goes('/about.html', '/about/');
  await goes('/ABOUT.html/', '/about/', 301, 'case and slash are ignored by default');
  for (const status of [302, 307, 308]) await goes(`/s${status}/`, '/contact/', status);
  assert.match((await req('/about.html')).headers['cache-control']!, /max-age=3600/);
  assert.match((await req('/s302')).headers['cache-control']!, /no-cache/);
  assert.equal((await req('/about.html', { method: 'HEAD' })).status, 301);

  await add('/closed', '', { status: 410 });
  const gone = await req('/closed/');
  assert.equal(gone.status, 410);
  assert.match(gone.body, /<html/, '410 shows the theme');

  await add('/Case', '/contact/?exact', { ignoreCase: false, ignoreSlash: false });
  await goes('/Case', '/contact/?exact');
  await goes('/case', null);
  await goes('/Case/', null);

  await add('/blog/*', '/news/$1', { kind: 'wildcard' });
  await add('/blog/special/*', '/contact/', { kind: 'wildcard' });
  await add('/shop/*/item-*.html', '/products/$2?cat=$1', { kind: 'wildcard' });
  await goes('/blog/2019/My-Post/', '/news/2019/My-Post/');
  await goes('/blog', '/news/', 301, 'the folder itself');
  await goes('/blog/special/x', '/contact/', 301, 'the longest prefix wins');
  await goes('/blogger', null);
  await goes('/shop/a&b=c/item-9.html', '/products/9?cat=a%26b%3Dc', 301, 'captured text cannot add parameters');

  await add('^/archive/(\\d{4})/(?:p-)?([a-z-]+)$', '/$2/?y=$1', { kind: 'regex' });
  await goes('/archive/2020/p-hello', '/hello/?y=2020');
  await goes('/archive/20/hello', null);
});

test('handles query parameters', async () => {
  await add('/index.php?page=about&x=1', '/about/');
  await goes('/index.php?x=1&utm=2&page=about', '/about/');
  await goes('/index.php?page=other', '/?page=other', 301, 'only the WordPress clean-up of index.php');
  await add('/q-ignore', '/contact/');
  await goes('/q-ignore?a=1', '/contact/');
  await add('/q-pass', '/contact/?from=old', { query: 'pass' });
  await goes('/q-pass?a=1&from=evil&b[]=x%20y', '/contact/?from=old&a=1&b[]=x%20y');
  await refused({ source: '/x', target: '/y', query: 'require' }, /parameters that must be present/);
});

test('non-ASCII and oddly encoded addresses', async () => {
  await add('/über uns/café.html', '/contact/');
  await add('/日本/*', '/neu/$1', { kind: 'wildcard' });
  await add('/caf%E9', '/contact/?latin');
  await goes('/%C3%BCber%20uns/caf%c3%a9.html', '/contact/');
  await goes('/%C3%9CBER%20UNS/CAF%C3%89.HTML', '/contact/', 301, 'capital letters outside ASCII');
  await goes('/%E6%97%A5%E6%9C%AC/%C3%84pfel/%E2%9C%93', '/neu/%C3%84pfel/%E2%9C%93');
  await goes('/caf%E9', '/contact/?latin', 301, 'a path that is not UTF-8');
  await goes('/caf%e8', null);
});

test('hostile requests cannot leave the site or inject headers', async () => {
  await add('/go/*', '/$1', { kind: 'wildcard', query: 'pass' });
  await add('/ext/*', 'https://shop.example/a/$1', { kind: 'wildcard', query: 'pass' });
  const hosts = ['/go//evil.test/', '/go/%2F%2Fevil.test', '/go/%5C%5Cevil.test', '/go/\\evil.test', '/go/https://evil.test/', '/go/@evil.test', '/go/.evil.test', '/go/%09//evil.test', '/go/x?url=//evil.test&next=https://evil.test'];
  for (const p of hosts) {
    const r = await req(p);
    if (r.location) assert.equal(new URL(r.location, site.url).origin, new URL(site.url).origin, `${p} went to ${r.location}`);
  }
  for (const p of ['/ext//evil.test', '/ext/@evil.test', '/ext/%0d%0aSet-Cookie:%20a=b', '/ext/x?a=%0d%0aSet-Cookie:%20a=b', '/ext/$1']) {
    const r = await req(p);
    assert.equal(new URL(r.location!).host, 'shop.example', p);
    assert.equal(r.headers['set-cookie'], undefined, p);
    assert.ok(!/[\r\n]/.test(r.location!));
  }
  for (const p of ['/ext/../../secret', '/ext/%2e%2e/%2e%2e/secret', '/ext/..%2f..', `/ext/${'a'.repeat(5000)}`]) await goes(p, p.includes('%2f') ? 'https://shop.example/a/..%2F..' : null);
  assert.equal(new URL((await req('//evil.test/go/x')).location ?? '', site.url).origin, new URL(site.url).origin);
  await refused({ source: '/x*', target: 'https://$1', kind: 'wildcard' }, /site name/);
  await refused({ source: '/x*', target: 'https://a.test$1/', kind: 'wildcard' }, /site name/);
  await refused({ source: '/x', target: 'https://good.test@evil.test/' }, /site name/);
  await refused({ source: '/x', target: 'javascript:alert(1)' }, /Start the new address/);
  await refused({ source: '/x', target: '//evil.test' }, /Start the new address/);
  await refused({ source: '/x', target: '/\\evil.test' }, /Start the new address/);
  await refused({ source: '/x', target: '/y\r\nSet-Cookie: a=b' }, /invalid characters/);
  await refused({ source: 'https://other.test/x', target: '/y' }, /must be on this site/);
  await refused({ source: '/x', target: '/y/$1' }, /captured part/);
});

test('patterns are limited and cannot stall a request', async () => {
  for (const p of ['^/(a+)+$', '^/(?:a*b?)*$', '^/((x+)y)+$', '^/(\\w+\\s?)*z$', '^/.*.*.*.*.*z$']) await refused({ kind: 'regex', source: p, target: '/y' }, /too long to check/);
  await refused({ kind: 'regex', source: '/a', target: '/y' }, /Start the pattern/);
  await refused({ kind: 'regex', source: '^/(a', target: '/y' }, /not valid/);
  await refused({ kind: 'regex', source: '^/(a)\\1', target: '/y' }, /not supported/);
  await refused({ kind: 'regex', source: '^/(?R)', target: '/y' }, /Only plain groups/);
  await refused({ kind: 'regex', source: `^/${'a'.repeat(300)}`, target: '/y' }, /too long/);
  await refused({ kind: 'regex', source: '^/a$', target: '/y$1' }, /captured part/);
  // A slow pattern that got into the table some other way still ends quickly.
  const [found, ms] = JSON.parse(await php(`$t = hrtime( true ); $r = Pattern::run( '^/(a+)+$', false, '/' . str_repeat( 'a', 900 ) . '!' ); echo wp_json_encode( array( $r, ( hrtime( true ) - $t ) / 1e6 ) );`));
  assert.equal(found, null);
  assert.ok(ms < 100, `${ms} ms`);
});

test('never redirects WordPress itself or other request methods', async () => {
  for (const source of ['/wp-admin/', '/wp-login.php', '/wp-json/x', '/index.php/wp-json/x', '/wp-cron.php', '/xmlrpc.php']) await refused({ source, target: '/y' }, /WordPress needs this address/);
  await refused({ source: '/wp-admin/*', target: '/y', kind: 'wildcard' }, /WordPress needs this address/);
  await add('/*', 'https://new.example/$1', { kind: 'wildcard', force: true });
  await goes('/anything', 'https://new.example/anything');
  await goes('/about/', 'https://new.example/about/', 301, 'a redirect wins over a page');
  for (const p of ['/wp-login.php', '/wp-admin/', '/wp-json/', '/wp-json/wp/v2/pages', '/?rest_route=/', '/wp-admin/admin-ajax.php?action=x', '/wp-cron.php', '/xmlrpc.php']) {
    const r = await req(p);
    assert.ok(!r.location?.includes('new.example'), `${p} went to ${r.location}`);
  }
  for (const method of ['POST', 'PUT', 'DELETE', 'OPTIONS']) assert.equal((await req('/anything', { method })).location, undefined, method);
});

test('explains loops, chains, duplicates and conflicts and applies the fixes', async () => {
  assert.equal((await issues({ source: '/a', target: '/a/' }))[0]!.code, 'self');
  assert.equal((await issues({ source: '/a/*', target: '/a/b/$1', kind: 'wildcard' }))[0]!.code, 'loop');
  assert.equal((await issues({ source: '^/a/(.*)$', target: '/a/b/$1', kind: 'regex' }))[0]!.code, 'loop');

  const ab = await add('/a', '/b');
  await add('/b', '/c', { force: true });
  const loop = await issues({ source: '/c', target: '/a' });
  assert.equal(loop[0]!.code, 'loop');
  assert.match(loop[0]!.message, /\/a → \/b/);
  assert.equal((await save({ source: '/c', target: '/a', force: true })).ok, false, 'force does not allow a loop');

  const duplicate = await issues({ source: '/A/', target: '/z' });
  assert.equal(duplicate[0]!.code, 'duplicate');
  assert.deepEqual(duplicate[0]!.fix.remove, [ab.id]);
  await add('/A/', '/c', duplicate[0]!.fix);
  assert.equal((await list('?search=%2Fa')).total, 1);
  await goes('/a', '/c');

  const chain = await issues({ source: '/start', target: '/b' });
  assert.equal(chain[0]!.code, 'chain');
  await add('/start', chain[0]!.fix.values.target);
  await goes('/start', '/c');

  const before = await issues({ source: '/c', target: '/contact/' });
  assert.equal(before[0]!.code, 'chain_before');
  await add('/c', '/contact/', { retarget: true });
  for (const p of ['/a', '/b', '/start']) await goes(p, '/contact/');

  const live = await issues({ source: '/about/', target: '/contact/' });
  assert.match(live[0]!.message, /About us/);
  assert.match((await issues({ source: '/about/*', target: '/contact/', kind: 'wildcard' }))[0]!.message, /3 pages.*including/);
  assert.match((await issues({ source: '/', target: '/contact/' }))[0]!.message, /home page/);
  assert.equal((await issues({ source: '/license.txt', target: '/contact/' }))[0]!.code, 'file');
  assert.equal((await issues({ source: '/soon', target: '', postId: ids.draft }))[0]!.code, 'target_hidden');
  await clear();

  // Loops that reach the table another way are ignored instead of sent to visitors.
  await php(`foreach ( array( '/l1' => '/l2', '/l2' => '/l3', '/l3' => '/l1', '/same' => '/same/' ) as $a => $b ) { $r = Rule::make( array( 'source' => $a, 'target' => $b ), 'stored' ); Store::insert( array( $r ) ); }`);
  for (const p of ['/l1', '/l2', '/l3', '/same']) assert.equal((await req(p)).status, 404, p);
  assert.equal((await api('/redirects/test?address=/l1')).r.end, 'loop');
  const off = (await list('?search=/l3')).items[0];
  assert.equal((await api('/redirects/bulk', { action: 'disable', ids: [off.id] })).r.done, 1);
  await goes('/l1', '/l2');
  assert.match((await api('/redirects/bulk', { action: 'enable', ids: [off.id] })).r.errors[0], /loop/);
});

test('follows pages that move, including the pages below them', async () => {
  await add('/typed', '/about/team/');
  await move(ids.about, "'post_name' => 'company'");
  await goes('/about/', '/company/');
  await goes('/about/team/', '/company/team/');
  await goes('/about/team/ada/', '/company/team/ada/');
  await goes('/typed', '/company/team/', 301, 'a typed target follows the page');
  await move(ids.team, "'post_parent' => 0");
  await goes('/about/team/', '/team/', 301, 'one step after two moves');
  await goes('/company/team/ada/', '/team/ada/');
  // Moving back frees the address again.
  await move(ids.team, `'post_parent' => ${ids.about}`);
  await move(ids.about, "'post_name' => 'about'");
  for (const p of ['/about/', '/about/team/', '/about/team/ada/']) assert.equal((await req(p)).status, 200, p);
  await goes('/company/', '/about/');

  // New content may take an address that only an automatic redirect holds.
  const id = await create('Company', 'company');
  assert.equal((await req('/company/')).status, 200);
  await php(`wp_delete_post( ${id}, true );`);

  // WordPress redirects renamed posts itself.
  const count = (await list()).total;
  await move(ids.post, "'post_name' => 'news-renamed'");
  await goes('/news-item/', '/news-renamed/');
  assert.equal((await list()).total, count, 'no duplicate for posts');
  const back = await issues({ source: '/news-renamed/', target: '/news-item/', force: true });
  assert.equal(back[0]!.code, 'loop', 'loops through the WordPress redirect are found');

  const settings = await api('/settings/redirects', { auto_redirect: false });
  assert.ok(settings.ok);
  await move(ids.contact, "'post_name' => 'reach-us'");
  assert.equal((await list()).total, count);
  await move(ids.contact, "'post_name' => 'contact'");
  await api('/settings/redirects', { auto_redirect: true });
});

test('offers a redirect for trashed content and does not add one', async () => {
  const id = await create('Old offer &amp; more', 'old-offer');
  await page.goto(`${site.url}/wp-admin/edit.php?post_type=page`);
  await page.locator(`#post-${id}`).hover();
  await Promise.all([page.waitForURL(/trashed=1/), page.locator(`#post-${id} .submitdelete`).click()]);
  const link = page.getByRole('link', { name: /Redirect “Old offer & more”/ });
  await link.waitFor();
  assert.equal((await req('/old-offer/')).status, 404);
  await link.click();
  assert.equal(await page.getByLabel('Old address').inputValue(), '/old-offer/');
  await page.getByRole('button', { name: 'Cancel' }).click();
  await page.getByRole('button', { name: 'Dismiss /old-offer/' }).click();
  await page.getByText('Deleted pages without a redirect').waitFor({ state: 'detached' });
  assert.deepEqual((await api('/redirects/offers')).r, []);
});

test('the not found log counts, filters and stays small', async () => {
  await req('/lost/?email=a@b.test', { headers: { Referer: `${site.url}/about/?secret=1` } });
  await req('/lost');
  await req('/lost', { headers: { Referer: 'https://other.test/links/page?q=private' } });
  await req('/lost', { headers: { 'User-Agent': 'curl/8.0' } });
  await req('/crawled', { headers: { 'User-Agent': 'Mozilla/5.0 (compatible; Googlebot/2.1)' } });
  for (const p of ['/.env', '/wp-content/plugins/x/readme.txt', '/user/jo@example.test', '/about/']) await req(p);
  await req('/lost', { method: 'POST' });
  const log = (await api('/redirects/missing')).r;
  assert.deepEqual(log.items.map((i: any) => [i.path, i.hits, i.referrer, i.external]), [['/lost/', 3, '/links/page', true], ['/crawled', 1, '', false]]);
  const raw = await php('global $wpdb; echo wp_json_encode( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}lfst_missing" ) );');
  assert.ok(!/127\.0\.0\.1|private|secret|a@b|other\.test/.test(raw), raw);

  await add('/lost', '/contact/');
  assert.deepEqual((await api('/redirects/missing')).r.items.map((i: any) => i.path), ['/crawled'], 'a new redirect clears its row');
  await api('/settings/redirects', { log_404: false });
  await req('/not-logged');
  assert.equal((await api('/redirects/missing')).r.total, 1);
  await api('/settings/redirects', { log_404: true, log_days: 7 });

  const [rows, kept, old] = JSON.parse(await php(`global $wpdb; $t = Missing_Log::table(); $now = gmdate( 'Y-m-d H:i:s' );
    for ( $i = 0; $i < 1000; $i++ ) { $wpdb->insert( $t, array( 'path_hash' => md5( "x$i" ), 'path' => "/x$i", 'hits' => 2, 'first_seen' => $now, 'last_seen' => $now ) ); }
    $add = new ReflectionMethod( Missing_Log::class, 'add' ); $add->invoke( null, '/new-one', '', false );
    $n = $wpdb->get_var( "SELECT COUNT(*) FROM $t" ); $k = $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE hits > 1" );
    $wpdb->query( "UPDATE $t SET last_seen = '2020-01-01 00:00:00' WHERE id % 2" ); Missing_Log::cleanup();
    echo wp_json_encode( array( (int) $n, (int) $k, (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE last_seen < '2021-01-01'" ) ) );`));
  assert.deepEqual([rows, kept, old], [1000, 1000, 0]);
  assert.ok((await api('/redirects/missing', undefined, 'DELETE')).r.deleted > 0);
  assert.equal((await api('/redirects/missing')).r.total, 0);
});

test('deleting goes through the trash bin and can be undone', async () => {
  const saved = await add('/binned', '/contact/', { status: 302 });
  await req('/binned');
  await php(`update_option( 'test_bin', 1 );`);
  assert.equal((await api('/redirects/bulk', { action: 'delete', ids: [saved.id] })).r.done, 1);
  await goes('/binned', null);
  const restore = `$b = get_option( 'test_bin' ); $r = apply_filters( 'lfst_restore_record', false, $b['type'], $b['id'], $b['data'] ); echo is_wp_error( $r ) ? $r->get_error_message() : wp_json_encode( array( $r, $b['type'], $b['label'], Store::get( $b['id'] )->hits ) );`;
  assert.deepEqual(JSON.parse(await php(restore)), [true, 'redirect', '/binned → /contact/', 1]);
  await goes('/binned', '/contact/', 302);
  assert.match(await php(restore), /already has a redirect/);
  assert.equal(await php(`echo wp_json_encode( apply_filters( 'lfst_restore_record', false, 'form', 1, array() ) );`), 'false');
  // Without a bin the redirect is simply deleted.
  await php(`delete_option( 'test_bin' );`);
  await api('/redirects/bulk', { action: 'delete', ids: [saved.id] });
  assert.equal((await list()).total, 0);
});

test('theme setup can run twice', async () => {
  const run = `do_action( 'lfst_import_redirects', array( array( 'from' => '/about.html', 'to' => '/about/' ), array( 'from' => '/index.html', 'to' => '/' ), array( 'from' => '/x.html', 'to' => 'https://evil.test/' ), array( 'from' => '/loop/', 'to' => '/loop' ), array( 'from' => '/About.html', 'to' => '/contact/' ), 'junk', array( 'from' => array(), 'to' => 1 ) ) ); echo Store::count();`;
  assert.equal(await php(run), '2');
  assert.equal(await php(run), '2');
  await goes('/about.html', '/about/');
  await goes('/index.html', '/');
  await goes('/x.html', null);
  assert.equal((await list('?origin=setup&search=about')).items[0].postId, ids.about, 'linked to the page');
});

test('imports with a preview and exports safely', async () => {
  await add('/keep', '/contact/');
  const csv = ['Source;Target;Status;Note', '/one.html;/about/;301;x', '/two/*;/news/$1;302;', '/keep;/about/;301;', '/bad;ftp://x;301;', '/bad2;/y;999;', '/ONE.html/;/contact/;301;', '/r1;/r2;301;', '/r2;/r1;301;', '/out;https://partner.example/;;', '/contact/;/about/;;', '"/quoted;x";/about/;;'].join('\r\n');
  const preview = (await api('/redirects/import', { csv })).r;
  assert.deepEqual(preview.counts, { create: 5, update: 0, skip: 1, error: 5 });
  assert.equal((await list()).total, 1, 'a preview saves nothing');
  const message = (line: number) => preview.rows.find((r: any) => r.line === line).message;
  assert.match(message(5), /Start the new address/);
  assert.match(message(6), /status codes/);
  assert.match(message(7), /Line 2/);
  assert.match(message(8), /loop/);
  assert.match(message(10), /another site: partner\.example/);
  assert.match(message(11), /Hides this page: Contact/);
  assert.equal((await api('/redirects/import', { csv, commit: true })).r.counts.create, 5);
  assert.equal((await api('/redirects/import', { csv, commit: true })).r.counts.create, 0, 'a second import adds nothing');
  await goes('/two/x', '/news/x', 302);
  assert.equal((await api('/redirects/import', { csv: 'source,target\n/keep,/about/', replace: true, commit: true })).r.counts.update, 1);
  await goes('/keep', '/about/');
  assert.match((await api('/redirects/import', { csv: 'source,target\n' })).r.message, /no rows/);
  assert.match((await api('/redirects/import', { csv: 'a\0b' })).r.message, /UTF-8/);

  // A formula can only reach a cell through data saved by other code, because addresses start with / or https.
  await php(`global $wpdb; $wpdb->insert( $wpdb->prefix . 'lfst_redirects', array( 'source' => '=HYPERLINK("https://evil.test")', 'target' => '+1', 'lookup_key' => 'x', 'source_hash' => 'x' ) );`);
  const url = await page.evaluate(() => (window as any).lfstRedirects?.exportUrl);
  const file = await (await admin.request.get(url)).text();
  assert.match(file, /^\uFEFF?source,target,status/);
  assert.match(file, /"'=HYPERLINK\(""https:\/\/evil\.test""\)",'\+1,/);
  assert.ok(!/(^|,)"?[=+@]/m.test(file), 'no cell starts a formula');
  assert.deepEqual(JSON.parse(await php(`$plain = new ReflectionMethod( Csv::class, 'plain_cell' ); $out = array(); foreach ( array( '=1', '-x', "'=1", "'a", '/a', "\\t=1", '@x' ) as $v ) { $out[] = $plain->invoke( null, Csv::safe_cell( $v ) ) === $v; } echo wp_json_encode( $out );`)), Array(7).fill(true));

  // The export can be read back unchanged.
  await clear();
  await add('/日本 x?a=1&b=2', '', { postId: ids.team, status: 307 });
  await add('^/p/(\\d+),"x"$', 'https://shop.example/?p=$1#a', { kind: 'regex', ignoreCase: false, query: 'pass' });
  await add('/w/*/z', '/q/$1', { kind: 'wildcard', enabled: false });
  const dump = `echo wp_json_encode( array_map( function ( $r ) { $r = $r->to_row(); unset( $r['id'], $r['origin'] ); return $r; }, Store::all() ) );`;
  const [first, exported] = [await php(dump), await (await admin.request.get(url)).text()];
  await clear();
  const again = await api('/redirects/import', { csv: exported, commit: true });
  assert.equal(again.r.counts.create, 3, JSON.stringify(again.r.rows));
  assert.equal(await php(dump), first);
});

test('only administrators can manage redirects', async () => {
  const calls: [string, string][] = [['', 'GET'], ['', 'POST'], ['/1', 'POST'], ['/bulk', 'POST'], ['/test?address=/a', 'GET'], ['/import', 'POST'], ['/missing', 'GET'], ['/missing', 'DELETE'], ['/missing/1', 'DELETE'], ['/offers', 'GET'], ['/offers/1', 'DELETE']];
  const body = JSON.stringify({ source: '/hack', target: '/x', action: 'delete', ids: [1], csv: 'a,b' });
  for (const [p, method] of calls) {
    const r = await fetch(`${site.url}/wp-json/liteforge/v1/redirects${p}`, { method, headers: { 'Content-Type': 'application/json' }, ...(method === 'POST' ? { body } : {}) });
    assert.equal(r.status, 401, `${method} ${p} signed out`);
  }
  const ctx = await adminContext(browser, { ...site, adminUser: 'editor1', adminPass: 'editor-pass' });
  const p = await ctx.newPage();
  await p.goto(`${site.url}/wp-admin/post-new.php`);
  await p.waitForFunction(() => (window as any).wp?.apiFetch);
  for (const [route, method] of calls) {
    const status = await p.evaluate(([r, m, b]) => (window as any).wp.apiFetch({ path: `/liteforge/v1/redirects${r}`, method: m, ...(m === 'POST' ? { body: b, headers: { 'Content-Type': 'application/json' } } : {}) }).then(() => 200, (e: any) => e.data.status), [route, method, body] as const);
    assert.equal(status, 403, `${method} ${route} as editor`);
  }
  assert.equal((await ctx.request.get(`${site.url}/wp-admin/admin-post.php?action=lfst_redirects_export`)).status(), 403);
  await ctx.close();
  // A signed-in administrator without the nonce is refused as well.
  assert.equal((await admin.request.post(`${site.url}/wp-json/liteforge/v1/redirects`, { data: { source: '/hack', target: '/x' } })).status(), 401);
  assert.equal((await admin.request.get(`${site.url}/wp-admin/admin-post.php?action=lfst_redirects_export`)).status(), 403);
  assert.equal((await list()).total, 0);
});

test('the screen adds, explains, edits and deletes', async () => {
  await openAdmin();
  await page.getByRole('button', { name: 'Add redirect' }).click();
  await page.getByLabel('Old address').fill('/old-team');
  await page.getByRole('combobox', { name: 'New page' }).fill('Team');
  await page.getByRole('option', { name: /Team/ }).first().click();
  await page.getByRole('button', { name: 'Save redirect' }).click();
  await page.getByText('Redirect saved for /old-team.').first().waitFor();
  await goes('/old-team', '/about/team/');
  assert.equal((await list()).items[0].postId, ids.team);

  await page.getByRole('button', { name: 'Add redirect' }).click();
  await page.getByLabel('Old address').fill('/old-team/');
  await page.getByLabel('An address').check();
  await page.getByLabel('New address').fill('https://partner.example/x');
  await page.getByText('visitors leave this site and go to partner.example.').waitFor();
  await page.getByRole('button', { name: 'Save redirect' }).click();
  await page.getByRole('button', { name: 'Replace the existing redirect' }).click();
  await page.locator('.lfst-redirect-table').getByText('Another site').waitFor();
  await goes('/old-team', 'https://partner.example/x');

  await page.getByRole('button', { name: 'Edit /old-team/' }).click();
  await page.getByLabel('Old address').fill('/about/');
  await page.getByRole('button', { name: 'Save redirect' }).click();
  await page.getByText('This address is in use by: About us.').first().waitFor();
  await page.getByRole('button', { name: 'Save anyway' }).click();
  await page.getByText('Hides a page: About us.').waitFor();
  await page.getByText('Test an address').click();
  await page.getByLabel('Address to test').fill('/about/');
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByText('Visitors take this route:').waitFor();

  page.once('dialog', (d) => d.accept());
  await page.getByRole('button', { name: 'Delete /about/' }).click();
  await page.getByText('No redirects yet.').waitFor();

  await req('/missing-link', { headers: { Referer: `${site.url}/about/` } });
  await page.getByRole('tab', { name: 'Not found' }).click();
  await page.getByRole('button', { name: 'Add a redirect for /missing-link' }).click();
  assert.equal(await page.getByLabel('Old address').inputValue(), '/missing-link');

  await page.getByRole('tab', { name: 'Import and export' }).click();
  await page.locator('.lfst-redirects input[type=file]').setInputFiles({ name: 'r.csv', mimeType: 'text/csv', buffer: Buffer.from('source,target\n/caf\xe9,/contact/\n/nope,mailto:x\n', 'latin1') });
  await page.getByText('Preview. To add: 1. To replace: 0. To skip: 0. Errors: 1.').waitFor();
  await page.getByRole('button', { name: 'Import the rows without errors' }).click();
  await page.getByText('Import finished. Added: 1.').waitFor();
  await goes('/caf%C3%A9', '/contact/');
});

test('stays fast with 5,000 redirects', async (t) => {
  const measure = async (p: string) => { const times: number[] = []; let queries = 0; for (let i = 0; i < 15; i++) { const [us, q] = String((await req(p, { headers: { 'X-Count': '1' } })).headers['x-lookup']).split(' ').map(Number); times.push(us!); queries = Math.max(queries, q!); } return { us: times.sort((a, b) => a - b)[7]!, queries }; };
  const empty = await measure('/about/');
  const csv = ['source,target,status', ...Array.from({ length: 4950 }, (_, i) => `/old/section-${i % 50}/page-${i}.html,/new/${i},301`), ...Array.from({ length: 50 }, (_, i) => `/wild-${i}/*,/w/$1,301`)].join('\n');
  let t0 = performance.now();
  const preview = (await api('/redirects/import', { csv })).r;
  const previewMs = performance.now() - t0;
  assert.equal(preview.counts.create, 5000);
  t0 = performance.now();
  assert.equal((await api('/redirects/import', { csv, commit: true })).r.counts.create, 5000);
  const importMs = performance.now() - t0;
  const live = await measure('/about/');
  const miss = await measure('/no-such-page/deep/path.html');
  await goes('/old/section-49/page-4949.html', '/new/4949');
  await goes('/wild-49/a/b', '/w/a/b');
  const [hit, bytes, passed] = JSON.parse(await php(`$s = array(); for ( $i = 0; $i < 200; $i++ ) { $t = hrtime( true ); $r = Matcher::trace( new Database_Source(), '/old/section-' . ( $i * 7 % 50 ) . '/page-' . $i * 7 . '.html', '' ); $s[] = ( hrtime( true ) - $t ) / 1000; if ( ! $r['steps'] ) { exit( 'missing ' . $i ); } } sort( $s );
    $index = Store::index(); $bits = base64_decode( $index['bits'] ); $n = 0; for ( $i = 0; $i < 20000; $i++ ) { $n += count( Store::possible( $bits, array( md5( "unknown $i" ) ) ) ); }
    echo wp_json_encode( array( $s[100], strlen( serialize( $index ) ), $n / 20000 ) );`));
  t0 = performance.now();
  await add('/one-more', '/contact/');
  t.diagnostic(`lookup on a live page: ${empty.us.toFixed(0)} us without redirects, ${live.us.toFixed(0)} us with 5,000; unknown address ${miss.us.toFixed(0)} us; match ${hit.toFixed(0)} us; index ${bytes} bytes; false positives ${(passed * 100).toFixed(2)}%; preview ${previewMs.toFixed(0)} ms; import ${importMs.toFixed(0)} ms; save one ${(performance.now() - t0).toFixed(0)} ms`);
  assert.equal(live.queries, 0, 'no query on a page that resolves');
  assert.ok(live.us < 3000 && hit < 5000, `${live.us} us, ${hit} us`);
  assert.ok(passed < 0.02);
  assert.ok(bytes < 15000);
});

test('works the same when a theme carries the code', async () => {
  await wpOk(site, ['plugin', 'deactivate', 'liteforge-site-tools']);
  const theme = path.join(site.root, 'wp-content/themes', await wpOk(site, ['theme', 'list', '--status=active', '--field=name']));
  copyTo(path.join(theme, 'site-tools'));
  fs.appendFileSync(path.join(theme, 'functions.php'), "\nrequire_once __DIR__ . '/site-tools/includes/embed.php';\n");
  // Tables are created when first needed, because no activation hook runs here.
  await php('global $wpdb; $wpdb->query( "DROP TABLE {$wpdb->prefix}lfst_redirects, {$wpdb->prefix}lfst_missing" ); delete_option( "lfst_redirects_db" ); delete_option( "lfst_redirects_index" );');
  assert.equal((await req('/theme-old')).status, 404);
  await openAdmin();
  await page.getByRole('tab', { name: 'Not found' }).waitFor();
  assert.equal(await page.locator('.wrap > h1').innerText(), 'Theme settings');
  assert.match(await page.locator('script#lfst-redirects-admin-js').getAttribute('src') ?? '', /\/themes\//);
  assert.deepEqual((await api('/redirects/missing')).r.items.map((i: any) => i.path), ['/theme-old']);
  await add('/theme-old', '/contact/');
  await goes('/theme-old', '/contact/');
  assert.notEqual(await php(`echo wp_next_scheduled( 'lfst_redirects_cleanup' );`), '');
  await move(ids.about, "'post_name' => 'company'");
  await goes('/about/team/', '/company/team/');
  assert.deepEqual(notices(), []);
});

test('works in a subdirectory', async () => {
  await admin.close();
  await destroySite('t-redirects');
  admin = page = undefined as never;
  await start('t-redirects-sub', '/blog');
  await openAdmin();
  const wrong = await add('/blog/old.html', '/blog/new/');
  assert.deepEqual([wrong.source, wrong.target], ['/old.html', '/new/'], 'the folder may be typed');
  await add(`${site.url}/full`, `${site.url}/there/?a=1`);
  await add(`${site.url}/blog/deep`, '/x/');
  await add('/w/*', '/$1', { kind: 'wildcard' });
  await goes('/old.html', '/new/');
  await goes('/full', '/there/?a=1');
  await goes('/blog/deep', '/x/');
  await goes('/deep', null);
  await goes('/w//evil.test/x', '/evil.test/x');
  assert.equal((await req('/wp-login.php')).status, 200);
  // An address outside the folder belongs to another site.
  assert.equal((await add('/root', `http://127.0.0.1:${site.port}/other/`)).external, `127.0.0.1:${site.port}`);
  await php(`do_action( 'lfst_import_redirects', array( array( 'from' => '/blog/a.html', 'to' => '/b/' ) ) );`);
  await goes('/blog/a.html', '/b/');
  const url = await page.evaluate(() => (window as any).lfstRedirects.exportUrl);
  const csv = await (await admin.request.get(url)).text();
  assert.match(csv, new RegExp(`${site.url}/blog/a\\.html`), 'an ambiguous path is exported in full');
  assert.deepEqual((await api('/redirects/import', { csv })).r.counts, { create: 0, update: 0, skip: 6, error: 0 });
  assert.deepEqual(notices(), []);
});
