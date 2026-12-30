/** Shared test helpers: temporary source folders and small real images. */
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import sharp from 'sharp';
import { defaultSettings } from '../src/core/build.ts';
import { probeImages } from '../src/core/images/optimize.ts';
import { copyFolder, inspectSource } from '../src/core/intake/intake.ts';
import { mapSite } from '../src/core/mapping/map.ts';
import { loadSite } from '../src/core/model/site.ts';
import type { BlockSpec, Override } from '../src/contracts/types.ts';

export const tempDir = (): Promise<string> => fs.mkdtemp(path.join(os.tmpdir(), 'liteforge-test-'));
export async function writeSite(files: Record<string, string | Buffer>): Promise<string> {
  const dir = await tempDir();
  for (const [f, data] of Object.entries(files)) { const p = path.join(dir, ...f.split('/')); await fs.mkdir(path.dirname(p), { recursive: true }); await fs.writeFile(p, data); }
  return dir;
}
/** Imports, models and maps a folder without WordPress. */
export async function convert(files: Record<string, string | Buffer>, overrides: Record<string, Override> = {}) {
  const src = await writeSite(files); const work = await tempDir();
  const { skipped } = await copyFolder(src, path.join(work, 'source'));
  const scanning = process.env.LITEFORGE_DISABLE_SCAN; process.env.LITEFORGE_DISABLE_SCAN = '1';
  const intake = await inspectSource('test', path.join(work, 'source'), path.join(work, 'quarantine'), skipped);
  if (scanning === undefined) delete process.env.LITEFORGE_DISABLE_SCAN; else process.env.LITEFORGE_DISABLE_SCAN = scanning;
  const settings = defaultSettings('Test site'); const site = loadSite(path.join(work, 'source'), intake.files, settings); await probeImages(site);
  return { src, work, intake, site, settings, mapping: mapSite(site, overrides), clean: async () => { for (const d of [src, work]) await fs.rm(d, { recursive: true, force: true }); } };
}
export const page = (body: string, head = ''): string => `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Test page</title>${head}</head><body>${body}</body></html>`;
export const png = (w = 60, h = 40, alpha = false): Promise<Buffer> => sharp({ create: { width: w, height: h, channels: alpha ? 4 : 3, background: alpha ? { r: 200, g: 30, b: 60, alpha: 0.4 } : { r: 200, g: 30, b: 60 } } }).png().toBuffer();
/** Two frames of different colours. */
export async function gif(): Promise<Buffer> { const f = await Promise.all(['#c03', '#03c'].map((c) => sharp({ create: { width: 20, height: 20, channels: 3, background: c } }).png().toBuffer())); return sharp(f, { join: { animated: true } }).gif({ delay: [100, 100], loop: 0 }).toBuffer(); }
export const flat = (l: BlockSpec[]): BlockSpec[] => l.flatMap((b) => [b, ...flat(b.innerBlocks)]);
