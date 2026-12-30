/**
 * On-demand local verification environment: portable MariaDB, a PHP-CGI pool, Caddy and disposable WordPress sites.
 * Everything binds to 127.0.0.1 and lives under LITEFORGE_HOME/envs. Outbound HTTP from WordPress is blocked.
 */
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import { randomBytes } from 'node:crypto';
import { DOWNLOADS_DIR, ENVS_DIR, REPO_ROOT, toolDir } from '../paths.ts';
import { daemon, freePort, processName, run, stopPid, waitForPort, type RunResult } from './proc.ts';

const exe = process.platform === 'win32' ? '.exe' : '';
export const PINS = JSON.parse(fs.readFileSync(path.join(REPO_ROOT, 'config/pins.json'), 'utf8'));
export type Combo = 'primary' | 'minimum';

export interface SiteState {
  id: string; combo: Combo; base: string; port: number; url: string; dir: string; root: string; db: string;
  adminUser: string; adminPass: string; phpPorts: number[]; phpPids: number[]; caddyPid: number;
  versions: { wp: string; php: string; kadence: string | null };
}
interface DbState { port: number; pid: number; password: string }

const dbDir = path.join(ENVS_DIR, '_db');
const dbStateFile = path.join(dbDir, 'state.json');
const siteDir = (id: string) => path.join(ENVS_DIR, id);
const slash = (p: string) => p.replaceAll('\\', '/');

async function writeJson(file: string, data: unknown): Promise<void> {
  await fsp.writeFile(`${file}.tmp`, JSON.stringify(data, null, 2));
  await fsp.rename(`${file}.tmp`, file);
}
const readJson = <T>(file: string): T | null => (fs.existsSync(file) ? (JSON.parse(fs.readFileSync(file, 'utf8')) as T) : null);

function mariaBin(name: string): string {
  const root = toolDir('mariadb');
  const sub = fs.readdirSync(root).find((d) => d.startsWith('mariadb-'));
  if (!sub) throw new Error('MariaDB is not installed. Run: npm run setup');
  return path.join(root, sub, 'bin', name + exe);
}

export async function startDb(): Promise<DbState> {
  await fsp.mkdir(dbDir, { recursive: true });
  const prev = readJson<DbState>(dbStateFile);
  if (prev && (await processName(prev.pid))?.toLowerCase().startsWith('mariadbd')) return prev;
  const data = path.join(dbDir, 'data');
  const password = prev?.password ?? randomBytes(18).toString('hex');
  if (!fs.existsSync(path.join(data, 'mysql'))) {
    const r = await run(mariaBin('mariadb-install-db'), [`--datadir=${data}`, `--password=${password}`]);
    if (r.code !== 0) throw new Error(`mariadb-install-db failed: ${r.stdout.slice(-400)} ${r.stderr.slice(-400)}`);
  }
  const port = await freePort();
  // Durability is traded for speed: this database only ever holds disposable test sites.
  const pid = daemon(mariaBin('mariadbd'), ['--no-defaults', `--datadir=${data}`, `--port=${port}`, '--bind-address=127.0.0.1', '--innodb-flush-log-at-trx-commit=0', '--skip-log-bin', '--innodb-buffer-pool-size=256M', '--console'], path.join(dbDir, 'db.log'));
  await waitForPort(port);
  const state = { port, pid, password };
  await writeJson(dbStateFile, state);
  startedDb = pid;
  return state;
}

async function sql(db: DbState, statement: string): Promise<void> {
  const r = await run(mariaBin('mariadb'), ['--no-defaults', '-h127.0.0.1', `-P${db.port}`, '-uroot', '-e', statement], { env: { ...process.env, MYSQL_PWD: db.password } });
  if (r.code !== 0) throw new Error(`SQL failed: ${r.stderr.slice(0, 300)}`);
}

function phpIni(phpKey: string, dir: string): string {
  const ext = path.join(toolDir(phpKey), 'ext');
  // PHP 8.1 for Windows has zip built in, so only load extensions that ship as files.
  const exts = ['curl', 'exif', 'fileinfo', 'gd', 'intl', 'mbstring', 'mysqli', 'openssl', 'sodium', 'zip'].filter((e) => process.platform !== 'win32' || fs.existsSync(path.join(ext, `php_${e}.dll`)));
  return [
    `extension_dir="${ext}"`, ...exts.map((e) => `extension=${e}`), 'zend_extension=opcache',
    'opcache.enable=1', 'opcache.enable_cli=0', 'opcache.revalidate_freq=0', 'opcache.memory_consumption=192', `opcache.cache_id="${path.basename(dir)}"`,
    'memory_limit=512M', 'upload_max_filesize=128M', 'post_max_size=128M', 'max_execution_time=180',
    'display_errors=0', 'log_errors=1', `error_log="${path.join(dir, 'php-error.log')}"`, `upload_tmp_dir="${path.join(dir, 'tmp')}"`, `sys_temp_dir="${path.join(dir, 'tmp')}"`,
    'cgi.fix_pathinfo=1', 'expose_php=0', 'session.save_path=""', 'date.timezone=UTC', 'realpath_cache_ttl=2',
  ].join('\n');
}

async function copyTree(src: string, dest: string): Promise<void> {
  if (process.platform === 'win32') {
    const r = await run('robocopy', [src, dest, '/E', '/MT:16', '/NFL', '/NDL', '/NJH', '/NJS', '/NP']);
    if (r.code >= 8) throw new Error(`robocopy failed: ${r.stdout.slice(-300)}`);
  } else await fsp.cp(src, dest, { recursive: true });
}

/** What this program started itself, so that it can stop it again. */
const started = new Set<string>(); let startedDb = 0;

async function launch(site: SiteState, workers: number): Promise<void> {
  started.add(site.id);
  const php = path.join(toolDir(PINS.matrix[site.combo].php), `php-cgi${exe}`);
  const ini = path.join(site.dir, 'php.ini');
  site.phpPorts = [];
  site.phpPids = [];
  for (let i = 0; i < workers; i++) {
    const port = await freePort();
    site.phpPids.push(daemon(php, ['-b', `127.0.0.1:${port}`, '-c', ini], path.join(site.dir, 'php-cgi.log'), { ...process.env, PHP_FCGI_MAX_REQUESTS: '0', PHPRC: site.dir }, site.root));
    site.phpPorts.push(port);
  }
  const caddyfile = `{
	admin off
	auto_https off
	persist_config off
}
http://127.0.0.1:${site.port} {
	bind 127.0.0.1
	root * "${slash(path.join(site.dir, 'www'))}"
	encode zstd gzip
	@static path *.css *.js *.webp *.png *.jpg *.jpeg *.gif *.svg *.avif *.woff2 *.woff *.ico *.pdf
	header @static Cache-Control "public, max-age=31536000"
	php_fastcgi ${site.phpPorts.map((p) => `127.0.0.1:${p}`).join(' ')} {
		try_files {path} {path}/index.php ${site.base}/index.php
		lb_policy least_conn
		read_timeout 180s
		write_timeout 180s
	}
	file_server
}
`;
  await fsp.writeFile(path.join(site.dir, 'Caddyfile'), caddyfile);
  await Promise.all(site.phpPorts.map((p) => waitForPort(p)));
  const caddyHome = path.join(site.dir, 'caddy');
  site.caddyPid = daemon(path.join(toolDir('caddy'), `caddy${exe}`), ['run', '--config', path.join(site.dir, 'Caddyfile'), '--adapter', 'caddyfile'], path.join(site.dir, 'caddy.log'), { ...process.env, XDG_DATA_HOME: caddyHome, XDG_CONFIG_HOME: caddyHome });
  await waitForPort(site.port);
  // The first request compiles WordPress and can take several seconds on a fresh copy.
  await Promise.all(site.phpPorts.map(() => fetch(`${site.url}/wp-login.php`, { signal: AbortSignal.timeout(60000) }).then((r) => r.arrayBuffer())));
  await writeJson(path.join(site.dir, 'state.json'), site);
}

export interface CreateOptions { id: string; combo?: Combo; base?: string; kadence?: boolean; workers?: number; locale?: string }

/** Creates (or recreates) a clean WordPress install and starts it. */
export async function createSite(o: CreateOptions): Promise<SiteState> {
  const t0 = Date.now();
  const mark = (l: string) => { if (process.env.LITEFORGE_TIMING) console.error(`${l} ${Date.now() - t0} ms`); };
  if (!/^[a-z0-9-]{1,40}$/.test(o.id)) throw new Error('Site id must be lowercase letters, digits or dashes');
  const combo = o.combo ?? 'primary';
  const base = o.base ?? '';
  await destroySite(o.id);
  const db = await startDb();
  mark('db');
  const dir = siteDir(o.id);
  const root = path.join(dir, 'www', ...base.split('/').filter(Boolean));
  await fsp.mkdir(path.join(dir, 'tmp'), { recursive: true });
  const m = PINS.matrix[combo];
  await copyTree(path.join(toolDir(m.wp), 'wordpress'), root);
  if (o.kadence !== false) await copyTree(path.join(toolDir(m.kadence), 'kadence-blocks'), path.join(root, 'wp-content/plugins/kadence-blocks'));
  mark('copy');
  await copyTree(path.join(REPO_ROOT, 'wp/verify-mu'), path.join(root, 'wp-content/mu-plugins'));
  await fsp.writeFile(path.join(dir, 'php.ini'), phpIni(m.php, dir));
  const dbName = `lf_${o.id.replaceAll('-', '_')}`;
  await sql(db, `DROP DATABASE IF EXISTS ${dbName}; CREATE DATABASE ${dbName} CHARACTER SET utf8mb4`);
  const port = await freePort();
  const site: SiteState = {
    id: o.id, combo, base, port, url: `http://127.0.0.1:${port}${base}`, dir, root, db: dbName, adminUser: 'lfadmin', adminPass: randomBytes(12).toString('hex'),
    phpPorts: [], phpPids: [], caddyPid: 0, versions: { wp: PINS.tools[m.wp].version, php: PINS.tools[m.php].version, kadence: o.kadence === false ? null : PINS.tools[m.kadence].version },
  };
  const salt = () => randomBytes(32).toString('hex');
  await fsp.writeFile(path.join(root, 'wp-config.php'), `<?php
define('DB_NAME', '${dbName}'); define('DB_USER', 'root'); define('DB_PASSWORD', '${db.password}'); define('DB_HOST', '127.0.0.1:' . trim((string) file_get_contents('${slash(path.join(dbDir, 'port'))}')));
define('DB_CHARSET', 'utf8mb4'); define('DB_COLLATE', '');
${['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'].map((k) => `define('${k}', '${salt()}');`).join('\n')}
$table_prefix = 'wp_';
define('WP_HOME', '${site.url}'); define('WP_SITEURL', '${site.url}');
define('WP_DEBUG', true); define('WP_DEBUG_LOG', '${slash(path.join(dir, 'debug.log'))}'); define('WP_DEBUG_DISPLAY', false); define('SCRIPT_DEBUG', false);
define('WP_HTTP_BLOCK_EXTERNAL', true); define('WP_ACCESSIBLE_HOSTS', '127.0.0.1'); define('DISABLE_WP_CRON', true); define('AUTOMATIC_UPDATER_DISABLED', true); define('FS_METHOD', 'direct');
define('LITEFORGE_VERIFY', true); define('LITEFORGE_KADENCE_ZIP', '${slash(path.join(DOWNLOADS_DIR, `${m.kadence}-${PINS.tools[m.kadence].version}.zip`))}'); define('LITEFORGE_MAIL_SINK', '${slash(path.join(dir, 'mail.jsonl'))}');
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
require_once ABSPATH . 'wp-settings.php';
`);
  await fsp.writeFile(path.join(dbDir, 'port'), String(db.port));
  await writeJson(path.join(dir, 'state.json'), site);
  await wpOk(site, ['core', 'install', `--url=${site.url}`, '--title=Liteforge verification', `--admin_user=${site.adminUser}`, `--admin_password=${site.adminPass}`, '--admin_email=admin@example.test', '--skip-email']);
  mark('install');
  // One call for both, because each start of WP-CLI takes seconds.
  await wpOk(site, ['eval', `global $wp_rewrite; $wp_rewrite->set_permalink_structure( '/%postname%/' ); $wp_rewrite->flush_rules( false );${o.kadence === false ? '' : " require_once ABSPATH . 'wp-admin/includes/plugin.php'; $r = activate_plugin( 'kadence-blocks/kadence-blocks.php' ); if ( is_wp_error( $r ) ) { WP_CLI::error( $r->get_error_message() ); }"}`]);
  // Kadence makes its tables on the first request after that, and stops with an error when two requests try at the same time.
  if (o.kadence !== false) await wpOk(site, ['eval', '1;']);
  mark('configured');
  await launch(site, o.workers ?? 4);
  mark('running');
  return site;
}

export function getSite(id: string): SiteState | null {
  return readJson<SiteState>(path.join(siteDir(id), 'state.json'));
}

/** Restarts a stopped site on its original port. */
export async function resumeSite(id: string): Promise<SiteState> {
  const site = getSite(id);
  if (!site) throw new Error(`No environment named ${id}`);
  const db = await startDb();
  await fsp.writeFile(path.join(dbDir, 'port'), String(db.port));
  if ((await processName(site.caddyPid))?.toLowerCase().startsWith('caddy')) return site;
  await launch(site, 4);
  return site;
}

export async function stopSite(id: string): Promise<void> {
  const site = getSite(id);
  if (!site) return;
  if (site.caddyPid) await stopPid(site.caddyPid, 'caddy');
  await Promise.all(site.phpPids.map((p) => stopPid(p, 'php-cgi')));
}

export async function destroySite(id: string): Promise<void> {
  const site = getSite(id);
  await stopSite(id); started.delete(id);
  if (site) { const db = await startDb(); await sql(db, `DROP DATABASE IF EXISTS ${site.db}`); }
  await fsp.rm(siteDir(id), { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
}

export function listSites(): string[] {
  return fs.existsSync(ENVS_DIR) ? fs.readdirSync(ENVS_DIR).filter((d) => fs.existsSync(path.join(ENVS_DIR, d, 'state.json')) && d !== '_db') : [];
}

/** Stops the sites that this program started. The database stops too, unless a site of another program still needs it. */
export async function stopStarted(): Promise<void> {
  await Promise.all([...started].map(stopSite)); started.clear();
  const db = readJson<DbState>(dbStateFile); if (!startedDb || db?.pid !== startedDb) return;
  const others = await Promise.all(listSites().map(async (id) => {
    const pid = getSite(id)?.caddyPid;
    // Without a number the site may still be on its way.
    return pid ? Boolean((await processName(pid))?.toLowerCase().startsWith('caddy')) : Date.now() - fs.statSync(path.join(siteDir(id), 'state.json')).mtimeMs < 300000;
  }));
  if (!others.some(Boolean)) { await stopPid(startedDb, 'mariadbd'); startedDb = 0; }
}

export async function stopAll(): Promise<void> {
  await Promise.all(listSites().map(stopSite));
  const db = readJson<DbState>(dbStateFile);
  if (db) await stopPid(db.pid, 'mariadbd');
}

/** Runs WP-CLI against a site. Arguments are passed as an array, never through a shell. */
export function wp(site: SiteState, args: string[], input?: string): Promise<RunResult> {
  const php = path.join(toolDir(PINS.matrix[site.combo].php), `php${exe}`);
  return run(php, ['-c', path.join(site.dir, 'php.ini'), path.join(toolDir('wpcli'), 'wp-cli.phar'), `--path=${site.root}`, '--no-color', ...args], { env: { ...process.env, PHPRC: site.dir, WP_CLI_CACHE_DIR: path.join(ENVS_DIR, '_db', 'wpcli'), WP_CLI_DISABLE_AUTO_CHECK_UPDATE: '1' }, input, timeoutMs: 180000 });
}
export async function wpOk(site: SiteState, args: string[], input?: string): Promise<string> {
  const r = await wp(site, args, input);
  if (r.code !== 0) throw new Error(`wp ${args.slice(0, 2).join(' ')} failed: ${(r.stderr || r.stdout).slice(-800)}`);
  return r.stdout.trim();
}

/** PHP log entries that do not originate in Kadence Blocks or WordPress core. */
export function debugIssues(site: SiteState): string[] {
  return ['debug.log', 'php-error.log'].flatMap((f) => {
    const file = path.join(site.dir, f);
    if (!fs.existsSync(file)) return [];
    return fs.readFileSync(file, 'utf8').split(/\n(?=\[\d{2}-)/).filter((l) => l.trim() && !/plugins[\\/]kadence-blocks[\\/]|\[Kadence Blocks\]|KadenceWP|wp_kb_|connection to WordPress\.org/.test(l));
  });
}
