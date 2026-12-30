/** Finds where the words of a link could lead: another page of the import, or a section of a page. */
export interface Place { page: string; words: string[]; id: string | null }

const FILLER = new Set(['our', 'the', 'us', 'a', 'an', 'to', 'of', 'and', 'for', 'see', 'view', 'all', 'more', 'your', 'my', 'we', 'you', 'in', 'on', 'read', 'learn', 'get', 'go']);
/** Words without their endings, so that "Pricing" also finds "Prices". */
export const stems = (s: string): string[] => (s.toLowerCase().match(/[\p{L}\p{N}]+/gu) ?? []).filter((w) => !FILLER.has(w)).map((w) => (w.length > 4 ? w.replace(/(ings?|ies|es|ed|s|e|y)$/, '') : w.replace(/s$/, '')));
const EMAIL = /^[\w.+-]+@[\w-]+(\.[\w-]+)+$/;
const PHONE = /^\+?[\d\s().-]{7,}$/;
export const isEmail = (t: string): boolean => EMAIL.test(t.trim());
export const isPhone = (t: string): boolean => PHONE.test(t.trim()) && t.replace(/\D/g, '').length >= 7;

/** The best place for a link, or null. A page wins over a section, and a section of the same page over one of another page. */
export function placeOf(text: string, places: Place[], from: string): Place | null {
  const want = stems(text); if (!want.length) return null; let best: Place | null = null; let top = 0;
  for (const p of places) {
    if (!p.words.length || (p.id === null && p.page === from && want.length !== p.words.length)) continue; const hit = want.filter((w) => p.words.includes(w)).length; if (!hit) continue; const full = hit === want.length; const back = hit === p.words.length; if (!full && !back) continue;
    // "Work" finds "Recent work", but a long heading that only happens to hold the word does not count.
    if (!back && p.words.length > want.length + 3) continue; const score = (full && back ? 4 : full ? 2 : 1) + (p.id === null ? 1.5 : 0) + (p.page === from ? 0.5 : 0) - Math.abs(p.words.length - want.length) * 0.1; if (score > top) { top = score; best = p; }
  }
  return best;
}
