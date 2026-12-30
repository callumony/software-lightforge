/** Small process helpers shared by the verification environment. */
import { spawn, execFile } from 'node:child_process';
import net from 'node:net';
import fs from 'node:fs';

export interface RunResult { code: number; stdout: string; stderr: string }

export function run(cmd: string, args: string[], opts: { cwd?: string; env?: NodeJS.ProcessEnv; input?: string; timeoutMs?: number; signal?: AbortSignal } = {}): Promise<RunResult> {
  return new Promise((resolve, reject) => {
    const p = spawn(cmd, args, { cwd: opts.cwd, env: opts.env ?? process.env, windowsHide: true, signal: opts.signal, stdio: ['pipe', 'pipe', 'pipe'] });
    const out: Buffer[] = [];
    const err: Buffer[] = [];
    const timer = opts.timeoutMs ? setTimeout(() => p.kill(), opts.timeoutMs) : undefined;
    p.stdout.on('data', (d) => out.push(d));
    p.stderr.on('data', (d) => err.push(d));
    p.on('error', (e) => { clearTimeout(timer); reject(e); });
    p.on('close', (code) => { clearTimeout(timer); resolve({ code: code ?? -1, stdout: Buffer.concat(out).toString('utf8'), stderr: Buffer.concat(err).toString('utf8') }); });
    p.stdin.end(opts.input ?? '');
  });
}

/** Starts a long-lived process that outlives this one. Returns its PID. */
export function daemon(cmd: string, args: string[], logFile: string, env: NodeJS.ProcessEnv = process.env, cwd?: string): number {
  const log = fs.openSync(logFile, 'a');
  const p = spawn(cmd, args, { detached: true, windowsHide: true, stdio: ['ignore', log, log], env, cwd });
  p.unref();
  fs.closeSync(log);
  if (!p.pid) throw new Error(`Could not start ${cmd}`);
  return p.pid;
}

export function freePort(): Promise<number> {
  return new Promise((resolve, reject) => {
    const s = net.createServer();
    s.on('error', reject);
    s.listen(0, '127.0.0.1', () => { const { port } = s.address() as net.AddressInfo; s.close(() => resolve(port)); });
  });
}

export async function waitForPort(port: number, timeoutMs = 20000): Promise<void> {
  const end = Date.now() + timeoutMs;
  while (Date.now() < end) {
    const ok = await new Promise<boolean>((r) => {
      const c = net.connect(port, '127.0.0.1', () => { c.destroy(); r(true); });
      c.on('error', () => r(false));
    });
    if (ok) return;
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error(`Port ${port} did not open within ${timeoutMs} ms`);
}

/** Image name for a PID, or null when it is not running. Guards against killing a recycled PID. */
export function processName(pid: number): Promise<string | null> {
  if (process.platform !== 'win32') {
    return Promise.resolve(fs.existsSync(`/proc/${pid}/comm`) ? fs.readFileSync(`/proc/${pid}/comm`, 'utf8').trim() : null);
  }
  return new Promise((resolve) => execFile('tasklist', ['/FI', `PID eq ${pid}`, '/FO', 'CSV', '/NH'], { windowsHide: true }, (_e, out) => {
    const m = /^"([^"]+)"/.exec(out ?? '');
    resolve(m ? m[1]! : null);
  }));
}

export async function stopPid(pid: number, expectedName: string): Promise<boolean> {
  const name = await processName(pid);
  if (!name || !name.toLowerCase().startsWith(expectedName.toLowerCase())) return false;
  try { process.kill(pid); } catch { return false; }
  return true;
}
