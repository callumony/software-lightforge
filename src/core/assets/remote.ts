/** Pictures that pages load from other sites: where they are used, and which local copies stand in for them. */
import { createHash } from 'node:crypto';
import path from 'node:path';
import { attr, byTag, elements, parentEl, type Document, type Element } from '../model/dom.ts';
import { parseSrcset } from './urls.ts';

export const REMOTE_DIR = 'remote';
/** Connects addresses to copies. It holds hashes, because an address can contain a private key. It never leaves the project. */
export const REMOTE_MAP = `${REMOTE_DIR}/liteforge-addresses.json`;

export interface RemoteUse { file: string; line: number | null; via: string }
/** `candidates` are addresses of one picture in different sizes, the best first. */
export interface RemoteImage { id: string; host: string; name: string; address: string; candidates: string[]; uses: RemoteUse[]; file: string | null }
/** `pick` is the key of the address that was downloaded. */
export interface RemoteCopy { file: string; width: number; height: number; pick: string }
export type RemoteMap = Record<string, RemoteCopy>;

export const addressKey = (u: URL | string): string => createHash('sha256').update(typeof u === 'string' ? u : u.href).digest('hex').slice(0, 24);
/** What people and logs see. The part after the question mark can hold keys, so it is left out. */
export const shownAddress = (u: URL): string => `${u.host}${u.pathname}`.slice(0, 160);

/** Reads the list of copies as untrusted data, because it can come with an imported project. */
export function readRemoteMap(text: string, files: Set<string>): RemoteMap {
  const out: RemoteMap = {}; let raw: unknown; try { raw = JSON.parse(text); } catch { return out; }
  const list = (raw as { copies?: unknown } | null)?.copies; if (!list || typeof list !== 'object') return out;
  for (const [k, v] of Object.entries(list as Record<string, Partial<RemoteCopy> | null>)) {
    if (!/^[a-f0-9]{24}$/.test(k) || !v || typeof v.file !== 'string' || !v.file.startsWith(`${REMOTE_DIR}/`) || v.file === REMOTE_MAP || !files.has(v.file)) continue;
    out[k] = { file: v.file, width: Number(v.width) || 0, height: Number(v.height) || 0, pick: typeof v.pick === 'string' ? v.pick : k };
  }
  return out;
}
export const writeRemoteMap = (m: RemoteMap): string => JSON.stringify({ version: 1, copies: Object.fromEntries(Object.entries(m).sort(([a], [b]) => a.localeCompare(b))) }, null, 1);

interface Candidate { url: URL; score: number }
interface Group { scores: Map<string, { url: URL; score: number }>; uses: RemoteUse[] }

export class RemoteImages {
  private groups = new Map<string, Group>();
  private copies: RemoteMap;
  constructor(copies: RemoteMap) { this.copies = copies; }

  /** Adds one use. Addresses that belong to the same picture are kept together, also across pages. */
  add(list: Candidate[], use: RemoteUse): void {
    if (!list.length) return;
    const keys = list.map((c) => addressKey(c.url)); const g: Group = { scores: new Map(), uses: [] };
    for (const old of new Set(keys.map((k) => this.groups.get(k)))) if (old) { for (const [k, v] of old.scores) g.scores.set(k, v); g.uses.push(...old.uses); }
    list.forEach((c, i) => { const was = g.scores.get(keys[i]!); if (!was || c.score > was.score) g.scores.set(keys[i]!, c); });
    if (!g.uses.some((u) => u.file === use.file && u.line === use.line && u.via === use.via)) g.uses.push(use);
    for (const k of g.scores.keys()) this.groups.set(k, g);
  }
  has(u: URL): boolean { return this.groups.has(addressKey(u)); }
  copy(u: URL): RemoteCopy | null {
    const k = addressKey(u); if (this.copies[k]) return this.copies[k];
    for (const x of this.groups.get(k)?.scores.keys() ?? []) if (this.copies[x]) return this.copies[x];
    return null;
  }
  list(maxWidth = 2560): RemoteImage[] {
    return [...new Set(this.groups.values())].map((g) => {
      // The smallest one that is large enough comes first. Without one, the largest does.
      const all = [...g.scores.values()].sort((a, b) => (a.score >= maxWidth && b.score >= maxWidth ? a.score - b.score : b.score - a.score)); const u = all[0]!.url;
      let name = u.pathname.split('/').pop() || u.host; try { name = decodeURIComponent(name); } catch { /* shown as written */ }
      return { id: addressKey(u).slice(0, 12), host: u.host, name: name.slice(0, 80), address: shownAddress(u), candidates: all.map((x) => x.url.href), uses: g.uses, file: this.copy(u)?.file ?? null };
    }).sort((a, b) => a.host.localeCompare(b.host) || a.address.localeCompare(b.address));
  }
}

const lineOf = (e: Element): number | null => (e as unknown as { sourceCodeLocation?: { startLine: number } }).sourceCodeLocation?.startLine ?? null;
/** Elements that visitors can see. Counting pixels usually sit in noscript. */
function* shown(n: { children: unknown[] }): Generator<Element> { for (const c of elements(n)) if (!['noscript', 'template'].includes(c.name)) { yield c; yield* shown(c); } }
const isIcon = (e: Element): boolean => (attr(e, 'rel') ?? '').toLowerCase().split(/\s+/).some((r) => r === 'icon' || r === 'apple-touch-icon');
const isSharing = (e: Element): boolean => (attr(e, 'property') ?? attr(e, 'name'))?.toLowerCase() === 'og:image';

/** `find` gives the address when a reference leaves the project, and null when a local file answers it. */
type Find = (raw: string, owner: string) => URL | null;
const score = (d: string): number => (d.endsWith('w') ? parseFloat(d) : d.endsWith('x') ? parseFloat(d) : 1) || 0;

export function collect(doc: Document, file: string, find: Find, into: RemoteImages): void {
  const one = (raw: string | undefined, via: string, e: Element): void => { const u = raw ? find(raw, file) : null; if (u) into.add([{ url: u, score: 1 }], { file, line: lineOf(e), via }); };
  const set = (e: Element): Candidate[] => parseSrcset(attr(e, 'srcset') ?? '').flatMap((c) => { const u = find(c.url, file); return u ? [{ url: u, score: score(c.descriptor) }] : []; });
  for (const e of shown(doc)) {
    if (e.name === 'img') {
      const own = attr(e, 'src') ? find(attr(e, 'src')!, file) : null; const list = [...(own ? [{ url: own, score: 1 }] : []), ...set(e)];
      // Sources without a media condition are the same picture in another format or size.
      const pic = parentEl(e); if (pic?.name === 'picture') for (const s of byTag(pic, 'source')) if (!attr(s, 'media')) list.push(...set(s));
      into.add(list, { file, line: lineOf(e), via: 'Picture' });
    } else if (e.name === 'source' && parentEl(e)?.name === 'picture' && (attr(e, 'media') || !byTag(parentEl(e)!, 'img').length)) into.add(set(e), { file, line: lineOf(e), via: 'Picture for some screens' });
    else if (e.name === 'video') one(attr(e, 'poster'), 'Video poster', e);
    else if (e.name === 'link' && isIcon(e)) one(attr(e, 'href'), 'Icon', e);
    else if (e.name === 'meta' && isSharing(e)) one(attr(e, 'content'), 'Sharing picture', e);
  }
}

export const localPath = (owner: string, file: string): string => path.posix.relative(path.posix.dirname(owner), file);

/** Points a page at the copies, so that everything that reads the page later finds local files. */
export function useCopies(doc: Document, file: string, find: Find, all: RemoteImages): void {
  const copy = (raw: string | undefined): RemoteCopy | null => { const u = raw ? find(raw, file) : null; return u ? all.copy(u) : null; };
  const swap = (e: Element, name: string): void => { const c = copy(attr(e, name)); if (c) e.attribs[name] = localPath(file, c.file); };
  for (const e of shown(doc)) {
    if (e.name === 'img' || (e.name === 'source' && parentEl(e)?.name === 'picture')) {
      const list = parseSrcset(attr(e, 'srcset') ?? ''); let density = 1; const best = new Map<string, { score: number; text: string }>();
      for (const c of list) {
        const hit = copy(c.url); const to = hit ? localPath(file, hit.file) : c.url; const wide = c.descriptor.endsWith('w');
        if (hit && c.descriptor.endsWith('x') && addressKey(find(c.url, file)!) === hit.pick) density = parseFloat(c.descriptor) || 1;
        const text = hit && wide && hit.width ? `${to} ${hit.width}w` : `${to} ${c.descriptor}`.trim(); const was = best.get(to); if (!was || score(c.descriptor) > was.score) best.set(to, { score: score(c.descriptor), text });
      }
      if (list.length) e.attribs.srcset = [...best.values()].map((x) => x.text).join(', ');
      const own = copy(attr(e, 'src')); swap(e, 'src');
      // A picture for sharp screens is shown smaller than its pixels.
      if (own && e.name === 'img' && density > 1 && own.width && !attr(e, 'width')) e.attribs.width = String(Math.round(own.width / density));
    } else if (e.name === 'video') swap(e, 'poster');
    else if (e.name === 'link' && isIcon(e)) swap(e, 'href');
    else if (e.name === 'meta' && isSharing(e)) swap(e, 'content');
  }
}

/** Replaces addresses in CSS text and keeps everything else, including the line numbers. */
export const useCopiesInCss = (css: string, owner: string, find: Find, all: RemoteImages): string => css.replace(/url\(\s*(?:"([^"\n]*)"|'([^'\n]*)'|([^\s"'()]*))\s*\)/gi, (m, a?: string, b?: string, c?: string) => { const u = find(a ?? b ?? c ?? '', owner); const hit = u ? all.copy(u) : null; return hit ? `url("${localPath(owner, hit.file)}")` : m; });
