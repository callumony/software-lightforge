/** Small shared pieces of the interface. */
import type { ComponentChildren, JSX } from 'preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import type { Finding, Job } from './api.ts';

export const Button = ({ kind = 'plain', ...p }: { kind?: 'main' | 'plain' | 'quiet' | 'danger' } & JSX.IntrinsicElements['button']): JSX.Element => <button type="button" {...p} class={`btn ${kind} ${p.class ?? ''}`} />;

export function Field({ label, help, children, id }: { label: string; help?: string; id: string; children: ComponentChildren }): JSX.Element {
  return <div class="field"><label for={id}>{label}</label>{children}{help ? <p class="help" id={`${id}-help`}>{help}</p> : null}</div>;
}
/** A text box that saves shortly after typing stops, and at once when you leave it. */
export function Text({ value, save, id, area, help, ...rest }: { value: string; save: (v: string) => void; id: string; area?: boolean; help?: boolean; placeholder?: string; disabled?: boolean; inputMode?: 'text' | 'url' | 'email' }): JSX.Element {
  const [v, set] = useState(value); const timer = useRef(0); const last = useRef(value);
  useEffect(() => { if (value !== last.current) { set(value); last.current = value; } }, [value]);
  const commit = (x: string): void => { clearTimeout(timer.current); if (x !== last.current) { last.current = x; save(x); } };
  const props = { id, value: v, ...(help ? { 'aria-describedby': `${id}-help` } : {}), onInput: (e: Event) => { const x = (e.target as HTMLInputElement).value; set(x); clearTimeout(timer.current); timer.current = window.setTimeout(() => commit(x), 700); }, onBlur: () => commit(v), ...rest };
  return area ? <textarea rows={4} {...props} /> : <input type="text" {...props} />;
}
export const Toggle = ({ id, on, set, label, help, disabled }: { id: string; on: boolean; set: (v: boolean) => void; label: string; help?: string; disabled?: boolean }): JSX.Element => <div class="toggle"><input type="checkbox" id={id} checked={on} disabled={disabled} onChange={(e) => set((e.target as HTMLInputElement).checked)} aria-describedby={help ? `${id}-help` : undefined} /><label for={id}>{label}</label>{help ? <p class="help" id={`${id}-help`}>{help}</p> : null}</div>;

export function Findings({ list, go }: { list: Finding[]; go?: (node: string) => void }): JSX.Element | null {
  const order = { error: 0, warning: 1, info: 2 }; const [all, setAll] = useState(false); const sorted = [...list].sort((a, b) => order[a.severity] - order[b.severity]); const shown = all ? sorted : sorted.slice(0, 25);
  if (!list.length) return null;
  return <><ul class="findings">{shown.map((f) => <li key={f.id} class={f.severity}><span class="tag">{{ error: 'Fix', warning: 'Check', info: 'Note' }[f.severity]}</span><div><p>{f.message}</p>{f.fix ? <p class="help">{f.fix}</p> : null}{f.file ? <code>{f.file}{f.line ? `:${f.line}` : ''}</code> : null}{f.node && go ? <Button kind="quiet" onClick={() => go(f.node!)}>Show in Map</Button> : null}</div></li>)}</ul>{sorted.length > shown.length ? <Button onClick={() => setAll(true)}>Show all {sorted.length}</Button> : null}</>;
}
const STAGE: Record<string, string> = { 'Preparing shopify': 'Making the Shopify theme', 'Preparing squarespace': 'Making the Squarespace kit', design: 'Measuring the layout', read: 'Reading the text', 'Preparing wix': 'Making the Wix kit', waiting: 'Waiting for another step', unpack: 'Unpacking', download: 'Downloading pictures from other sites', scan: 'Scanning for malware', verify: 'Checking files', analyze: 'Reading the pages', prepare: 'Starting local WordPress', model: 'Reading the pages', map: 'Choosing blocks', images: 'Compressing images', styles: 'Converting styles', serialize: 'Writing blocks with the WordPress editor', emit: 'Writing the theme', install: 'Installing in local WordPress', compare: 'Comparing pages', documentation: 'Writing the guides', package: 'Making the ZIP', deliver: 'Saving the files' };
export function Progress({ job, cancel }: { job: Job; cancel: () => void }): JSX.Element {
  const label = job.stage.startsWith('check:') ? job.stage.slice(6) : STAGE[job.stage] ?? job.stage; const known = job.total > 1;
  return <div class="progress" role="status"><div><strong>{label}</strong>{known ? <span> {job.done} of {job.total}</span> : null}</div><progress {...(known ? { value: job.done, max: job.total } : {})} aria-label={label} /><Button onClick={cancel}>Cancel</Button></div>;
}
export const Notice = ({ kind, children }: { kind: 'error' | 'ok' | 'warn'; children: ComponentChildren }): JSX.Element => <div class={`notice ${kind}`} role={kind === 'error' ? 'alert' : 'status'}>{children}</div>;
