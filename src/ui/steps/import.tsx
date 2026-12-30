import type { JSX } from 'preact';
import { useRef, useState } from 'preact/hooks';
import { call, plural, type Reimport } from '../api.ts';
import { Button, Field, Notice } from '../parts.tsx';
import type { StepProps } from '../app.tsx';
import { Automatic } from './remote.tsx';

interface Picked { path: string; file: File }
/** Reads dropped folders as well as files. */
async function dropped(e: DragEvent): Promise<Picked[]> {
  const out: Picked[] = []; const entries = [...(e.dataTransfer?.items ?? [])].map((i) => i.webkitGetAsEntry()).filter(Boolean) as FileSystemEntry[];
  const walk = async (x: FileSystemEntry): Promise<void> => {
    if (x.isFile) { const file = await new Promise<File>((ok, no) => { (x as FileSystemFileEntry).file(ok, no); }); out.push({ path: x.fullPath.slice(1), file }); return; }
    const reader = (x as FileSystemDirectoryEntry).createReader();
    for (;;) { const part = await new Promise<FileSystemEntry[]>((ok, no) => { reader.readEntries(ok, no); }); if (!part.length) break; for (const y of part) await walk(y); }
  };
  for (const x of entries) await walk(x);
  const top = entries.length === 1 && entries[0]!.isDirectory ? `${entries[0]!.name}/` : '';
  return out.map((p) => ({ ...p, path: top && p.path.startsWith(top) ? p.path.slice(top.length) : p.path }));
}

export function Import({ full, run, busy, reload, next, edit, go }: StepProps): JSX.Element {
  const [files, setFiles] = useState<Picked[]>([]); const [over, setOver] = useState(false); const [sent, setSent] = useState<number | null>(null); const [replace, setReplace] = useState(false); const [name, setName] = useState('index.html'); const [code, setCode] = useState(''); const [error, setError] = useState(''); const [design, setDesign] = useState(true);
  const pictures = files.length > 0 && !code.trim() && files.every((f) => /\.(png|jpe?g|webp)$/i.test(f.path));
  const pick = useRef<HTMLInputElement>(null); const folder = useRef<HTMLInputElement>(null); const id = full.project.id; const intake = full.project.intake;
  const away = full.analysis?.remote?.filter((x) => !x.file).length ?? 0;
  const add = (l: Picked[]): void => { setError(''); setFiles((f) => [...f.filter((x) => !l.some((y) => y.path === x.path)), ...l]); };
  const chosen = (e: Event): void => { const i = e.target as HTMLInputElement; const l = [...(i.files ?? [])]; const root = l[0]?.webkitRelativePath.split('/')[0]; add(l.map((file) => ({ path: file.webkitRelativePath && root ? file.webkitRelativePath.slice(root.length + 1) : file.name, file }))); i.value = ''; };
  const send = async (): Promise<void> => {
    setError('');
    try {
      await call('DELETE', `/api/projects/${id}/incoming`);
      if (code.trim()) await call('POST', `/api/projects/${id}/paste`, { name, text: code });
      let i = 0; for (const f of files) { setSent(i++); await call('PUT', `/api/projects/${id}/incoming/${f.path.split('/').map(encodeURIComponent).join('/')}`, f.file); }
      await run('import', { mode: replace ? 'replace' : 'add', design: pictures && design }); setFiles([]); setCode('');
    } catch (e) { setError((e as Error).message); } finally { setSent(null); }
  };
  if (full.pending) return <Changes full={full.pending} id={id} reload={reload} />;
  return <>
    <header class="head"><h1>{intake ? 'Import more files' : 'Import a website'}</h1><p>Use website files, or pictures of page designs. Everything stays on this computer, and scripts are read but never run.</p></header>
    {intake ? <Notice kind="ok"><p>{plural(intake.files.length, 'file')} imported. <Button kind="quiet" onClick={next}>Continue to Inspect</Button></p></Notice> : null}
    {away ? <Notice kind="warn"><p>{plural(away, 'picture')} on your pages {away === 1 ? 'is' : 'are'} still on other sites. <Button kind="quiet" onClick={() => go('inspect')}>Choose which to download</Button></p></Notice> : null}
    <div class={`drop ${over ? 'over' : ''}`} onDragOver={(e) => { e.preventDefault(); setOver(true); }} onDragLeave={() => setOver(false)} onDrop={(e) => { e.preventDefault(); setOver(false); void dropped(e).then(add, () => setError('Those files could not be read. Try the buttons below.')); }}>
      <p><strong>Drop a folder, a ZIP or files here</strong></p>
      <p class="row"><Button onClick={() => folder.current?.click()}>Choose a folder</Button><Button onClick={() => pick.current?.click()}>Choose files or a ZIP</Button></p>
      <input ref={folder} type="file" hidden multiple onChange={chosen} {...{ webkitdirectory: true }} /><input ref={pick} type="file" hidden multiple onChange={chosen} />
    </div>
    <details class="paste" open={Boolean(code)}><summary>Paste code instead</summary><Field id="paste-name" label="File name"><input id="paste-name" type="text" value={name} onInput={(e) => setName((e.target as HTMLInputElement).value)} /></Field><Field id="paste-code" label="Code" help="Add images and stylesheets above. They are matched by the paths in your code."><textarea id="paste-code" rows={10} spellcheck={false} class="code" value={code} onInput={(e) => setCode((e.target as HTMLTextAreaElement).value)} /></Field></details>
    {files.length ? <section><h2>{plural(files.length, 'file')} chosen</h2><ul class="files">{files.slice(0, 60).map((f) => <li key={f.path}><span>{f.path}</span><Button kind="quiet" aria-label={`Remove ${f.path}`} onClick={() => setFiles(files.filter((x) => x !== f))}>Remove</Button></li>)}</ul>{files.length > 60 ? <p class="help">And {files.length - 60} more.</p> : null}</section> : null}
    {pictures ? <div class="toggle"><input type="checkbox" id="design" checked={design} onChange={(e) => setDesign((e.target as HTMLInputElement).checked)} aria-describedby="design-help" /><label for="design">These are pictures of whole pages. Make editable pages from them</label><p class="help" id="design-help">Text is read and the layout is measured on this computer. You get a draft to check and finish: a picture does not show fonts, links or the phone layout.{intake ? ' The draft replaces the files you imported before, after you review it.' : ''} Name the main page “home”.</p></div> : null}
    {intake && !(pictures && design) ? <div class="toggle"><input type="checkbox" id="replace" checked={replace} onChange={(e) => setReplace((e.target as HTMLInputElement).checked)} aria-describedby="replace-help" /><label for="replace">This is a complete new copy of the site</label><p class="help" id="replace-help">Files that are missing from the new copy will be removed. You review the changes first.</p></div> : null}
    {pictures && design ? null : <Automatic full={full} edit={edit} busy={busy} />}
    {error ? <Notice kind="error"><p>{error}</p></Notice> : null}
    <p><Button kind="main" disabled={busy || sent !== null || (!files.length && !code.trim())} onClick={() => void send()}>{sent === null ? 'Import' : `Copying ${sent + 1} of ${files.length}`}</Button></p>
  </>;
}

function Changes({ full: r, id, reload }: { full: Omit<Reimport, 'intake'>; id: string; reload: () => Promise<void> }): JSX.Element {
  const [choice, setChoice] = useState<Record<string, 'keep' | 'source'>>({}); const [error, setError] = useState('');
  const act = async (what: 'accept' | 'discard'): Promise<void> => { try { await call('POST', `/api/projects/${id}/reimport/${what}`, { choices: choice }); await reload(); } catch (e) { setError((e as Error).message); } };
  const left = r.conflicts.filter((c) => !choice[c.node]).length; const list = (t: string, l: string[]): JSX.Element | null => (l.length ? <details><summary>{plural(l.length, 'file')} {t}</summary><ul class="files">{l.map((x) => <li key={x}>{x}</li>)}</ul></details> : null);
  return <><header class="head"><h1>Review the new import</h1><p>{r.nodes.changed} items changed, {r.nodes.added} are new and {r.nodes.removed} are gone. Nothing is replaced until you accept.</p></header>
    {list('added', r.files.added)}{list('changed', r.files.changed)}{list('removed', r.files.removed)}
    {r.conflicts.length ? <section><h2>Your changes and the new files disagree</h2><p>Choose which one to use for each item.</p>{r.conflicts.map((c) => <fieldset class="conflict" key={c.node}><legend>{c.label} <small>{c.where}</small></legend><dl><dt>Before</dt><dd>{c.before || 'Empty'}</dd><dt>Now</dt><dd>{c.after ?? 'Removed from the site'}</dd></dl><label><input type="radio" name={c.node} checked={choice[c.node] === 'keep'} onChange={() => setChoice({ ...choice, [c.node]: 'keep' })} /> Keep my change</label><label><input type="radio" name={c.node} checked={choice[c.node] === 'source'} onChange={() => setChoice({ ...choice, [c.node]: 'source' })} /> Use the new file</label></fieldset>)}</section> : <p>None of your changes are affected.</p>}
    {error ? <Notice kind="error"><p>{error}</p></Notice> : null}
    <p class="row"><Button kind="main" disabled={left > 0} onClick={() => void act('accept')}>{left ? `${plural(left, 'choice')} left` : 'Accept the new import'}</Button><Button onClick={() => void act('discard')}>Discard it</Button></p></>;
}
