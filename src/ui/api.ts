/** Talks to the local server. The session token arrives in the address once and stays in this tab. */
import type { CheckResult, Finding, IntakeResult, Override, ProjectSettings, SemNode } from '../contracts/types.ts';
import type { Analysis, Exported, Reimport } from '../server/work.ts';
import type { Job } from '../server/jobs.ts';
import type { RemoteResult } from '../core/intake/remote.ts';
export type { Analysis, Exported, CheckResult, Finding, IntakeResult, Job, Override, ProjectSettings, Reimport, SemNode };

export interface Listed { id: string; name: string; updatedAt: string; pages: number; ready: boolean; imported: boolean }
export interface Compared { page: string; width: number; changed: number; heights: [number, number]; overflow: [number, number]; issues: { node: string; kind: string; detail: string }[]; files: { source: string; wp: string; diff: string }; status: 'pass' | 'review' | 'fail' }
export interface CompareData { rev: number; wp: string; notes: string[]; problems: { tree: string; block: string; message: string }[]; images: { source: string; output: string; bytesBefore: number; bytesAfter: number; quality: number | 'lossless'; psnr: number | null }[]; pages: { key: string; title: string; route: string; file: string }[]; results: Compared[] }
export interface Report { ready: boolean; finishedAt: string; checks: CheckResult[]; artifacts: { file: string; sha256: string; bytes: number }[] }
export interface Exception { check: string; finding: string; reason: string; by: string }
export interface Full {
  project: { id: string; rev: number; updatedAt: string; doc: { settings: ProjectSettings; overrides: Record<string, Override>; exceptions: Exception[] }; intake: IntakeResult | null; built: { rev: number } | null; released: { rev: number; ready: boolean } | null };
  history: { undo: number; redo: number }; snapshots: { id: string; name: string; at: string; automatic: boolean }[]; analysis: Analysis | null; remote: RemoteResult[] | null; pending: Omit<Reimport, 'intake'> | null; compare: CompareData | null; report: Report | null; exports: Record<string, Exported>; jobs: Job[]; versions: Record<Large, string>;
}
type Large = 'analysis' | 'compare' | 'report';
export interface Health { ok: boolean; canVerify: boolean; items: { id: string; label: string; ok: boolean; required: boolean; detail: string; fix: string }[] }

let token = sessionStorage.getItem('liteforge') ?? '';
export class Failure extends Error { code: string; constructor(code: string, message: string) { super(message); this.code = code; } }

export async function connect(): Promise<void> {
  const given = /[#&]token=([\w-]+)/.exec(location.hash)?.[1];
  if (given) { token = given; sessionStorage.setItem('liteforge', token); history.replaceState(null, '', location.pathname); }
  await call('POST', '/api/session', { token });
}
export async function call<T>(method: string, path: string, body?: unknown, has?: string): Promise<T> {
  const raw = body instanceof Blob;
  const r = await fetch(path, { method, headers: { ...(has ? { 'X-Liteforge-Has': has } : {}), ...(method === 'GET' ? {} : { 'X-Liteforge-Token': token }), ...(body !== undefined && !raw ? { 'Content-Type': 'application/json' } : {}) }, ...(body !== undefined ? { body: raw ? body : JSON.stringify(body) } : {}) }).catch(() => { throw new Failure('offline', 'Liteforge has stopped. Start it again, then reload this page.'); });
  const data = await r.json().catch(() => null) as T & { code?: string; message?: string };
  if (!r.ok) throw new Failure(data?.code ?? 'failed', data?.message ?? 'Something went wrong. Try again.');
  return data;
}
/** Asks for a project and names the large parts that are here already, so that only changed ones are sent. */
export async function callFull(method: string, path: string, old: Full | null, body?: unknown): Promise<Full> {
  const f = await call<Full>(method, path, body, old ? Object.entries(old.versions).map(([k, v]) => `${k}=${v}`).join(',') : undefined);
  if (old) for (const k of ['analysis', 'compare', 'report'] as const) if (!(k in f)) Object.assign(f, { [k]: old[k] });
  return f;
}
export function listen(fn: (j: Job) => void): () => void { const s = new EventSource('/api/events'); s.onmessage = (e) => fn(JSON.parse(e.data as string) as Job); return () => s.close(); }

export const size = (n: number): string => (n < 1024 ? `${n} B` : n < 1048576 ? `${Math.round(n / 1024)} KB` : `${(n / 1048576).toFixed(1)} MB`);
export const plural = (n: number, one: string, many = `${one}s`): string => `${n} ${n === 1 ? one : many}`;
export const BLOCKS: Record<string, string> = { 'core/group': 'Group', 'core/heading': 'Heading', 'core/paragraph': 'Paragraph', 'core/image': 'Image', 'core/buttons': 'Buttons', 'core/button': 'Button', 'core/list': 'List', 'core/list-item': 'List item', 'core/quote': 'Quote', 'core/table': 'Table', 'core/navigation': 'Menu', 'core/site-title': 'Site name', 'core/site-logo': 'Logo', 'core/details': 'Details', 'kadence/rowlayout': 'Kadence row', 'kadence/column': 'Kadence column', 'kadence/accordion': 'Kadence accordion', 'kadence/pane': 'Accordion item', 'kadence/tabs': 'Kadence tabs', 'liteforge/form': 'Form', 'liteforge/form-field': 'Form field', 'liteforge/form-submit': 'Submit button' };
export const blockName = (b: string | null): string => (b ? BLOCKS[b] ?? b.split('/')[1]!.replace(/-/g, ' ').replace(/^./, (c) => c.toUpperCase()) : 'Part of its parent');
