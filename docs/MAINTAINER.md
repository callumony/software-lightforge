# Looking after Liteforge

## Checks

```sh
npm run typecheck
npm test                       # all groups: unit image exporters integration negative site-tools
node scripts/test.ts unit      # one group
node scripts/release.ts fixtures/fernhollow "Fernhollow Cycle Works"
```

The last command is the full release. It makes two clean WordPress sites, runs every gate and writes to
`releases/fernhollow-cycle-works/`. The report is `report.html` there, or
`%LOCALAPPDATA%\Liteforge\cache\release\<name>\evidence\report.html` when a check fails.

| Option | Use |
|---|---|
| `--only=wpcs,editor` | Runs only some gates. This never produces a ZIP |
| `--keep` | Leaves the test sites, to look at a failure |
| `--encrypt` | Also makes an AES-256 copy of the ZIP and writes its password beside it |
| `MODULES=seo,forms` (environment) | Limits which site features are included |

Exceptions go in `liteforge-exceptions.json` in the website folder. Each needs a reason. Do not lower a threshold to
make a check pass.

## Test sites

```sh
node scripts/dev-env.ts list
node scripts/dev-env.ts create my-site primary    # newest versions; minimum for the oldest supported
node scripts/dev-env.ts destroy my-site
```

## Raising a version

1. Change the version and address in `config/pins.json`. Remove its line from `config/pins.lock.json`.
2. Run `npm run setup`. It downloads the file and records its hash. Compare the hash with the one the maker publishes.
3. For Kadence Blocks, compare the attributes of the blocks used in `src/core/mapping` in a test site.
4. Run all tests, then the full release.

WordPress, PHP and Kadence each have a newest and an oldest supported version. Raise them together with the text in the
theme's `readme.txt`, which comes from `src/release/docs.ts`.

## Adding a site feature

Follow [wp/site-tools/ARCHITECTURE.md](../wp/site-tools/ARCHITECTURE.md). Afterwards:

1. `node scripts/build-wp.ts wp/site-tools --only <bundle>` builds its scripts.
2. `node scripts/build-ui.ts` lists it in the app.
3. Add its ID to `GROUPS` in `wp/site-tools/src/admin/index.jsx`.
4. If Theme Check flags a function, read the use. When it is right, add it with the reason to `THEME_CHECK_REVIEWED` in
   `src/release/gates-runtime.ts`.

## Sending out an update

1. Set the update address in Customize: an https address of `update.json`, or a GitHub repository.
2. Raise the version and make the release. With an update address, a version that is not higher is refused.
3. Upload the theme ZIP and `update.json`. `HOW-TO-UPDATE.txt` beside them has the steps.

```sh
node bin/liteforge.mjs key backup <file>     # encrypted copy; shows its password once
node bin/liteforge.mjs key restore <file>
node bin/liteforge.mjs key change            # new key; the next update tells the sites about it
```

Back up the key before the first site is live. Changes that an owner makes directly in theme files are lost in an update,
except in `blocks/` and `languages/`.

## Spelling and grammar

`node scripts/build-words.ts` packs the word lists after a change to them. The rules are in
`wp/site-tools/src/proofread-engine/rules.js`. Prefer a missed mistake over a false alarm.

## Adding a gate

Add it to `src/release/gates-static.ts` (reads files) or `gates-runtime.ts` (needs a site). Return `blocked` when it could
not run. Then add a case to `tests/negative/gates.test.ts` that shows it refuses a bad theme.

## When something goes wrong

| Problem | What to do |
|---|---|
| `npm run health` lists a missing tool | `npm run setup` |
| A test site does not start | `npm run env:stop`, then `npm run env:start` |
| "Malware scan is unverified" | Turn on Microsoft Defender (ClamAV on Linux and macOS). A release cannot go on without a scan |
| A release stopped half way | Run it again. Finished image and block results are reused |

## Known differences

`fixtures/fernhollow` keeps PNG and JPEG files on purpose: they are the input for the WebP conversion.
