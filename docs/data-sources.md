# Data source for the IwacSearch indexer

## Decision

**Read directly from the Omeka S MySQL database (Doctrine DBAL). One source
of truth.**

The indexer was originally hybrid — bulk content from the Hugging Face dataset,
`is_public` + live updates from Omeka. It now reads everything from Omeka's
database, including article/publication/document full text: Typesense
`ocr_text` is populated from Omeka `bibo:content`, not from the Hugging Face
`OCR` column. The Hugging Face dataset
([fmadore/islam-west-africa-collection](https://huggingface.co/datasets/fmadore/islam-west-africa-collection))
still exists as a published research artifact; it is simply no longer the
search index's source.

## Why the switch

The hybrid design rested on the premise that the enriched fields the search
index needs (OCR, AI sentiment, AI summary, resolved entities) only existed in
HF. That turned out to be ~90% false — verified field-by-field against the
live Omeka API (the Phase 0 parity spike):

| Search field                                           | In Omeka?           | Source                                                    |
| ------------------------------------------------------ | ------------------- | --------------------------------------------------------- |
| title / dates / language / type / publisher            | ✅                  | `dcterms:*`                                               |
| OCR full text (`ocr_text`)                             | ✅                  | `bibo:content`                                            |
| Display body (`abstract`)                              | ✅                  | AI summary → description → publication ToC excerpt        |
| Publication ToC (`toc_txt`)                            | ✅                  | `dcterms:tableOfContents`                                 |
| AI sentiment ×6 models × (centralité / polarité / subjectivité) | ✅         | `iwac:{model}*` (see below)                               |
| entities (persons / places / orgs / events / subjects) | ✅                  | `dcterms:subject` + `dcterms:spatial` linked resources    |
| `is_public`                                            | ✅                  | `resource.is_public`                                      |
| **semantic embedding**                                 | ✅ (Typesense-side) | generated in-process from title + OCR + ToC               |
| `nb_words`                                             | ⚙️ recomputed       | word count of OCR                                         |
| **`lda_topic_label`**                                  | ❌ HF-only          | **dropped** — gensim LDA, not worth a parallel pipeline   |

Added in v3 (schema `iwac_v3` / `iwac_index_v2`):

| Search field                                             | Source                                                                        |
| -------------------------------------------------------- | ----------------------------------------------------------------------------- |
| `alt_title_txt` (content FTS + autocomplete)             | `dcterms:alternative` on the item                                             |
| `subjects_ss` (merged subject facet, references scope)   | `dcterms:subject` display values, all entity classes in one list              |
| `has_fulltext` (bool facet: full text publicly readable) | `bibo:content` present **and** `value.is_public = 1` (value-level visibility) |
| `is_part_of_ss` (entity index facet — org category)      | `dcterms:isPartOf` on the authority item (linked title or literal)            |

Added in v5 (schema `iwac_v5`):

| Search field                             | Source / behavior                                                                 |
| ---------------------------------------- | --------------------------------------------------------------------------------- |
| `toc_txt` (publication full-text field)  | all public `dcterms:tableOfContents` literals joined as one blob; stemmed/searchable |
| publication `abstract`                   | first 600 Unicode characters of `toc_txt` for the public result-card body         |
| non-press `abstract` fallback            | `dcterms:description` when `bibo:shortDescription` is absent                       |

Changed in v6 (schema `iwac_v6`):

| Search field                                     | Source / behavior                                                                |
| ------------------------------------------------ | -------------------------------------------------------------------------------- |
| `gpt_5_6_luna_*` (surfaced sentiment trio)       | `iwac:gpt56Luna*` — replaces the generation-1 `gemini_3_flash_preview_*` trio     |
| `mistral_small_2603_*`, `deepseek_v4_flash_0731_*` | `iwac:mistralSmall2603*` / `iwac:deepseekV4Flash0731*` — indexed, not surfaced  |

Added in v14 (schema `iwac_v14`, entity schema `iwac_index_v7`):

| Search field  | Source / behavior                                                                                         |
| ------------- | --------------------------------------------------------------------------------------------------------- |
| `openalex_id` | bare OpenAlex id (`W…` work, `A…` author) from the openalex.org URI on `dcterms:identifier`; content and entity collections, display-only |
| `orcid`       | bare ORCID iD from the orcid.org URI on `dcterms:identifier`; entity collection only, display-only         |

Added in v13 (schema `iwac_v13`):

| Search field       | Source / behavior                                                                                   |
| ------------------ | --------------------------------------------------------------------------------------------------- |
| `date_precision_s` | how much of `dcterms:date` was supplied (`year`, `month`, `day`); `date` stays the period's first day |

Added in v12 (schema `iwac_v12`):

| Search field          | Source / behavior                                                         |
| --------------------- | ------------------------------------------------------------------------- |
| `claude_haiku_5_5_*`  | `iwac:claudeHaiku55*` — the sixth annotator; indexed, not surfaced        |

Changed in entity schema `iwac_index_v6` (content stays `iwac_v12`): the entity
collection links the global `iwac_synonyms` set as the content collection
does, so a transliteration variant finds an authority catalogued under another
spelling. No field changes.

Added in v11 (schema `iwac_v11`, entity schema `iwac_index_v5`):

| Search field  | Source / behavior                                                                                         |
| ------------- | --------------------------------------------------------------------------------------------------------- |
| `wikidata_id` | the bare QID of the first wikidata.org entity URI on `dcterms:identifier` (`ExternalIds::wikidataQid`), on content documents and entity documents alike; display-only, linked out from the card with the Wikidata mark |
| `editor_ss` (changed) | now faceted (was display-only): a chapter's book editors and an edited volume's editors are facet toggles on the card |
| `doi` (changed) | now always the bare `10.…` DOI: the doi.org address of a `bibo:doi` URI value first, else a typed DOI (`ExternalIds::doi`); a value that is not a DOI is dropped, and an address whose escapes do not decode to UTF-8 (`caf%E9`) keeps them |

Added in v10 (schema `iwac_v10`):

| Search field  | Source / behavior                                                                                         |
| ------------- | --------------------------------------------------------------------------------------------------------- |
| `abstract_ai` | true when `abstract` came from `bibo:shortDescription`, or from `dcterms:tableOfContents` on template 21 (`IwacInstance::AI_TABLE_OF_CONTENTS_TEMPLATES`); display-only, drives the card's EU "AI generated" mark |

Added in v9 (schema `iwac_v9`):

| Search field                                     | Source / behavior                                                            |
| ------------------------------------------------ | ---------------------------------------------------------------------------- |
| `gemma_4_31b_it_*` (sentiment trio, not surfaced) | `iwac:gemma431bIt*` — Gemma 4 31B, annotating since 2026-08-14             |
| `qwen3_8_27b_*` (sentiment trio, not surfaced)    | `iwac:qwen3827b*` — Qwen3.8 27B, 12,098 articles since 2026-08-25          |

Added in v7 (schema `iwac_v7`) — the audiovisual contract, see
[Audiovisual](#audiovisual--one-class-two-populations):

| Search field                    | Source / behavior                                                                     |
| ------------------------------- | ------------------------------------------------------------------------------------- |
| `channel_ss` (facet + searchable) | `dcterms:publisher` on class 38 — was landing in `newspaper_ss`                       |
| `media_kind_s`                  | `dcterms:type` normalised: "Enregistrement vidéo" → `video`, audio/sonore → `audio`     |
| `media_platform_s`              | `dcterms:medium` normalised: `dvd` · `cd` · `web`, refined to `youtube` by `source_url` |
| `duration_seconds`              | ISO-8601 `dcterms:extent` in seconds ("PT5M32S" → 332); sortable, not a facet          |
| `rights_s`                      | `dcterms:rights` label ("In Copyright")                                                |
| audiovisual `source_url`        | `fabio:hasURL` — the canonical watch URL (was read by articles/references only)         |
| audiovisual `ocr_text`          | `bibo:content` — transcripts, which the subset never even read before                   |

So HF bought exactly one facet (`lda_topic_label`) at the cost of a monthly
refresh lag, a two-source reconciliation (HF content + Omeka ACL overlay), and
an external dependency at index time. Reading MySQL directly:

- **Freshness.** A reindex reflects live Omeka, and incremental single-item
  updates become possible (M4).
- **One source of truth.** `is_public`, metadata, sentiment all come from one
  place. No HF↔Omeka reconciliation, no ACL overlay.
- **Self-contained.** No HF Datasets Server API at index time.
- **Same architecture as the sibling DRE-Search module** — the DBAL keyset
  paging, value-loading, and reverse-count primitives are lifted from it.

Semantic/hybrid search stays Typesense-native: the `embedding` field is
generated from the Omeka-derived `title_txt` + `ocr_text` + `toc_txt` fields at
index time.

## Embedding model

Unchanged, and never depended on HF. Typesense's bundled
`ts/multilingual-e5-small` (384d, in-process ONNX) embeds documents at index
time and queries at search time — no external API call, no latency, no cost.
(The HF dataset ships a 768d `gemini-embedding-2-preview` vector, but the
search index never used it: using it would mean calling Gemini at query time
to embed the user's query.)

## How fields are read from MySQL

`OmekaSourceReader` (the only class that touches SQL) streams items by resource
class with keyset pagination, batch-loading each page's property values, item
sets, and media thumbnail in one query each.

A record's title — its own, and that of every authority it links to — is its
public `dcterms:title`: the first French one, else the first untagged one, else
the first in any language (lowest value id first; `OmekaSourceReader::preferredTitles`).

Four more reading rules hold for every subset:

- **Visibility**: public items only (`resource.is_public`), content and authorities
  alike; making an item private deletes its document. A public item with private
  values is indexed: those values are left out, except a private `bibo:content`,
  which stays searchable with `has_fulltext: false`.
- **Thumbnail**: the item's primary media, as its page shows, when that media is
  public and has a thumbnail; else its first public media that has one.
- **`item_set_ids`**: public item sets only. A private set still counts for the
  derivations that read it as a cataloguing signal (the country of a per-country
  set, the Notices split), but its ID is never indexed.
- **`source_url`** (`fabio:hasURL`): the first `http(s)` URI value, else the
  first `http(s)` literal (`PropertyValues::firstWebUrl`), never a link's label.
  A value that is no web address is dropped.
A monolingual record keeps the title it always had; a bilingual authority keeps
its French name however its values are re-saved, which the French facet label
tables depend on.

### Entities — resolved by class, not string

Content links entities through `dcterms:subject` and `dcterms:spatial` as
_value_resource_ links. `EntityAuthority` (built once from the entity classes
94/9/96/54/244) buckets each linked target by the TARGET's resource class:

| Class                                  | Type               | Content facet      |
| -------------------------------------- | ------------------ | ------------------ |
| 94 `foaf:Person`                       | Personnes          | `persons_ss`       |
| 96 `foaf:Organization`                 | Organisations      | `organisations_ss` |
| 9 `dcterms:Location`                   | Lieux              | `places_ss`        |
| 54 `bibo:Event`                        | Événements         | `events_ss`        |
| 244 `fabio:AuthorityFile` (item set 1) | Sujets             | `topics_ss`        |
| 244 (item set 267)                     | Notices d'autorité | — (browsable only) |

This is strictly more accurate than the old HF path, which matched entity
_titles_ as strings and silently dropped anything it couldn't resolve.
`entity_aliases_txt` (FTS-only recall: `RCI` → _Radio Côte d'Ivoire_) is the
target's `dcterms:alternative`; `entity_ids` are the linked `o:id`s.

### Country — derived, not stored

`country_ss` is not an Omeka property. `CountryResolver` derives it:

- **articles / publications** — from the newspaper/publisher name
  (`dcterms:publisher`, a literal) via `data/newspaper-countries.json` (ported
  from the HF `country_mapper`).
- **references / documents** — from membership in a per-country item set
  (Références / Documents divers).
- **audiovisual** — the publisher first, then a per-country YouTube set,
  then a place heading naming a country (`dcterms:spatial` against
  `IwacInstance::COUNTRY_PLACE_NAMES`). The YouTube records carry a channel
  and sit in their country's YouTube set (`2194` Bénin, `108260` Burkina
  Faso, `110812` Togo — listed in `COUNTRY_ITEM_SETS` beside the other set
  families). The deposited recordings have neither: they carry a producer
  ("Daarul Hadeethis Salafiyyah" for 44 of the 47) rather than a newspaper and
  sit in topical sets ("Enregistrements audio", "Collection de sermons
  islamiques sur vidéo"), so the place heading is their signal — 45 of 47 name
  "Nigéria".
  The publisher path still runs FIRST and wins when it resolves, which is how
  a Burkinabè broadcaster already in `newspaper-countries.json` (Radio Oméga,
  Burkina Info) beats a set or place heading pointing elsewhere.

The place path is **audiovisual-only** on purpose. Press items routinely
mention neighbouring countries in `dcterms:spatial`, and reading country from
there would file a Burkinabè article under Nigeria; the newspaper remains
their single country signal.

Watch the spelling: the place authority is `Nigéria` but the facet value —
and so the preset locked filter — is `Nigeria`. `COUNTRY_PLACE_NAMES` does
that translation on the way in. Emitting the accented form would index the
recordings under a country nothing filters on, which is precisely how
`/browse/nigeria` came to be empty: audiovisual resolved to no country at
all, and country presets exclude references, which were the only other
Nigerian material.

### Audiovisual — one class, two populations

`bibo:AudioVisualDocument` (class 38) stopped being one kind of thing in
August 2026. It now holds **47 deposited recordings** (resource template 19 —
DVDs and CDs given to the project, mostly Nigerian, with a real media file and
sometimes a transcript) and **1,099 videos ingested from public YouTube
channels** (template 23 — RTB, CERFI, L'Autregard, Burkina Info, all Burkinabè
so far), and the second number is still growing. `AudiovisualMapper` maps on
CLASS, so the new population arrived by itself; what it needed was fidelity.

| | Template 19 — deposited | Template 23 — YouTube |
| --- | --- | --- |
| `dcterms:publisher` | the depositing organisation | the channel |
| `dcterms:medium`    | `DVD` / `CD`                | `Vidéo sur le web` |
| `fabio:hasURL`      | usually absent              | always the watch URL |
| media file          | a real video                | **none** — thumbnail derivatives only |

Three consequences the mapper encodes:

- **The publisher is not a newspaper.** It lands in `channel_ss`, and the card
  renders it with its own label + icon. `newspaper_ss` stays empty on class 38,
  so the "Journal / Newspaper" facet keeps meaning what it says. The COUNTRY
  derivation is unchanged — it still reads the same publisher names.
- **The controlled headings are normalised, not indexed verbatim.**
  `media_kind_s` / `media_platform_s` are internal enums (`video`/`audio`,
  `youtube`/`web`/`dvd`/`cd`), so a filter URL survives a cataloguer retitling
  an authority item, and the English site doesn't show French filter values.
  An unrecognised heading yields no value at all — a new carrier shows up as a
  gap in the facet counts, never as a guess.
- **A YouTube item gets no IIIF manifest.** Omeka's `youtube` ingester stores
  no original file, so the item's manifest resolves 200 with **zero canvases**.
  `buildBase` emits a manifest for anything thumbnailed (right for scans), so
  `AudiovisualMapper` withdraws it for the `youtube` / `web` platforms. The
  thumbnail stays — the poster frame is real.

The canonical watch URL is `source_url`, offered on the card as a clearly
labelled secondary action. The title link stays on the IWAC item: the archive
record is the provenance, and a third-party URL never replaces it.

### Sentiment — categorical labels resolved to scores

Centralité and polarité are categorical labels (linked or literal). Subjectivité
is a linked-resource category for **every** model, resolved to a 1–5 score:
`Très objectif`→1 … `Très subjectif`→5. Each reading is read on its own, so a
model that answered one and not another contributes what it has.

#### Which six models, and why the field names say so

The index carries the same six annotators IwacVisualizations shows — its
`config/sentiment-models.json` is the registry of which families exist, and
`npm run check:sentiment` (weekly in `sentiment-models.yml`) fails when
`AbstractMapper::SENTIMENT_MODELS` and that registry's `active[]` list
disagree. Schema v6 brought in the three **generation-2** annotators, v9 the
two that followed and v12 the sixth. Their Omeka properties name the model outright, so the term and the
index field are the same name in two spellings, and the field prefix is the
Hugging Face column prefix:

| Omeka term                              | Index field (v6)                     |
| --------------------------------------- | ------------------------------------ |
| `iwac:gpt56LunaPolarite`                | `gpt_5_6_luna_polarite_ss`           |
| `iwac:gpt56LunaCentralite`              | `gpt_5_6_luna_centralite_ss`         |
| `iwac:gpt56LunaSubjectiviteScore`       | `gpt_5_6_luna_subjectivite`          |
| `iwac:mistralSmall2603*`                | `mistral_small_2603_*`               |
| `iwac:deepseekV4Flash0731*`             | `deepseek_v4_flash_0731_*`           |
| `iwac:gemma431bIt*` (v9)                | `gemma_4_31b_it_*`                   |
| `iwac:qwen3827b*` (v9)                  | `qwen3_8_27b_*`                      |
| `iwac:claudeHaiku55*` (v12)             | `claude_haiku_5_5_*`                 |

Until v9 the index carried three of the five, so a reader could see five
models' readings on an item page and filter on three. Adding a model is now one
row in `AbstractMapper::SENTIMENT_MODELS` (the terms the reader loads are
derived from it), three schema fields plus the bump, and the client's
`SENTIMENT_FIELDS` / `NUMERIC_FACET_FIELDS` / labels. `check-schema-drift.js`
fails until all of them agree, in both directions.

Qwen has near neighbours too: `iwac:qwen35A3b*` and `iwac:qwen35A10b*` are
other runs IwacVisualizations hides. Terms are matched exactly, so they never
reach `qwen3_8_27b_*`. Qwen's coverage is deliberately short: 12,098 of 12,251
eligible articles. The 153 it never annotated were retired after four attempts,
and they are not random — 145 failed on a null subjectivité beside a centralité,
concentrated on low-centrality material — so Qwen's facets count fewer articles
than those of a model that annotated the whole corpus, and that is correct.

Watch the DeepSeek prefix: `iwac:deepseekV4Flash*` (no date) is a **retired
preview run** that still holds ~11.5k annotations in Omeka. We read the `0731`
properties only; the two are different readings of the same corpus.

Generation 1 — `iwac:gemini*` / `iwac:chatgpt*` / `iwac:mistral*`, indexed
through v5 as `gemini_3_flash_preview_*` / `gpt_5_mini_*` /
`ministral_14b_2512_*` — is no longer indexed. Those properties named a **vendor
slot** and carried no `iwac:*Model` annotation, so nothing in the source recorded
which model ran; the model names came from the pipeline's git history
(January–February 2026: `gemini-3-flash-preview`, `gpt-5-mini`,
`ministral-14b-2512`). The values remain in Omeka and in the HF dataset.

`AbstractMapper::SENTIMENT_MODELS` is the one place the term→field map lives.
**A re-annotation with different models means new field names and a schema bump
— never repoint an existing prefix at a new model**, which would silently change
what an already-published facet URL means.

That rule is also why v6 **emptied** both rename maps
(`FacetCatalog::LEGACY_FIELD_ALIASES` for saved page-block configs,
`LEGACY_FILTER_FIELDS` in `src/svelte/lib/urlState.ts` for share links) instead
of pointing the generation-1 names at a generation-2 model: a bookmarked link
would have come back filtered on a different model's judgement under the name it
was shared with. Retired sentiment facets are dropped; an admin re-picks them on
the block, and a stale link runs unfiltered. The maps stay in place, empty, for
the next rename — `scripts/check-schema-drift.js` keeps the two in sync.

Only the `gpt_5_6_luna_*` trio is offered in the facet UI. GPT-5.6 Luna holds
that slot because it is the only one complete on all three properties (12,305
articles; DeepSeek 0731 is ~489 subjectivity values short). The other five
models are indexed and facetable, but comparing models is a dataset job, not a
search-sidebar one — and on centralité the Mistral family is a documented
systematic outlier (`mistral-small-2603` runs κ 0.244–0.270 pairwise against
0.511–0.725 for non-Mistral pairs), so an "N of 6 models agree" reading of the
sidebar would be misleading. `*_subjectivite` is the weakest of the three
measures generally — inter-model κ as low as 0.093 in the v2 pilot — so treat it
as weak evidence.

## Subset → resource class

| Subset            | Classes                              | `type_s`                |   Body   | Mapper                     |
| ----------------- | ------------------------------------ | ----------------------- | :------: | -------------------------- |
| articles          | 36                                   | `article`               |   OCR    | `Mapper\ArticleMapper`     |
| publications      | 60                                   | `publication`           | OCR + ToC | `Mapper\PublicationMapper` |
| documents         | 49                                   | `document`              |   OCR    | `Mapper\DocumentMapper`    |
| audiovisual       | 38                                   | `audiovisual`           | transcript ‖ description | `Mapper\AudiovisualMapper` |
| photographs       | 58 (≙ resource template 15)          | `photograph`            | description | `Mapper\PhotographMapper`  |
| references        | 35, 43, 88, 40, 82, 178, 77, 52, 305 | `reference`             | abstract | `Mapper\ReferenceMapper`   |
| entity collection | 94, 9, 96, 54, 244                   | (separate `iwac_index`) |    —     | `Mapper\IndexEntityMapper` |

The entity collection (`iwac_index`) carries occurrence metrics — `frequency`,
`authored_count`, `first_year` / `last_year`, `country_ss` — accumulated by
`EntityOccurrences` during the content pass (a reverse scan of the public
content that references each entity), so it needs no second database pass.

**What counts as an occurrence.** `frequency` counts every ROLE an entity can
play in a document: subject and spatial headings, authorship
(`dcterms:creator`; `bibo:authorList` + `bibo:editorList` on references), and
the publisher on references + audiovisual. One item counts once however many
roles it plays there, so it is a document count. This mirrors
`FREQUENCY_SOURCE_FIELDS` in IWAC-Hugging-Face's `index/upload_index_hf.py`,
which defines the published `index` subset and what the IWAC MCP serves — the
two figures are meant to agree, and a divergence is a bug in this repo.

It was one, from v2.0.0 to v3.17.0: the HF→MySQL migration narrowed the count
to subject + spatial while the code kept claiming HF parity. ~3,045 authority
records — every newspaper and YouTube channel among them — rendered "0
mentions" on the search page, in one case directly above the four articles the
person had signed. `dcterms:contributor` is the one link deliberately left
out: on this archive it holds the curator, not an author.

`authored_count` is a **breakdown** of `frequency`, not an addition to it —
the signed subset, so a card can distinguish being written about from having
written. Publishers are excluded from it.

Adding a content subset = drop a `MyMapper extends AbstractMapper` declaring
its `classIds()` + `readTerms()`, and register it in
`MapperRegistry::default()` (`src/Indexer/Mapper/MapperRegistry.php`) — the
ONE registration point both the bulk pipeline (`ReindexOrchestrator`) and
the incremental pipeline (`IncrementalIndexer::create()`) construct from.
Never register mappers in the entry points (`cli/reindex.php`,
`Job\BulkReindex`) — they are thin wrappers. The reindexer iterates
`MapperRegistry::subsets()`, so the orchestrator needs no edit either.

## Connection

- **CLI** (`cli/reindex.php`) — builds the DBAL connection from Omeka's
  `config/database.ini` (it runs outside the HTTP bootstrap).
- **Job** (`Job\BulkReindex`, the admin Reindex button) — pulls
  `Omeka\Connection` from the service container.
