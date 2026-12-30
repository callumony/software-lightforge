/** What works on this computer. Editing never depends on any of these. */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { HOME, REPO_ROOT, toolDir } from '../paths.ts';
import { PINS } from '../verify/env.ts';

export interface HealthItem { id: string; label: string; ok: boolean; required: boolean; detail: string; fix: string }
export async function health(): Promise<{ ok: boolean; canVerify: boolean; items: HealthItem[] }> {
  const items: HealthItem[] = []; const add = (id: string, label: string, ok: boolean, required: boolean, detail: string, fix: string): void => { items.push({ id, label, ok, required, detail: ok ? detail : '', fix: ok ? '' : fix }); };
  const major = Number(process.versions.node.split('.')[0]); add('node', 'Node.js 24 or newer', major >= 24, true, process.versions.node, 'Install Node.js 24 from nodejs.org');
  add('ui', 'App files', fs.existsSync(path.join(REPO_ROOT, 'dist/ui/index.html')), true, 'Built', 'Run: npm run build');
  let free = 0; try { const s = fs.statfsSync(fs.existsSync(HOME) ? HOME : os.homedir()); free = s.bavail * s.bsize; } catch { /* unknown file system */ }
  add('disk', 'Disk space', free > 3e9, false, `${(free / 1e9).toFixed(0)} GB free`, 'Free at least 3 GB');
  const missing = Object.keys(PINS.tools).filter((t) => !fs.existsSync(toolDir(t)) || !fs.readdirSync(toolDir(t)).length); add('tools', 'Local WordPress tools', !missing.length, false, `${Object.keys(PINS.tools).length} tools, all pinned`, `Run: npm run setup. Missing: ${missing.join(', ')}`);
  const { chromium } = await import('playwright'); add('browser', 'Chromium for comparisons', fs.existsSync(chromium.executablePath()), false, 'Installed', 'Run: npm run setup');
  const scanner = process.platform === 'win32' ? fs.existsSync(path.join(process.env.ProgramData ?? 'C:\\ProgramData', 'Microsoft/Windows Defender/Platform')) || fs.existsSync('C:\\Program Files\\Windows Defender\\MpCmdRun.exe') : (process.env.PATH ?? '').split(path.delimiter).some((d) => fs.existsSync(path.join(d, 'clamscan')));
  add('scan', 'Malware scanner', scanner, false, process.platform === 'win32' ? 'Microsoft Defender' : 'ClamAV', process.platform === 'win32' ? 'Turn on Microsoft Defender' : 'Install ClamAV');
  add('phpqa', 'PHP checking tools', fs.existsSync(path.join(REPO_ROOT, 'tools/php/vendor/bin/phpcs')), false, 'Installed', 'Run: npm run setup');
  const ok = (r: boolean): boolean => items.every((i) => i.ok || (r && !i.required)); return { ok: ok(true), canVerify: ok(false), items };
}
