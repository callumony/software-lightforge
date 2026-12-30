/** node scripts/release.ts <source folder> [theme name] [--only=gate,gate] [--keep] [--encrypt] [--out=folder] [--download-pictures] [--version=1.1.0] [--updates=address] [--show-contact] [--notes=file]. Runs every release gate and writes the ZIPs only when all pass.
 * --download-pictures copies pictures that the pages load from other sites. Use it only for pictures you have the right to use. */
import fs from 'node:fs/promises';
import path from 'node:path';
import { defaultSettings } from '../src/core/build.ts';
import { copyFolder, inspectSource } from '../src/core/intake/intake.ts';
import { REMOTE_FLAG, remoteFromFlag } from '../src/core/intake/remote.ts';
import { REPO_ROOT } from '../src/paths.ts';
import { release, releaseWork } from '../src/release/pipeline.ts';

const args = process.argv.slice(2); const flag = (n: string): string | undefined => args.find((a) => a.startsWith(`--${n}=`))?.slice(n.length + 3);
const [src, name = 'Converted site'] = args.filter((a) => !a.startsWith('--'));
if (!src) throw new Error('Usage: node scripts/release.ts <source folder> [theme name] [--only=gate,gate] [--keep] [--encrypt] [--out=folder] [--download-pictures] [--version=1.1.0] [--updates=address] [--show-contact] [--notes=file]');
const settings = defaultSettings(name); settings.encryptPackage = args.includes('--encrypt'); if (process.env.MODULES) settings.modules = process.env.MODULES.split(',');
settings.version = flag('version') ?? settings.version; settings.updateAddress = flag('updates') ?? ''; const notes = flag('notes'); if (notes) settings.releaseNotes = (await fs.readFile(notes, 'utf8')).slice(0, 5000);
settings.hideContact = !args.includes('--show-contact');
if (!/^\d+\.\d+(\.\d+)?$/.test(settings.version)) throw new Error('Use a version such as 1.1.0');
const input = releaseWork(`${settings.slug}-input`); await fs.rm(input, { recursive: true, force: true });
const { skipped } = await copyFolder(path.resolve(src), path.join(input, 'source')); let intake = await inspectSource('cli', path.join(input, 'source'), path.join(input, 'quarantine'), skipped);
intake = await remoteFromFlag(args.includes(REMOTE_FLAG), path.join(input, 'source'), path.join(input, 'remote'), intake, settings);
const only = flag('only')?.split(','); const t = Date.now(); let stage = '';
const r = await release({
  sourceDir: path.join(input, 'source'), intake, settings, overrides: {}, exceptions: JSON.parse(await fs.readFile(path.join(src, 'liteforge-exceptions.json'), 'utf8').catch(() => '[]')), work: releaseWork(settings.slug), out: path.resolve(flag('out') ?? path.join(REPO_ROOT, 'releases', settings.slug)), keepSites: args.includes('--keep'), ...(only ? { only } : {}),
  onProgress: (s) => { if (s !== stage && !s.startsWith('check:')) console.log(`[${((Date.now() - t) / 1000).toFixed(0)}s] ${s}`); stage = s; },
  onCheck: (c) => { console.log(`${c.status.toUpperCase().padEnd(8)} ${c.id.padEnd(20)} ${(c.durationMs / 1000).toFixed(1)}s ${c.summary}`); for (const f of c.findings.filter((x) => x.severity === 'error').slice(0, 12)) console.log(`           ${f.file ? `${f.file}${f.line ? `:${f.line}` : ''} ` : ''}${f.message}`); },
});
console.log(r.ready ? `Ready. ${r.artifacts.map((a) => `${a.file} ${(a.bytes / 1024).toFixed(0)} KB`).join(', ')}` : `Not ready. Report: ${path.join(releaseWork(settings.slug), 'evidence/report.html')}`);
process.exitCode = r.ready ? 0 : 1;
