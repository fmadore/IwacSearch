# Changelog

All notable changes to IwacSearch are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/). Each release's notes on GitHub are built from its section below; the deployment steps and acceptance checks for a release are in [docs/deploy-checklist.md](docs/deploy-checklist.md).

Versions that were never published (tagged and released) are folded into the next release that shipped them: 3.35.1 into 3.35.2, 3.20.0 into 3.21.0, 3.22.0 into 3.22.1, 3.16.2 into 3.17.0, 3.0.1–3.8.x into 3.9.0, and the 0.2.6–2.0.x line into 3.0.0.

## [Unreleased]

## [3.36.0] - 2026-12-29

### Changed

- Search fields identify the collection, country, index or item set being searched. Syntax help opens on demand. Compact mobile results put thumbnails beside titles and give filters larger touch targets.

## [3.35.2] - 2026-12-29

3.35.1 was tagged but never published: its release build failed `composer audit --locked` on the two `php-http` advisories below. 3.35.2 ships 3.35.1 with those dependencies updated.

### Fixed

- The pager's "Results per page" selector (and page-jump input) drop the theme's vertical form-field padding so the selected label sits centred inside the control instead of near its bottom edge.

### Security

- Two transitive PHP dependencies of `typesense/typesense-php` are updated to clear medium advisories: `php-http/client-common` to 2.8.1 (from 2.7.3; GHSA-c864-42vw-6fh2, `CookiePlugin` accepting `Set-Cookie` headers for unrelated domains, and GHSA-rgp7-38fv-5m7h in `RedirectPlugin`) and `php-http/message` to 1.17.0 (from 1.16.2; GHSA-3586-q26c-8wh6, `Cookie::matchDomain()` matching unrelated domains). The module uses neither plugin nor cookie handling.
- Two development dependencies are updated to clear medium denial-of-service advisories: `postcss-selector-parser` to 7.2.1 (GHSA-67xj-gfww-g738, slow parsing of a crafted CSS selector) and `semver` to 7.8.6 (GHSA-rfgr-cjwv-66j6, slow parsing of a crafted version range). Only the linters use them, on this repository's own files; neither is in the release zip.

## [3.35.0] - 2026-12-28

**Upgrade:** a security release; install it promptly. No schema change, so no new collection. Search keys issued before the upgrade stay valid for up to an hour; revoking the search-only parent key in Typesense ends them at once, and opening `/discovery/health` then mints its replacement (a key mounted as a secret is replaced by hand). Run a reindex (`discovery:reindex` or the admin button) afterwards: until a record is rebuilt or saved again, it keeps its old item set IDs, thumbnail and source link, and private items stay in the index until the rebuild. Document counts drop by the number of private items.

### Security

- Only public items are indexed. Private ones used to be in the index too, marked as private and left out by the search key's filter; now making an item private deletes its document. A public item with private values is still indexed, with those values handled as before.
- The public search key applies its `is_public` filter to curated and pinned hits too (`filter_curated_hits`), and so does the server-rendered first page. Without it, a hand-written request that pinned a record's ID could return a private record's metadata and excerpts.
- An item's indexed `item_set_ids` lists public item sets only. The ID of a private set was indexed on its public members, so filtering by it showed which items were grouped there. Making a set public or private now queues its members for indexing; any other edit of a set still does not.

### Added

- Values of one filter combine: ticking a country leaves the others listed with their counts, so "Togo or Bénin" can be selected. A filter with no value in the results is hidden.
- `/discovery/health` runs one empty search with a visitor's kind of key and reports `typesense.searchable`. It answers 503 when visitors are refused, even if Typesense itself is up.
- `npm run lint` checks that every searched, highlighted and sorted field exists in its schema.

### Changed

- Reference types are shown in English on the English site ("Journal article", not "Article de revue"), and an entity card names its type in the singular ("Place").
- Active filters appear once, above the results, and the summary no longer repeats the sort order shown in the menu beside it. On a tablet the toolbar fits on one row.
- Cards: excerpts cut mid-sentence say so with "…", a place no longer names its country twice, English labels lose the French space before the colon, French titles no longer wrap before one, and highlights in titles are slimmer.
- When a rebuild refuses rejected documents, its message names them.
- The maintenance page's tables scroll on a phone, and the index cleanup button logs its start, result and failure like the other jobs.
- A release is refused while entries remain under `[Unreleased]`.
- The current view (List, Gallery, Map) is marked as the theme marks other view switches, with a tinted, outlined segment instead of a page tab's underline.
- Record types are checked against the names the theme uses on record pages.

### Fixed

- With related documents shown, the result total no longer grows from page to page, and an export holds the same documents as the list.
- "Search everything" lists as many results as its tab announces.
- Enter in the search box, here and in the site header, runs the search even when the mouse rests over a suggestion. It no longer opens a suggestion for text already replaced, nor repeats a recent search after one letter.
- Swiping the filter drawer from the year slider, or clicking one of its handles, no longer sets a year.
- A link with a filter or sort that no longer exists opens the search without it instead of "Search unavailable", and a page number past the end opens the last page.
- Search works in browsers without `AbortSignal.any`.
- A DOI catalogued as a link with tracking parameters (`?utm_source=…`) is indexed without them. The reindex above applies it.
- BibTeX exports keep `_` as it is in links and DOIs, and a corporate author with "and" in its name stays one author. An export started before a new search is labelled with the search it holds.
- Keyboard focus stays in the results after using a filter on a card, Retry, or a filter on the All tab. Alt+arrow and other browser shortcuts no longer move the year slider or the view and tab controls.
- A `$` in a search is shown as typed, a trailing space no longer runs the search again, and coming straight back to the search box no longer closes its suggestions.
- One badly encoded record no longer blocks indexing. A DOI address escaped in Latin-1 (`caf%E9`) keeps its encoded form, and a document that cannot be written as JSON is rejected alone, by ID, instead of failing every later change.
- The index keeps up during steady saving: the drain waits up to five seconds for saves in flight, where it used to give up at once.
- A card's source link is always a web address, never a link's label. Its thumbnail follows the item's primary media when that is public.
- When the cached search-only parent key has been deleted in Typesense, the health check replaces it. Search used to stay broken until the setting was deleted by hand.
- With a wrong admin key, the maintenance page says "Request refused" with the reason, not "Reachable, 0 documents".
- A page block whose saved scope no longer exists shows as Custom in its form; saving it again used to turn it into a search of all content. A block title made only of spaces no longer prints an empty heading.
- During an outage without APCu, a page with several search blocks waits for one timeout, not one per block.

### Removed

- `Reindexer` and `IndexReindexer` can no longer put a build live themselves, which would have skipped the orchestrator's checks. No command used it.

## [3.34.1] - 2026-12-21

### Security

- Guzzle is updated to 8.8.1 (from 8.6.4) for GHSA-jxpx-53gf-mvvw, where a `Proxy` request header could be taken as the HTTP proxy under PHP's command-line server. guzzlehttp/psr7 goes to 3.7.0 and symfony/yaml to 8.2.2 with it.

### Changed

- The client is built with Svelte 5.63 and Vite 8.4.4. The site-wide header typeahead stays framework-free: the i18n context helpers moved to their own file, because from Svelte 5.61 their import kept the whole Svelte runtime in the header bundle (about 7 KB gzipped more on every page). `npm run check:size` now fails when anything the header imports reaches `svelte`.
- The components use `class` attributes and `$derived` declaration tags in place of the `class:` directives and `{@const}` tags Svelte 5.6x deprecates, so `svelte-check` reports no warnings. The rendered markup is unchanged.

## [3.34.0] - 2026-12-16

**Upgrade:** no schema change, so no new collection. Run a reindex (`discovery:reindex` or the admin button) to rewrite every record's `identifier`; until a record is reindexed or saved again, its links keep the numeric id when IWAC-SEO's identifier URLs are on, which still resolve.

### Changed

- Every link into a record (result cards, typeahead suggestions in the page and in the site header, map popups, and the plain-text, JSON, RIS and BibTeX exports) is built from the site's address as Omeka's router prints it, passed to the page by the module. When IWAC-SEO serves clean URLs (fmadore/IWAC-SEO#8), links follow without the `/s/` prefix and by IWAC identifier (`…/item/iwac-article-0000123`) wherever its switches are on; with IWAC-SEO absent or off they stay `/s/<site>/item/<id>`. The URL stored in the index is now only a fallback for pages cached before this release.
- An entity card's "documents" link and the no-JavaScript links of the search pages also take their addresses from the router.
- A record's indexed `identifier` is its IWAC key (`iwac-article-0000123`, …) whenever it has one, rather than the first value of `dcterms:identifier`, which was a Wikidata or ORCID label on many authority and reference records.

## [3.33.3] - 2026-12-15

### Fixed

- A reference's source line no longer sets everything in italic: only the journal or book title is, as in a printed citation; volume (issue), pages, editors and publisher are roman.

## [3.33.2] - 2026-12-10

### Fixed

- A record dated `0000` (the cataloguer's "unknown year") is indexed with no year, as a `00` month or day already was. One such reference had made the References page's year slider start at 0 instead of 1912. The record's index document is corrected when it is next saved or at the next reindex.

## [3.33.1] - 2026-12-09

### Changed

- Dependencies updated. The search bundle is built with Svelte 5.60.2 (from 5.59.1) and Vite 8.4.2, which fix effects and derived values that could hold a stale value or do quadratic work, and make the bundle about 1.5 KB smaller (gzipped). The PHP client moves to Guzzle 8.6.2 and Symfony YAML 8.2. The development tools move too: ESLint 10.16, svelte-check 4.7.9, svelte-eslint-parser 1.13, Vitest 5.1.2 and minimatch 11.0.10.

### Fixed

- A journal article's source line on a result card puts a space between volume and issue: "African Studies Review 69 (1)", not "69(1)". The plain-text export keeps the APA form, "69(1)".

## [3.33.0] - 2026-12-06

**Upgrade:** the content schema becomes `iwac_v14` and the entity schema `iwac_index_v7`. Run a full reindex right after installing (`discovery:reindex` or the admin button). Until then, cards show their DOI and Wikidata links as before, without the new ones.

### Added

- A reference's result card links to its OpenAlex work, beside its DOI and Wikidata entity, under OpenAlex's mark.
- In the index of people, a researcher's card links to their ORCID iD and OpenAlex author profile, beside Wikidata, whenever the record carries them.

## [3.32.3] - 2026-12-06

### Fixed

- On "Search everything", the All tab now shows where a result matched, as the Content and Entities tabs already did: a passage of the full text, table of contents or summary with the search word marked, and a "Matched in" line for subjects, places and other fields. It used to mark matches in the title only, so a result found in its full text or table of contents showed its plain summary, with nothing saying why it was there.

## [3.32.2] - 2026-12-02

### Fixed

- On the map, a place's popup no longer hides the end of its name under a wide close button: the close button is a small square in the corner, and long names wrap before it.
- The Year filter's two boxes no longer sit above and below the "Year" label. They now sit under the ends of the slider they set, joined by a rule, and a box set away from its bound is outlined in the brand colour; "Reset" moves to the label's line.
- On the French site, the map's own controls now speak French: the zoom, north and fullscreen buttons, the credits toggle, the popup's close button and the "Ctrl + scroll to zoom" hint were in English.

## [3.32.1] - 2026-12-01

### Changed

- The entity map loads MapLibre GL 6.20.0 (from 6.16.0), the same files and SRI hashes as IwacVisualizations 2.16.0, so a visitor moving between a search map and a dashboard map downloads the library once again. Deploy it with IwacVisualizations 2.16.0 or later.

### Fixed

- On a phone, a result card's DOI or Wikidata link no longer leaves the scheme's mark at the end of one line and the identifier at the start of the next: the mark, the identifier and the arrow now wrap together.

## [3.32.0] - 2026-12-01

**Upgrade:** the content schema becomes `iwac_v13` (the entity schema stays `iwac_index_v6`). Run a full reindex right after installing (`discovery:reindex` or the admin button). Until then, dates keep showing as full days.

### Fixed

- A date catalogued as a month or a year is no longer shown and cited as its first day. A record dated March 1994 read "1 March 1994" on its card and exported `DA - 1994/03/01` to RIS; one dated 1994 read "1 January 1994". Cards now show "March 1994" or "1994", and RIS writes `DA - 1994/03//` or leaves the year to `PY`. A date genuinely on the 1st keeps its day. Sorting and the year filter are unchanged.
- A Custom page block no longer offers the index's "Entity type" and "Part of (entity category)" facets, which the content collection does not have: ticking either made the block's whole search fail. Blocks already saved with them recover without being re-saved.
- On an item set's page, a signed-in editor who can see private items in the set gets Omeka's full listing whenever the search index (public items only) holds fewer items than they can see. Before, a set with 99 public items and one private one showed the search, without the private item.
- On a page with two search blocks, going Back no longer erases the Forward history: the block that Back restored wrote the same search to a new history entry.

### Security

- The development dependency `cross-spawn` moves to 7.1.2, which clears a critical advisory (GHSA-ghv9-86vm-4v8m: command injection on Windows when spawning batch files). It is used only by the build and lint tools, not by the module on the server or the search page.

## [3.31.0] - 2026-11-30

### Added

- Under the search box, a one-line tip names the two search operators the module already honoured: `"exact phrase"` to match a phrase and `-word` to leave a word out (#144).
- The year filter takes typed years: the two years above the slider are now boxes, so a precise year no longer depends on a drag of about 2px a year. A year outside the collection's span is brought back inside it, and a start year after the end year swaps the two (#144).
- Person, place, organisation, event and subject cards in the index link to the documents that mention them ("See the documents"), on the reader's own site (#144).

### Changed

- An item set's search shows only the filters that can narrow that set, judged on the set as a whole: a newspaper set no longer offers its one newspaper, a YouTube channel set its one channel, a press set the empty channel filter, or a single-type set the type filter. A filter whose only value is carried by part of the set stays, since selecting it still narrows (#95).
- The `/search` page is headed "Search the collection" / « Rechercher dans la collection » instead of calling the collection an archive.
- The 50-results-per-page ceiling is one constant shared by the block form, the saved setting and the server-rendered first page.
- The collection cleanup (`prune`) skips its sweep of old unrecorded collections when Typesense's alias table cannot be read, instead of failing the whole cleanup, and one collection that fails to drop no longer stops the others.

### Fixed

- When the header search box's suggestions fail to load, it announces "Suggestions unavailable" to screen readers instead of "No matches", as the search page's own box already did.
- BibTeX export now drops backslashes and braces and escapes `& % # _ $` in a single pass, which clears the CodeQL incomplete-sanitization alert.
- `check:lighthouse` reads the committed baseline once instead of checking that it exists first.

## [3.30.0] - 2026-11-30

**Upgrade:** the entity schema becomes `iwac_index_v6` (content stays `iwac_v12`). Run a full reindex right after installing; it also rewrites dates, YouTube countries, bilingual titles and full-text bodies in the content index.

### Added

- Printing a search page prints the results without the filters, toolbar, pager or tabs. The module's stylesheets were linked for screens only, so nothing of the module was styled in print before (#138).
- The site-wide header search box is tested in a real browser (suggestions, keyboard, navigation, Escape, screen-reader status, accessibility), and `npm run test:browser` builds its bundle. The `.mo` compiler has unit tests that read its output with an independent reader (#143).

### Changed

- Searching the index of persons, places and organisations matches other spellings of transliterated names ("Cheikh" finds "Shaykh"), as content search already did: the entity collection now links the synonym set (#140).
- Result datelines use the theme's condensed typeface, and the filter panel's heading uses a weight its font actually loads (#139).
- With Typesense down, the Maintenance page loads after one timeout instead of up to six; with it up, it makes two fewer calls. Pages with several search blocks read the change journal once per request instead of once per block, and item-set pages skip core's item count when the index has nothing for the set (#141).
- Search responses, map documents, facet value matches and typeahead suggestions are no longer wrapped in deep reactive proxies, which saves work on every search and map load (#141).
- `npm run lint:pot` rejects a French translation that reorders plain `%s`/`%d` conversions (positional `%1$s` may still move), and `npm run lint:i18n` requires the French and English strings of a key to use the same `{var}` placeholders. ESLint and Prettier also check the root configuration files, `svelte-eslint-parser` is a declared dev dependency, the unused `tslib` is gone, and the theme-contract check also runs on pull requests that change `tokens.json` or the synced token guard (#143).
- README, roadmap, code map, deployment checklist and the 3.27 operations notes match the current module; the README now says search lists keyword matches by default, with semantic results on request (#128).
- The integration harness checks the Omeka S zip and the Typesense server tarball against pinned sha256 hashes and retries failed downloads, and the integration CI job runs on PHP 8.5, like production. Upgrading either download in `tests/integration/setup-local.sh` now means updating its hash there too (#142).
- Compact and results-only search blocks no longer request facet counts they never display (#136).
- A search result whose record lists several languages no longer takes the first one as its `lang`: like the theme's item page, it gets a language tag only when the record names exactly one language (#139).
- `npm run lint`'s schema check also holds the year and "Full text available" filters to their schema types, the block form's numeric pickers to the schema, the public key's hidden fields to the client's requests, the export, map and suggestion field lists to the schemas, and the synonym and curation set names to the sets the reindex creates (#143).
- The search block form describes the Compact mode as what it is, a search box with its results and no filters, and the Maintenance page no longer gives an outdated corpus size for the reindex (#128).

### Fixed

- YouTube videos filed in the Bénin, Burkina Faso or Togo YouTube sets get that country, even when their record names no country place (#140).
- Incomplete or free-text dates no longer get a wrong day: "1990-00-00" sorts as 1 January 1990 instead of 30 November 1989, and "c. 1990", "1990?" or "1990/1995" get no exact date, where "c. 1990" used to get the day of the reindex (#140).
- A record with both a French and an English title is indexed under its French title, however its values were re-saved; this applies to a record's own title and to the authorities it links (#140).
- When a record has several full texts, a readable one is the one indexed, so "Full text available" and the indexed text agree. A newspaper typed without its accents still gets its country, and an authority with no public title no longer adds an empty value to the entity filters (#140).
- Visitors still get a search key when the Typesense admin secret is missing, as long as the search-only parent key is cached or mounted: the key is signed locally, byte for byte as before (#141).
- Setting `ssr_cache.ttl_seconds` to 0 no longer switches off the 20-second pause that spares page views the Typesense timeout during an outage (#141).
- Buttons across the search interface (result-card filters, facet headings, chips, typeahead rows, export menu, "Clear" links) show their own hover style again instead of the theme's grey; hover text uses `--primary-hover`, and the empty state's "clear" button tints instead of filling solid (#134).
- The "Sort by" and "Per page" menus show the theme's dropdown arrow again, "Per page" no longer stretches full width, and search boxes and facet checkboxes show one focus ring instead of two (#134).
- On tablets (768–1023px) the filter column no longer slides under the sticky site header, and the "Everything" tab's combined list is ruled between results like the other lists (#138).
- In Windows high-contrast mode the selected view, the highlighted suggestion and the year slider's track, selection and histogram stay visible (#139).
- Arabic result titles, excerpts and map popup titles lay out right-to-left: they carry `dir="auto"` beside their `lang`, as the theme's item page does. Records whose language is written "Kabiyè" or "Dyula" get a language tag (#139).
- Screen readers hear the active-filter count on the Filters button, and "Exporting…" on the Export button while an export runs (#139).
- On a phone, the filter drawer is used from the first render, instead of the desktop facet panel being mounted and then swapped out. The entity map closes an open popup when the results change, no longer sends its data twice on load, and no longer leaves an unhandled error when a cluster click fails (#141).
- A logged exception is no longer expanded into the message text when a log line names `{exception}` (#141).
- After opting into related documents for a query with no keyword match, the page no longer sends a "did you mean" lookup whose answer it never shows (#141).
- Records dated on or before 1 January 1970 show their full date on the result card, carry a full `YYYY-MM-DD` in `<time datetime>` and keep the `DA` field in RIS export, instead of falling back to the year (#132).
- A facet's value search also matches the label shown on each row, so "French" finds the Language value stored as "Français" on the English site. With a server-side value search, the loaded values whose label matches are kept beside its results (#137).
- After you opt into (or out of) related documents, keyboard focus stays on the toggle once the new results arrive, instead of falling to the top of the page, on every search surface and on the Everything tab (#137).
- Pressing "Go" with the page-jump field empty no longer jumps to page 1 (#137).
- The URL's `#anchor` is no longer dropped the first time a search surface writes its state to the address bar (#137).
- With both year handles on the same year (both at the end of the span, say), dragging moves whichever handle goes the way you drag, so the range can always be widened. The slider also no longer sends the same range a second time 400 ms after a keyboard move followed by a reset, a track click or a drag (#137).
- On the Everything search, pressing Back right after typing no longer lets the typed text overwrite the page you went back to (#137).
- The header search drops its pending suggestions when the panel closes (Escape, clicking elsewhere, leaving the box), so a screen reader no longer hears "No matches" from a closed panel, and returning to the box shortly after leaving it no longer closes the panel a moment later (#122).
- An edit that touched more than 25 items indexed each of them twice, once for each journal entry a save writes; each item is now applied once per drain (#133).
- Editing an item set (its title or description, for example) no longer queues every item in the set for reindexing, hidden from public search until the queue drains; for the press set that was about 16,700 articles. Members are requeued only when the set is deleted, and items that link the set as a value are requeued on any change to it (#133).
- The search pages' browser title no longer repeats the collection name, nor puts it in English on the French site. Old search and browse URLs on the French site redirect to `/recherche` and `/recherche/tout` instead of the English `/search` pages, and a malformed `?q[]=` on `/search/everything` no longer logs a PHP warning and searches for the word "Array" (#135).
- A search block set to the Entity index ignores the value pickers the entity collection does not have, instead of failing every search; the block form still shows those pickers, and a save now drops them. A Custom block saved before a facet was retired no longer fails on its first interaction (#136).
- The reindex job's flash message on the Maintenance page no longer drops the word "<timestamp>" from the collection name it describes, and the block form's "locked filter is too long" error is translated into French like the other locked-filter errors (#124).
- The release zip no longer ships `playwright.config.ts`, and its leak check also catches `src/svelte-shared` (#142).
- After a full reindex, items edited while it ran are no longer indexed a second time by the next queue drain, nor hidden from public search until that drain runs: promoting the new collections marks every change they already hold as applied (#141).

### Removed

- A two-word stopword that could never match, an unused client string, an unused view-mode option, an unreachable drawer handler and some dead style rules (#128).
- The `minimatch` override in `package.json`, no longer needed: every dependency now requires a fixed release (#143).

## [3.29.4] - 2026-11-26

**Upgrade:** no reindex; install over 3.29.3.

### Fixed

- Saving a record no longer removes items from search when Typesense refuses all of them at once (the embedding model not loaded, say) while it accepts an index entry changed in the same save, as happens when you edit an authority. The live update now stops and retries the whole save later, as it already did when nothing at all was accepted; a few records refused among others that are accepted are still removed until fixed.

## [3.29.3] - 2026-11-24

**Upgrade:** no reindex; install over 3.29.2.

### Fixed

- An expanded or searched facet list leaves room between its scrollbar and the counts, which used to sit right against it.

## [3.29.2] - 2026-11-23

**Upgrade:** no reindex; install over 3.29.1.

### Changed

- The results toolbar on a phone is two rows instead of four. The view toggle shares the first row with Copy link and Export, now icon-only squares (their names are kept for screen readers). Filters and the sort order share the second row at equal width; the "Sort by" prefix is hidden there, since the menu already shows the order.

## [3.29.1] - 2026-11-21

**Upgrade:** no reindex; install over 3.29.0. If 3.29.0 is not installed yet, its reindex still applies.

### Changed

- Dependencies updated. The search bundle is built with Svelte 5.59.1 (from 5.57.3) and Vite 8.3.8. Svelte 5.59 adds a custom renderer API that the bundle cannot drop, about 4 KB gzipped for each visitor, so the bundle budget rises from 65 000 to 70 000 bytes. The PHP client moves to Guzzle 8.5.4 (from 8.3.1). The development tools move too: ESLint 10.15, typescript-eslint 8.73, Prettier 3.10.1 with prettier-plugin-svelte 4.2.0 (which reformats eight components; they compile to identical code), Vitest 5.1.1, jsdom 31, Playwright 1.65.1, PHPUnit 13.4.8 and PHPStan 2.3.7. TypeScript stays on 6.0, because typescript-eslint and svelte-check do not accept 7 yet, and `@types/node` stays on 24 to match the Node 24 runtime.

## [3.29.0] - 2026-11-21

**Upgrade:** the content schema becomes `iwac_v12`: run a full reindex right after installing (`discovery:reindex` or the admin button). It adds the sixth sentiment model and gives the articles of the newspapers added below their country.

### Added

- The sixth sentiment model, Claude Haiku 5.5, is indexed like the other five: a link can filter on its polarity, centrality and subjectivity (`claude_haiku_5_5_*`), and its filter chips name it. Article pages and the IwacVisualizations dashboards already showed it. A weekly check (`npm run check:sentiment`) now compares the indexed models with IwacVisualizations' model registry, so the next model added there fails CI here instead of going unnoticed.

### Changed

- **Requires Omeka S 4.2.1 or later** (the module declared `^4.0`). Its page block uses the block-template interface Omeka added in 4.1.0, and only 4.2.1 is tested.
- The interface language of a site's search follows the site's own locale setting, then its slug: a copy of the English site under another slug (a staging site) no longer shows French.
- The header search's settings are printed as an inert JSON block instead of an inline script, the last inline script the module put on every page; the site can now adopt a Content-Security-Policy that allows scripts from its own origin only. The header search's stylesheet is loaded by its script, on pages that have the search box.

### Fixed

- **Screen readers:** the search box in the site header no longer announces "No matches" on every keystroke, only once the suggestions have arrived and there are none; a superseded suggestion request is now cancelled rather than left to finish. The "Searching…" and match-count messages of a filter's value search, and the map's "Loading…", are announced reliably. The search box's clear button shows a focus ring, and the Export menu's list of formats is a labelled group.
- **Admin, Maintenance page:** the generation states (live, previous, retired…), the Retry and Clean up buttons, and the messages confirming a queued reindex, sync or cleanup are in French on the French admin; they were always in English. The page's section headings follow its title in order (they started one level too deep).
- `/search/everything` no longer asks the search server for its tab counts on load: with no query they are read from the server-rendered first pages. A full reindex also no longer counts entity mentions twice.
- The year slider's blue segment now runs exactly between its two handles (it sat one handle-radius to the right). The pager no longer leaves an empty strip below it on the "Everything" tab, the merged results' error box uses the page's text colour, a map popup links only web addresses, and the server log now shows the cause when an item-set page falls back to the theme's listing (it printed `{message}`).
- Searching within a long filter (organisations, authors…) kept showing the counts of the previous search after the query or another filter changed. It now searches again.
- **"Everything" tab:** a filter chip clicked on a merged result opens the matching tab filtered on it, but it came back each time that tab was reopened, even after it had been removed. It now applies once. A failed count of related documents beside the merged results no longer fails the whole tab: the results show, without that count.
- 1,792 articles had no country and were missing from every country filter and country page: five Burkinabè newspapers (Aujourd'hui au Faso, ActuBurkina, Actualite.bf, Burkimbia, Toute Info) were not in the newspaper-to-country table. They are now, with Crystal News (Bénin) and L'Express du Faso (Burkina Faso), whose articles are not online yet. Every reindex and every save now logs a warning naming any newspaper or publication whose publisher has no country, so the next new title is noticed.
- A filter value containing a comma was split in two when the address was read back. Selecting "Conseil Supérieur des Imams, des Mosquées et des Affaires islamiques" (organisations), a book title with a comma, or the CERFI channel worked, but reloading the page, opening a shared link or pressing Back found nothing. Each value now comes back whole. Old links that joined countries, types or decades with commas (`?f.country_ss=Bénin,Togo`) still work.

### Security

- `/discovery/health` and `/discovery/token` answer with `X-Robots-Tag: noindex`, so search engines do not list them.

## [3.28.1] - 2026-11-16

### Fixed

- The Language filter on the English site names each language in English (French, English, German…) instead of showing the French authority title (Français, Anglais, Allemand). Filter links and saved searches are unchanged, and no reindex is needed.

## [3.28.0] - 2026-11-15

**Upgrade:** install together with (or after) the IWAC theme release that introduces the ink-and-blue design; with an older theme the module follows that theme's colours and corners as before, since every colour, corner and shadow comes from the theme's tokens. No reindex.

### Changed

- **The search pages follow the theme's new look: ink and one blue.** Corners are square on the search box, buttons, filter chips, suggestion tags, highlights and menus, and nothing casts a shadow except the menus, the search suggestions and the phone filter drawer that float over the page. Highlighted search terms, active filters and the current view are marked in the theme's blue.
- **Fewer capital letters.** Spaced-out capitals stay only on each result's dateline ("NEWS ARTICLE · SEPTEMBER 15, 1977"). The "Filters" heading, the filter names (Year, Type, Country…), "Matched in", and the All / Content / Entities tabs are now written in normal sentence case.
- **The compact search block** placed on site pages is no longer a shadowed card: it sits between two thin rules, like the theme's other page sections. Its introduction text and the search box on `/search/everything` now use the full width instead of stopping at a narrow column.
- **Gallery view:** each tile's type and date sit on two lines instead of wrapping onto a line that started with a stray dot, and long source names wrap from the left.

### Fixed

- The filter drawer on phones showed "Filters" twice, once as its title and once as the panel's heading. The heading is kept for screen readers but no longer shown there.

### Security

- symfony/yaml goes to 8.1.11, which fixes exponential and quadratic parse times in its YAML parser ([GHSA-hwfg-qwvh-2wfx](https://github.com/symfony/symfony/security/advisories/GHSA-hwfg-qwvh-2wfx)). The module parses only its own bundled schema file with it (`SchemaLoader`), never visitor input, so nothing was exposed. The update clears `composer audit`, which had started failing CI.

## [3.27.2] - 2026-11-02

### Fixed

- Search results mixed in documents that do not contain the query. Every query also returned the embedding's nearest neighbours and counted them as results: on the Benin page, `koudouss` showed 108 results for 11 matches, and sorted by date its whole first page was 1980s articles on a Kérékou visit to Libya. Results, their count, the year histogram, facet counts, export and the federated tab badges now cover the documents that match. Sorted by relevance, the related documents are offered after the matches ("Show 97 semantically related items"); opting in lists them together with the matches under a banner, with a way back.
- Choosing "Relevance" on a page block whose default sort is a date order did nothing: the results stayed date-sorted and the dropdown snapped back. It now ranks by relevance.

### Security

- The build toolchain pins minimatch 11 and glob 14 through npm `overrides`, clearing a denial-of-service advisory in minimatch below 11.0.1 (reached through ESLint and typescript-eslint) and a cancellation-bypass advisory in glob 9–14.0.1 (reached through Lighthouse's Sentry plugin). Neither package ships in the release zip. A low-severity deepmerge advisory, reached through `@sveltejs/vite-plugin-svelte`, stays open: no deepmerge release fixes it, and the plugin only merges the build's own config.

## [3.27.1] - 2026-11-02

### Fixed

- The pager's Previous/Next buttons announced a name that did not contain their visible word ("Préc.", "Suiv.", "Prev"), which fails WCAG 2.5.3 for speech-input users and axe-core 4.14's `label-content-name-mismatch`. The visible words are now "Précédente"/"Suivante" and "Previous"/"Next", each part of the button's name; below 600px the buttons still show only chevrons.

## [3.27.0] - 2026-11-01

**Upgrade:** run **Modules → IWAC Search → Upgrade** (it creates `iwac_search_generation` and `iwac_search_worker`, moves `iwac_search_rollback` into the first and drops it). No reindex: the schemas stay `iwac_v11` and `iwac_index_v5`. Do not start a rebuild across the code swap — the write gate's MySQL lock names changed. A checkout deployed by hand now needs `npm ci && npm run build`; the release zip still carries the bundle. Details: [docs/operations-3.27.md](docs/operations-3.27.md).

### Security

- The server-side first page ran a page block's hand-written locked filter with the admin key, behind `is_public:=true && …`. A filter with an unbalanced parenthesis, such as `type_s:=article) || (type_s:=document`, escaped that guard and put private documents' metadata into the page and the shared snapshot cache (never their OCR). A locked filter is now checked when the block is saved and again before every render: unbalanced parentheses or backticks, a backslash and any mention of `is_public` are refused, and a stored one that fails falls back to the client's scoped key. Picker values ending in `*`, holding a backslash or wrapped in quotes are dropped.
- Resources with an unapplied change are left out of the server-rendered first page and of newly minted search keys (which then last two minutes) until the drain applies it, so a record just made private stops showing there at once.
- Uninstall revokes every search key the module cached in Typesense and deletes all their settings slots; it used to delete only the legacy slot, leaving the live key behind.

### Added

- `GET /discovery/health` for uptime monitors: Typesense reachability and the indexing backlog (pending changes, age of the oldest), 200 or 503, no secrets.
- JSON errors carry a stable `code` and a `request_id`, also sent as `X-Request-ID` and written to the log with the cause.
- The page block can be given theme or module markup through Omeka's block templates, and Omeka's site search finds a page by its search block's title and intro.
- A generation ledger: a rebuild records every collection it builds, deletes the generations it supersedes at once (keeping the live one and one previous per alias), and removes what an interrupted rebuild left. The maintenance page shows each generation's ledger status and whether a drain worker is active.
- The admin block form, the maintenance page and the scope, facet and error labels are translated into French.

### Changed

- A rebuild far smaller than the live corpus (a content type or the entity index below half) is refused, unless **Allow a smaller corpus** (`--allow-shrink`) is ticked. A rebuild waits up to two minutes for a Typesense that is still loading, and a stopped rebuild ends as stopped with a notice instead of an error.
- Saves no longer wait for each other: the write gate is eight striped locks, all of which only the drain and the rebuild cutover take.
- The drain is dispatched through a worker lease: a change saved while a drain runs is applied in the same run instead of waiting for the scheduled drain, and a Typesense outage costs one retry every two minutes rather than one failing job per save.
- A document Typesense rejects no longer stops the drain: it is removed from search, its changes are acknowledged and its id is logged. A batch with nothing accepted still counts as a server failure and is retried.
- On page blocks with a title, and on item-set pages, the surface's headings sit one level below the page's own heading. The federated "All" tab has a hidden Results heading.
- A missing `vendor/` makes the module report search unavailable instead of taking the whole site down.
- The facet "Editor" is labelled "Book editor" ("Directeur d'ouvrage"), since Omeka's own French for "Editor" reads as publisher.
- `asset/dist` is no longer committed; CI and the release build it. Release notes come from this changelog, and each release carries a `.sha256` and a build provenance attestation (`gh attestation verify <zip> --repo fmadore/IwacSearch`).
- The theme contract is synced from IWAC-theme 2.31.0.
- Development: browser tests with Playwright and axe; the client tests are type-checked, with `noUncheckedIndexedAccess` and type-aware ESLint; PHPUnit fails on deprecations and notices; CodeQL, `composer audit` and job timeouts in CI; Dependabot waits five days; Lighthouse budgets hold `/search` and `/search/everything`; the PHP follows PSR-12 (`composer lint` in CI); PHPStan runs at level 8 against the released Omeka S 4.2.1 tree instead of hand-written stubs; PHPUnit 13.4.5.

### Fixed

- Typeahead, export and map failures showed raw English transport errors; they now show translated text, and a failed map fetch says so and offers a retry instead of "no places". A surface that fails to mount shows a notice instead of an empty box, without stopping the others on the page.
- On screens narrower than 400 px, the List/Gallery/Map toggle lost its accessible names.
- Picking a typeahead entry within 250 ms of the last keystroke left the typed prefix as a query on top of the new filter.
- A slow "did you mean" reply could reappear above the next search's results.
- Syncing the URL wiped the browser history entry's existing state.
- The "Prominent facets" help mentioned a "More filters" control the client no longer has.
- The `iwacSearchUrl()` view helper failed when called without a view; it returns the federated search URL. A Typesense import answer that is not JSON lines now fails with a clear message.

## [3.26.2] - 2026-10-27

No reindex. Install alongside IWAC-theme 2.30.1.

### Changed

- A result card's DOI and Wikidata marks are drawn in their own colours (the DOI's yellow disc, Wikidata's red, green and blue barcode) instead of muted single-colour masks. They are the same files IWAC-theme 2.30.1 draws on the item page.

## [3.26.1] - 2026-10-26

No reindex.

### Fixed

- Clicking a cluster on the entity map zooms in one step. It did nothing: the handler read the cluster's position after MapLibre had cleared it from the click event, and threw.
- Entities that share exact coordinates (Mô and Djarkpanga in Togo, for one) never split apart at any zoom. Their cluster or dot now opens one popup listing every entity there, most-mentioned first ("2 entries at this location").

## [3.26.0] - 2026-10-26

**Upgrade:** the module now requires **PHP 8.4** (the live server runs 8.5). No reindex. Deploy with IwacVisualizations 1.85.0 and IWAC-theme 2.30.0, or a visitor moving between a search map and a dashboard map downloads MapLibre twice.

### Changed

- PHP 8.4 minimum; CI tests PHP 8.4 and 8.5. `symfony/yaml` 8; development moves to PHPUnit 13.
- Maps load MapLibre GL 6.16.0, with the same files and SRI hashes as IwacVisualizations 1.85.0.
- npm and Composer dependencies upgraded within their ranges; the theme contract is synced from IWAC-theme 2.30.0.

## [3.25.0] - 2026-10-23

**Upgrade:** schemas `iwac_v11` and `iwac_index_v5`. Run a **full reindex** right after installing: until the new collections are live, clicking an editor's name filters on a field the old collection does not index, and the search errors. Ship with IWAC-theme 2.28.0, which draws the same marks on the item page.

### Added

- Result cards link the record's DOI and its Wikidata entity, each led by its scheme's mark and opening in a new tab; entity cards on the index show their Wikidata QID the same way. Documents gain `wikidata_id` (the first wikidata.org URI on `dcterms:identifier`), and `doi` is stored as the bare `10.…` DOI.
- A reference card's citation line filters: the journal or publisher, a chapter's book and each of its editors are toggles, as the byline's authors already were. An edited volume's byline lists its editors, followed by "(dir.)". `editor_ss` becomes a facet ("Editor").

## [3.24.0] - 2026-10-21

### Changed

- Every icon is drawn with Lucide, the icon library of IWAC-theme and IwacVisualizations, instead of Bootstrap Icons, so the search box under the header matches the one in it. The drawer's close button, the Sentiment group's disclosure arrows and an active-filter chip's remove mark are icons instead of text characters.

## [3.23.2] - 2026-10-21

### Fixed

- The active-filter chip lists in the summary strip and the facet panel lost their list reset in a refactor, so the theme bulleted and indented them, and the summary strip ran to two lines with "sorted by" under the chips.

## [3.23.1] - 2026-10-20

### Fixed

- The date in a result card's dateline sits on the type label's baseline; it was about 0.75px off.

## [3.23.0] - 2026-10-19

### Added

- **An item-set search surface for the theme.** The `iwacItemSetSearch($itemSet)` view helper returns the content search scoped to one item set (URL state under `bset.`, first page server-rendered), which IWAC-theme's item-set page shows in place of its ledger. It returns nothing, and the page keeps the ledger, when Typesense is down, when the index holds under 98% of what the visitor may see of the set (authority sets, sets mixing indexed and unindexed classes) and for signed-in editors, whose count includes private items.

## [3.22.1] - 2026-10-10

3.22.0 was tagged but never published: its release build wrote the zip to the wrong path (an environment variable named `ZIP`, which Info-ZIP reads as options). 3.22.1 is 3.22.0 plus that workflow fix.

**Upgrade:** schema `iwac_v10`. Run a **full reindex**; until then cards render as before.

### Added

- Card bodies written by a model (the `bibo:shortDescription` summary, or a publication's table of contents on template 21) carry the EU "AI generated" mark, from the new `abstract_ai` field. RIS exports add an `N1` note beside such a summary's `AB`.
- A French catalogue for the module's PHP strings (`language/fr.mo`): the page block's landmark name and the no-script text translate on the French site.

### Changed

- The "search everything" page uses the stack's ruled tabs instead of filled orange pills, with manual activation; paging the All tab lands on the merged list and announces it.
- An error shows "Search unavailable", a translated hint and a Retry button instead of the raw transport message, and keeps the toolbar, so the mobile Filters drawer stays reachable.
- Dates are formatted in UTC and numbers by the page's locale, with real plurals. The year slider takes its bounds from the data and clamps a URL's range to them.
- Typing writes one history entry per burst, and recent searches no longer fill with a query's own prefixes.
- Accessibility: one live region per surface, speaking about the settled response; no nested or duplicated landmarks; focus stays in place when a control removes itself or a ticked facet re-sorts its group; the typeaheads are proper comboboxes; primary-coloured text under 4.5:1 is lifted to `--primary-hover`; "Link copied" is announced, and a failed copy says so.
- The search surfaces align to the theme's content edge and title grammar; the sticky facet column clears the theme's pinned section strip; the Subjects and Events entity types take the theme's new colours.
- Releases are gated on the whole CI suite, and the version and `npm audit` guards are ported from IWAC-theme. The MapLibre pins are checked weekly against IwacVisualizations.

### Fixed

- Two request races: a shared typeahead abort slot, and a search signal that arrived late.
- Concurrent first requests could each mint a search parent key, orphaning one in Typesense; the mint now runs under a database lock. A Typesense outage no longer costs every page view the SSR timeouts (a 20-second "unavailable" flag), and key expiry is rebased onto the visitor's clock.
- Enter on the search box's clear button or on "Clear history" ran the typeahead's highlighted row instead of pressing the button.
- A crafted numeric facet value (`0x10`, `1e3`) reached Typesense and error-stated the whole surface.

## [3.21.1] - 2026-10-06

Dependencies only: no schema change, no reindex, no module upgrade step. Deploy together with IwacVisualizations 1.75.2. Coming from 3.19.1 or earlier, follow 3.21.0's steps first.

### Changed

- The Typesense transport moves to Guzzle 8; `php-http/guzzle7-adapter` and `http-interop/http-factory-guzzle`, unused, are removed.
- The Map view loads MapLibre GL 6.12.0, with the same files and SRI hashes as IwacVisualizations.
- The bundle is rebuilt with Svelte 5.57.1 and Vite 8.3.3; the theme contract is synced to IWAC-theme 2.23.0.

## [3.21.0] - 2026-10-05

Also ships everything prepared as 3.20.0, which was never tagged.

**Upgrade:** publish **IWAC-docker v1.1.0** first (its `search-worker` runs the scheduled drain), run **Modules → IWAC Search → Upgrade**, then a **full reindex** to schema `iwac_v9`. Where a Content-Security-Policy is enforced, `worker-src` must allow `blob:` for MapLibre 6. See [docs/operations-3.20.md](docs/operations-3.20.md) and the deploy checklist.

### Added

- Gemma 4 31B (`gemma_4_31b_it_*`) and Qwen3.8 27B (`qwen3_8_27b_*`) sentiment fields are indexed and facetable, beside GPT-5.6 Luna, Mistral Small 2603 and DeepSeek V4 Flash 0731. The sidebar still surfaces the GPT-5.6 Luna trio only.

### Changed

- The rebuild cutover runs in phases: the corpus-sized work runs before the write gate, which covers only the late replay, one count check and promotion. The job log reports `gate_held_seconds`.
- Builds that are never promoted are dropped instead of staying in Typesense memory; journal and drain-job rows are pruned after seven days; saves no longer queue a drain while one is pending; deletes and aggregate reads are batched.
- Public keys embed the multi-search limit, and the IWAC-docker proxy serves only the search endpoints.
- MapLibre 6.11.2 is pinned to the exact files and SRI hashes IwacVisualizations uses. The header typeahead bundle shrinks from 8.8 to 5.9 KB gzipped.
- In dark mode, labels on a primary fill use the theme's `--ink-on-primary` (6.10:1) instead of white (3.23:1); the federated tabs are no longer dimmed with opacity.

### Fixed

- A write that threw inside a job held the mutation gate for the rest of the process, so other saves waited five minutes and failed.

## [3.19.1] - 2026-09-12

### Fixed

- The maintenance dashboard no longer crashes when the 3.19 database migration has not run, or only one module table exists. It shows recovery instructions and blocks job dispatch until the schema is ready. `php cli/repair-schema.php` creates only the missing tables, for an install Omeka already marks as upgraded.

## [3.19.0] - 2026-09-12

**Upgrade:** install the release zip, run the module upgrade, configure an alias-only search parent key, run a **full reindex**, revoke older parent keys, purge external caches of the bootstrap JSON and schedule `php cli/maintenance.php drain` every minute. See [docs/operations-3.19.md](docs/operations-3.19.md).

### Added

- Durable background indexing: a change journal written at Omeka's API events, drained by background jobs with a scheduled recovery drain.
- Guarded rebuilds: edits and deletions made during a build are replayed before promotion, source and index counts are reconciled, aliases are restored on failure, and previous generations are retained for controlled cleanup.
- Real Omeka 4.2.1 + Typesense 30.2 integration tests in CI.

### Changed

- Public metadata is projected for privacy: public search keys are alias-only, and restricted OCR is served only as bounded excerpts.
- Search, facets, counts, maps and exports share one exact-query behaviour. Requests have bounded timeouts and a single authorisation refresh, SSR caching tracks index changes, and supporting requests no longer inflate search analytics.
- A locked PHP dependency tree; Vitest 5.

## [3.18.0] - 2026-08-31

### Fixed

- The pre-3.0 filter URLs (`facet`, `sort_by`, `sort_order`, `resource_property`) answer 301 to `/search`, carrying `q` across, instead of a 200 per permutation that Google had indexed 1,306 times.

## [3.17.0] - 2026-08-26

**Upgrade:** schemas `iwac_v8` and `iwac_index_v4`; full reindex.

### Fixed

- An entity's mention count includes author, editor and publisher links again, as the Hugging Face figure always has; about 3,045 records showed a false 0. The card adds the authored share ("8 mentions · 8 as author"), and the entity index gains a Most authored sort. Incremental saves no longer drop authorship.

## [3.16.1] - 2026-08-25

### Fixed

- The typeahead panel no longer closes when the debounced search commits, so pausing to read a suggestion keeps it open.

## [3.16.0] - 2026-08-25

### Changed

- The typeahead no longer covers the results or eats clicks; page size (10/20/50) and a jump-to-page box; 24px targets; ruled active states; semantic and dark-map fixes.

## [3.15.0] - 2026-08-24

### Changed

- Accessibility: the mobile filter drawer is a full modal (focus trap, Escape, focus restore); visible focus indicators; a skip link and named results region; one announced result count; responsive gallery images.

## [3.14.0] - 2026-08-24

### Fixed

- Result, thumbnail, typeahead, map and export links stay on the site being browsed; the English site handed readers to the French one.
- A query that matches nothing says so, with "did you mean" chips and an opt-in to semantically related items, instead of presenting the vector leg's fixed top-k as results.

## [3.13.1] - 2026-08-14

### Changed

- The theme-token guard covers `asset/css/iwac-search.css` and every non-colour token; 113 fallbacks are corrected. A fallback chain passes when it resolves to the outer token's value. Supersedes 3.13.0.

## [3.13.0] - 2026-08-14

### Changed

- The theme-token guard walks every stylesheet the module ships, not only `src/`. Superseded by 3.13.1, which allows legitimate fallback chains.

## [3.12.0] - 2026-08-13

**Upgrade:** schema `iwac_v7`; full reindex.

### Added

- Audiovisual records gain their own channel, media kind, platform, duration, rights and watch-URL fields, an Audiovisual scope, and transcripts indexed as full text. A YouTube channel is no longer filed as a newspaper.

## [3.11.0] - 2026-08-07

**Upgrade:** schema `iwac_v6`; full reindex.

### Changed

- Sentiment is read from the three generation-2 annotators (GPT-5.6 Luna, Mistral Small 2603, DeepSeek V4 Flash 0731); GPT-5.6 Luna is the surfaced trio.

## [3.10.0] - 2026-08-06

### Added

- A page block can lock several types, countries, newspapers and languages, through a checkbox picker per field.

## [3.9.1] - 2026-08-06

### Fixed

- The ledger numerals no longer ask Besley for tabular figures it does not have.

## [3.9.0] - 2026-08-05

The first release since 3.0.0; it carries 3.0.1–3.8.x, which were not published separately. The schemas move to `iwac_v5` and `iwac_index_v3`; a full reindex covers every step.

### Added

- Ledger-row results with type badges, a list/gallery view, a summary strip and a loading skeleton.
- Accent-insensitive search, exact-phrase and excluded terms, a year histogram, result export, and the photographs subset.
- Arabic-transliteration synonyms, search analytics, a merged All tab on `/search/everything`, and a Map view on the entity index.
- Full incremental sync: batch operations, media edits and item-set deletion re-map in the same request.
- Publication tables of contents are searchable.
- While the module is active, Omeka's public advanced-search URLs redirect to the federated search.
- An installable module zip on every release; LICENSE, CITATION.cff and SECURITY.md.

## [3.0.0] - 2026-06-09

Carries the unpublished 0.2.6–2.0.x line.

### Added

- Clickable result-card filters; references show their publication type; per-block URL state; any facet value is searchable; results page through every match.
- The indexer reads Omeka's MySQL database directly instead of the Hugging Face dataset; Typesense 30.2.

### Removed

- The curated browse-config system: scopes are configured per page block, and `/search/everything` federates content and entities.

## [0.2.5] - 2026-04-27

### Fixed

- A per-search Typesense error inside a 200 `multi_search` response no longer crashes the page.
