/**
 * Mail module, against a real SMTP server written below: plain, STARTTLS and TLS from the start, with a self-signed
 * certificate, refusals, dropped connections and silence. Nothing leaves this computer.
 */
import assert from 'node:assert/strict';
import { generateKeyPairSync, randomBytes, sign } from 'node:crypto';
import fs from 'node:fs';
import net, { type AddressInfo, type Socket } from 'node:net';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import tls from 'node:tls';
import type { Browser, BrowserContext, Page } from 'playwright';
import { REPO_ROOT } from '../../src/paths.ts';
import { adminContext, launchBrowser } from '../../src/verify/browser.ts';
import { createSite, debugIssues, destroySite, wpOk, type Combo, type SiteState } from '../../src/verify/env.ts';

const ID = 't-mail';
const USER = 'shop@example.com';
const PASS = 'corr3ct-Horse_battery/staple';
const AXE = path.join(REPO_ROOT, 'node_modules/axe-core/axe.min.js');
let site: SiteState, browser: Browser, admin: BrowserContext, page: Page;

/** A self-signed certificate for one host name. Node can sign but not write certificates, so the few fields are put together here. */
function certificate(name: string): { key: string; cert: string } {
  const der = (tag: number, ...parts: Buffer[]) => {
    const body = Buffer.concat(parts);
    const size = body.length < 128 ? [body.length] : body.length < 256 ? [0x81, body.length] : [0x82, body.length >> 8, body.length & 255];
    return Buffer.concat([Buffer.from([tag, ...size]), body]);
  };
  const oid = (hex: string) => der(6, Buffer.from(hex, 'hex'));
  const algorithm = der(0x30, oid('2a8648ce3d040302')); // ecdsa-with-SHA256
  const subject = der(0x30, der(0x31, der(0x30, oid('550403'), der(0x0c, Buffer.from(name)))));
  const time = (days: number) => der(0x17, Buffer.from(new Date(Date.now() + days * 864e5).toISOString().slice(2, 19).replace(/[-:T]/g, '') + 'Z'));
  const { privateKey, publicKey } = generateKeyPairSync('ec', { namedCurve: 'prime256v1' });
  const names = der(0x30, oid('551d11'), der(4, der(0x30, der(0x82, Buffer.from(name)))));
  const body = der(0x30, der(0xa0, der(2, Buffer.from([2]))), der(2, Buffer.concat([Buffer.from([1]), randomBytes(8)])), algorithm, subject, der(0x30, time(-1), time(30)), subject, publicKey.export({ type: 'spki', format: 'der' }), der(0xa3, der(0x30, names)));
  const raw = der(0x30, body, algorithm, der(3, Buffer.from([0]), sign('sha256', body, privateKey)));
  return { key: privateKey.export({ type: 'pkcs8', format: 'pem' }) as string, cert: `-----BEGIN CERTIFICATE-----\n${raw.toString('base64').replace(/.{64}/g, '$&\n')}\n-----END CERTIFICATE-----\n` };
}
const CERT = certificate('localhost');

interface Mail { from: string; to: string[]; data: string; user: string; secure: boolean }
interface Behaviour {
  greeting?: string | null; starttls?: boolean; auth?: string | null; refuse?: Record<string, string>;
  dropAt?: string; needAuth?: boolean;
}
/** A mail server. What it does wrong is decided by `act`, which a test can replace at any time. */
class SmtpServer {
  act: Behaviour = {};
  mails: Mail[] = [];
  seen: string[] = [];
  connections = 0;
  port = 0;
  private servers: net.Server[] = [];
  private sockets = new Set<Socket>();
  private implicit: boolean;
  constructor(implicit = false) { this.implicit = implicit; }

  async start(): Promise<this> {
    // "localhost" may lead to either address, and Windows tries the second one only after a pause.
    for (const host of ['127.0.0.1', '::1']) {
      const server = net.createServer((s) => {
        this.connections++;
        this.sockets.add(s);
        s.on('error', () => {}).on('close', () => this.sockets.delete(s));
        if (this.implicit) this.talk(this.secure(s), true); else this.talk(s, false);
      });
      await new Promise<void>((resolve, reject) => server.once('error', reject).listen(this.port, host, resolve));
      this.port = (server.address() as AddressInfo).port;
      this.servers.push(server);
    }
    return this;
  }
  stop(): void { for (const s of this.sockets) s.destroy(); for (const s of this.servers) s.close(); }
  reset(act: Behaviour = {}): void { this.act = act; this.mails = []; this.seen = []; this.connections = 0; }
  private secure(s: Socket): Socket { return new tls.TLSSocket(s, { isServer: true, key: CERT.key, cert: CERT.cert }).on('error', () => {}); }

  private talk(s: Socket, secure: boolean, again = false): void {
    const { act } = this;
    const say = (...lines: string[]) => s.write(lines.map((l) => `${l}\r\n`).join(''));
    let buffer = '', user = '', step = '', from = '', to: string[] = [], data: string | null = null;
    if (!again) {
      if (act.dropAt === 'connect') { s.destroy(); return; }
      if (act.greeting === null) return;
      say(act.greeting ?? '220 test ESMTP');
    }
    const login = (name: string, pass: string) => { if (name === USER && pass === PASS) { user = name; say('235 2.7.0 Accepted'); } else say(act.refuse?.PASS ?? '535 5.7.8 Authentication credentials invalid'); };
    const line = (text: string) => {
      const from64 = (t: string) => Buffer.from(t, 'base64').toString();
      this.seen.push(text);
      if (step === 'user') { user = ''; step = `pass:${from64(text)}`; say('334 UGFzc3dvcmQ6'); return; }
      if (step.startsWith('pass:')) {
        const name = step.slice(5); step = '';
        // Some servers repeat what they did not understand.
        if (act.refuse?.PASS?.includes('{sent}')) { say(act.refuse.PASS.replace('{sent}', `${text} ${from64(text)}`)); return; }
        login(name, from64(text)); return;
      }
      const verb = text.split(/[ :]/)[0]!.toUpperCase();
      if (act.dropAt === verb) { s.destroy(); return; }
      if (act.refuse?.[verb]) { say(act.refuse[verb]!); return; }
      if (verb === 'EHLO') say('250-test', ...(!secure && act.starttls ? ['250-STARTTLS'] : []), ...(act.auth === null ? [] : [`250-AUTH ${act.auth ?? 'LOGIN PLAIN'}`]), '250 8BITMIME');
      else if (verb === 'STARTTLS' && act.starttls) { say('220 Go ahead'); s.removeAllListeners('data'); this.talk(this.secure(s), true, true); }
      else if (verb === 'AUTH') { step = 'user'; say('334 VXNlcm5hbWU6'); }
      else if (verb === 'MAIL') { if (act.needAuth && !user) say('530 5.7.0 Authentication required'); else { from = /<(.*?)>/.exec(text)![1]!; to = []; say('250 OK'); } }
      else if (verb === 'RCPT') { to.push(/<(.*?)>/.exec(text)![1]!); say('250 OK'); }
      else if (verb === 'DATA') { data = ''; say('354 Go'); }
      else if (verb === 'QUIT') { say('221 Bye'); s.end(); }
      else say(verb === 'RSET' || verb === 'NOOP' ? '250 OK' : '502 5.5.1 Not implemented');
    };
    s.on('data', (chunk) => {
      buffer += chunk.toString('utf8');
      for (let at = buffer.indexOf('\r\n'); at >= 0; at = buffer.indexOf('\r\n')) {
        const text = buffer.slice(0, at);
        buffer = buffer.slice(at + 2);
        if (data === null) { line(text); continue; }
        if (text !== '.') { data += `${text}\n`; continue; }
        if (act.dropAt === 'END') { s.destroy(); return; }
        if (act.refuse?.END) say(act.refuse.END);
        else { this.mails.push({ from, to, data, user, secure }); say('250 2.0.0 Queued'); }
        data = null;
      }
    });
  }
}
const plain = new SmtpServer(), implicit = new SmtpServer(true);

const file = (name: string) => path.join(site.dir, name);
const flag = (name: string, on: boolean | string) => { if (on === false) fs.rmSync(file(name), { force: true }); else fs.writeFileSync(file(name), on === true ? '1' : on); };
let evals = 0;
/** Runs PHP inside the site, through an endpoint that exists only in this test. */
async function php(code: string): Promise<string> {
  fs.writeFileSync(file(`eval-${++evals}.php`), `<?php use Liteforge\\SiteTools\\Mail\\{Mail,Log,Password,Server,Transport,Failures,Dns,Source,Providers}; ${code}`);
  const r = await fetch(`${site.url}/wp-admin/admin-ajax.php?action=test_eval&n=${evals}`);
  const text = await r.text();
  assert.equal(r.status, 200, text.slice(0, 500));
  return text;
}
const api = (p: string, data?: unknown, method = data ? 'POST' : 'GET') => page.evaluate(([url, body, m]) => (window as any).wp.apiFetch({ path: `/liteforge/v1/${url}`, method: m, ...(body ? { data: body } : {}) }).then((r: unknown) => ({ ok: true, r }), (e: any) => ({ ok: false, r: e })), [p, data, method] as const) as Promise<{ ok: boolean; r: any }>;
const ok = async (p: string, data?: unknown, method?: string) => { const r = await api(p, data, method); assert.ok(r.ok, `${p}: ${JSON.stringify(r.r)}`); return r.r; };
const refuse = async (p: string, data: unknown, message: RegExp) => { const r = await api(p, data); assert.equal(r.ok, false, `${p} accepted ${JSON.stringify(data)}`); assert.match(r.r.message, message); };
const save = (data: object) => ok('settings/mail', data);
/** Points the site at one of the servers and signs in with the right password. */
async function use(server: SmtpServer, encryption: string, more: Record<string, unknown> = {}): Promise<void> {
  const host = (more.host as string) ?? 'localhost';
  await ok('mail/password', { value: PASS, host });
  await save({ smtp: true, host, port: server.port, encryption, auth: true, username: USER, from_email: 'hello@example.com', ...more });
}
const stages = async () => { const r = await ok('mail/test', {}, 'POST'); return { ok: r.ok as boolean, all: r.stages as { id: string; state: string; text: string; reply: string }[], ...Object.fromEntries(r.stages.map((s: any) => [s.id, s])) } as any; };
const states = (r: any) => r.all.map((s: any) => s.state).join(' ');
const send = (to = 'jane.doe@example.org') => ok('mail/send', { to });
const mail = (args = `'jane.doe@example.org', 'Order 7', 'Secret body text'`) => php(`echo wp_mail( ${args} ) ? 'yes' : 'no';`);
const log = async (query = '') => (await ok(`mail/log${query}`)).items as any[];
const notices = () => debugIssues(site).filter((l) => !/PHP Startup: Unable to load dynamic library/.test(l));

before(async () => {
  await Promise.all([plain.start(), implicit.start()]);
  site = await createSite({ id: ID, kadence: false, combo: (process.env.LFST_COMBO ?? process.env.LITEFORGE_COMBO ?? 'primary') as Combo });
  const to = path.join(site.root, 'wp-content/plugins/liteforge-site-tools');
  for (const p of ['liteforge-site-tools.php', 'includes', 'modules/mail', 'modules/connections', 'build/admin', 'build/mail-admin', 'build/connections-admin']) fs.cpSync(path.join(REPO_ROOT, 'wp/site-tools', p), path.join(to, p), { recursive: true });
  fs.writeFileSync(file('cert.pem'), CERT.cert);
  flag('ports', `${plain.port},${implicit.port}`);
  const dir = site.dir.replaceAll('\\', '/');
  fs.writeFileSync(path.join(site.root, 'wp-content/mu-plugins/mail-test.php'), `<?php
$has = fn( $f ) => file_exists( "${dir}/$f" );
$read = fn( $f ) => (string) file_get_contents( "${dir}/$f" );
foreach ( array( 'wp_ajax_test_eval', 'wp_ajax_nopriv_test_eval' ) as $h ) { add_action( $h, function () { wp_set_current_user( 1 ); include "${dir}/eval-" . (int) $_GET['n'] . '.php'; exit; } ); }
// The test environment normally catches every message, as a mail plugin could.
if ( ! $has( 'sink' ) ) { remove_all_filters( 'pre_wp_mail' ); }
if ( $has( 'ports' ) ) { add_filter( 'lfst_mail_ports', fn( $p ) => array_merge( $p, explode( ',', $read( 'ports' ) ) ) ); }
if ( $has( 'trust' ) ) { add_filter( 'lfst_mail_ca_file', fn() => "${dir}/cert.pem" ); }
if ( $has( 'constant' ) ) { define( 'LFST_KEY_SMTP', $read( 'constant' ) ); }
if ( $has( 'dns' ) ) { add_filter( 'lfst_mail_dns_records', fn( $r, $name ) => array_key_exists( $name, $d = json_decode( $read( 'dns' ), true ) ) ? $d[ $name ] : array(), 10, 2 ); }
if ( $has( 'other-host' ) ) { add_action( 'phpmailer_init', function ( $m ) use ( $read ) { $m->isSMTP(); $m->Host = '127.0.0.1'; $m->Port = (int) $read( 'other-host' ); $m->SMTPAuth = false; $m->SMTPAutoTLS = false; } ); }
if ( $has( 'no-checks' ) ) { add_action( 'phpmailer_init', function ( $m ) { $m->SMTPOptions = array( 'ssl' => array( 'verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true ) ); }, 99 ); }
if ( $has( 'replace' ) ) { function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) { return true; } }
`);
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  await php(`wp_create_user( 'editor1', 'editor-pass', 'e@example.test' ); ( new WP_User( get_user_by( 'login', 'editor1' )->ID ) )->set_role( 'editor' );`);
  browser = await launchBrowser();
  admin = await adminContext(browser, site).catch(() => adminContext(browser, site));
  page = await admin.newPage();
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=mail`);
  await page.waitForSelector('.lfst-mail-tabs');
});
after(async () => {
  await browser?.close();
  plain.stop();
  implicit.stop();
  await destroySite(ID);
});
beforeEach(async () => {
  for (const f of ['sink', 'trust', 'constant', 'dns', 'other-host', 'no-checks', 'replace']) flag(f, false);
  flag('ports', `${plain.port},${implicit.port}`);
  plain.reset();
  implicit.reset();
  await php(`global $wpdb; delete_option( 'lfst_mail' ); Password::delete(); Failures::clear(); Log::clear(); $wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '%lfst_mail_tests%'" );`);
});

test('changes nothing until it is set up, and only administrators reach it', async () => {
  assert.equal(await php(`require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php'; $m = new PHPMailer\\PHPMailer\\PHPMailer(); do_action_ref_array( 'phpmailer_init', array( &$m ) ); echo $m->Mailer, get_option( 'lfst_mail_db' ) ? 'table' : '';`), 'mail');
  assert.equal(await php(`echo apply_filters( 'wp_mail_from', 'a@example.com' ), apply_filters( 'wp_mail_from_name', 'WordPress' );`), 'a@example.comWordPress');
  const editor = await browser.newContext();
  await editor.request.get(`${site.url}/wp-login.php`);
  await editor.request.post(`${site.url}/wp-login.php`, { form: { log: 'editor1', pwd: 'editor-pass', testcookie: '1' } });
  const nonce = await (await editor.request.get(`${site.url}/wp-admin/admin-ajax.php?action=rest-nonce`)).text();
  assert.match(nonce, /^[0-9a-f]{10}$/);
  for (const [method, route] of [['GET', 'mail/status'], ['POST', 'mail/password'], ['DELETE', 'mail/password'], ['POST', 'mail/test'], ['POST', 'mail/send'], ['GET', 'mail/dns'], ['GET', 'mail/log'], ['DELETE', 'mail/log'], ['DELETE', 'mail/failures'], ['POST', 'settings/mail']] as const) {
    const o = { method, data: method === 'POST' ? { value: 'x', host: 'a.example', to: 'a@example.com', smtp: false } : undefined };
    assert.equal((await fetch(`${site.url}/wp-json/liteforge/v1/${route}`, { method, headers: { 'Content-Type': 'application/json' }, body: o.data ? JSON.stringify(o.data) : undefined })).status, 401, `${method} ${route} without signing in`);
    assert.equal((await editor.request.fetch(`${site.url}/wp-json/liteforge/v1/${route}`, { ...o, headers: { 'X-WP-Nonce': nonce } })).status(), 403, `${method} ${route} as an editor`);
  }
  assert.equal((await editor.request.get(`${site.url}/wp-admin/admin-post.php?action=lfst_mail_dismiss`)).status(), 403);
  await editor.close();
});

test('refuses hosts, ports and addresses that could reach something else', async () => {
  for (const host of ['smtp.example.com:25', 'ssl://smtp.example.com', 'a.example;b.example', 'a.example/x', 'user@a.example', '2130706433', '0x7f.1', '127.1', '[::1', 'a b', 'a..b', '-a.example', '_smtp.example.com', 'a.example\nb']) await refuse('settings/mail', { host }, /Enter only the name of the mail server/);
  for (const host of ['smtp.example.com', 'localhost', '127.0.0.1', '[::1]', 'SMTP.Example.com ']) assert.equal((await save({ host })).host, host.trim().toLowerCase());
  flag('ports', false);
  for (const port of [22, 80, 3306, 6379, plain.port]) await refuse('settings/mail', { port }, /is not a mail port/);
  for (const port of [25, 465, 587, 2465, 2525, 2587]) await save({ port });
  await refuse('settings/mail', { username: 'a\r\nRCPT TO:<x@example.com>' }, /line break/);
  await refuse('settings/mail', { from_email: 'nobody' }, /From address/);
  await refuse('settings/mail', { reply_to: 'a@b' }, /reply-to/);
  await refuse('settings/mail', { force_from: true }, /From address/);
  await refuse('settings/mail', { dkim_selector: 'a._domainkey/../x' }, /DKIM selector/);
  await refuse('settings/mail', { encryption: 'off' }, /encryption/);
  await refuse('settings/mail', { password: 'x' }, /password/);
  // Turning the server on needs everything a message will need.
  await save({ host: '', from_email: '', username: '' });
  await refuse('settings/mail', { smtp: true }, /name of your mail server/);
  await refuse('settings/mail', { smtp: true, host: 'localhost' }, /From address/);
  await refuse('settings/mail', { smtp: true, host: 'localhost', from_email: 'a@example.com' }, /user name/);
  await refuse('settings/mail', { smtp: true, host: 'localhost', from_email: 'a@example.com', username: 'u' }, /No password is saved/);
});

test('keeps the password encrypted, for one server only, and never returns it', async () => {
  await refuse('mail/password', { value: PASS, host: 'http://x' }, /mail server first/);
  await refuse('mail/password', { value: 'a\nb', host: 'localhost' }, /line break/);
  await use(plain, 'none');
  const everything = JSON.stringify([await ok('settings/mail'), await ok('mail/status'), await ok('mail/password', { value: PASS, host: 'localhost' })]);
  assert.ok(!everything.includes(PASS) && !everything.includes(PASS.slice(-4)), 'REST returned part of the password');
  assert.equal(await php(`global $wpdb; echo $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->options WHERE option_value LIKE %s", '%' . $wpdb->esc_like( ${JSON.stringify(PASS)} ) . '%' ) );`), '0');
  assert.equal((await ok('mail/status')).password.state, 'saved');

  // An attacker with the settings screen could otherwise read the password on a server of their own.
  await refuse('settings/mail', { host: '127.0.0.1' }, /belongs to another mail server/);
  await save({ smtp: false, host: '127.0.0.1' });
  const r = await stages();
  assert.match(r.signin.text, /belongs to another mail server/);
  assert.ok(!plain.seen.some((l) => l.startsWith('AUTH')), 'the password was offered to another server');

  // New salts make it unreadable. That must be said, and must not block other settings.
  await use(plain, 'none');
  await php(`$c = get_option( 'lfst_credentials' ); $c['smtp']['box'] = strrev( $c['smtp']['box'] ); update_option( 'lfst_credentials', $c );`);
  assert.equal((await ok('mail/status')).password.state, 'locked');
  await save({ log: true });
  plain.reset();
  assert.equal((await send()).ok, false);
  assert.equal(plain.connections, 0, 'there is nothing to say to the server without a password');
  assert.equal((await ok('mail/password', undefined, 'DELETE')).password.state, 'none');

  flag('constant', PASS);
  assert.equal((await ok('mail/status')).password.state, 'constant');
  assert.equal((await stages()).ok, true);
  await refuse('mail/password', { value: 'other', host: 'localhost' }, /wp-config\.php/);

  // Without the connections files only the constant is left.
  const from = path.join(site.root, 'wp-content/plugins/liteforge-site-tools/modules/connections');
  fs.renameSync(from, file('connections'));
  try {
    assert.equal((await send()).ok, true);
    flag('constant', false);
    const { password } = await ok('mail/status');
    assert.deepEqual([password.state, password.storage, password.constant], ['none', false, 'LFST_KEY_SMTP']);
    await refuse('mail/password', { value: 'x', host: 'localhost' }, /LFST_KEY_SMTP/);
  } finally { fs.renameSync(file('connections'), from); }
});

test('sends over STARTTLS, TLS from the start and an unencrypted connection', async () => {
  flag('trust', true);
  for (const [server, encryption, secure] of [[plain, 'tls', true], [implicit, 'ssl', true], [plain, 'none', false]] as const) {
    plain.reset({ starttls: true, needAuth: true });
    implicit.reset({ needAuth: true });
    await use(server, encryption, { from_name: 'Corner Shop', reply_to: 'help@example.com' });
    const r = await stages();
    assert.equal(states(r), 'ok ok ok ok', `${encryption}: ${JSON.stringify(r.all)}`);
    assert.equal(server.mails.length, 0, 'the connection test sends nothing');
    const sent = await send();
    assert.ok(sent.ok, JSON.stringify(sent));
    assert.match(sent.text, /does not prove that it arrives/);
    const [m] = server.mails;
    assert.deepEqual([m!.from, m!.to, m!.user, m!.secure], ['hello@example.com', ['jane.doe@example.org'], USER, secure]);
    assert.match(m!.data, /^From: Corner Shop <hello@example\.com>$/m);
    assert.match(m!.data, /^Reply-To: help@example\.com$/m);
    // Without encryption the server offered it. That was the owner's choice, so it is not used behind their back.
    if (!secure) assert.ok(!server.seen.includes('STARTTLS'));
  }
  assert.equal(await php(`wp_mail( 'a@example.org', 's', 'b' ); echo $GLOBALS['phpmailer']->Password . $GLOBALS['phpmailer']->Username;`), '', 'the password stays in memory');
  // A message that names its own sender and reply address keeps them, unless the owner says otherwise.
  plain.reset();
  const own = `'jane.doe@example.org', 's', 'b', array( 'From: Ada <ada@example.net>' )`;
  await mail(own);
  await save({ force_from: true });
  await mail(own);
  await mail(`'jane.doe@example.org', 's', 'b', array( 'From: ada@example.net', 'Reply-To: bob@example.net' )`);
  const head = (i: number) => /^From: (.*)\n[\s\S]*?^Reply-To: (.*)$/m.exec(plain.mails[i]!.data)!.slice(1);
  assert.deepEqual([head(0), head(1), head(2)], [['Ada <ada@example.net>', 'help@example.com'], ['Corner Shop <hello@example.com>', 'ada@example.net'], ['Corner Shop <hello@example.com>', 'bob@example.net']]);
  // A server that takes mail without a password.
  plain.reset({ auth: null });
  await save({ auth: false, encryption: 'none' });
  assert.equal(states(await stages()), 'ok ok ok skipped');
  assert.equal((await send()).ok, true);
});

test('explains what is wrong with the connection', async () => {
  // Not trusted: the certificate signs itself.
  plain.reset({ starttls: true });
  await use(plain, 'tls');
  let r = await stages();
  assert.equal(states(r), 'ok ok failed skipped');
  assert.match(r.encryption.text, /certificate cannot be trusted/);
  await save({ port: implicit.port, encryption: 'ssl' });
  r = await stages();
  assert.equal(states(r), 'ok ok failed skipped');
  assert.match(r.encryption.text, /certificate cannot be trusted/);
  // Code that turns the checks off does not get its way.
  flag('no-checks', true);
  assert.equal((await send()).ok, false);
  assert.equal(implicit.mails.length, 0);
  flag('no-checks', false);

  // Trusted, but made for another name.
  flag('trust', true);
  await use(implicit, 'ssl', { host: '127.0.0.1' });
  r = await stages();
  assert.match(r.encryption.text, /certificate was (not made for 127\.0\.0\.1|made for localhost, not for 127\.0\.0\.1)/);
  assert.ok(![...plain.seen, ...implicit.seen].some((l) => l.startsWith('AUTH')), 'signed in without a safe connection');

  // Encryption that does not fit the port, both ways, and a server without STARTTLS.
  await use(plain, 'ssl');
  assert.match((await stages()).encryption.text, /does not start with encryption\. Change the encryption to TLS/);
  plain.reset({ refuse: { STARTTLS: '502 5.5.1 Not implemented' } });
  await use(plain, 'tls');
  r = await stages();
  assert.match(r.encryption.text, /does not offer TLS/);
  assert.equal((await send()).ok, false, 'must not go on without encryption');
  assert.equal(plain.mails.length, 0);

  // Nothing there, wrong name, not a mail server, refused greeting.
  await php(`global $wpdb; $wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '%lfst_mail_tests%'" );`);
  const free = net.createServer();
  await new Promise<void>((done) => free.listen(0, '127.0.0.1', done));
  const { port } = free.address() as AddressInfo;
  await new Promise((done) => free.close(done));
  flag('ports', `${plain.port},${implicit.port},${port}`);
  await use(plain, 'none', { host: '127.0.0.1', port });
  r = await stages();
  assert.equal(states(r), 'ok failed skipped skipped');
  assert.match(r.connect.text, /refused the connection on port|did not answer on port/);
  await save({ smtp: false, host: 'no-such-host.invalid' });
  r = await stages();
  assert.equal(states(r), 'failed skipped skipped skipped');
  assert.match(r.lookup.text, /No server with the name no-such-host\.invalid was found/);
  plain.reset({ greeting: 'redis secret-banner' });
  await use(plain, 'none');
  r = await stages();
  assert.match(r.connect.text, /not like a mail server/);
  assert.ok(!JSON.stringify(r).includes('secret-banner'), 'showed what another service said');
  plain.reset({ greeting: '554 5.7.1 192.0.2.1 is on our block list' });
  r = await stages();
  assert.match(r.connect.text, /refused to talk/);
  assert.match(r.connect.reply, /block list/);
  plain.reset({ dropAt: 'connect' });
  assert.match((await stages()).connect.text, /closed the connection before it said anything/);
});

test('waits a limited time for a silent server', async () => {
  plain.reset({ greeting: null });
  await use(plain, 'none');
  const began = Date.now();
  const r = await stages();
  assert.match(r.connect.text, /said nothing/);
  assert.ok(Date.now() - began < 16000, `took ${Date.now() - began} ms`);
});

test('explains what is wrong with signing in and sending', async () => {
  await use(plain, 'none');
  await ok('mail/password', { value: 'wrong-password', host: 'localhost' });
  let r = await stages();
  assert.equal(states(r), 'ok ok ok failed');
  assert.match(r.signin.text, /did not accept the user name and password/);
  assert.match(r.signin.reply, /535 5\.7\.8/);
  await ok('mail/password', { value: PASS, host: 'localhost' });
  for (const [answer, message] of [
    ['535 5.7.139 Authentication unsuccessful, SmtpClientAuthentication is disabled for the Tenant.', /Microsoft does not allow/],
    ['534 5.7.9 Application-specific password required.', /app password/],
    ['454 4.7.0 Temporary authentication failure', /Wait a few minutes/],
  ] as const) {
    plain.reset({ refuse: { AUTH: answer } });
    assert.match((await stages()).signin.text, message);
  }
  plain.reset({ auth: 'XOAUTH3' });
  assert.match((await stages()).signin.text, /only sign-in methods that are not supported here/);
  plain.reset({ auth: null });
  assert.match((await stages()).signin.text, /does not let anyone sign in without encryption/);
  plain.reset({ dropAt: 'AUTH' });
  assert.match((await stages()).signin.text, /stopped answering during sign-in/);
  // A server that repeats the password must not put it on the screen.
  plain.reset({ refuse: { PASS: '500 5.5.2 Unknown command {sent}' } });
  r = await stages();
  assert.match(r.signin.reply, /Unknown command/);
  assert.ok(!r.signin.reply.includes(PASS) && !r.signin.reply.includes(Buffer.from(PASS).toString('base64')), r.signin.reply);

  await php(`global $wpdb; $wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '%lfst_mail_tests%'" );`);
  for (const [act, message] of [
    [{ refuse: { MAIL: '553 5.7.1 Sender address rejected' } }, /does not let you send from this From address/],
    [{ refuse: { RCPT: '550 5.1.1 <jane.doe@example.org> user unknown' } }, /refused a recipient/],
    [{ refuse: { END: '554 5.7.60 SMTP; Client does not have permissions to send as this sender' } }, /Send As/],
    [{ refuse: { DATA: '451 4.3.0 Try later' } }, /for now/],
    [{ dropAt: 'END' }, /may or may not have been delivered/],
  ] as [Behaviour, RegExp][]) {
    plain.reset(act);
    const sent = await send();
    assert.equal(sent.ok, false);
    assert.match(sent.text, message);
    assert.ok(!sent.reply.includes('jane.doe'), sent.reply);
  }
  await save({ auth: false });
  plain.reset({ needAuth: true });
  assert.match((await send()).text, /only takes messages after sign-in/);
});

test('limits tests, also when they arrive together', async () => {
  await use(plain, 'none');
  const all = await Promise.all(Array.from({ length: 14 }, () => api('mail/test', {}, 'POST')));
  assert.equal(all.filter((r) => r.ok).length, 10);
  assert.equal(all.find((r) => !r.ok)!.r.data.status, 429);
  assert.equal(plain.connections, 10);
  assert.equal((await api('mail/send', { to: 'a@example.com' })).r.data.status, 429);
  await refuse('mail/send', { to: 'a@example.com, b@example.com' }, /one complete email address/);
  await refuse('mail/send', { to: 'a@example.com\r\nBcc: b@example.com' }, /one complete email address/);
});

test('logs only what it promises, shows failures and cleans up', async () => {
  await use(plain, 'none');
  await mail();
  assert.deepEqual(await log(), [], 'the log is off by default');
  await save({ log: true, log_days: 7 });
  await mail(`array( 'Jane <jane.doe@example.org>', 'x@example.org', 'c@example.org', 'd@example.org' ), 'Order 7 for jane.doe@example.org <b>', 'Secret body text'`);
  await php(`retrieve_password( 'editor1' );`);
  let rows = await log();
  assert.deepEqual([rows[1].recipient, rows[1].result, rows[1].error], ['j•••@example.org, •••@example.org, •••@example.org +1', 'sent', '']);
  assert.match(rows[1].subject, /^Order 7 for j•••@example\.org/);
  assert.deepEqual([rows[0].source, rows[0].caller], ['WordPress', 'retrieve_password']);
  const dump = () => php(`global $wpdb; echo wp_json_encode( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}lfst_mail_log" ) ), wp_json_encode( get_option( 'lfst_mail_failures' ) );`);
  assert.doesNotMatch(await dump(), /Secret body|jane\.doe|key=|action=rp/);

  plain.reset({ refuse: { RCPT: '550 5.1.1 <jane.doe@example.org> user unknown' } });
  await mail();
  await mail();
  rows = await log('?result=failed');
  assert.equal(rows.length, 2);
  assert.match(rows[0].error, /refused a recipient[\s\S]*550 5\.1\.1 .*j•••@example\.org.* user unknown/);
  assert.doesNotMatch(await dump(), /jane\.doe/);
  const dash = await admin.newPage();
  await dash.goto(`${site.url}/wp-admin/`);
  assert.match(await dash.innerText('.lfst-mail-notice'), /2 emails from this site were not sent[\s\S]*refused a recipient/);
  // The link needs its nonce.
  await admin.request.get(`${site.url}/wp-admin/admin-post.php?action=lfst_mail_dismiss`);
  await dash.reload();
  assert.equal(await dash.locator('.lfst-mail-notice').count(), 1);
  await dash.click('.lfst-mail-notice a:has-text("Dismiss")');
  await dash.waitForURL(/wp-admin/);
  assert.equal(await dash.locator('.lfst-mail-notice').count(), 0);
  await dash.close();
  // Without the log, a failure is still noticed, but without a recipient or subject.
  await save({ log: false });
  await mail();
  assert.match((await ok('mail/status')).failures.summary, /1 email from this site was not sent/);
  assert.equal((await ok('mail/failures', undefined, 'DELETE')).failures, null);

  // A message that never got an answer, old entries and too many of them.
  assert.equal(await php(`global $wpdb; $t = $wpdb->prefix . 'lfst_mail_log'; Log::clear();
    $row = fn( $days ) => $wpdb->prepare( "( %s, '', '', '', '', 'open', '' )", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) );
    foreach ( array( 8, 8, 8, 8, 8, 8, 1, 1, 1, 1, 1, 1 ) as $days ) { $wpdb->query( "INSERT INTO $t ( sent_at, recipient, subject, source, caller, result, error ) VALUES " . implode( ',', array_fill( 0, 1000, $row( $days ) ) ) ); }
    $n = fn() => $wpdb->get_var( "SELECT COUNT(*) FROM $t" ); $out = array( $n() );
    do_action( 'lfst_mail_cleanup' ); $out[] = $n(); $out[] = wp_next_scheduled( 'lfst_mail_cleanup' ) <= time() + 300 ? 'soon' : 'late';
    do_action( 'lfst_mail_cleanup' ); $out[] = $n(); echo implode( ' ', $out );`), '12000 7000 soon 5000');
  assert.equal((await log())[0].result, 'lost');
  await ok('mail/log', undefined, 'DELETE');
  assert.deepEqual(await log(), []);
});

test('lets other mail plugins work and says who sends', async () => {
  await use(plain, 'none', { log: true });
  assert.deepEqual((await ok('mail/status')).others, []);

  flag('sink', true);
  assert.deepEqual((await ok('mail/status')).others, [{ kind: 'handler', name: 'Must-use plugin liteforge-verify.php' }]);
  assert.match((await send()).text, /Another plugin took over/);
  assert.equal(plain.connections, 0);
  assert.equal((await log())[0].result, 'handed');
  flag('sink', false);

  // Another plugin sets up its own server. It wins until the owner decides otherwise.
  const other = await new SmtpServer().start();
  try {
    flag('other-host', String(other.port));
    assert.deepEqual((await ok('mail/status')).others, [{ kind: 'setup', name: 'Must-use plugin mail-test.php' }]);
    assert.match((await send()).text, /not the one on this screen/);
    assert.deepEqual([other.mails.length, plain.mails.length], [1, 0]);
    assert.ok(!other.seen.some((l) => l.startsWith('AUTH')), 'gave the password to the other server');
    await save({ others: 'replace' });
    assert.equal((await send()).ok, true);
    assert.deepEqual([other.mails.length, plain.mails.length], [1, 1]);
  } finally { other.stop(); }
  flag('other-host', false);

  flag('replace', true);
  assert.deepEqual((await ok('mail/status')).others, [{ kind: 'function', name: 'Must-use plugin mail-test.php' }]);
  flag('replace', false);

  // A sender that WordPress itself refuses, with and without a mail server here.
  const wrong = `'a@example.org', 's', 'b', array( 'From: nobody' )`;
  assert.equal(await mail(wrong), 'no');
  assert.match((await log())[0].error, /no valid sender\. The plugin that sent it has set a wrong From address/);
  await save({ smtp: false, from_email: '' });
  assert.equal(await mail(wrong), 'no');
  assert.match((await log())[0].error, /no valid sender\. Enter a From address/);
});

test('explains the records of the domain and admits what it cannot know', async () => {
  const read = async (records: Record<string, string[]> | null, settings: object = {}) => {
    flag('dns', records ? JSON.stringify(records) : false);
    await save({ from_email: 'shop@mail.example.com', host: 'smtp.gmail.com', dkim_selector: '', ...settings });
    const r = await ok('mail/dns');
    return { ...r, by: (id: string) => r.records.find((x: any) => x.id === id) };
  };
  assert.match((await read({}, { from_email: 'a@shop.test' })).note, /not a public domain/);
  let r = await read({});
  assert.deepEqual([r.by('spf').state, r.by('dkim').state, r.by('dmarc').state], ['missing', 'unknown', 'missing']);
  assert.match(r.by('spf').text.join(' '), /v=spf1 include:_spf\.google\.com ~all/);
  r = await read({ 'mail.example.com': ['v=spf1 include:_spf.google.com -all', 'other=1'], 'google._domainkey.mail.example.com': ['v=DKIM1; k=rsa; p=MIIB'], '_dmarc.example.com': ['v=DMARC1; p=none; sp=reject'] });
  assert.deepEqual([r.by('spf').state, r.by('dkim').state, r.by('dmarc').state], ['ok', 'ok', 'ok']);
  assert.match(r.by('dmarc').text.join(' '), /belongs to the main domain[\s\S]*refuse messages/);
  r = await read({ 'mail.example.com': ['v=spf1 mx +all'], 'x1._domainkey.mail.example.com': ['v=DKIM1; p='], '_dmarc.mail.example.com': ['v=DMARC1; p=maybe'] }, { dkim_selector: 'x1' });
  assert.deepEqual([r.by('spf').state, r.by('dkim').state, r.by('dmarc').state], ['problem', 'problem', 'problem']);
  assert.match(r.by('spf').text.join(' '), /every server in the world[\s\S]*include:_spf\.google\.com/);
  r = await read({ 'mail.example.com': ['v=spf1 -all', 'v=spf1 ~all'], '_dmarc.mail.example.com': ['v=DMARC1; p=none', 'v=DMARC1; p=reject'] });
  assert.match(r.by('spf').text[0] + r.by('dmarc').text[0], /more than one SPF record.*more than one DMARC record/);
  assert.match((await read({ 'mail.example.com': [`v=spf1 ${Array.from({ length: 11 }, (_, i) => `include:s${i}.example`).join(' ')} ~all`] })).by('spf').text.join(' '), /more than 10/);
  assert.match((await read({}, { host: 'mail.example.net' })).by('dkim').text[0], /yours is not known/);
});

test('works on the screen', async () => {
  plain.reset({ starttls: true });
  flag('trust', true);
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=mail`);
  await page.getByLabel('Mail provider').selectOption('microsoft');
  assert.equal(await page.getByRole('textbox', { name: 'Mail server' }).inputValue(), 'smtp.office365.com');
  assert.match(await page.innerText('.lfst-mail-provider'), /Microsoft is switching off/);
  await page.getByLabel('Mail provider').selectOption('ses');
  await page.getByLabel('Region or kind of account').selectOption('email-smtp.eu-west-1.amazonaws.com');
  await page.getByLabel('Mail provider').selectOption('google');
  assert.match(await page.innerText('.lfst-mail-provider'), /app password/);
  const axe = async (where: string) => { await page.addScriptTag({ path: AXE }); assert.deepEqual(await page.evaluate(() => (window as any).axe.run('.lfst-mail').then((r: any) => r.violations.map((v: any) => [v.id, v.nodes[0].html.slice(0, 200)]))), [], where); };
  await axe('server');
  await page.getByLabel('Mail provider').selectOption('own');
  await page.getByRole('textbox', { name: 'Mail server' }).fill('localhost');
  await page.getByLabel('Encryption').selectOption('none');
  await page.locator('.lfst-mail').getByText('Without encryption, anyone on the way').waitFor();
  await page.getByLabel('Encryption').selectOption('tls');
  await page.getByLabel('Port').selectOption(String(plain.port));
  await page.getByLabel('User name').fill(USER);
  await page.getByLabel('Password', { exact: true }).fill(PASS);
  await page.getByLabel('From address').fill('hello@example.com');
  await page.getByLabel('Send all email through this mail server').check();
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.getByText('Saved. Send a test message now').first().waitFor();
  await page.locator('.lfst-mail').getByText('A password is saved.').waitFor();
  assert.ok(!(await page.content()).includes(PASS));
  if (process.env.LFST_SHOTS) await page.screenshot({ path: path.join(process.env.LFST_SHOTS, 'server.png'), fullPage: true });

  await page.getByRole('tab', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: 'Test the connection' }).click();
  await page.waitForSelector('[data-stage="signin"][data-state="ok"]');
  await page.getByLabel('Send to').fill('jane.doe@example.org');
  await page.getByRole('button', { name: 'Send test message' }).click();
  await page.waitForSelector('.lfst-mail-sent.is-success');
  assert.equal(plain.mails.length, 1);
  await axe('test');
  plain.reset({ starttls: true, refuse: { MAIL: '553 5.7.1 <script>alert(1)</script> no' } });
  await page.getByRole('button', { name: 'Send test message' }).click();
  await page.waitForSelector('.lfst-mail-sent.is-error');
  assert.match(await page.innerText('.lfst-mail-sent'), /does not let you send from this From address[\s\S]*553 5\.7\.1/);
  if (process.env.LFST_SHOTS) await page.screenshot({ path: path.join(process.env.LFST_SHOTS, 'test.png'), fullPage: true });

  await page.getByRole('tab', { name: 'Log' }).click();
  await page.getByLabel('Keep a log of sent email').check();
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.getByText('Changes saved.').first().waitFor();
  await mail();
  await page.getByRole('button', { name: 'Refresh' }).click();
  await page.waitForSelector('.lfst-mail-log .is-failed');
  await axe('log');
  if (process.env.LFST_SHOTS) await page.screenshot({ path: path.join(process.env.LFST_SHOTS, 'log.png'), fullPage: true });

  flag('dns', JSON.stringify({ 'example.com': ['v=spf1 mx ~all'] }));
  await page.getByRole('tab', { name: 'Domain records' }).click();
  await page.getByRole('button', { name: 'Read the records' }).click();
  await page.waitForSelector('[data-record="spf"]');
  await axe('dns');
  if (process.env.LFST_SHOTS) await page.screenshot({ path: path.join(process.env.LFST_SHOTS, 'dns.png'), fullPage: true });
});

test('leaves no PHP notices', () => assert.deepEqual(notices(), []));
