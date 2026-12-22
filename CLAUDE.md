# CLAUDE.md

Guidance for Claude Code working in this repository.

## What this is

Omeka S module that wires the public IWAC archive search to Typesense.
Companion to [IWAC-docker](https://github.com/fmadore/IWAC-docker), which
provides the Typesense container, nginx `/search-api/` proxy, and backups.

## Architecture invariants

- **Schema is the contract.** `data/schema.yaml` defines the content
  collection (and `data/schema-index.yaml` the entity collection).
  Everything downstream (indexer, scoped-key params, Svelte facet panel,
  presets) derives from them. Edit with care; schema changes force a
  version bump (`iwac_vN` → `iwac_vN+1`) and an alias swap on the next
  reindex.

- **Single source: the Omeka S MySQL database.** The indexer reads content,
  entities, sentiment, OCR (`bibo:content`), and `is_public` directly from
  Omeka via Doctrine DBAL (`OmekaSourceReader`), and only from public items: a
  private item has no document, while a public item with private values does. The Hugging Face dataset is no
  longer a search source — it remains a separately-published research artifact.
  `country_ss` is derived (newspaper→country / item-set), and `lda_topic_label`
  was dropped (HF-only). See `docs/data-sources.md` for the full rationale and
  the field→property map.

- **OCR privacy is enforced by scoped keys, not frontend discipline.**
  The public scoped key carries `exclude_fields: ocr_text,toc_txt,embedding` AND
  `filter_by: is_public:=true`, hardcoded in
  `PublicSearchPolicy` and `TypesenseSearchKeyProvider::mintPublicScopedKey()` (the shared sources
  of truth — deliberately NOT config-driven). Both are belt-and-suspenders
  security controls. The policy's `filter_curated_hits: true` is part of the
  filter, not a display option: without it Typesense does not apply `filter_by`
  to curated and pinned hits. Loosening any of them requires sign-off. While the change
  journal lists resources the drain has not applied yet, a freshly minted key
  also carries `&& id:!=[…]` over them (the newest
  `ChangeJournal::HIDDEN_LIMIT`) and lives only
  `TypesenseSearchKeyProvider::PENDING_KEY_SECONDS` (120 s, twice the client's
  renewal margin, so it is not renewed per search); the SSR excludes the same
  IDs and is skipped beyond that bound or when the journal cannot be read.
  With an empty journal the key is exactly `is_public:=true` for an hour.
  Keys minted before a change keep serving it until the drain applies it. The key also embeds
  `limit_multi_searches` (`MAX_MULTI_SEARCHES`); the client mirrors it in
  `transport.ts` and the drift check keeps the two equal — raise both if a
  request needs more. A page block's
  `locked_filters` are NOT part of this boundary — they are cosmetic
  client-side scoping only. They DO run with the admin key in the
  server-side first-page render, though, so `Search\FilterExpression`
  refuses one that could escape that render's `is_public:=true` group (an
  unbalanced `)`, an unpaired backtick, a backslash, any `is_public`): on
  save in `Site\BlockLayout\BlockHydration` (the block's `onHydrate()`, which
  also purifies the intro), and again before every render.

- **Admin API key never reaches the browser.** It's read from
  `/run/secrets/typesense_api_key` by `TypesenseClientFactory` (the only
  reader; it falls back to the `IWAC_TYPESENSE_API_KEY` env var for local dev
  outside Docker, never in production). The browser only ever sees a 1h scoped key.

## Module lifecycle

- `Module.php :: install` / `upgrade` — create the module's tables through
  `Indexer\IndexingSchema` (connection only: Omeka runs `upgrade()` while the
  module is inactive, so no module service resolves there): the durable ID
  journal `iwac_search_change`, the generation ledger
  `iwac_search_generation` (into which the upgrade folds the pre-3.27
  `iwac_search_rollback` record) and the drain worker's lease row
  `iwac_search_worker`. Uninstall drops them and the retired browse
  table, never Typesense collections — it logs the ones the ledger recorded.
- **The generation ledger owns collection cleanup.** Every build is recorded
  before its collection is created; a rebuild drops the builds an interrupted
  one left (`building` rows) before starting, and each promotion keeps the
  live generation plus the one it replaced per alias and deletes the older
  ones it retires (`Indexer\GenerationCleanup`). Nothing an alias targets is
  ever deleted. `CollectionRetention` (prune) runs the same ledger passes and
  the old name-regex rule for collections built before the ledger.
- `Module.php :: attachListeners` — injects the Svelte assets on the
  search routes + the site-wide header enhancer, and wires the
  `api.execute.pre/post` change-journaling events. Background jobs perform indexing; pre/post hold the mutation gate around writes, tracked per request object in `Indexer\WriteGate` because Omeka skips the post event when a write throws. The gate is striped (`Indexer\MutationLock`): a save takes any one of eight named locks, so saves never wait for each other; the drain snapshot and the rebuild's watermarks and cutover take all eight, in order, so they still exclude every save. A save starts a `DrainChanges` worker only when it wins the lease row `iwac_search_worker` (`Indexer\WorkerLease`); the worker loops until no save asked for work during its pass, so a row journaled mid-pass is never stranded, and `cli/maintenance.php drain` (every minute) works only when it can claim the lease. The indexer listener is
  resolved lazily at event fire time — do not resolve it eagerly, or
  every anonymous GET pays for the full indexer graph.
- Alias names are `IwacInstance::CONTENT_ALIAS` / `INDEX_ALIAS` everywhere
  (web, rebuild, drain, analytics, key scope) — not configuration.
- `SearchControllerFactory` — injects the scoped-key provider, the SSR
  renderer, the `/discovery/health` probe (it searches with a visitor's own kind
  of key, and replaces a cached parent key deleted on the server) and module
  config into the controller (deliberately NOT the Typesense client itself). A new public
  action goes in `Module::PUBLIC_ACTIONS` (tested against the controllers),
  and a new public route in `Site\PublicRoutes` (tested against a snapshot).
- `iwacItemSetSearch` (view helper, `Search\ItemSetSurface`) — the item-set
  page's Typesense surface, scoped by `item_set_ids:=[N]` under the `bset.`
  URL prefix. IWAC-theme's item-set template calls it guarded on its presence
  and renders its own ledger whenever it returns `''`: Typesense down, a set
  the index does not cover (authority sets; an editor's count with private
  items), any exception. Its core count uses `limit`, never `page`/`per_page`,
  which would reconfigure the ledger's shared `Omeka\Paginator`.

The cutover, retention and retry contracts are documented in `docs/operations-3.19.md` and, for what 3.20 changed (phased cutover, write gate, batched drain, retention), `docs/operations-3.20.md`; `docs/operations-3.27.md` covers the generation ledger, the rebuild guards, the striped gate, the drain lease and the hidden pending changes. Run the real integration suite when editing these boundaries.

## Conventions

- PHP 8.4+, strict types on every file.
- PSR-4 autoloading under `IwacSearch\` namespace, `src/` root: one class per
  file, test fakes included (`tests/php/Support/`).
- **PSR-12, enforced by `composer lint`** (PHP_CodeSniffer, `phpcs.xml.dist`,
  which lists the files it covers and its few exemptions). `vendor/bin/phpcbf`
  fixes the mechanical findings; run `composer lint` before committing PHP.
- **PHPStan runs at level 8 against the released Omeka S 4.2.1 tree**, not
  stubs: `tools/phpstan/bootstrap.php` loads Omeka's `bootstrap.php` from
  `OMEKA_VENDOR`, then puts the module's autoloader in front, as production
  does (core ships psr/log 1.x, the module 3.x). Locally:
  `OMEKA_VENDOR=/path/to/omeka-s/vendor/autoload.php vendor/bin/phpstan analyse`,
  and `vendor/bin/phpstan clear-result-cache` after pointing it elsewhere. CI
  downloads `omeka-s-4.2.1.zip` and checks its sha256. `tools/phpstan/omeka.stub`
  holds only what that tree cannot declare (view helpers and controller plugins
  resolved through `__call`, core docblocks that state the wrong type, each
  with its reason): a new helper or plugin the module calls goes there. No
  blanket ignores; fix a finding, or correct a wrong framework docblock in the
  stub, rather than casting or `@var`-overriding it away.
- **PHPUnit runs standalone, without Omeka**: `tests/php/runtime-stubs.php`
  declares the few Omeka/Laminas types a test double needs, with 4.2.1's
  signatures. PHPStan excludes that file (the real classes are loaded there).
- Composer deps live in `composer.json`; install with
  `composer install --no-dev` inside the php container after copying the
  module to the `omeka_files` volume.
- **`asset/dist/` is a build product, not tracked** (it was through 3.26.x).
  The release zip carries the bundle `release.yml` builds from the tag, and
  asserts it holds exactly the four files the module links; CI, Lighthouse and
  the release each run `npm run build` themselves. A checkout copied to a
  server by hand needs `npm ci && npm run build` first, or every search
  surface stays on its skeleton. Never commit a build: the release refuses a
  tree that tracks `asset/dist` again.
- French stopwords live in `data/stopwords-fr.json` and are PUT into
  Typesense as the `fr_default` set during the bulk reindex CLI.
- Synonyms (Arabic-transliteration variants) live in `data/synonyms-fr.json`
  and are PUT as the global `iwac_synonyms` set (linked via `synonym_sets`
  in `data/schema.yaml`). Search-time expansion — edits go live via
  `cli/synonyms-sync.php` or the admin button, no reindex.
- All bulk-reindex wiring lives in `src/Indexer/ReindexOrchestrator.php` —
  `cli/reindex.php` and `Job\BulkReindex` are thin entry points around it.
  Add new sync steps THERE, never in the entry points. New content mappers
  register in `MapperRegistry::default()` — the one list both the bulk and
  the incremental pipelines construct from. The incremental graph is built
  only by `IncrementalIndexer::create()` (job factory, CLI drain, cutover).
- `npm run lint` includes `scripts/check-schema-drift.js`, which fails CI
  when `FacetCatalog::FACETABLE_FIELDS`, the schema YAMLs, and the i18n
  `FACET_LABELS` disagree. If you add a facet, all four must move together.
  The same script also pins the server contracts the client restates:
  query_by/highlight constants and sort sets (each field also against the schema
  it runs on), the multi-search limit, the
  stopword, synonym and curation set names, the filter quoting of every
  numeric and boolean facet (client sets and `ScopeFilters::NUMERIC_FIELDS`
  against the schema types), and the public projection (`PublicSearchPolicy`
  against the client's `exclude_fields` and its export/map include lists). `AbstractMapper::SENTIMENT_MODELS` itself is held to
  IwacVisualizations' `config/sentiment-models.json` (its `active[]` list)
  by `npm run check:sentiment`, weekly in `sentiment-models.yml`.
- **PHP strings are gettext msgids.** A literal passed to `translate()` /
  `$t()` / `$translate()`, or a catalogue label marked `// @translate`, is
  extracted into `language/template.pot` by `npm run build:pot`; translate it
  in `language/fr.po` and run `npm run build:mo`. `npm run lint:pot` fails on a
  stale template, an untranslated msgid, a placeholder mismatch, and a marker
  or call the extractor cannot read. A msgid Omeka core also translates takes
  core's French verbatim: catalogues share one text domain, ours loads last.
- `npm run lint:docblocks` fails on two stacked PHP docblocks (only the
  last attaches to the symbol) — the drift that 3.20's review cleaned up.
- **Every locale table in `i18n.ts` must carry the same keys in `fr` and
  `en`** — `npm run lint:i18n` (`scripts/check-i18n.js`) enforces it. The
  tables are typed `Record<Locale, Record<string, string>>`, and that inner
  `string` means TypeScript never checks key parity; `translate()` then
  resolves `table[key] ?? STRINGS.fr[key] ?? key`, so a key missing from `en`
  serves the **French** string to English visitors rather than throwing.
  Tables are discovered from the type annotation and locales from the
  `Locale` union, so neither is a list to maintain. Mark a table
  `Partial<Record<Locale, …>>` to declare it deliberately locale-specific
  (`COUNTRY_LABELS`); that is the only exemption, and it is printed on every
  run so it stays visible.

## Versions, audit and releases

- **The version lives in five places** — `config/module.ini`, `package.json`,
  `package-lock.json` (twice: root and `packages[""]`) and `CITATION.cff`. The
  list is data in `scripts/lib/versions.js`; `npm run bump -- <patch|minor|major|X.Y.Z>`
  is its only writer (it hands the two npm files to `npm version`, then writes the
  rest and stamps `date-released`), and `npm run check:versions` is its guard, run
  on every push by `ci.yml` and against the tag by `release.yml`. A sixth site is
  one entry in that file. Never hand-edit the version.
- **`CHANGELOG.md` is the record, and the release notes.** Write each change under
  `## [Unreleased]` (Keep a Changelog: Added / Changed / Fixed / Removed /
  Security, upgrade steps in a bold lead line). The bump moves those entries under
  `## [X.Y.Z] - <date>`, dated like `CITATION.cff`, and leaves Unreleased empty;
  `check:versions` fails while the current version's section is missing, empty or
  dated differently; `release.yml`, which passes it the tag, also fails while
  anything is left under Unreleased. `release.yml` publishes that section, its relative links
  pointed at the tag, as the GitHub release notes, never `--generate-notes`,
  which for this direct-to-main history said only "Full Changelog". Preview
  them with `node scripts/release-notes.js X.Y.Z`.
- **`npm run check:audit`** fails on any high/critical advisory not written down,
  with its reason, in `scripts/lib/audit-exceptions.js` — and on an exception that
  is no longer needed. Ported from the theme; don't weaken it with `--omit=dev`
  (every dependency here is a dev dependency, so that turns it off). The PHP side
  is `composer audit --locked` in `ci.yml`, dev tools included; an advisory to
  live with goes under `config.audit.ignore` in `composer.json`, with its reason.
  CodeQL (`codeql.yml`) scans the client, scripts and workflows.
- **A release only publishes what CI passed.** `release.yml` calls `ci.yml`
  (`workflow_call`) as its `gates` job and `publish` needs it, so the tagged tree
  runs the whole suite — svelte-check, PHPUnit and PHPStan included. The tag must
  also be an ancestor of `main`. Pushing to `main` deploys nothing; the live site
  installs the release zip, published with a `.sha256` beside it and a build
  provenance attestation (`gh attestation verify <zip> --repo fmadore/IwacSearch`).
  Only the `attest` job holds `id-token`/`attestations: write`, and only `publish`
  holds `contents: write`; neither runs the build's npm or Composer code.

## Adding a new field

1. Add it to `data/schema.yaml`.
2. Bump the collection name (`iwac_vN` → `iwac_vN+1`) in the schema.
3. Update the relevant mapper to populate it from its Omeka property
   (declare the term in the mapper's `readTerms()`).
4. Run `cli/reindex.php` (or `omeka-cli discovery:reindex`, or the admin
   reindex button) — the indexer builds the new collection, then
   atomic-swaps the `iwac_current` alias. The swap is guarded: an empty or
   mostly-failed import aborts and the previous collection stays live.
5. Update the Svelte client if the field is user-visible.

## Architectural references

- **Triad (EngineAdapter / Indexer / Querier).** Mirrors
  [Daniel-KM's AdvancedSearch module](https://github.com/Daniel-KM/Omeka-S-module-AdvancedSearch).
  We're single-backend (Typesense), so EngineAdapter is implicit, but
  `src/Indexer/` (and a future `src/Querier/`, if server-side querying
  ever grows beyond the SSR renderer) follows the same naming so editors
  who know AdvancedSearch can navigate this codebase.
- **AbstractBlockLayout pattern** for the page block — standard Omeka S
  4.x convention. Block data is persisted as JSON in `site_page_block.data`;
  multiple block instances per page are supported.

## Visual design

The visual stance and the token contract live in **one place, in the theme** —
do not restate either here:

- [`docs/DESIGN-PHILOSOPHY.md`](https://github.com/fmadore/IWAC-theme/blob/master/docs/DESIGN-PHILOSOPHY.md)
  — the register ("press archive"), what to avoid.
- [`docs/DESIGN-SYSTEM.md`](https://github.com/fmadore/IWAC-theme/blob/master/docs/DESIGN-SYSTEM.md)
  — the token contract, the fallback rule, the breakpoints.
- `tokens.json` (synced into this repo) — the machine-readable truth. When it
  and any prose disagree, it wins.

This file used to carry its own copy of the token vocabulary. It went stale in
the way copies do: it advertised `--text-*` as a "fluid type scale" when only
the three display steps (`--text-3xl/4xl/5xl`) are `clamp()`ed and every UI
step is fixed on purpose — so that a 15px facet label doesn't quietly become
15.6px between breakpoints.

### Module-specific gotchas

- `asset/css/iwac-search.css` is hand-edited — **not** produced by Vite. It is
  now inside `npm run lint:theme`'s walk; it was outside it until 2026-08,
  which is how every colour fallback in it stayed on the pre-v2.6 blue-grey
  palette while `src/` was spotless.
- **Prefer a flat-literal `var()` fallback.** A `var(--a, var(--b, …))` chain
  only renders when the theme is absent, in which case the inner token is
  absent too, so the chain rescues nothing. `lint:theme` does not ban chains:
  it resolves them and fails one whose final literal differs from `--a`'s
  canonical light value (`var(--ink-strong, var(--ink, …))` claimed a headline
  ink degrades to body ink, and failed); a chain that resolves to the same
  value — the compact block's `var(--panel-bg, var(--surface, …))` — passes.
- All selectors are scoped under `.iwac-search-block` / the standalone shell —
  no global rules — so the module never collides with theme styles.
- **The token guard's rules are the theme's.** `scripts/check-theme-tokens.js`
  only names our sources and namespace (`--iwac-*`, minus `--iwac-vis-*`); the
  engine is `scripts/theme-token-guard.cjs`, written by the theme's
  `npm run sync:tokens` beside tokens.json. Never edit that copy. It refuses
  deprecated names (spacing is `--space-N` only), theme-internal parameters,
  re-declared theme tokens, unloaded font weights (Besley is 500/600/800), and
  a media width in a script (`matchMedia` strings) that is off the breakpoint
  contract. The weekly `theme-contract` workflow fails when either synced
  file falls behind the theme's master.
- **Stacking is stated against the theme's scale** — `var(--z-dropdown, 100)`
  for menus and typeaheads, `calc(var(--z-modal, 300) + n)` for the drawer —
  never a bare number that restates the theme's in a comment.
- **MapLibre is pinned to IwacVisualizations' exact files** (version, URLs and
  sha384 hashes in `src/svelte/lib/maplibreLoader.ts`), so the two modules
  share one cached copy and one `window.maplibregl`. Upgrade both together:
  `npm run check:maplibre` (weekly in `maplibre-pins.yml`) compares the pins with
  IwacVisualizations `main` and fails when this module falls behind it.
- **The header bundle loads on every page.** It may import only
  `translateSuggest()` from i18n, never `translate()`, and module-level code in
  anything it imports must not call into i18n — `npm run check:size` (the last
  step of `npm run build`) enforces a gzipped budget and refuses the app's
  string table in that bundle.

## Linked repos

- [IWAC-docker](https://github.com/fmadore/IWAC-docker) — Typesense + nginx + backup (private)
- [IWAC-theme](https://github.com/fmadore/IWAC-theme) — Omeka S theme (defines the design tokens this module consumes)
- [IWAC-Hugging-Face](https://github.com/fmadore/IWAC-Hugging-Face) — Omeka → HF pipeline
- [IwacVisualizations](https://github.com/fmadore/IwacVisualizations) — Omeka analytics module
