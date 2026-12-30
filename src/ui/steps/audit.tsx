import type { JSX } from 'preact';
import { useState } from 'preact/hooks';
import { plural, type CheckResult } from '../api.ts';
import { Button, Field, Notice } from '../parts.tsx';
import type { StepProps } from '../app.tsx';

const GROUP = ['Import', 'Code quality', 'Content and links', 'Images and media', 'Appearance', 'Editing', 'Behavior and speed', 'Final ZIP']; const WORD = { pass: 'Pass', fail: 'Fail', blocked: 'Blocked', reviewed: 'Accepted' };
/** Checks where a person may accept a difference. Safety and editing checks are never on this list. */
const WAIVABLE = new Set(['visual', 'accessibility', 'theme-check']);
export function Audit({ full, run, edit, next, busy, job, canVerify }: StepProps): JSX.Element {
  const live = job?.kind === 'release' ? job.checks : null; const r = full.report; const checks = live ?? r?.checks ?? []; const bad = checks.filter((c) => c.mandatory && ['fail', 'blocked'].includes(c.status)).length; const old = Boolean(r && full.project.released?.rev !== full.project.rev);
  return <><header class="head"><h1>{live ? 'Checking the theme' : r ? (r.ready ? 'Ready to install' : `${plural(bad, 'check')} did not pass`) : 'Audit'}</h1><p>{r || live ? (old ? 'You have made changes since these results. Run the audit again.' : 'A theme ZIP is only made when every required check passes.') : 'The audit checks code, content, links, images, appearance, editing, accessibility, speed and the finished ZIP. It takes several minutes.'}</p></header>
    {canVerify ? null : <Notice kind="warn"><p>The audit needs the local WordPress tools. Run <code>npm run setup</code>, then reload.</p></Notice>}
    <p class="row"><Button kind="main" disabled={busy || !canVerify} onClick={() => void run('release', {})}>{r ? 'Run the audit again' : 'Run the audit'}</Button>{r?.ready && !old && !live ? <Button onClick={next}>Continue to Export</Button> : null}</p>
    {GROUP.map((g, i) => { const l = checks.filter((c) => c.gate === i); return l.length ? <section key={g}><h2>{g}</h2><ul class="checks">{l.map((c) => <Check key={c.id} c={c} accept={WAIVABLE.has(c.id) && c.status === 'fail' && !live ? (reason, by) => void edit('Accept findings', { exceptions: [...full.project.doc.exceptions.filter((x) => x.check !== c.id), ...c.findings.filter((f) => f.severity === 'error').map((f) => ({ check: c.id, finding: f.id, reason, by }))] }) : null} />)}</ul></section> : null; })}</>;
}
function Check({ c, accept }: { c: CheckResult; accept: ((reason: string, by: string) => void) | null }): JSX.Element {
  const [why, setWhy] = useState(''); const [by, setBy] = useState(''); const [open, setOpen] = useState(false);
  return <li><span class={`state ${c.status}`}>{WORD[c.status]}</span><div><strong>{c.title}</strong><p>{c.summary}</p>{c.findings.length ? <details open={c.status === 'fail'}><summary>{plural(c.findings.length, 'note')}</summary><ul>{c.findings.slice(0, 80).map((f) => <li key={f.id}>{f.message}{f.file ? <> <code>{f.file}{f.line ? `:${f.line}` : ''}</code></> : null}</li>)}</ul></details> : null}
    {accept ? (open ? <form onSubmit={(e) => { e.preventDefault(); accept(why.trim(), by.trim()); setOpen(false); }}><Field id={`w-${c.id}`} label="Why this is acceptable" help="It is recorded in the audit report. Run the audit again afterwards."><input id={`w-${c.id}`} type="text" value={why} onInput={(e) => setWhy((e.target as HTMLInputElement).value)} /></Field><Field id={`b-${c.id}`} label="Your name"><input id={`b-${c.id}`} type="text" value={by} onInput={(e) => setBy((e.target as HTMLInputElement).value)} /></Field><button class="btn plain" disabled={why.trim().length < 10 || !by.trim()}>Accept these findings</button></form> : <Button kind="quiet" onClick={() => setOpen(true)}>Accept with a reason</Button>) : null}</div></li>;
}
