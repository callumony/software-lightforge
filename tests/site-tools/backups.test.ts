/** Backups module: full round trips, interruptions, damage, hostile uploads, rollback, limits, schedule, access, secrets and S3. */
import assert from 'node:assert/strict';
import { createHash, createHmac, randomBytes } from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import type { AddressInfo } from 'node:net';
import path from 'node:path';
import { after, before, test } from 'node:test';
import type { APIResponse, Browser, BrowserContext } from 'playwright';
import { REPO_ROOT } from '../../src/paths.ts';
import { adminContext, launchBrowser } from '../../src/verify/browser.ts';
import { createSite, debugIssues, destroySite, wpOk, type Combo, type SiteState } from '../../src/verify/env.ts';

const COMBO = (process.env.LITEFORGE_COMBO ?? 'primary') as Combo;
let browser: Browser;

/** Helpers bound to one test site. */
class Site {
  site!: SiteState;
  sessions = new Map<string, { ctx: BrowserContext; nonce: string }>();
  evals = 0;
  readonly id: string;
  constructor(id: string) { this.id = id; }
  content = (...p: string[]) => path.join(this.site.root, 'wp-content', ...p);

  async create(): Promise<void> {
    this.site = await createSite({ id: this.id, kadence: false, combo: COMBO });
    const from = path.join(REPO_ROOT, 'wp/site-tools');
    for (const p of ['liteforge-site-tools.php', 'includes', 'modules/backups', 'modules/connections', 'build/admin', 'build/backups-admin', 'build/connections-admin']) if (fs.existsSync(path.join(from, p))) fs.cpSync(path.join(from, p), this.content('plugins/liteforge-site-tools', p), { recursive: true });
    // The limits of cheap hosting.
    fs.writeFileSync(path.join(this.site.root, '.user.ini'), 'memory_limit=128M\nmax_execution_time=30\n');
    fs.writeFileSync(this.content('mu-plugins/backups-test.php'), `<?php
add_action( 'wp_loaded', function () {
  if ( ! isset( $_GET['tt_run'] ) ) return;
  wp_set_current_user( 1 );
  ( function () { require dirname( ABSPATH ) . '/' . basename( $_GET['tt_run'] ); } )();
  exit( '~done' );
} );
// Stops PHP at a chosen query, as a time limit would.
add_filter( 'query', function ( $sql ) {
  $file = dirname( ABSPATH ) . '/stop.json';
  if ( isset( $_GET['tt_run'] ) || ! file_exists( $file ) ) return $sql;
  $stop = json_decode( file_get_contents( $file ), true );
  if ( ! str_contains( $sql, $stop['text'] ) ) return $sql;
  if ( --$stop['skip'] >= 0 ) { file_put_contents( $file, json_encode( $stop ) ); return $sql; }
  unlink( $file );
  exit;
} );
add_filter( 'lfst_backup_s3_allow_http', fn( $ok, $host ) => '127.0.0.1' === $host, 10, 2 );
foreach ( array( 'finished', 'failed', 'restored' ) as $event ) add_action( "lfst_backup_$event", function ( $data ) use ( $event ) { file_put_contents( dirname( ABSPATH ) . '/events.jsonl', wp_json_encode( array( $event, $data ) ) . "\\n", FILE_APPEND ); } );
`);
    await wpOk(this.site, ['plugin', 'activate', 'liteforge-site-tools']);
    await this.signIn(this.site.adminUser, this.site.adminPass);
  }

  /** Runs PHP as the administrator in a web request, which is much faster than WP-CLI. */
  async php(code: string): Promise<string> {
    const file = `eval-${this.evals++}.php`;
    fs.writeFileSync(path.join(this.site.dir, file), `<?php use Liteforge\\SiteTools\\Backups\\{Records,Schedule,Storage,Replacer,Ddl,Reader,Job,Backups,Secrets,Download}; ${code}`);
    const r = await fetch(`${this.site.url}/?tt_run=${file}`);
    const text = await r.text();
    if (r.status !== 200 || !text.endsWith('~done')) throw new Error(`PHP failed: ${code.slice(0, 200)}\n${text.slice(-500)}\n${debugIssues(this.site).at(-1)}`);
    return text.slice(0, -5).trim();
  }
  json = async (code: string) => JSON.parse((await this.php(code)).split('\n').at(-1)!);

  async signIn(name: string, pass: string): Promise<void> {
    const ctx = await adminContext(browser, { ...this.site, adminUser: name, adminPass: pass });
    this.sessions.set(name, { ctx, nonce: await (await ctx.request.get(`${this.site.url}/wp-admin/admin-ajax.php?action=rest-nonce`)).text() });
  }
  async rest(method: string, route: string, data?: object | Buffer, who = this.site.adminUser): Promise<{ status: number; body: any }> {
    const { ctx, nonce } = this.sessions.get(who)!;
    const r = await ctx.request.fetch(`${this.site.url}/wp-json/liteforge/v1${route}`, { method, headers: { 'X-WP-Nonce': nonce, Accept: 'application/json', ...(Buffer.isBuffer(data) ? { 'Content-Type': 'application/octet-stream' } : {}) }, data, timeout: 90000 });
    return { status: r.status(), body: await r.json().catch(() => null) };
  }
  async ok(method: string, route: string, data?: object | Buffer): Promise<any> {
    const r = await this.rest(method, route, data);
    assert.equal(r.status, 200, `${route}: ${JSON.stringify(r.body)}`);
    return r.body;
  }
  settings = (values: object) => this.ok('POST', '/settings/backups', values);

  /** Asks for steps like the screen does, until the job ends. An empty answer means that PHP was stopped. */
  async finish(password = ''): Promise<any> {
    for (let i = 0; i < 400; i++) {
      const r = await this.rest('POST', '/backups/step', { password });
      if (r.body?.nonce) this.sessions.get(this.site.adminUser)!.nonce = r.body.nonce;
      if (r.body && r.status !== 200) throw new Error(`${r.status} ${JSON.stringify(r.body)}`);
      if (r.body?.job && r.body.job.state !== 'running') return r.body.job;
    }
    throw new Error('The job never ended');
  }
  async backup(parts: string[], password = ''): Promise<any> {
    await this.ok('POST', '/backups/start', { parts, password });
    const job = await this.finish(password);
    assert.equal(job.state, 'done', job.message);
    return { ...(await this.list()).find((b) => b.id === job.backup), job };
  }
  list = async (): Promise<any[]> => (await this.ok('GET', '/backups')).backups;
  async restore(id: string, parts: string[], password = ''): Promise<any> {
    await this.ok('POST', '/backups/restore', { id, parts, confirm: true });
    return this.finish(password);
  }
  /** Sends files in chunks, like the screen does, and starts the check. */
  async startUpload(parts: Buffer[]): Promise<void> {
    const { upload, chunk } = await this.ok('POST', '/backups/upload', { sizes: parts.map((p) => p.length) });
    for (const [file, data] of parts.entries()) for (let at = 0; at < data.length; at += chunk) await this.ok('POST', `/backups/upload/chunk?upload=${upload}&file=${file}&offset=${at}`, data.subarray(at, at + chunk));
    await this.ok('POST', '/backups/import', { upload });
  }
  async upload(parts: Buffer[]): Promise<any> { await this.startUpload(parts); return this.finish(); }
  async fetchFile(id: string, file: number, headers: Record<string, string> = {}, who = this.site.adminUser, nonce = ''): Promise<APIResponse> {
    const url = new URL((await this.ok('GET', '/backups')).download);
    if (nonce) url.searchParams.set('_wpnonce', nonce);
    return this.sessions.get(who)!.ctx.request.get(`${url}&id=${encodeURIComponent(id)}&file=${file}`, { headers, timeout: 90000 });
  }
  download = async (id: string, file: number): Promise<Buffer> => (await this.fetchFile(id, file)).body();
  folder = async (): Promise<string> => this.php('echo Storage::root();');

  /** Hash of every row of every table, except what changes by itself. */
  rows = (): Promise<Record<string, string>> => this.json(`global $wpdb; $out = array();
    foreach ( $wpdb->get_col( 'SHOW TABLES' ) as $t ) {
      $rows = $wpdb->get_results( "SELECT * FROM \`$t\`", ARRAY_A );
      $rows = array_filter( $rows, fn( $r ) => ! preg_match( '/^(cron|_(site_)?transient_.*|lfst_backups.*|rewrite_rules|recently_edited)$/', $r['option_name'] ?? '' ) && 'session_tokens' !== ( $r['meta_key'] ?? '' ) );
      unset( $r ); foreach ( $rows as &$r ) { unset( $r['umeta_id'], $r['option_id'] ); $r = md5( serialize( $r ) ); } unset( $r ); sort( $rows );
      $out[ $t ] = count( $rows ) . ' ' . md5( implode( $rows ) );
    } ksort( $out ); echo wp_json_encode( $out );`);
  /** Hash of every file below wp-content. */
  files(...only: string[]): Record<string, string> {
    const out: Record<string, string> = {};
    const walk = (dir: string) => { for (const e of fs.readdirSync(dir, { withFileTypes: true })) { const p = path.join(dir, e.name); if (e.isDirectory()) walk(p); else if (e.isFile()) out[path.relative(this.content(), p).replaceAll('\\', '/')] = createHash('sha256').update(fs.readFileSync(p)).digest('hex'); } };
    for (const o of only) if (fs.existsSync(this.content(o))) walk(this.content(o));
    return out;
  }
  events = (): [string, any][] => { const f = path.join(this.site.dir, 'events.jsonl'); return fs.existsSync(f) ? fs.readFileSync(f, 'utf8').trim().split('\n').map((l) => JSON.parse(l)) : []; };
  mails = (): any[] => { const f = path.join(this.site.dir, 'mail.jsonl'); return fs.existsSync(f) ? fs.readFileSync(f, 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []; };
  stopAt = (text: string, skip = 0) => fs.writeFileSync(path.join(this.site.dir, 'stop.json'), JSON.stringify({ text, skip }));
  wasStopped = () => !fs.existsSync(path.join(this.site.dir, 'stop.json'));
  /** Nothing of a restore may be left behind. */
  async clean(): Promise<void> {
    assert.deepEqual(fs.readdirSync(this.content()).filter((n) => n.startsWith('lfst-restore')), []);
    assert.equal(fs.existsSync(path.join(this.site.root, '.maintenance')), false);
    assert.equal(await this.php(`global $wpdb; echo count( $wpdb->get_col( "SHOW TABLES LIKE 'lfst%'" ) );`), '0');
  }
}

/** A storage service that checks every signature by itself. */
async function fakeS3() {
  const objects = new Map<string, Buffer>();
  const uploads = new Map<string, Buffer[]>();
  const state = { url: '', fail: 0, multipart: 0, wrong: [] as string[], objects, close: () => new Promise((r) => { server.close(r); server.closeAllConnections(); }) };
  const mac = (key: string | Buffer, text: string) => createHmac('sha256', key).update(text).digest();
  const sha = (data: string | Buffer) => createHash('sha256').update(data).digest('hex');
  const server = http.createServer((q, r) => {
    const chunks: Buffer[] = [];
    q.on('data', (c) => chunks.push(c));
    q.on('end', () => {
      const body = Buffer.concat(chunks);
      const [route, query = ''] = q.url!.split('?');
      const say = (status: number, text = '', headers = {}) => { r.writeHead(status, headers); r.end(text); };
      const m = /^AWS4-HMAC-SHA256 Credential=AKIDTEST\/(\d{8})\/eu-test-1\/s3\/aws4_request, SignedHeaders=([a-z0-9;-]+), Signature=([0-9a-f]{64})$/.exec(q.headers.authorization ?? '');
      const time = String(q.headers['x-amz-date']);
      if (!m || !time.startsWith(m[1]) || sha(body) !== q.headers['x-amz-content-sha256'] || !['host', 'x-amz-date', 'x-amz-content-sha256'].every((h) => m[2].split(';').includes(h))) { state.wrong.push(`${q.method} ${q.url}`); return say(403, '<Error><Code>AccessDenied</Code></Error>'); }
      const canonical = [q.method, route, query.split('&').sort().join('&'), ...m[2].split(';').map((h) => `${h}:${q.headers[h]}`), '', m[2], sha(body)].join('\n');
      const key = ['eu-test-1', 's3', 'aws4_request'].reduce((k, t) => mac(k, t), mac('AWS4S3-secret/key+7421', m[1]));
      if (mac(key, ['AWS4-HMAC-SHA256', time, `${m[1]}/eu-test-1/s3/aws4_request`, sha(canonical)].join('\n')).toString('hex') !== m[3]) return say(403, '<Error><Code>SignatureDoesNotMatch</Code></Error>');
      const p = new URLSearchParams(query);
      if (q.method === 'PUT' && state.fail-- > 0) return say(503, '<Error><Code>SlowDown</Code></Error>');
      if (q.method === 'POST' && p.has('uploads')) { uploads.set('id+/=&1', []); return say(200, '<R><UploadId>id+/=&amp;1</UploadId></R>'); }
      const pieces = uploads.get(p.get('uploadId') ?? '');
      if (q.method === 'PUT' && pieces) { pieces[Number(p.get('partNumber')) - 1] = body; state.multipart++; return say(200, '', { ETag: `"${sha(body).slice(0, 32)}"` }); }
      if (q.method === 'POST' && pieces) {
        if (pieces.slice(0, -1).some((x) => x.length < 5 * 1024 * 1024) || pieces.some((x, i) => !body.includes(`<PartNumber>${i + 1}</PartNumber><ETag>&quot;${sha(x).slice(0, 32)}&quot;</ETag>`))) return say(200, '<Error><Code>InvalidPart</Code></Error>');
        objects.set(decodeURIComponent(route), Buffer.concat(pieces)); return say(200, '<R/>');
      }
      if (q.method === 'PUT') { objects.set(decodeURIComponent(route), body); return say(200, '', { ETag: '"x"' }); }
      if (q.method === 'DELETE') { objects.delete(decodeURIComponent(route)); return say(204); }
      const found = objects.get(decodeURIComponent(route));
      return found ? say(200, '', { 'Content-Length': found.length }) : say(404);
    });
  });
  await new Promise<void>((done) => server.listen(0, '127.0.0.1', done));
  state.url = `http://127.0.0.1:${(server.address() as AddressInfo).port}`;
  return state;
}

const a = new Site('t-backups');
const b = new Site('t-backups-b');
const ALL = ['database', 'uploads', 'themes', 'plugins', 'other'];
const big = randomBytes(19 * 1024 * 1024);

/** Rows and files that are easy to get wrong. */
async function furnish(s: Site): Promise<void> {
  await s.php(`global $wpdb;
    $wpdb->query( "CREATE TABLE {$wpdb->prefix}odd (
      a int NOT NULL, b varbinary(16) NOT NULL, bits bit(9) DEFAULT NULL, flag bit(1) NOT NULL DEFAULT b'1', bin binary(8) DEFAULT NULL, data longblob, body longtext, f float DEFAULT NULL, d double DEFAULT NULL,
      n decimal(30,10) DEFAULT NULL, big bigint unsigned DEFAULT NULL, t datetime NOT NULL DEFAULT '0000-00-00 00:00:00', stamp timestamp NULL DEFAULT NULL, e enum('x','it''s','ünï') DEFAULT NULL, j json DEFAULT NULL,
      latin varchar(50) CHARACTER SET latin1 DEFAULT NULL, twice int GENERATED ALWAYS AS (a * 2) VIRTUAL, low varchar(80) GENERATED ALWAYS AS (lower(latin)) STORED, \`we\`\`ird name\` text COMMENT 'has; -- and \\\\ in it',
      PRIMARY KEY (a, b), KEY latin (latin(10)), CONSTRAINT positive CHECK (a > -5)
    ) DEFAULT CHARSET=utf8mb4" );
    if ( $wpdb->last_error ) exit( $wpdb->last_error );
    $wpdb->query( "SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO', time_zone='+00:00'" );
    $all = ''; for ( $i = 0; $i < 256; $i++ ) $all .= chr( $i );
    $rows = array(
      "( 0, 0x00, b'101010101', b'0', 0x0000, 0x" . bin2hex( $all ) . ", NULL, 0.1, 0.1, 12345678901234567890.0123456789, 18446744073709551615, '0000-00-00 00:00:00', '2024-03-31 02:30:00', 'ünï', '{\\"a\\":[1,\\"é\\"]}', 'Café', 'x' )",
      "( 1, 0x27005c, NULL, b'1', NULL, '', '', -1.5e-7, 1.7976931348623157e308, NULL, 0, '2020-00-00 00:00:00', NULL, NULL, NULL, NULL, NULL )",
    );
    foreach ( $rows as $r ) { $wpdb->query( "INSERT INTO {$wpdb->prefix}odd ( a, b, bits, flag, bin, data, body, f, d, n, big, t, stamp, e, j, latin, \`we\`\`ird name\` ) VALUES $r" ); if ( $wpdb->last_error ) exit( $wpdb->last_error ); }
    mt_srand( 5 ); $blob = ''; for ( $i = 0; $i < 300000; $i++ ) $blob .= pack( 'N', mt_rand() );
    $text = str_repeat( "Emoji 😀 'quotes' \\\\ back\\nline %s 100% \\0 é", 20000 );
    $wpdb->insert( $wpdb->prefix . 'odd', array( 'a' => 2, 'b' => "k'\\\\", 'data' => $blob, 'body' => $text ) );
    if ( $wpdb->last_error ) exit( $wpdb->last_error );
    $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}odd SET \`we\`\`ird name\` = %s WHERE a = 2", mb_substr( $text, 0, 9000 ) ) );
    if ( $wpdb->last_error ) exit( $wpdb->last_error );
    $wpdb->query( "CREATE TABLE {$wpdb->prefix}nokey ( v varchar(20) ) DEFAULT CHARSET=utf8mb4" );
    $wpdb->query( "INSERT INTO {$wpdb->prefix}nokey VALUES " . implode( ',', array_map( fn( $i ) => "( 'row $i' )", range( 1, 5000 ) ) ) );
    $wpdb->query( "CREATE VIEW {$wpdb->prefix}titles AS SELECT ID, post_title, 'it\\\\'s \`x\`.' AS note FROM {$wpdb->posts}" );
    $wpdb->query( "CREATE TABLE other_app ( id int PRIMARY KEY )" );
    foreach ( array( 'options', 'posts', 'users' ) as $t ) $wpdb->query( "CREATE TABLE {$wpdb->prefix}shop_$t ( id int PRIMARY KEY )" );
    $o = new stdClass; $o->url = home_url( '/x' ); $o->list = array( 'é' => home_url(), 'deep' => serialize( array( 'u' => home_url( '/deep' ) ) ) );
    update_option( 'tt_object', $o );
    update_option( 'tt_json', wp_json_encode( array( 'url' => home_url( '/j' ) ) ) );
    update_option( 'tt_other', 'https://example.test/' . rawurlencode( home_url( '/r?a=1' ) ) . ' ' . home_url() . '0 ' . home_url( '/' ) );
    update_option( 'tt_folder', ABSPATH . 'wp-content/x' );
    wp_insert_post( array( 'post_title' => 'First 😀', 'post_status' => 'publish', 'post_content' => '<a href="' . home_url( '/first' ) . '">x</a>' ) );
  `);
  const w = (p: string, data: string | Buffer) => { fs.mkdirSync(path.dirname(s.content(p)), { recursive: true }); fs.writeFileSync(s.content(p), data); };
  w('uploads/2026/01/photo.jpg', randomBytes(3000));
  w('uploads/2026/01/Ünï code & (1).txt', 'names');
  w('uploads/2026/01/empty.txt', '');
  w('uploads/video.mp4', big);
  w('uploads/cache/page.html', 'cached');
  w('uploads/wpvivid_staging/x.zip', 'other plugin');
  w('cache/x.html', 'cached');
  w('updraft/backup.zip', 'other plugin');
  w('lfst-trash/x/y.txt', 'deleted');
  w('languages/nl_NL.mo', 'translation');
  w('plugins/alpha/alpha.php', '<?php /* Plugin Name: Alpha */ if ( "one" === file_get_contents( __DIR__ . "/lib/a.txt" ) && file_exists( dirname( ABSPATH ) . "/alpha-breaks" ) ) throw new Exception( "alpha breaks on purpose" );');
  w('plugins/alpha/lib/a.txt', 'one');
  w('themes/mine/style.css', '/* Theme Name: Mine */');
  for (let i = 0; i < 150; i++) w(`uploads/many/${i % 7}/f${i}.txt`, `file ${i}`);
}

before(async () => {
  browser = await launchBrowser();
  await a.create();
  await furnish(a);
  await a.php(`require_once ABSPATH . 'wp-admin/includes/plugin.php'; activate_plugin( 'alpha/alpha.php' );`);
  await fetch(a.site.url); // WordPress adds a menu and theme settings on the first visit.
});
after(async () => { await browser?.close(); await destroySite('t-backups'); await destroySite('t-backups-b'); });

let first: any;
let rowsBefore: Record<string, string>;
let filesBefore: Record<string, string>;
const files = () => a.files('uploads', 'plugins', 'themes', 'languages', 'mu-plugins');

test('only an administrator with a nonce gets in', async () => {
  await a.php(`wp_insert_user( array( 'user_login' => 'ed', 'user_pass' => 'ed-pass-123', 'role' => 'editor', 'user_email' => 'ed@example.test' ) );`);
  await a.signIn('ed', 'ed-pass-123');
  const id = '20260101-000000-aaaaaaaa';
  const token = 'a'.repeat(32);
  const routes: [string, string, object?][] = [['GET', ''], ['POST', '/start', { parts: ['database'] }], ['POST', '/step'], ['POST', '/cancel'], ['POST', '/dismiss'], ['POST', '/verify', { id }], ['POST', '/send', { id }], ['POST', '/delete', { id }], ['POST', '/preview', { id }],
    ['POST', '/restore', { id, parts: ['database'], confirm: true }], ['POST', '/upload', { sizes: [1] }], ['POST', `/upload/chunk?upload=${token}&file=0&offset=0`], ['POST', '/import', { upload: token }], ['POST', '/secret', { name: 's3', value: 'x' }], ['POST', '/check-folder'], ['POST', '/test-copy'], ['POST', '/continue', { token: 'a'.repeat(48) }]];
  const admin = a.sessions.get(a.site.adminUser)!.ctx;
  await Promise.all(routes.map(async ([method, route, data]) => {
    assert.equal((await a.rest(method, `/backups${route}`, data, 'ed')).status, 403, route);
    // The administrator's cookies alone are not enough, or another website could start a restore.
    assert.equal((await admin.request.fetch(`${a.site.url}/wp-json/liteforge/v1/backups${route}`, { method, data })).status(), 401, route);
  }));
  assert.equal((await a.rest('POST', '/settings/backups', { schedule: 'daily' }, 'ed')).status, 403);
  // Without file changes, only the database and uploads can be restored.
  assert.deepEqual(await a.json(`define( 'DISALLOW_FILE_MODS', true ); $f = fn( $p ) => '' !== Liteforge\\SiteTools\\Backups\\Access::blocked( $p ); echo wp_json_encode( array( Liteforge\\SiteTools\\Backups\\Access::restore(), $f( 'database' ), $f( 'uploads' ), $f( 'plugins' ), $f( 'themes' ), $f( 'other' ), $f( 'config' ) ) );`), [true, false, false, true, true, true, true]);
});

test('a backup holds every row and file, is split into volumes and is verified', async () => {
  await a.settings({ volume_mb: 20 });
  rowsBefore = await a.rows();
  filesBefore = files();
  first = await a.backup(ALL);
  assert.equal(first.status, 'verified');
  assert.equal(first.volumes.length, 2);
  assert.ok(first.volumes.every((n: number) => n <= 21 * 1024 * 1024));
  assert.equal(await a.folder(), path.join(a.site.dir, path.basename(await a.folder())).replaceAll('\\', '/'), 'outside the web root');
  const names: string[] = await a.json(`$r = Records::get( '${first.id}' ); $n = array(); foreach ( $r['volumes'] as $i => $v ) { $z = new ZipArchive; $z->open( Records::volume( $r, $i + 1 ) ); for ( $k = 0; $k < $z->numFiles; $k++ ) $n[] = $z->getNameIndex( $k ); } echo wp_json_encode( $n );`);
  assert.ok(names.includes('files/uploads/2026/01/Ünï code & (1).txt') && names.includes('files/plugins/alpha/alpha.php') && names.includes('files/other/languages/nl_NL.mo'));
  assert.deepEqual(names.filter((n) => /cache\/|updraft|wpvivid|lfst-trash|wp-config|lfst-backups/.test(n) && !n.includes('modules/')), []);
  const finished = a.events().at(-1)!;
  assert.deepEqual([finished[0], finished[1].id, finished[1].kind], ['finished', first.id, 'manual']);
  // A restore needs a clear yes.
  assert.equal((await a.rest('POST', '/backups/restore', { id: first.id, parts: ['database'], confirm: false })).status, 400);
});

test('a backup survives interruptions, and a restore that is interrupted while preparing brings back everything exactly', async () => {
  // Again and again, PHP stops after it changed files and before it could save its position.
  await a.ok('POST', '/backups/start', { parts: ALL });
  const lost = [0, 'running', ''];
  while (lost[1] === 'running') {
    const [count, state, message] = await a.json(`$root = Storage::root(); $lost = 0; $end = microtime( true ) + 8;
      for ( $i = 0; microtime( true ) < $end; $i++ ) {
        $old = Job::get(); $job = Job::step( 0.03 );
        if ( 'running' !== $job['state'] ) break;
        if ( ! $job['saved'] && 1 === $i % 5 && $lost < 6 ) { ++$old['tries']; Storage::write_json( "$root/job.json", $old ); ++$lost; }
      }
      echo wp_json_encode( array( $lost, $job['state'], $job['message'] ) );`);
    lost.splice(0, 3, Number(lost[0]) + count, state, message);
  }
  assert.ok(Number(lost[0]) > 4, String(lost));
  assert.equal(lost[1], 'done', String(lost[2]));
  const backup = (await a.list())[0];
  assert.equal(backup.status, 'verified');

  await a.php(`global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}odd" ); $wpdb->query( "DROP TABLE {$wpdb->prefix}nokey" ); $wpdb->query( "DROP VIEW {$wpdb->prefix}titles" ); update_option( 'blogname', 'Broken' ); wp_insert_post( array( 'post_title' => 'Later', 'post_status' => 'publish' ) );`);
  fs.rmSync(a.content('plugins/alpha'), { recursive: true });
  fs.writeFileSync(a.content('plugins/akismet/extra.php'), '<?php // Added by an intruder.');
  fs.writeFileSync(a.content('uploads/2026/01/photo.jpg'), 'overwritten');
  fs.rmSync(a.content('uploads/video.mp4'));
  fs.writeFileSync(a.content('uploads/later.txt'), 'added later');
  const preview = await a.ok('POST', '/backups/preview', { id: backup.id });
  assert.deepEqual(preview.parts.map((p: any) => [p.id, p.chosen]), [['database', true], ['uploads', true], ['themes', true], ['plugins', true], ['other', false]]);
  assert.match(preview.parts[1].lines.join(), /^1 file goes back.*1 missing file is added/);
  assert.match(preview.parts[3].lines.join('|'), /Added: alpha/);

  await a.ok('POST', '/backups/restore', { id: backup.id, parts: ALL, confirm: true });
  a.stopAt('INSERT INTO `lfstr_', 3);
  for (let i = 0; i < 40 && !a.wasStopped(); i++) await a.rest('POST', '/backups/step', {});
  a.stopAt('INSERT INTO `lfstr_', 9);
  const job = await a.finish();
  assert.ok(a.wasStopped(), 'the import was interrupted');
  assert.equal(job.state, 'done', job.message);
  assert.deepEqual(await a.rows(), rowsBefore);
  const { 'uploads/later.txt': later, ...now } = files();
  assert.ok(later, 'a file added since the backup stays');
  assert.deepEqual(now, filesBefore);
  fs.rmSync(a.content('uploads/later.txt'));
  await a.clean();
  assert.equal((await a.list())[0].kind, 'safety');
  assert.deepEqual([a.events().at(-1)![0], a.events().at(-1)![1].restored], ['restored', ALL]);
  // The administrator is still signed in, in the browser too.
  assert.equal((await a.sessions.get(a.site.adminUser)!.ctx.request.get(`${a.site.url}/wp-admin/`, { maxRedirects: 0 })).status(), 200);
});

test('a restore that fails halfway puts everything back', async () => {
  const id = first.id;
  await a.php(`update_option( 'blogname', 'Newer' ); wp_insert_post( array( 'post_title' => 'Newer', 'post_status' => 'publish' ) );`);
  fs.writeFileSync(a.content('plugins/alpha/lib/a.txt'), 'two');
  fs.writeFileSync(a.content('uploads/2026/01/photo.jpg'), 'newer');
  fs.rmSync(a.content('uploads/many'), { recursive: true });
  const rows = await a.rows();
  const now = files();
  /** The site is exactly as it was before the restore. */
  const same = async (job: any, reason: RegExp) => {
    assert.equal(job.state, 'failed');
    assert.match(job.message, /Everything was put back as it was before/);
    assert.match(job.message, reason);
    assert.deepEqual(await a.rows(), rows);
    assert.deepEqual(files(), now);
    await a.clean();
  };
  // PHP stops right when the tables are exchanged. The restored version of a plugin is in place by then, and breaks the site.
  fs.writeFileSync(path.join(a.site.dir, 'alpha-breaks'), '');
  a.stopAt('RENAME TABLE');
  const killed = await a.restore(id, ALL);
  assert.ok(a.wasStopped());
  await same(killed, /server stopped/);
  // Nothing stops this time, but the homepage no longer works.
  const broken = await a.restore(id, ALL);
  fs.rmSync(path.join(a.site.dir, 'alpha-breaks'));
  await same(broken, /homepage showed a server error \(500\)/);
});

test('a damaged backup is refused before anything changes, and never offered again', async () => {
  const file = path.join(await a.folder(), first.id, (await a.json(`echo wp_json_encode( Records::get( '${first.id}' )['volumes'][0] );`)).file);
  const bytes = fs.readFileSync(file);
  bytes[bytes.length >> 1] ^= 1;
  fs.writeFileSync(file, bytes);
  const rows = await a.rows();
  const job = await a.restore(first.id, ['database']);
  assert.equal(job.state, 'failed');
  assert.match(job.message, /stopped before anything on the site was changed.*File 1/);
  assert.deepEqual(await a.rows(), rows);
  assert.equal((await a.list()).find((x) => x.id === first.id).status, 'damaged');
  for (const route of ['preview', 'restore']) assert.equal((await a.rest('POST', `/backups/${route}`, { id: first.id, parts: ['database'], confirm: true })).status, 409, route);
  await a.clean();
  // Cancelling keeps nothing.
  const count = (await a.list()).length;
  await a.ok('POST', '/backups/start', { parts: ALL });
  await a.ok('POST', '/backups/cancel');
  assert.equal((await a.finish()).state, 'cancelled');
  assert.equal((await a.list()).length, count);
});

let small: any;
test('an upload with anything a backup never holds is refused', async () => {
  small = await a.backup(['database']);
  // Every archive below is a correct backup in all other ways: sizes, hashes and lists fit.
  await a.php(`set_time_limit( 120 ); $id = '${small.id}'; $out = dirname( ABSPATH ) . '/'; $r = Records::get( $id ); $z = new ZipArchive; $z->open( Records::volume( $r, 1 ) );
    $sql = $z->getFromName( 'files/database/0001.sql' ); $manifest = json_decode( $z->getFromName( 'manifest.json' ), true );
    $make = function ( $name, $files, $extra = null, $hash = null ) use ( $out, $manifest ) {
      @unlink( "$out$name.zip" ); $n = new ZipArchive; $n->open( "$out$name.zip", ZipArchive::CREATE ); $list = '';
      foreach ( $files as $p => $data ) { $list .= wp_json_encode( array( 'p' => $p, 's' => strlen( $data ), 't' => strlen( $data ), 'o' => 0, 'r' => 0, 'm' => time(), 'h' => $hash ?? hash( 'sha256', $data ), 'v' => 1 ), JSON_UNESCAPED_SLASHES ) . "\\n"; $n->addFromString( "files/$p", $data ); }
      $manifest['list'] = array( 'size' => strlen( $list ), 'hash' => hash( 'sha256', $list ) );
      $n->addFromString( 'files.jsonl', $list ); $n->addFromString( 'manifest.json', wp_json_encode( $manifest ) );
      if ( $extra ) $extra( $n );
      $n->close();
    };
    $db = array( 'database/0001.sql' => $sql );
    $make( 'good', $db + array( 'uploads/ok.txt' => 'ok' ) );
    $make( 'slip', $db, fn( $n ) => $n->addFromString( 'files/uploads/../../../evil.php', 'x' ) );
    $make( 'absolute', $db, fn( $n ) => $n->addFromString( 'C:/evil.php', 'x' ) );
    $make( 'unlisted', $db, fn( $n ) => $n->addFromString( 'files/uploads/evil.php', 'x' ) );
    $make( 'link', $db + array( 'uploads/link' => '/etc/passwd' ), fn( $n ) => $n->setExternalAttributesName( 'files/uploads/link', ZipArchive::OPSYS_UNIX, 0120777 << 16 ) );
    $make( 'path', $db + array( 'uploads/../../evil.php' => 'x' ) );
    $make( 'core', $db + array( 'core/wp-login.php' => 'x' ) );
    $make( 'hash', $db + array( 'uploads/x.txt' => 'x' ), null, str_repeat( '0', 64 ) );
    $make( 'sql', array( 'database/0001.sql' => $sql . "DROP TABLE \`wp_users\`;\\n" ) );
    $zero = fopen( $out . 'zero.bin', 'cb' ); ftruncate( $zero, 300 * MB_IN_BYTES ); fclose( $zero );
    $make( 'bomb', $db, fn( $n ) => $n->addFile( $out . 'zero.bin', 'files/uploads/zero.bin' ) ); unlink( $out . 'zero.bin' );
    $n = new ZipArchive; $n->open( $out . 'other.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE ); $n->addFromString( 'index.php', '<?php' ); $n->close();
    file_put_contents( $out . 'text.zip', 'This is not a ZIP file.' );`);
  const before = (await a.list()).length;
  const refused: [string, RegExp][] = [['slip', /never contains/], ['absolute', /never contains/], ['unlisted', /not in its own list/], ['link', /never contains/], ['path', /never contains|not allowed/], ['core', /not allowed/], ['hash', /damaged/], ['sql', /DROP TABLE/], ['bomb', /never contains/], ['other', /not a backup made by this feature/], ['text', /not a ZIP file/]];
  for (const [name, reason] of refused) {
    const job = await a.upload([fs.readFileSync(path.join(a.site.dir, `${name}.zip`))]);
    assert.equal(job.state, 'failed', name);
    assert.match(job.message, reason, name);
  }
  assert.equal((await a.list()).length, before);
  assert.deepEqual(fs.readdirSync(await a.folder()).filter((n) => n.startsWith('upload-')), []);
  for (const p of [a.site.dir, a.site.root, a.content(), a.content('uploads')]) assert.equal(fs.existsSync(path.join(p, 'evil.php')), false);
  const good = await a.upload([fs.readFileSync(path.join(a.site.dir, 'good.zip'))]);
  assert.equal(good.state, 'done', good.message);
  assert.match((await a.ok('POST', '/backups/preview', { id: good.backup })).warnings.join(), /did not make this backup/);

  // The reader accepts only the statements that a backup holds.
  const lines = ['DROP TABLE `wp_users`;', "INSERT INTO `wp_x` (`a`) VALUES (LOAD_FILE('/etc/passwd'));", "INSERT INTO `wp_x` (`a`) VALUES ('a'); DROP TABLE `wp_users`;", 'INSERT INTO `mysql`.`user` (`a`) VALUES (1);', 'INSERT INTO `wp_x` (`a`) SELECT `user_pass` FROM `wp_users`;', "INSERT INTO `wp_x` (`a`) VALUES ('a') ON DUPLICATE KEY UPDATE `a` = 1;",
    'INSERT INTO `wp_x` (`a`) VALUES (1 /*!50000 + SLEEP(9) */);', "UPDATE `wp_users` SET `user_pass` = 'x';", "UPDATE `wp_x` SET `a` = CONCAT(`a`, 'x') WHERE 1=1;", 'CREATE TABLE `wp_x` ( `a` int ) AS SELECT * FROM `wp_users`;', "CREATE TABLE `wp_x` ( `a` int ) DATA DIRECTORY='/tmp';", "CREATE TABLE `wp_x` ( `a` int ) ENGINE=FEDERATED CONNECTION='mysql://x';", 'CREATE TABLE `wp_x` ( `a` int DEFAULT (SLEEP(9)) );', 'CREATE TABLE `mysql`.`x` ( `a` int );',
    'CREATE TABLE `wp_x` ( `a` int, FOREIGN KEY (`a`) REFERENCES `mysql`.`user` (`x`) );', 'CREATE TRIGGER `t` BEFORE INSERT ON `wp_users` FOR EACH ROW SET @a = 1;', 'SET GLOBAL general_log = 1;', "SELECT '<?php' INTO OUTFILE '/x.php';", 'INSERT INTO `wp_x` (`a`) VALUES (1)', '/*!50000 DROP TABLE `wp_users` */;'];
  fs.writeFileSync(path.join(a.site.dir, 'lines.json'), JSON.stringify(lines));
  assert.deepEqual(await a.json(`$f = dirname( ABSPATH ) . '/line.sql'; $ok = array(); foreach ( json_decode( file_get_contents( dirname( ABSPATH ) . '/lines.json' ) ) as $l ) { file_put_contents( $f, "$l\\n" ); try { ( new Reader( $f ) )->next(); $ok[] = $l; } catch ( Liteforge\\SiteTools\\Backups\\Problem $e ) {} } echo wp_json_encode( $ok );`), []);
});

test('a protected backup moves to a site at another address', async () => {
  await b.create();
  fs.writeFileSync(a.content('uploads/shell.php'), '<?php echo "ran";');
  const password = 'correct horse é';
  await a.ok('POST', '/backups/start', { parts: ['database', 'uploads', 'themes', 'plugins'], password });
  // Without the password from the browser, the work waits instead of failing.
  assert.equal((await a.rest('POST', '/backups/step', {})).body.code, 'lfst_backup_password');
  const job = await a.finish(password);
  assert.equal(job.state, 'done', job.message);
  const made = (await a.list())[0];
  assert.ok(made.encrypted);
  const parts: Buffer[] = [];
  for (let n = 1; n <= made.volumes.length; n++) parts.push(await a.download(made.id, n));
  assert.deepEqual(parts.map((p) => p.length), made.volumes);
  assert.ok(!Buffer.concat(parts).includes('CREATE TABLE'));

  // Downloads continue where they stopped, and need more than a link.
  const part = await a.fetchFile(made.id, 1, { Range: 'bytes=100-299' });
  assert.deepEqual([part.status(), part.headers()['content-range'], (await part.body()).equals(parts[0].subarray(100, 300))], [206, `bytes 100-299/${parts[0].length}`, true]);
  assert.ok((await (await a.fetchFile(made.id, 1, { Range: 'bytes=-50' })).body()).equals(parts[0].subarray(-50)));
  assert.equal((await a.fetchFile(made.id, 1, { Range: 'bytes=999999999-' })).status(), 416);
  assert.equal((await a.fetchFile(made.id, 1, {}, 'ed')).status(), 403);
  assert.equal((await a.fetchFile(made.id, 1, {}, a.site.adminUser, 'wrong')).status(), 403);
  assert.equal((await a.fetchFile('../../x', 1)).status(), 404);

  await b.startUpload([...parts].reverse());
  assert.equal((await b.rest('POST', '/backups/step', { password: 'wrong password' })).body.code, 'lfst_backup_password');
  const checked = await b.finish(password);
  assert.equal(checked.state, 'done', checked.message);
  const preview = await b.ok('POST', '/backups/preview', { id: checked.backup, password });
  assert.match(preview.warnings.join(), new RegExp(`made at ${a.site.url}.*changed to ${b.site.url}`));
  const done = await b.restore(checked.backup, ['database', 'uploads', 'themes', 'plugins'], password);
  assert.equal(done.state, 'done', done.message);
  assert.match(done.notes.join(), /shell\.php/);
  assert.equal(fs.existsSync(b.content('uploads/shell.php')), false, 'a program among the uploads of a stranger stays out');

  const url = b.site.url;
  const found = await b.json(`$o = get_option( 'tt_object' ); echo wp_json_encode( array( home_url(), get_class( $o ), $o->url, $o->list['é'], unserialize( $o->list['deep'] ), json_decode( get_option( 'tt_json' ), true ), get_option( 'tt_other' ), get_option( 'tt_folder' ) === ABSPATH . 'wp-content/x', get_posts( array( 's' => 'First' ) )[0]->post_content ) );`);
  assert.deepEqual(found, [url, 'stdClass', `${url}/x`, url, { u: `${url}/deep` }, { url: `${url}/j` }, `https://example.test/${encodeURIComponent(`${url}/r?a=1`)} ${a.site.url}0 ${url}/`, true, `<a href="${url}/first">x</a>`]);
  const [here, there] = [await a.rows(), await b.rows()];
  for (const t of ['wp_odd', 'wp_nokey', 'wp_termmeta']) assert.equal(there[t], here[t], t);
  assert.equal(b.files('uploads')['uploads/video.mp4'], createHash('sha256').update(big).digest('hex'));
  // The administrator of this site keeps the password that was used here.
  await b.signIn(b.site.adminUser, b.site.adminPass);
  assert.equal((await fetch(url)).status, 200);
  await b.clean();
  assert.deepEqual(debugIssues(b.site), []);
  fs.rmSync(a.content('uploads/shell.php'));
});

test('limits never delete the last backup that works or a young safety backup', async () => {
  const day = 86400;
  const now = 1000 * day;
  const make = (id: string, age: number, kind = 'scheduled', status = 'verified') => ({ id, created: now - age * day, kind, status });
  const cases: [object[], number, number, string[]][] = [
    [[make('a', 1), make('b', 2), make('c', 3)], 2, 0, ['c']],
    [[make('a', 100), make('b', 200)], 5, 30, ['b']],
    [[make('a', 1, 'manual', 'failed'), make('b', 400)], 1, 30, []],
    [[make('a', 1, 'manual', 'damaged'), make('b', 400), make('c', 500)], 1, 30, ['c']],
    [[make('a', 1), make('s', 6, 'safety'), make('t', 8, 'safety')], 1, 1, ['t']],
    [[make('s', 30, 'safety'), make('b', 40)], 1, 0, []],
    [[make('a', 1), make('u', 900, 'uploaded')], 1, 1, []],
  ];
  assert.deepEqual(await a.json(`echo wp_json_encode( array_map( fn( $c ) => Records::expired( $c[0], $c[1], $c[2], ${now} ), json_decode( '${JSON.stringify(cases)}', true ) ) );`), cases.map((c) => c[3]));
  await a.settings({ keep: 2 });
  small = await a.backup(['database']);
  const own = (await a.list()).filter((x) => x.status === 'verified' && ['manual', 'scheduled'].includes(x.kind));
  assert.equal(own.length, 2);
  assert.equal((await a.rest('POST', '/backups/delete', { id: small.id })).body.code, 'lfst_backup_last');
  await a.ok('POST', '/backups/delete', { id: own[1].id });
  assert.equal(fs.existsSync(path.join(await a.folder(), own[1].id)), false);
});

test('scheduled backups run in the background at the right time', async () => {
  const when = (values: object, now: string, zone = 'Europe/Amsterdam') => a.php(`echo ( new DateTimeImmutable( '@' . Schedule::next( ${`json_decode( '${JSON.stringify({ schedule: 'daily', weekday: '0', monthday: 1, time: '03:00', ...values })}', true )`}, new DateTimeImmutable( '${now}', new DateTimeZone( '${zone}' ) ) ) ) )->setTimezone( new DateTimeZone( '${zone}' ) )->format( 'Y-m-d H:i' );`);
  assert.equal(await when({}, '2026-01-01 02:59'), '2026-01-01 03:00');
  assert.equal(await when({}, '2026-01-01 03:00'), '2026-01-02 03:00');
  assert.equal(await when({}, '2026-03-28 12:00'), '2026-03-29 03:00', 'the clock goes forward');
  assert.equal(await when({}, '2026-10-24 12:00'), '2026-10-25 03:00', 'the clock goes back');
  assert.equal(await when({ schedule: 'weekly', weekday: '3' }, '2026-01-01 12:00'), '2026-01-07 03:00');
  assert.equal(await when({ schedule: 'monthly', monthday: 31 }, '2026-01-31 12:00'), '2026-02-28 03:00');
  assert.equal(await when({ schedule: 'monthly', monthday: 31 }, '2026-12-31 12:00'), '2027-01-31 03:00');

  await a.settings({ schedule: 'daily', time: '03:00', parts: ['database', 'uploads'], notify: 'always' });
  const next = (await a.ok('GET', '/backups')).next * 1000;
  assert.ok(next > Date.now() && next <= Date.now() + 86400000);
  /** Lets the planned time come and waits for the background work, without any browser. */
  const tick = async (done: () => Promise<boolean>) => {
    await a.php(`wp_clear_scheduled_hook( 'lfst_backups_run' ); wp_schedule_single_event( time() - 5, 'lfst_backups_run' );`);
    await fetch(`${a.site.url}/wp-cron.php?doing_wp_cron`);
    for (let i = 0; i < 60 && !(await done()); i++) await new Promise((r) => setTimeout(r, 1000));
  };
  const mails = a.mails().length;
  await tick(async () => (await a.list())[0].kind === 'scheduled' && (await a.ok('GET', '/backups')).job?.state === 'done');
  assert.deepEqual([(await a.list())[0].kind, (await a.list())[0].status, (await a.list())[0].parts], ['scheduled', 'verified', ['database', 'uploads']]);
  assert.ok((await a.ok('GET', '/backups')).next * 1000 > Date.now(), 'the next one is planned');
  const sent = a.mails().slice(mails);
  assert.equal(sent.length, 1);
  assert.match(JSON.stringify(sent[0]), /Backup finished/);
  // A password is asked for, but none was saved.
  await a.settings({ encrypt: true, notify: 'failure' });
  await tick(async () => a.mails().length > mails + 1);
  assert.match(JSON.stringify(a.mails().at(-1)), /Backup problem.*password for scheduled backups is missing/);
  assert.equal(a.events().at(-1)![0], 'failed');
});

test('S3 storage gets signed copies, and secrets never come back', async () => {
  const s3 = await fakeS3();
  const vault = { password: 'Vault-password-7421', s3: 'S3-secret/key+7421' };
  for (const [name, value] of Object.entries(vault)) assert.deepEqual(await a.ok('POST', '/backups/secret', { name, value }), { state: 'saved' });
  assert.equal((await a.rest('POST', '/settings/backups', { s3_endpoint: 'http://192.0.2.1' })).status, 400, 'only HTTPS');
  await a.settings({ s3_enabled: true, s3_endpoint: s3.url, s3_region: 'eu-test-1', s3_bucket: 'my-bucket', s3_folder: 'site-a/copies', s3_key: 'AKIDTEST' });
  await a.ok('POST', '/backups/test-copy');
  assert.equal(s3.objects.size, 0);
  // A scheduled, protected backup goes there by itself. One request fails in passing.
  s3.fail = 1;
  await a.php(`Job::start_backup( 'scheduled', array( 'database', 'uploads' ), Secrets::get( 'password' ), true );`);
  const job = await a.finish();
  assert.equal(job.state, 'done', job.message);
  const made = (await a.list())[0];
  assert.deepEqual([made.encrypted, made.offsite.map((c: any) => c.state)], [true, ['sent']]);
  assert.equal(s3.objects.size, made.volumes.length);
  for (let n = 1; n <= made.volumes.length; n++) assert.ok((await a.download(made.id, n)).equals([...s3.objects].find(([k]) => k.endsWith(`-${n}.zip`))![1]), `volume ${n}`);
  assert.ok([...s3.objects.keys()].every((k) => k.startsWith('/my-bucket/site-a/copies/127.0.0.1/')));
  assert.ok(s3.multipart > 0, 'a large file goes in pieces');
  assert.deepEqual(s3.wrong, []);

  // Nothing that leaves the server, and nothing on it, holds a secret in clear.
  const seen = [JSON.stringify(await a.ok('GET', '/backups')), JSON.stringify((await a.rest('GET', '/settings/backups')).body), await a.php(`global $wpdb; foreach ( $wpdb->get_col( 'SELECT option_value FROM wp_options' ) as $v ) echo $v;`), await (await a.sessions.get(a.site.adminUser)!.ctx.request.get(`${a.site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=backups`)).text()];
  const walk = (d: string): string[] => fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => e.isDirectory() ? walk(path.join(d, e.name)) : [path.join(d, e.name)]);
  for (const f of [...walk(await a.folder()), path.join(a.site.dir, 'mail.jsonl'), path.join(a.site.dir, 'events.jsonl')]) if (!f.endsWith('.zip')) seen.push(fs.readFileSync(f, 'latin1'));
  for (const text of seen) for (const secret of Object.values(vault)) assert.ok(!text.includes(secret) && !text.includes(JSON.stringify(secret).slice(1, -1)));
  assert.ok(!seen[0].includes((await a.json(`echo wp_json_encode( Job::get()['token'] );`))));

  assert.deepEqual((await a.ok('POST', '/backups/delete', { id: made.id, last: true, copies: true })).left, []);
  assert.equal(s3.objects.size, 0);
  await a.ok('POST', '/backups/secret', { name: 's3', value: 'another-secret' });
  const wrong = await a.rest('POST', '/backups/test-copy', {});
  assert.match(wrong.body.message, /secret key is wrong/);
  // When only the copy fails, the backup itself still counts.
  await a.settings({ encrypt: false });
  const kept = await a.backup(['database']);
  assert.deepEqual([kept.status, kept.offsite[0].state], ['verified', 'failed']);
  assert.match(kept.job.message, /safe on this server, but the off-site copy failed/);
  await a.settings({ s3_enabled: false, schedule: 'off', parts: ALL });
  await a.ok('POST', '/backups/secret', { name: 'password', value: '' });
  await s3.close();
});

test('a folder that strangers can read is reported', async () => {
  const old = await a.folder();
  await a.php(`delete_option( 'lfst_backups_dir' ); define( 'LFST_BACKUPS_DIR', WP_CONTENT_DIR ); Storage::root();`);
  const inside = await a.folder();
  assert.match(inside, /wp-content\/lfst-backups-[0-9a-f]{32}$/);
  for (const f of ['.htaccess', 'web.config', 'index.php']) assert.ok(fs.existsSync(path.join(inside, f)));
  assert.equal((await a.ok('POST', '/backups/check-folder')).state, 'open');
  const { storage } = await a.ok('GET', '/backups');
  assert.match(storage.rules.nginx, /location \^~ \/wp-content\/lfst-backups-/);
  await a.php(`update_option( 'lfst_backups_dir', '${old}' ); delete_option( 'lfst_backups_exposure' );`);
  fs.rmSync(inside, { recursive: true });
  assert.equal((await a.ok('GET', '/backups')).storage.state, 'outside');
});

test('the screen makes, restores and deletes a backup', async () => {
  const page = await a.sessions.get(a.site.adminUser)!.ctx.newPage();
  const errors: string[] = [];
  page.on('pageerror', (e) => errors.push(e.message));
  page.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('ERR_FAILED' /* Pictures from other sites are blocked here. */)) errors.push(m.text()); });
  await page.goto(`${a.site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=backups`);
  await page.getByRole('button', { name: 'Back up now' }).click();
  await page.getByText('The backup is finished, and every file in it was checked.').first().waitFor({ timeout: 90000 });
  const row = page.locator(`tr[data-backup="${(await a.list())[0].id}"]`);
  assert.match(await row.innerText(), /Verified/);
  const name = await a.php(`echo get_option( 'blogname' ); update_option( 'blogname', 'Changed on the way ${Date.now()}' );`);
  await row.getByRole('button', { name: /^Restore/ }).click();
  const dialog = page.getByRole('dialog');
  await dialog.getByText('What to restore').waitFor({ timeout: 60000 });
  const go = dialog.getByRole('button', { name: 'Restore', exact: true });
  assert.ok(await go.isDisabled(), 'nothing happens without a clear yes');
  await dialog.getByLabel(/I want to replace the parts/).check();
  await go.click();
  await page.getByText('The backup was restored.').first().waitFor({ timeout: 120000 });
  assert.equal(await a.php(`echo get_option( 'blogname' );`), name);
  // The page still works with the new session.
  const id = (await a.list())[0].id;
  await page.locator(`tr[data-backup="${id}"]`).waitFor();
  await page.locator(`tr[data-backup="${id}"]`).getByRole('button', { name: /^Delete/ }).click();
  await dialog.getByLabel(/newest backup that works/).check();
  await dialog.getByRole('button', { name: 'Delete permanently' }).click();
  await page.locator(`tr[data-backup="${id}"]`).waitFor({ state: 'detached' });
  assert.deepEqual(errors, []);
  await page.close();
});

test('no PHP notices', () => assert.deepEqual(debugIssues(a.site).filter((l) => !l.includes('alpha breaks on purpose')), []));
