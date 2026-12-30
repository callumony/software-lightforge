#!/usr/bin/env node
// liteforge start | stop | status | health | env start | env stop | key backup | key restore | key change
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const major = Number(process.versions.node.split('.')[0]);
if (major < 24) { console.error(`Liteforge needs Node.js 24 or newer. This is ${process.versions.node}. Get it from https://nodejs.org`); process.exit(1); }
const { HOME } = await import('../src/paths.ts');
const stateFile = path.join(HOME, 'server.json');
const [cmd = 'start', sub, file] = process.argv.slice(2).filter((a) => !a.startsWith('--'));
const flag = (n) => process.argv.includes(`--${n}`);
const read = () => { try { return JSON.parse(fs.readFileSync(stateFile, 'utf8')); } catch { return null; } };
const alive = async (s) => { try { return (await fetch(`${s.url}/`, { signal: AbortSignal.timeout(2000) })).ok; } catch { return false; } };
const open = (url) => {
  if (flag('no-open')) return;
  // The address is ours and has no spaces or shell characters.
  const [c, a] = process.platform === 'win32' ? ['rundll32', ['url.dll,FileProtocolHandler', url]] : process.platform === 'darwin' ? ['open', [url]] : ['xdg-open', [url]];
  spawn(c, a, { stdio: 'ignore', detached: true }).on('error', () => undefined).unref();
};

if (cmd === 'start') {
  const old = read();
  if (old && (await alive(old))) { console.log(`Liteforge is already running: ${old.url}/#token=${old.token}`); open(`${old.url}/#token=${old.token}`); process.exit(0); }
  const { serve } = await import('../src/server/http.ts');
  const { stopStarted } = await import('../src/verify/env.ts');
  const port = Number(process.env.LITEFORGE_PORT ?? 4780);
  const app = await serve(port).catch((e) => { if (e.code === 'EADDRINUSE' || e.code === 'EACCES') return serve(0); throw e; });
  fs.mkdirSync(HOME, { recursive: true });
  fs.writeFileSync(stateFile, JSON.stringify({ url: app.url, token: app.token, pid: process.pid }), { mode: 0o600 });
  console.log(`Liteforge is running: ${app.url}/#token=${app.token}\nPress Ctrl+C to stop.`);
  open(`${app.url}/#token=${app.token}`);
  let stopping = false;
  const stop = async () => { if (stopping) return; stopping = true; console.log('Stopping'); await app.close(); await stopStarted().catch((e) => console.error(e.message)); if (read()?.pid === process.pid) fs.rmSync(stateFile, { force: true }); process.exit(0); };
  process.on('SIGINT', stop); process.on('SIGTERM', stop); process.on('SIGHUP', stop);
  // A small file asks the server to stop, because Windows cannot send it a signal.
  const ask = `${stateFile}.stop`; fs.rmSync(ask, { force: true }); setInterval(() => { if (fs.existsSync(ask)) { fs.rmSync(ask, { force: true }); void stop(); } }, 500).unref();
} else if (cmd === 'stop') {
  const s = read();
  if (!s || !(await alive(s))) { fs.rmSync(stateFile, { force: true }); console.log('Liteforge is not running.'); }
  else { fs.writeFileSync(`${stateFile}.stop`, ''); const end = Date.now() + 15000; while ((await alive(s)) && Date.now() < end) await new Promise((r) => { setTimeout(r, 250); }); console.log((await alive(s)) ? 'Liteforge is still finishing a step. Try again in a moment.' : 'Stopped.'); }
  if (flag('all')) { const { stopAll } = await import('../src/verify/env.ts'); await stopAll(); console.log('Local WordPress stopped.'); }
} else if (cmd === 'status') { const s = read(); console.log(s && (await alive(s)) ? `Running at ${s.url}` : 'Not running'); }
else if (cmd === 'health') { const { health } = await import('../src/server/health.ts'); const h = await health(); for (const i of h.items) console.log(`${i.ok ? 'ok     ' : i.required ? 'MISSING' : 'later  '} ${i.label}: ${i.ok ? i.detail : i.fix}`); process.exitCode = h.ok ? 0 : 1; }
else if (cmd === 'env' && sub === 'stop') { const { stopAll } = await import('../src/verify/env.ts'); await stopAll(); console.log('Local WordPress stopped.'); }
else if (cmd === 'env' && sub === 'start') { const { serializerSite } = await import('../src/release/pipeline.ts'); console.log(`Local WordPress is ready: ${(await serializerSite()).site.url}`); }
else if (cmd === 'key' && ((['backup', 'restore'].includes(sub) && file) || sub === 'change')) {
  const keys = await import('../src/release/keys.ts');
  try {
    if (sub === 'backup') {
      const password = keys.backupKey(file);
      console.log(`Saved an encrypted copy of the signing key in ${path.resolve(file)}\nPassword: ${password}\nIt is not shown again. Keep it in another place than the file.`);
    } else if (sub === 'restore') {
      // Not as an argument, because the list of running programs and the history of the terminal would show it.
      const { createInterface } = await import('node:readline/promises');
      let password = process.env.LITEFORGE_KEY_PASSWORD;
      if (!password) { const ask = createInterface({ input: process.stdin, output: process.stdout }); password = await ask.question('Password: '); ask.close(); }
      console.log(keys.restoreKey(file, password, flag('replace')) === 'same' ? 'This computer already has this key.' : 'The signing key is restored. Updates made on this computer are accepted again.');
    } else {
      keys.changeKey();
      console.log('There is a new signing key, and the old one has signed it. Build and publish a new version of each theme, and save a copy of the new key with: liteforge key backup <file>');
    }
  } catch (e) { console.error(e.message); process.exitCode = 1; }
}
else { console.log('Use: liteforge start | stop [--all] | status | health | env start | env stop | key backup <file> | key restore <file> [--replace] | key change'); process.exitCode = 1; }
