import type { JSX } from 'preact';
import { useEffect, useMemo, useRef, useState } from 'preact/hooks';
import { blockName, call, type Override, type SemNode } from '../api.ts';
import { Button, Field, Notice, Text } from '../parts.tsx';
import type { StepProps } from '../app.tsx';

const LAYOUT = new Set(['container', 'section', 'columns', 'grid', 'row', 'card', 'accordion', 'tabs']);
interface Tree { id: string; title: string; file: string; roots: SemNode[] }

export function Map({ full, edit, selected, show, next, busy }: StepProps): JSX.Element {
  const a = full.analysis; const [area, setArea] = useState(''); const [url, setUrl] = useState(''); const [filter, setFilter] = useState(false); const [width, setWidth] = useState(1280); const [closed, setClosed] = useState<Record<string, boolean>>({}); const frame = useRef<HTMLDivElement>(null); const [room, setRoom] = useState(600);
  useEffect(() => { const e = frame.current; if (!e) return; const r = new ResizeObserver(() => setRoom(e.clientWidth)); r.observe(e); return () => r.disconnect(); }, [url, full.analysis === null]);
  useEffect(() => { let on = true; void call<{ url: string }>('GET', `/api/projects/${full.project.id}/source-url`).then((r) => { if (on) setUrl(r.url); }, () => { if (on) setUrl(''); }); return () => { on = false; }; }, [full.project.id, full.analysis?.inputHash, full.project.rev]);
  const trees = useMemo<Tree[]>(() => (a ? [...a.pages.map((p) => ({ id: p.key, title: p.title, file: p.file, roots: p.root.children ?? [] })), ...a.parts.map((p) => ({ id: `part:${p.slug}`, title: p.slug === 'header' ? 'Header, on every page' : 'Footer, on every page', file: a.pages.find((x) => x.key === p.pages[0])?.file ?? a.pages[0]!.file, roots: p.root.children ?? [] }))] : []), [a]);
  const index = useMemo(() => { const m = new globalThis.Map<string, { node: SemNode; tree: Tree; up: string[] }>(); for (const t of trees) { const walk = (n: SemNode, up: string[]): void => { m.set(n.id, { node: n, tree: t, up }); n.children?.forEach((c) => walk(c, [...up, n.id])); }; t.roots.forEach((r) => walk(r, [])); } return m; }, [trees]);
  const bad = useMemo(() => new Set(a?.findings.filter((f) => f.node && f.severity !== 'info').map((f) => f.node!)), [a]);
  /** Items to check, and everything that contains one. */
  const marked = useMemo(() => new Set([...bad].flatMap((n) => [n, ...(index.get(n)?.up ?? [])])), [bad, index]);
  const at = selected ? index.get(selected) : undefined;
  useEffect(() => { if (at) setArea(at.tree.id); }, [at?.tree.id, selected]);
  if (!a || !trees.length) return <Notice kind="warn"><p>Import a website first.</p></Notice>;
  const tree = trees.find((t) => t.id === area) ?? trees[0]!; const o = full.project.doc.overrides;
  // What can be done with an item depends on where it sits. Header and footer are always shared.
  const place = (x: NonNullable<typeof at>): Place => {
    if (x.tree.id.startsWith('part:')) return null;
    if (!x.up.length) return LAYOUT.has(x.node.role) ? { section: true, first: x.tree.roots[0]?.id === x.node.id } : null;
    const chain = x.up.map((u) => index.get(u)!.node); return chain.every((u) => u.candidate === 'core/group' && !['kadence/rowlayout'].includes(o[u.id]?.block ?? '')) && chain.at(-1)!.children[0]?.id !== x.node.id ? { section: false, first: false } : null;
  };
  const has = (n: SemNode): boolean => marked.has(n.id);
  const row = (n: SemNode, d: number): JSX.Element | null => {
    if (filter && !has(n)) return null; const left = o[n.id]?.block === 'skip'; const kids = n.children ?? [];
    const label = <button type="button" class={`node ${selected === n.id ? 'on' : ''} ${left ? 'left' : ''}`} aria-pressed={selected === n.id} onClick={() => show(n.id)}><span>{o[n.id]?.label ?? n.label}</span><small>{left ? 'Left out' : blockName(n.candidate)}{bad.has(n.id) ? <b> Check</b> : null}{o[n.id]?.locked ? ' Locked' : ''}</small></button>;
    const open = closed[n.id] === undefined ? d < 1 || filter || Boolean(at?.up.includes(n.id)) : !closed[n.id];
    return <li key={n.id}><div class="line">{kids.length && !left ? <button type="button" class="twist" aria-expanded={open} aria-label={`Items in ${n.label}`} onClick={() => setClosed({ ...closed, [n.id]: open })}>{open ? '\u25be' : '\u25b8'}</button> : <i />}{label}</div>{kids.length && !left && open ? <ul>{kids.map((c) => row(c, d + 1))}</ul> : null}</li>;
  };
  return <><header class="head"><h1>Map</h1><p>Check which WordPress block each part becomes. Most sites need no changes here.</p></header>
    <div class="mapper"><section class="outline" aria-label="Outline"><Field id="area" label="Page"><select id="area" value={tree.id} onChange={(e) => { setArea((e.target as HTMLSelectElement).value); show(null); }}>{trees.map((t) => <option key={t.id} value={t.id}>{t.title}</option>)}</select></Field><div class="toggle"><input type="checkbox" id="only" checked={filter} onChange={(e) => setFilter((e.target as HTMLInputElement).checked)} /><label for="only">Only items to check</label></div><ul class="tree">{tree.roots.map((r) => row(r, 0))}</ul></section>
      <section class="stage" aria-label="Original page"><div class="row"><span>Original page</span>{[390, 768, 1280].map((w) => <Button key={w} kind="quiet" aria-pressed={width === w} onClick={() => setWidth(w)}>{w}</Button>)}</div>{url ? <div class="frame" ref={frame} style={{ height: '72vh' }}><iframe title={`Original ${tree.title}`} sandbox="allow-same-origin" style={{ width: `${width}px`, height: `${72 / Math.min(1, room / width)}vh`, transform: `scale(${Math.min(1, room / width)})` }} src={`${url}/${tree.file}${selected ? `?show=${encodeURIComponent(selected)}#lf-show` : ''}`} /></div> : <p class="help">The original page cannot be shown.</p>}</section>
      <section class="props" aria-label="Properties">{at ? <Props key={selected!} node={at.node} o={o[selected!] ?? {}} file={at.tree.file} place={place(at)} save={(label, v) => edit(label, { overrides: { [selected!]: v } })} busy={busy} notes={a.findings.filter((f) => f.node === selected)} /> : <p>Choose an item to see its settings.</p>}</section></div>
    <p><Button kind="main" onClick={next}>Continue to Customize</Button></p></>;
}

type Place = { section: boolean; first: boolean } | null;
function Props({ node: n, o, file, place, save, busy, notes }: { node: SemNode; o: Override; file: string; place: Place; save: (label: string, v: Record<string, unknown> | null) => void; busy: boolean; notes: { id: string; code: string; message: string; fix?: string }[] }): JSX.Element {
  const off = busy || Boolean(o.locked); const text = ['heading', 'paragraph'].includes(n.role); const [why, setWhy] = useState(o.waiver ?? '');
  const options = LAYOUT.has(n.role) ? ['core/group', 'kadence/rowlayout', ...(n.role === 'accordion' ? ['kadence/accordion'] : [])] : [];
  return <><h2>{o.label ?? n.label}</h2><p class="help">{blockName(n.candidate)}. {n.reason}.</p><p><code>{n.loc?.file ?? file}{n.loc ? `:${n.loc.line}` : ''}</code></p>
    {notes.map((f) => <Notice key={f.id} kind="warn"><p>{f.message}</p>{f.fix ? <p>{f.fix}</p> : null}{f.code === 'low_confidence' ? <Button disabled={off} onClick={() => save('Approve a block', { approved: true })}>This is right</Button> : null}{f.code === 'unsupported_element' ? <><Field id="why" label="Why it can be left out"><input id="why" type="text" value={why} onInput={(e) => setWhy((e.target as HTMLInputElement).value)} /></Field><Button disabled={off || why.trim().length < 10} onClick={() => save('Accept a gap', { waiver: why.trim() })}>Accept the gap</Button></> : null}</Notice>)}
    <Field id="n-label" label="Name in the editor"><Text id="n-label" value={o.label ?? ''} placeholder={n.label} disabled={off} save={(v) => save('type:Rename', { label: v.trim() || null })} /></Field>
    {options.length ? <Field id="n-block" label="Block" help="If the layout does not fit the block you choose, the closest one is used and the comparison shows the difference."><select id="n-block" aria-describedby="n-block-help" disabled={off || o.block === 'skip'} value={o.block && o.block !== 'skip' ? o.block : ''} onChange={(e) => save('Change block', { block: (e.target as HTMLSelectElement).value || null })}><option value="">Automatic ({blockName(n.candidate)})</option>{options.map((b) => <option key={b} value={b}>{blockName(b)}</option>)}</select></Field> : null}
    {text ? <Field id="n-text" label="Text" help="Changes the text in the theme, not in your original files."><Text id="n-text" area help value={o.content !== undefined ? plainText(o.content) : n.text ?? ''} disabled={off} save={(v) => save('type:Text', { content: v === n.text ? null : escape(v) })} /></Field> : null}
    {place && o.block !== 'skip' ? <fieldset class="arrange"><legend>Section</legend>
      {place.section ? <>{place.first ? null : <Toggle id="n-merge" label="Group with the section above" help="They move and duplicate together." on={Boolean(o.merge)} off={off} set={(v) => save(v ? 'Group sections' : 'Ungroup sections', { merge: v || null })} />}
        <Toggle id="n-shared" label="Share one copy across pages" help="Identical sections on other pages use the same copy, so one edit updates them all. Otherwise each page has its own." on={Boolean(o.shared)} off={off} set={(v) => save(v ? 'Share a section' : 'Stop sharing', { shared: v || null })} /></>
        : <Toggle id="n-split" label="Start a new section here" help="Splits the section in two, so each half can be moved separately." on={Boolean(o.split)} off={off} set={(v) => save(v ? 'Split a section' : 'Join a section', { split: v || null })} />}</fieldset> : null}
    <p class="row">{o.block === 'skip' ? <Button disabled={off} onClick={() => save('Put back', { block: null })}>Put it back</Button> : <Button disabled={off} onClick={() => save('Leave out', { block: 'skip' })}>Leave this out</Button>}<Button disabled={busy} aria-pressed={Boolean(o.locked)} onClick={() => save(o.locked ? 'Unlock' : 'Lock', { locked: o.locked ? null : true })}>{o.locked ? 'Unlock' : 'Lock these choices'}</Button>{Object.keys(o).length && !o.locked ? <Button kind="quiet" disabled={busy} onClick={() => save('Reset item', null)}>Reset</Button> : null}</p></>;
}
function Toggle({ id, label, help, on, off, set }: { id: string; label: string; help: string; on: boolean; off: boolean; set: (v: boolean) => void }): JSX.Element {
  return <div class="toggle"><input type="checkbox" id={id} checked={on} disabled={off} aria-describedby={`${id}-help`} onChange={(e) => set((e.target as HTMLInputElement).checked)} /><div><label for={id}>{label}</label><p class="help" id={`${id}-help`}>{help}</p></div></div>;
}
const escape = (s: string): string => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\n/g, '<br>');
const plainText = (s: string): string => s.replace(/<br\s*\/?>/g, '\n').replace(/<[^>]+>/g, '').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
