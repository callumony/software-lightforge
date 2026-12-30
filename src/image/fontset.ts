/** The bundled set of free fonts. Setup downloads the pinned files once. A conversion only reads them from this computer. */
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import { create, type Font } from 'fontkit';
import { CACHE_DIR, REPO_ROOT, TOOLS_DIR } from '../paths.ts';

export type FontKind = 'sans' | 'condensed' | 'serif' | 'slab' | 'mono' | 'script';
interface Pinned { name: string; kind: FontKind; package: string; version: string; license: string; licenseSha256: string; files: Record<string, string> }
/** Measurements of one font file, all in parts of the font size. */
export interface Face { family: string; kind: FontKind; weight: number; file: string; ascent: number; descent: number; x: number; cap: number; advance: Record<string, number>; ink: Record<string, [number, number, number, number]> }

const FONTS_DIR = path.join(TOOLS_DIR, 'fonts');
const LIST = path.join(REPO_ROOT, 'config/fonts.json');
const CHARS = Array.from({ length: 94 }, (_, i) => String.fromCharCode(33 + i)).concat([' ', '£', '€', '©', '®', '°', '·', '•', '–', '—', '’', '‘', '“', '”', '…', '&', 'é']);
const STACKS: Record<FontKind, string> = {
  sans: 'system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif', condensed: '"Arial Narrow","Roboto Condensed",Arial,sans-serif', serif: 'Georgia,"Times New Roman",serif',
  slab: 'Rockwell,Georgia,serif', mono: 'ui-monospace,Consolas,"Courier New",monospace', script: '"Segoe Script","Brush Script MT",cursive',
};
/** Fonts drawn to take the place of a well-known system font. The system font comes next in the stack. */
export const STAND_IN: Record<string, string> = { Arimo: 'Arial', Tinos: 'Times New Roman', Cousine: 'Courier New', Carlito: 'Calibri', Gelasio: 'Georgia', Selawik: 'Segoe UI' };
export const stackOf = (f: { family: string; kind: FontKind }): string => [`"${f.family}"`, ...(STAND_IN[f.family] ? [`"${STAND_IN[f.family]}"`] : []), STACKS[f.kind]].join(',');

const pinned = (): { source: string; families: Pinned[] } => JSON.parse(fs.readFileSync(LIST, 'utf8')) as { source: string; families: Pinned[] };
const idOf = (p: Pinned): string => p.package.split('/').pop()!;
const sha = (b: Buffer): string => createHash('sha256').update(b).digest('hex');
export const licenseFile = (family: string): string => path.join(FONTS_DIR, idOf(pinned().families.find((f) => f.name === family)!), 'LICENSE.txt');

/** Downloads the font files that are missing and checks each one against its recorded checksum. */
export async function installFonts(): Promise<string> {
  const { source, families } = pinned(); let fresh = 0; let total = 0; const jobs: { url: string; file: string; sha256: string }[] = [];
  for (const f of families) {
    const base = `${source}${f.package}@${f.version}`; const dir = path.join(FONTS_DIR, idOf(f)); await fsp.mkdir(dir, { recursive: true });
    for (const [w, h] of Object.entries(f.files)) jobs.push({ url: `${base}/files/${idOf(f)}-latin-${w}-normal.woff2`, file: path.join(dir, `${w}.woff2`), sha256: h });
    jobs.push({ url: `${base}/LICENSE`, file: path.join(dir, 'LICENSE.txt'), sha256: f.licenseSha256 });
  }
  const work = async (): Promise<void> => {
    for (let j = jobs.pop(); j; j = jobs.pop()) {
      total++; const old = await fsp.readFile(j.file).catch(() => null); if (old && sha(old) === j.sha256) continue;
      const r = await fetch(j.url, { headers: { 'user-agent': 'liteforge-setup' } }); if (!r.ok) throw new Error(`HTTP ${r.status} for ${j.url}`);
      const b = Buffer.from(await r.arrayBuffer()); if (sha(b) !== j.sha256) throw new Error(`Checksum mismatch, download discarded: ${j.url}`); await fsp.writeFile(j.file, b); fresh++;
    }
  };
  await Promise.all(Array.from({ length: 8 }, work)); await faces(); return `fonts: ${families.length} families, ${total} files, ${fresh} downloaded`;
}

const open = new Map<string, Font>();
/** An opened font file. Only the fonts in use are kept open; see `closeFonts`. */
export function fontOf(file: string): Font { let f = open.get(file); if (!f) { f = create(fs.readFileSync(file)) as Font; open.set(file, f); } return f; }
export const closeFonts = (): void => open.clear();

function measure(p: Pinned, weight: number, file: string): Face {
  const f = create(fs.readFileSync(file)) as Font; const em = f.unitsPerEm; const n = (v: number): number => Math.round((v / em) * 1e4) / 1e4; const advance: Face['advance'] = {}; const ink: Face['ink'] = {};
  for (const c of CHARS) { const cp = c.codePointAt(0)!; if (!f.hasGlyphForCodePoint(cp)) continue; const g = f.glyphForCodePoint(cp); advance[c] = n(g.advanceWidth); const b = g.path.bbox; if (Number.isFinite(b.minX)) ink[c] = [n(b.minX), n(b.maxX), n(b.minY), n(b.maxY)]; }
  return { family: p.name, kind: p.kind, weight, file, ascent: n(f.hhea.ascent), descent: n(-f.hhea.descent), x: ink.x?.[3] ?? 0.5, cap: ink.H?.[3] ?? 0.7, advance, ink };
}
/** Measurements of every installed font file. They are kept between runs, because opening each file takes a few seconds. */
export async function faces(): Promise<Face[]> {
  const cache = path.join(CACHE_DIR, 'fonts', `${sha(Buffer.concat([await fsp.readFile(LIST), Buffer.from(`3${FONTS_DIR}`)])).slice(0, 16)}.json`); const saved = await fsp.readFile(cache, 'utf8').then((t) => JSON.parse(t) as Face[]).catch(() => null); if (saved) return saved;
  const out: Face[] = []; let whole = true;
  for (const p of pinned().families) for (const w of Object.keys(p.files)) { const file = path.join(FONTS_DIR, idOf(p), `${w}.woff2`); if (fs.existsSync(file)) out.push(measure(p, Number(w), file)); else whole = false; }
  if (whole) { await fsp.mkdir(path.dirname(cache), { recursive: true }); await fsp.writeFile(cache, JSON.stringify(out)); } return out;
}
