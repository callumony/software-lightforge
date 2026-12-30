/** Turns pictures of web pages into a responsive HTML draft. Text is recognised, layout, colors and fonts are measured, and everything uncertain is reported. Nothing leaves this computer. */
import path from 'node:path';
import fs from 'node:fs/promises';
import sharp from 'sharp';
import type { Finding } from '../contracts/types.ts';
import { LIMITS } from '../core/intake/limits.ts';
import { faces, licenseFile, STAND_IN, type Face } from './fontset.ts';
import { dress, each, joined, refit, textOf, type Leaf } from './looks.ts';
import { contrast, distanceOf, dominant, hex, Palette, photosIn, type Use } from './palette.ts';
import { Pictures } from './pictures.ts';
import { openReader, type Words } from './read.ts';
import { bottom, joinPictures, mode, near, px, right, sections, type Raster, type Rgb, type Section } from './segment.ts';
import { matchFonts, type Choice } from './typeface.ts';
import { isEmpty, Sheet, Writer, type Page } from './write.ts';

export interface DraftOptions { signal?: AbortSignal; onProgress?: (stage: string, done: number, total: number) => void }
export interface Draft { files: string[]; findings: Finding[]; pages: { file: string; from: string; width: number; words: number }[]; fonts: { body: Choice | null; heading: Choice | null } }

const slugOf = (s: string): string => s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'page';
const some = (b: Leaf, f: (b: Leaf) => boolean): boolean => f(b) || b.children.some((c) => some(c, f));
const isHome = (f: string): boolean => /^(home|index|front|start|landing)/i.test(path.basename(f));

/** Is this a compressed photo of a page? Then even areas are not perfectly even. */
function noisy(r: Raster): boolean { let odd = 0; let n = 0; for (let y = 2; y < r.h; y += 7) for (let x = 2; x < Math.min(r.w - 2, 40); x += 3) { const a = px(r, x, y); const b = px(r, x + 1, y); n++; if (!near(a, b, 0) && near(a, b, 12)) odd++; } return n > 0 && odd / n > 0.08; }

/** Splits a paragraph from its heading when both were found as one block of lines. */
function splitSizes(b: Leaf): Leaf[] {
  const w = b.words; if (!w || w.lines.length < 2 || b.list) return [b]; const groups: Words['lines'][] = [];
  for (const l of w.lines) { const g = groups.at(-1); const s = g ? g.reduce((a, x) => a + x.size, 0) / g.length : 0; if (g && Math.max(s, l.size) / Math.min(s, l.size) < 1.17) g.push(l); else groups.push([l]); }
  if (groups.length < 2 || groups.length > 4) return [b];
  // The parts can have different colors. Each one gets the color of its longest word, unless that is only a paler shade of the color of the whole text.
  const own = (lines: Words['lines']): Rgb => { const c = lines.flatMap((l) => l.words).filter((x) => x.color).sort((a, x) => x.text.length - a.text.length)[0]?.color; return c && distanceOf(c, w.color) > 0.06 ? c : w.color; };
  return groups.map((lines) => { const x = Math.min(...lines.map((l) => l.box.x)); const y = lines[0]!.box.y; const size = lines.reduce((a, l) => a + l.size, 0) / lines.length; return { ...b, box: { x, y, w: Math.max(...lines.map((l) => right(l.box))) - x, h: bottom(lines.at(-1)!.box) - y }, words: { ...w, color: own(lines), lines, size, bold: w.bold || size > w.size * 1.1 } }; });
}

const BULLET = /^[«•·*●▪◦©¢e+-]$/;
/** A list of short points: every line, or the first line of every point, starts with the same mark. The marks are taken off, because the list draws its own. */
function points(b: Leaf): void {
  const l = b.words?.lines ?? []; if (l.length < 2 || !l[0]!.words[0] || !BULLET.test(l[0]!.words[0].text) || l[0]!.words.length < 2) return; const starts = l.map((x) => BULLET.test(x.words[0]?.text ?? '') && x.words.length > 1); if (starts.filter(Boolean).length < 2) return;
  const list: NonNullable<Leaf['list']> = []; l.forEach((x, i) => { if (starts[i]) { x.words = x.words.slice(1); x.text = x.text.replace(/^\S+\s+/, ''); const from = Math.round(x.words[0]!.from) || x.box.x; x.box = { ...x.box, w: right(x.box) - from, x: from }; list.push({ text: x.text, first: i }); } else list.at(-1)!.text += ` ${x.text}`; }); b.list = list;
}

/** Decides what each measured block is once its text is known. */
function settle(b: Leaf): Leaf | null {
  b.children = b.children.map(settle).filter((x) => x !== null).flatMap((c) => { const l = splitSizes(c); return l.length < 2 || b.kind === 'stack' || b.kind === 'surface' ? l : [{ ...c, kind: 'stack' as const, words: undefined, children: l } as unknown as Leaf]; });
  if (b.kind === 'text') { if (b.words && !(textOf(b).length < 2 && b.box.w < 16 && b.box.h < 14) && b.words.confidence >= 45 && /[\p{L}\p{N}]/u.test(textOf(b))) { points(b); return b; } delete b.words; return b.box.w > 5 && b.box.h > 4 ? { ...b, kind: 'image' } : null; }
  const words = some(b, (x) => Boolean(x.words));
  if (b.kind === 'surface') { if (words) return b; if (isEmpty(b)) return { ...b, children: [] }; return b.box.w > 20 && b.box.h > 20 ? { ...b, kind: 'image', children: [] } : null; }
  if (b.kind === 'image' || b.kind === 'line') return b;
  if (!b.children.length) return null; if (b.children.length === 1) return b.children[0]!;
  if (!words && b.children.every((c) => c.kind === 'image') && !b.children.every((c) => c.box.w > 90 && c.box.h > 60)) return { ...b, kind: 'image', children: [] };
  return b;
}

/** The color of a text with a few words in another color is the color of most of its words. */
function plainColor(b: Leaf): void {
  const w = b.words; if (!w) return; const l = w.lines.flatMap((x) => x.words).filter((x) => x.color && x.text.length > 2); if (l.length < 3) return; const groups: { rgb: Rgb; n: number }[] = [];
  for (const x of l) { const g = groups.find((q) => distanceOf(q.rgb, x.color!) < 0.09); if (g) g.n += x.text.length; else groups.push({ rgb: x.color!, n: x.text.length }); } groups.sort((a, c) => c.n - a.n);
  // Words that stand out are usually in the middle or at one end. A text that starts and ends in one color has that color.
  const at = (x: { color?: Rgb }): { rgb: Rgb; n: number } => groups.find((q) => distanceOf(q.rgb, x.color!) < 0.09)!; const outer = at(l[0]!); if (groups.length === 2 && outer === at(l.at(-1)!) && outer.n > groups[0]!.n * 0.3) w.color = outer.rgb; else if (groups.length > 1 && !w.sure) w.color = groups[0]!.rgb; if (groups.length === 1) for (const x of l) delete x.color;
}

/** Cards next to each other use the same styles, so small differences in measurement are evened out. */
function matchPeers(b: Leaf): void {
  b.children.forEach(matchPeers); if ((b.kind !== 'row' && b.kind !== 'grid') || b.children.length < 2) return;
  const cells = b.children.map((c) => { const l: Leaf[] = []; each(c, (x) => { if (x.words) l.push(x); }); return l; }).filter((l) => l.length);
  for (let i = 0; cells.some((l) => l[i]); i++) {
    const l = cells.map((x) => x[i]?.words).filter((x) => x !== undefined); const size = l.map((x) => x.size).sort((x, y) => x - y)[l.length >> 1]!; const same = l.filter((x) => Math.max(x.size, size) / Math.min(x.size, size) < 1.2); const color = same.find((x) => same.filter((y) => near(y.color, x.color, 14)).length * 2 >= same.length)?.color;
    for (const x of same) { x.size = size; if (color && near(x.color, color, 24)) x.color = color; }
  }
}
/** Lines that were found one by one but follow each other like the lines of one paragraph. */
function joinLines(b: Leaf): void {
  b.children.forEach(joinLines); if (b.kind !== 'stack' && b.kind !== 'surface') return; const out: Leaf[] = [];
  for (const c of b.children) {
    const p = out.at(-1); const a = p?.look; const k = c.look; const last = p?.words?.lines.at(-1); const next = c.words?.lines[0];
    if (p && a && k && last && next && !p.list && !c.list && !p.words!.underline && !c.words!.underline && a.size === k.size && a.weight === k.weight && a.family === k.family && distanceOf(a.color, k.color) < 0.05 && Math.abs(c.box.y - bottom(p.box)) < 3 && (Math.abs(p.box.x - c.box.x) < 4 || Math.abs(p.box.x + p.box.w / 2 - c.box.x - c.box.w / 2) < 4)) {
      const room = last.box.w + k.size * 0.24 + ((next.words[0]?.to ?? 0) - (next.words[0]?.from ?? 0)); p.words = { ...p.words!, lines: [...p.words!.lines, ...c.words!.lines] }; p.wrap = { widest: Math.max(p.wrap!.widest, c.wrap!.widest), limit: Math.min(p.wrap!.limit, c.wrap!.limit, room) }; p.box = joined(p.box, c.box);
    } else out.push(c);
  }
  b.children = out;
}

const leavesOf = (pages: Page[]): Leaf[] => { const l: Leaf[] = []; for (const p of pages) for (const s of p.sections) if (s.content) each(s.content, (b) => l.push(b)); return l; };
/** The size of most of the running text. */
function usual(l: { size: number; chars: number }[]): number { const n = new Map<number, number>(); for (const x of l) if (x.size > 12.5 && x.size < 23) { const k = Math.round(x.size); n.set(k, (n.get(k) ?? 0) + x.chars); } return [...n].map(([k]) => ({ k, v: (n.get(k - 1) ?? 0) * 0.6 + n.get(k)! + (n.get(k + 1) ?? 0) * 0.6 })).sort((a, b) => b.v - a.v)[0]?.k ?? 16; }

export async function draftSite(pictures: string[], out: string, o: DraftOptions = {}): Promise<Draft> {
  const findings: Finding[] = []; const add = (code: string, message: string, fix: string, file: string, severity: Finding['severity'] = 'warning'): void => { findings.push({ id: `design:${code}:${file}:${findings.length}`, code, severity, message, fix, file } as Finding); };
  const pages: Page[] = []; const reader = await openReader(); const cuts = new Pictures(out); const uses: Use[] = []; const photos: { rgb: Rgb; weight: number }[] = [];
  try {
    const order = [...pictures].sort((a, b) => Number(isHome(b)) - Number(isHome(a)) || a.localeCompare(b));
    for (const [i, from] of order.entries()) {
      o.signal?.throwIfAborted(); o.onProgress?.('design', i, order.length); const meta = await sharp(from, { limitInputPixels: LIMITS.pixels }).metadata();
      // Pictures from high-resolution screens have two pixels for each one of the design.
      const ratio = meta.width > 1999 && meta.width / 2 <= 1920 ? 2 : 1; const width = Math.round(meta.width / ratio);
      const { data, info } = await sharp(from, { limitInputPixels: LIMITS.pixels }).flatten({ background: '#fff' }).toColourspace('srgb').resize({ width, kernel: 'linear' }).raw().toBuffer({ resolveWithObject: true });
      const raster: Raster = { data, w: info.width, h: info.height }; raster.noisy = meta.format === 'jpeg' || noisy(raster); const list = sections(raster, raster.noisy); const texts: Leaf[] = []; const tree = list.map((s): Omit<Section, 'content'> & { content: Leaf | null } => ({ ...s, content: s.content ? (joinPictures(s.content) as Leaf) : null }));
      for (const s of tree) if (s.content) each(s.content, (b) => { if (b.kind === 'text') texts.push(b); });
      let done = 0; await Promise.all(texts.map(async (b) => { o.signal?.throwIfAborted(); const w = await reader.read(raster, b); if (w) b.words = w; o.onProgress?.('read', ++done, texts.length); }));
      const base = path.basename(from).replace(/\.[^.]+$/, ''); const name = i === 0 ? 'Home' : base.replace(/[-_]+/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
      let file = i === 0 ? 'index.html' : `${slugOf(base)}.html`; for (let n = 2; pages.some((p) => p.file === file); n++) file = `${slugOf(base)}-${n}.html`; const prefix = file.replace('.html', '');
      // Everything that needs the pixels is measured here, so that only one page is held in memory at a time.
      const areas = []; const kept: Page['sections'] = [];
      for (const s of tree) {
        if (s.content) s.content = settle(s.content); if (!s.content && !s.photo) continue; uses.push({ rgb: s.bg, kind: 'page', weight: s.photo ? 0 : s.box.w * s.box.h, sure: true }); const own: Page['sections'][number] = { box: s.box, bg: s.bg, photo: s.photo, content: s.content }; kept.push(own);
        if (s.photo) { own.pic = await cuts.cut(from, ratio, prefix, raster, s.box, s.bg); areas.push(s.box); continue; } areas.push(...photosIn(s.content!)); matchPeers(s.content!); const jobs: Leaf[] = [];
        each(s.content!, (b) => { plainColor(b); if (b.kind === 'image') jobs.push(b); if (b.kind === 'line') b.stroke = along(raster, b.box); if (b.underline) b.stroke = along(raster, b.underline); });
        for (const b of jobs) b.pic = await cuts.cut(from, ratio, prefix, raster, b.box, b.bg);
      }
      if (areas.length) photos.push(...dominant(raster, areas)); pages.push({ file, name, from: path.basename(from), width, height: info.height, sections: kept });
      if (ratio === 2) add('design_scale', `${path.basename(from)} is ${meta.width} pixels wide and was read as a ${width} pixel design`, 'If that is wrong, resize the picture to the real page width and import it again', file, 'info');
      if (width < 700) add('design_mobile', `${path.basename(from)} is only ${width} pixels wide, so the page follows a phone layout`, 'Import a picture of the desktop design for wide screens', file);
    }
  } finally { await reader.close(); }

  const leaves = leavesOf(pages); const texts = leaves.filter((b) => b.words); const size = usual(texts.map((b) => ({ size: b.words!.size, chars: textOf(b).length }))); const set = await faces(); const file0 = pages[0]!.file;
  const typing = await matchFonts(texts.map((b) => b.words!), size, async (d, t) => { o.signal?.throwIfAborted(); o.onProgress?.('design', d, t); await new Promise((ok) => setImmediate(ok)); });
  const face = (family: string, weight: number): Face | null => set.filter((f) => f.family === family).sort((a, b) => Math.abs(a.weight - weight) - Math.abs(b.weight - weight))[0] ?? null;
  dress(texts, typing, size, face); for (const b of texts) b.words!.ink.data = new Uint8Array(0); for (const p of pages) for (const s of p.sections) if (s.content) { joinLines(s.content); refit(s.content); }

  for (const b of leaves) {
    if (b.words) uses.push({ rgb: b.words.color, kind: b.words.underline ? 'link' : (b.look?.size ?? 16) > size * 1.15 ? 'heading' : 'text', weight: textOf(b).length, sure: b.words.sure, on: b.bg });
    if (b.kind === 'surface') uses.push({ rgb: b.bg, kind: b.box.h < 85 && b.box.w < 460 ? 'button' : 'surface', weight: b.box.w * b.box.h, sure: true }); if (b.border) uses.push({ rgb: b.border, kind: 'border', weight: b.box.w, sure: true }); if (b.stroke) uses.push({ rgb: b.stroke, kind: b.kind === 'line' ? 'border' : 'link', weight: b.box.w / 10, sure: true });
    for (const l of b.words?.lines ?? []) for (const w of l.words) if (w.color && distanceOf(w.color, b.words!.color) > 0.09) uses.push({ rgb: w.color, kind: 'label', weight: w.text.length, sure: false, on: b.bg });
  }
  const palette = new Palette(uses, merge(photos)); for (const b of leaves) if (b.look) b.look.color = palette.exact(b.look.color);

  const sheet = new Sheet(palette, set, size, typing.heading && typing.heading.family !== typing.body?.family ? typing.heading.family : null); const make = (page: Page): Writer => new Writer(page, pages, sheet);
  // The first round finds out which styles are used most and what the links ask for. The second round writes the pages.
  for (const p of pages) make(p).page(); sheet.decide(); await fs.mkdir(out, { recursive: true }); const files = [...cuts.files]; const done = pages.map((p) => { const w = make(p); return { p, html: w.page(), w }; });
  for (const { p, html, w } of done) { await fs.writeFile(path.join(out, p.file), `<!doctype html>\n<html lang="en">\n<head>\n<meta charset="utf-8">\n<meta name="viewport" content="width=device-width, initial-scale=1">\n<title>${w.escaped(w.title || p.name)}</title>\n<link rel="stylesheet" href="style.css">\n</head>\n<body>\n${html}\n</body>\n</html>\n`); files.push(p.file); }
  const fonts = sheet.fonts(); if (fonts.length) await fs.mkdir(path.join(out, 'fonts'), { recursive: true });
  for (const f of fonts) { const to = `fonts/${slugOf(f.family)}-${f.weight}.woff2`; await fs.copyFile(f.file, path.join(out, to)); files.push(to); } for (const n of new Set(fonts.map((f) => f.family))) { const to = `fonts/LICENSE-${slugOf(n)}.txt`; await fs.copyFile(licenseFile(n), path.join(out, to)); files.push(to); }
  await fs.writeFile(path.join(out, 'style.css'), sheet.css(fonts)); files.push('style.css');

  // What was measured, and what is only a guess.
  const say = (role: string, c: Choice, weights: number[]): void => {
    const next = c.next.map((n) => `${n.family} ${n.match}%`).join(', '); const twin = STAND_IN[c.family] ? `, which has the measurements of ${STAND_IN[c.family]}` : ''; add('design_font', `${role}: ${c.family}${twin}, is the closest font, with a match of ${c.match}%${c.sure ? '' : '. This is not certain'}. Next: ${next}. Weights used: ${weights.join(', ')}`, c.sure ? 'You can choose another font in WordPress, under Brand kit' : 'Compare the letters with your picture, and choose another font in WordPress, under Brand kit, if you know its name', file0, c.sure ? 'info' : 'warning');
  };
  const weights = (family: string): number[] => fonts.filter((f) => f.family === family).map((f) => f.weight);
  if (typing.body) { const { body, heading } = typing; if (heading && heading.family !== body.family) { say('Running text', body, weights(body.family)); say('Headings', heading, weights(heading.family)); } else say('All text', body, weights(body.family)); } else if (texts.length) add('design_font', set.length ? 'The text was too short to compare fonts, so the page uses system fonts' : 'The bundled fonts are not installed, so the page uses system fonts', set.length ? 'Choose a font in WordPress, under Brand kit' : 'Run: npm run setup. Then import the picture again', file0);
  add('design_palette', `The palette has ${palette.vars.length} colors from the picture: ${palette.vars.map(([n, c]) => `${n.replace('--color-', '')} ${hex(c)}`).join(', ')}${palette.derived.length ? `. The picture shows no color for ${palette.derived.join(' and ')}, so a related shade was added` : ''}`, 'Change, remove or shuffle colors in Customize', file0, 'info');
  const poor = new Map<string, string>(); for (const b of texts) { const k = b.look!; const need = k.size >= 24 || (k.size >= 18.6 && k.weight >= 700) ? 3 : 4.5; const c = contrast(k.color, b.bg); if (c < need - 0.05) poor.set(`${hex(k.color)} on ${hex(b.bg)}`, `${c.toFixed(1)} to 1 instead of ${need} to 1, for example "${textOf(b).slice(0, 40)}"`); }
  for (const [pair, t] of poor) add('design_contrast', `The text color ${pair} is hard to read: ${t}`, 'The color was kept as it is in the picture. Choose a stronger one in Customize', file0);
  for (const { p, w } of done) {
    const c = w.counts; const n = (x: number, one: string, many: string): string => (x === 1 ? `1 ${one}` : `${x} ${many}`); const open = [...new Set(c.links)];
    if (open.length) add('design_links', `${n(open.length, 'link or button has', 'links and buttons have')} no destination that the picture shows: ${open.slice(0, 12).map((t) => `"${t}"`).join(', ')}${open.length > 12 ? ' and more' : ''}`, 'Set each destination in Map', p.file);
    if (c.images) add('design_alt', `${n(c.images, 'picture has', 'pictures have')} no description`, 'Describe each picture in Map, or leave it empty when it is only decoration', p.file);
    if (c.photos) add('design_photo', `${n(c.photos, 'section is', 'sections are')} a picture with everything in it, including its text`, 'Replace it with the original photo and type the text', p.file);
    if (c.fields) add('design_form', `${n(c.fields, 'form field was', 'form fields were')} recognised by shape`, 'Check the type of each field, and which ones are required', p.file);
    if (c.choices) add('design_choices', `${n(c.choices, 'choice list shows', 'choice lists show')} only one choice in the picture`, 'Add the other choices in Map', p.file);
    for (const t of c.unsure.slice(0, 20)) add('design_text', `Check this text: "${t}"`, 'Compare it with your picture and correct it in Map', p.file);
    add('design_draft', `${p.from} became a draft of a responsive page`, 'The layout for phones and tablets is worked out from the picture. Colors on hover and menus that open cannot be seen in a picture. Compare the page with your picture before you continue', p.file, 'info');
  }
  return { files, findings, fonts: { body: typing.body, heading: typing.heading }, pages: pages.map((p) => { let words = 0; for (const s of p.sections) if (s.content) each(s.content, (b) => { words += textOf(b).split(/\s+/).filter(Boolean).length; }); return { file: p.file, from: p.from, width: p.width, words }; }) };
}
/** The most common color along a thin line. */
const along = (r: Raster, b: { x: number; y: number; w: number; h: number }): Rgb => { const l: Rgb[] = []; for (let i = 1; i < 60; i++) l.push(b.w > b.h ? px(r, b.x + Math.round((b.w * i) / 60), b.y + (b.h >> 1)) : px(r, b.x + (b.w >> 1), b.y + Math.round((b.h * i) / 60))); return mode(l).color; };
/** Similar photo colors of all pages together. */
function merge(l: { rgb: Rgb; weight: number }[]): { rgb: Rgb; weight: number }[] { const out: { rgb: Rgb; weight: number }[] = []; for (const x of [...l].sort((a, b) => b.weight - a.weight)) { const m = out.find((y) => distanceOf(x.rgb, y.rgb) < 0.09); if (m) m.weight += x.weight; else out.push({ ...x }); } return out.sort((a, b) => b.weight - a.weight); }
