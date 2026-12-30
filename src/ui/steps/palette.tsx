/** Palette editor: the design's colours in groups, with changes that go into the theme. */
import type { JSX } from 'preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { AA, contrast, findRoles, format, group, mainPairs, nearest, parse, shuffle, sort, type ColorUse, type Pair } from '../../../wp/site-tools/src/brand-admin/palette.js';
import type { PaletteChange } from '../../contracts/types.ts';
import { applyPalette, tidyPalette, type PaletteColor } from '../../core/styles/palette.ts';
import { Button, Text } from '../parts.tsx';

const NONE: PaletteChange = { changed: {}, added: [], removed: {} };
const GROUPS = { brand: 'Brand', page: 'Page', text: 'Text and lines', extra: 'Other colors' } as const;
const PAIRS: Record<Pair['id'], string> = { text: 'Text on the page', surface: 'Text on cards', muted: 'Muted text on the page', button: 'Text on buttons' };
/** Locked colours by project. They only matter while shuffling, so they are not saved. */
const locks = new Map<string, Set<string>>();

let pen: CanvasRenderingContext2D | null = null;
/** Any CSS colour as hex. The browser reads the forms that the palette rules do not know. */
function hexOf(color: string): string {
  const known = parse(color); if (known) return format(known);
  pen ??= Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d', { willReadFrequently: true })!;
  pen.fillStyle = '#000'; pen.fillStyle = color; pen.clearRect(0, 0, 1, 1); pen.fillRect(0, 0, 1, 1);
  return format([...pen.getImageData(0, 0, 1, 1).data].map((v) => v / 255));
}

/** A colour value that is saved on Enter or when the field is left. */
function Value({ name, value, save }: { name: string; value: string; save: (v: string) => void }): JSX.Element {
  const [wrong, setWrong] = useState(false); const input = useRef<HTMLInputElement>(null); useEffect(() => { input.current!.value = value; setWrong(false); }, [value]); const id = `hex-${name.replace(/\W+/g, '-')}`;
  return <span class="hex"><input type="text" ref={input} aria-label={`Value of ${name}`} defaultValue={value} spellcheck={false} aria-invalid={wrong || undefined} aria-describedby={wrong ? id : undefined} onChange={(e) => { const c = parse((e.target as HTMLInputElement).value); setWrong(!c); if (c) save(format(c)); }} />{wrong ? <small id={id} class="bad" role="alert">Use a value like #1a4f8b</small> : null}</span>;
}

/** Part of a page in the colours of the palette. */
function Sample({ pairs, show, line, heading }: { pairs: Pair[]; show: (key: string) => string; line: string; heading: string }): JSX.Element {
  const of = (id: Pair['id']): Pair | undefined => pairs.find((p) => p.id === id); const page = of('text'); const card = of('surface'); const muted = of('muted'); const button = of('button');
  return <div class="sample" role="img" aria-label="Example of a page with a heading, text, a card and a button in these colors" style={{ background: page ? show(page.background) : '#fff', color: page ? show(page.text) : '#000' }}>
    <strong style={heading ? { color: show(heading) } : {}}>A heading on your site</strong><span>This is how text looks on the page.</span>{muted ? <span style={{ color: show(muted.text) }}>Muted text, such as a date.</span> : null}
    {card ? <span class="card" style={{ background: show(card.background), color: show(card.text), borderColor: line ? show(line) : 'transparent' }}>Text on a card</span> : null}{button ? <span class="cta" style={{ background: show(button.background), color: show(button.text) }}>Button</span> : null}</div>;
}

export function Palette({ id, colors, use = {}, change, busy, save }: { id: string; colors: PaletteColor[]; use?: ColorUse; change: PaletteChange | null; busy: boolean; save: (label: string, palette: PaletteChange | null) => Promise<void> }): JSX.Element {
  const [live, setLive] = useState<{ slug: string; color: string } | null>(null); const [removing, setRemoving] = useState<string | null>(null); const [instead, setInstead] = useState(''); const [said, setSaid] = useState(''); const [locked, setLocked] = useState(() => new Set(locks.get(id)));
  const status = useRef<HTMLParagraphElement>(null); const saved = useRef(change); saved.current = change; const now = useRef(change); const waiting = useRef(0); if (!waiting.current) now.current = change;
  // A second change can come before the first is stored, so each builds on the newest one.
  const commit = (label: string, make: (c: PaletteChange) => PaletteChange): void => {
    const next = tidyPalette(make(structuredClone(now.current ?? NONE))); now.current = next; waiting.current++;
    void save(label, next).finally(() => { setTimeout(() => { if (!--waiting.current) now.current = saved.current; }); });
  };
  const tell = (text: string): void => { setSaid(text); status.current?.focus(); };

  const design = colors.map((c) => ({ ...c, color: hexOf(c.color) })); const own = new Map(design.map((c) => [c.slug, c]));
  const { colors: result, target } = applyPalette(design, change); const list = result.map((c) => (live?.slug === c.slug ? { ...c, color: live.color } : c));
  // Rows keep the order of the design while its colours change.
  const base = findRoles(design, use); const order = sort(design, base).map((c) => c.slug); const at = (s: string): number => { const i = order.indexOf(s); return i < 0 ? order.length : i; };
  const groups = group([...list].sort((a, b) => at(a.slug) - at(b.slug)), base); const mapped = <T extends object>(o: T): T => Object.fromEntries(Object.entries(o).map(([k, v]) => [k, target(v as string)])) as T;
  const roles = mapped(base); const uses = mapped(use); const start = [...design, ...(change?.added ?? [])]; const pairs = mainPairs(start, roles, uses);
  const values = new Map(list.map((c) => [c.slug, c.color])); const show = (key: string): string => values.get(key) ?? key;

  const set = (slug: string, label: string, v: { name?: string; color?: string }): void => commit(label, (c) => {
    const d = own.get(slug); if (!d) return { ...c, added: c.added.map((x) => (x.slug === slug ? { ...x, ...v } : x)) };
    const next = { ...c.changed[slug], ...v }; if (next.color === d.color) delete next.color; if (next.name === d.name) delete next.name; return { ...c, changed: { ...c.changed, [slug]: next } };
  });
  const lock = (slug: string): void => { const next = new Set(locked); if (!next.delete(slug)) next.add(slug); locks.set(id, next); setLocked(next); };
  const others = (slug: string): PaletteColor[] => list.filter((c) => c.slug !== slug);
  const ask = (c: PaletteColor): void => { setInstead(nearest(c.color, others(c.slug))); setRemoving(c.slug); };
  const remove = (c: PaletteColor, to: string): void => {
    commit('Remove color', (x) => (own.has(c.slug) ? { ...x, removed: { ...x.removed, [c.slug]: to } } : { ...x, added: x.added.filter((a) => a.slug !== c.slug), removed: Object.fromEntries(Object.entries(x.removed).map(([k, v]) => [k, v === c.slug ? to : v])) }));
    setRemoving(null); tell(`${c.name} was removed.${own.has(c.slug) ? ` ${show(to) && list.find((x) => x.slug === to)?.name} is used instead.` : ''}`);
  };
  const add = (): void => commit('Add color', (c) => { let n = 1; while (own.has(`own-${n}`) || c.added.some((x) => x.slug === `own-${n}`)) n++; return { ...c, added: [...c.added, { slug: `own-${n}`, name: `New color ${n}`, color: (values.get(roles.primary ?? '') ?? '#3858e9').slice(0, 7) }] }; });
  const mix = (): void => {
    const r = shuffle({ design: start, colors: list, roles, use: uses, locked: [...locked] });
    commit('Shuffle colors', (c) => ({ ...c, added: c.added.map((x) => ({ ...x, color: r.colors[x.slug] ?? x.color })), changed: { ...c.changed, ...Object.fromEntries(design.filter((d) => r.colors[d.slug] && target(d.slug) === d.slug).map((d) => { const { color: _old, ...rest } = c.changed[d.slug] ?? {}; const color = r.colors[d.slug]!; return [d.slug, color === d.color ? rest : { ...rest, color }]; })) } }));
    setSaid(`New colors: ${r.harmony}. Undo brings the last ones back.${r.failed.length ? ` Still hard to read: ${r.failed.map((p) => PAIRS[p].toLowerCase()).join(', ')}. Unlock a color to fix that.` : ''}`);
  };

  const row = (c: PaletteColor): JSX.Element => {
    const isLocked = locked.has(c.slug); const alpha = parse(c.color)?.[3] ?? 1; const full = (hex: string): string => (alpha < 1 ? format([...parse(hex)!.slice(0, 3), alpha]) : hex);
    return <li key={c.slug}><input type="color" aria-label={`Pick the color of ${c.name}`} value={c.color.slice(0, 7)} disabled={busy} onInput={(e) => setLive({ slug: c.slug, color: full((e.target as HTMLInputElement).value) })} onChange={(e) => { setLive(null); set(c.slug, 'Change color', { color: full((e.target as HTMLInputElement).value) }); }} />
      <Text id={`cn-${c.slug}`} value={c.name} save={(name) => { const n = name.replace(/[<>]|\*\//g, '').trim().slice(0, 80); if (n) set(c.slug, 'type:Color name', { name: n }); }} {...{ 'aria-label': `Name of ${c.name}` }} /><Value name={c.name} value={c.color} save={(color) => set(c.slug, 'Change color', { color })} />
      <Button aria-pressed={isLocked} aria-label={`${isLocked ? 'Locked' : 'Lock'}: ${c.name}`} onClick={() => lock(c.slug)}>{isLocked ? 'Locked' : 'Lock'}</Button>{list.length > 1 ? <Button kind="quiet" disabled={busy} aria-label={`Remove ${c.name}`} aria-expanded={own.has(c.slug) ? removing === c.slug : undefined} onClick={() => (own.has(c.slug) ? (removing === c.slug ? setRemoving(null) : ask(c)) : remove(c, nearest(c.color, others(c.slug))))}>Remove</Button> : null}
      {removing === c.slug ? <div class="row"><label for="instead">Color to use instead of {c.name}</label><select id="instead" ref={(e) => { if (e && !e.dataset.seen) { e.dataset.seen = '1'; e.focus(); } }} value={instead} onChange={(e) => setInstead((e.target as HTMLSelectElement).value)}>{others(c.slug).map((x) => <option key={x.slug} value={x.slug}>{x.name}</option>)}</select><Button onClick={() => remove(c, instead)}>Remove and replace</Button><Button kind="quiet" onClick={() => setRemoving(null)}>Keep it</Button></div> : null}</li>;
  };
  const gone = design.filter((c) => target(c.slug) !== c.slug);
  return <div class="palette"><div>
    <p class="row"><Button disabled={busy} onClick={mix}>Shuffle</Button><Button disabled={busy || (change?.added.length ?? 0) >= 60} onClick={add}>Add a color</Button><Button kind="quiet" disabled={busy || !change} onClick={() => { commit('Reset colors', () => NONE); setSaid('These are the design’s colors.'); }}>Back to the design’s colors</Button></p>
    <p class="help">Shuffle makes a new set that fits together and stays readable. Locked colors keep their value.</p><p role="status" tabIndex={-1} ref={status}>{said}</p>
    {(Object.keys(GROUPS) as (keyof typeof GROUPS)[]).map((g) => (groups[g].length ? <div key={g} role="group" aria-labelledby={`pg-${g}`}><h3 id={`pg-${g}`}>{GROUPS[g]}</h3><ul class="colors">{groups[g].map(row)}</ul></div> : null))}
    {gone.length ? <><h3>Removed</h3><ul class="files">{gone.map((c) => <li key={c.slug}><span>{c.name}, replaced by {list.find((x) => x.slug === target(c.slug))?.name}</span><Button kind="quiet" disabled={busy} aria-label={`Bring back ${c.name}`} onClick={() => { commit('Bring back color', (x) => { const { [c.slug]: _gone, ...removed } = x.removed; return { ...x, removed }; }); tell(`${c.name} is back.`); }}>Bring back</Button></li>)}</ul></> : null}</div>
    <div class="preview"><h3>Preview</h3><Sample pairs={pairs} show={show} line={roles.border ?? ''} heading={uses.heading ?? ''} /><ul class="contrast">{pairs.map((p) => { const n = contrast(show(p.text), show(p.background)) ?? 0; const ok = n >= AA; return <li key={p.id}><span class={ok ? 'state pass' : 'state fail'}>{ok ? 'Easy to read' : 'Hard to read'}</span> {PAIRS[p.id]}: {(Math.floor(n * 10) / 10).toFixed(1)} to 1</li>; })}</ul><p class="help">Text needs a contrast of 4.5 to 1 (WCAG AA).</p></div></div>;
}
