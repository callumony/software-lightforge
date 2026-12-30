/** The owner's changes to the design's colours. The app and the build both use this, so it needs no Node modules. */
import type { PaletteChange } from '../../contracts/types.ts';

export interface PaletteColor { slug: string; name: string; color: string }

const own = <T>(o: Record<string, T>, k: string): T | undefined => (Object.hasOwn(o, k) ? o[k] : undefined);

/** Colours after the changes. `target` tells which colour a slug stands for now: itself, or the one that took its place. */
export function applyPalette(design: PaletteColor[], change: PaletteChange | null | undefined): { colors: PaletteColor[]; target: (slug: string) => string } {
  if (!change) return { colors: design, target: (s) => s };
  const known = new Set([...design, ...change.added].map((c) => c.slug));
  const target = (slug: string): string => {
    const seen = new Set<string>(); let at = slug;
    for (let to = own(change.removed, at); to !== undefined && !seen.has(at); to = own(change.removed, at)) { seen.add(at); at = to; }
    // The design may have changed since. A colour whose replacement is gone stays, because its text or area would vanish.
    return known.has(at) && own(change.removed, at) === undefined ? at : slug;
  };
  const colors = [...design.map((c) => ({ ...c, ...own(change.changed, c.slug) })), ...change.added].filter((c) => target(c.slug) === c.slug);
  return { colors, target };
}

/** Null when nothing differs from the design, so an untouched project stays untouched. */
export const tidyPalette = (c: PaletteChange): PaletteChange | null => {
  const changed = Object.fromEntries(Object.entries(c.changed).filter(([, x]) => x.name !== undefined || x.color !== undefined));
  return Object.keys(changed).length || c.added.length || Object.keys(c.removed).length ? { ...c, changed } : null;
};

const SLUG = /^[a-z0-9-]{1,80}$/;
const isName = (v: unknown): boolean => typeof v === 'string' && v.trim().length > 0 && v.length <= 80 && !/[\r\n<>]|\*\//.test(v);
const isColor = (v: unknown): boolean => typeof v === 'string' && /^#([0-9a-f]{6}|[0-9a-f]{8})$/i.test(v);
const isRecord = (v: unknown): v is Record<string, unknown> => Boolean(v) && typeof v === 'object' && !Array.isArray(v);

/** Whether a value from outside is a complete, safe set of changes. The colours end up in CSS. */
export function isPalette(v: unknown): v is PaletteChange {
  if (!isRecord(v) || !isRecord(v.changed) || !isRecord(v.removed) || !Array.isArray(v.added) || v.added.length > 60) return false;
  const changed = Object.entries(v.changed); const removed = Object.entries(v.removed);
  return changed.length <= 200 && removed.length <= 200
    && changed.every(([k, x]) => SLUG.test(k) && isRecord(x) && (x.name === undefined || isName(x.name)) && (x.color === undefined || isColor(x.color)))
    && removed.every(([k, to]) => SLUG.test(k) && typeof to === 'string' && SLUG.test(to) && k !== to)
    && v.added.every((x) => isRecord(x) && typeof x.slug === 'string' && SLUG.test(x.slug) && isName(x.name) && isColor(x.color));
}
