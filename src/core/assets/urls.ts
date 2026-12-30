/** URL classification and resolution against the owning document or stylesheet. */
import path from 'node:path';

export type Resolved =
  | { type: 'local'; path: string; query: string; hash: string }
  | { type: 'anchor'; hash: string }
  | { type: 'external'; url: string }
  | { type: 'scheme'; url: string; scheme: string }
  | { type: 'data'; mime: string }
  | { type: 'unsafe'; url: string }
  | { type: 'empty' };

const posix = path.posix;

/** `origin` lets absolute links to the site's own domain resolve locally. */
export function resolveUrl(raw: string, owner: string, base: string | null = null, origin: string | null = null): Resolved {
  let url = raw.replace(/[\u0000-\u0020]+/g, (m) => (m.includes(' ') ? ' ' : '')).trim();
  if (!url) return { type: 'empty' };
  if (url.startsWith('#')) return { type: 'anchor', hash: url.slice(1) };
  const scheme = /^([a-z][a-z0-9+.-]*):/i.exec(url)?.[1]?.toLowerCase();
  if (scheme === 'data') return { type: 'data', mime: /^data:([^;,]+)/i.exec(url)?.[1] ?? 'text/plain' };
  if (scheme === 'http' || scheme === 'https' || url.startsWith('//')) {
    try {
      const u = new URL(url.startsWith('//') ? `https:${url}` : url);
      if (origin && u.host === new URL(origin).host) url = u.pathname + u.search + u.hash;
      else return { type: 'external', url: u.href };
    } catch { return { type: 'unsafe', url }; }
  } else if (scheme) return ['mailto', 'tel', 'sms', 'geo', 'whatsapp'].includes(scheme) ? { type: 'scheme', url, scheme } : { type: 'unsafe', url };
  const m = /^([^?#]*)(\?[^#]*)?(?:#(.*))?$/s.exec(url)!;
  let p = m[1]!;
  try { p = decodeURIComponent(p); } catch { /* keep the literal text */ }
  const root = (base ?? '').replace(/^\/|\/$/g, '');
  const joined = p.startsWith('/') ? posix.normalize(posix.join(root, p)) : p === '' ? owner : posix.normalize(posix.join(posix.dirname(owner), p));
  if (joined.startsWith('..')) return { type: 'unsafe', url };
  return { type: 'local', path: joined === '.' ? '' : joined.replace(/^\//, ''), query: m[2] ?? '', hash: m[3] ?? '' };
}

/** Finds the project file a local path refers to, trying directory indexes, extensionless pages and case differences. */
export function matchFile(p: string, files: Set<string>, lower: Map<string, string>): { file: string; caseMismatch: boolean } | null {
  const c = p.replace(/\/$/, '');
  for (const t of [p, `${c}/index.html`, `${c}/index.htm`, `${c}.html`, ...(c === '' ? ['index.html', 'index.htm'] : [])]) {
    const k = t.replace(/^\//, '');
    if (files.has(k)) return { file: k, caseMismatch: false };
    const l = lower.get(k.toLowerCase());
    if (l) return { file: l, caseMismatch: true };
  }
  return null;
}

/** Splits a srcset the way browsers do: an address may contain commas, but not spaces. */
export function parseSrcset(v: string): { url: string; descriptor: string }[] {
  const out: { url: string; descriptor: string }[] = []; let i = 0;
  const skip = (test: (c: string) => boolean): number => { const from = i; while (i < v.length && test(v[i]!)) i++; return from; };
  const space = (c: string): boolean => c === ' ' || c === '\n' || c === '\t' || c === '\r' || c === '\f';
  while (i < v.length) {
    skip((c) => space(c) || c === ','); if (i >= v.length) break;
    let url = v.slice(skip((c) => !space(c)), i); let descriptor = ''; let end = url.length; while (url[end - 1] === ',') end--;
    if (end < url.length) url = url.slice(0, end); else descriptor = v.slice(skip((c) => c !== ','), i).trim();
    out.push({ url, descriptor: /^[\d.]+[wxh]$/.test(descriptor) ? descriptor : '' });
  }
  return out;
}

/** The full web address in a reference, without its fragment. Null for relative and other references. */
export function webAddress(raw: string): URL | null {
  const t = raw.replace(/[\u0000-\u001f]+/g, '').trim();
  if (!/^(https?:)?\/\//i.test(t)) return null;
  try { const u = new URL(t.startsWith('//') ? `https:${t}` : t); u.hash = ''; return u; } catch { return null; }
}
