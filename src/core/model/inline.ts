/** Serialises inline content for RichText attributes through an allowlist. */
import sanitizeHtml from 'sanitize-html';
import { attr, isTag, isText, PHRASING, type ChildNode, type Element } from './dom.ts';

const KEEP: Record<string, string[]> = { a: ['href', 'target', 'rel', 'download', 'id', 'title', 'class', 'hreflang', 'aria-label', 'aria-current'], abbr: ['title'], time: ['datetime'], span: ['class', 'id', 'lang', 'dir', 'aria-hidden'], bdo: ['dir'], q: ['cite'], data: ['value'], img: ['src', 'alt', 'width', 'height', 'class'], '*': ['class', 'id', 'lang'] };
const esc = (s: string): string => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\u00a0/g, '&nbsp;');
const escAttr = (s: string): string => esc(s).replace(/"/g, '&quot;');

export interface InlineCtx { href(raw: string): string; src(raw: string): string | null }

export function inlineHtml(nodes: ChildNode[], ctx: InlineCtx): string {
  const walk = (n: ChildNode): string => {
    if (isText(n)) return esc(n.data.replace(/\s+/g, ' '));
    if (!isTag(n)) return '';
    const e = n as Element;
    if (['script', 'style', 'template', 'noscript'].includes(e.name)) return '';
    const inner = (e.children as ChildNode[]).map(walk).join('');
    if (e.name === 'br') return '<br>';
    if (e.name === 'wbr') return '';
    if (!PHRASING.has(e.name)) return inner;
    const attrs: string[] = [];
    for (const k of [...(KEEP[e.name] ?? []), ...KEEP['*']!]) {
      let v = attr(e, k);
      if (v === undefined || attrs.some((a) => a.startsWith(`${k}=`))) continue;
      if (k === 'href') { v = ctx.href(v); if (!v) continue; }
      if (k === 'src') { const s = ctx.src(v); if (!s) return ''; v = s; }
      attrs.push(v === '' && k === 'download' ? 'download=""' : `${k}="${escAttr(v)}"`);
    }
    if (e.name === 'a' && attr(e, 'target') === '_blank' && !/noopener/.test(attr(e, 'rel') ?? '')) { const i = attrs.findIndex((a) => a.startsWith('rel=')); const rel = `rel="${`${attr(e, 'rel') ?? ''} noopener`.trim()}"`; if (i >= 0) attrs[i] = rel; else attrs.push(rel); }
    if (e.name === 'span' && !attrs.length) return inner;
    return e.name === 'img' ? `<img ${attrs.join(' ')}>` : `<${e.name}${attrs.length ? ` ${attrs.join(' ')}` : ''}>${inner}</${e.name}>`;
  };
  const html = nodes.map(walk).join('').replace(/ +/g, ' ').replace(/ ?<br> ?/g, '<br>').trim();
  // Second, independent pass with a maintained sanitizer.
  return sanitizeHtml(html, { allowedTags: [...PHRASING], allowedAttributes: { '*': ['*'] }, allowedSchemes: ['http', 'https', 'mailto', 'tel', 'sms', 'geo', 'whatsapp'], selfClosing: ['br', 'img'], parser: { decodeEntities: true } }).replace(/<br \/>/g, '<br>').replace(/<img ([^>]*?) ?\/>/g, '<img $1>');
}

/** Cleans text typed by a person or read from a shared project. Only simple formatting and safe links survive. */
export const cleanInline = (html: string): string => sanitizeHtml(html, { allowedTags: ['a', 'strong', 'em', 'b', 'i', 'br', 'code', 'sub', 'sup', 's', 'mark', 'small'], allowedAttributes: { a: ['href', 'target', 'rel'] }, allowedSchemes: ['http', 'https', 'mailto', 'tel'], selfClosing: ['br'] }).replace(/<br \/>/g, '<br>');
