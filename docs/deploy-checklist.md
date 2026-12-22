# Deployment and acceptance checklist

One section per release that needs a step or a check on deploy, newest first.
The last two sections, **Required rollout** and **Acceptance**, are the 3.19.0
baseline every later release builds on; [CHANGELOG.md](../CHANGELOG.md) has
the full notes of each version.

## Next release

**A full reindex is recommended; the schemas are unchanged.** Public keys carry one more restriction,
so install it promptly.

- [ ] Install the module update, then revoke the search-only parent key in Typesense: keys minted before the update stay valid for up to an hour, and revoking their parent ends them at once. With the key cached in Omeka, `/discovery/health` mints the next one; a mounted key is replaced by hand (step 3 of [operations-3.19.md](operations-3.19.md)). Visitors with a page open renew their key on the next search.
- [ ] `/discovery/health` answers 200 with `typesense.reachable` and the new `typesense.searchable` both true.
- [ ] The maintenance page shows its panels and buttons as before (its styles moved to `asset/css/iwac-maintenance.css`).
- [ ] Run the full reindex. It removes the private items indexed so far, so the document counts on the maintenance page drop by that number. Until a record is rebuilt or saved again it keeps its old item set IDs, thumbnail and source link.
- [ ] On the search page, ticking one country leaves the others listed, and ticking a second adds its results.

## 3.33.0 (2026-12-06): OpenAlex and ORCID links

**Schemas `iwac_v14` and `iwac_index_v7` — a full reindex is required.** The content collection gains
`openalex_id`, the entity collection `orcid` and `openalex_id`, all read from the openalex.org and
orcid.org URIs on `dcterms:identifier`.

- [ ] Install the module update, run the full reindex, and confirm `iwac_current` points at `iwac_v14` and `iwac_index_current` at `iwac_index_v7`.
- [ ] A reference reconciled with OpenAlex (item 5131) shows DOI (if any), OpenAlex `W…` and Wikidata links on its card; the OpenAlex mark reads in both themes.
- [ ] In the index, a researcher with both identifiers (item 2091, Olivier Walther) shows ORCID, OpenAlex `A…` and Wikidata links.

## 3.32.0 (2026-12-01): date precision and the December 2026 review fixes

**Schema `iwac_v13` — a full reindex is required** (the entity schema is unchanged). The content
collection gains `date_precision_s`, so a date catalogued as a month or a year is no longer shown
and exported as its first day. Reindex right after installing; until then every date reads as a
full day, as before.

- [ ] Install the module update, run the full reindex, and confirm `iwac_current` points at `iwac_v13`.
- [ ] A record catalogued with a month only (`dcterms:date` like `1994-03`) reads "mars 1994" on its card, and its RIS export has `DA  - 1994/03//`.
- [ ] A record dated with a year only reads "1994" and its RIS export has `PY  - 1994` and no `DA`.
- [ ] Signed in, an item set holding a private item shows Omeka's listing, not the search; signed out, the same set shows the search.

## 3.29.1 (2026-11-21): a dependency refresh

**No reindex** (the schemas are unchanged). The PHP client moves to Guzzle 8.5.4 and the search
bundle is rebuilt with Svelte 5.59.1, which adds about 4 KB gzipped to it. Install over 3.29.0;
if 3.29.0 is not installed yet, its reindex still applies.

- [ ] Install the module update; `/discovery/health` answers ok.
- [ ] `/search?q=imam` returns results, a facet filters them, and the header search box suggests as you type, with no console error.

## 3.29.0 (2026-11-21): the November 2026 audit fixes

**Schema `iwac_v12` — a full reindex is required** (the entity schema is unchanged). The content
collection gains the sixth sentiment annotator, Claude Haiku 5.5 (`claude_haiku_5_5_*`), and the
same reindex gives a country to the 1,792 articles of the five Burkinabè newspapers that were
missing from `data/newspaper-countries.json`. Reindex right after installing.

- [ ] Install the module update, run the full reindex, and confirm `iwac_current` points at `iwac_v12`.
- [ ] The reindex log has no "Press publishers with no country" warning, or only titles that are genuinely new (add those to the table).
- [ ] `/search?f.country_ss=Burkina+Faso&f.newspaper_ss=ActuBurkina` returns articles.
- [ ] `/search?f.claude_haiku_5_5_polarite_ss=Neutre` returns articles, and its chip reads "Polarity (Claude Haiku 5.5)".

## 3.28.0 (2026-11-15): the theme's ink-and-blue redesign

Presentation only: no reindex, no schema or key change. Ship it with the IWAC theme release that carries the new tokens (`tokens.json` here was synced from it).

- [ ] On `/search?q=ramadan`, in light **and** dark mode: corners are square (search box, buttons, chips, highlights, the Export and Sort controls), highlights and the year slider are blue, and spaced-out capitals appear only on the result datelines.
- [ ] The header typeahead and the Export menu still float with a small shadow; nothing else on the page has one.
- [ ] On a phone (390px), open Filters: the drawer's title reads "Filters" once, and "Clear all" appears at the top once a filter is on.
- [ ] A page with a compact search block shows it between two thin rules (one under a titled block), not as a card.

## 3.27.0 (2026-11-01): the cross-module review with DRESearch

**No reindex; run the module upgrade.** It creates the generation ledger
(`iwac_search_generation`) and the drain worker's lease (`iwac_search_worker`), and moves
`iwac_search_rollback` into the ledger. The write gate becomes eight MySQL locks, so let any
rebuild finish before swapping the code. The release zip carries the client bundle as
before; a checkout deployed by hand needs `npm ci && npm run build`. Everything operational
is in [operations-3.27.md](operations-3.27.md).

- [ ] Let in-flight rebuild jobs finish, install the zip, then **Modules → IWAC Search → Upgrade**; the maintenance page shows no schema warning and a **Ledger** column.
- [ ] `curl -s https://islam.zmo.de/discovery/health` answers 200 with `typesense.reachable: true` and a pending count; point the uptime monitor at it and let IWAC-docker's nginx rate-limit it like `/discovery/token`.
- [ ] Check that nginx's `/discovery/token` limit allows about one renewal a minute per open tab: while changes are pending, fresh keys last two minutes.
- [ ] Save two items from two browser tabs at once: neither save waits for the other, and both reach search within a minute.
- [ ] Run a full reindex: it succeeds, and afterwards the generation list shows one live and one previous generation per alias, older ones removed. A rebuild with a subset emptied on purpose needs **Allow a smaller corpus**.
- [ ] A page block with a title: the facet and result headings are one level below it (h3). Make a locked filter with an unbalanced `)` on a test block: saving is refused with a message, in French on the French admin.
- [ ] Search with Typesense stopped: the typeahead and the search show translated errors with Retry; the map says its places could not be loaded and offers Retry.
- [ ] The GitHub release lists the changelog section, and `gh attestation verify IwacSearch-v3.27.0.zip --repo fmadore/IwacSearch` passes.

## 3.26.2 (2026-10-27): DOI and Wikidata marks in colour

**No reindex.** A result card's DOI and Wikidata marks are drawn in their own colours (the
DOI's yellow disc, Wikidata's red, green and blue barcode) instead of muted single-colour
masks, the same files IWAC-theme 2.30.1 draws on the item page.

- [ ] Install alongside IWAC-theme 2.30.1.
- [ ] Search for a work with a DOI and an entity with a Wikidata id: both marks show in colour on the result card, light and dark.

## 3.26.1 (2026-10-26): map clusters open

**No reindex.** Clicking a cluster on the entity map did nothing: the handler read the
cluster's position after MapLibre had already cleared it from the click event, and threw.
A cluster now zooms in one step, as intended. Entities that share exact coordinates (Mô
and Djarkpanga in Togo, for one) never split apart at any zoom, so a cluster or dot that
stands for several of them now opens one popup listing every entity, most-mentioned first.

- [ ] Entity index → Map: click a numbered cluster; the map zooms in on it, light and dark, with no console error.
- [ ] Zoom into Togo near Kpangam and click the "2" there: a popup headed "2 entries at this location" ("2 entrées à cet endroit" on the French site) lists Mô and Djarkpanga, each linking to its record.

## 3.26.0 (2026-10-26): MapLibre 6.16.0, PHP 8.4 and a dependency refresh

**No reindex.** The schemas are unchanged. The module now requires **PHP 8.4** (the live
server runs 8.5), and its PHP dependencies move to symfony/yaml 8 and PHPUnit 13. Maps load
MapLibre GL 6.16.0 with the same files and SRI hashes as IwacVisualizations 1.85.0: deploy
the two together, or a visitor moving between a search map and a dashboard map downloads
MapLibre twice.

- [ ] Install the module update alongside IwacVisualizations 1.85.0 and IWAC-theme 2.30.0.
- [ ] Entity index in map view (the List | Map switch; the URL gains `?b<block id>.view=map`, e.g. `b1168` on the English Index page): the map renders in light and dark, the browser console shows no SRI or module errors, and the network panel loads `maplibre-gl@6.16.0`.
- [ ] Open a dashboard map, then the search map in the same tab: MapLibre is not downloaded a second time.

## 3.25.0 (2026-10-23): DOI and Wikidata links, clickable containers and editors

**Schemas `iwac_v11` and `iwac_index_v5` — a full reindex is required.** Content
and entity documents gain `wikidata_id`, the QID of the Wikidata entity the
record is reconciled with (a wikidata.org URI on `dcterms:identifier`), and
`doi` is stored as the bare DOI; `editor_ss` becomes a facet. Reindex right
after installing: until the new collection is live, clicking an editor's name
filters on a field the old collection does not index, and the search errors. Ship with IWAC-theme
2.28.0, which draws the same two marks on the item page.

- [ ] Install the module update, then run the full reindex and confirm `iwac_current` points at `iwac_v11` and `iwac_index_current` at `iwac_index_v5`. Until then the DOI link already shows (the field existed), the Wikidata link does not.
- [ ] References scope: a reconciled journal article (e.g. item 125674) ends its source line with the DOI mark + `10.48734/…` and the Wikidata mark + `Q141697087`, each opening in a new tab, light and dark.
- [ ] Entity index: a reconciled authority (Laïcité, Revue Akofena) shows its Wikidata link on the card's source line.
- [ ] Click a journal, book or publisher name in a reference card's citation line: the results narrow to it, the chip turns primary, and a second click removes the filter.
- [ ] Click an editor in a chapter's "(dir. …)" and in an edited volume's byline (Ouvrage collectif, e.g. item 15710, "Gilles Holder, Moussa Sow (dir.)"): the results narrow to that editor's books and chapters.

## 3.22.1 (2026-10-10): review fixes

The first release carrying these changes. 3.22.0 was tagged but never published: its release build wrote the zip to the wrong path (an env var named `ZIP`, which Info-ZIP reads as options). 3.22.1 is 3.22.0 plus that workflow fix.

**Schema `iwac_v10` — a full reindex is required.** Content documents gain
`abstract_ai`, true when the card body is a model's text (the
`bibo:shortDescription` summary, or a publication ToC on template 21); the
result card shows the EU "AI generated" mark for it. New field only. The
indexer now also reads `resource.resource_template_id` (no migration — the
column is Omeka core's).

- [ ] Install the module update, then run the full reindex (admin button, `cli/reindex.php` or `omeka-cli discovery:reindex`) and confirm `iwac_current` points at `iwac_v10`. Until then cards render exactly as before (no flag, no mark).
- [ ] Browse `/s/westafrica/search` with no query: article cards whose body is the AI summary open with the EU "AI generated" mark, light and dark; a query matching OCR text shows its snippet without the mark. A publication card's ToC excerpt carries it too.
- [ ] Export RIS from a browse page: AI summaries carry an `N1` note beside their `AB`.

## 3.21.1 additions

Dependencies only: no schema change, no reindex, no module upgrade step.

- [ ] **Deploy together with IwacVisualizations 1.75.2.** Both now load MapLibre GL 6.12.0 from the same jsDelivr files with the same SRI hashes. Shipping one without the other works, but then a page that has both maps downloads two copies of MapLibre.
- [ ] Open the Map view on the entity index (`/s/westafrica/page/index`, Map toggle) and confirm clusters render; in devtools, `maplibregl.getVersion()` reads `6.12.0`, and the three jsDelivr requests carry `integrity`.
- [ ] **Typesense transport is Guzzle 8** (from 7; `php-http/guzzle7-adapter` and `http-interop/http-factory-guzzle` are gone from `vendor/`). Confirm a search returns results, and that the maintenance page shows the live aliases and the generation list — both are read through the new client. CI's Omeka 4.2.1 + Typesense 30.2 job already exercises it end to end.

## 3.21.0 additions

**Schema `iwac_v9` — a full reindex is required.** The index now carries all
five AI sentiment models: Gemma 4 31B (`gemma_4_31b_it_*`) and Qwen3.8 27B
(`qwen3_8_27b_*`) join the three already there. New fields only; the reindex
builds `iwac_v9` and swaps `iwac_current` to it as usual.

- [ ] Run the full reindex (admin button, `cli/reindex.php` or `omeka-cli discovery:reindex`) and confirm `iwac_current` points at `iwac_v9`.
- [ ] Spot-check one article annotated by all five: the document carries `gemma_4_31b_it_polarite_ss` and `qwen3_8_27b_polarite_ss` beside `gpt_5_6_luna_polarite_ss`. The sidebar is unchanged — GPT-5.6 Luna remains the one surfaced trio.

- [ ] **Content-Security-Policy, if one is enforced:** the Map view now loads MapLibre 6, which is ES-module only and boots its worker from a `blob:` URL — `worker-src` must allow `blob:` (and `script-src` must allow `https://cdn.jsdelivr.net`, as before). IwacVisualizations has needed the same since its MapLibre 6 move, so a site serving both is already configured.
- [ ] Open the Map view on the entity index (e.g. `/s/westafrica/browse/…` with the Map toggle) and confirm clusters render; in devtools, `maplibregl.getVersion()` reads `6.11.2`, and the three jsDelivr requests carry `integrity`.
- [ ] Confirm the header typeahead still suggests on a non-search page (its bundle was slimmed from ~25 KB to ~16 KB).
- [ ] On `/search`, walk the result states once — a query, a zero-result misspelling (the "Did you mean" chips), a query that only matches semantically (the opt-in and its banner), and the Filters drawer on a phone. `App.svelte` was split into a fetch module and three components; a mocked-backend render of these states was pixel-identical before and after, but it has not been seen against the live index.
- [ ] On `/search/everything` in **dark** mode, the active tab (All / Content / Entities), the Filters count badge and the empty state's clear button on hover read dark ink on orange. That ink is the theme's `--ink-on-primary`, defined from the IWAC-theme release after 2.22.0; on 2.22.0 or older those three fall back to white, as before (3.23:1 in dark). Light mode is unchanged, and the active tab's count is no longer dimmed (3.87:1 → 4.78:1).

## 3.20.0 additions

Follow [operations-3.20.md](operations-3.20.md) after (or together with) the 3.19 rollout below.

- [ ] Run the Omeka module upgrade (purifies and flags existing search blocks' intro text).
- [ ] Publish IWAC-docker's v1.1.0 release (its php image also runs `search-worker`), then deploy IWAC-docker with its `docs/deploy-hardening.md`: recreate `typesense` at a quiet time, start `search-worker`, recreate `web`. This satisfies the 3.19 "schedule the drain" item.
- [ ] Confirm `/search-api/multi_search` still serves the search page and header typeahead, and that `/search-api/keys` or `/search-api/collections` answer 403.
- [ ] On the first rebuild, read `gate_held_seconds` and `catch_up` in the job log, and check the maintenance page's generation list.
- [ ] On staging, save an item with a missing required value inside a long-running job, then save another item from the admin: the second save must not wait for the job to finish.

These are live-environment checks, still pending. Follow the ordered migration in [operations-3.19.md](operations-3.19.md); publishing a GitHub release does not deploy the module.

## Required rollout

- [ ] Install the release zip (includes production dependencies) or install source with Composer from its lockfile.
- [ ] Upgrade the Omeka module to create the journal and rollback tables before resuming catalog writes.
- [ ] Configure an alias-only search parent; replace any mounted wider key.
- [ ] Run a full reindex and verify source/server counts, successful replay and both live aliases. This also applies all earlier schema migrations. Keep search in maintenance during the first privacy migration if the outgoing index contains values that must no longer be exposed.
- [ ] Revoke old parent keys, open `/discovery/health` once so a revoked cached key is replaced, and purge external caches containing old bootstrap JSON.
- [ ] Schedule the maintenance drain command every minute and verify the Omeka background worker.
- [ ] Check pending count/oldest timestamp, logs and storage capacity for retained generations. Schedule explicit pruning as appropriate.

## Acceptance on staging, then the live site

- [ ] Verify public metadata, linked authority visibility, thumbnails and bounded restricted-OCR excerpts with controlled fixtures. Inspect both SSR and browser responses; public keys must deny retained concrete collections and full OCR/vector projection.
- [ ] Edit, privatize and delete fixture items/authorities; move media and change item-set membership. Confirm queued work drains and content/entity search updates. Do not assume a fixed five-second withdrawal guarantee.
- [ ] On staging, interrupt Typesense, save a fixture change, restore the service and retry draining. Confirm work remains pending until successfully applied.
- [ ] On staging, edit/delete fixtures during a rebuild and inject a failing build. Confirm reconciliation and retention of the previous working aliases.
- [ ] Exercise content/entity/All search, exact and excluded terms, facets, year histogram/retry, map, export and pagination. Counts and scope must agree; histogram intentionally ignores its own selected year interval.
- [ ] Verify matching SSR hydration, sorted/page share links, browser Back, FR/EN labels, header suggestions and keyboard selection.
- [ ] Check list/gallery cards, entity mention/authorship counts, mobile filters, focus, Escape dismissal and scroll restoration.
- [ ] If analytics is enabled, provision rules and verify real searches are counted while auxiliary traffic is excluded. Native no-hit analytics and the browser semantic-only outcome have different meanings.

Optional infrastructure/product decisions remain in [ROADMAP.md](../ROADMAP.md); tuning remains in [engineering-roadmap.md](engineering-roadmap.md).
