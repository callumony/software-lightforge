/** Gate runner shared by the app, the command line and CI. A gate that cannot run is blocked, never passed. */
import fs from 'node:fs/promises';
import path from 'node:path';
import type { Browser } from 'playwright';
import type { CheckResult, Finding, IntakeResult, ProjectSettings } from '../contracts/types.ts';
import type { BuildResult } from '../core/build.ts';
import type { SiteState } from '../verify/env.ts';

export interface Outcome { status?: CheckResult['status']; summary: string; findings?: Finding[]; evidence?: string[] }
export interface GateContext {
  staged: string; build: BuildResult; intake: IntakeResult; settings: ProjectSettings; evidence: string; signal?: AbortSignal; browser: Browser;
  sites: Record<string, SiteState>; shared: Map<string, unknown>;
}
export interface Gate { id: string; gate: number; title: string; mandatory?: boolean; /** Findings may be accepted with a written reason. */ waivable?: boolean; run: (c: GateContext) => Promise<Outcome> }
export interface Exception { check: string; finding: string; reason: string; by: string; date: string }

export const finding = (code: string, message: string, more: Partial<Finding> = {}): Finding => ({ id: `${code}:${more.file ?? ''}:${more.line ?? ''}:${more.node ?? more.url ?? message}`, severity: 'error', code, message, ...more });
export const pass = (summary: string, findings: Finding[] = [], evidence: string[] = []): Outcome => ({ status: 'pass', summary, findings, evidence });
/** Fails when any finding is an error. */
export const judge = (ok: string, bad: string, findings: Finding[], evidence: string[] = []): Outcome => { const n = findings.filter((f) => f.severity === 'error').length; return { status: n ? 'fail' : 'pass', summary: n ? `${bad}: ${n}` : ok, findings, evidence }; };

/** Removes personal paths, so reports can be shared. */
export const scrub = (s: string): string => s.replace(/[A-Za-z]:[\\/]Users[\\/][^\\/\s"']+/g, '<home>').replace(/\/(home|Users)\/[^/\s"']+/g, '<home>');

export async function runGate(g: Gate, c: GateContext, exceptions: Exception[]): Promise<CheckResult> {
  const t = performance.now();
  let o: Outcome;
  try { c.signal?.throwIfAborted(); o = await g.run(c); } catch (e) {
    if (c.signal?.aborted) throw e;
    o = { status: 'blocked', summary: `The check could not run: ${scrub((e as Error).message.split('\n')[0]!.slice(0, 300))}` };
  }
  let status = o.status ?? 'blocked';
  const errors = (o.findings ?? []).filter((f) => f.severity === 'error');
  const accepted = errors.filter((f) => exceptions.some((x) => x.check === g.id && x.finding === f.id && x.reason.trim().length >= 10));
  if (status === 'fail' && g.waivable && errors.length && accepted.length === errors.length) { status = 'reviewed'; o.summary += `. Accepted by ${[...new Set(exceptions.filter((x) => x.check === g.id).map((x) => x.by))].join(', ')} with a written reason`; }
  const r: CheckResult = { id: g.id, gate: g.gate, title: g.title, status, summary: o.summary, evidence: (o.evidence ?? []).map((e) => path.relative(c.evidence, e).split(path.sep).join('/')), findings: (o.findings ?? []).map((f) => ({ ...f, message: scrub(f.message) })), durationMs: Math.round(performance.now() - t), mandatory: g.mandatory !== false };
  await fs.mkdir(path.join(c.evidence, 'checks'), { recursive: true });
  await fs.writeFile(path.join(c.evidence, 'checks', `${g.id}.json`), JSON.stringify(r, null, 1));
  return r;
}
