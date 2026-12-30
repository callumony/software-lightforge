# Implementation plan

## Shape

| Area | Location | Notes |
|---|---|---|
| Contracts | `src/contracts` | Versioned JSON types plus runtime validation |
| Intake | `src/core/intake` | Archive inspection, limits, signatures, quarantine, Defender scan |
| Asset graph | `src/core/assets` | URL resolution per owning document or stylesheet |
| Semantic model | `src/core/model` | Stable node IDs, source locations, roles, shared regions |
| Styles | `src/core/styles` | Tokens, theme.json, selector rewriting |
| Behavior | `src/core/behavior` | acorn inventory of handlers, network, storage, timers |
| Mapping | `src/core/mapping` | Semantic node to block spec, versioned Kadence adapters |
| Images | `src/core/images` | Bounded sharp worker |
| Emitter | `src/core/emit` | Theme files, content manifest, docs |
| Verification | `src/verify` | Portable PHP, MariaDB, Caddy, WordPress, Chromium |
| Release | `src/release` | Gates, staging, packaging, promotion |
| Server / UI | `src/server`, `src/ui` | Loopback Node service, Preact app |
| Theme PHP | `wp/theme` | Setup wizard and runtime copied into each generated theme |
| Plugin | `wp/site-tools` | Liteforge Site Tools |

## Decisions

1. **Block markup is produced by WordPress.** The mapper emits a typed block *spec* (name, attributes, children). A
   logged-in editor page in the verification install runs `createBlock` and `serialize`. Nothing in the repository
   writes comment delimiters. Export therefore needs the verification environment; editing does not.
2. **Spec nodes carry their source ID** in the standard `metadata` attribute, so the preview, geometry comparison
   and reimport diff all join on the same key.
3. **CSS keeps source classes.** Classes move to the block wrapper; selectors are rewritten only where the block's
   DOM differs from the source DOM. Site-wide typography and colour go to theme.json and leave the residual sheet, so
   the Styles panel stays authoritative.
4. **Content is imported, not embedded.** Page bodies live in a manifest with placeholder media IDs. Setup creates
   attachments, then rewrites IDs through `parse_blocks`/`serialize_blocks`.
5. **Toolchain is portable** under `LITEFORGE_HOME`, pinned by hash. No Docker, no system services.
6. **Gate statuses are pass, fail, blocked, reviewed-exception.** Only all-pass or reviewed-exception may promote.

7. **Features live in the theme** (owner decision, 2026-12-29). `wp/site-tools` is copied into each theme as `site-tools/` and
   loaded by `includes/embed.php`. The brief's standalone plugin is still built, as an optional way to keep the data
   after switching themes. Theme Check's "plugin territory" findings are therefore reviewed exceptions.

## Order

1. Toolchain, environment lifecycle, Kadence reconnaissance against the installed version.
2. Vertical slice: fixture → intake → model → mapping → theme → setup → rendered comparison → editor round trip.
3. Release pipeline with negative tests.
4. UI over the same services.
5. Site Tools modules.
6. Regression fixtures, version matrix, Lighthouse, documentation.
