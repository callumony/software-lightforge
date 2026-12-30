import type { JSX } from 'preact';
import { useState } from 'preact/hooks';
import { call, size, type Full } from '../api.ts';
import { Button, Field, Notice } from '../parts.tsx';
import type { StepProps } from '../app.tsx';

const PLATFORM: [string, string, string][] = [
  ['shopify', 'Shopify', 'A theme you upload to your store, with your sections, text, pictures and cards as theme editor settings.'],
  ['squarespace', 'Squarespace', 'An import file for your pages, address changes, and a sheet with every text, picture and color to copy. Squarespace does not accept outside themes.'],
  ['wix', 'Wix', 'Collection files, address changes, and a sheet with every text, picture and color to copy. Wix does not accept outside themes.'],
];

function Platforms({ full, run, busy }: Pick<StepProps, 'full' | 'run' | 'busy'>): JSX.Element {
  const [site, setSite] = useState(''); const [error, setError] = useState(''); const make = async (platform: string): Promise<void> => { setError(''); try { await run('convert', { platform, ...(platform === 'squarespace' && site.trim() ? { siteUrl: site.trim() } : {}) }); } catch (e) { setError((e as Error).message); } };
  return <section><h2>Other platforms</h2><p>These are separate from the WordPress theme and its audit. Each one comes with its own instructions.</p>{error ? <Notice kind="error"><p>{error}</p></Notice> : null}
    <ul class="files big">{PLATFORM.map(([id, name, about]) => { const r = full.exports[id]; return <li key={id}><span><strong>{name}</strong><br /><small>{about}</small>
      {id === 'squarespace' ? <Field id="live" label="Address of your current site" help="Optional. Squarespace copies the pictures from there, so the site has to stay online during the import."><input id="live" type="text" inputMode="url" placeholder="https://" aria-describedby="live-help" value={site} onInput={(e) => setSite((e.target as HTMLInputElement).value)} /></Field> : null}
      {r ? <small><br />{size(r.bytes)}, made {new Date(r.at).toLocaleString()}{r.rev === full.project.rev ? '' : '. You have made changes since'}</small> : null}{r?.notes.length ? <details><summary>{r.notes.length === 1 ? '1 thing' : `${r.notes.length} things`} to check</summary><ul>{r.notes.map((x) => <li key={x.message}>{x.message}. {x.fix}</li>)}</ul></details> : null}</span>
      <span class="row">{r ? <a class="btn plain" href={`/api/projects/${full.project.id}/exports/${id}`} download aria-label={`Download for ${name}`}>Download</a> : null}<Button disabled={busy || !full.project.intake} onClick={() => void make(id)} aria-label={`${r ? 'Make again' : 'Create'} for ${name}`}>{r ? 'Make again' : 'Create'}</Button></span></li>; })}</ul></section>;
}

export function Export({ full, setFull, run, go, busy }: StepProps): JSX.Element {
  const r = full.report; const id = full.project.id; const [name, setName] = useState(''); const [error, setError] = useState(''); const old = full.project.released?.rev !== full.project.rev; const slug = full.project.doc.settings.slug;
  const act = async (m: string, p: string, b?: unknown): Promise<void> => { setError(''); try { setFull(await call<Full>(m, `/api/projects/${id}/${p}`, b)); } catch (e) { setError((e as Error).message); } };
  const about = (f: string): string => (f === `${slug}.zip` ? 'The theme. Upload this one in WordPress: Appearance, Themes, Add New Theme.' : f === 'liteforge-site-tools.zip' ? 'Optional. Keeps the site features if you change theme later.' : f === 'update.json' ? 'For sites that already have the theme. Upload it to the update address together with the theme ZIP.' : f === 'HOW-TO-UPDATE.txt' ? 'How to release new versions, and how to keep the signing key safe.' : f.includes('encrypted') ? 'The same theme with a password.' : 'Everything together, with guides and the audit report. Not for uploading.');
  return <><header class="head"><h1>Export</h1><p>{r?.ready ? 'These are the exact files that passed the audit.' : 'A theme ZIP appears here after the audit passes.'}</p></header>{error ? <Notice kind="error"><p>{error}</p></Notice> : null}
    {r?.ready ? <>{old ? <Notice kind="warn"><p>You have made changes since this audit. <Button kind="quiet" onClick={() => go('audit')}>Run the audit again</Button></p></Notice> : null}<ul class="files big">{r.artifacts.map((a) => <li key={a.file}><span><strong>{a.file}</strong> {size(a.bytes)}<br /><small>{about(a.file)}</small></span><a class={`btn ${a.file === `${slug}.zip` ? 'main' : 'plain'}`} href={`/api/projects/${id}/download/${a.file}`} download>Download</a></li>)}</ul></> : <p><Button kind="main" onClick={() => go('audit')}>Go to Audit</Button></p>}
    {r ? <p><a href={`/api/projects/${id}/evidence/report.html`} target="_blank" rel="noopener">Open the audit report</a></p> : null}
    <Platforms full={full} run={run} busy={busy} />
    <section><h2>Snapshots</h2><p>A snapshot saves your choices so you can come back to them.</p><form class="row" onSubmit={(e) => { e.preventDefault(); void act('POST', 'snapshots', { name }).then(() => setName('')); }}><label class="sr" for="snap">Snapshot name</label><input id="snap" type="text" placeholder="Before new colors" value={name} onInput={(e) => setName((e.target as HTMLInputElement).value)} /><button class="btn plain" disabled={!name.trim()}>Save snapshot</button></form>
      <ul class="files">{full.snapshots.map((s) => <li key={s.id}><span>{s.name}<br /><small>{new Date(s.at).toLocaleString()}</small></span><span class="row"><Button disabled={busy} onClick={() => void act('POST', `snapshots/${s.id}/restore`, { rev: full.project.rev })}>Restore</Button><Button kind="quiet" onClick={() => void act('DELETE', `snapshots/${s.id}`)}>Delete</Button></span></li>)}</ul></section>
    <section><h2>Project copy</h2><p>Save the source files and your choices to continue on another computer.</p><p><a class="btn plain" href={`/api/projects/${id}/export`} download>Download project</a></p></section></>;
}
