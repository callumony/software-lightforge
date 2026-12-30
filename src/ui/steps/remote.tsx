import type { JSX } from 'preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { plural, size, type Analysis } from '../api.ts';
import { Button, Notice, Toggle } from '../parts.tsx';
import type { StepProps } from '../app.tsx';

type Picture = Analysis['remote'][number];

/** The standing permission to download. It is off until the owner turns it on. */
export const Automatic = ({ full, edit, busy }: Pick<StepProps, 'full' | 'edit' | 'busy'>): JSX.Element => <Toggle id="remote-auto" label="Download pictures from other sites automatically" help="Each import and each build then copies these pictures without asking. Turn it on only if you have the right to use the pictures on your pages." on={full.project.doc.settings.remoteImages} disabled={busy} set={(remoteImages) => void edit('Download pictures automatically', { settings: { remoteImages } })} />;

/** A box that also shows when only some of its group are chosen. */
function Group({ id, label, on, some, set, disabled }: { id: string; label: string; on: boolean; some: boolean; set: (v: boolean) => void; disabled: boolean }): JSX.Element {
  const box = useRef<HTMLInputElement>(null); useEffect(() => { if (box.current) box.current.indeterminate = some && !on; }, [some, on]);
  return <div class="toggle"><input ref={box} type="checkbox" id={id} checked={on} disabled={disabled} onChange={(e) => set((e.target as HTMLInputElement).checked)} /><label for={id}>{label}</label></div>;
}

/** Lists the pictures that the pages load from other sites and copies the chosen ones. */
export function Remote({ full, run, edit, busy }: StepProps): JSX.Element | null {
  const [off, setOff] = useState<Set<string>>(new Set()); const [error, setError] = useState('');
  const all = full.analysis?.remote ?? []; if (!all.length) return null;
  const todo = all.filter((x) => !x.file); const here = all.filter((x) => x.file); const chosen = todo.filter((x) => !off.has(x.id)); const pages = (l: Picture[]): number => new Set(l.flatMap((x) => x.uses.map((u) => u.file))).size;
  const why = new Map((full.remote ?? []).filter((x) => !x.ok).map((x) => [x.id, x.reason ?? 'The download failed'])); const failed = todo.filter((x) => why.has(x.id));
  const hosts = [...Map.groupBy(todo, (x) => x.host)];
  const flip = (l: Picture[], on: boolean): void => { const n = new Set(off); for (const x of l) if (on) n.delete(x.id); else n.add(x.id); setOff(n); };
  const go = async (l: Picture[]): Promise<void> => { setError(''); try { await run('remote', { ids: l.map((x) => x.id) }); } catch (e) { setError((e as Error).message); } };
  return <section aria-labelledby="remote-title"><h2 id="remote-title">Pictures on other sites</h2>
    {todo.length ? <p>{plural(todo.length, 'picture')} on your pages {todo.length === 1 ? 'is' : 'are'} loaded from {plural(hosts.length, 'other site')}. Download {todo.length === 1 ? 'it' : 'them'} so that the new site has its own copies. Choose only pictures that you have the right to use, such as your own or ones you have a license for.</p> : null}
    {here.length ? <p>{plural(here.length, 'picture')} from other sites {here.length === 1 ? 'is' : 'are'} now in your project, {size([...new Map(here.map((x) => [x.file, x.bytes])).values()].reduce((n, b) => n + b, 0))}. They are compressed when the theme is made.</p> : null}
    {error ? <Notice kind="error"><p>{error}</p></Notice> : null}
    {failed.length ? <Notice kind="warn"><p>{plural(failed.length, 'picture')} could not be downloaded. The reason is next to each one below.</p><Button disabled={busy} onClick={() => void go(failed)}>Try {failed.length === 1 ? 'it' : 'them'} again</Button></Notice> : null}
    {hosts.length ? <ul class="files">{hosts.map(([host, l], i) => { const on = l.filter((x) => !off.has(x.id)).length; return <li key={host} class="remote"><Group id={`rh${i}`} label={`${host}: ${on === l.length ? '' : `${on} of `}${plural(l.length, 'picture')} on ${plural(pages(l), 'page')}`} on={on === l.length} some={on > 0} disabled={busy} set={(v) => flip(l, v)} />
      <details open={l.some((x) => why.has(x.id))}><summary>Choose one by one<span class="sr"> from {host}</span></summary><ul>{l.map((x) => <li key={x.id} class="toggle"><input type="checkbox" id={`r-${x.id}`} checked={!off.has(x.id)} disabled={busy} aria-describedby={`r-${x.id}-help`} onChange={(e) => flip([x], (e.target as HTMLInputElement).checked)} /><label for={`r-${x.id}`} title={x.address}>{x.name}</label><p class="help" id={`r-${x.id}-help`}>{[...new Set(x.uses.map((u) => u.via))].join(', ')} in {[...new Set(x.uses.map((u) => (u.line ? `${u.file}:${u.line}` : u.file)))].slice(0, 4).join(', ')}{x.uses.length > 4 ? ' and more' : ''}{why.has(x.id) ? <><br /><strong class="bad">{why.get(x.id)}</strong></> : null}</p></li>)}</ul></details></li>; })}</ul> : null}
    {todo.length ? <p><Button kind="main" disabled={busy || !chosen.length} onClick={() => void go(chosen)}>{chosen.length === 0 ? 'Choose pictures to download' : chosen.length === 1 ? 'Download this picture' : chosen.length === todo.length ? `Download these ${chosen.length} pictures` : `Download ${chosen.length} chosen pictures`}</Button></p> : null}
    <Automatic full={full} edit={edit} busy={busy} />
  </section>;
}
