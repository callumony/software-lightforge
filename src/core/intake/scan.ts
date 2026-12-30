/** Local malware scan through Microsoft Defender, or ClamAV elsewhere. Nothing is uploaded. */
import fs from 'node:fs';
import path from 'node:path';
import type { ScanReport } from '../../contracts/types.ts';
import { run } from '../../verify/proc.ts';

export function dirStats(dir: string): { files: number; bytes: number } {
  let files = 0;
  let bytes = 0;
  for (const e of fs.readdirSync(dir, { withFileTypes: true, recursive: true })) if (e.isFile()) { files++; bytes += fs.statSync(path.join(e.parentPath, e.name)).size; }
  return { files, bytes };
}

export async function scanDirectory(dir: string, signal?: AbortSignal): Promise<ScanReport> {
  const base: ScanReport = { scanner: 'none', engineVersion: null, signatureVersion: null, signatureDate: null, scannedAt: new Date().toISOString(), coverage: dirStats(dir), status: 'unverified', threats: [] };
  if (process.env.LITEFORGE_DISABLE_SCAN === '1') return { ...base, error: 'Scanning is disabled by LITEFORGE_DISABLE_SCAN' };
  try { return process.platform === 'win32' ? await defender(dir, base, signal) : await clamav(dir, base, signal); }
  catch (e) { return { ...base, error: `Scan did not run: ${(e as Error).message}` }; }
}

async function defender(dir: string, base: ScanReport, signal?: AbortSignal): Promise<ScanReport> {
  const platform = path.join(process.env.ProgramData ?? 'C:\\ProgramData', 'Microsoft', 'Windows Defender', 'Platform');
  const versions = fs.existsSync(platform) ? fs.readdirSync(platform).sort((a, b) => a.localeCompare(b, undefined, { numeric: true })) : [];
  const exe = [...versions.reverse().map((v) => path.join(platform, v, 'MpCmdRun.exe')), 'C:\\Program Files\\Windows Defender\\MpCmdRun.exe'].find((p) => fs.existsSync(p));
  if (!exe) return { ...base, error: 'Microsoft Defender was not found' };
  const info = await run('powershell', ['-NoProfile', '-NonInteractive', '-Command', "$s=Get-MpComputerStatus; @{e=$s.AMProductVersion;v=$s.AntivirusSignatureVersion;d=$s.AntivirusSignatureLastUpdated.ToUniversalTime().ToString('o');on=$s.AMServiceEnabled}|ConvertTo-Json -Compress"], { timeoutMs: 30000, signal });
  const s = JSON.parse(info.stdout.trim()) as { e: string; v: string; d: string; on: boolean };
  const report: ScanReport = { ...base, scanner: 'Microsoft Defender', engineVersion: s.e, signatureVersion: s.v, signatureDate: s.d };
  if (!s.on) return { ...report, error: 'The Microsoft Defender service is off' };
  if (Date.now() - Date.parse(s.d) > 7 * 864e5) return { ...report, error: 'Defender signatures are more than 7 days old. Update them and scan again.' };
  const r = await run(exe, ['-Scan', '-ScanType', '3', '-File', dir, '-DisableRemediation'], { timeoutMs: 300000, signal });
  if (r.code === 0) return { ...report, status: 'clean' };
  const threats = [...r.stdout.matchAll(/Threat\s*:\s*(.+)/g)].map((m) => m[1]!.trim());
  if (r.code === 2 && threats.length) return { ...report, status: 'infected', threats: [...new Set(threats)] };
  return { ...report, error: `Defender ended with code ${r.code}` };
}

async function clamav(dir: string, base: ScanReport, signal?: AbortSignal): Promise<ScanReport> {
  const v = await run('clamscan', ['--version'], { timeoutMs: 15000, signal });
  const m = /ClamAV ([\d.]+)\/(\d+)\/(.+)/.exec(v.stdout);
  if (!m) return { ...base, error: 'ClamAV signatures were not found' };
  const report: ScanReport = { ...base, scanner: 'ClamAV', engineVersion: m[1]!, signatureVersion: m[2]!, signatureDate: new Date(m[3]!).toISOString() };
  const r = await run('clamscan', ['-r', '--no-summary', '--infected', dir], { timeoutMs: 600000, signal });
  if (r.code === 0) return { ...report, status: 'clean' };
  if (r.code === 1) return { ...report, status: 'infected', threats: r.stdout.trim().split('\n').map((l) => l.replace(/^.*?: /, '')) };
  return { ...report, error: `clamscan ended with code ${r.code}` };
}
