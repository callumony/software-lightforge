/** Long work, one job at a time, with progress, cancel and recovery after a crash. */
import { randomBytes } from 'node:crypto';
import { EventEmitter } from 'node:events';
import type { CheckResult } from '../contracts/types.ts';
import { scrub } from '../release/gate.ts';

export type JobKind = 'import' | 'analyze' | 'preview' | 'release' | 'export' | 'image' | 'remote';
export interface Job { id: string; project: string; kind: JobKind; status: 'queued' | 'running' | 'done' | 'failed' | 'cancelled'; stage: string; done: number; total: number; startedAt: string; finishedAt: string | null; error: { code: string; message: string } | null; checks: CheckResult[]; result: unknown }
export interface JobContext { signal: AbortSignal; progress: (stage: string, done: number, total: number) => void; check: (c: CheckResult) => void }

const jobs = new Map<string, Job>(); const aborts = new Map<string, AbortController>(); const waiting: { id: string; run: () => void }[] = []; let busy = false; const KEEP = 40;
export const events = new EventEmitter().setMaxListeners(50);
const emit = (j: Job): void => { events.emit('job', j); };

export function start(project: string, kind: JobKind, run: (c: JobContext) => Promise<unknown>): Job {
  for (const j of jobs.values()) if (j.project === project && ['queued', 'running'].includes(j.status)) throw Object.assign(new Error('Another step is still running for this project. Wait for it or cancel it.'), { status: 409, code: 'busy' });
  const j: Job = { id: randomBytes(6).toString('hex'), project, kind, status: 'queued', stage: 'waiting', done: 0, total: 1, startedAt: new Date().toISOString(), finishedAt: null, error: null, checks: [], result: null };
  const ac = new AbortController(); jobs.set(j.id, j); aborts.set(j.id, ac); let last = 0;
  const go = async (): Promise<void> => {
    j.status = 'running'; emit(j);
    try {
      j.result = await run({ signal: ac.signal, progress: (stage, done, total) => { const change = stage !== j.stage; j.stage = stage; j.done = done; j.total = Math.max(1, total); if (change || Date.now() - last > 200) { last = Date.now(); emit(j); } }, check: (c) => { j.checks.push(c); emit(j); } }) ?? null;
      finish('done');
    } catch (e) {
      const x = e as Error & { code?: string }; if (!ac.signal.aborted) j.error = { code: typeof x.code === 'string' ? x.code : 'failed', message: scrub(x.message.split('\n')[0]!.slice(0, 400)) };
      finish(ac.signal.aborted ? 'cancelled' : 'failed');
    }
  };
  const finish = (s: Job['status']): void => { j.status = s; j.finishedAt = new Date().toISOString(); aborts.delete(j.id); emit(j);
    // Old finished jobs are only kept for the interface.
    for (const [id, old] of [...jobs].slice(0, -KEEP)) if (old.finishedAt) jobs.delete(id);
  };
  // A step that has not started yet is cancelled at once.
  ac.signal.addEventListener('abort', () => { const i = waiting.findIndex((w) => w.id === j.id); if (i >= 0) { waiting.splice(i, 1); finish('cancelled'); } }, { once: true });
  const next = (): void => { const n = waiting.shift(); if (n) n.run(); else busy = false; };
  const task = (): void => { busy = true; void go().finally(next); };
  if (busy) waiting.push({ id: j.id, run: task }); else task();
  emit(j); return j;
}
export const cancel = (id: string): boolean => { const a = aborts.get(id); a?.abort(new Error('Cancelled')); return Boolean(a); };
export const jobsOf = (project: string): Job[] => [...jobs.values()].filter((j) => j.project === project);
export const forgetJobs = (project: string): void => { for (const j of jobsOf(project)) if (j.finishedAt) jobs.delete(j.id); };
export const getJob = (id: string): Job | undefined => jobs.get(id);
export async function cancelAll(): Promise<void> { for (const a of aborts.values()) a.abort(new Error('Stopping')); const end = Date.now() + 10000; while (aborts.size && Date.now() < end) await new Promise((r) => { setTimeout(r, 50); }); }
