/** File type rules. The extension must be allowed and the bytes must agree with it. */
import type { AssetKind } from '../../contracts/types.ts';

interface TypeRule { kind: AssetKind; mime: string; check?: (b: Buffer) => boolean }
const starts = (...sigs: (string | number[])[]) => (b: Buffer): boolean =>
  sigs.some((s) => { const sig = typeof s === 'string' ? Buffer.from(s, 'latin1') : Buffer.from(s); return b.subarray(0, sig.length).equals(sig); });
const riff = (tag: string) => (b: Buffer): boolean => b.subarray(0, 4).toString('latin1') === 'RIFF' && b.subarray(8, 12).toString('latin1') === tag;
const ftyp = (...brands: string[]) => (b: Buffer): boolean => b.subarray(4, 8).toString('latin1') === 'ftyp' && (!brands.length || brands.some((x) => b.subarray(8, 32).toString('latin1').includes(x)));

const TEXT = (b: Buffer): boolean => !b.subarray(0, 8192).includes(0) || isUtf16(b);
const isUtf16 = (b: Buffer): boolean => (b[0] === 0xff && b[1] === 0xfe) || (b[0] === 0xfe && b[1] === 0xff);

export const TYPES: Record<string, TypeRule> = {
  html: { kind: 'html', mime: 'text/html', check: TEXT }, htm: { kind: 'html', mime: 'text/html', check: TEXT }, xhtml: { kind: 'html', mime: 'text/html', check: TEXT },
  css: { kind: 'css', mime: 'text/css', check: TEXT }, js: { kind: 'js', mime: 'text/javascript', check: TEXT }, mjs: { kind: 'js', mime: 'text/javascript', check: TEXT },
  json: { kind: 'data', mime: 'application/json', check: TEXT }, webmanifest: { kind: 'data', mime: 'application/manifest+json', check: TEXT }, txt: { kind: 'document', mime: 'text/plain', check: TEXT },
  md: { kind: 'other', mime: 'text/markdown', check: TEXT }, xml: { kind: 'data', mime: 'application/xml', check: TEXT }, map: { kind: 'other', mime: 'application/json', check: TEXT }, vtt: { kind: 'data', mime: 'text/vtt', check: TEXT },
  csv: { kind: 'document', mime: 'text/csv', check: TEXT }, ics: { kind: 'document', mime: 'text/calendar', check: TEXT },
  png: { kind: 'image', mime: 'image/png', check: starts([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]) }, jpg: { kind: 'image', mime: 'image/jpeg', check: starts([0xff, 0xd8, 0xff]) }, jpeg: { kind: 'image', mime: 'image/jpeg', check: starts([0xff, 0xd8, 0xff]) },
  gif: { kind: 'image', mime: 'image/gif', check: starts('GIF87a', 'GIF89a') }, webp: { kind: 'image', mime: 'image/webp', check: riff('WEBP') }, avif: { kind: 'image', mime: 'image/avif', check: ftyp('avif', 'avis') },
  ico: { kind: 'image', mime: 'image/x-icon', check: starts([0, 0, 1, 0]) }, bmp: { kind: 'image', mime: 'image/bmp', check: starts('BM') }, svg: { kind: 'svg', mime: 'image/svg+xml', check: (b) => TEXT(b) && /<svg[\s>]/i.test(b.toString('utf8')) },
  woff2: { kind: 'font', mime: 'font/woff2', check: starts('wOF2') }, woff: { kind: 'font', mime: 'font/woff', check: starts('wOFF') }, ttf: { kind: 'font', mime: 'font/ttf', check: starts([0, 1, 0, 0], 'true') }, otf: { kind: 'font', mime: 'font/otf', check: starts('OTTO') },
  mp4: { kind: 'video', mime: 'video/mp4', check: ftyp() }, m4v: { kind: 'video', mime: 'video/mp4', check: ftyp() }, webm: { kind: 'video', mime: 'video/webm', check: starts([0x1a, 0x45, 0xdf, 0xa3]) }, ogv: { kind: 'video', mime: 'video/ogg', check: starts('OggS') },
  mp3: { kind: 'audio', mime: 'audio/mpeg', check: (b) => starts('ID3')(b) || (b[0] === 0xff && ((b[1] ?? 0) & 0xe0) === 0xe0) }, ogg: { kind: 'audio', mime: 'audio/ogg', check: starts('OggS') }, wav: { kind: 'audio', mime: 'audio/wav', check: riff('WAVE') }, m4a: { kind: 'audio', mime: 'audio/mp4', check: ftyp() },
  pdf: { kind: 'document', mime: 'application/pdf', check: (b) => b.subarray(0, 1024).includes('%PDF-') },
  zip: { kind: 'document', mime: 'application/zip', check: starts([0x50, 0x4b, 3, 4]) }, docx: { kind: 'document', mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', check: starts([0x50, 0x4b, 3, 4]) },
  xlsx: { kind: 'document', mime: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', check: starts([0x50, 0x4b, 3, 4]) }, epub: { kind: 'document', mime: 'application/epub+zip', check: starts([0x50, 0x4b, 3, 4]) },
};

/** Server-side code and executables: never extracted, always reported. */
const EXECUTABLE = new Set(['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar', 'phps', 'asp', 'aspx', 'ashx', 'jsp', 'jspx', 'cfm', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'bat', 'cmd', 'ps1', 'vbs', 'exe', 'dll', 'com', 'scr', 'msi', 'so', 'jar', 'war', 'htaccess', 'htpasswd', 'user.ini', 'lnk', 'hta', 'wasm']);

export function extOf(p: string): string {
  const base = p.slice(p.lastIndexOf('/') + 1).toLowerCase();
  if (base === '.user.ini') return 'user.ini';
  return base.includes('.') ? base.slice(base.lastIndexOf('.') + 1) : '';
}

export function classify(p: string): { ok: true; rule: TypeRule } | { ok: false; reason: string; executable: boolean } {
  const parts = p.slice(p.lastIndexOf('/') + 1).toLowerCase().split('.').slice(1);
  if (parts.some((x) => EXECUTABLE.has(x)) || EXECUTABLE.has(extOf(p))) return { ok: false, reason: 'Server code and executable files are not imported', executable: true };
  const rule = TYPES[extOf(p)];
  return rule ? { ok: true, rule } : { ok: false, reason: `File type .${extOf(p) || '(none)'} is not supported`, executable: false };
}

/** Names the picture format from the bytes alone. A page that only contains a drawing is not a picture. */
export function pictureType(b: Buffer): 'png' | 'jpg' | 'gif' | 'webp' | 'avif' | 'ico' | 'svg' | null {
  for (const x of ['png', 'jpg', 'gif', 'webp', 'avif'] as const) if (TYPES[x]!.check!(b)) return x;
  if (TYPES.ico!.check!(b)) {
    const n = b.length >= 6 ? b.readUInt16LE(4) : 0; if (n < 1 || n > 64 || b.length < 6 + n * 16) return null;
    for (let i = 0; i < n; i++) { const at = 6 + i * 16; if (b.readUInt32LE(at + 8) + b.readUInt32LE(at + 12) > b.length) return null; }
    return 'ico';
  }
  return TEXT(b) && /^<svg[\s>]/i.test(stripProlog(b.toString('utf8')) ?? '') ? 'svg' : null;
}

/** Removes the XML declaration, comments and document type in front of the first element. Null when they are damaged. */
export function stripProlog(s: string): string | null {
  let i = 0; const past = (end: string, from: number): boolean => { const n = s.indexOf(end, from); i = n + end.length; return n >= 0; };
  for (;;) {
    while (i < s.length && /[\s\uFEFF]/.test(s[i]!)) i++;
    if (s.startsWith('<?', i)) { if (!past('?>', i)) return null; }
    else if (s.startsWith('<!--', i)) { if (!past('-->', i + 4)) return null; }
    else if (/^<!doctype/i.test(s.slice(i, i + 9))) {
      const open = s.indexOf('[', i); const close = s.indexOf('>', i); if (close < 0) return null;
      if (open >= 0 && open < close) { const end = s.indexOf(']', open); if (end < 0 || !past('>', end)) return null; } else i = close + 1;
    } else return s.slice(i);
  }
}

/** Returns a reason when the content does not match the extension. */
export function verifyContent(p: string, bytes: Buffer): string | null {
  const c = classify(p);
  if (!c.ok) return c.reason;
  if (bytes.length === 0) return c.rule.kind === 'css' || c.rule.kind === 'js' ? null : 'The file is empty';
  if (c.rule.check && !c.rule.check(bytes)) return `The content does not match the .${extOf(p)} extension`;
  // The short form is three bytes, which compressed data contains by chance.
  const php = ['image', 'font', 'video', 'audio'].includes(c.rule.kind) ? /<\?php/i : /<\?php|<\?=/i;
  if (php.test(bytes.subarray(0, 2_000_000).toString('latin1')) && !['zip', 'docx', 'xlsx', 'epub', 'md', 'txt'].includes(extOf(p))) return 'The file contains embedded PHP';
  return null;
}

/** Decodes text honouring BOM, then a declared charset, then UTF-8 with a windows-1252 fallback. */
export function decodeText(bytes: Buffer): { text: string; charset: string } {
  if (bytes[0] === 0xef && bytes[1] === 0xbb && bytes[2] === 0xbf) return { text: bytes.subarray(3).toString('utf8'), charset: 'utf-8' };
  if (isUtf16(bytes)) { const cs = bytes[0] === 0xff ? 'utf-16le' : 'utf-16be'; return { text: new TextDecoder(cs).decode(bytes), charset: cs }; }
  const declared = /<meta[^>]+charset\s*=\s*["']?([\w-]+)|@charset\s+"([\w-]+)"/i.exec(bytes.subarray(0, 2048).toString('latin1'));
  const name = (declared?.[1] ?? declared?.[2] ?? 'utf-8').toLowerCase();
  try { return { text: new TextDecoder(name, { fatal: true }).decode(bytes), charset: name }; } catch { return { text: new TextDecoder('windows-1252').decode(bytes), charset: 'windows-1252' }; }
}
