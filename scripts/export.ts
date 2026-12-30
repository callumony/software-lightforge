/** node scripts/export.ts <shopify|squarespace|wix> <source folder> [name] [--site=https://current-site] [--out=folder] [--download-pictures]. Builds the files for another platform.
 * --download-pictures copies pictures that the pages load from other sites. Use it only for pictures you have the right to use. */
import fs from 'node:fs/promises';
import path from 'node:path';
import { defaultSettings } from '../src/core/build.ts';
import { copyFolder, inspectSource } from '../src/core/intake/intake.ts';
import { REMOTE_FLAG, remoteFromFlag } from '../src/core/intake/remote.ts';
import { exportKit, type KitPlatform } from '../src/exporters/kit.ts';
import { exportShopify } from '../src/exporters/shopify.ts';
import { CACHE_DIR, REPO_ROOT } from '../src/paths.ts';

const args = process.argv.slice(2); const flag = (n: string): string | undefined => args.find((a) => a.startsWith(`--${n}=`))?.slice(n.length + 3);
const [platform, src, name = 'Converted site'] = args.filter((a) => !a.startsWith('--'));
if (!src || !['shopify', 'squarespace', 'wix'].includes(platform!)) { console.error('Usage: npm run export -- <shopify|squarespace|wix> <source folder> [name] [--site=https://current-site] [--out=folder] [--download-pictures]'); process.exit(2); }
const settings = defaultSettings(name); const work = path.join(CACHE_DIR, `export-${settings.slug}`); await fs.rm(work, { recursive: true, force: true });
const { skipped } = await copyFolder(path.resolve(src), path.join(work, 'source')); let intake = await inspectSource('export', path.join(work, 'source'), path.join(work, 'quarantine'), skipped);
if (intake.scan.status !== 'clean') { console.error(`The malware scan did not pass: ${intake.scan.status}. Nothing was exported.`); process.exit(1); }
intake = await remoteFromFlag(args.includes(REMOTE_FLAG), path.join(work, 'source'), path.join(work, 'remote'), intake, settings);
const input = { sourceDir: path.join(work, 'source'), intake, settings, overrides: {}, out: path.resolve(flag('out') ?? path.join(REPO_ROOT, 'releases', settings.slug, platform!)) };
const r = platform === 'shopify' ? await exportShopify(input) : await exportKit({ ...input, siteUrl: flag('site') ?? null }, platform as KitPlatform);
await fs.rm(work, { recursive: true, force: true });
console.log(`${input.out}\n${r.files.map((f) => `  ${f}`).join('\n')}`); for (const f of r.findings) console.log(`check: ${f.message}. ${f.fix ?? ''}`);
