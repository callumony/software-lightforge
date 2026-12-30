/** Liteforge interface: project list and the seven steps. */
import { render, type JSX } from 'preact';
import { useCallback, useEffect, useRef, useState } from 'preact/hooks';
import { call, callFull, connect, Failure, listen, plural, type Full, type Health, type Job, type Listed } from './api.ts';
import { Button, Notice, Progress } from './parts.tsx';
import { Import } from './steps/import.tsx';
import { Inspect } from './steps/inspect.tsx';
import { Map } from './steps/map.tsx';
import { Customize } from './steps/customize.tsx';
import { Compare } from './steps/compare.tsx';
import { Audit } from './steps/audit.tsx';
import { Export } from './steps/export.tsx';
import './style.css';

const STEPS = [['import', 'Import', Import], ['inspect', 'Inspect', Inspect], ['map', 'Map', Map], ['customize', 'Customize', Customize], ['compare', 'Compare', Compare], ['audit', 'Audit', Audit], ['export', 'Export', Export]] as const;
export type StepId = (typeof STEPS)[number][0];
export interface StepProps {
  full: Full; setFull: (f: Full) => void; reload: () => Promise<void>; run: (kind: 'import' | 'remote' | 'preview' | 'release' | 'convert', body: unknown) => Promise<void>; edit: (label: string, change: Record<string, unknown>) => Promise<void>;
  busy: boolean; job: Job | null; selected: string | null; /** Marks an item, and opens Map unless `stay` is set. */ show: (node: string | null, stay?: boolean) => void; go: (s: StepId) => void; next: () => void; canVerify: boolean;
}
const where = (): { id: string | null; step: StepId } => { const [, id, step] = /^#\/([a-f0-9]{12})(?:\/(\w+))?/.exec(location.hash) ?? []; return { id: id ?? null, step: (STEPS.some(([s]) => s === step) ? step : 'import') as StepId }; };
const running = (j: Job | null | undefined): boolean => j?.status === 'queued' || j?.status === 'running';

function App(): JSX.Element {
  const [ready, setReady] = useState(false); const [fatal, setFatal] = useState(''); const [at, setAt] = useState(where); const [health, setHealth] = useState<Health | null>(null);
  // The check of this computer comes after the first screen, because it keeps the server busy for a moment.
  useEffect(() => { connect().then(() => { setReady(true); setAt(where()); setTimeout(() => void call<Health>('GET', '/api/health').then(setHealth, () => undefined), 500); }, (e: Error) => setFatal(e.message)); const f = (): void => setAt(where()); addEventListener('hashchange', f); return () => removeEventListener('hashchange', f); }, []);
  if (fatal) return <main class="solo"><h1>Liteforge</h1><Notice kind="error"><p>{fatal}</p></Notice><p>Start it with <code>npm start</code> and use the address it opens.</p></main>;
  if (!ready) return <main class="solo" aria-busy="true"><p>Opening Liteforge</p></main>;
  return at.id ? <Workspace key={at.id} id={at.id} step={at.step} health={health} /> : <Projects health={health} />;
}

function Projects({ health }: { health: Health | null }): JSX.Element {
  const [list, setList] = useState<Listed[] | null>(null); const [error, setError] = useState(''); const [asking, setAsking] = useState<Listed | null>(null); const dialog = useRef<HTMLDialogElement>(null);
  const load = (): Promise<void> => call<Listed[]>('GET', '/api/projects').then(setList, (e: Error) => setError(e.message)); useEffect(() => { void load(); }, []); useEffect(() => { if (asking) dialog.current?.showModal(); }, [asking]);
  const create = async (): Promise<void> => { try { const p = await call<{ id: string }>('POST', '/api/projects', { name: 'New project' }); location.hash = `#/${p.id}/import`; } catch (e) { setError((e as Error).message); } };
  const open = async (f: File): Promise<void> => { try { const r = await call<{ id: string }>('PUT', '/api/import-project', f); location.hash = `#/${r.id}/import`; } catch (e) { setError((e as Error).message); } };
  const warn = health?.items.filter((i) => !i.ok) ?? [];
  return <main class="solo wide"><header class="head"><h1>Liteforge</h1><p>Turn a static website into a WordPress theme that anyone can edit.</p></header>{error ? <Notice kind="error"><p>{error}</p></Notice> : null}
    <p class="row"><Button kind="main" onClick={() => void create()}>New project</Button><label class="btn plain">Open a project copy<input type="file" accept=".zip" class="sr" onChange={(e) => { const f = (e.target as HTMLInputElement).files?.[0]; if (f) void open(f); }} /></label></p>
    {list?.length ? <ul class="projects">{list.map((p) => <li key={p.id}><a href={`#/${p.id}/${p.imported ? 'inspect' : 'import'}`}><strong>{p.name}</strong><small>{p.imported ? plural(p.pages, 'page') : 'Nothing imported yet'}{p.ready ? ', ready to install' : ''}. Changed {new Date(p.updatedAt).toLocaleDateString()}</small></a><Button kind="quiet" aria-label={`Delete ${p.name}`} onClick={() => setAsking(p)}>Delete</Button></li>)}</ul> : list ? <p>No projects yet. Create one, then drop in the website’s folder.</p> : null}
    {warn.length ? <section><h2>This computer</h2><ul class="findings">{warn.map((i) => <li key={i.id} class="warning"><span class="tag">Set up</span><div><p>{i.label}</p><p class="help">{i.fix}</p></div></li>)}</ul></section> : null}
    <dialog ref={dialog} onClose={() => setAsking(null)} aria-labelledby="del"><h2 id="del">Delete {asking?.name}?</h2><p>This removes the project, its imported files and its exports from this computer. It cannot be undone.</p><p class="row"><Button kind="danger" onClick={() => { const p = asking!; dialog.current?.close(); void call('DELETE', `/api/projects/${p.id}`).then(load, (e: Error) => setError(e.message)); }}>Delete project</Button><Button onClick={() => dialog.current?.close()}>Keep it</Button></p></dialog></main>;
}

function Workspace({ id, step, health }: { id: string; step: StepId; health: Health | null }): JSX.Element {
  const [full, setFull] = useState<Full | null>(null); const [job, setJob] = useState<Job | null>(null); const [error, setError] = useState(''); const [saving, setSaving] = useState(false); const [selected, setSelected] = useState<string | null>(null);
  const latest = useRef<Full | null>(null); const queue = useRef<Promise<void>>(Promise.resolve()); const main = useRef<HTMLElement>(null); const put = useCallback((f: Full): void => { latest.current = f; setFull(f); }, []);
  const reload = useCallback(async (): Promise<void> => { try { const f = await callFull('GET', `/api/projects/${id}`, latest.current); put(f); setJob(f.jobs.find((j) => running(j)) ?? null); } catch (e) { setError((e as Error).message); } }, [id]);
  useEffect(() => { void reload(); return listen((j) => { if (j.project !== id) return; if (running(j)) { setJob(j); return; } setJob(null); if (j.status === 'failed') setError(j.error?.message ?? 'The step failed. Try again.'); void reload(); }); }, [id]);
  useEffect(() => { document.title = `${full?.project.doc.settings.name ?? 'Project'}: Liteforge`; }, [full?.project.doc.settings.name]); const first = useRef(true); useEffect(() => { if (first.current) { first.current = false; return; } main.current?.focus(); scrollTo(0, 0); }, [step]);
  const go = (s: StepId): void => { location.hash = `#/${id}/${s}`; };
  /** Edits run in order, each on the newest version, so fast changes never collide. */
  const edit = (label: string, change: Record<string, unknown>): Promise<void> => { setError(''); setSaving(true); queue.current = queue.current.then(async () => { try { put(await callFull('PATCH', `/api/projects/${id}`, latest.current, { rev: latest.current!.project.rev, label, ...change })); } catch (e) { setError((e as Error).message); if ((e as Failure).code === 'stale') await reload(); } }).finally(() => setSaving(false)); return queue.current; };
  const travel = async (w: 'undo' | 'redo'): Promise<void> => { try { put(await callFull('POST', `/api/projects/${id}/${w}`, latest.current, {})); } catch (e) { setError((e as Error).message); } };
  useEffect(() => { const k = (e: KeyboardEvent): void => { const t = e.target as HTMLElement; if (!(e.ctrlKey || e.metaKey) || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName)) return; if (e.key.toLowerCase() === 'z') { e.preventDefault(); void travel(e.shiftKey ? 'redo' : 'undo'); } else if (e.key.toLowerCase() === 'y') { e.preventDefault(); void travel('redo'); } }; addEventListener('keydown', k); return () => removeEventListener('keydown', k); }, [id]);
  const run = async (kind: 'import' | 'remote' | 'preview' | 'release' | 'convert', body: unknown): Promise<void> => { setError(''); setJob(await call<Job>('POST', `/api/projects/${id}/${kind}`, body)); };
  if (!full) return <main class="solo">{error ? <><Notice kind="error"><p>{error}</p></Notice><p><a href="#/">All projects</a></p></> : <p aria-busy="true">Opening project</p>}</main>;
  const i = STEPS.findIndex(([s]) => s === step); const View = STEPS[i]![2]; const has = Boolean(full.project.intake);
  const mark = (s: StepId): string => { const a = full.analysis?.findings.filter((f) => f.severity === 'error').length ?? 0; if (s === 'import') return full.pending ? 'Review' : has ? 'Done' : ''; if (s === 'inspect') return has ? (a ? `${a} to fix` : 'Done') : ''; if (s === 'compare') return full.compare ? (full.compare.rev !== full.project.rev ? 'Out of date' : full.compare.results.some((r) => r.status !== 'pass') ? 'Check' : 'Done') : ''; if (s === 'audit') return full.report ? (full.project.released?.rev !== full.project.rev ? 'Out of date' : full.report.ready ? 'Passed' : 'Not passed') : ''; return ''; };
  return <div class="shell"><a class="skip" href="#main" onClick={(e) => { e.preventDefault(); main.current?.focus(); }}>Skip to content</a>
    <aside><a class="home" href="#/">All projects</a><p class="name">{full.project.doc.settings.name}</p><nav aria-label="Steps"><ol>{STEPS.map(([s, label]) => <li key={s}><a href={`#/${id}/${s}`} aria-current={s === step ? 'step' : undefined} class={!has && s !== 'import' ? 'later' : ''}><span>{label}</span><small>{mark(s)}</small></a></li>)}</ol></nav>
      <div class="row"><Button kind="quiet" disabled={!full.history.undo || running(job)} onClick={() => void travel('undo')}>Undo</Button><Button kind="quiet" disabled={!full.history.redo || running(job)} onClick={() => void travel('redo')}>Redo</Button></div><p class="saved" role="status">{saving ? 'Saving' : 'All changes saved'}</p></aside>
    <main id="main" ref={main} tabIndex={-1}>{running(job) ? <Progress job={job!} cancel={() => void call('POST', `/api/jobs/${job!.id}/cancel`, {})} /> : null}{error ? <Notice kind="error"><p>{error} <Button kind="quiet" onClick={() => setError('')}>Dismiss</Button></p></Notice> : null}
      <View full={full} setFull={put} reload={reload} run={run} edit={edit} busy={running(job)} job={job} selected={selected} show={(n, stay) => { setSelected(n); if (n && !stay && step !== 'map') go('map'); }} go={go} next={() => go(STEPS[Math.min(i + 1, STEPS.length - 1)]![0])} canVerify={health?.canVerify ?? true} /></main></div>;
}
render(<App />, document.getElementById('app')!);
