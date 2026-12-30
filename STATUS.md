# Status

Updated 2026-12-30. Each requirement, with its evidence, is in [docs/ACCEPTANCE.md](docs/ACCEPTANCE.md).

**The sample theme ZIP is `releases/fernhollow-cycle-works/fernhollow-cycle-works.zip`** (30 December 2026). No release check ran on it, because the owner asked to leave tests out. Only its contents were searched: no phone number or email address is left. The build before it, without the changes below, passed the 33 checks of the theme and the install on a clean WordPress 7.2. It was packed by hand from `release.ts --only=none`, so there is no `update.json`.

The repository is https://github.com/callumony/software-lightforge (public, `origin`, branch `main`). It is built into the ZIP as the update address. Before the first update, run the release below in full with `--updates=https://github.com/callumony/software-lightforge`, then attach the ZIP and `update.json` to a GitHub release.

## Resume

```sh
npm ci
npm run setup                 # new computer, or after a change of pinned tools or fonts
npm run build                 # WordPress scripts and the app
npm start                     # the app
node scripts/release.ts fixtures/fernhollow "Fernhollow Cycle Works"   # all checks, then releases/fernhollow-cycle-works/
```

When the owner wants tests again: `npm run typecheck`, then `npm test`, then the release above.

## Newest work

- Phone numbers and email addresses are taken out of converted pages, and their links lead to the contact form (`src/core/model/contact.ts`, switch in Customize, `--show-contact`). The address that receives messages is asked for in the guided setup and is no longer in the ZIP.
- Pictures of a design become responsive pages with the closest free fonts, measured styles and a palette.
- Pictures from other sites are downloaded after approval. All pictures are compressed much harder.
- The palette can be edited, removed, shuffled and reset in the app and in WordPress.
- The spelling and grammar engine went from 8.5 MB to 0.24 MB.
- Themes update themselves from a signed package.
- Performance review: [docs/PERFORMANCE.md](docs/PERFORMANCE.md).

All of it was run by hand. None of it has automated tests.

## Tests that need attention first

- `tests/image/design.test.ts` was written for the older picture conversion. Some of its expectations may be out of date.
- Tests of spelling, images and the settings page have not run since those parts were changed.
- `archive-minimum` and `archive-plugin` have not run on the current code. Form delivery to the preset address was not tried on a live site.

## Not tried

- Restoring a backup since the features load on demand; copies in cloud storage.
- Updates from GitHub, and on web hosts that need FTP.
- Real accounts for Google, HubSpot, Shopify, email, storage and writing help.
- A full theme for a website of 150 pages.
