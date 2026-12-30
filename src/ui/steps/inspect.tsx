import type { JSX } from 'preact';
import { useState } from 'preact/hooks';
import { call, plural, size } from '../api.ts';
import { Button, Findings, Notice } from '../parts.tsx';
import type { StepProps } from '../app.tsx';
import { Remote } from './remote.tsx';

const WHAT: Record<string, string> = { 'nav-toggle': 'Menu button', accordion: 'Accordion', tabs: 'Tabs', 'form-submit': 'Form', copy: 'Copy button', scroll: 'Scrolling effect', details: 'Details', unknown: 'Unknown' };
export function Inspect(props: StepProps): JSX.Element {
  const { full, run, show, next } = props;
  const a = full.analysis; const intake = full.project.intake; const [error, setError] = useState('');
  if (!a || !intake) return <Notice kind="warn"><p>Import a website first.</p></Notice>;
  const missing = a.missing; const problems = a.findings.filter((f) => f.severity === 'error').length;
  /** Puts a replacement at the exact path the page asks for. */
  const supply = async (path: string, file: File): Promise<void> => { setError(''); try { await call('DELETE', `/api/projects/${full.project.id}/incoming`); await call('PUT', `/api/projects/${full.project.id}/incoming/${path.split('/').map(encodeURIComponent).join('/')}`, file); await run('import', { mode: 'add' }); } catch (e) { setError((e as Error).message); } };
  return <>
    <header class="head"><h1>{problems ? `${plural(problems, 'thing')} to fix` : 'The import looks complete'}</h1><p>{plural(a.pages.length, 'page')}, {plural(intake.files.length, 'file')}, {size(intake.files.reduce((n, f) => n + f.bytes, 0))}. {intake.scan.status === 'clean' ? `${intake.scan.scanner} found no malware.` : 'The malware scan did not run, so a finished theme cannot be made yet.'}</p></header>
    {error ? <Notice kind="error"><p>{error}</p></Notice> : null}
    {missing.length ? <section><h2>Missing files</h2><ul class="files">{missing.map((m) => <li key={m.path}><span><strong>{m.path}</strong><br /><small>Used in {[...new Set(m.uses.map((u) => (u.line ? `${u.file}:${u.line}` : u.file)))].slice(0, 4).join(', ')}</small></span><label class="btn plain">Choose file<input type="file" class="sr" onChange={(e) => { const f = (e.target as HTMLInputElement).files?.[0]; if (f) void supply(m.path, f); }} /></label></li>)}</ul></section> : null}
    <Remote {...props} />
    <section><h2>Findings</h2>{a.findings.length ? <Findings list={a.findings} go={show} /> : <p>No problems were found.</p>}</section>
    <section><h2>Behavior from scripts</h2>{a.interactions.length ? <table><thead><tr><th>Behavior</th><th>Where</th><th>In WordPress</th></tr></thead><tbody>{a.interactions.map((i) => <tr key={i.id}><td>{WHAT[i.kind] ?? i.kind}<br /><small>{i.expected}</small></td><td><code>{i.file}:{i.line}</code></td><td>{i.status === 'unresolved' ? <strong class="bad">No replacement yet. {i.note}</strong> : i.replacement}</td></tr>)}</tbody></table> : <p>The pages do not depend on scripts.</p>}</section>
    <section><h2>Pages</h2><table><thead><tr><th>Page</th><th>File</th><th>Address</th></tr></thead><tbody>{a.pages.map((p) => <tr key={p.key}><td>{p.title}{p.isHome ? ' (homepage)' : ''}</td><td><code>{p.file}</code></td><td><code>{p.route}</code></td></tr>)}</tbody></table></section>
    <p><Button kind="main" onClick={next}>Continue to Map</Button></p>
  </>;
}
