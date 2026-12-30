# How Liteforge is built

For developers who change Liteforge itself. To build a feature that ships in the themes, read
[wp/site-tools/ARCHITECTURE.md](../wp/site-tools/ARCHITECTURE.md).

## The path of a website

```
import → inspect → model → map → WordPress editor → theme → checks → ZIP
```

| Step | Code | What it does |
|---|---|---|
| Import | `src/core/intake` | Checks paths, sizes and file types, scans for malware, and sets risky files aside. Nothing is run. Downloads pictures from other sites after approval (`fetch.ts`, `remote.ts`) |
| Pictures | `src/image` | Reads text from a picture, finds sections, cards, buttons and fields, picks the closest of 60 free fonts, measures styles and takes a palette. Writes responsive HTML that then goes through Import |
| Inspect | `src/core/assets`, `src/core/behavior` | Resolves every link and file, and lists what scripts do without running them |
| Model | `src/core/model` | One tree per page. Each node has a stable ID, its place in the source and a role |
| Map | `src/core/mapping` | Chooses a block for each node. The owner's choices are stored apart and applied on top |
| Styles | `src/core/styles` | Moves colours, type and spacing to theme.json and rewrites the rest of the CSS |
| Images | `src/core/images` | Finds the smallest WebP that still looks like the original. Image quality is a ceiling. Results stay in `cache/images` for 45 days |
| Editor | `src/verify/serialize.ts` | A real WordPress editor with the pinned Kadence version writes the block markup |
| Theme | `src/core/emit`, `wp/theme` | Writes the theme files, the content list and the setup screen |
| Checks | `src/release`, `src/verify` | Runs every gate in clean WordPress sites, then packs the ZIP |
| Other platforms | `src/exporters` | Shopify theme, Squarespace kit and Wix kit from the same model |

The app is `src/server` (a Node service on 127.0.0.1) and `src/ui` (Preact). Types shared by both are in
`src/contracts/types.ts`.

## Rules that hold everywhere

1. **WordPress writes the block markup.** The mapper describes blocks; the editor creates them. No code here writes block
   comments. So making a theme needs the test environment, while editing a project does not.
2. **Every byte that comes in is untrusted.** Imported scripts never run, neither in the app nor in WordPress. Previews
   have no scripts, and the content policy forbids them.
3. **A check that cannot run is `blocked`.** It never counts as passed. The theme ZIP is written only when every
   mandatory check passes, or has a reviewed exception with a reason. Safety checks cannot have one.
4. **The ZIP that was tested is the ZIP that is delivered.** It is installed in a second clean site, and its hash is
   compared before it is copied out.
5. **Content is imported, not built in.** Setup adds pages, images and menus as normal WordPress content and remembers
   what it added, so Undo removes only that.
6. **Site features live in the theme.** `wp/site-tools` is copied into each theme. The same code also makes the optional
   plugin, for keeping the features after a change of theme.

## Pictures from other sites

Addresses in an imported page are untrusted. `fetch.ts` looks up the name itself, refuses private, local and reserved
networks, connects only to the address it checked and repeats this for every redirect. It sends no cookies or referrer.
Limits: 25 MB for each file, 300 MB for each project, 6 downloads at once. Every file is checked by its content and scanned
for malware. Fonts, scripts and stylesheets from other sites are not downloaded.

## Updates of finished themes

A release with an update address also writes `update.json`, signed with the key in `keys`. The theme's `updates` feature
accepts only a package signed with the key that the installed theme knows. It keeps the last two versions, checks the site
after an update and puts the old version back when the site breaks.

## Where things are kept

Everything that is not source code is in `%LOCALAPPDATA%\Liteforge`. Set `LITEFORGE_HOME` to move it.

| Folder | Content |
|---|---|
| `projects` | One folder per project. `LITEFORGE_PROJECTS_DIR` moves only these |
| `tools`, `downloads` | The pinned tools |
| `envs` | WordPress test sites |
| `cache` | Results by input, settings and tool versions, and the work folder of each release |
| `keys` | The key that signs packages. Without it, sites refuse every later update. Back it up |

## Safety of the local service

It listens only on 127.0.0.1. It checks the Host and Origin headers, sends no permission for other origins, and needs
the session key in the address for every change. A project is found by its ID only, so a request cannot name a path.
