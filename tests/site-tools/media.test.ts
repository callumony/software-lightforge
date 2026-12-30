import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { after, before, test } from 'node:test';
import type { Browser, BrowserContext, Page } from 'playwright';
import sharp, { type Sharp } from 'sharp';
import { REPO_ROOT } from '../../src/paths.ts';
import { adminContext, launchBrowser, openEditor } from '../../src/verify/browser.ts';
import { createSite, debugIssues, destroySite, wpOk, type SiteState } from '../../src/verify/env.ts';

const PARTS = ['liteforge-site-tools.php', 'includes', 'modules/media', 'build/admin', 'build/media-admin', 'build/media-library', 'build/media-tools'];
const NS = `Liteforge\\SiteTools\\MediaLibrary`;
let site: SiteState;
let browser: Browser;
let admin: BrowserContext;
let nonce: string;

const uploads = () => path.join(site.root, 'wp-content/uploads');
const inUploads = (file: string) => path.join(uploads(), file);
const exists = (file: string) => fs.existsSync(inUploads(file));
const muPlugin = (name: string, code: string) => fs.writeFileSync(path.join(site.root, 'wp-content/mu-plugins', `${name}.php`), `<?php\n${code}`);

let evals = 0;
async function php(code: string): Promise<string> {
  const file = path.join(site.dir, `eval-${evals++}.php`);
  fs.writeFileSync(file, `<?php wp_set_current_user( 1 ); ${code}`);
  return wpOk(site, ['eval-file', file]);
}
const json = async (code: string) => JSON.parse(await php(`echo wp_json_encode( ${code} );`));
const settings = (values: object) => php(`$r = Liteforge\\SiteTools\\Settings::update( Liteforge\\SiteTools\\Plugin::module( 'media' ), json_decode( '${JSON.stringify(values)}', true ) ); echo is_wp_error( $r ) ? 'ERROR ' . $r->get_error_message() : 'ok';`);

/** Smooth shapes with a little noise, which compress like a photo. */
async function photo(width: number, height: number, { noise = 4, seed = 1 } = {}): Promise<Sharp> {
  let state = seed;
  const random = () => (state = (state * 1103515245 + 12345) & 0x7fffffff) / 0x7fffffff;
  const pixels = Buffer.alloc(width * height * 3);
  for (let y = 0; y < height; y++) for (let x = 0; x < width; x++) {
    const i = (y * width + x) * 3;
    const v = 60 * Math.sin((x / width) * 9 + seed) + 50 * Math.cos((y / height) * 7) + ((x - width / 3) ** 2 + (y - height / 3) ** 2 < (height / 5) ** 2 ? 50 : 0);
    const n = (random() - 0.5) * noise * 2;
    [130 + v + n, 110 + v * 0.7 + n, 150 - v * 0.8 + n].forEach((c, k) => { pixels[i + k] = Math.max(0, Math.min(255, c)); });
  }
  return sharp(pixels, { raw: { width, height, channels: 3 } });
}
const jpeg = async (width: number, height: number, seed = 1) => (await photo(width, height, { seed })).jpeg({ quality: 92 }).toBuffer();
const LOGO = Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" width="900" height="600"><rect x="100" y="100" width="500" height="300" rx="40" fill="#d22"/><rect x="650" y="100" width="150" height="300" fill="#04c" fill-opacity=".5"/><text x="120" y="540" font-size="90" fill="#04c">Clear text</text></svg>');

const MIME: Record<string, string> = { jpg: 'image/jpeg', png: 'image/png', gif: 'image/gif', webp: 'image/webp', pdf: 'application/pdf', txt: 'text/plain' };
const asFile = (name: string, buffer: Buffer) => ({ name, mimeType: MIME[name.split('.').pop()!], buffer });
interface Reply { status: number; r: any }
async function api(route: string, data?: object | null, method?: string, ctx = admin, token = nonce): Promise<Reply> {
  const res = await ctx.request.fetch(`${site.url}/wp-json${route}`, { method: method ?? (data ? 'POST' : 'GET'), headers: { 'X-WP-Nonce': token }, data: data ?? undefined, timeout: 120000 });
  return { status: res.status(), r: await res.json() };
}
async function upload(name: string, buffer: Buffer, fields: Record<string, string> = {}, ctx = admin, token = nonce): Promise<Reply> {
  const res = await ctx.request.post(`${site.url}/wp-json/wp/v2/media`, { headers: { 'X-WP-Nonce': token }, multipart: { file: asFile(name, buffer), ...fields }, timeout: 120000 });
  return { status: res.status(), r: await res.json() };
}
const media = (route: string, data?: object | null, method?: string) => api(`/liteforge/v1/media${route}`, data, method);
const relative = (url: string) => decodeURIComponent(url.split('/wp-content/uploads/')[1].split('?')[0]);
const record = (id: number) => json(`get_post_meta( ${id}, '_lfst_media', true )`);
const meta = (id: number) => json(`wp_get_attachment_metadata( ${id}, true )`);
const filesOf = (dir: string, stem: string) => fs.readdirSync(inUploads(dir)).filter((f) => f.startsWith(stem)).sort();
const status = async (url: string) => (await fetch(url)).status;
async function pixel(input: string | Buffer, x: number, y: number): Promise<number[]> {
  const { data, info } = await sharp(input).ensureAlpha().raw().toBuffer({ resolveWithObject: true });
  const i = (y * info.width + x) * 4;
  return [...data.subarray(i, i + 4)];
}
const near = (a: number[], b: number[], tolerance = 14) => a.every((v, i) => Math.abs(v - b[i]) <= tolerance);
async function nonceOf(ctx: BrowserContext): Promise<string> {
  return (await ctx.request.get(`${site.url}/wp-admin/admin-ajax.php?action=rest-nonce`)).text();
}
async function login(user: string, pass: string): Promise<[BrowserContext, string]> {
  const ctx = await adminContext(browser, { ...site, adminUser: user, adminPass: pass });
  return [ctx, await nonceOf(ctx)];
}
async function finishJob(): Promise<any> {
  for (let i = 0; i < 60; i++) {
    const { status: code, r } = await media('/job/step', null, 'POST');
    assert.equal(code, 200, JSON.stringify(r));
    if (r.job.state !== 'running') return r.job;
  }
  throw new Error('The job never finished');
}
const errors: string[] = [];
async function open(url: string, ctx = admin): Promise<Page> {
  const page = await ctx.newPage();
  page.on('pageerror', (e) => errors.push(`${url}: ${e.message}`));
  await page.goto(`${site.url}/wp-admin/${url}`);
  return page;
}

before(async () => {
  site = await createSite({ id: 't-media', kadence: false });
  for (const part of PARTS) fs.cpSync(path.join(REPO_ROOT, 'wp/site-tools', part), path.join(site.root, 'wp-content/plugins/liteforge-site-tools', part), { recursive: true });
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  await php(`foreach ( array( 'author', 'editor', 'subscriber' ) as $role ) { wp_insert_user( array( 'user_login' => $role, 'user_pass' => $role . '-pass', 'user_email' => $role . '@example.test', 'role' => $role ) ); }`);
  browser = await launchBrowser();
  // The first admin page compiles WordPress and can outlast the navigation timeout on a busy machine.
  admin = await adminContext(browser, site).catch(() => adminContext(browser, site));
  nonce = await nonceOf(admin);
});
after(async () => {
  await browser?.close();
  await destroySite('t-media');
});

test('a new photo becomes WebP in every size, upright, without private data and with a default alt text', async () => {
  const source = await (await photo(1500, 1000)).jpeg({ quality: 92 }).withMetadata({ orientation: 6 }).withExifMerge({ IFD0: { Make: 'SecretCam' }, IFD3: { GPSLatitudeRef: 'N', GPSLatitude: '52/1 5/1 0/1' } }).toBuffer();
  assert.ok(source.includes('SecretCam'));
  const { status: code, r } = await upload('harbour_at-dawn-scaled.jpg', source);
  assert.equal(code, 201);
  assert.equal(r.mime_type, 'image/webp');
  assert.equal(r.alt_text, 'Harbour at dawn');
  assert.deepEqual([r.media_details.width, r.media_details.height], [1000, 1500]);
  const sizes: any[] = Object.values(r.media_details.sizes);
  assert.ok(sizes.length >= 4);
  for (const size of sizes) {
    const file = inUploads(relative(size.source_url));
    const info = await sharp(file).metadata();
    assert.deepEqual([info.format, info.width, info.height], ['webp', size.width, size.height], file);
    assert.ok(size.width <= 1000 && size.height <= 1500, 'never enlarged');
    assert.ok(!fs.readFileSync(file).includes('SecretCam') && !info.exif, 'no camera data');
  }
  // The circle at the upper left of the picture is at the upper right after turning it.
  const upright = await sharp(source).rotate().toBuffer();
  const main = inUploads(relative(r.source_url));
  for (const [x, y] of [[660, 500], [100, 100], [500, 1300]]) assert.ok(near(await pixel(main, x, y), await pixel(upright, x, y), 20), `${x},${y}`);
  const dir = path.dirname(relative(r.source_url));
  // WordPress adds a number to names that look like one of its own sizes.
  assert.deepEqual(filesOf(dir, 'harbour').filter((f) => f.endsWith('.jpg')), ['harbour_at-dawn-scaled-1.jpg'], 'only the original stays');
  const done = await record(r.id);
  assert.equal(done.status, 'optimized');
  assert.equal(done.after, filesOf(dir, 'harbour').filter((f) => f.endsWith('.webp')).reduce((n, f) => n + fs.statSync(path.join(inUploads(dir), f)).size, 0), 'totals come from the files');
  assert.ok(done.after < done.before);
  const html = await php(`echo wp_get_attachment_image( ${r.id}, 'large' );`);
  assert.match(html, /srcset="[^"]+\.webp 683w, [^"]+\.webp/);
  assert.ok(!html.includes('.jpg'));
});

test('transparency, indexed colours and wide-gamut colour profiles survive', async () => {
  for (const [name, png] of [['clear.png', await sharp(LOGO).png().toBuffer()], ['indexed.png', await sharp(LOGO).png({ palette: true, colours: 32 }).toBuffer()]] as const) {
    const { r } = await upload(name, png);
    assert.equal(r.mime_type, 'image/webp', name);
    const file = inUploads(relative(r.source_url));
    assert.equal((await pixel(file, 20, 20))[3], 0, `${name} transparent`);
    assert.ok(near(await pixel(file, 300, 200), [221, 34, 34, 255]), `${name} solid`);
    assert.ok(Math.abs((await pixel(file, 700, 200))[3] - 128) < 8, `${name} half transparent`);
  }
  const p3 = await (await photo(1000, 700)).withIccProfile('p3').jpeg({ quality: 92 }).toBuffer();
  const { r } = await upload('wide.jpg', p3);
  assert.equal(r.mime_type, 'image/webp');
  for (const size of ['full', 'medium']) {
    const info = await sharp(inUploads(relative(r.media_details.sizes[size].source_url))).metadata();
    assert.ok(info.icc?.equals((await sharp(p3).metadata()).icc!), `${size} keeps its profile`);
  }
});

test('animated, print-colour, already small and damaged files are left alone', async () => {
  const frame = (background: string) => sharp({ create: { width: 200, height: 120, channels: 3, background } }).png().toBuffer();
  const gif = await sharp([await frame('red'), await frame('blue')], { join: { animated: true } } as any).gif({ delay: [200, 200] }).toBuffer();
  let { r } = await upload('moving.gif', gif);
  assert.equal(r.mime_type, 'image/gif');
  assert.ok(fs.readFileSync(inUploads(relative(r.source_url))).equals(gif));

  // An animated PNG is a PNG with an acTL chunk before the picture.
  const png = await sharp(LOGO).png().toBuffer();
  const chunk = Buffer.from('000000086163544c0000000100000000b92d8e9a', 'hex');
  ({ r } = await upload('moving.png', Buffer.concat([png.subarray(0, 33), chunk, png.subarray(33)])));
  assert.equal(r.mime_type, 'image/png');
  assert.equal((await record(r.id)).reason, 'animated');

  ({ r } = await upload('print.jpg', await (await photo(800, 600)).toColourspace('cmyk').jpeg().toBuffer()));
  assert.equal(r.mime_type, 'image/jpeg');
  assert.equal((await record(r.id)).reason, 'cmyk');

  const small = await (await photo(140, 100, { noise: 90 })).jpeg({ quality: 5 }).toBuffer();
  ({ r } = await upload('already-small.jpg', small));
  assert.equal(r.mime_type, 'image/jpeg');
  assert.deepEqual([(await record(r.id)).status, (await record(r.id)).reason], ['kept', 'smaller']);
  assert.ok(fs.readFileSync(inUploads(relative(r.source_url))).equals(small));
  assert.deepEqual(filesOf(path.dirname(relative(r.source_url)), 'already-small'), ['already-small.jpg']);

  const cut = await upload('cut.jpg', (await jpeg(800, 600)).subarray(0, 900));
  assert.equal(cut.status, 201);
  assert.ok(exists(relative(cut.r.source_url)));
  const fake = await upload('fake.jpg', Buffer.from('<?php echo 1;'));
  assert.equal(fake.status, 500);
  assert.match(fake.r.message, /not allowed to upload this file type/);
  assert.deepEqual(fs.readdirSync(path.join(site.dir, 'tmp')).filter((f) => f.startsWith('lfst-media')), [], 'no temporary files left');
});

test('settings are validated and applied', async (t) => {
  // A failure here must not change what the other tests start from.
  t.after(() => settings({ optimize: true, keep_original: true, max_dimension: 2560, alt_auto: true, alt_template: '%title%' }));
  assert.match(await settings({ quality: 500 }), /^ERROR/);
  assert.match(await settings({ max_dimension: 100 }), /^ERROR Set the largest width or height to at least 320/);
  assert.match(await settings({ alt_template: '%titel%' }), /^ERROR %titel% is not a variable\. Use one of these: %title%/);
  assert.match(await settings({ alt_template: ' ' }), /^ERROR Enter an alt text template/);
  assert.equal(await settings({ keep_original: false, max_dimension: 700, alt_template: '%title% | %page% | %sitename%<script>x</script>' }), 'ok');
  const page = Number(await php(`echo wp_insert_post( array( 'post_title' => 'Our boats', 'post_type' => 'page', 'post_status' => 'publish' ) );`));
  let { r } = await upload('IMG_red-boat (1).jpg', await jpeg(1200, 800), { post: String(page) });
  assert.deepEqual([r.media_details.width, r.media_details.height, r.alt_text], [700, 467, 'IMG red boat | Our boats | Liteforge verification']);
  const files = filesOf(path.dirname(relative(r.source_url)), 'IMG_red');
  assert.equal((await upload('no-page.jpg', await jpeg(300, 200))).r.alt_text, 'No page | Liteforge verification', 'an empty variable leaves no gap');
  assert.equal((await upload('dsc-77.jpg', await jpeg(300, 200), { title: 'Boats - at rest' })).r.alt_text, 'Boats - at rest | Liteforge verification', 'a title written by a person stays as it is');
  assert.ok(files.length > 2 && files.every((f) => f.endsWith('.webp')), files.join());
  assert.equal((await media(`/item/${r.id}/restore`, null, 'POST')).r.message, 'The original file was not kept, so it cannot be restored.');

  assert.equal(await settings({ optimize: false, keep_original: true, max_dimension: 2560, alt_auto: false, alt_template: '%title%' }), 'ok');
  ({ r } = await upload('plain.jpg', await jpeg(600, 400)));
  assert.deepEqual([r.mime_type, r.alt_text], ['image/jpeg', '']);
  assert.equal(await settings({ optimize: true, alt_auto: true }), 'ok');

  for (const name of ['sunset.jpg', 'sunset.png']) await upload(name, name.endsWith('png') ? await (await photo(400, 300)).png().toBuffer() : await jpeg(400, 300, 7));
  const pair = await json(`array_map( fn( $p ) => get_attached_file( $p->ID ), get_posts( array( 'post_type' => 'attachment', 's' => 'sunset' ) ) )`);
  assert.equal(new Set(pair).size, 2, 'same name, different type: no shared files');
});

test('supplied alt text wins, and generated text is listed until a person checks it', async () => {
  const given = (await upload('given.jpg', await jpeg(300, 200), { alt_text: 'A person rowing' })).r;
  assert.equal(given.alt_text, 'A person rowing');
  // Importers add a row instead of updating it.
  const imported = Number(await php(`$id = wp_insert_attachment( array( 'post_title' => 'x', 'post_mime_type' => 'image/jpeg' ) ); add_post_meta( $id, '_wp_attachment_image_alt', 'From the old site' ); echo $id;`));
  assert.deepEqual(await json(`get_post_meta( ${imported}, '_wp_attachment_image_alt' )`), ['From the old site']);
  const first = (await upload('alpha.jpg', await jpeg(300, 200))).r;
  const second = (await upload('beta.jpg', await jpeg(300, 200))).r;
  const listed = (await media('/alt?group=generated')).r.items.map((i: any) => i.id);
  assert.ok(listed.includes(first.id) && listed.includes(second.id) && !listed.includes(given.id) && !listed.includes(imported));

  const page = await open('upload.php?page=lfst-media-tools');
  const row = (name: string) => page.locator('.lfst-alt-row', { hasText: name });
  await row('alpha').getByRole('textbox').fill('Two "red" boats <b>at</b> anchor');
  await row('alpha').getByRole('button', { name: 'Save' }).click();
  await row('alpha').getByText('Saved.').waitFor();
  await row('beta').getByLabel(/Decorative/).check();
  await row('beta').getByRole('button', { name: 'Save' }).click();
  await row('beta').getByText('Saved.').waitFor();
  await page.close();
  assert.equal(await php(`echo get_post_meta( ${first.id}, '_wp_attachment_image_alt', true );`), 'Two "red" boats at anchor');
  assert.match(await php(`echo wp_get_attachment_image( ${second.id} );`), /alt=""/);
  const ids = async (group: string) => (await media(`/alt?group=${group}`)).r.items.map((i: any) => i.id);
  assert.ok(!(await ids('generated')).some((id: number) => id === first.id || id === second.id));
  assert.ok((await ids('decorative')).includes(second.id) && !(await ids('missing')).includes(second.id));
});

test('folders: rules, permissions, hostile names, and deleting never deletes files', async () => {
  const boats = (await media('/folders', { name: 'Boats & "co" <script>alert(1)</script>' })).r.id;
  const rowing = (await media('/folders', { name: 'Rowing', parent: boats })).r.id;
  const tree = (await media('/folders')).r;
  assert.equal(tree.folders.find((f: any) => f.id === boats).name, 'Boats & "co"');
  assert.equal((await media('/folders', { name: '   ' })).r.message, 'Enter a folder name.');
  assert.equal((await media('/folders', { name: 'rowing', parent: boats })).status, 409);
  assert.equal((await media('/folders', { name: 'Rowing' })).status, 200, 'the same name is fine elsewhere');
  assert.match((await media(`/folders/${boats}`, { parent: rowing })).r.message, /cannot be moved into itself/);
  assert.equal((await media('/folders/99999', { name: 'x' })).status, 404);
  assert.equal((await media(`/folders/${boats}`, { colour: 'pink' })).status, 400);
  assert.equal((await media(`/folders/${boats}`, { colour: 'blue' })).status, 200);

  const [author, token] = await login('author', 'author-pass');
  const own = (await upload('mine.jpg', await jpeg(300, 200), { lfst_folder: String(rowing) }, author, token)).r;
  const others = (await upload('theirs.jpg', await jpeg(300, 200))).r;
  const mixed = await api('/liteforge/v1/media/folders/assign', { ids: [own.id, others.id], folder: boats }, 'POST', author, token);
  assert.deepEqual([mixed.r.moved, mixed.r.refused], [[own.id], [others.id]]);
  for (const [route, data, method] of [[`/folders/${boats}`, { name: 'x' }, 'POST'], [`/folders/${boats}`, null, 'DELETE'], [`/alt/${others.id}`, { alt: 'x' }, 'POST'], [`/item/${others.id}`, null, 'GET'], [`/item/${others.id}/replace`, null, 'POST'], ['/unused', null, 'GET'], ['/job', { kind: 'optimize' }, 'POST'], ['/job/step', null, 'POST']] as const) {
    assert.equal((await api(`/liteforge/v1/media${route}`, data, method, author, token)).status, 403, `${method} ${route}`);
  }
  const theirList = (await api('/liteforge/v1/media/alt?group=all', null, 'GET', author, token)).r.items.map((i: any) => i.id);
  assert.deepEqual(theirList, [own.id], 'authors see their own images only');
  await author.close();
  const [subscriber, weak] = await login('subscriber', 'subscriber-pass');
  assert.equal((await api('/liteforge/v1/media/folders', { name: 'x' }, 'POST', subscriber, weak)).status, 403);
  await subscriber.close();
  assert.equal((await fetch(`${site.url}/wp-json/liteforge/v1/media/folders`)).status, 401);

  // The bin records the folder and can bring it back.
  muPlugin('bin', `add_filter( 'lfst_trash_record', function ( $stored, $type, $id, $label, $data ) { update_option( 'test_bin', array( $type, $id, $data ) ); return true; }, 10, 5 );`);
  await media('/folders/assign', { ids: [others.id], folder: rowing });
  await media(`/folders/${boats}`, null, 'DELETE');
  let after = (await media('/folders')).r.folders;
  assert.equal(after.find((f: any) => f.id === rowing).parent, 0, 'subfolders move up');
  assert.ok(exists(relative(own.source_url)));
  assert.equal(await php(`list( $type, $id, $data ) = get_option( 'test_bin' ); echo $type, ' ', var_export( apply_filters( 'lfst_restore_record', false, $type, $id, $data ), true );`), 'media_folder true');
  after = (await media('/folders')).r.folders;
  const back = after.find((f: any) => f.name === 'Boats & "co"');
  assert.deepEqual([back.count, back.colour, after.find((f: any) => f.id === rowing).parent], [1, 'blue', back.id]);
  fs.rmSync(path.join(site.root, 'wp-content/mu-plugins/bin.php'));
});

/** Drags with real mouse events, as a person does. */
async function drag(page: Page, from: string, to: string): Promise<void> {
  const a = (await page.locator(from).first().boundingBox())!;
  const b = (await page.locator(to).first().boundingBox())!;
  await page.mouse.move(a.x + a.width / 2, a.y + a.height / 2);
  await page.mouse.down();
  await page.mouse.move(a.x + a.width / 2 + 12, a.y + a.height / 2 + 12, { steps: 3 });
  await page.mouse.move(b.x + b.width / 2, b.y + b.height / 2, { steps: 8 });
  await page.mouse.up();
}
const folderButton = (name: string) => `.lfst-folder:has(.lfst-folder-name:text-is("${name}"))`;
/** The folder with this name, so that a test does not depend on the ones before it. */
async function folder(name: string): Promise<number> {
  return (await media('/folders')).r.folders.find((f: any) => f.name === name)?.id ?? (await media('/folders', { name })).r.id;
}
const folderOf = (id: number) => php(`echo ${NS}\\Folders::folder_of( ${id} );`).then(Number);

test('grid: drag files and folders, move by keyboard, search and upload inside a folder', async () => {
  const one = (await upload('dragme.jpg', await jpeg(300, 200))).r.id;
  const two = (await upload('keyme.jpg', await jpeg(300, 200))).r.id;
  const page = await open('upload.php?mode=grid');
  await page.waitForSelector(`li.attachment[data-id="${one}"]`);
  // Creating a folder uses only the keyboard.
  await page.getByRole('button', { name: 'New folder' }).focus();
  await page.keyboard.press('Enter');
  await page.keyboard.type('Harbour');
  await page.keyboard.press('Enter');
  await page.getByText('Folder created.').waitFor();
  const harbour = (await media('/folders')).r.folders.find((f: any) => f.name === 'Harbour').id;

  await drag(page, `li.attachment[data-id="${one}"]`, folderButton('Harbour'));
  await page.getByText('1 file moved.').waitFor();
  assert.equal(await folderOf(one), harbour);
  assert.match(await page.locator(folderButton('Harbour')).innerText(), /1/);

  await page.getByRole('button', { name: 'Bulk select' }).click();
  await page.locator(`li.attachment[data-id="${two}"]`).focus();
  await page.keyboard.press('Space');
  await page.getByLabel(/Move 1 selected file to/).selectOption({ label: 'Harbour' });
  await page.getByRole('button', { name: 'Move files' }).press('Enter');
  await page.waitForFunction(() => /1 file moved/.test(document.querySelector('.lfst-folders-status')?.textContent ?? ''));
  await assert.doesNotReject(page.waitForFunction(() => /2/.test([...document.querySelectorAll('.lfst-folder')].find((b) => b.textContent!.includes('Harbour'))!.textContent!)));
  assert.equal(await folderOf(two), harbour);
  await page.getByRole('button', { name: 'Cancel' }).click();

  await page.locator(folderButton('Harbour')).click();
  await page.waitForFunction(() => document.querySelectorAll('li.attachment').length === 2);
  assert.match(page.url(), new RegExp(`lfst_folder=${harbour}`));
  await page.locator('.browser input[type=file], input[type=file]').first().setInputFiles(asFile('into-folder.jpg', await jpeg(500, 300, 3)));
  await page.waitForFunction(() => document.querySelectorAll('li.attachment:not(.uploading)').length === 3 && !document.querySelector('li.attachment.uploading'), undefined, { timeout: 60000 });
  const added = Number(await php(`echo get_posts( array( 'post_type' => 'attachment', 's' => 'into-folder', 'fields' => 'ids' ) )[0];`));
  assert.equal(await folderOf(added), harbour);
  await page.waitForFunction(() => /3/.test(document.querySelector('.lfst-folder[aria-current]')!.textContent!));

  // A subfolder is searched together with its parent.
  await page.getByRole('button', { name: 'New subfolder' }).click();
  await page.getByLabel('Folder name').fill('Winter');
  await page.getByLabel('Folder name').press('Enter');
  await page.locator(folderButton('Winter')).waitFor();
  const winter = (await media('/folders')).r.folders.find((f: any) => f.name === 'Winter').id;
  await media('/folders/assign', { ids: [added], folder: winter });
  await page.reload();
  await page.waitForFunction(() => document.querySelectorAll('li.attachment').length === 2);
  await page.locator('#media-search-input').fill('into-folder');
  await page.waitForSelector(`li.attachment[data-id="${added}"]`);
  assert.equal(await page.locator('li.attachment').count(), 1);

  await drag(page, folderButton('Winter'), folderButton('All files'));
  await page.getByText('Folder moved.').waitFor();
  assert.equal((await media('/folders')).r.folders.find((f: any) => f.id === winter).parent, 0);
  await page.getByRole('button', { name: 'Move', exact: true }).click();
  await page.keyboard.press('Escape');
  assert.equal(await page.locator('.lfst-folders-form').count(), 0, 'Escape closes the small form');
  await page.getByRole('button', { name: 'Delete', exact: true }).click();
  await page.getByRole('button', { name: 'Delete folder' }).click();
  await page.getByText('Folder deleted. Its files are still in the library.').waitFor();
  assert.equal(await folderOf(one), 0);
  assert.equal(await php(`echo get_post_type( ${one} );`), 'attachment');
  await page.close();
});

test('list view: filter, drag a row and move ticked files', async () => {
  const winter = await folder('Winter');
  const page = await open('upload.php?mode=list');
  const [first, second] = await page.locator('tbody tr[id^="post-"]').evaluateAll((rows) => rows.map((r) => Number(r.id.slice(5))));
  await Promise.all([page.waitForEvent('load'), drag(page, `#post-${first} .column-date`, folderButton('Winter'))]);
  assert.equal(await folderOf(first), winter);
  await page.check(`#cb-select-${second}`);
  await page.getByLabel(/Move 1 selected file to/).selectOption({ label: 'Winter' });
  await Promise.all([page.waitForEvent('load'), page.getByRole('button', { name: 'Move files' }).click()]);
  await Promise.all([page.waitForEvent('load'), page.locator(folderButton('Winter')).click()]);
  const shown = await page.locator('tbody tr[id^="post-"]').evaluateAll((rows) => rows.map((row) => Number(row.id.slice(5))));
  assert.ok(shown.includes(first) && shown.includes(second));
  for (const id of shown) assert.equal(await folderOf(id), winter);
  assert.match((await page.locator('a.page-title-action').getAttribute('href'))!, new RegExp(`lfst_folder=${winter}`));
  await Promise.all([page.waitForEvent('load'), page.locator(folderButton('Unsorted')).click()]);
  assert.equal(await page.locator(`#post-${first}`).count(), 0);
  await page.close();
});

test('media window in the block editor: browse, move and upload into a folder', async () => {
  const winter = await folder('Winter');
  const inside: number[] = [];
  for (let i = 0; i < 3; i++) inside.push((await upload(`cold-${i}.jpg`, await jpeg(300, 200, i + 1))).r.id);
  await media('/folders/assign', { ids: inside, folder: winter });
  const count = (await media('/folders')).r.folders.find((f: any) => f.id === winter).count;
  const page = await openEditor(admin, site, 'post-new.php?post_type=page');
  page.on('pageerror', (e) => errors.push(`editor: ${e.message}`));
  await page.evaluate(() => {
    const { blocks, data } = (window as any).wp;
    const block = blocks.createBlock('core/image');
    data.dispatch('core/block-editor').insertBlocks(block);
    data.dispatch('core/block-editor').selectBlock(block.clientId);
  });
  const canvas = await page.locator('iframe[name="editor-canvas"]').count() ? page.frameLocator('iframe[name="editor-canvas"]') : page;
  await canvas.locator('button:has-text("Media Library")').first().click();
  const modal = page.locator('.media-modal');
  await modal.locator('.lfst-folder').first().waitFor();
  await modal.locator(folderButton('Winter')).click();
  await page.waitForFunction((n) => document.querySelectorAll('.media-modal li.attachment').length === n, count);
  await modal.locator('li.attachment').first().click();
  const chosen = Number(await modal.locator('li.attachment.selected').getAttribute('data-id'));
  // The folder menu in the details works without dragging.
  await modal.locator(`select[name="attachments[${chosen}][lfst_folder]"]`).selectOption({ label: 'Unsorted' });
  await page.waitForFunction((n) => [...document.querySelectorAll('.media-modal .lfst-folder')].find((b) => b.textContent!.includes('Winter'))!.querySelector('[aria-hidden]:not(.dashicons)')!.textContent === String(n), count - 1);
  assert.equal(await folderOf(chosen), 0);
  // Not by role: a dialog of the editor itself can mark the media window as hidden on a new site.
  await modal.locator('#menu-item-upload').click();
  await page.locator('.media-modal input[type=file]').first().setInputFiles(asFile('from-editor.jpg', await jpeg(900, 600, 5)));
  await modal.locator('li.attachment.selected:not(.uploading)').waitFor({ timeout: 60000 });
  await modal.locator('.media-button-select').click();
  await page.waitForFunction(() => (window as any).wp.data.select('core/block-editor').getBlocks()[0].attributes.id);
  const image = await page.evaluate(() => (window as any).wp.data.select('core/block-editor').getBlocks()[0].attributes);
  assert.match(image.url, /from-editor.*\.webp$/);
  assert.equal(image.alt, 'From editor');
  assert.ok([winter, 0].includes(await folderOf(image.id)));
  await page.close();
});

/** Files and folders that are not completely visible and clickable once scrolled to. */
const covered = (page: Page, scope: string) => page.locator(`${scope} li.attachment, ${scope} .lfst-folder`).evaluateAll((items) => items.flatMap((item) => {
  item.scrollIntoView({ block: 'center' });
  const box = item.getBoundingClientRect();
  const points = [[0.5, 0.5], [0.08, 0.08], [0.92, 0.08], [0.08, 0.92], [0.92, 0.92]].map(([x, y]) => document.elementFromPoint(box.left + box.width * x, box.top + box.height * y));
  const wrong = points.find((el) => !el || !item.contains(el));
  return wrong === undefined && box.left >= 0 && box.right <= window.innerWidth ? [] : [`${item.className} "${item.textContent!.trim().slice(0, 30)}" at ${Math.round(box.left)},${Math.round(box.top)} under ${wrong ? wrong.className || wrong.tagName : 'nothing'}`];
}));

test('folders and files never cover each other: Replace in an Image block and the Media Library, wide and narrow', async (t) => {
  const winter = await folder('Winter');
  for (let i = 0; i < 4; i++) await upload(`tile-${i}.jpg`, await jpeg(300, 200, i + 1));
  const { r } = await upload('in-block.jpg', await jpeg(900, 600, 2));
  await media('/folders/assign', { ids: [r.id], folder: winter });
  const post = await php(`echo wp_insert_post( array( 'post_title' => 'Replace me', 'post_type' => 'page', 'post_status' => 'draft', 'post_content' => '<!-- wp:image {"id":${r.id}} --><figure class="wp-block-image"><img src="${r.source_url}" alt="" class="wp-image-${r.id}"/></figure><!-- /wp:image -->' ) );`);
  t.after(() => php(`wp_delete_post( ${post}, true );`));
  for (const [width, height] of [[1440, 900], [390, 844]]) {
    const page = await openEditor(admin, site, `post.php?post=${post}&action=edit`);
    page.on('pageerror', (e) => errors.push(`replace: ${e.message}`));
    await page.setViewportSize({ width, height });
    await page.evaluate(() => {
      const { data } = (window as any).wp;
      data.dispatch('core/block-editor').selectBlock(data.select('core/block-editor').getBlocks()[0].clientId);
    });
    await page.getByRole('button', { name: 'Replace', exact: true }).click();
    await page.getByRole('menuitem', { name: 'Open Media Library' }).click();
    const modal = page.locator('.media-modal:visible');
    await modal.locator('li.attachment').nth(3).waitFor();
    await modal.locator('.lfst-folder').nth(2).waitFor();
    assert.deepEqual(await covered(page, '.media-modal'), [], `media window at ${width}`);
    await modal.locator(folderButton('Winter')).click();
    await page.waitForFunction(() => document.querySelector('.media-modal .lfst-folder[aria-current]')?.textContent?.includes('Winter'));
    await modal.locator(`li.attachment[data-id="${r.id}"]`).waitFor();
    assert.deepEqual(await covered(page, '.media-modal'), [], `open folder at ${width}`);
    const tile = modal.locator('li.attachment:not(.selected)').first();
    const id = await tile.getAttribute('data-id');
    await tile.click();
    await modal.locator(`li.attachment.selected[data-id="${id}"]`).waitFor();
    await page.close();

    const library = await open('upload.php?mode=grid');
    await library.setViewportSize({ width, height });
    await library.locator('li.attachment').nth(3).waitFor();
    await library.locator('.lfst-folder').nth(2).waitFor();
    assert.deepEqual(await covered(library, '#wp-media-grid'), [], `Media Library at ${width}`);
    await library.locator(folderButton('Winter')).click();
    await library.locator(`li.attachment[data-id="${r.id}"]`).click();
    await library.locator('.media-modal .attachment-details').waitFor();
    await library.close();
  }
});

test('existing images: convert in batches with pause and resume, replace addresses after a preview, restore', async () => {
  await settings({ optimize: false });
  const files: any[] = [];
  for (let i = 0; i < 4; i++) files.push((await upload(`old-${i}.jpg`, await jpeg(1300, 900, i + 1))).r);
  await settings({ optimize: true });
  const full = files[0].source_url as string;
  const large = files[0].media_details.sizes.large.source_url as string;
  const rel = relative(large);
  const block = `<!-- wp:image {"id":${files[0].id},"sizeSlug":"large","linkDestination":"media"} -->\n<figure class="wp-block-image size-large"><a href="${full}"><img src="${large}" alt="Harbour" class="wp-image-${files[0].id}"/></a></figure>\n<!-- /wp:image -->\n\n<!-- wp:cover {"url":"${full}","id":${files[0].id}} -->\n<div class="wp-block-cover"><img class="wp-block-cover__image-background wp-image-${files[0].id}" alt="" src="${full}" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-background-dim-100 has-background-dim"></span><div class="wp-block-cover__inner-container"></div></div>\n<!-- /wp:cover -->\n\n<!-- wp:paragraph -->\n<p>https://other.example/wp-content/uploads/${rel} and ${full}.bak</p>\n<!-- /wp:paragraph -->`;
  const page = JSON.parse(await php(`
    $id = wp_insert_post( wp_slash( array( 'post_title' => 'Uses images', 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => base64_decode( '${Buffer.from(block).toString('base64')}' ) ) ) );
    update_post_meta( $id, 'nested', array( 'é' => array( 'image' => '${full}', 'n' => 5 ), 'json' => wp_slash( wp_json_encode( array( 'src' => '${large}' ) ) ) ) );
    update_post_meta( $id, 'object', (object) array( 'src' => '${full}' ) );
    update_option( 'my_setting', array( 'banner' => '${full}' ) );
    echo wp_json_encode( array( 'id' => $id ) );`));

  const started = (await media('/job', { kind: 'optimize' })).r.job;
  assert.ok(started.total >= 4);
  assert.equal((await media('/job', { kind: 'restore' })).status, 409, 'one job at a time');
  assert.equal((await media('/job', { kind: 'references' })).status, 409);

  // The screen drives the job; pause and resume are pressed there.
  const screen = await open('admin.php?page=liteforge-site-tools&tab=media');
  assert.match(await screen.locator('.lfst-media-state').innerText(), /Paused/, 'opening the screen does not start work');
  await screen.getByRole('button', { name: 'Resume' }).click();
  await screen.getByRole('button', { name: 'Pause' }).click();
  await screen.getByRole('button', { name: 'Resume' }).waitFor({ timeout: 60000 });
  // Pausing lets the image in hand finish. After that nothing may move.
  while (await php(`global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = 'lfst_media_job_lock'" );`) !== '0');
  const paused = (await media('/job')).r.job;
  assert.equal(paused.state, 'paused');
  assert.ok(paused.done < paused.total, `${paused.done} of ${paused.total}`);
  assert.equal((await media('/job/step', null, 'POST')).r.job.done, paused.done, 'a paused job does nothing');
  await screen.getByRole('button', { name: 'Resume' }).click();
  await screen.locator('.lfst-media-state', { hasText: 'Finished' }).waitFor({ timeout: 90000 });
  const done = (await media('/job')).r.job;
  assert.equal(done.done, done.total);
  let before = 0;
  let after = 0;
  for (const file of files) {
    const now = await record(file.id);
    assert.equal(now.status, 'optimized');
    before += now.before;
    after += now.after;
    assert.equal(await status(file.source_url), 200, 'old addresses keep working');
  }
  assert.ok(done.before >= before && done.after >= after && after < before);
  assert.match((await meta(files[0].id)).file, /old-0\.webp$/);

  // Preview changes nothing.
  await screen.getByRole('button', { name: 'Search for old addresses' }).click();
  const replace = screen.getByRole('button', { name: /Replace \d+ addresses/ });
  await replace.waitFor({ timeout: 30000 });
  assert.equal(await replace.innerText(), 'Replace 7 addresses');
  assert.match(await screen.locator('.lfst-media-report').innerText(), /Uses images[\s\S]*program objects[\s\S]*my_setting/);
  assert.equal(await php(`echo get_post( ${page.id} )->post_content;`), block);
  screen.on('dialog', (d) => d.accept());
  await replace.click();
  await screen.getByText('7 addresses replaced.').waitFor({ timeout: 30000 });
  await screen.close();
  const webp = (url: string) => url.replace('.jpg', '.webp');
  const content = await php(`echo get_post( ${page.id} )->post_content;`);
  assert.equal(content, block.replaceAll(`"${full}"`, `"${webp(full)}"`).replaceAll(`"${large}"`, `"${webp(large)}"`));
  assert.deepEqual(await json(`get_post_meta( ${page.id}, 'nested', true )`), { é: { image: webp(full), n: 5 }, json: JSON.stringify({ src: webp(large) }).replaceAll('/', '\\/') });
  assert.equal(await php(`echo get_post_meta( ${page.id}, 'object', true )->src;`), full, 'objects are not touched');
  assert.equal(await php(`echo get_option( 'my_setting' )['banner'];`), webp(full));
  assert.ok(Number(await php(`echo count( wp_get_post_revisions( ${page.id} ) );`)) >= 1, 'the old text is in the revisions');
  const editor = await openEditor(admin, site, `post.php?post=${page.id}&action=edit`);
  const valid = (text: string) => editor.evaluate((html) => (window as any).wp.blocks.parse(html).map((b: any) => `${b.name} ${b.isValid}`), text);
  const expected = ['core/image true', 'core/cover true', 'core/paragraph true'];
  assert.deepEqual(await valid(block), expected, 'the example itself is valid');
  assert.deepEqual(await valid(content), expected, 'blocks stay valid');
  await editor.close();

  // Restore: exact old files, and files that a page now uses are kept.
  await media('/job', { kind: 'restore' });
  const restored = await finishJob();
  assert.ok(restored.changed >= 4);
  assert.deepEqual((await meta(files[0].id)).file, relative(full));
  assert.equal(await php(`echo get_post_mime_type( ${files[0].id} );`), 'image/jpeg');
  assert.equal(await status(webp(full)), 200, 'used by the page, so kept');
  assert.equal(await status(webp(files[1].source_url)), 404, 'unused, so removed');
  await media('/job', { kind: 'preview' });
  const back = await finishJob();
  assert.equal(back.changed, 7, JSON.stringify(back.report));
  await media('/job', { kind: 'references' });
  assert.equal((await finishJob()).changed, 7);
  assert.equal(await php(`echo get_post( ${page.id} )->post_content;`), block, 'back to the exact text');
  assert.equal((await media('/job', { kind: 'optimize' })).r.job.total, 0, 'restored images are not converted again by themselves');
  await finishJob();
});

test('pausing and resuming while a batch works neither loses nor repeats an image', async () => {
  await settings({ optimize: false });
  const ids: number[] = [];
  for (let i = 0; i < 4; i++) ids.push((await upload(`quick-${i}.jpg`, await jpeg(1300, 900, i + 1))).r.id);
  await settings({ optimize: true });
  const { total } = (await media('/job', { kind: 'optimize' })).r.job;
  let busy = true;
  const work = (async () => {
    for (let i = 0; i < 60; i++) if ((await media('/job/step', null, 'POST')).r.job?.state === 'done') break;
    busy = false;
  })();
  let clicks = 0;
  while (busy) {
    assert.equal((await media('/job/pause', null, 'POST')).r.job.state.replace('done', 'paused'), 'paused');
    // A second window asks for work at the worst moment.
    await Promise.all([media('/job/resume', null, 'POST'), media('/job/step', null, 'POST')]);
    clicks++;
  }
  await work;
  const job = await finishJob();
  assert.ok(clicks > 2, `${clicks}`);
  assert.deepEqual([job.state, job.done, job.failed, job.report], ['done', total, 0, []]);
  for (const id of ids) assert.equal((await record(id)).status, 'optimized');
});

test('a batch that dies is reported and skipped', async () => {
  await settings({ optimize: false });
  const bad = (await upload('exhausting.jpg', await jpeg(500, 300))).r.id;
  const good = (await upload('normal.jpg', await jpeg(500, 300))).r.id;
  await settings({ optimize: true });
  await media('/job', { kind: 'optimize' });
  await php(`$job = get_option( 'lfst_media_job' ); $job['current'] = ${bad}; update_option( 'lfst_media_job', $job, false );`);
  const job = await finishJob();
  assert.equal(job.failed, 1);
  assert.match(job.report[0].detail, /server stopped while converting/);
  assert.equal((await record(good)).status, 'optimized');
  assert.equal(await record(bad), '');
});

test('where used, unused files, replacing a file and deleting everything that belongs to it', async () => {
  const used = (await upload('used-file.jpg', await jpeg(900, 600))).r;
  const similar = (await upload('used-file-2.jpg', await jpeg(900, 600))).r;
  const thumb = (await upload('featured.jpg', await jpeg(400, 300))).r;
  await php(`
    $page = wp_insert_post( array( 'post_title' => 'Shows it', 'post_type' => 'page', 'post_status' => 'draft', 'post_content' => '<p><img src="${used.media_details.sizes.medium.source_url}"></p>' ) );
    set_post_thumbnail( $page, ${thumb.id} );`);
  const uses = async (id: number) => (await media(`/item/${id}`)).r.uses.map((u: any) => `${u.label}: ${u.detail}`);
  assert.deepEqual(await uses(used.id), ['Shows it: Content']);
  assert.deepEqual(await uses(similar.id), []);
  assert.deepEqual(await uses(thumb.id), ['Shows it: Featured image']);
  await media('/job', { kind: 'unused' });
  await finishJob();
  const unused = (await media('/unused')).r.items.map((i: any) => i.id);
  assert.ok(unused.includes(similar.id) && !unused.includes(used.id) && !unused.includes(thumb.id));

  const green = await sharp({ create: { width: 800, height: 800, channels: 3, background: '#0a0' } }).png().toBuffer();
  const replace = async (id: number, name: string, buffer: Buffer) => {
    const res = await admin.request.post(`${site.url}/wp-json/liteforge/v1/media/item/${id}/replace`, { headers: { 'X-WP-Nonce': nonce }, multipart: { file: asFile(name, buffer) } });
    return { status: res.status(), r: await res.json() };
  };
  assert.match((await replace(used.id, 'notes.txt', Buffer.from('hello'))).r.message, /must be one of these: JPEG, PNG, WebP/);
  assert.equal((await replace(used.id, 'fake.png', Buffer.from('<?php echo 1;'))).status, 400);
  assert.equal((await media(`/item/${used.id}/replace`, null, 'POST')).status, 400);
  const old = [used.source_url, used.media_details.sizes.medium.source_url, used.media_details.sizes.large?.source_url].filter(Boolean);
  assert.equal((await replace(used.id, 'new-picture.png', green)).status, 200);
  for (const url of old) {
    const res = await fetch(url);
    assert.equal(res.status, 200, url);
    assert.ok(near(await pixel(Buffer.from(await res.arrayBuffer()), 20, 20), [0, 170, 0, 255]), url);
  }
  const now = await meta(used.id);
  assert.deepEqual([now.width, now.height, now.file], [800, 800, relative(used.source_url)]);
  assert.equal(filesOf(path.dirname(now.file), 'new-picture').length, 0, 'no second copy');

  const pdf = Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF');
  const doc = (await upload('price-list.pdf', pdf)).r;
  const newer = Buffer.concat([pdf, Buffer.from('\n% second edition')]);
  assert.equal((await replace(doc.id, 'price list 2027.pdf', newer)).status, 200);
  assert.ok(fs.readFileSync(inUploads(relative(doc.source_url))).equals(newer));

  await php(`wp_delete_attachment( ${used.id}, true ); wp_delete_attachment( ${similar.id}, true );`);
  assert.deepEqual(filesOf(path.dirname(now.file), 'used-file'), []);
});

test('a server without WebP says so and keeps uploads as they are', async () => {
  muPlugin('no-webp', `add_filter( 'wp_image_editors', function () { require_once ABSPATH . WPINC . '/class-wp-image-editor.php'; require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php'; if ( ! class_exists( 'Old_GD' ) ) { class Old_GD extends WP_Image_Editor_GD { public static function supports_mime_type( $m ) { return 'image/webp' !== $m && parent::supports_mime_type( $m ); } } } return array( 'Old_GD' ); } );`);
  const { r } = await upload('old-server.jpg', await jpeg(500, 300));
  assert.equal(r.mime_type, 'image/jpeg');
  assert.match((await media('/job', { kind: 'optimize' })).r.message, /This server cannot create WebP images/);
  const page = await open('admin.php?page=liteforge-site-tools&tab=media');
  await page.getByText('This server cannot create WebP images', { exact: false }).first().waitFor();
  await page.close();
  fs.rmSync(path.join(site.root, 'wp-content/mu-plugins/no-webp.php'));
});

test('uploads prepared by the browser are converted once every size has arrived', async () => {
  // WordPress offers this on HTTPS only. Browsers also trust 127.0.0.1.
  muPlugin('client', `add_filter( 'wp_client_side_media_processing_enabled', '__return_true' );`);
  const winter = await folder('Winter');
  const page = await open(`upload.php?mode=grid&lfst_folder=${winter}`);
  await page.waitForSelector('.lfst-folder[aria-current]');
  assert.equal(await page.evaluate(() => window.crossOriginIsolated), true);
  const finalized = page.waitForResponse((res) => /\/finalize/.test(res.url()), { timeout: 90000 });
  await page.locator('input[type=file]').first().setInputFiles(asFile('in-browser.jpg', await jpeg(1200, 800, 6)));
  const r = await (await finalized).json();
  await page.close();
  assert.equal(r.mime_type, 'image/webp');
  assert.match(r.source_url, /in-browser\.webp$/);
  assert.equal(await folderOf(r.id), winter);
  const files = filesOf(path.dirname(relative(r.source_url)), 'in-browser');
  assert.deepEqual(files.filter((f) => !f.endsWith('.webp')), ['in-browser.jpg'], files.join());
  fs.rmSync(path.join(site.root, 'wp-content/mu-plugins/client.php'));
});

test('works the same when a theme carries the code', async () => {
  const theme = path.join(site.root, 'wp-content/themes', await wpOk(site, ['option', 'get', 'template']));
  await wpOk(site, ['plugin', 'deactivate', 'liteforge-site-tools']);
  for (const part of PARTS) fs.cpSync(path.join(REPO_ROOT, 'wp/site-tools', part), path.join(theme, 'site-tools', part), { recursive: true });
  fs.appendFileSync(path.join(theme, 'functions.php'), "\nrequire_once get_template_directory() . '/site-tools/includes/embed.php';\n");
  const { r } = await upload('in-theme.jpg', await jpeg(600, 400));
  assert.deepEqual([r.mime_type, r.alt_text], ['image/webp', 'In theme']);
  const page = await open('upload.php?mode=grid');
  await page.locator('.lfst-folder').first().waitFor();
  assert.match((await page.locator('#lfst-media-library-js').getAttribute('src'))!, /\/themes\/[^/]+\/site-tools\/build\/media-library\//);
  await page.close();
  assert.deepEqual(errors, []);
  assert.deepEqual(debugIssues(site), []);
});
