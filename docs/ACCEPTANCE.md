# Acceptance matrix

| Status | Meaning |
|---|---|
| `done` | The named evidence was run and passed |
| `partial` | Part of it was run and passed. The evidence column says what is missing |
| `untested` | Written and it builds, but it has never been run. The owner asked to leave tests out for now |
| `blocked` | Cannot be finished until something else is |
| `todo` | Not finished |

"Release run 2" is the last complete run of all checks, on 2026-12-29 with 12 site features. Some checks failed in it, so no
theme was delivered. Much of the code has changed since then: features load on demand, the spelling engine is new, and
pictures are compressed harder. The tests named below have not been run on the new code, as the owner asked.

"Used by hand" means: opened and used in a real WordPress during the performance review on 2026-12-29, without a test.

| ID | Requirement | Evidence | Status |
|---|---|---|---|
| 01.1 | Owner journey: upload, setup, edit headline, image, CTA, duplicate, reorder, save, publish | Release run 2: gate `journey`, eight owner steps passed. Not shown from a final ZIP | partial |
| 01.2 | Header changed once, page from pattern, sitewide typography | Release run 2: gate `sitewide` passed | partial |
| 01.3 | No html/classic/freeform/shortcode/iframe shortcuts | Gate `native-content`; `tests/negative/gates.test.ts` | done |
| 02.1 | Loopback service: Host, Origin, token, no permissive CORS | `tests/integration/app.test.ts`: refuses other hosts, sites and requests without a session | done |
| 02.2 | Per-job isolation, atomic writes, cancel, recovery, bounded workers, cache | Built. Cancel and recovery have no test of their own | partial |
| 02.3 | One-command environment start/stop and health check | `bin/liteforge.mjs`; used by hand, no test | partial |
| 02.4 | Initial app JS under 200 KB compressed | 31.1 KB, measured by `scripts/build-ui.ts` on 2026-12-29, which fails above the limit | done |
| 03.1 | Dashboard and seven-step flow with autosave, undo, snapshots, export, delete | App tests cover import, undo, reload and project copy. Cancel and delete have no test | partial |
| 03.2 | Paste, multi-file, folder, ZIP, companion assets, base path | App test imports a folder; intake tests cover ZIP. Base path has no test | partial |
| 03.3 | Synchronized preview, outline, properties, overlay/diff/widths | Built; only checked for accessibility and phone width | partial |
| 03.4 | Overrides persist; three-way reimport diff | App tests: keeps an edit after reload, and shows a conflict on new files | done |
| 04.1 | Archive and upload rejection rules | `tests/unit/intake.test.ts` | done |
| 04.2 | Malware scan before processing and on staged output | Gates `scan-input` and `scan-staged`; negative test: a scan that did not run blocks the release | done |
| 04.3 | Inert parse, HTML/SVG/CSS sanitizing, no remote fetch by default | Intake tests for HTML and SVG. Download after approval is built and was run by hand | partial |
| 04.4 | Behavior inventory; unresolved behavior blocks release | Unit and negative tests for scripts and links that lead nowhere | done |
| 05.1 | Semantic graph with IDs, locations, confidence, full accounting | Unit tests; gate `content-complete` | done |
| 05.2 | Editor-generated markup, JS and PHP parse-back | Release run 2: gate `editor`, 527 blocks, none invalid | done |
| 05.3 | Kadence row, buttons, accordion, tabs adapters by version | Gate `editor` on the newest version set. Oldest set not run in a release | partial |
| 05.4 | Cards independent; unsynced pattern | Gates `journey` and `editor` | partial |
| 06.1 | theme.json tokens and scoped residual CSS | Release run 2: gates `visual` and `sitewide` | done |
| 06.2 | Image pipeline with quality comparison | Unit tests: transparent, animated, exact mode, never enlarged | done |
| 06.3 | Media imported as attachments with mapped IDs | Release run 2: gate `install-staged` | done |
| 06.4 | Optional future-upload WebP | `tests/site-tools/media.test.ts`, newest version set | done |
| 07.1 | Complete theme file set and layouts | Gate `structure`; no final ZIP yet | partial |
| 07.2 | Setup wizard: preview, checkpoints, idempotent, rollback | Release run 2: gates `install-staged`, `repeat-setup`, `rollback` | done |
| 07.3 | Safe without Kadence; recovery | Partial release run 3: gate `dependency-loss` | done |
| 07.4 | Optional bundled plugins: chosen in Liteforge, installed and activated by theme setup in one step | Built in the app and the setup screen | untested |
| 07.5 | Template parts are easy to find and edit: named parts, edit links in setup screen and admin bar, part variations | Built; header change covered by gate `sitewide` | partial |
| 07.6 | Final installable theme ZIP built only after all checks pass, with a real front-page screenshot.png shown in Appearance → Themes | No release has passed every check yet, so no ZIP exists | blocked |
| 08.1 | Sidebar regions, overrides, legacy bridge | `tests/site-tools/layout.test.ts` | done |
| 08.2 | Mega menu | `tests/site-tools/mega-menu.test.ts` | done |
| 08.3 | Drop-in block loader with sample | `modules/blocks`. Used by hand: works | partial |
| 08.4 | Login branding | `modules/brand`. Used by hand: works | partial |
| 09.1 | SEO | `seo.test.ts` | done |
| 09.2 | Schema builder | `schema.test.ts` | done |
| 09.3 | Social sharing | `social.test.ts` | done |
| 09.4 | GTM and consent | `gtm.test.ts`, `consent.test.ts`. No real Google account was used | done |
| 09.5 | Policies | `modules/policies`. Used by hand: works | partial |
| 09.6 | Forms | `forms.test.ts`, 21 of 21 | done |
| 10.1 | Hardening and integrity check | `security.test.ts`: 15 of 15 on the newest set, 14 of 15 on the oldest. The last fix was not run | partial |
| 10.2 | Audit dashboard and admin diagnostics | Overview screen in Theme settings. Used by hand: works | partial |
| 10.3 | Site health scan: orphan code and content, known-risk configuration, outdated or vulnerable components, injected-code signatures, file integrity | `security.test.ts`, see 10.1 | partial |
| 10.4 | Hotlink protection and right-click deterrent (administrators exempt), both optional | `security.test.ts`, see 10.1. Hotlink rules work alone only on Apache and LiteSpeed | partial |
| 10.5 | Brand kit: fonts, palette, logo set, favicon, default social sharing content managed in one place | `modules/brand`. Used by hand: works | partial |
| 10.6 | Automatic package sealing (signed SHA-256 manifest) and an AES-256 encrypted copy of the final ZIP. PHP is not encrypted: WordPress could not run it | Negative test for the seal. No package has been delivered yet | partial |
| 11.1 | Lint, types, WPCS, static analysis, licences, secrets, malware | `phpstan` passed in partial run 3. `wpcs` had one error, fixed since and not rerun in a release | partial |
| 11.2 | Dependency graph checks | Unit and negative tests; gate `links` in release run 2 | done |
| 11.3 | Media verification | Negative test; gate `media` | done |
| 11.4 | Visual comparison at six widths plus breakpoints | Release run 2: 40 comparisons, largest difference 0.17% | done |
| 11.5 | Editor round trips | Release run 2: gate `editor` | done |
| 11.6 | Interaction, accessibility, version matrix | Gate `accessibility` passed. `interactions` and `resilience` failed, fixed since and not rerun. The release does not cover the oldest version set | partial |
| 11.7 | Lighthouse x3 per template | Release run 2: lowest score 94, LCP up to 1.8 s, CLS 0, TBT up to 229 ms | done |
| 11.8 | Same-bytes promotion after second clean install | Runs only after every other check has passed | blocked |
| 12.1 | Theme ZIP, plugin ZIP, delivery bundle | See 07.6 | blocked |
| 12.2 | Generated FUNCTION-REFERENCE with failing check on gaps | Gate `references`; not run since the newest features were added | partial |
| 12.3 | Regression fixtures and four negative gate tests | 12 of 12 negative tests passed. Regression cases are in the unit tests; only one full website is a fixture | partial |
| 13.1 | Lockdown settings: theme and plugin file editors off, .htaccess viewing blocked and editing blocked from WordPress | `security.test.ts`, see 10.1 | partial |
| 13.2 | SMTP connector with encrypted credentials, test message and log | `mail.test.ts`, 13 of 13 on both version sets. No real mail account was used | done |
| 13.3 | Writing help through the owner’s own provider account, off until a key is saved | `ai.test.ts`: 14 of 14 on the newest set, 12 to 13 on the oldest. No real account was used | partial |
| 13.4 | Media library folders with drag and drop | `media.test.ts`, 17 of 17 on the newest set | done |
| 13.5 | Bulk plugin installation from the dashboard | `modules/plugins`. Used by hand: works. Trying to install a plugin that is already there takes 18 s to say so | partial |
| 13.6 | Automatic upload compression and WebP conversion with restore | `media.test.ts` | done |
| 13.7 | Performance monitor with suggested fixes | `modules/performance`. Used by hand: works | partial |
| 13.8 | Spelling and grammar check that runs locally | `modules/proofread`, 0.24 MB. Finds about 70 to 80% of typical mistakes, no false alarms in 2,586 words. Used by hand: works | partial |
| 13.9 | Live translation through Google Translate, loaded only after consent | `modules/translate`. Used by hand: works | partial |
| 13.10 | Accessibility checker (WCAG 2.2 AA) and visitor display tools, with no claim of guaranteed ADA compliance | `modules/accessibility`. Used by hand: works | partial |
| 13.11 | Utilities: redirects and 404 log, activity log, maintenance mode, duplicate page, database cleanup | Redirects have tests. Activity log, maintenance page, duplicate and cleanup were used by hand and work | partial |
| 13.12 | Redirects: exact, prefix and pattern rules, 301/302/307/308/410, import/export, loop check, converted redirect map loaded by setup | `redirects.test.ts`, 18 | done |
| 13.13 | Publish checklist: configurable must-haves per post type, run on Publish, alert with override, audit log | `checklist.test.ts`, 15 of 15 on both version sets | done |
| 13.14 | Default alt text on every image upload, editable pattern, flagged for review | `media.test.ts` | done |
| 13.15 | Indexing: IndexNow submission, Search Console sitemap submission and URL inspection status (Google offers no general page submission API) | `modules/indexing`. Screen used by hand. No real Google or Bing account was used | partial |
| 14.1 | Image design to a responsive website, all on this computer: text recognition, layout, closest font, styles, palette. Feeds the normal pipeline | Converted in a real WordPress by hand on 2026-12-29: no difference from the draft at 768 and 1440 px. `design.test.ts` was written for the older version and may need changes | partial |
| 14.2 | Shopify Online Store 2.0 theme ZIP | 4 of 4 in `shopify.test.ts`, including Shopify's own checker. Not uploaded to a real store | done |
| 14.3 | Squarespace kit ZIP (WXR import, CSS, assets, guide); Squarespace 7.1 accepts no theme upload | `kits.test.ts`. Not imported into a real site | done |
| 14.4 | Wix kit ZIP (CSV collections, assets, design tokens, guide); Wix accepts no theme upload | `kits.test.ts`. Not imported into a real site | done |
| 13.16 | Full backups (database, uploads, themes, plugins), on demand and scheduled, retention, verified restore, optional encryption | `backups.test.ts` mostly passed on the newest set, never in one complete run. Backing up the private library was added later and has not been run | partial |
| 13.17 | Front-end inspector for administrators: element to block, template or part, theme or plugin file, stylesheet rule, with edit links | `modules/inspector`. Used by hand: works | partial |
| 13.18 | Each plugin row shows a short line saying what it is used for on this site, detected from real usage and editable | `modules/plugins`. Used by hand: works | partial |
| 13.19 | Role creation and capability management with lockout protection | `modules/roles`. Used by hand: works | partial |
| 13.20 | Private library for administrators: ZIP, file, HTML and folder uploads, categories, names, card grid; never reachable by a public URL | `modules/library`. Used by hand: works | partial |
| 13.21 | Automatic cookie acknowledgement: notice when only essential cookies exist, full consent otherwise | `consent.test.ts` | done |
| 13.22 | Saved drag-and-drop contact forms usable by shortcode or block | `forms.test.ts` | done |
| 13.23 | Shortcode builder: owner-defined shortcodes with parameters for text, blocks, patterns, posts, site data; no PHP execution | `modules/shortcodes`. Used by hand: works | partial |
| 13.24 | All site features run from inside the generated theme (one ZIP). The standalone plugin is optional, for keeping data after a theme switch | Release run 2 with 12 features inside the theme | partial |
| 13.25 | Connections page: HubSpot, Google Analytics, Search Console, Google Ads, Meta, Bing and others, validated and consent-gated | `connections.test.ts`, 20 of 20 on both version sets. No real accounts were used | done |
| 13.26 | Trash bin module (`trash`), inside the theme: deleted pages, posts, media, documents, plugins, themes, categories/terms, menus, redirects, forms and other module records go to one bin instead of being destroyed | `trash.test.ts`, 23 | done |
| 13.27 | Trash bin: kept 30 days, then purged by schedule. Shows who deleted it, when, and days left | `trash.test.ts` | done |
| 13.28 | Trash bin: restore returns the item with its files, metadata, term links, parents and original ID/address, and reports conflicts | `trash.test.ts` | done |
| 13.29 | Trash bin: permanent delete removes only that item's own files, image sizes and database rows. Anything shared with other content is kept and listed before confirming | `trash.test.ts` | done |
| 15.1 | Pictures from other sites are downloaded after approval, checked, and saved as WebP | `src/core/intake/{fetch,remote}.ts`. Run by hand | partial |
| 15.2 | Pictures are compressed as much as possible without visible damage | Fernhollow sample: 207,667 to 43,047 bytes. Smooth gradients keep a higher quality | partial |
| 15.3 | Palette from the picture in a logical order; edit, remove, add, shuffle and reset in the app and in WordPress | 24,000 shuffles without a contrast failure. The screens were used by hand | partial |
| 15.4 | Signed updates with automatic updating, going back and automatic rollback | Used by hand: install, automatic install, go back, broken version rolled back, five kinds of tampering refused. GitHub as a source was not tried | partial |
| 15.5 | Performance review: speed, load times, memory, orphaned code | Results in [PERFORMANCE.md](PERFORMANCE.md) | done |
