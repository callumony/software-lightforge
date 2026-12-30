/** Turns block specs into markup using createBlock and serialize inside a real editor. */
import { createHash } from 'node:crypto';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import type { BrowserContext, Page } from 'playwright';
import type { BlockSpec } from '../contracts/types.ts';
import { fresh, pruneCache } from '../core/cache.ts';
import { CACHE_DIR } from '../paths.ts';
import type { SiteState } from './env.ts';
import { inContext, openEditor } from './browser.ts';

export interface SerializeResult { markup: Record<string, string>; problems: { tree: string; block: string; message: string }[] }

const hasKadence = (b: BlockSpec): boolean => b.name.startsWith('kadence/') || b.innerBlocks.some(hasKadence);

/** Kadence assigns random IDs on mount. Derived ones keep rebuilds identical; setup and the editor put the real post ID in front. */
function stableIds(tree: string, markup: string): string {
  const ids = new Map<string, string>();
  for (const m of markup.matchAll(/"uniqueID":"([^"]+)"/g)) if (!ids.has(m[1]!)) { const h = createHash('sha256').update(`${tree}#${ids.size}`).digest('hex'); ids.set(m[1]!, `1_${h.slice(0, 6)}-${h.slice(6, 8)}`); }
  let out = markup;
  for (const [from, to] of ids) out = out.replaceAll(from, to);
  return out;
}

type Cached = Pick<SerializeResult, 'markup' | 'problems'>;

/** Reuses markup made earlier from the same tree by the same WordPress, Kadence and Site Tools versions. */
export async function serializeTrees(openContext: () => Promise<BrowserContext>, site: SiteState, trees: Record<string, BlockSpec[]>, toolsHash: string, signal?: AbortSignal, onProgress?: (done: number, total: number) => void): Promise<SerializeResult> {
  const dir = path.join(CACHE_DIR, 'blocks');
  await fs.mkdir(dir, { recursive: true }); void pruneCache(dir);
  const file = (key: string): string => path.join(dir, `${createHash('sha256').update(JSON.stringify([4, site.versions.wp, site.versions.kadence, toolsHash, key, trees[key]])).digest('hex')}.json`);
  const result: SerializeResult = { markup: {}, problems: [] };
  const todo: Record<string, BlockSpec[]> = {};
  await Promise.all(Object.keys(trees).map(async (key) => {
    const hit = await fs.readFile(file(key), 'utf8').then((t) => JSON.parse(t) as { markup: string }, () => null); if (hit) await fresh(file(key));
    if (hit) result.markup[key] = hit.markup; else todo[key] = trees[key]!;
  }));
  if (!Object.keys(todo).length) return result;
  const ctx = await openContext();
  await inContext(ctx, signal, async () => {
    const made = await run(ctx, site, todo, signal, onProgress);
    Object.assign(result.markup, made.markup);
    result.problems.push(...made.problems);
    // A tree with a problem is never cached, so the problem is reported on every build until it is fixed.
    const bad = new Set(made.problems.map((p) => p.tree));
    await Promise.all(Object.entries(made.markup).filter(([k]) => !bad.has(k)).map(([k, markup]) => fs.writeFile(file(k), JSON.stringify({ markup }))));
  });
  return result;
}

const STEP = 4; const TABS = Math.max(1, Math.min(4, os.availableParallelism() >> 1));

async function run(ctx: BrowserContext, site: SiteState, trees: Record<string, BlockSpec[]>, signal?: AbortSignal, onProgress?: (done: number, total: number) => void): Promise<Cached> {
  // Many pages repeat a section. Equal trees are written once, and each still gets IDs of its own.
  const same = new Map<string, string[]>();
  for (const [key, blocks] of Object.entries(trees)) { const k = JSON.stringify(blocks); const l = same.get(k); if (l) l.push(key); else same.set(k, [key]); }
  const input = [...same.values()].map((keys) => ({ key: keys[0]!, keys, blocks: trees[keys[0]!]! })); const made = new Map<string, Cached>(); let next = 0; let done = 0;
  // A few trees at a time in a few tabs, so that progress shows and a cancelled step stops soon.
  const tab = async (): Promise<void> => {
    if (next >= input.length) return;
    const page = await openEditor(ctx, site, 'post-new.php?post_type=page');
    try {
      while (next < input.length) {
        signal?.throwIfAborted(); const part = input.slice(next, next + STEP); next += STEP; const r = await write(page, part.map(({ key, blocks }) => ({ key, mount: blocks.some(hasKadence), blocks })));
        for (const { key, keys } of part) for (const k of keys) made.set(k, { markup: { [k]: stableIds(k, r.markup[key]!) }, problems: r.problems.filter((x) => x.tree === key).map((x) => ({ ...x, tree: k })) });
        onProgress?.(done += part.length, input.length);
      }
    } catch (e) { next = input.length; throw e; } finally { await page.close({ runBeforeUnload: false }).catch(() => undefined); }
  };
  // Opening a tab takes seconds, so another one has to be worth it. Only Kadence blocks take time to write.
  const slow = input.filter((x) => x.blocks.some(hasKadence)).length;
  await Promise.all(Array.from({ length: Math.min(TABS, Math.max(1, Math.ceil(slow / 12))) }, tab));
  const all: Cached = { markup: {}, problems: [] };
  for (const key of Object.keys(trees)) { const r = made.get(key)!; Object.assign(all.markup, r.markup); all.problems.push(...r.problems); }
  return all;
}

function write(page: Page, input: { key: string; mount: boolean; blocks: BlockSpec[] }[]): Promise<Cached> {
  return page.evaluate(async (list) => {
    const { blocks, data } = (window as any).wp;
    const problems: { tree: string; block: string; message: string }[] = [];
    const markup: Record<string, string> = {};
    const types = new Set<string>(blocks.getBlockTypes().map((t: any) => t.name));
    const build = (tree: string, b: any): any => {
      if (!types.has(b.name)) { problems.push({ tree, block: b.name, message: 'Block type is not registered' }); return null; }
      const known = blocks.getBlockType(b.name).attributes;
      for (const k of Object.keys(b.attributes)) if (!(k in known) && !['metadata', 'className', 'anchor', 'style', 'layout', 'lock', 'align', 'backgroundColor', 'textColor', 'fontSize'].includes(k)) problems.push({ tree, block: b.name, message: `Unknown attribute ${k}` });
      return blocks.createBlock(b.name, b.attributes, b.innerBlocks.map((x: any) => build(tree, x)).filter(Boolean));
    };
    const check = (tree: string, parsed: any[]): void => { for (const b of parsed) { if (!b.isValid) problems.push({ tree, block: b.name, message: 'Invalid after parsing' }); if (['core/html', 'core/freeform', 'core/missing', 'core/shortcode'].includes(b.name)) problems.push({ tree, block: b.name, message: 'Fallback block is not allowed' }); check(tree, b.innerBlocks); } };
    const editor = data.dispatch('core/block-editor');
    const select = data.select('core/block-editor');
    for (const t of list) {
      const made = t.blocks.map((b: any) => build(t.key, b)).filter(Boolean);
      let out = '';
      if (t.mount) {
        // Kadence fills in its own defaults when a block mounts, and an ID shows that it has. Wait for the IDs, then until nothing changes.
        const waiting = (l: any[]): boolean => l.some((b) => (b.name.startsWith('kadence/') && 'uniqueID' in blocks.getBlockType(b.name).attributes && !b.attributes.uniqueID) || waiting(b.innerBlocks));
        editor.resetBlocks(made);
        let last = ''; let calm = 0;
        for (let i = 0; i < 60 && calm < 3; i++) { await new Promise((r) => setTimeout(r, 120)); const now = select.getBlocks(); out = blocks.serialize(now); calm = out === last && i > 2 && !waiting(now) ? calm + 1 : 0; last = out; }
      } else out = blocks.serialize(made);
      check(t.key, blocks.parse(out));
      if (blocks.serialize(blocks.parse(out)) !== out) problems.push({ tree: t.key, block: '', message: 'Markup changes when parsed and saved again' });
      markup[t.key] = out;
    }
    editor.resetBlocks([]);
    return { markup, problems };
  }, input);
}
