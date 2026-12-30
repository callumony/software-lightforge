import { createSite, destroySite, getSite, listSites, resumeSite, stopAll } from '../src/verify/env.ts';
const [cmd, id = 'dev', combo = 'primary', base = ''] = process.argv.slice(2);
if (cmd === 'create') console.log(JSON.stringify(await createSite({ id, combo: combo as never, base }), null, 1));
else if (cmd === 'resume') console.log((await resumeSite(id)).url);
else if (cmd === 'destroy') await destroySite(id);
else if (cmd === 'stop') await stopAll();
else console.log(listSites().map((s) => [s, getSite(s)?.url].join(' ')).join('\n'));
