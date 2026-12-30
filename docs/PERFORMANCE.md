# Performance review

Measured on 2026-12-29 on one Windows computer with other work running, so compare the columns rather than single
numbers. Pages were measured in a real WordPress with every site feature on.

## What a visitor and the server pay

| Home page | Before | After |
|---|---|---|
| Database queries | 61 | 41 |
| PHP files of our own | 332 | 150 |
| Server time, two runs of 40 | 443 and 548 ms | 397 and 481 ms |
| Peak memory | 11.0 MB | 11.1 MB |
| Largest content visible, phone, simulated | 1.65 s | 1.51 s |

Five page types score 99 to 100 in Lighthouse, with no layout shift. Page views make no outgoing requests and write no
options. Query counts stay flat with 20,000 to 60,000 rows in each log and 2,000 posts.

## WordPress admin

| | Before | After |
|---|---|---|
| Theme settings ready | 3.7 s | 1.6 s |
| Our scripts there | 501 KB | 25 KB |
| Opening a tab | 1.2 s | 0.7 s |
| Slowest request (policies) | 2.5 s | 0.24 s |

The features add no measurable server time to the post editor. Typing in a page of 400 paragraphs takes 42 ms for each
key with them and 33 to 38 ms without.

## The app

| | Before | After |
|---|---|---|
| Start | 1.8 s | 1.4 s |
| List of 300 projects | 0.62 s | 0.11 s |
| Reading and mapping 150 pages | 120 s | 10 s |
| Theme for 30 pages, first time | 146 s | 66 s |
| Theme for 30 pages, again | 16 s | 5 s |
| Saving a choice in Map, 30 pages | 8 s | 3 s, then 1 s |

## Size

| | Before | After |
|---|---|---|
| Site features in the theme, unzipped | 11.5 MB | 4.6 MB |
| Fernhollow theme with every feature, zipped | not measured | 1.9 MB |
| Spelling and grammar engine | 8.5 MB | 0.24 MB |
| Pictures of the Fernhollow sample | 207,667 bytes | 43,047 bytes |

## Memory leaks

None found in our code after 140 changes of settings tab, 50 dialogs, 100 rounds of each visitor feature, 420 step changes
in the app and 128 import, preview and cancel cycles in its server. Visitor pages grew by 0.5 to 2.5 KB for each round,
which was not traced. The media details window of WordPress leaks slightly by itself.

## Orphaned code

Removed: unused functions, four unused packages, page details that were saved but never read, and old scratch files. The
app now clears its caches after 45 days and keeps at most 20 automatic snapshots and 40 finished jobs.

## What remains

- The features cost 60 to 90 ms for each page that is not cached. A page cache removes this.
- Kadence Blocks adds about 30 KB of styles to every page and loads three style files that block drawing.
- Converting a photo of 12 megapixels to WebP takes about 13 s on upload.
- Making a test WordPress takes about 60 s, mostly the virus scanner.
- With 150 pages, the first change after an import takes 8 s.
- Web hosts should send long cache times for scripts and styles, whose addresses change with each version.
