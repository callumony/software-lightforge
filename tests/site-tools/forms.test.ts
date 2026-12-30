/** Forms module: submission with and without JavaScript, validation, spam controls, delivery, storage, privacy, editor. */
import { after, before, beforeEach, test } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import type { Browser, BrowserContext, Page } from 'playwright';
import { createSite, debugIssues, destroySite, wpOk, type Combo, type SiteState } from '../../src/verify/env.ts';
import { adminContext, blockExternal, launchBrowser, openEditor } from '../../src/verify/browser.ts';
import { REPO_ROOT } from '../../src/paths.ts';

const AXE = fs.readFileSync(path.join(REPO_ROOT, 'node_modules/axe-core/axe.min.js'), 'utf8');
const ID = 't-forms';
const FORM = 'form.wp-block-liteforge-form';
let site: SiteState, browser: Browser, admin: BrowserContext, screen: Page;

const field = (a: object) => `<!-- wp:liteforge/form-field ${JSON.stringify(a)} /-->`;
const form = (a: object, inner: string) => `<!-- wp:liteforge/form ${JSON.stringify(a)} -->\n${inner}\n<!-- /wp:liteforge/form -->`;
const submit = '<!-- wp:liteforge/form-submit {"text":"Send request","className":"button"} /-->';
const CONTACT = form({ formId: 'contact', className: 'contact-form', successMessage: 'We got it.', errorMessage: 'Please call us.', subject: 'Repair\r\nBcc: evil@example.test' }, [
  field({ fieldType: 'text', name: 'name', label: 'Name', required: true, autocomplete: 'name', className: 'field', fieldId: 'name' }),
  '<!-- wp:group --><div class="wp-block-group">' + field({ fieldType: 'email', name: 'email', label: 'Email', required: true, help: 'We reply here' }) + '</div><!-- /wp:group -->',
  field({ fieldType: 'select', name: 'topic', label: 'Topic', allowPrefill: true, options: [{ label: 'A repair', value: 'repair' }, { label: 'A service', value: 'service' }] }),
  field({ fieldType: 'textarea', name: 'message', label: 'Message', required: true, minLength: 10, rows: 5, allowPrefill: true }),
  field({ fieldType: 'hidden', name: 'source', defaultValue: 'website' }),
  submit,
].join('\n'));
const STORED = form({ formId: 'stored', storeEntries: true }, [
  field({ fieldType: 'text', name: 'name', label: 'Name' }), field({ fieldType: 'email', name: 'email', label: 'Email' }),
  field({ fieldType: 'checkbox-group', name: 'days', label: 'Days', options: [{ label: 'Monday', value: 'mon' }, { label: 'Tuesday', value: 'tue' }] }),
  field({ fieldType: 'file', name: 'cv', label: 'CV', accept: '.pdf,.png' }), submit,
].join('\n'));

const opts = [{ label: 'One', value: '1' }, { label: 'Two', value: '2' }];
const TYPES = form({ formId: 'types', recipient: 'sales' }, [
  field({ fieldType: 'tel', name: 'tel', label: 'Tel' }), field({ fieldType: 'url', name: 'url', label: 'Url' }), field({ fieldType: 'number', name: 'num', label: 'Num', min: '2', max: '10', step: '2' }),
  field({ fieldType: 'date', name: 'date', label: 'Date', min: '2027-01-01' }), field({ fieldType: 'time', name: 'time', label: 'Time', max: '17:00' }), field({ fieldType: 'radio', name: 'radio', label: 'Radio', options: opts }),
  field({ fieldType: 'checkbox', name: 'agree', label: 'Agree to <a href="/terms/">terms</a>', required: true, defaultValue: 'yes' }), field({ fieldType: 'checkbox-group', name: 'group', label: 'Group', options: opts }),
  field({ fieldType: 'text', name: 'code', label: 'Code', pattern: '[A-Z]{2}\\d+', maxLength: 5 }), field({ fieldType: 'text', name: 'action', label: 'Action' }), field({ fieldType: 'text', name: 'user[first.name]', label: 'First' }),
].join('\n'));
const SAVED = form({ formId: 'form-saved' }, field({ fieldType: 'email', name: 'email', label: 'Email', required: true }) + submit);
const REDIRECTS = [['r1', '/thanks/', /^\/thanks\/$/], ['r2', 'https://evil.test/', /^$/], ['r3', '//evil.test/x', /^$/], ['r4', 'javascript:alert(1)', /^(?!javascript)/]] as const;

const mails = () => { const f = path.join(site.dir, 'mail.jsonl'); return fs.existsSync(f) ? fs.readFileSync(f, 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []; };
const php = (code: string) => wpOk(site, ['eval', `use Liteforge\\SiteTools\\Forms\\{Token,Entries,Privacy,Mailer,Uploads}; ${code}`]);
const ids: Record<string, number> = {};
/** Creates every page in one WP-CLI call, because each call starts WordPress again. */
async function pages(list: { slug: string; content: string; type?: string; status?: string }[]): Promise<void> {
  const out = await wpOk(site, ['eval', 'wp_set_current_user(1); $ids = array(); foreach (json_decode(file_get_contents("php://stdin")) as $p) { $ids[$p->slug] = wp_insert_post(wp_slash(array("post_name" => $p->slug, "post_title" => ucfirst($p->slug), "post_content" => strtr($p->content, array("{saved}" => (string) ($ids["contact-us"] ?? 0), "{pattern}" => (string) ($ids["pattern"] ?? 0))), "post_type" => $p->type ?? "page", "post_status" => $p->status ?? "publish"))); } echo wp_json_encode($ids);'], JSON.stringify(list));
  Object.assign(ids, JSON.parse(out));
}
/** Test switches read by the mu-plugin below. */
const option = async (data: Record<string, string>) => { const r = await api('/wp/v2/settings', data); assert.ok(r.ok, JSON.stringify(r.r)); return r.r; };
const api = (p: string, data?: unknown, method = data ? 'POST' : 'GET') => screen.evaluate(([url, body, m]) => (window as any).wp.apiFetch({ path: url, method: m, ...(body ? { data: body } : {}) }).then((r: unknown) => ({ ok: true, r }), (e: any) => ({ ok: false, r: e })), [p, data, method] as const) as Promise<{ ok: boolean; r: any }>;
const settings = async (data: object) => { const r = await api('/liteforge/v1/settings/forms', data); assert.ok(r.ok, r.r.message); return r.r; };
const DEFAULTS = { recipients: [{ key: 'default', label: 'Bench', email: 'bench@example.test' }, { key: 'sales', label: 'Sales', email: 'sales@example.test' }], minSeconds: 0, throttleMax: 1000, throttleMinutes: 1440, linkLimit: 3 };

const html = async (slug: string) => (await fetch(`${site.url}/${slug}`)).text();
const tokenIn = (body: string) => /name="lfst_token" value="([^"]+)"/.exec(body)![1]!;
/** Like assert.match, but a failure shows the form instead of the whole page. */
const has = (body: string, re: RegExp) => assert.ok(re.test(body), `${re} not found in ${/<form [^>]*wp-block-liteforge-form[\s\S]*?<\/form>/.exec(body)?.[0] ?? body.slice(-1500)}`);
interface Reply { status: number; body: any }
async function send(token: string, fields: Record<string, string | string[] | Blob>, headers: Record<string, string> = {}): Promise<Reply> {
  const data = new FormData();
  data.set('lfst_token', token);
  for (const [k, v] of Object.entries(fields)) for (const one of Array.isArray(v) ? v : [v]) data.append(k, one as string);
  const r = await fetch(`${site.url}/wp-json/liteforge/v1/forms/submit`, { method: 'POST', body: data, headers });
  return { status: r.status, body: await r.json() };
}
const live = async (token: string) => (await (await fetch(`${site.url}/wp-json/liteforge/v1/forms/token`, { method: 'POST', body: new URLSearchParams({ lfst_token: token }) })).json()).token as string;
const GOOD = { name: 'Ada', email: 'ada@example.test', topic: 'repair', message: 'The chain slips a lot.' };

async function visitor(slug: string, js = true): Promise<Page> {
  const ctx = await browser.newContext({ javaScriptEnabled: js });
  await blockExternal(ctx);
  const p = await ctx.newPage();
  await p.goto(`${site.url}/${slug}`);
  return p;
}

before(async () => {
  site = await createSite({ id: ID, kadence: false, combo: (process.env.LITEFORGE_COMBO ?? 'primary') as Combo });
  const from = path.join(REPO_ROOT, 'wp/site-tools');
  const to = path.join(site.root, 'wp-content/plugins/liteforge-site-tools');
  // Only what this test needs, so unfinished work in other modules cannot affect it.
  for (const p of ['liteforge-site-tools.php', 'includes', 'modules/forms', 'build/admin', ...fs.readdirSync(path.join(from, 'build')).filter((n) => /^forms?(-|$)/.test(n)).map((n) => `build/${n}`)]) fs.cpSync(path.join(from, p), path.join(to, p), { recursive: true });
  fs.writeFileSync(path.join(site.root, 'wp-content/mu-plugins/forms-test.php'), `<?php
add_filter( 'pre_wp_mail', function ( $r, $a ) { update_option( 'ft_attachments', wp_json_encode( array_map( fn( $p ) => is_file( $p ) ? filesize( $p ) : -1, (array) $a['attachments'] ) ) ); return get_option( 'ft_mail_fails' ) ? false : $r; }, 20, 2 );
add_filter( 'lfst_form_spam_check', fn( $ok, $values ) => str_contains( $values['name'] ?? '', 'spammer' ) ? new WP_Error( 'x', 'The spam service said no.' ) : $ok, 10, 2 );
if ( get_option( 'ft_adapter' ) ) add_filter( 'lfst_form_deliver', function ( $r, $m ) { $mode = get_option( 'ft_adapter' ); return 'ok' === $mode ? true : ( 'bad' === $mode ? new WP_Error( 'x', 'secret adapter detail' ) : ( 'odd' === $mode ? 'yes' : $r ) ); }, 10, 2 );
foreach ( array( 'ft_mail_fails', 'ft_adapter', 'ft_attachments' ) as $o ) register_setting( 'general', $o, array( 'type' => 'string', 'show_in_rest' => true, 'default' => '' ) );
add_shortcode( 'ft_secret', fn() => 'SHORTCODE-RAN' );
`);
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  await wpOk(site, ['user', 'create', 'ed', 'ed@example.test', '--role=editor', '--user_pass=ed-pass']);
  await pages([
    { slug: 'contact', content: CONTACT }, { slug: 'stored', content: STORED }, { slug: 'types', content: TYPES }, { slug: 'gone', content: form({ formId: 'gone' }, field({ name: 'q', label: 'Q' })) },
    ...REDIRECTS.map(([slug, redirect]) => ({ slug, content: form({ formId: slug, redirect }, field({ name: 'q', label: 'Q' })) })),
    { slug: 'contact-us', content: SAVED, type: 'lfst_form' }, { slug: 'draft-form', content: SAVED, type: 'lfst_form', status: 'draft' },
    { slug: 'embedded', content: '<!-- wp:shortcode -->[liteforge_form id="contact-us"]<!-- /wp:shortcode --><!-- wp:liteforge/form-embed {"ref":{saved}} /-->' },
    { slug: 'missing', content: '<!-- wp:shortcode -->[liteforge_form id="draft-form"][liteforge_form id="nothing<b>"][liteforge_form]<!-- /wp:shortcode -->' },
    { slug: 'pattern', type: 'wp_block', content: form({ formId: 'pattern-form' }, field({ name: 'q', label: 'Q', required: true })) }, { slug: 'synced', content: '<!-- wp:block {"ref":{pattern}} /-->' },
    { slug: 'quick', content: '<!-- wp:shortcode -->[liteforge_form id="quick-contact"]<!-- /wp:shortcode -->' },
  ]);
  browser = await launchBrowser();
  admin = await adminContext(browser, site);
  screen = await admin.newPage();
  await screen.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=forms`);
  await screen.waitForSelector('.lfst-panel form');
});
after(async () => { await browser?.close(); await destroySite(ID); });
beforeEach(() => { fs.rmSync(path.join(site.dir, 'mail.jsonl'), { force: true }); });

test('without a recipient the owner is warned and the visitor gets the error message', async () => {
  await screen.getByText('Delivery is not configured.', { exact: false }).first().waitFor();
  await settings({ minSeconds: 0, throttleMax: 1000 });
  const r = await send(tokenIn(await html('contact/')), GOOD);
  assert.deepEqual([r.status, r.body.code, r.body.message], [502, 'lfst_delivery', 'Please call us.']);
  assert.equal(mails().length, 0);
});

test('settings screen: add a recipient, reject a bad one, send a test', async () => {
  await screen.reload();
  await screen.getByRole('button', { name: 'Add recipient' }).click();
  await screen.getByLabel('Name', { exact: true }).fill('Bench');
  await screen.getByLabel('Email address').fill('bench@example.test');
  await screen.getByRole('button', { name: 'Save changes' }).click();
  await screen.getByRole('button', { name: 'Send test message' }).click();
  await screen.getByText('WordPress handed the message', { exact: false }).first().waitFor();
  assert.equal(mails().at(-1).to, 'bench@example.test');
  await screen.getByText('Delivery is not configured.', { exact: false }).first().waitFor({ state: 'detached' });
  for (const email of ['nope', 'a@example.test\r\nBcc: b@example.test']) assert.equal((await api('/liteforge/v1/settings/forms', { recipients: [{ key: 'x', label: 'X', email }] })).ok, false);
  assert.equal((await api('/liteforge/v1/settings/forms', { recipients: [DEFAULTS.recipients[0], DEFAULTS.recipients[0]] })).ok, false);
  await settings(DEFAULTS);
});

test('markup follows the contract and never shows a recipient address', async () => {
  const body = await html('contact/');
  has(body, /<form [^>]*class="[^"]*contact-form wp-block-liteforge-form/);
  has(body, /<div class="field wp-block-liteforge-form-field"><label for="name">Name<\/label><input type="text" id="name" name="name" required autocomplete="name"><\/div>/);
  has(body, /<label for="contact-email">Email<\/label><input type="email" id="contact-email" name="email" aria-describedby="contact-email-help" required><p class="lfst-field-help" id="contact-email-help">We reply here<\/p>/);
  has(body, /<button (?=[^>]*type="submit")(?=[^>]*class="[^"]*\bbutton\b)[^>]*>Send request<\/button>/);
  has(body, /<p class="lfst-form-status" role="status" aria-live="polite"><\/p><\/form>/);
  assert.doesNotMatch(body, /bench@example\.test/);
});

test('with JavaScript: success message, event, mail content', async () => {
  const p = await visitor('contact/');
  await p.evaluate(() => document.addEventListener('lfst:form-success', (e) => { (window as any).got = (e as CustomEvent).detail; }));
  await p.fill('#name', 'Ada <b>"O\'Neil"</b> 100%ab');
  await p.fill('#contact-email', 'ada@example.test');
  await p.selectOption('#contact-topic', 'service');
  await p.fill('#contact-message', 'Line one\nEmail: fake@example.test');
  await p.click(`${FORM} button`);
  await p.locator('.lfst-form-status[data-state=success]').waitFor();
  assert.equal(await p.textContent('.lfst-form-status'), 'We got it.');
  assert.deepEqual(await p.evaluate(() => (window as any).got), { formId: 'contact' });
  assert.equal(await p.inputValue('#name'), '');
  assert.deepEqual(await p.context().cookies(), []);
  const [mail, ...rest] = mails();
  assert.equal(rest.length, 0);
  assert.equal(mail.to, 'bench@example.test');
  assert.equal(mail.subject, 'Repair Bcc: evil@example.test');
  assert.deepEqual(mail.headers, ['Reply-To: ada@example.test']);
  assert.ok(mail.message.startsWith('Name: Ada <b>"O\'Neil"</b> 100%ab\n\nEmail: ada@example.test\n\nTopic: A service\n\nMessage:\n  Line one\n  Email: fake@example.test\n\nsource: website'), mail.message);
  assert.match(mail.message, /Sent from http:\/\/127\.0\.0\.1:\d+\/contact\//);
  await p.context().close();
});

test('with JavaScript: field errors are linked, focused, cleared, and pass axe', async () => {
  const p = await visitor('contact/');
  await p.fill('#contact-email', 'nope');
  await p.fill('#contact-message', 'short');
  await p.click(`${FORM} button`);
  await p.locator('#name-error').waitFor();
  assert.equal(await p.evaluate(() => document.activeElement!.id), 'name');
  assert.equal(await p.getAttribute('#name', 'aria-invalid'), 'true');
  assert.equal(await p.getAttribute('#contact-email', 'aria-describedby'), 'contact-email-help contact-email-error');
  assert.match((await p.textContent('#contact-email-error'))!, /name@example\.com/);
  assert.equal(await p.textContent('#contact-message-error'), 'Enter at least 10 characters. You have entered 5.');
  await p.addScriptTag({ content: AXE });
  const bad = await p.evaluate(() => (window as any).axe.run('form.wp-block-liteforge-form').then((r: any) => r.violations.map((v: any) => v.id)));
  assert.deepEqual(bad, []);
  await p.fill('#name', 'Ada');
  await p.click(`${FORM} button`);
  await p.waitForFunction(() => !document.querySelector('#name-error') && document.activeElement!.id === 'contact-email');
  assert.equal(await p.getAttribute('#name', 'aria-invalid'), null);
  assert.equal(mails().length, 0);
  await p.context().close();
});

test('without JavaScript: errors keep the answers, then the message is sent', async () => {
  const p = await visitor('contact/', false);
  await p.locator(FORM).evaluate((f: HTMLFormElement) => { f.noValidate = true; });
  await p.fill('#name', 'Ada [ft_secret]');
  await p.fill('#contact-email', 'nope');
  await p.fill('#contact-message', 'Say "hi" [ft_secret] -- now');
  await p.click(`${FORM} button`);
  await p.waitForURL(/\/contact\/\?lfst_form=[0-9a-f]{32}#contact$/);
  assert.match((await p.textContent('.lfst-form-status'))!, /Correct the marked fields/);
  assert.equal(await p.getAttribute('#contact-email', 'aria-invalid'), 'true');
  assert.equal(await p.getAttribute('#contact-email', 'autofocus'), '');
  assert.equal(await p.inputValue('#name'), 'Ada [ft_secret]');
  assert.equal(await p.inputValue('#contact-message'), 'Say "hi" [ft_secret] -- now');
  assert.doesNotMatch(await p.content(), /SHORTCODE-RAN/);
  const resultUrl = p.url();
  await p.fill('#contact-email', 'ada@example.test');
  await p.click(`${FORM} button`);
  await p.locator('.lfst-form-status[data-state=success]').waitFor();
  assert.equal(await p.textContent('.lfst-form-status'), 'We got it.');
  assert.equal(mails().length, 1);
  // The stored outcome is deleted once shown, so what was typed is not readable again.
  assert.doesNotMatch(await (await fetch(resultUrl)).text(), /Correct the marked fields/);
  await p.context().close();
});

test('without JavaScript: a failed delivery says so', async () => {
  await option({ ft_mail_fails: '1' });
  const p = await visitor('contact/', false);
  await p.fill('#name', 'Ada'); await p.fill('#contact-email', GOOD.email); await p.fill('#contact-message', GOOD.message);
  await p.click(`${FORM} button`);
  await p.locator('.lfst-form-status[data-state=error]').waitFor();
  assert.equal(await p.textContent('.lfst-form-status'), 'Please call us.');
  await p.context().close();
  assert.equal((await api('/liteforge/v1/forms/status')).r.lastFailure.formId, 'contact');
  assert.equal((await api('/liteforge/v1/forms/test', { key: 'sales' })).ok, false);
  await option({ ft_mail_fails: '' });
});

test('delivery adapters', async () => {
  const token = tokenIn(await html('contact/'));
  for (const [mode, status] of [['bad', 502], ['odd', 502], ['ok', 200]] as const) {
    await option({ ft_adapter: mode });
    const r = await send(token, { ...GOOD, name: mode });
    assert.equal(r.status, status, mode);
    assert.doesNotMatch(JSON.stringify(r.body), /secret adapter detail/);
  }
  await option({ ft_adapter: '' });
  assert.equal(mails().length, 0);
});

test('tampering: select options, hidden values, unknown fields, wrong shapes, header injection', async () => {
  const token = tokenIn(await html('contact/'));
  const bad = await send(token, { ...GOOD, topic: 'free-bike' });
  assert.deepEqual([bad.status, Object.keys(bad.body.errors)], [422, ['topic']]);
  for (const email of ['a@example.test\r\nBcc: b@example.test', 'a@example.test, b@example.test', '"x\n"@example.test']) assert.ok((await send(token, { ...GOOD, email })).body.errors.email, email);
  assert.deepEqual(Object.keys((await send(token, { 'name[]': 'x', email: '', message: '' })).body.errors), ['name', 'email', 'message']);
  assert.ok((await send(token, { ...GOOD, message: undefined as never })).body.errors.message);
  assert.equal(mails().length, 0);
  const ok = await send(token, { ...GOOD, name: 'Ada\r\nBcc: b@example.test', source: 'forged', extra: 'unknown-value', recipient: 'evil@example.test' });
  assert.equal(ok.status, 200);
  const [mail] = mails();
  assert.equal(mail.to, 'bench@example.test');
  assert.match(mail.message, /^Name: Ada Bcc: b@example\.test$/m);
  assert.match(mail.message, /source: website/);
  assert.doesNotMatch(JSON.stringify([mail.message, mail.headers]), /forged|unknown-value|evil@example\.test/);
  assert.deepEqual(mail.headers, ['Reply-To: ada@example.test']);
});

test('every field type is checked on the server', async () => {
  const body = await html('types/');
  has(body, /<fieldset><legend>Radio<\/legend><div class="lfst-option"><input type="radio" id="types-radio-1" value="1" name="radio">/);
  has(body, /name="group\[\]"/);
  const token = tokenIn(body);
  const wrong = await send(token, { tel: 'call me', url: 'javascript:alert(1)', num: '3', date: '2027-02-30', time: '17:01', radio: '3', agree: 'no', 'group[]': ['1', '9'], code: 'ab12' });
  assert.deepEqual(Object.keys(wrong.body.errors).sort(), ['agree', 'code', 'date', 'group', 'num', 'radio', 'tel', 'time', 'url']);
  assert.ok((await send(token, { agree: 'yes', num: '12', date: '2026-12-31' })).body.errors.num);
  const right = await send(token, { tel: '+44 (0)1632 960144 ext 3', url: 'https://example.com/a?b=1', num: '4', date: '2027-02-28', time: '17:00:00', radio: '2', agree: 'yes', 'group[]': ['1', '2'], code: 'AB12', 'field-action': 'kept', 'user_first_name': 'Ada' });
  assert.equal(right.status, 200, JSON.stringify(right.body));
  const [mail] = mails();
  assert.equal(mail.to, 'sales@example.test');
  for (const line of ['Radio: Two', 'Agree to terms: Yes', 'Group: One, Two', 'Action: kept', 'First: Ada']) assert.ok(mail.message.includes(line), line);
});

test('spam controls: honeypot, speed, links, origin, provider, token, replay, throttle', async () => {
  const cached = await html('contact/');
  const token = tokenIn(cached);
  const code = async (t: string, extra: Record<string, string> = {}, headers = {}) => (await send(t, { ...GOOD, ...extra }, headers)).body.code;
  assert.equal(await code(token, { lfst_website: 'x' }), 'lfst_spam');
  assert.equal(await code(token, { message: 'http://a.test http://b.test www.c.test https://d.test' }), 'lfst_links');
  assert.equal(await code(token, {}, { Origin: 'https://evil.test' }), 'lfst_origin');
  assert.equal(await code(token, {}, { Origin: site.url }), 'sent');
  assert.equal(await code(token, { name: 'spammer' }), 'lfst_spam');
  assert.equal(await code(`${token}x`), 'lfst_token');
  const [payload, mac] = token.split('.');
  const forged = Buffer.from(JSON.stringify({ ...JSON.parse(Buffer.from(payload!, 'base64url').toString()), f: 'stored' })).toString('base64url');
  assert.equal(await code(`${forged}.${mac}`), 'lfst_token');

  // One cached page serves many visitors, so its token works again, but not for the same message.
  assert.equal(await code(token), 'lfst_token_used');
  assert.equal(await code(token, { name: 'Grace' }), 'sent');
  // A token fetched by the script is single use, also under parallel requests.
  const single = await live(token);
  const race = await Promise.all([1, 2, 3, 4].map((n) => code(single, { name: `Racer ${n}` })));
  assert.deepEqual(race.sort(), ['lfst_token_used', 'lfst_token_used', 'lfst_token_used', 'sent']);

  // Signed here with the site's own keys, to get tokens of any age.
  const config = fs.readFileSync(path.join(site.root, 'wp-config.php'), 'utf8');
  const salt = ['NONCE_KEY', 'NONCE_SALT'].map((n) => new RegExp(`'${n}', '([^']+)'`).exec(config)![1]).join('');
  const old = (age: number, isLive: boolean) => {
    const data = { ...JSON.parse(Buffer.from(payload!, 'base64url').toString()), l: Number(isLive), n: String(age) };
    const p = Buffer.from(JSON.stringify({ ...data, i: data.i - age })).toString('base64url');
    return `${p}.${createHmac('sha256', salt).update(`lfst_form|${p}`).digest('base64url')}`;
  };
  assert.equal(await code(old(3 * 86400, false), { name: 'Cached' }), 'sent');
  const stale = old(40 * 86400, false);
  assert.equal(await code(stale), 'lfst_token');
  assert.equal(await code(await live(stale), { name: 'Refreshed' }), 'sent');
  assert.equal(await code(old(2 * 86400, true)), 'lfst_token');

  await settings({ minSeconds: 3 });
  assert.equal(await code(tokenIn(await html('contact/'))), 'lfst_too_fast');
  await settings({ minSeconds: 0, throttleMax: 2, throttleMinutes: 1439 });
  const burst = await Promise.all([1, 2, 3, 4, 5].map((n) => code(token, { name: `Burst ${n}` })));
  assert.deepEqual(burst.sort(), ['lfst_throttled', 'lfst_throttled', 'lfst_throttled', 'sent', 'sent']);
  assert.doesNotMatch(await php(`global $wpdb; echo wp_json_encode($wpdb->get_results("SELECT option_name, option_value FROM $wpdb->options WHERE option_name LIKE '%lfst_form%'"));`), /127\.0\.0\.1/);
  await settings(DEFAULTS);
});

test('prefill needs the opt-in, escapes, and cannot run a shortcode', async () => {
  const body = await html(`contact/?name=Mallory&topic=service&message=${encodeURIComponent('</textarea><script>x</script>[ft_secret]')}`).catch(() => '');
  const direct = body.includes('contact-form') ? body : await html(`contact/?topic=service&message=${encodeURIComponent('</textarea><script>x</script>[ft_secret]')}`);
  has(direct, /<option value="service" selected>/);
  has(direct, /&lt;\/textarea&gt;&lt;script&gt;x&lt;\/script&gt;&#0?91;ft_secret/);
  assert.doesNotMatch(direct, /SHORTCODE-RAN|value="Mallory"/);
  assert.doesNotMatch(await html('contact/?lfst_name=Mallory'), /Mallory/);
});

test('redirects stay on this site', async () => {
  for (const [slug, , expected] of REDIRECTS) {
    const r = await send(tokenIn(await html(`${slug}/`)), { q: 'x' });
    assert.equal(r.body.code, 'sent');
    assert.match(r.body.redirect, expected);
    assert.doesNotMatch(r.body.redirect, /evil\.test/);
  }
});

test('a form stops working when its page is unpublished', async () => {
  const token = tokenIn(await html('gone/'));
  assert.ok((await api(`/wp/v2/pages/${ids.gone}`, { status: 'draft' })).ok);
  assert.equal((await send(token, { q: 'x' })).body.code, 'lfst_form_missing');
  // Someone allowed to preview the draft can still try the form.
  const preview = await (await admin.request.get(`${site.url}/?page_id=${ids.gone}&preview=true`)).text();
  assert.equal((await send(tokenIn(preview), { q: 'x' })).body.code, 'sent');
});

test('forms in template parts and synced patterns are found on the server', async () => {
  const [theme] = (await api('/wp/v2/themes?status=active')).r;
  const part = `/wp/v2/template-parts/${theme.stylesheet}//footer`;
  assert.ok((await api(part, { content: form({ formId: 'footer-form' }, field({ name: 'q', label: 'Q', required: true })) })).ok);
  const body = await html('synced/');
  const tokens = [...body.matchAll(/name="lfst_token" value="([^"]+)"/g)].map((m) => m[1]!);
  assert.equal(tokens.length, 2);
  for (const t of tokens) {
    assert.deepEqual(Object.keys((await send(t, {})).body.errors), ['q']);
    assert.equal((await send(t, { q: 'x' })).body.code, 'sent');
  }
  assert.match(mails()[0].message, /Sent from .*\/synced\//);
  await api(`${part}?force=true`, undefined, 'DELETE');
});

test('uploads and stored messages: content checks, private files, CSV, permissions, privacy tools, retention', async () => {
  const token = tokenIn(await html('stored/'));
  const pdf = new Blob(['%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n'], { type: 'application/pdf' });
  const file = (b: Blob, name: string) => new File([b], name) as Blob;
  for (const [b, name] of [[new Blob(['<?php echo 1;']), 'x.pdf'], [pdf, 'x.php'], [pdf, 'x.png'], [new Blob([]), 'e.pdf'], [new Blob(['hello']), 'a.txt']] as const) assert.ok((await send(token, { name: 'x', cv: file(b, name) })).body.errors?.cv, name);
  await settings({ uploadMaxMb: 1 });
  assert.match((await send(token, { cv: file(new Blob([await pdf.text(), 'x'.repeat(1.1e6)]), 'big.pdf') })).body.errors.cv, /smaller than 1 MB/);

  const ok = await send(token, { name: '=HYPERLINK("http://evil.test")', email: 'Eve@example.test', 'days[]': ['mon', 'tue'], cv: file(pdf, '../../my cv.pdf') });
  assert.equal(ok.status, 200, JSON.stringify(ok.body));
  assert.deepEqual(JSON.parse((await api('/wp/v2/settings')).r.ft_attachments), { 'my-cv.pdf': pdf.size });
  assert.equal((await send(token, { name: 'Second <img src=x onerror=alert(1)>', email: 'other@example.test' })).status, 200);

  const uploads = path.join(site.root, 'wp-content/uploads');
  const dir = fs.readdirSync(uploads).find((n) => n.startsWith('lfst-private-'))!;
  const stored = fs.readdirSync(path.join(uploads, dir)).filter((n) => n.endsWith('.bin'));
  assert.equal(stored.length, 1);
  assert.match(stored[0]!, /^[0-9a-f]{32}\.bin$/);
  assert.ok(fs.existsSync(path.join(uploads, dir, '.htaccess')));

  const list = (await api('/liteforge/v1/forms/entries')).r;
  assert.equal(list.entries.length, 2);
  const row = list.entries[1].data.find((d: any) => d.name === 'cv');
  assert.equal(row.file, undefined);
  const { exportUrl } = (await api('/liteforge/v1/forms/status')).r;
  const got = await admin.request.get(row.url);
  assert.equal(got.headers()['content-disposition'], 'attachment; filename="my-cv.pdf"');
  assert.equal((await got.body()).length, pdf.size);
  const csv = await (await admin.request.get(exportUrl)).text();
  assert.ok(csv.includes(`"'=HYPERLINK(""http://evil.test"")"`), csv);
  assert.match(csv, /"Monday, Tuesday"/);

  await screen.reload();
  await screen.getByText('Second <img src=x onerror=alert(1)>').waitFor();

  // Everyone else is refused, with or without the administrator's link.
  const editor = await browser.newContext();
  // Posted directly: the login page moves focus on a timer, which can redirect typing into the wrong field.
  await editor.request.get(`${site.url}/wp-login.php`);
  await editor.request.post(`${site.url}/wp-login.php`, { form: { log: 'ed', pwd: 'ed-pass', testcookie: '1' } });
  const ep = await editor.newPage();
  for (const url of [exportUrl, row.url]) {
    assert.equal((await editor.request.get(url)).status(), 403);
    assert.doesNotMatch(await (await fetch(url)).text(), /HYPERLINK|%PDF/);
  }
  assert.equal((await admin.request.get(exportUrl.replace(/_wpnonce=\w+/, '_wpnonce=bad'))).status(), 403);
  await ep.goto(`${site.url}/wp-admin/post-new.php`, { waitUntil: 'domcontentloaded' });
  await ep.waitForFunction(() => (window as any).wp?.apiFetch);
  const as = (p: string, method = 'GET', data?: unknown) => ep.evaluate(([u, m, d]) => (window as any).wp.apiFetch({ path: u, method: m, data: d }).then((r: unknown) => ({ status: 200, r }), (e: any) => ({ status: e.data?.status, r: e })), [p, method, data] as const) as Promise<{ status: number; r: any }>;
  for (const [p, m, d] of [['entries'], ['status'], ['test', 'POST', { key: 'default' }], [`entries/${list.entries[0].id}`, 'DELETE']] as [string, string?, unknown?][]) {
    assert.equal((await as(`/liteforge/v1/forms/${p}`, m, d)).status, 403, p);
    assert.equal((await fetch(`${site.url}/wp-json/liteforge/v1/forms/${p}`, { method: m ?? 'GET', headers: { 'Content-Type': 'application/json' }, body: d ? JSON.stringify(d) : undefined })).status, 401, p);
  }
  assert.deepEqual((await as('/liteforge/v1/forms/recipients')).r, [{ key: 'default', label: 'Bench' }, { key: 'sales', label: 'Sales' }]);
  assert.equal((await as('/wp/v2/lfst_form', 'POST', { title: 'x', status: 'publish' })).status, 403);
  assert.equal((await editor.request.get(`${site.url}/wp-admin/edit.php?post_type=lfst_form`)).status(), 403);
  await editor.close();

  assert.equal(await php(`$f = apply_filters('wp_privacy_personal_data_exporters', array())['lfst-forms']['callback']; $r = $f('eve@example.test', 1); echo count($r['data']), '|', (int) $r['done'], '|', $r['data'][0]['data'][1]['value'], '|', count($f('example.test', 1)['data']);`), '1|1|=HYPERLINK(&quot;http://evil.test&quot;)|0');
  assert.equal(await php(`$f = apply_filters('wp_privacy_personal_data_erasers', array())['lfst-forms']['callback']; $r = $f('eve@example.test', 1); echo (int) $r['items_removed'], (int) $r['done'], (int) $f('eve@example.test', 1)['items_removed'], count(Entries::find('', 9, 0));`), '1101');
  assert.equal(fs.readdirSync(path.join(uploads, dir)).filter((n) => n.endsWith('.bin')).length, 0);

  // Retention also runs while the module is switched off.
  await php(`global $wpdb; Entries::add('stored', 0, array()); $wpdb->query("UPDATE {$wpdb->prefix}lfst_form_entries SET created_gmt = '2020-01-01 00:00:00' ORDER BY id LIMIT 1"); set_transient('lfst_ft', 1, 1); update_option('lfst_enabled_modules', array());`);
  assert.match(await wpOk(site, ['cron', 'event', 'list', '--fields=hook,recurrence', '--format=csv']), /lfst_forms_cleanup/);
  await wpOk(site, ['cron', 'event', 'run', 'lfst_forms_cleanup']);
  assert.equal(await php(`delete_option('lfst_enabled_modules'); echo count(Entries::find('', 9, 0));`), '1');
});

test('a failed delivery keeps the stored message and marks it', async () => {
  await option({ ft_mail_fails: '1' });
  assert.equal((await send(tokenIn(await html('stored/')), { name: 'Unlucky' })).status, 502);
  await option({ ft_mail_fails: '' });
  const [first] = (await api('/liteforge/v1/forms/entries?form=stored')).r.entries;
  assert.deepEqual([first.data[0].value, first.delivered], ['Unlucky', false]);
  assert.ok((await api(`/liteforge/v1/forms/entries/${first.id}`, undefined, 'DELETE')).ok);
});

test('saved forms: shortcode, block, privacy, unpublished and unknown ids', async () => {
  const id = ids['contact-us'];

  const body = await html('embedded/');
  assert.equal(body.match(/<form [^>]*wp-block-liteforge-form/g)?.length, 2);
  for (const n of ['', '-2']) has(body, new RegExp(`<label for="form-saved-email${n}">Email</label><input type="email" id="form-saved-email${n}"`));
  const p = await visitor('embedded/');
  await p.locator(FORM).first().locator('button').click();
  await p.locator('.lfst-field-error').waitFor();
  await p.locator(FORM).first().locator('[type=email]').fill('ada@example.test');
  await p.locator(FORM).first().locator('button').click();
  await p.locator('.lfst-form-status[data-state=success]').waitFor();
  assert.match(mails()[0].message, /Email: ada@example\.test[\s\S]*Sent from .*\/embedded\//);
  await p.context().close();
  assert.equal((await send(tokenIn(await html('embedded/')), { email: 'grace@example.test' })).status, 200);

  assert.doesNotMatch(await html('missing/'), /lfst-form|<form [^>]*liteforge/);
  const seen = await (await admin.request.get(`${site.url}/missing/`)).text();
  assert.equal(seen.match(/class="lfst-form-missing"/g)?.length, 3);
  has(seen, /No published form matches/);

  assert.equal((await fetch(`${site.url}/wp-json/wp/v2/lfst_form/${id}`)).status, 401);
  assert.deepEqual(await (await fetch(`${site.url}/wp-json/wp/v2/lfst_form`)).json(), []);
  assert.equal((await fetch(`${site.url}/?post_type=lfst_form&p=${id}`)).status, 404);

  const l = await admin.newPage();
  await l.goto(`${site.url}/wp-admin/edit.php?post_type=lfst_form`);
  assert.equal(await l.inputValue(`#post-${id} td.lfst_shortcode input`), '[liteforge_form id="contact-us"]');
  await l.click(`#post-${id} [data-lfst-copy]`);
  await l.getByRole('button', { name: 'Copied' }).waitFor();
  assert.equal(await l.locator('#adminmenu li.wp-has-current-submenu .wp-submenu a.current').textContent(), 'Forms');
  assert.match((await l.getAttribute('#adminmenu .toplevel_page_liteforge-site-tools > a', 'href'))!, /page=liteforge-site-tools/);
  await l.close();
});

/** Block names whose saved markup does not validate, at any depth. */
const invalid = (p: Page) => p.evaluate(() => { const bad: string[] = []; const walk = (l: any[]) => l.forEach((b) => { if (!b.isValid) bad.push(b.name); walk(b.innerBlocks); }); walk((window as any).wp.data.select('core/block-editor').getBlocks()); return bad; });
const forms = (p: Page) => p.evaluate(() => (window as any).wp.data.select('core/block-editor').getBlocks().filter((b: any) => b.name === 'liteforge/form').map((b: any) => ({ clientId: b.clientId, id: b.attributes.formId, fields: b.innerBlocks.map((f: any) => f.attributes.label ?? f.attributes.text) })));
const savePost = (p: Page) => p.evaluate(async () => { const { dispatch, select } = (window as any).wp.data; await dispatch('core/editor').savePost(); return { id: select('core/editor').getCurrentPostId(), failed: select('core/editor').didPostSaveRequestFail() }; });

/** Closes the editor's welcome dialog, which takes focus back when it goes. New pages also get a pattern dialog, so use a post. */
async function settled(p: Page): Promise<Page> {
  await p.waitForTimeout(1000);
  for (let i = 0; i < 5 && await p.locator('.components-modal__screen-overlay').count(); i++) { await p.locator('.components-modal__frame').last().press('Escape'); await p.waitForTimeout(500); }
  assert.equal(await p.locator('.components-modal__screen-overlay').count(), 0);
  return p;
}

test('editor: insert, edit in the canvas, duplicate, save and reopen', async () => {
  const p = await settled(await openEditor(admin, site, 'post-new.php'));
  const errors: string[] = [];
  p.on('pageerror', (e) => errors.push(e.message));
  await p.evaluate(() => { const w = (window as any).wp; w.data.dispatch('core/editor').editPost({ title: 'Edited' }); w.data.dispatch('core/block-editor').insertBlocks(w.blocks.createBlock('liteforge/form')); });
  const canvas = p.frameLocator('iframe[name="editor-canvas"]');
  // Inserting a block moves focus into it. Wait for that, so typing does not race it.
  await p.waitForFunction(() => /^form-[a-z0-9]{8}$/.test((window as any).wp.data.select('core/block-editor').getBlocks()[0]?.attributes.formId ?? ''));
  const label = canvas.locator('form.wp-block-liteforge-form .wp-block-liteforge-form-field > label').first();
  await label.click();
  await p.keyboard.press('End');
  await p.keyboard.type(' in full');
  const button = canvas.locator('form button[type=submit] [contenteditable]');
  await button.click();
  assert.ok(await button.evaluate((el) => el === el.ownerDocument.activeElement), 'clicking the button text focuses it');
  await p.keyboard.type('Send it now');
  const [first] = await forms(p);
  assert.deepEqual(first!.fields, ['Name in full', 'Email', 'Message', 'Send it now']);
  await p.evaluate((id) => (window as any).wp.data.dispatch('core/block-editor').duplicateBlocks([id]), first!.clientId);
  await p.waitForFunction(() => { const ids = (window as any).wp.data.select('core/block-editor').getBlocks().map((b: any) => b.attributes.formId); return ids.length === 2 && ids[0] !== ids[1]; });
  const both = await forms(p);
  assert.equal(both[0]!.id, first!.id);
  // A copied field gets its own name, so neither answer is lost.
  const names = await p.evaluate(async () => { const { select, dispatch } = (window as any).wp.data; const be = select('core/block-editor'); const f = be.getBlocks()[1].innerBlocks[0]; await dispatch('core/block-editor').duplicateBlocks([f.clientId]); await new Promise((r) => setTimeout(r, 500)); return be.getBlocks()[1].innerBlocks.map((b: any) => b.attributes.name); });
  assert.deepEqual(names.slice(0, 2), ['name', 'name-2']);
  await p.evaluate(() => (window as any).wp.data.dispatch('core/editor').editPost({ status: 'publish' }));
  const post = await savePost(p);
  assert.equal(post.failed, false);
  const again = await openEditor(admin, site, `post.php?post=${post.id}&action=edit`);
  await again.waitForFunction(() => (window as any).wp.data.select('core/block-editor').getBlocks().length === 2);
  assert.deepEqual(await invalid(again), []);
  assert.deepEqual((await forms(again)).map((f: any) => f.id), both.map((f: any) => f.id));
  await again.frameLocator('iframe[name="editor-canvas"]').locator('form').first().waitFor();
  assert.equal(await again.evaluate(() => (window as any).wp.data.select('core/editor').isEditedPostDirty()), false);
  assert.deepEqual(errors, []);
  const live1 = await html(`?p=${post.id}`);
  has(live1, />Name in full<\/label>/);
  await p.close(); await again.close();
});

test('editor: a new saved form starts from the template and offers only form, text and layout blocks', async () => {
  const p = await openEditor(admin, site, 'post-new.php?post_type=lfst_form');
  await p.waitForFunction(() => (window as any).wp.data.select('core/block-editor').getBlocks()[0]?.innerBlocks.length === 4);
  const state = await p.evaluate(() => {
    const s = (window as any).wp.data.select('core/block-editor'); const root = s.getBlocks()[0].clientId;
    return { fields: s.getInserterItems(root).map((i: any) => i.name), rootOpen: s.canInsertBlockType('core/paragraph', ''), canMove: s.canMoveBlock(s.getBlocks()[0].innerBlocks[0].clientId) };
  });
  assert.ok(state.fields.includes('liteforge/form-field') && state.fields.includes('core/columns'));
  assert.deepEqual(state.fields.filter((n: string) => !/^(liteforge\/form(-field|-submit)?|core\/(paragraph|heading|list|group|columns|separator|spacer))$/.test(n)), []);
  assert.deepEqual([state.rootOpen, state.canMove], [false, true]);
  await p.evaluate(() => (window as any).wp.data.dispatch('core/editor').editPost({ title: 'Quick contact', status: 'publish' }));
  assert.equal((await savePost(p)).failed, false);
  await p.close();
  has(await html('quick/'), /<label for="form-[a-z0-9]{8}-message">Message<\/label>/);

  const e = await openEditor(admin, site, 'post-new.php?post_type=page');
  await e.evaluate(() => { const w = (window as any).wp; w.data.dispatch('core/block-editor').insertBlocks(w.blocks.createBlock('liteforge/form-embed')); });
  const canvas = e.frameLocator('iframe[name="editor-canvas"]');
  await canvas.getByLabel('Form', { exact: true }).selectOption({ label: 'Quick contact' });
  await canvas.locator('[inert] form textarea').waitFor();
  await e.close();
});

// Two kinds of noise come from the environment: blocked update checks, and an extension PHP 8.1 has built in.
test('no PHP notices were logged', () => assert.deepEqual(debugIssues(site).filter((l) => !/wp_(update_plugins|update_themes|version_check)\(\)|Unable to load dynamic library/.test(l)), []));
