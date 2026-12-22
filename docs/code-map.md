# Code map

Annotated tree of the module. The README keeps a short orientation table;
this is the full picture.

```
IwacSearch/
├── Module.php                                  # Lifecycle + asset injection (M4: event listeners)
├── config/
│   ├── module.ini                              # Omeka module manifest
│   └── module.config.php                       # Routes, controllers, blocks, services
├── src/
│   ├── IwacInstance.php                        # instance data: class/item-set ids, site base + slugs, the two alias names
│   ├── Controller/
│   │   ├── SearchController.php                # /search, /search/everything, /discovery/token + /health, /browse redirect
│   │   ├── LegacySearchController.php          #   Omeka's public advanced-search routes → IwacSearch (redirect)
│   │   ├── ErrorEnvelope.php                   #   JSON error body: stable code + request_id (also X-Request-ID)
│   │   ├── HttpMessages.php                    #   trait: getRequest()/getResponse() as the HTTP messages Omeka dispatches
│   │   └── Admin/MaintenanceController.php     # /admin/iwac-search/maintenance (reindex, syncs, status)
│   ├── Asset/SvelteAssets.php                  # ONE place that knows the compiled bundle's file set
│   ├── Indexer/                                # Bulk + incremental indexing (reads Omeka MySQL)
│   │   ├── SchemaLoader.php                    #   reads data/schema*.yaml, versions collection names
│   │   ├── OmekaSourceReader.php               #   DBAL: keyset item stream + value loading
│   │   ├── PropertyValues.php                  #   one resource's values by term + the extraction primitives
│   │   ├── ExternalIds.php                     #   bare Wikidata QID / DOI from identifier values (card links)
│   │   ├── EntityAuthority.php                 #   entity lookup from classes 94/9/96/54/244
│   │   ├── EntityOccurrences.php               #   per-entity metric accumulator (histogram)
│   │   ├── CountryResolver.php                 #   derives country_ss (newspaper / item-set)
│   │   ├── LatinFolding.php                    #   accents → ASCII, for lookup and sort keys
│   │   ├── StopwordsSync.php                   #   PUTs fr_default to Typesense
│   │   ├── CurationSync.php                    #   PUTs iwac_diversity curation set
│   │   ├── SynonymsSync.php                    #   PUTs iwac_synonyms global synonym set
│   │   ├── AnalyticsSync.php                   #   provisions search-analytics rules (non-fatal)
│   │   ├── Mapper/                             #   one mapper per content subset (by class)
│   │   │   ├── MapperInterface.php · AbstractMapper.php
│   │   │   ├── ArticleMapper.php · PublicationMapper.php · DocumentMapper.php
│   │   │   ├── AudiovisualMapper.php · PhotographMapper.php · ReferenceMapper.php
│   │   │   ├── IndexEntityMapper.php           #   entity (index) collection docs
│   │   │   ├── SiteUrls.php                    #   public site URLs, shared by content + entity mappers
│   │   │   └── MapperRegistry.php              #   MapperRegistry::default() = ONE registration point
│   │   ├── CollectionOps.php                   #   shared create/import/guarded-promote lifecycle
│   │   ├── GenerationLedger.php · DatabaseGenerationLedger.php # every built collection, recorded before creation
│   │   ├── GenerationCleanup.php               #   ledger-driven orphan recovery + retention (never an alias target)
│   │   ├── ShrinkGuard.php · TypesenseReadiness.php #  promotion's per-type shrink check; /health wait before a rebuild
│   │   ├── Exception/                          #   ReindexCancelledException (notice) · VerificationException
│   │   ├── Reindexer.php                       #   content collection bulk pass
│   │   ├── IndexReindexer.php                  #   entity (iwac_index) collection bulk pass
│   │   ├── ReindexOrchestrator.php             #   wires the full bulk run (CLI + job share it); phased cutover
│   │   ├── IncrementalIndexer.php              #   applies journaled changes; create() = the one incremental wiring
│   │   ├── ItemEventListener.php               #   api.execute.pre/post bodies: journal IDs, schedule a drain
│   │   ├── WriteGate.php · AdvisoryLock.php    #   mutation gate held per write request (survives failed writes)
│   │   ├── MutationLock.php · AnyStripe.php · AllStripes.php # the gate as 8 named locks: a save takes one, drain/cutover all
│   │   ├── DatabaseLock.php                    #   MySQL GET_LOCK implementation of AdvisoryLock
│   │   ├── ChangeJournal.php · ChangeDrainer.php #  durable ID journal + bounded consumer / lease-coordinated worker
│   │   ├── WorkerLease.php                     #   one drain worker: request/claim/begin/finish handshake
│   │   ├── IndexingSchema.php                  #   the module's tables: install/upgrade/repair/uninstall
│   │   ├── DrainJobHistory.php                 #   prune old drain-job rows
│   │   └── CollectionRetention.php             #   old generations, journal rows, drain-job history
│   ├── Browse/FacetCatalog.php                 # facetable fields + content/entity sort sets
│   ├── Site/BlockLayout/IwacSearchBlock.php    # Page block — drop into any Site page (templateable)
│   │   ├── BlockSettings.php                   #   stored block data → normalised settings, on save and on render
│   │   ├── BlockHydration.php                  #   what a posted block is stored as: purified intro, checked filter
│   │   ├── BlockForm.php                       #   admin form's view model (partial: view/common/block-layout/)
│   │   ├── IntroHtml.php                       #   intro purification rules + plain text for site search
│   │   └── IntroMigration.php                  #   3.20 upgrade step: purify + flag stored intros
│   ├── Site/PublicRoutes.php                   # every public route once → root + site (+ French) route tables
│   ├── Site/HeaderSearchIsland.php             # the header typeahead's config as a JSON data island (no inline script)
│   ├── Job/                                    # Omeka background jobs
│   │   ├── AbstractTypesenseJob.php            #   shared skeleton: client, logger, error reporting around one step
│   │   ├── BulkReindex · SyncStopwords · SyncSynonyms · ProvisionAnalytics · PruneCollections # maintenance buttons
│   │   └── DrainChanges.php                    #   the lease-holding drain worker a save dispatches
│   ├── Form/MaintenanceForm.php                # CSRF-bearing POST forms for the maintenance page
│   ├── Log/
│   │   ├── OmekaPsrLogger.php                  # PSR-3 ↔ Laminas\Log adapter (psr/log 3.x-safe)
│   │   └── LoggerResolver.php                  # static helper: container → wrapped PSR-3 logger
│   ├── Util/ExceptionMessage.php               # flattens exception chains for logging
│   ├── View/Helper/                            # IwacBootstrapJson · IwacLocale · IwacSearchUrl ·
│   │                                           #   IwacItemSetSearch (item-set page surface, or '' → theme ledger)
│   ├── Search/
│   │   ├── PresetCatalog.php · Preset.php      # page-block scopes (all / country / references / entity index)
│   │   ├── ScopeFilters.php                    # page-block value pickers → filter_by (multi type/country/…)
│   │   ├── FilterExpression.php                #   structural check of a hand-written locked_filters (admin-key SSR)
│   │   ├── FacetValueLookup.php                #   live facet values for those pickers (degrades to null)
│   │   ├── SearchDefaults.php                  # per-collection query_by / highlights / default facet stack
│   │   ├── SurfaceBootstrap.php                # the bootstrap JSON every surface hands the Svelte client
│   │   ├── InitialResponseRenderer.php         # SSR: PHP→Typesense, inlines first page into bootstrap
│   │   ├── SnapshotCache.php · SnapshotCacheInterface.php # short-lived shared cache of that first page
│   │   ├── SearchStateQuery.php                # does the raw URL carry client state? (skip SSR)
│   │   ├── PublicSearchPolicy.php              # the response bounds every public key embeds (exclude_fields, limits)
│   │   ├── LegacySearchRedirect.php            # Omeka advanced-search query → IwacSearch URL (pure policy)
│   │   ├── RetiredQuery.php                    # the pre-3.0 surface's params, and what survives a redirect
│   │   ├── ItemSetSurface.php                  # item-set page: item_set_ids scope + index-coverage guard
│   │   ├── TypesenseSearchKeyProvider.php      # mints scoped keys for the browser
│   │   ├── HealthProbe.php                     # /discovery/health: reachable? searchable by a visitor? journal backlog
│   │   └── ValidatedKeyMemo.php                # APCu memo of mounted-secret scope validation
│   ├── svelte/                                 # Svelte 5 + TS client source — public bundle
│   │   ├── App.svelte                          #   per-mount root: owns search state, wires the rest
│   │   ├── main.ts                             #   IIFE entry; auto-mounts on every root
│   │   ├── header.ts · header.css              #   site-wide header typeahead bundle (framework-free)
│   │   ├── css.d.ts                            #   lets TypeScript import the .css side-effect modules
│   │   ├── components/                         #   SearchInput · SuggestDropdown · FacetPanel ·
│   │   │                                       #   FacetGroup · FilterChip · DateRangeSlider · SortSelect ·
│   │   │                                       #   ResultsToolbar · ResultsList · ResultItem ·
│   │   │                                       #   ResultSummary · ResultsEmpty · ResultSkeleton ·
│   │   │                                       #   SemanticFallback · DidYouMean · Pagination ·
│   │   │                                       #   ExportMenu · ViewToggle · MapView · Sparkline ·
│   │   │                                       #   FederatedApp · Icon
│   │   └── lib/                                #   typesense.ts (REST wrapper) · scopedKey (key lifecycle,
│   │                                           #   shared with the header) · authenticatedSearch (one
│   │                                           #   refresh on expiry) · suggestQuery (the suggest request,
│   │                                           #   header-safe) · searchResults (what the state fetches:
│   │                                           #   results, histogram, did-you-mean, map set) ·
│   │                                           #   initialState · federatedCounts (tab badges from the
│   │                                           #   snapshot) · semanticFallback (the "related items" offer) ·
│   │                                           #   types.ts · urlState.ts · i18n.ts · announce ·
│   │                                           #   queryBuilders · queryPolicy · transport · sanitize ·
│   │                                           #   suggestions · searchHistory · filterChips ·
│   │                                           #   filterState · filterDrawer · typeahead · viewMode ·
│   │                                           #   tabSeed (Everything chip → collection tab) ·
│   │                                           #   resultCard (a card's fields from a hit; .svelte.ts:
│   │                                           #   reactive) · siteUrl (item URLs on the site being read) ·
│   │                                           #   languages (dcterms:language → BCP-47) · headings ·
│   │                                           #   refocus · pageWindow · yearBounds · mapPopup ·
│   │                                           #   clipboard · export · sparkline · thumbnail ·
│   │                                           #   maplibreLoader
│   ├── svelte-shared/components/Drawer.svelte  # slide-in overlay (animation, ESC, scroll lock)
│   ├── svelte-shared/lib/focusTrap.ts          # the modal dialog's focus contract, as plain DOM functions
│   └── Service/                                # Service-locator factories only (services live elsewhere)
│       ├── SearchControllerFactory.php
│       ├── TypesenseClientFactory.php          # Admin client (reads Docker secret)
│       ├── TypesenseClientLazy.php             # static helper: container → memoizing Closure
│       ├── BlockLayout/IwacSearchBlockFactory.php
│       ├── Controller/{MaintenanceControllerFactory,LegacySearchControllerFactory}.php
│       ├── Indexer/{IncrementalIndexerFactory,ItemEventListenerFactory}.php
│       ├── Search/InitialResponseRendererFactory.php
│       └── ViewHelper/IwacItemSetSearchFactory.php
├── cli/
│   ├── bootstrap.php                           # shared CLI bootstrap (autoload, logger, client)
│   ├── database.php                            # DBAL connection from Omeka's database.ini (IWAC_OMEKA_DB_INI)
│   ├── reindex.php                             # `discovery:reindex` entry point
│   ├── maintenance.php                         # status · drain (cron, every minute; needs the lease) · prune
│   ├── repair-schema.php                       # idempotent table recovery for a deploy that missed the upgrade
│   ├── stopwords-sync.php                      # fr_default set only, no reindex
│   └── synonyms-sync.php                       # iwac_synonyms set only, no reindex
├── data/
│   ├── schema.yaml                             # Content collection (source of truth)
│   ├── schema-index.yaml                       # Entity (iwac_index) collection
│   ├── stopwords-fr.json                       # French stopword set (loaded as fr_default)
│   ├── synonyms-fr.json                        # Arabic-transliteration synonym groups
│   └── newspaper-countries.json                # Newspaper → country map (derives country_ss)
├── scripts/
│   ├── check-schema-drift.js                   # CI gate: catalog ↔ schemas ↔ i18n labels, PHP ↔ TS contracts
│   ├── check-docblocks.js                      # CI gate: no stacked PHP docblocks
│   ├── check-i18n.js                           # CI gate: every locale table has the same keys and {var} tokens in fr/en
│   ├── check-bundle-size.js                    # build gate: gzipped budgets; no app strings in the header bundle
│   ├── check-theme-tokens.js                   # CI gate: runs the theme's token guard over src/ + asset/css/
│   ├── check-versions.js · bump-version.js     # version guard + its only writer (sites: lib/versions.js)
│   ├── release-notes.js                        # a version's CHANGELOG.md section → its GitHub release notes
│   ├── check-audit.js                          # CI gate: npm audit high+, minus lib/audit-exceptions.js
│   ├── build-mo.js                             # fr.po → fr.mo; --check (in lint) asserts they agree
│   ├── build-pot.js                            # PHP msgids → template.pot; --check (in lint): fr.po complete, sprintf args kept
│   ├── check-maplibre-pins.js                  # scheduled: MapLibre pins == IwacVisualizations main's
│   ├── check-sentiment-models.js               # scheduled: SENTIMENT_MODELS == IwacVisualizations' active models
│   ├── check-lighthouse.js                     # Lighthouse budgets vs tests/lighthouse/baseline.json
│   ├── lighthouse/{capture,server}.js          #   fixture capture from the live site · gzip static server
│   ├── benchmark-search.js                     # read-only query comparison harness (integration server)
│   └── theme-token-guard.cjs                   # SYNCED from IWAC-theme (npm run sync:tokens) — never edit here
├── language/fr.po · fr.mo                      # PHP-side strings (Omeka translator); npm run build:mo
├── view/
│   ├── iwac-search/search/{index,everything}.phtml
│   ├── iwac-search/admin/maintenance/index.phtml      # Admin maintenance page
│   ├── common/iwac-search-mount.phtml                 # Shared Svelte mount partial (one source of truth)
│   ├── common/iwac-federated-mount.phtml
│   ├── common/iwac-item-set-search.phtml              # Item-set page surface (theme calls iwacItemSetSearch)
│   └── common/block-layout/iwac-search-block.phtml
├── asset/
│   ├── css/iwac-search.css                     # Block container + skeleton (consumes IWAC-theme tokens)
│   ├── css/iwac-maintenance.css                # the admin maintenance page
│   └── dist/                                   # Compiled bundles (npm run build; untracked, in the release zip)
│       ├── iwac-search.{js,css}                #   public client
│       └── iwac-search-header.{js,css}         #   site-wide header typeahead
├── .github/
│   ├── dependabot.yml                          # weekly grouped updates: npm + composer + actions
│   └── workflows/
│       ├── ci.yml                              # versions + audit + lint + svelte-check + vitest + build;
│       │                                       #   PHP 8.4/8.5: php -l, phpcs, PHPUnit, PHPStan (Omeka 4.2.1 zip);
│       │                                       #   integration (also workflow_call)
│       ├── release.yml                         # gates (= ci.yml) → build zip → publish
│       ├── codeql.yml                          # CodeQL over the client, scripts and workflows
│       ├── lighthouse.yml                      # PRs + main: npm run check:lighthouse on the CI runner
│       ├── theme-contract.yml                  # weekly + PRs touching them: tokens.json + guard engine vs IWAC-theme master
│       ├── maplibre-pins.yml                   # weekly: MapLibre pins vs IwacVisualizations main
│       └── sentiment-models.yml                # weekly: sentiment roster vs IwacVisualizations' active models
├── docs/
│   ├── data-sources.md                         # Why the indexer reads Omeka MySQL directly
│   ├── search-behaviour.md                     # facet stack, URL state, block scopes, semantic offer — and why
│   ├── deploy-checklist.md                     # per-release deploy steps and checks, newest first
│   ├── operations-3.19.md · -3.20.md · -3.27.md # cutover, write gate, drain, ledger and retention contracts
│   ├── release-history.md · module-review-*.md # historical records
│   ├── code-map.md                             # this file
│   └── engineering-roadmap.md                  # Refactoring / hardening roadmap + deferred items
├── tools/phpstan/
│   ├── bootstrap.php                           # loads the released Omeka 4.2.1 tree (OMEKA_VENDOR), module loader in front
│   └── omeka.stub                              # only what that tree cannot declare: __call helpers/plugins, wrong core docblocks
├── tests/
│   ├── php/                                    # PHPUnit, standalone: module vendor/ + runtime-stubs.php, no Omeka
│   ├── integration/                            # real Omeka + MariaDB + Typesense lane (rebuild.php, contracts.php)
│   ├── client/ · browser/                      # Vitest · Playwright + axe on the built bundle (services stubbed)
│   └── lighthouse/                             # npm run check:lighthouse baseline + fixtures
├── composer.json                               # `composer lint` (phpcs) · `composer test` (phpunit)
├── phpcs.xml.dist                              # PSR-12; line length advisory; Module.php side effects allowed
├── phpstan.neon                                # level 8 against the real Omeka tree, no blanket ignores
├── phpunit.xml
├── tokens.json                                 # Generated snapshot of IWAC-theme's design tokens
├── package.json                                # Vite 8 + Svelte 5 + TypeScript 6 toolchain
├── vite.config.ts
├── tsconfig.json
├── eslint.config.js                            # flat config (ESLint 10)
└── .prettierrc.json
```

## Architectural note

The `src/Indexer/` triad (loader → mapper → reindexer) and the future
`src/Querier/` directory mirror Daniel-KM's
[AdvancedSearch module](https://github.com/Daniel-KM/Omeka-S-module-AdvancedSearch),
the dominant Omeka search-module convention. We're single-backend
(Typesense), so the EngineAdapter abstraction is implicit — but the
naming stays consistent so editors who know AdvancedSearch can navigate
this codebase without surprise.
