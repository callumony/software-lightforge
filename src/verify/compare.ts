/** Rendered comparison of the source and the WordPress page: pixels, element geometry, text lines and overflow. */
import fs from 'node:fs/promises';
import path from 'node:path';
import pixelmatch from 'pixelmatch';
import type { Browser, BrowserContext, Page } from 'playwright';
import sharp from 'sharp';
import type { Within } from '../core/mapping/map.ts';
import { pool } from '../core/images/optimize.ts';
import { blockExternal, inContext } from './browser.ts';

export interface NodeBox { cut: boolean; x: number; y: number; w: number; h: number; lines: number; text: string; visible: boolean; clipped: boolean; broken: boolean; color: string; background: string; font: string }
export interface GeometryIssue { node: string; kind: 'missing' | 'moved' | 'size' | 'lines' | 'text' | 'clipped' | 'visibility' | 'color' | 'background' | 'font' | 'image'; detail: string }
export interface CompareResult { page: string; width: number; changed: number; heights: [number, number]; overflow: [number, number]; issues: GeometryIssue[]; files: { source: string; wp: string; diff: string }; status: 'pass' | 'review' | 'fail' }
export const WIDTHS = [360, 390, 768, 1024, 1440, 1920];
export const THRESHOLD = 0.005;
export const TOLERANCE = 2;

async function settle(page: Page): Promise<void> {
  await page.addStyleTag({ content: '*,*::before,*::after{animation:none!important;transition:none!important;caret-color:transparent!important}html{scroll-behavior:auto!important}' }).catch(() => undefined);
  await page.evaluate(async () => {
    const frame = (): Promise<void> => new Promise((r) => { requestAnimationFrame(() => r()); });
    // Lazy images load as a visitor reaches them. Changing their loading attribute would restart the request.
    for (let y = 0; y < document.documentElement.scrollHeight; y += innerHeight) { scrollTo(0, y); await frame(); await frame(); }
    const end = Date.now() + 15000;
    while ([...document.images].some((i) => !i.complete) && Date.now() < end) await new Promise((r) => { setTimeout(r, 50); });
    await Promise.all([...document.images].map((i) => i.decode().catch(() => undefined)));
    await document.fonts.ready;
    scrollTo(0, 0);
    await frame(); await frame();
  });
}

/** Measures each marked element. `within` finds elements that WordPress renders inside another element's block. */
function boxes(page: Page, within: [string, Within][]): Promise<Record<string, NodeBox>> {
  return page.evaluate((map) => {
    const found = new Map<string, Element>();
    for (const e of document.querySelectorAll<HTMLElement>('[data-lf-node]')) if (!found.has(e.dataset.lfNode!)) found.set(e.dataset.lfNode!, e);
    const blocks = new Map(found);
    for (const [id, w] of map) {
      const host = w.block ? blocks.get(w.block) : document.body;
      const e = host ? [...(host.matches(w.selector) ? [host] : []), ...host.querySelectorAll(w.selector)][w.index] : undefined;
      if (e) found.set(id, e); else if (!blocks.has(id)) found.delete(id);
    }
    const solid = (e: Element | null): string => { for (let x = e; x; x = x.parentElement) { const s = getComputedStyle(x); if (s.backgroundImage !== 'none') return 'image'; if (!/, 0\)$|transparent/.test(s.backgroundColor)) return s.backgroundColor; } return 'rgb(255, 255, 255)'; };
    const out: Record<string, NodeBox> = {};
    for (const [id, e] of found) {
      const r = e.getBoundingClientRect();
      const range = document.createRange(); range.selectNodeContents(e);
      const walk = document.createTreeWalker(e, NodeFilter.SHOW_TEXT);
      let first = walk.nextNode();
      while (first && !first.textContent!.trim()) first = walk.nextNode();
      const own = Boolean(first) && (first!.parentElement === e || !e.querySelector('div,p,ul,ol,table,section,article,h1,h2,h3,h4,h5,h6,figure,button,select'));
      const bottoms = own ? [...range.getClientRects()].filter((x) => x.width > 1).map((x) => x.bottom).sort((a, b) => a - b) : [];
      const lines = bottoms.reduce((n, y, i) => (i === 0 || y - bottoms[i - 1]! > 7 ? n + 1 : n), 0);
      const cs = getComputedStyle(e);
      const ts = own ? getComputedStyle(first!.parentElement!) : null;
      const shown = (x: Element | null): boolean => { for (let y = x; y; y = y.parentElement) if (getComputedStyle(y).opacity === '0') return false; return true; };
      out[id] = {
        // The owner cut this section in two, so its box is only the first half. The pixels still have to match.
        cut: e.classList.contains('lf-cut-bottom'),
        x: r.x + scrollX, y: r.y + scrollY, w: r.width, h: r.height, lines, text: own ? (e as HTMLElement).innerText.replace(/\s+/g, ' ').trim() : '',
        visible: r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && shown(e),
        clipped: cs.overflow !== 'visible' && cs.textOverflow !== 'ellipsis' && !['INPUT', 'TEXTAREA', 'SELECT'].includes(e.tagName) && (e.scrollWidth > e.clientWidth + 1 || e.scrollHeight > e.clientHeight + 1),
        broken: [e, ...e.querySelectorAll('img')].some((i) => i instanceof HTMLImageElement && i.naturalWidth === 0),
        color: ts ? ts.color : '', background: solid(e), font: ts ? `${ts.fontFamily.split(',')[0]!.replace(/["']/g, '').toLowerCase()} ${ts.fontWeight} ${ts.fontStyle} ${parseFloat(ts.fontSize).toFixed(1)} ${ts.textDecorationLine} ${ts.textTransform} ${ts.letterSpacing}` : '',
      };
    }
    return out;
  }, within);
}

const rgb = (c: string): number[] => (c.match(/[\d.]+/g) ?? []).map(Number);
const sameColor = (a: string, b: string): boolean => { const x = rgb(a); const y = rgb(b); return a === b || (x.length >= 3 && y.length >= 3 && [0, 1, 2].every((i) => Math.abs(x[i]! - y[i]!) <= 3) && Math.abs((x[3] ?? 1) - (y[3] ?? 1)) < 0.02); };

function geometry(a: Record<string, NodeBox>, b: Record<string, NodeBox>, skip: Set<string>): GeometryIssue[] {
  const out: GeometryIssue[] = [];
  for (const [node, s] of Object.entries(a)) {
    if (skip.has(node)) continue;
    const w = b[node];
    if (!w) { if (s.visible) out.push({ node, kind: 'missing', detail: s.text.slice(0, 80) }); continue; }
    if (s.visible !== w.visible) { out.push({ node, kind: 'visibility', detail: `source ${s.visible ? 'shown' : 'hidden'}, WordPress ${w.visible ? 'shown' : 'hidden'}` }); continue; }
    if (!s.visible) continue;
    const off = (k: 'x' | 'y' | 'w' | 'h'): boolean => Math.abs(s[k] - w[k]) > TOLERANCE;
    const f = (n: number): string => n.toFixed(1);
    if (off('x') || off('y')) out.push({ node, kind: 'moved', detail: `${f(s.x)},${f(s.y)} to ${f(w.x)},${f(w.y)}` });
    if (off('w') || (off('h') && !w.cut)) out.push({ node, kind: 'size', detail: `${f(s.w)}x${f(s.h)} to ${f(w.w)}x${f(w.h)}` });
    if (s.lines && w.lines && s.lines !== w.lines) out.push({ node, kind: 'lines', detail: `${s.lines} to ${w.lines} lines` });
    if (s.text && w.text && s.text !== w.text) out.push({ node, kind: 'text', detail: `"${s.text.slice(0, 60)}" to "${w.text.slice(0, 60)}"` });
    // Pixel share alone would pass small text that has become unreadable.
    if (s.color && w.color && !sameColor(s.color, w.color)) out.push({ node, kind: 'color', detail: `${s.color} to ${w.color}` });
    if (!sameColor(s.background, w.background)) out.push({ node, kind: 'background', detail: `${s.background} to ${w.background}` });
    if (s.font && w.font && s.font !== w.font) out.push({ node, kind: 'font', detail: `${s.font} to ${w.font}` });
    if (w.broken && !s.broken) out.push({ node, kind: 'image', detail: 'The image did not load' });
    if (w.clipped && !s.clipped) out.push({ node, kind: 'clipped', detail: 'Content is cut off' });
  }
  return out;
}

async function diff(a: Buffer, b: Buffer, file: string): Promise<number> {
  const [ma, mb] = await Promise.all([sharp(a).metadata(), sharp(b).metadata()]);
  const width = Math.max(ma.width!, mb.width!); const height = Math.max(ma.height!, mb.height!);
  const raw = (x: Buffer, m: { width?: number; height?: number }): Promise<Buffer> => sharp(x).ensureAlpha().extend({ right: width - m.width!, bottom: height - m.height!, background: { r: 255, g: 0, b: 255, alpha: 1 } }).raw().toBuffer();
  const [ra, rb] = await Promise.all([raw(a, ma), raw(b, mb)]);
  const out = new Uint8Array(width * height * 4);
  const n = pixelmatch(new Uint8Array(ra), new Uint8Array(rb), out, width, height, { threshold: 0.1 });
  await sharp(Buffer.from(out.buffer), { raw: { width, height, channels: 4 } }).webp({ quality: 80 }).toFile(file);
  return n / (width * height);
}

export interface CompareTarget { key: string; source: string; wp: string }

export async function compare(browser: Browser, targets: CompareTarget[], widths: number[], outDir: string, within: Map<string, Within>, skip = new Set<string>(), limit = 3, o: { signal?: AbortSignal; onProgress?: (done: number, total: number) => void } = {}): Promise<CompareResult[]> {
  await fs.mkdir(outDir, { recursive: true });
  const shoot = async (ctx: BrowserContext, url: string, map: [string, Within][]): Promise<{ png: Buffer; boxes: Record<string, NodeBox>; overflow: number }> => {
    const page = await ctx.newPage();
    try {
      const res = await page.goto(url, { waitUntil: 'load' });
      if (!res?.ok()) throw new Error(`${url} returned ${res?.status()}`);
      await settle(page);
      return { boxes: await boxes(page, map), overflow: await page.evaluate(() => document.documentElement.scrollWidth - innerWidth), png: await page.screenshot({ fullPage: true }) };
    } finally { await page.close(); }
  };
  const list = targets.flatMap((t) => widths.map((width) => ({ t, width }))); let done = 0;
  return pool(list, limit, async ({ t, width }) => {
    o.signal?.throwIfAborted();
    const ctx = await browser.newContext({ viewport: { width, height: 900 }, reducedMotion: 'reduce', deviceScaleFactor: 1 });
    return inContext<CompareResult>(ctx, o.signal, async () => {
      await blockExternal(ctx);
      // Only elements of this page are compared, so only those are looked up.
      const s = await shoot(ctx, t.source, []); const w = await shoot(ctx, t.wp, [...within].filter(([id]) => id in s.boxes));
      const files = Object.fromEntries(['source', 'wp', 'diff'].map((k) => [k, path.join(outDir, `${t.key}-${width}-${k}.webp`)])) as CompareResult['files'];
      await Promise.all([sharp(s.png).webp({ quality: 85 }).toFile(files.source), sharp(w.png).webp({ quality: 85 }).toFile(files.wp)]);
      const changed = await diff(s.png, w.png, files.diff);
      const issues = geometry(s.boxes, w.boxes, skip);
      // Element positions let the app highlight the same element in both pictures.
      const slim = (b: Record<string, NodeBox>): Record<string, number[]> => Object.fromEntries(Object.entries(b).filter(([, x]) => x.visible).map(([k, x]) => [k, [x.x, x.y, x.w, x.h].map(Math.round)]));
      await fs.writeFile(path.join(outDir, `${t.key}-${width}-boxes.json`), JSON.stringify({ source: slim(s.boxes), wp: slim(w.boxes) }));
      const overflow: [number, number] = [s.overflow, w.overflow];
      const fail = issues.length > 0 || w.overflow > Math.max(0, s.overflow);
      return { page: t.key, width, changed, heights: [(await sharp(s.png).metadata()).height!, (await sharp(w.png).metadata()).height!], overflow, issues, files, status: fail ? 'fail' : changed > THRESHOLD ? 'review' : 'pass' };
    }).finally(() => { if (!o.signal?.aborted) o.onProgress?.(++done, list.length); });
  });
}
