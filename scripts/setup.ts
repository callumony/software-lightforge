/**
 * Installs the pinned local verification toolchain into LITEFORGE_HOME (default %LOCALAPPDATA%\Liteforge).
 * Without arguments it also installs the PHP checkers and the test browser, and builds the app.
 * Safe to re-run: verified tools are skipped. Usage: node scripts/setup.ts [tool ...]
 */
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import { createHash } from 'node:crypto';
import { spawn } from 'node:child_process';
import { Readable } from 'node:stream';
import { pipeline } from 'node:stream/promises';
import { installFonts } from '../src/image/fontset.ts';
import { DOWNLOADS_DIR, REPO_ROOT, TOOLS_DIR, HOME, toolDir } from '../src/paths.ts';

interface Pin { version: string; url: string; archiveUrl?: string; sha256: string | null; sha512?: string; type: 'zip' | 'file'; file?: string }
const pins = JSON.parse(fs.readFileSync(path.join(REPO_ROOT, 'config/pins.json'), 'utf8')) as { tools: Record<string, Pin> };
const lockFile = path.join(REPO_ROOT, 'config/pins.lock.json');
const lock: Record<string, string> = fs.existsSync(lockFile) ? JSON.parse(fs.readFileSync(lockFile, 'utf8')) : {};

async function hash(file: string, algo: string): Promise<string> {
  const h = createHash(algo);
  await pipeline(fs.createReadStream(file), h);
  return h.digest('hex');
}

const UA = { 'user-agent': 'liteforge-setup' };

/** Large files are fetched in parallel ranges because some mirrors throttle each connection. */
async function download(url: string, dest: string): Promise<void> {
  const tmp = `${dest}.part`;
  const head = await fetch(url, { method: 'HEAD', redirect: 'follow', headers: UA });
  const size = Number(head.headers.get('content-length') ?? 0);
  if (head.ok && head.headers.get('accept-ranges') === 'bytes' && size > 4_000_000) {
    const parts = 16;
    const step = Math.ceil(size / parts);
    const file = await fsp.open(tmp, 'w');
    try {
      await Promise.all(Array.from({ length: parts }, async (_, i) => {
        const start = i * step;
        const end = Math.min(size, start + step) - 1;
        const res = await fetch(head.url, { headers: { ...UA, range: `bytes=${start}-${end}` } });
        if (res.status !== 206 || !res.body) throw new Error(`HTTP ${res.status} for range of ${url}`);
        let at = start;
        for await (const chunk of res.body) { await file.write(chunk, 0, chunk.length, at); at += chunk.length; }
        if (at !== end + 1) throw new Error(`Incomplete range for ${url}`);
      }));
    } finally { await file.close(); }
  } else {
    const res = await fetch(url, { redirect: 'follow', headers: UA });
    if (!res.ok || !res.body) throw new Error(`HTTP ${res.status} for ${url}`);
    await pipeline(Readable.fromWeb(res.body as never), fs.createWriteStream(tmp));
  }
  await fsp.rename(tmp, dest);
}

function run(cmd: string, args: string[]): Promise<void> {
  return new Promise((resolve, reject) => {
    const p = spawn(cmd, args, { stdio: ['ignore', 'ignore', 'pipe'], windowsHide: true });
    let err = '';
    p.stderr.on('data', (d) => (err += d));
    p.on('error', reject);
    p.on('close', (c) => (c === 0 ? resolve() : reject(new Error(`${cmd} exited ${c}: ${err.slice(0, 500)}`))));
  });
}

async function install(name: string, pin: Pin): Promise<string> {
  const marker = path.join(toolDir(name), '.liteforge-version');
  const file = path.join(DOWNLOADS_DIR, `${name}-${pin.version}${path.extname(new URL(pin.url).pathname)}`);
  const recorded = pin.sha256 ?? lock[`${name}@${pin.version}`];
  if (recorded && fs.existsSync(marker) && fs.readFileSync(marker, 'utf8') === pin.version) return `${name} ${pin.version}: present`;
  if (!fs.existsSync(file)) {
    try { await download(pin.url, file); }
    catch (e) { if (!pin.archiveUrl) throw e; await download(pin.archiveUrl, file); }
  }
  const actual = await hash(file, 'sha256');
  const expected = pin.sha256 ?? lock[`${name}@${pin.version}`];
  const bad = (expected && expected !== actual) || (pin.sha512 && (await hash(file, 'sha512')) !== pin.sha512);
  if (bad) { await fsp.rm(file); throw new Error(`${name}: checksum mismatch, download discarded`); }
  if (!expected) lock[`${name}@${pin.version}`] = actual;
  const dir = toolDir(name);
  await fsp.rm(dir, { recursive: true, force: true });
  await fsp.mkdir(dir, { recursive: true });
  if (pin.type === 'zip') {
    const tar = path.join(process.env.SystemRoot ?? 'C:\\Windows', 'System32', 'tar.exe');
    await run(process.platform === 'win32' ? tar : 'bsdtar', ['-xf', file, '-C', dir]);
  } else await fsp.copyFile(file, path.join(dir, pin.file!));
  await fsp.writeFile(marker, pin.version);
  return `${name} ${pin.version}: installed`;
}

const wanted = process.argv.slice(2);
await fsp.mkdir(DOWNLOADS_DIR, { recursive: true });
await fsp.mkdir(TOOLS_DIR, { recursive: true });
console.log(`Liteforge home: ${HOME}`);
const results = await Promise.allSettled(
  Object.entries(pins.tools).filter(([n]) => !wanted.length || wanted.includes(n)).map(async ([n, p]) => console.log(await install(n, p))),
);
// The fonts that a design picture is compared with.
if (!wanted.length || wanted.includes('fonts')) results.push(...await Promise.allSettled([installFonts().then((t) => console.log(t))]));
await fsp.writeFile(lockFile, `${JSON.stringify(Object.fromEntries(Object.entries(lock).sort()), null, 2)}\n`);
const failed = results.filter((r) => r.status === 'rejected');
for (const f of failed) console.error(`FAILED: ${(f as PromiseRejectedResult).reason?.message}`);
process.exitCode = failed.length ? 1 : 0;

if (!wanted.length && !failed.length) {
  const steps: [string, () => Promise<void>][] = [
    ['PHP checkers', async () => {
      const php = path.join(toolDir('php84'), 'php.exe'); const ext = path.join(toolDir('php84'), 'ext');
      await run(php, ['-n', '-d', `extension_dir=${ext}`, ...['openssl', 'mbstring', 'curl', 'zip'].flatMap((e) => ['-d', `extension=${e}`]), path.join(toolDir('composer'), pins.tools.composer!.file!), 'install', '--no-interaction', '--no-progress', `--working-dir=${path.join(REPO_ROOT, 'tools/php')}`]);
    }],
    ['Test browser', () => run(process.execPath, [path.join(REPO_ROOT, 'node_modules/playwright/cli.js'), 'install', 'chromium'])],
    ['App and block build', async () => { await run(process.execPath, [path.join(REPO_ROOT, 'scripts/build-wp.ts')]); await run(process.execPath, [path.join(REPO_ROOT, 'scripts/build-ui.ts')]); }],
  ];
  for (const [name, step] of steps) {
    try { await step(); console.log(`${name}: ready`); } catch (e) { console.error(`FAILED: ${name}: ${(e as Error).message}`); process.exitCode = 1; }
  }
}
