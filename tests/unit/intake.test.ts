import { after, test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import { ZipFile } from 'yazl';
import { extractZip, safeRelativePath } from '../../src/core/intake/archive.ts';
import { classify, decodeText, verifyContent } from '../../src/core/intake/sniff.ts';
import { resolveUrl } from '../../src/core/assets/urls.ts';
import { cleanInline } from '../../src/core/model/inline.ts';
import { sanitizeSvg } from '../../src/core/images/svg.ts';
import { tempDir } from '../helpers.ts';

const dirs: string[] = []; after(async () => { for (const d of dirs) await fs.rm(d, { recursive: true, force: true }); });
/** Builds a ZIP and then rewrites names in place, because a well-behaved writer refuses unsafe ones. */
async function zip(entries: { name: string; data?: Buffer; mode?: number; real?: string }[]): Promise<string> {
  const d = await tempDir(); dirs.push(d); const z = new ZipFile(); for (const e of entries) z.addBuffer(e.data ?? Buffer.from('x'), e.name, e.mode ? { mode: e.mode } : {}); z.end();
  const parts: Buffer[] = []; for await (const c of z.outputStream) parts.push(c as Buffer); let b = Buffer.concat(parts).toString('latin1'); for (const e of entries) if (e.real) { assert.equal(e.real.length, e.name.length); b = b.replaceAll(e.name, e.real); }
  const f = path.join(d, 'in.zip'); await fs.writeFile(f, Buffer.from(b, 'latin1')); return f;
}
const refuse = async (entries: Parameters<typeof zip>[0], code: string): Promise<void> => { const f = await zip(entries); const out = path.join(path.dirname(f), 'out'); await fs.mkdir(out); await assert.rejects(extractZip(f, out), (e: { code: string }) => { assert.equal(e.code, code); return true; }); assert.deepEqual(await fs.readdir(out), [], 'nothing is written'); assert.equal((await fs.readdir(path.dirname(f))).length, 2, 'nothing escapes'); };

test('unsafe paths are refused', () => { for (const p of ['../a.html', 'a/../../b.html', '/etc/x', 'C:/x.html', 'a\\b.html', 'a\0.html', 'con.html', 'x/nul', 'a.html.', 'a:b.html', `${'d/'.repeat(20)}a.html`, 'x'.repeat(300)]) assert.throws(() => safeRelativePath(p), { name: 'Error' }, p); assert.equal(safeRelativePath('./a//b.html'), 'a/b.html'); });
test('a ZIP that leaves its folder is refused', () => refuse([{ name: 'aa/evil.html', real: '../evil.html' }], 'path_traversal'));
test('a ZIP with a symbolic link is refused', () => refuse([{ name: 'link.html', mode: 0o120777 }], 'zip_symlink'));
test('a ZIP with two entries for one path is refused', () => refuse([{ name: 'A.html' }, { name: 'a.html' }], 'zip_collision'));
test('a ZIP bomb is refused', () => refuse([{ name: 'big.html', data: Buffer.alloc(30_000_000) }], 'zip_ratio'));
test('server code never leaves a ZIP', async () => { const f = await zip([{ name: 'index.html' }, { name: 'shell.php' }, { name: 'image.php.png' }, { name: '.htaccess' }]); const out = path.join(path.dirname(f), 'out'); const r = await extractZip(f, out); assert.deepEqual(r.files, ['index.html']); assert.equal(r.skipped.length, 3); });
test('files must be what their name says', () => { assert.ok(verifyContent('a.png', Buffer.from('<html>'))); assert.ok(verifyContent('a.html', Buffer.from('<p><?php echo 1;'))); assert.equal(verifyContent('a.css', Buffer.from('a{}')), null); assert.equal(classify('x.exe').ok, false); });
test('text encodings are read correctly', () => { assert.equal(decodeText(Buffer.from([0xff, 0xfe, 0x41, 0, 0xe9, 0])).text, 'Aé'); assert.equal(decodeText(Buffer.from([0x63, 0x61, 0x66, 0xe9])).text, 'café'); assert.equal(decodeText(Buffer.from('\ufeffcafé')).text, 'café'); });
test('addresses keep their query and anchor, and leave contact links alone', () => { const r = resolveUrl('../about.html?x=1#team', 'blog/post.html') as any; assert.match(JSON.stringify(r), /about\.html/); assert.match(JSON.stringify(r), /team/); for (const u of ['mailto:a@example.com', 'tel:+4412345']) assert.match(JSON.stringify(resolveUrl(u, 'index.html')), new RegExp(u.slice(0, 4))); });
test('typed text and SVG lose anything active', () => {
  assert.equal(cleanInline('<b onclick="x()">Hi</b><script>x</script><a href="javascript:x">l</a><iframe src="x"></iframe>'), '<b>Hi</b><a>l</a>');
  const s = sanitizeSvg('<svg xmlns="http://www.w3.org/2000/svg" onload="x()"><script>x</script><foreignObject><p>h</p></foreignObject><use href="https://evil.example/a.svg#b"/><path d="M0 0h1"/></svg>'); assert.ok(s.removed); assert.doesNotMatch(s.svg, /script|onload|foreignObject|evil/i); assert.match(s.svg, /<path/);
});
