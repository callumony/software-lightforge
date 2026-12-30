/** Inert HTML parsing with source locations, exposed through the domhandler tree so css-select can query it. */
import { parse } from 'parse5';
import { adapter } from 'parse5-htmlparser2-tree-adapter';
import { Element as Node, isTag, isText, Text, type ChildNode, type Document, type Element } from 'domhandler';
import render from 'dom-serializer';
import { LIMITS } from '../intake/limits.ts';
import type { SourceLoc } from '../../contracts/types.ts';

export type { ChildNode, Document, Element };
export { isTag, isText };

/** Pictures that a script would fill in while scrolling. Their real address moves to where the browser looks for it. */
function wakeLazy(e: Element): void {
  const a = e.attribs; const take = (names: string[]): string | undefined => names.map((n) => a[n]?.trim()).find(Boolean);
  const src = take(['data-src', 'data-lazy-src', 'data-original']); const set = take(['data-srcset', 'data-lazy-srcset']);
  if (src && e.name === 'img' && (!a.src?.trim() || /^data:/i.test(a.src) || /(placeholder|spacer|blank|lazy|loading|pixel)[^/]*$/i.test(a.src))) a.src = src;
  if (set && (!a.srcset?.trim() || /^data:/i.test(a.srcset))) a.srcset = set;
}

export function parseHtml(html: string): Document {
  const doc = parse(html, { treeAdapter: adapter, sourceCodeLocationInfo: true, scriptingEnabled: false }) as unknown as Document;
  let count = 0;
  const walk = (n: ChildNode, d: number): void => {
    if (++count > LIMITS.domNodes) throw new Error('The page has too many elements to process safely');
    if (d > LIMITS.domDepth) throw new Error('The page is nested too deeply to process safely');
    if (isTag(n) && (n.name === 'img' || n.name === 'source')) wakeLazy(n);
    if ('children' in n) for (const c of n.children) walk(c as ChildNode, d + 1);
  };
  for (const c of doc.children) walk(c as ChildNode, 0);
  return doc;
}

export const elements = (n: { children: unknown[] }): Element[] => (n.children as ChildNode[]).filter(isTag);
export const attr = (e: Element, n: string): string | undefined => e.attribs[n];
export const classesOf = (e: Element): string[] => (e.attribs.class ?? '').split(/\s+/).filter(Boolean);
export const parentEl = (e: Element): Element | null => (e.parent && isTag(e.parent as ChildNode) ? (e.parent as Element) : null);

export function* descendants(n: { children: unknown[] }): Generator<Element> {
  const open: { list: ChildNode[]; at: number }[] = [{ list: n.children as ChildNode[], at: 0 }];
  while (open.length) {
    const top = open.at(-1)!; const c = top.list[top.at++];
    if (!c) open.pop(); else if (isTag(c)) { yield c; if (c.children.length) open.push({ list: c.children as ChildNode[], at: 0 }); }
  }
}
export const find = (n: { children: unknown[] }, test: (e: Element) => boolean): Element | null => { for (const e of descendants(n)) if (test(e)) return e; return null; };
export const byTag = (n: { children: unknown[] }, tag: string): Element[] => [...descendants(n)].filter((e) => e.name === tag);

export function textOf(n: ChildNode | { children: unknown[] }): string {
  if (isText(n as ChildNode)) return (n as unknown as { data: string }).data;
  if (isTag(n as ChildNode) && ['script', 'style', 'template', 'noscript'].includes((n as Element).name)) return '';
  if (isTag(n as ChildNode) && (n as Element).name === 'br') return ' ';
  return 'children' in n ? (n.children as ChildNode[]).map(textOf).join('') : '';
}
export const squash = (s: string): string => s.replace(/\s+/g, ' ').trim();
export const plain = (n: ChildNode | { children: unknown[] }): string => squash(textOf(n));
export const outerHtml = (n: ChildNode | ChildNode[]): string => render(n, { encodeEntities: 'utf8' });

export function locOf(e: Element, file: string): SourceLoc | null {
  const l = (e as unknown as { sourceCodeLocation?: { startLine: number; startCol: number; endLine: number; endCol: number } }).sourceCodeLocation;
  return l ? { file, line: l.startLine, col: l.startCol, endLine: l.endLine, endCol: l.endCol } : null;
}

/** Adds a style element at the end of the head. */
export function addStyle(doc: Document, css: string): void {
  const head = find(doc, (e) => e.name === 'head'); if (!head) return;
  const text = new Text(css); const e = new Node('style', {}, [text]); text.parent = e; e.parent = head; const last = head.children.at(-1) ?? null; e.prev = last; if (last) last.next = e; head.children.push(e);
}

export const PHRASING = new Set(['a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'i', 'img', 'ins', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr']);

/** True when an element holds only text and inline formatting. */
export function isInlineOnly(e: { children: unknown[] }): boolean {
  return elements(e).every((c) => PHRASING.has(c.name) && isInlineOnly(c));
}
