/** Security module: scan detectors and their false alarms, server rules with rollback, sign-in protection, hardening and the screen. */
import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import type { Browser, BrowserContext, Page } from 'playwright';
import { createSite, debugIssues, destroySite, PINS, wpOk, type Combo, type SiteState } from '../../src/verify/env.ts';
import { adminContext, blockExternal, launchBrowser } from '../../src/verify/browser.ts';
import { run } from '../../src/verify/proc.ts';
import { seal } from '../../src/release/package.ts';
import { REPO_ROOT, toolDir } from '../../src/paths.ts';

const AXE = fs.readFileSync(path.join(REPO_ROOT, 'node_modules/axe-core/axe.min.js'), 'utf8');
const ID = 't-security';
const COMBO = (process.env.LITEFORGE_COMBO ?? 'primary') as Combo;
let site: SiteState, browser: Browser, admin: BrowserContext, screen: Page;

const at = (...p: string[]) => path.join(site.root, ...p);
const put = (file: string, text: string | Buffer) => { fs.mkdirSync(path.dirname(at(file)), { recursive: true }); fs.writeFileSync(at(file), text); };
const php = (code: string, input?: string) => wpOk(site, ['eval', code], input);
const api = (p: string, data?: unknown) => screen.evaluate(([url, body]) => (window as any).wp.apiFetch({ path: url, ...(body ? { method: 'POST', data: body } : {}) }).then((r: unknown) => ({ ok: true, r }), (e: any) => ({ ok: false, r: e })), [p, data] as const) as Promise<{ ok: boolean; r: any }>;
const save = async (data: object) => { const r = await api('/liteforge/v1/settings/security', data); assert.ok(r.ok, r.r.message); return r.r; };
const status = async () => (await api('/liteforge/v1/security/status')).r;
/** Test switches read by the must-use plugin below. */
const flag = (values: Record<string, string>) => fs.writeFileSync(path.join(site.dir, 'flags.json'), JSON.stringify({ ...flags(), ...values }));
const flags = (): Record<string, string> => { const f = path.join(site.dir, 'flags.json'); return fs.existsSync(f) ? JSON.parse(fs.readFileSync(f, 'utf8')) : {}; };
const events = (): { hook: string; args: any[] }[] => { const f = path.join(site.dir, 'events.jsonl'); return fs.existsSync(f) ? fs.readFileSync(f, 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []; };
const get = (url: string, init: RequestInit = {}) => fetch(`${site.url}${url}`, { redirect: 'manual', ...init });

const HELPER = `<?php
$lf_dir = dirname( ABSPATH ) . '/';
$GLOBALS['lf_flags'] = json_decode( (string) @file_get_contents( $lf_dir . 'flags.json' ), true ) ?: array();
$GLOBALS['lf_dir'] = $lf_dir;
add_filter( 'lfst_security_server_kind', static fn( $k ) => $GLOBALS['lf_flags']['kind'] ?? $k );
foreach ( array( 'lfst_security_finding', 'lfst_security_setting_changed', 'lfst_security_login_locked' ) as $lf_hook ) {
	add_action( $lf_hook, static function ( ...$a ) use ( $lf_hook ) { file_put_contents( $GLOBALS['lf_dir'] . 'events.jsonl', wp_json_encode( array( 'hook' => $lf_hook, 'args' => $a ) ) . "\\n", FILE_APPEND | LOCK_EX ); }, 10, 4 );
}
add_filter( 'pre_http_request', static function ( $r, $a, $url ) {
	$file = $GLOBALS['lf_dir'] . 'checksums.json';
	if ( str_contains( $url, '/core/checksums/' ) && file_exists( $file ) ) return array( 'headers' => array(), 'body' => file_get_contents( $file ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	return ! empty( $GLOBALS['lf_flags']['blind'] ) && str_starts_with( $url, home_url() ) ? new WP_Error( 'blocked', 'blocked' ) : $r;
}, 10, 3 );
add_action( 'template_redirect', static function () {
	$file = ABSPATH . '.htaccess';
	if ( ! empty( $GLOBALS['lf_flags']['break'] ) && file_exists( $file ) && str_contains( file_get_contents( $file ), 'Liteforge' ) ) { status_header( 500 ); exit; }
}, 0 );
// The shared helper hides stored update information, so this puts some back.
add_filter( 'pre_site_transient_update_plugins', static fn( $v ) => empty( $GLOBALS['lf_flags']['update'] ) ? $v : (object) array( 'last_checked' => time(), 'checked' => array(), 'response' => array( $GLOBALS['lf_flags']['update'] => (object) array( 'new_version' => '9.9', 'slug' => 'x', 'plugin' => $GLOBALS['lf_flags']['update'] ) ), 'no_update' => array(), 'translations' => array() ), 20 );
add_action( 'pre_user_query', static function ( $q ) { if ( ! empty( $GLOBALS['lf_flags']['hide'] ) ) $q->query_where .= " AND user_login <> 'ghost'"; } );
`;

/** Runs a complete scan the way the screen does and returns its findings by code. */
async function scan(): Promise<{ status: any; all: any[]; by: (code: string) => any[] }> {
  let now = (await api('/liteforge/v1/security/scan/start', {})).r;
  assert.equal(now.running, true);
  for (let i = 0; now.running && i < 200; i++) {
    const r = await api('/liteforge/v1/security/scan/step', {});
    assert.ok(r.ok, JSON.stringify(r.r));
    assert.ok(r.r.progress >= now.progress || !r.r.running, 'progress never goes back');
    now = r.r;
  }
  assert.equal(now.last, 'done');
  const all: any[] = [];
  for (let page = 1, pages = 1; page <= pages; page++) { const r = (await api(`/liteforge/v1/security/findings?page=${page}`)).r; pages = r.pages; all.push(...r.items); }
  return { status: now, all, by: (code) => all.filter((f) => f.code === code) };
}
const checkOf = (s: any, id: string) => s.checks.find((c: any) => c.id === id);

async function visitor(url = '/', opts = {}): Promise<Page> {
  const ctx = await browser.newContext(opts);
  await blockExternal(ctx);
  const page = await ctx.newPage();
  await page.goto(site.url + url);
  return page;
}

/** Files of the untouched copy, for the official list this test serves. Editor scripts are left out: they are only read once per PC in the false alarm test. */
const sums: Record<string, string> = {};
async function trim(): Promise<void> {
  for (const d of ['wp-includes/js/dist', 'wp-includes/js/tinymce', 'wp-includes/sodium_compat', 'wp-includes/php-ai-client', 'wp-includes/blocks']) {
    if (fs.existsSync(at(d))) for (const f of fs.readdirSync(at(d), { recursive: true, withFileTypes: true })) if (f.isFile() && /(?<!\.min|\.asset)\.js$/.test(f.name)) fs.rmSync(path.join(f.parentPath, f.name));
  }
  for (const d of fs.readdirSync(at('wp-content/themes'))) if (/^twentytwentyt|^twentytwentyfour/.test(d)) fs.rmSync(at('wp-content/themes', d), { recursive: true });
  const files = ['wp-admin', 'wp-includes', '.'].flatMap((top) => fs.readdirSync(at(top), { recursive: top !== '.', withFileTypes: true }).filter((f) => f.isFile() && f.name !== 'wp-config.php').map((f) => path.relative(site.root, path.join(f.parentPath, f.name)).split(path.sep).join('/')));
  // The virus scanner of Windows looks at every script the first time PHP opens it, which is slow one by one.
  const code = 'chdir($argv[1]); $o = array(); foreach (explode("\\n", trim(stream_get_contents(STDIN))) as $f) $o[$f] = md5_file($f); echo json_encode($o);';
  const parts = await Promise.all([0, 1, 2, 3].map((n) => run(path.join(toolDir(PINS.matrix[COMBO].php), 'php.exe'), ['-n', '-r', code, '--', site.root], { input: files.filter((_, i) => i % 4 === n).join('\n'), timeoutMs: 180000 })));
  for (const p of parts) Object.assign(sums, JSON.parse(p.stdout));
}

before(async () => {
  site = await createSite({ id: ID, combo: COMBO, kadence: false });
  await trim();
  const from = path.join(REPO_ROOT, 'wp/site-tools');
  for (const p of ['liteforge-site-tools.php', 'includes', 'modules/security', 'build/admin', 'build/security-admin', 'build/security-view']) fs.cpSync(path.join(from, p), at('wp-content/plugins/liteforge-site-tools', p), { recursive: true });
  put('wp-content/mu-plugins/t-helper.php', HELPER.replace("dirname( ABSPATH ) . '/'", `'${site.dir.replaceAll('\\', '/')}/'`));
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  browser = await launchBrowser();
  admin = await adminContext(browser, site);
  screen = await admin.newPage();
  await screen.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=security`);
  await screen.waitForSelector('.lfst-security');
});
after(async () => { await browser?.close(); if (!process.env.LITEFORGE_KEEP) await destroySite(ID); });


test('no alarm in the source of WordPress, its bundled themes and plugins, Kadence Blocks and every site feature', async () => {
  const m = PINS.matrix[COMBO];
  // Sources are piped in, because Windows checks each script file again whenever PHP opens it.
  const probe = path.join(site.dir, 'probe.php');
  fs.writeFileSync(probe, `<?php
define( 'ABSPATH', '/' );
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function home_url() { return 'http://127.0.0.1'; } function site_url() { return home_url(); } function content_url() { return home_url(); }
foreach ( array( 'files', 'markup', 'code' ) as $f ) require $argv[1] . "/class-$f.php";
$n = 0; $out = array();
while ( false !== ( $line = fgets( STDIN ) ) ) {
	list( $name, $source ) = json_decode( $line );
	$m = new ReflectionMethod( 'Liteforge\\\\SiteTools\\\\Security\\\\Code', str_ends_with( $name, '.php' ) ? 'php' : 'script' );
	$m->setAccessible( true );
	foreach ( $m->invoke( null, $source ) as $h ) $out[] = array( $name, $h['code'], $h['line'] );
	++$n;
}
echo json_encode( array( 'files' => $n, 'hits' => $out ) );`);
  const roots = [path.join(toolDir(m.wp), 'wordpress'), path.join(toolDir(m.kadence), 'kadence-blocks'), path.join(REPO_ROOT, 'wp/site-tools')];
  const sources = roots.flatMap((root) => fs.readdirSync(root, { recursive: true, withFileTypes: true }).filter((f) => f.isFile() && /\.(php|m?js|html?|svg)$/.test(f.name) && !f.parentPath.includes('icon-library')).map((f) => path.join(f.parentPath, f.name)));
  const input = sources.map((f) => JSON.stringify([f, fs.readFileSync(f, 'utf8')])).join('\n');
  const r = await run(path.join(toolDir(m.php), 'php.exe'), ['-n', '-d', 'memory_limit=512M', probe, path.join(REPO_ROOT, 'wp/site-tools/modules/security')], { input, timeoutMs: 180000 });
  const { files, hits } = JSON.parse(r.stdout);
  assert.ok(files > 4000, String(files));
  assert.deepEqual(hits, []);
});

test('a clean site: no alarm, only honest notes, and what could not be checked is named', async () => {
  const { status: s, all } = await scan();
  assert.deepEqual(all.filter((f) => ['malware', 'files'].includes(f.group)).map((f) => `${f.code} ${f.place}:${f.line} ${f.excerpt}`), []);
  const expected = ['headers_missing', 'no_https', 'unused_plugin', 'xmlrpc_on', ...(COMBO === 'minimum' ? ['old_php'] : [])].sort();
  assert.deepEqual([...new Set(all.map((f) => f.code))].filter((c) => c !== 'unused_theme').sort(), expected, JSON.stringify(all.filter((f) => !expected.includes(f.code)).map((f) => [f.code, f.place])));
  assert.equal(checkOf(s, 'core').state, 'not_checked');
  assert.match(checkOf(s, 'core').note, /could not be reached/);
  assert.equal(checkOf(s, 'theme').state, 'not_checked');
  assert.equal(checkOf(s, 'config').state, 'partly', 'update information is missing in this environment');
});

test('planted problems are found, explained without secrets, and reported once to other features', async () => {
  // Harmless stand-ins, put together here so that no real pattern is stored in this file.
  const ev = 'ev' + 'al', dec = 'base64' + '_decode', inflate = 'gz' + 'inflate', q = '$_G' + 'ET', scr = 'scr' + 'ipt', ifr = 'ifr' + 'ame';
  const P = 'wp-content/plugins/demo-planted/';
  put(`${P}demo-planted.php`, '<?php\n/* Plugin Name: Planted */\n');
  put(`${P}decoded.php`, `<?php exit;\n$password = 'hunter2hunter2'; ${ev}( ${dec}( 'ZWNobyAxOw==' ) );\n`);
  put(`${P}stored.php`, `<?php exit;\n$x = ${inflate}( 'abc' );\n${ev}( $x );\n`);
  put(`${P}input.php`, `<?php exit;\ncall_user_func( ${q}['lfst_demo'], 1 );\n`);
  put(`${P}command.php`, `<?php exit;\npass${'thru'}( 'echo ' . escapeshellarg( ${q}['lfst_demo'] ) );\n`);
  put(`${P}page.php`, `<?php exit;\ninclude __DIR__ . '/' . ${q}['lfst_page'];\n`);
  put(`${P}image.php`, `<?php exit;\ninclude __DIR__ . '/logo.png';\n`);
  put(`${P}pieces.php`, `<?php exit;\n$f = 'base' . '64_de' . 'code';\n`);
  put(`${P}plain.php`, `<?php exit;\n${ev}( 'return 1;' );\n`);
  put(`${P}harmless.php`, `<?php\n// ${ev}( ${dec}( $x ) ) is only mentioned here.\nclass Demo_Safe { function system( $a ) { return $this->exec( $a ); } function exec( $a ) { return '${ev}(' . $a; } }\n`);
  put(`${P}run.js`, `${ev}( at${'ob'}( 'MTsx' ) );\n`);
  put(`${P}frame.html`, `<p>x</p>\n<${ifr} src="https://hidden.example/x" width="0" height="0"></${ifr}>\n<${ifr} src="https://www.youtube.com/embed/1" width="560"></${ifr}>`);
  put('wp-content/uploads/2026/tool.php', '<?php echo 1;\n');
  put('wp-content/uploads/2026/index.php', '<?php\n// Silence is golden.\n');
  put('wp-content/uploads/2026/sneaky/index.php', '<?php // ?><?php echo 1;');
  put('wp-content/uploads/2026/invoice.php.jpg', 'x');
  put('wp-content/uploads/2026/photo.png', Buffer.concat([Buffer.from('89504e470d0a1a0a', 'hex'), Buffer.alloc(20000), Buffer.from('<?php echo 1; ?>')]));
  put('wp-content/uploads/2026/.htaccess', 'AddType application/x-httpd-php .jpg\n');
  put('.env', 'DB_PASSWORD=topsecretvalue\n');
  put('.env.example', 'X=\n');
  put(`${P}.env.testing`, 'X=\n');
  put(`${P}demo.sql`, '-- sample\n');
  put('wp-content/uploads/2026/backup.sql', '-- dump\n');
  put('old-site.sql', '-- dump topsecretvalue\n');
  put('wp-admin/about.php', `${fs.readFileSync(at('wp-admin/about.php'), 'utf8')}\n// changed\n`);
  fs.rmSync(at('wp-admin/credits.php'));
  put('wp-includes/cache-old.php', '<?php\n// unknown\n');
  put('checksums-note.php', '<?php\n');
  fs.writeFileSync(path.join(site.dir, 'checksums.json'), JSON.stringify({ checksums: sums }));
  flag({ hide: '1', update: 'demo-planted/demo-planted.php' });
  await php(`
    wp_set_current_user( 1 );
    $GLOBALS['lf_flags']['hide'] = '';
    kses_remove_filters();
    foreach ( json_decode( file_get_contents( 'php://stdin' ), true ) as $t => $c ) wp_insert_post( wp_slash( array( 'post_title' => $t, 'post_content' => $c, 'post_status' => 'publish', 'post_type' => 'page' ) ) );
    wp_insert_user( array( 'user_login' => 'newcomer', 'user_pass' => wp_generate_password(), 'role' => 'administrator', 'user_email' => 'n@example.test' ) );
    wp_insert_user( array( 'user_login' => 'ghost', 'user_pass' => wp_generate_password(), 'role' => 'administrator', 'user_email' => 'g@example.test' ) );
    wp_insert_user( array( 'user_login' => 'admin', 'user_pass' => wp_generate_password(), 'role' => 'administrator', 'user_email' => 'a@example.test' ) );
    update_option( 'users_can_register', 1 ); update_option( 'default_role', 'editor' );
    update_option( 'zzgone_settings', 'x', false ); update_option( 'zzgone_more', 'x', false ); update_option( 'wpseo_titles', 'x', false );
    update_option( 'zzgone_footer', '<${scr} src="https://tracker.example/a.js"></${scr}>', false );
    update_option( 'theme_mods_gonetheme', array( 1 ), false );
    update_option( 'zzgone_big', str_repeat( 'a b ', 230000 ), true );
    global $wpdb; $wpdb->query( "CREATE TABLE {$wpdb->prefix}zzgone_log (id int)" );
    wp_schedule_event( time() + 9999, 'daily', 'zzgone_daily' );
    wp_schedule_event( time() + 9999, 'daily', 'a1b2c3d4e5f6a7b8c9d0', array( 'https://drop.example/x.txt' ) );
  `, JSON.stringify({
    'External script': `<p>x</p><${scr} src="https://cdn.example/a.js"></${scr}><${scr} type="application/ld+json">{}</${scr}>`,
    'Hidden script': `<${scr}>${ev}( at${'ob'}( 'MTsx' ) )</${scr}>`,
    'Hidden frame': `<${ifr} style="display:none" src="https://frame.example/"></${ifr}>`,
    'Old parts': '<!-- wp:zzgone/slider /--><p>[zzgone_gallery id="3"] and [sic] stay. <code>[zz_sample id="1"]</code></p>',
  }));
  fs.rmSync(path.join(site.dir, 'events.jsonl'), { force: true });
  const { status: s, all, by } = await scan();
  const has = (code: string, place: RegExp, line = 0) => { const f = by(code).find((x) => place.test(x.place) && (!line || x.line === line)); assert.ok(f, `${code} ${place}:${line} in ${JSON.stringify(by(code).map((x) => [x.place, x.line]))}`); assert.ok(f.why && f.fix.length, code); return f; };
  has('php_runs_decoded', /decoded\.php$/, 2);
  has('php_runs_decoded_value', /stored\.php$/, 3);
  has('php_runs_input', /input\.php$/, 2);
  has('php_command_input', /command\.php$/, 2);
  has('php_includes_input', /page\.php$/, 2);
  has('php_includes_media', /image\.php$/, 2);
  has('php_hidden_name', /pieces\.php$/, 2);
  assert.equal(has('php_eval', /plain\.php$/, 2).confidence, 'low');
  assert.equal(all.some((f) => /harmless\.php/.test(f.place)), false);
  has('script_decoded', /run\.js$/, 1);
  assert.match(has('hidden_frame', /frame\.html$/, 2).title, /hidden\.example/);
  assert.equal(by('hidden_frame').length, 1);
  has('php_in_uploads', /2026\/tool\.php$/);
  has('php_in_uploads', /sneaky\/index\.php$/);
  assert.equal(by('php_in_uploads').length, 2, 'an empty index.php is normal');
  has('double_extension', /invoice\.php\.jpg$/);
  has('php_in_media', /photo\.png$/);
  has('server_rule', /uploads\/2026\/\.htaccess$/, 1);
  assert.equal(has('exposed_file', /^\.env$/).severity, 'critical');
  has('exposed_file', /^old-site\.sql$/);
  has('exposed_file', /uploads\/2026\/backup\.sql$/);
  assert.equal(by('exposed_file').length, 3, 'files that plugins ship are public anyway');
  has('core_changed', /^wp-admin\/about\.php$/);
  has('core_missing', /^wp-admin\/credits\.php$/);
  has('core_unknown', /^wp-includes\/cache-old\.php$/);
  has('root_unknown', /^checksums-note\.php$/);
  assert.equal(all.filter((f) => f.group === 'files').length, 4, JSON.stringify(all.filter((f) => f.group === 'files').map((f) => f.place)));
  assert.equal(checkOf(s, 'core').state, 'checked');
  assert.match(has('content_script_external', /External script/).title, /cdn\.example/);
  has('content_script_external', /zzgone_footer/);
  has('content_script_hidden', /Hidden script/);
  has('content_frame', /Hidden frame/);
  has('new_admin', /newcomer/);
  has('hidden_admin', /ghost/);
  has('admin_name', /^admin$/);
  assert.equal(by('new_admin').some((f) => f.place === site.adminUser), false);
  assert.equal(has('open_registration', /^$/).severity, 'high');
  has('odd_event', /a1b2c3/);
  has('left_event', /zzgone_daily/);
  has('left_table', /zzgone_log/);
  assert.match(has('left_settings', /zzgone_/).why, /4/);
  assert.match(has('left_settings_known', /wpseo/).title, /Yoast/);
  has('left_theme_settings', /gonetheme/);
  has('autoload_large', /^$/);
  assert.equal(has('left_shortcode', /zzgone_gallery/).posts[0].text, 'Old parts');
  assert.deepEqual(by('left_shortcode').length, 1);
  has('left_block', /zzgone\/slider/);
  assert.match(has('plugin_outdated', /demo-planted/).title, /Planted 9\.9/);
  has('unused_plugin', /demo-planted/);
  // Nothing private is stored, and nothing was changed or removed.
  const stored = await php(`echo wp_json_encode( array( get_option( 'lfst_security_findings' ), get_option( 'lfst_security_scan' ) ) );`);
  assert.doesNotMatch(stored, /hunter2hunter2|topsecretvalue|ZWNobyAxOw/);
  assert.ok(fs.existsSync(at(P, 'decoded.php')) && fs.existsSync(at('.env')));
  const told = events().filter((e) => e.hook === 'lfst_security_finding').map((e) => e.args[0]);
  assert.ok(told.some((f) => f.code === 'php_runs_decoded' && f.severity === 'critical' && f.title));
  assert.equal(told.some((f) => f.code === 'no_https'), false, 'known findings are not reported again');
});

test('a finding can be ignored with a reason, and the choice can be undone', async () => {
  const list = async (q = '') => (await api(`/liteforge/v1/security/findings?group=malware${q}`)).r.items as any[];
  const id = (await list('&severity=low')).find((x) => x.code === 'php_eval').id;
  assert.equal((await api('/liteforge/v1/security/ignore', { id, reason: ' ' })).r.data.status, 400);
  assert.equal((await api('/liteforge/v1/security/ignore', { id: 'f'.repeat(32), reason: 'fine here' })).r.data.status, 404);
  assert.equal((await api('/liteforge/v1/security/ignore', { id, reason: 'Our own <b>snippet</b>' })).r.ignored, 1);
  assert.equal((await list('&ignored=true'))[0].ignored.reason, 'Our own snippet');
  put('wp-content/plugins/demo-planted/plain.php', `<?php exit;\n${'ev' + 'al'}( 'return 2;' );\n`);
  assert.equal((await api('/liteforge/v1/security/unignore', { id })).r.ignored, 0);
  await api('/liteforge/v1/security/ignore', { id, reason: 'Our own snippet' });
});

test('the theme is compared with its signed list, and a tampered list is not trusted', async () => {
  const slug = await php('echo get_template();');
  const dir = at('wp-content/themes', slug);
  await seal(dir, '1.0.0');
  let r = await scan();
  assert.equal(r.by('php_eval').length, 1, 'an ignored finding comes back when the code changes');
  assert.equal(checkOf(r.status, 'theme').state, 'checked');
  assert.match(checkOf(r.status, 'theme').note, /skilled attacker/);
  assert.equal(r.by('theme_changed').length + r.by('theme_unknown').length + r.by('theme_missing').length + r.by('theme_signature').length, 0);
  fs.appendFileSync(path.join(dir, 'style.css'), '\n/* x */');
  fs.writeFileSync(path.join(dir, 'extra.txt'), 'x');
  fs.rmSync(path.join(dir, 'readme.txt'));
  const list = JSON.parse(fs.readFileSync(path.join(dir, 'integrity.json'), 'utf8'));
  list.version = '1.0.1';
  fs.writeFileSync(path.join(dir, 'integrity.json'), JSON.stringify(list));
  r = await scan();
  assert.match(r.by('theme_changed')[0].place, /style\.css$/);
  assert.match(r.by('theme_unknown')[0].place, /extra\.txt$/);
  assert.match(r.by('theme_missing')[0].place, /readme\.txt$/);
  assert.equal(r.by('theme_signature').length, 1);
  assert.equal(checkOf(r.status, 'theme').state, 'partly');
});

test('steps are short, one at a time, continue in the background, skip a file that stops PHP, and can be stopped', async () => {
  await api('/liteforge/v1/security/scan/start', {});
  assert.match(await php(`echo wp_next_scheduled( 'lfst_security_step' ) ? 'planned' : 'no';`), /planned/);
  const began = Date.now();
  await Promise.all([api('/liteforge/v1/security/scan/step', {}), api('/liteforge/v1/security/scan/step', {})]);
  assert.ok(Date.now() - began < 20000);
  await api('/liteforge/v1/security/scan/stop', {});
  await api('/liteforge/v1/security/scan/start', {});
  await php(`do_action( 'lfst_security_step' );`);
  assert.ok(Number(await php(`echo get_option( 'lfst_security_scan' )['progress'];`)) > 0, 'the background event does the work too');
  await api('/liteforge/v1/security/scan/stop', {});
  await api('/liteforge/v1/security/scan/start', {});
  // A step that dies while it reads a file leaves that file out next time.
  await wpOk(site, ['eval', `register_shutdown_function( static function () { exit( 0 ); } ); add_filter( 'wp_doing_cron', '__return_true' ); $s = Liteforge\\SiteTools\\Security\\Scan::load(); $s->current = 'C:/x/bad.php'; $m = new ReflectionMethod( 'Liteforge\\SiteTools\\Security\\Scanner', 'after_crash' ); $m->setAccessible( true ); $m->invoke( null, $s );`]);
  assert.match(await php(`echo wp_json_encode( get_option( 'lfst_security_scan' )['skip'], JSON_UNESCAPED_SLASHES );`), /bad\.php/);
  const s = (await api('/liteforge/v1/security/scan/stop', {})).r;
  assert.equal(s.running, false);
  assert.equal(s.last, 'stopped');
  assert.ok(s.finished > 0, 'earlier results stay');
  assert.match(await php(`echo wp_next_scheduled( 'lfst_security_step' ) ? 'planned' : 'no';`), /no/);
  assert.match(await php(`echo wp_next_scheduled( 'lfst_security_daily' ) ? 'daily' : 'no';`), /daily/);
  await save({ scan_daily: false });
  assert.match(await php(`echo wp_next_scheduled( 'lfst_security_daily' ) ? 'daily' : 'no';`), /no/);
});

test('server rules: written between markers, checked, copyable elsewhere, rolled back on failure, removed cleanly', async () => {
  const own = '# My own rule\nOptions -Indexes\n';
  put('.htaccess', own);
  const now = () => fs.readFileSync(at('.htaccess'), 'utf8');
  // Caddy: nothing is written, and the screen says that the switch is not enough.
  await save({ block_htaccess: true });
  assert.equal(now(), own);
  let s = await status();
  assert.equal(s.server.kind, 'caddy');
  assert.equal(s.server.writes, false);
  assert.match(s.server.features.block_htaccess.state.text, /Not working/);
  assert.match(s.server.features.block_htaccess.rules, /respond @lfst_private 403/);
  // Pretend to be Apache: the file is written, and the check still tells the truth because Caddy ignores it.
  flag({ kind: 'apache' });
  await save({ block_hotlink: true, no_upload_php: true, hotlink_allow: ['https://www.Partner.example/page', 'google.*', ''] });
  const text = now();
  assert.ok(text.startsWith(own));
  assert.match(text, /# BEGIN Liteforge file protection[\s\S]*Require all denied[\s\S]*# END Liteforge file protection/);
  assert.match(text, /RewriteCond %\{HTTP_REFERER\} !\^https\?:\/\/\(\[\^\/\]\+\\\.\)\?\(127\\\.0\\\.0\\\.1\|partner\\\.example\|google\\\.\[a-z\.\]\{2,7\}\)/);
  assert.match(fs.readFileSync(at('wp-content/uploads/.htaccess'), 'utf8'), /FilesMatch.*phtml/);
  s = await status();
  assert.equal(s.server.writes, true);
  assert.match(s.server.features.block_hotlink.state.text, /Not working/);
  // Saving again does not repeat the rules, and turning one off leaves the rest.
  await api('/liteforge/v1/security/check', {});
  assert.equal(now(), text);
  await save({ block_hotlink: false });
  assert.doesNotMatch(now(), /hotlink/);
  assert.match(now(), /file protection/);
  await save({ block_htaccess: false, no_upload_php: false });
  assert.equal(now(), own);
  assert.equal(fs.existsSync(at('wp-content/uploads/.htaccess')), false);
  // The site answers 500 with the new rules: the earlier file comes back.
  flag({ kind: 'apache', break: '1' });
  await save({ block_htaccess: true });
  assert.equal(now(), own);
  assert.match((await status()).server.features.block_htaccess.state.text, /put back at once/);
  assert.equal((await get('/')).status, 200);
  // The site cannot reach itself: nothing is written.
  flag({ break: '', blind: '1' });
  await api('/liteforge/v1/security/check', {});
  assert.equal(now(), own);
  assert.match((await status()).server.features.block_htaccess.state.text, /would not have noticed/);
  // Turning the whole feature off removes the rules, and turning it on puts them back.
  flag({ blind: '' });
  await api('/liteforge/v1/security/check', {});
  assert.match(now(), /Liteforge/);
  await api('/liteforge/v1/modules', { enabled: [] });
  assert.equal(now(), own);
  await wpOk(site, ['option', 'delete', 'lfst_enabled_modules']);
  await admin.request.get(`${site.url}/wp-admin/index.php`);
  assert.match(now(), /Liteforge/);
  await save({ block_htaccess: false });
  assert.equal(now(), own);
  flag({ kind: '' });
  fs.writeFileSync(path.join(site.dir, 'flags.json'), '{}');
  assert.equal((await api('/liteforge/v1/settings/security', { hotlink_allow: ['bad domain"]'] })).r.data.status, 400);
});

test('the copyable Caddy rules load and really refuse', async () => {
  await save({ hotlink_allow: ['partner.example', 'google.*'] });
  const { features } = (await status()).server;
  const file = path.join(site.dir, 'Rules.Caddyfile');
  const { freePort, daemon, stopPid, waitForPort } = await import('../../src/verify/proc.ts');
  const port = await freePort();
  const exe = path.join(toolDir('caddy'), process.platform === 'win32' ? 'caddy.exe' : 'caddy');
  fs.writeFileSync(file, `{\n\tadmin off\n\tauto_https off\n\tpersist_config off\n}\nhttp://127.0.0.1:${port} {\n\tbind 127.0.0.1\n\troot * "${site.root.replaceAll('\\', '/')}"\n\troute {\n${['block_htaccess', 'block_hotlink', 'no_upload_php'].map((k) => features[k].rules).join('\n')}\n\tfile_server\n\t}\n}\n`);
  const pid = daemon(exe, ['run', '--config', file, '--adapter', 'caddyfile'], path.join(site.dir, 'rules.log'), { ...process.env, XDG_DATA_HOME: site.dir, XDG_CONFIG_HOME: site.dir });
  try {
    await waitForPort(port);
    const ask = async (p: string, referer = '') => (await fetch(`http://127.0.0.1:${port}${p}`, { headers: referer ? { referer } : {} })).status;
    const image = '/wp-includes/images/blank.gif';
    assert.equal(await ask('/.htaccess'), 403);
    assert.equal(await ask(image), 200);
    assert.equal(await ask(image, 'https://thief.example/'), 403);
    assert.equal(await ask(image, 'https://notpartner.example/'), 403);
    assert.equal(await ask(image, 'https://shop.partner.example/x'), 200);
    assert.equal(await ask(image, 'https://www.google.co.uk/'), 200);
    assert.equal(await ask(image, `${site.url}/`), 200);
    assert.equal(await ask('/wp-content/uploads/2026/tool.php'), 403);
    assert.equal(await ask('/wp-content/uploads/2026/photo.png'), 200);
  } finally { await stopPid(pid, 'caddy'); }
});

test('file editors: each switch closes its own screen and background request', async () => {
  const theme = await php('echo get_stylesheet();');
  const edit = (form: Record<string, string>) => admin.request.post(`${site.url}/wp-admin/admin-ajax.php`, { form: { action: 'edit-theme-plugin-file', newcontent: 'x', nonce: 'x', ...form } });
  assert.equal((await admin.request.get(`${site.url}/wp-admin/theme-editor.php`)).status(), 200);
  await save({ no_theme_editor: true });
  assert.equal((await admin.request.get(`${site.url}/wp-admin/theme-editor.php`)).status(), 403);
  assert.equal((await admin.request.get(`${site.url}/wp-admin/plugin-editor.php`)).status(), 200);
  assert.equal((await edit({ theme, file: 'style.css' })).status(), 403);
  assert.notEqual((await edit({ plugin: 'hello.php', file: 'hello.php' })).status(), 403);
  assert.equal(await php(`wp_set_current_user( 1 ); echo current_user_can( 'edit_themes' ) ? 'y' : 'n', current_user_can( 'edit_plugins' ) ? 'y' : 'n', current_user_can( 'edit_theme_options' ) ? 'y' : 'n', current_user_can( 'update_themes' ) ? 'y' : 'n';`), 'nyyy');
  await save({ no_theme_editor: false, no_plugin_editor: true });
  assert.equal((await admin.request.get(`${site.url}/wp-admin/plugin-editor.php`)).status(), 403);
  assert.equal((await admin.request.get(`${site.url}/wp-admin/theme-editor.php`)).status(), 200);
  await save({ no_plugin_editor: false, block_htaccess: true });
  assert.equal((await edit({ theme, file: '.htaccess' })).status(), 403);
  await save({ block_htaccess: false });
  assert.equal((await admin.request.get(`${site.url}/wp-admin/plugin-editor.php`)).status(), 200);
  const told = events().filter((e) => e.hook === 'lfst_security_setting_changed').map((e) => e.args);
  assert.ok(told.some(([k, v, old]) => k === 'no_theme_editor' && v === true && old === false));
});

test('hardening switches work one by one and leave nothing behind', async () => {
  const version = await php('echo wp_get_wp_version();');
  const home = await (await get('/')).text();
  assert.match(home, new RegExp(`WordPress ${version.replaceAll('.', '\\.')}`));
  await save({ security_headers: true });
  let r = await get('/');
  assert.equal(r.headers.get('x-content-type-options'), 'nosniff');
  assert.equal(r.headers.get('referrer-policy'), 'strict-origin-when-cross-origin');
  assert.match(r.headers.get('permissions-policy')!, /camera=\(self\)/);
  assert.equal(r.headers.get('content-security-policy'), null);
  await save({ security_headers: false, same_site_frames: true });
  r = await get('/');
  assert.equal(r.headers.get('content-security-policy'), "frame-ancestors 'self'");
  assert.equal(r.headers.get('permissions-policy'), null);
  await wpOk(site, ['post', 'create', '--user=1', '--post_status=publish', '--post_name=embed-me', '--post_title=Embed me', '--post_content=x']);
  r = await get('/embed-me/embed/');
  assert.equal(r.status, 200);
  assert.equal(r.headers.get('x-frame-options'), null, 'embeds may be shown elsewhere');
  await save({ same_site_frames: false, hide_version: true });
  const hidden = await (await get('/')).text();
  assert.doesNotMatch(hidden, new RegExp(`WordPress ${version.replaceAll('.', '\\.')}|ver=${version.replaceAll('.', '\\.')}["'&]`));
  assert.doesNotMatch(await (await get('/feed/')).text(), /<generator>/);
  await save({ hide_version: false, no_xmlrpc: true });
  assert.equal((await get('/xmlrpc.php', { method: 'POST', body: '<methodCall><methodName>system.listMethods</methodName></methodCall>' })).status, 403);
  assert.doesNotMatch(await (await get('/')).text(), /xmlrpc/);
  await save({ no_xmlrpc: false });
  assert.equal((await get('/xmlrpc.php', { method: 'POST', body: '<methodCall><methodName>system.listMethods</methodName></methodCall>' })).status, 200);
  assert.match((await get('/?author=1')).headers.get('location') ?? '', /author/);
  await save({ no_user_list: true });
  assert.equal((await get('/?author=1')).status, 404);
  assert.equal((await get('/wp-json/wp/v2/users')).status, 401);
  assert.equal((await get('/index.php?rest_route=/wp/v2/users/1')).status, 401);
  assert.equal((await get('/wp-sitemap-users-1.xml')).status, 404);
  assert.doesNotMatch(await (await get(`/wp-json/oembed/1.0/embed?url=${encodeURIComponent(`${site.url}/embed-me/`)}`)).text(), /author_name/);
  assert.ok((await api('/wp/v2/users?context=edit')).ok, 'signed-in editors still see users');
  await save({ no_user_list: false });
  assert.equal((await get('/wp-json/wp/v2/users')).status, 200);
});

test('right-click and dragging: discouraged for visitors only, never in fields or from the keyboard', async () => {
  await wpOk(site, ['post', 'create', '--user=1', '--post_type=page', '--post_status=publish', '--post_name=copy', '--post_title=Copy', `--post_content=<!-- wp:html --><p id="text">Some words</p><p><a id="link" href="/">A link</a> <input id="field" aria-label="Field"> <img id="pic" alt="" width="40" height="40" src="${site.url}/wp-includes/images/w-logo-blue.png"></p><!-- /wp:html -->`]);
  assert.doesNotMatch(await (await get('/copy/')).text(), /security-view/);
  await save({ no_right_click: true, no_image_drag: true });
  const p = await visitor('/copy/');
  await p.evaluate(() => { (window as any).seen = []; for (const t of ['contextmenu', 'dragstart']) window.addEventListener(t, (e) => (window as any).seen.push([(e.target as Element).id, e.defaultPrevented])); });
  for (const id of ['text', 'link', 'pic', 'field']) await p.click(`#${id}`, { button: 'right' });
  assert.deepEqual(await p.evaluate(() => (window as any).seen.splice(0)), [['text', true], ['link', true], ['pic', true], ['field', false]]);
  await p.focus('#link');
  await p.keyboard.press('Shift+F10');
  await p.evaluate(() => { const l = document.getElementById('link')!; l.dispatchEvent(new KeyboardEvent('keydown', { key: 'ContextMenu', bubbles: true })); l.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true })); });
  assert.ok((await p.evaluate(() => (window as any).seen.splice(0))).every((x: any) => x[1] === false));
  await p.evaluate(() => document.getElementById('pic')!.dispatchEvent(new DragEvent('dragstart', { bubbles: true, cancelable: true })));
  assert.deepEqual(await p.evaluate(() => (window as any).seen.splice(0)), [['pic', true]]);
  await p.dblclick('#text');
  assert.ok((await p.evaluate(() => getSelection()!.toString())).length > 0, 'text can still be selected');
  await p.context().close();
  assert.doesNotMatch(await (await admin.request.get(`${site.url}/copy/`)).text(), /security-view/);
  await save({ no_right_click: false, no_image_drag: false });
  assert.doesNotMatch(await (await get('/copy/')).text(), /security-view/);
});

test('sign-in: general messages, a lock that ends, separate count for known browsers, unlocking by reset or by an administrator', async () => {
  await save({ generic_login: true, login_limit: true, login_attempts: 3, login_minutes: 5 });
  const login = async (user: string, pass: string, cookie = '') => {
    const r = await get('/wp-login.php', { method: 'POST', headers: { cookie: `wordpress_test_cookie=WP%20Cookie%20check; ${cookie}`, 'content-type': 'application/x-www-form-urlencoded', 'x-forwarded-for': `10.0.0.${Math.floor(Math.random() * 250)}` }, body: new URLSearchParams({ log: user, pwd: pass, testcookie: '1' }) });
    return { status: r.status, body: await r.text(), cookies: r.headers.getSetCookie() };
  };
  const unknown = await login('nobody', 'x');
  const wrong = await login(site.adminUser, 'x');
  for (const r of [unknown, wrong]) assert.match(r.body, /The user name or password is not correct/);
  const good = await login(site.adminUser, site.adminPass);
  assert.equal(good.status, 302);
  const cookie = good.cookies.find((c) => c.startsWith('lfst_device='))!;
  assert.match(cookie, /HttpOnly/i);
  const device = cookie.split(';')[0]!;
  for (let i = 0; i < 3; i++) await login('nobody', 'x');
  const locked = await login(site.adminUser, site.adminPass);
  assert.equal(locked.status, 200);
  assert.match(locked.body, /Too many failed sign-ins\. Try again in 5 minutes/);
  assert.equal((await login(site.adminUser, site.adminPass, device)).status, 302, 'a browser that signed in before is not locked out');
  assert.equal((await login(site.adminUser, site.adminPass, 'lfst_device=' + 'a'.repeat(32) + '.' + 'b'.repeat(32))).status, 200, 'a made-up cookie does not help');
  assert.ok((await api('/wp/v2/users/me')).ok, 'existing sessions stay signed in');
  assert.ok(events().some((e) => e.hook === 'lfst_security_login_locked'));
  const lock = (await status()).locks[0];
  assert.equal(lock.address, '127.0.0.1');
  await api('/liteforge/v1/security/unlock', { id: lock.id });
  assert.equal((await login(site.adminUser, site.adminPass)).status, 302);
  // Locked again; a password reset opens it.
  for (let i = 0; i < 3; i++) await login('nobody', 'x');
  assert.equal((await login('newcomer', 'x')).status, 200);
  const key = await php(`echo get_password_reset_key( get_user_by( 'login', 'newcomer' ) );`);
  const first = await get(`/wp-login.php?action=rp&key=${key}&login=newcomer`);
  const jar = first.headers.getSetCookie().map((c) => c.split(';')[0]).join('; ');
  await get('/wp-login.php?action=resetpass', { method: 'POST', headers: { cookie: jar, 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ pass1: 'A-new-long-pass-1', pass2: 'A-new-long-pass-1', rp_key: key }) });
  assert.equal((await login('newcomer', 'A-new-long-pass-1')).status, 302);
  // The reset form does not say whether an account exists.
  const reset = (u: string) => get('/wp-login.php?action=lostpassword', { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ user_login: u }) });
  assert.equal((await reset('nobody')).headers.get('location')?.split('/').pop(), (await reset('newcomer')).headers.get('location')?.split('/').pop());
  // Time is up.
  for (let i = 0; i < 3; i++) await login('nobody', 'x');
  await php(`$l = get_option( 'lfst_security_locks' ); foreach ( $l as &$x ) $x['until'] = time() - 1; update_option( 'lfst_security_locks', $l );`);
  assert.equal((await login(site.adminUser, site.adminPass)).status, 302);
  await save({ generic_login: false, login_limit: false });
  assert.match((await login('nobody', 'x')).body, /not registered/);
});

test('only administrators can use the routes, and changes need a nonce', async () => {
  const editor = await php(`echo wp_insert_user( array( 'user_login' => 'ed', 'user_pass' => 'pw-ed-123', 'role' => 'editor', 'user_email' => 'e@example.test' ) );`);
  for (const [p, method] of [['status', 'GET'], ['findings', 'GET'], ['scan/start', 'POST'], ['scan/step', 'POST'], ['scan/stop', 'POST'], ['check', 'POST'], ['ignore', 'POST'], ['unignore', 'POST'], ['unlock', 'POST']] as const) {
    const body = { id: 'a'.repeat(32), reason: 'because' };
    assert.equal((await get(`/wp-json/liteforge/v1/security/${p}`, { method, ...(method === 'POST' ? { body: JSON.stringify(body), headers: { 'content-type': 'application/json' } } : {}) })).status, 401, p);
    assert.equal(await php(`wp_set_current_user( ${editor} ); $r = new WP_REST_Request( '${method}', '/liteforge/v1/security/${p}' ); $r->set_body_params( array( 'id' => str_repeat( 'a', 32 ), 'reason' => 'because' ) ); echo rest_do_request( $r )->get_status();`), '403', p);
  }
  assert.equal((await admin.request.post(`${site.url}/wp-json/liteforge/v1/security/scan/start`)).status(), 401, 'a cookie without a nonce is not enough');
});

test('the screen: scan, findings, ignoring, switches and accessibility', async () => {
  const p = await admin.newPage();
  const errors: string[] = [];
  p.on('pageerror', (e) => errors.push(e.message));
  await p.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=security`);
  await p.getByRole('button', { name: 'Scan now' }).click();
  await p.locator('progress').waitFor();
  await p.getByRole('button', { name: 'Scan now' }).waitFor({ timeout: 120000 });
  await p.getByLabel('Kind').selectOption('malware');
  await p.locator('.lfst-security-list > li', { hasText: 'Anyone can download' }).first().waitFor({ state: 'detached' });
  const item = p.locator('.lfst-security-list > li').first();
  await item.locator('summary').click();
  assert.match(await item.innerText(), /What to do/);
  const title = await item.locator('summary strong').innerText();
  assert.match(title, /Possible/);
  await item.getByRole('button', { name: 'Ignore…' }).click();
  await item.getByLabel('Why is this fine?').fill('Test entry');
  await item.getByRole('button', { name: 'Ignore this finding' }).click();
  await p.getByRole('option', { name: 'Ignored (1)' }).waitFor({ state: 'attached' });
  await p.getByLabel('Do not let other sites show your images').check();
  await p.locator('.lfst-security-switch', { hasText: 'This switch cannot do it alone' }).first().waitFor();
  await p.getByText('Rules for Caddy').click();
  await p.evaluate(AXE);
  assert.deepEqual(await p.evaluate(() => (window as any).axe.run('.lfst-security').then((r: any) => r.violations.map((v: any) => [v.id, v.nodes[0].html.slice(0, 200)]))), []);
  await p.getByRole('button', { name: 'Save changes' }).click();
  await p.locator('.lfst-security-switch', { hasText: 'Not working. The server still allows it.' }).first().waitFor();
  await p.setViewportSize({ width: 400, height: 900 });
  assert.ok(await p.evaluate(() => document.querySelector('.lfst-security')!.scrollWidth <= document.querySelector('.lfst-security')!.clientWidth + 1));
  if (process.env.LITEFORGE_SHOTS) { await p.setViewportSize({ width: 1300, height: 1000 }); await p.screenshot({ path: path.join(process.env.LITEFORGE_SHOTS, 'security.png'), fullPage: true }); }
  assert.deepEqual(errors, []);
  await p.close();
});

test('no PHP notices, and deactivating removes events', async () => {
  await save({ scan_daily: true });
  await wpOk(site, ['plugin', 'deactivate', 'liteforge-site-tools']);
  assert.equal(await php(`echo wp_next_scheduled( 'lfst_security_daily' ) || wp_next_scheduled( 'lfst_security_step' ) ? 'left' : 'clean';`), 'clean');
  assert.deepEqual(debugIssues(site), []);
});
