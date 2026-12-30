/** Works out the largest width at which the pages can show a picture, so that no pixels are stored that nobody sees. */
import type { Site } from '../model/site.ts';
import { attr, descendants, parentEl, type Element } from '../model/dom.ts';
import type { Cascade } from '../styles/css.ts';

const VIEWS = [768, 1280, 1920];
/** Uses that need a certain size whatever the layout is. Uses that are not listed have no limit. */
const NEEDS: Record<string, number> = { img: 0, logo: 0, favicon: 512, 'social image': 1200 };

const px = (v: string): number | null => { const m = /^([\d.]+)(px|rem)$/.exec(v.trim()); return m ? Number(m[1]) * (m[2] === 'rem' ? 16 : 1) : null; };
/** The upper limit in a width, also inside min(). Null when it depends on something else. */
const limit = (v: string | undefined): number | null => { if (!v) return null; const one = px(v); if (one !== null) return one; const m = /^min\(([^()]*)\)$/.exec(v.trim()); const all = m ? m[1]!.split(',').map(px).filter((x) => x !== null) : []; return all.length ? Math.min(...all) : null; };

function shownWidth(img: Element, c: Cascade, natural: { width: number; height: number }): number | null {
  const own = c.own(img); const width = c.get(img, 'width'); const max = c.get(img, 'max-width'); const given = Number(attr(img, 'width')) || null;
  const fixed = limit(width) ?? (width === undefined || width === 'auto' ? given : null); const fluid = /%/.test(width ?? '') || /%/.test(max ?? '');
  // Without a rule that ties it to its container, a picture shows at its full size.
  if (fixed === null && !fluid) return null;
  let best = Math.min(c.width, fixed ?? Infinity, limit(max) ?? Infinity);
  for (let x: Element | null = img; x && x.name !== 'body'; x = parentEl(x)) {
    const o = c.own(x); if (x !== img) best = Math.min(best, limit(c.get(x, 'width')) ?? Infinity, limit(c.get(x, 'max-width')) ?? Infinity);
    // From here on the element can be wider than what surrounds it.
    if (/absolute|fixed/.test(c.get(x, 'position') ?? '') || /v[wi]|max-content/.test(`${c.get(x, 'width') ?? ''}${c.get(x, 'min-width') ?? ''}`) || o.has('transform') || o.has('scale') || o.has('zoom') || ['margin-left', 'margin-right', 'margin-inline'].some((m) => /-\s*[\d.]|calc/.test(c.get(x!, m) ?? ''))) break;
  }
  if (/cover|none|scale-down/.test(c.get(img, 'object-fit') ?? '') || own.has('height') && !/auto/.test(c.get(img, 'height') ?? '')) {
    // A cropped picture can be drawn wider than its box.
    const ratio = natural.width / natural.height; const tall = px(c.get(img, 'height') ?? ''); const shape = /^([\d.]+)(?:\s*\/\s*([\d.]+))?$/.exec((c.get(img, 'aspect-ratio') ?? '').trim());
    if (tall !== null) best = Math.max(best, tall * ratio); else if (shape) best = Math.max(best, (best / (Number(shape[1]) / Number(shape[2] ?? 1))) * ratio); else return null;
  }
  return best;
}

/** Widths in screen pixels by picture key. A picture that is missing here has no known limit. */
export function layoutWidths(site: Site): Map<string, number> {
  const out = new Map<string, number>(); const open = new Set<string>();
  for (const a of site.assets.values()) { const need = a.consumers.map((c) => NEEDS[c.via]); if (!a.width || !a.height || need.some((n) => n === undefined)) open.add(a.key); else out.set(a.key, Math.max(0, ...need as number[])); }
  const used = new Set<string>();
  for (const p of site.pages) for (const e of descendants(p.doc)) {
    if (e.name !== 'img') continue; const a = site.locate(attr(e, 'src') ?? '', p.file); if (!a || open.has(a.key)) continue; used.add(a.key);
    for (const v of VIEWS) { const w = shownWidth(e, site.cascade(p, v), { width: a.width!, height: a.height! }); if (w === null || !Number.isFinite(w)) { open.add(a.key); break; } out.set(a.key, Math.max(out.get(a.key) ?? 0, w)); }
  }
  for (const [k, w] of out) if (open.has(k) || (!used.has(k) && !w)) out.delete(k);
  return out;
}
