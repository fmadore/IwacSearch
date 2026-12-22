# Search behaviour

How queries are interpreted and results ordered — the reference for the
index-time and query-time decisions behind the public surfaces.

## Default facets

Standalone `/search` and freshly-dropped page blocks ship with this
facet set, ordered coarse → fine:

| Field                                  | What it filters                                                          |
| -------------------------------------- | ------------------------------------------------------------------------ |
| `type_s`                               | Article / Publication / Document / Audiovisual / Photograph / Reference  |
| `has_fulltext`                         | Full text (bibo:content) exists AND is publicly readable                 |
| `country_ss`                           | Country (Bénin, Burkina Faso, Côte d'Ivoire, Niger, Togo, Nigeria)       |
| `newspaper_ss`                         | Newspaper / magazine title (press subsets)                               |
| `channel_ss`                           | Channel / producer (audiovisual — a broadcaster or a YouTube channel)    |
| `places_ss`                            | Mentioned locations                                                      |
| `persons_ss`                           | Mentioned persons                                                        |
| `organisations_ss`                     | Mentioned organisations                                                  |
| `topics_ss`                            | Subjects (controlled vocabulary — `fabio:AuthorityFile` authority items) |
| `gpt_5_6_luna_polarite_ss`             | Sentiment polarity                                                       |
| `gpt_5_6_luna_centralite_ss`           | Centrality of Islam/Muslims                                              |
| `gpt_5_6_luna_subjectivite`            | Subjectivity, 1–5                                                        |

The canonical list is `SearchDefaults::CONTENT_PROMINENT_FACETS` — the
standalone route, the federated Content tab, and the page-block default
all read it, so they cannot drift.

Plus a dedicated `pub_year` two-handle range slider — kept separate from the
categorical list because numeric range semantics don't fit the checkbox UI.
Its bounds are the surface's data span: the first request that carries the
histogram also carries a counts-only sub-search over the locked scope alone,
whose `pub_year` facet stats give the first and last year (1912–2026 over the
whole corpus in October 2026, 1961–2026 on the primary sources). Until that
arrives the slider spans 1960 to the current year, widened to cover every
histogram bar and the requested range. A `date.from` / `date.to` outside the
span is clamped onto it with `replaceState` once the span is known
(`src/svelte/lib/yearBounds.ts`).

Values within one facet combine with OR, facets with AND: Togo and Bénin
together, then only their Sidwaya articles. For a second country to be there
to tick, each facet that has a selection is counted once more without that
selection, as an extra counts-only sub-search of the same request (up to six;
`openFacet()` in `src/svelte/lib/typesense.ts`). A number beside an unticked
value is therefore how many documents carry it under every other filter, not
how many of the current results do. The value search inside a facet follows the same rule. A
facet with no value in the current results and nothing selected is not shown.

Block admins can override the visible facets per-instance via the page
block form. The full catalog of facetable fields lives in
`FacetCatalog::FACETABLE_FIELDS` (`src/Browse/FacetCatalog.php`) —
`scripts/check-schema-drift.js` fails CI if it disagrees with the schema
YAMLs or the client's facet labels, so the count there is always current.

## URL state

Standalone `/search` syncs every observable to the URL so any search
view is shareable / bookmarkable / back-button-able:

```
/search?q=ramadan
       &page=2
       &sort=date:desc
       &f.country_ss=Burkina+Faso
       &f.country_ss=Niger
       &f.newspaper_ss=Sidwaya
       &date.from=1990
       &date.to=2010
```

Defaults are omitted (clean URL on a fresh `/search`). Pagination uses
`replaceState` to avoid history spam, and so does a typing burst after its
first commit (one history entry per search, not one per pause — see
`createTypingBurst`); everything else uses `pushState`.

A URL can only ask for what the surface's own collection has: an unknown
facet or sort (one retired since the link was made, or the other
collection's) is dropped, because Typesense answers it with an error for the
whole search. A page past the last one opens the last one, corrected with
`replaceState`.

Full-mode page blocks sync too, with every key namespaced by the block id
(`?b42.q=…&b42.f.country_ss=…`), so several blocks on one page — and the
host page's own `?page=` — never clobber each other. Compact and
results-only blocks, and the federated page's inner tabs (the page owns
`?q` and `?tab`), keep their state in memory.

### The retired query form

Before 3.0.0 the surface filtered with `facet[dcterms_type_ss][9]=Article de
presse` and sorted with `sort_by` / `sort_order`. Those parameters mean nothing
to the client, so such a URL used to render the bare shell and answer **200** —
which to a crawler is a distinct page per permutation. Google indexed roughly
1,300 of them, and they are still the bulk of the site's Search Console
structured-data report.

`RetiredQuery` now recognises `facet`, `sort_by`, `sort_order` and
`resource_property` and answers **301** to `/search` on the same language site,
collapsing the whole crawl space onto one URL. `page` is *not* part of that
test — both surfaces use it. The old facet values are French `dcterms:type`
labels and the current field holds slugs (`type_s: article`), so there is no
faithful translation and the filters are dropped rather than guessed at; a `q=`
is carried across, being the one thing the visitor actually typed.

## Semantic search

Every search **lists keyword matches**, and its count, histogram, facet
counts and export describe those matches. Semantic search is offered on
top, never asserted: the `embedding` field in `query_by` powers a hybrid
search (Typesense fuses keyword and vector scores, so `laïcité au
Burkina` also finds documents about secularism in Burkina Faso), but a
hybrid search returns every keyword match **plus** the vector leg's
nearest neighbours, which match no query word, as a fixed top-k. The client
names that k (100, `SEMANTIC_NEIGHBOURS` in `lib/queryPolicy.ts`): Typesense's
own default grows with the page and the page size, so the same search counted
626 documents on its first pages, 695 further on and 737 in an export. Listed
as results, they inflated the count (`koudouss` on the Benin block: 108
"results" for 11 matches) and, under a date sort, filled the first page.
Rank fusion does not even keep them after the matches: a neighbour's
vector score alone (0.3 at vector rank 1) can outrank a keyword match
ranked third or lower.

So a relevance-ranked text query lists the keyword matches and counts
the hybrid set beside them in the same multi_search (`per_page: 0`).
The difference is offered after the list — "Show 97 semantically related
items" — and under the empty state when nothing matched. Opting in
re-runs the search hybrid, under a banner naming the matches it
contains, with a way back; the opt-in is keyed to the query. Date and
author orders, browse, quoted and `-excluded` queries never offer it.
`offersSemantic()` / `blendsSemantic()` in `lib/queryBuilders.ts` are the
rule, shared by the main search, histogram, facet-value search and
export; `semanticView()` in `lib/semanticFallback.ts` is the state App
and the federated "All" tab render from. The tab badges are keyword
counts, the number each tab lists.

A distance cutoff would not separate them: with `multilingual-e5-small`,
real matches and unrelated neighbours sat at the same vector distance
(0.19–0.22) on that query.

The embedding model is `ts/multilingual-e5-small` (384d, in-process
ONNX) — no external API calls at query time.

## Accent-insensitive search (v3)

The searchable text fields carry **no `locale: fr`**. With `locale: fr`
Typesense preserves diacritics (ICU tokenization) and an unaccented query
only matches through typo tolerance — measured on the live v2 index,
`Cote d'Ivoire` found 2 documents where `Côte d'Ivoire` found 397, and
there is no folding option for non-`en` locales
([typesense#2093](https://github.com/typesense/typesense/issues/2093),
[typesense#2354](https://github.com/typesense/typesense/issues/2354)).
The default pipeline folds European diacritics at both index and query
time, so `cote` = `Côte` and `evenement` = `événement` — while highlights
still display the original accented text. The `fr_default` stopword set is
uploaded with `locale: en` for the same reason (its tokens must fold the
same way). This is an index-time change, hence the `iwac_v2` → `iwac_v3`
collection bump.

## Stemming

The prose fields (`title_txt`, `alt_title_txt`, `ocr_text`, `abstract`)
carry `stem: true`, folding word-forms of the same root: a query for
`musulman` also matches `musulmans` / `musulmane`, `islamique` matches
`islamiques`, and so on. (Since v3 the stemmer is the default Snowball
English one — locale-free fields are the price of accent folding — which
still handles these plural/feminine endings; accent folding itself now
unifies the `événement`/`évènement`-style variants the French stemmer
never covered.) Stemming is applied to the keyword inverted index only —
the embedding model still receives the raw field text, so semantic recall
is unaffected. `entity_aliases_txt` is deliberately **not** stemmed (it
holds proper nouns and acronyms a stemmer would mangle).

## Result diversification (Typesense 30.2 MMR)

The standalone `/search` diversifies results on a text query using
Maximum Marginal Relevance: near-duplicate syndicated articles (the same
wire story reprinted across outlets and dates) get pushed apart so one
story can't fill the first page. It's driven by the `iwac_diversity`
global curation set — a tag-only rule whose `vector_distance` similarity
metric runs over the same `embedding` field semantic search uses —
created idempotently during the bulk reindex (`CurationSync`) and linked
to the collection via `curation_sets` in `schema.yaml`. The client
activates it per-search with `curation_tags: diversify` + a
`diversity_lambda` of 0.7 (mostly relevance, gentle dedup), and only when
a query is present — browse mode (`q=*`) stays in strict date order.
Curated `/browse/{slug}` pages and page blocks omit the tag, so they keep
raw relevance order.

## Search scopes (page-block presets)

A page block's **Scope** dropdown picks a ready-made scope from
`src/Search/PresetCatalog.php` — the whole corpus, one country, the
audiovisual or references subset, or the entity index — or **Custom…** for a raw
content-collection `filter_by`. Each preset drives the collection, the
locked filter, the facet set, and the default sort. Compose discovery
pages by dropping a block onto any Omeka page alongside your own
text/HTML blocks.

A scope's locked filter is **cosmetic client-side scoping**, not a
privacy boundary: it is applied to every query the block issues but is
NOT baked into the scoped key, so a tampering client can drop it. Privacy
is enforced solely by the scoped key's own `is_public:=true` +
`ocr_text`/`toc_txt` exclusion (see `TypesenseSearchKeyProvider`). Never
use a scope to hide non-public material.

| Scope        | Collection           | Locked filter                                   |
| ------------ | -------------------- | ----------------------------------------------- |
| All content  | `iwac_current`       | — (`is_public:=true` only)                      |
| Bénin … Togo | `iwac_current`       | ``country_ss:=`Bénin` && type_s:!=reference`` … |
| Audiovisual  | `iwac_current`       | `type_s:=audiovisual`                           |
| References   | `iwac_current`       | `type_s:=reference`                             |
| Entity index | `iwac_index_current` | — (entity cards, frequency)                     |

Country scopes exclude references since v3.2: a country page surfaces the
primary sources; the bibliography lives in its own References scope.

The Audiovisual scope (v3.12) leads with **Format / Plateforme** and
**Nature du média** — the coarsest cut through a class that now mixes 47
deposited DVD/CD recordings with ~1,100 YouTube videos — then the channel.
It carries no sentiment facets: the annotators run over press articles, so
on this scope those three would be empty on every result set.

### Narrowing by value (multi-select)

A scope is one choice, so it can only ever hold one country. Below the
Scope dropdown the block form carries a **checkbox picker per field** —
Type, Country, Newspaper, Channel, Media kind, Format/Platform, Language,
and the three GPT-5.6 Luna sentiment fields
(`src/Search/ScopeFilters.php`). Tick as many values as you like:

| Within one picker | Across pickers |
| ----------------- | -------------- |
| OR (`Bénin` or `Togo`) | AND (… `&&` only news articles) |

which compiles to `country_ss:=[`Bénin`,`Togo`] && type_s:=[`article`]` —
the same semantics the public facet panel already uses, so an
admin-locked scope and a visitor's own facet selection compose
predictably. The result is ANDed onto whatever the Scope already locks,
so **a multi-country block is the "All content" scope with several
countries ticked**, not a country scope (ticking Togo on the Bénin scope
gives you documents that are both, i.e. none). Visitors cannot remove
these values; an empty picker filters on nothing.

Options come from the live index for the open vocabularies (newspaper
titles, channels, languages, sentiment labels, read public-only so the
counts match what the block will show) and from the enums the code already
declares for the closed ones (types, the six countries, the media
kind/platform enums, the 1–5 subjectivity scale). An unreachable Typesense costs the open pickers their options and
the rest their counts — the form says so and still saves; it never fails
the page-edit screen. A saved value the index no longer offers is still
rendered, checked and flagged, so re-saving a block can't silently drop
part of its scope.

The **Locked filters** text field remains as the escape hatch for what
the pickers can't express — date ranges, exclusions (`type_s:!=reference`)
— and is Custom-scope only.

The earlier `iwac_browse_config` table + admin CRUD UI were retired. Old
`/browse/{slug}` links still work: `SearchController::browseAction`
302-redirects them to the equivalent `/search?f.…` (or, for the index,
`/search/everything?tab=entities`). The `upgrade()` hook drops the table.
