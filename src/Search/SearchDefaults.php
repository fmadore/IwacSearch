<?php

declare(strict_types=1);

namespace IwacSearch\Search;

/**
 * Per-collection search parameters, in one place so the client
 * (typesense.ts), the SSR renderer, and every bootstrap builder agree.
 *
 * Two collections, two field sets:
 *   - CONTENT_* — the article/document/publication/audiovisual/reference
 *     collection (data/schema.yaml). Full FTS + semantic embedding.
 *   - ENTITY_*  — the index/authority collection (data/schema-index.yaml).
 *     No OCR, no abstract, no embedding — query/highlight only the fields
 *     that exist there, or Typesense 404s on the missing field names.
 */
final class SearchDefaults
{
    /**
     * Content keyword fields, ordered title-ish → body → metadata. Beyond
     * recall, every keyword field here doubles as MATCH ATTRIBUTION: the
     * client reads the per-field highlights to tell the user WHY a hit
     * matched ("found in subject / author / alternative title / spatial").
     * subjects_ss + places_ss make tag-only matches (no OCR mention) findable;
     * creator_ss / publisher_s / book_title_s power the references surface
     * (search by author, journal, book title, publisher); channel_ss does the
     * same for audiovisual, where the channel name ("RTB", "CERFI") is how
     * people look for a broadcaster's videos and is the only metadata a
     * transcript-less video has beyond its title and description (which lands
     * in `abstract`, already listed above it). `embedding` last — hybrid
     * semantic recall, ignored for highlights.
     */
    public const CONTENT_QUERY_BY        = 'title_txt,alt_title_txt,ocr_text,toc_txt,abstract,'
        . 'creator_ss,subjects_ss,places_ss,publisher_s,book_title_s,channel_ss,'
        . 'entity_aliases_txt,embedding';
    public const CONTENT_HIGHLIGHT_FIELDS = 'title_txt,alt_title_txt,ocr_text,toc_txt,abstract,'
        . 'creator_ss,subjects_ss,places_ss,publisher_s,book_title_s,channel_ss,'
        . 'entity_aliases_txt';

    public const ENTITY_QUERY_BY         = 'title_txt,entity_aliases_txt';
    public const ENTITY_HIGHLIGHT_FIELDS = 'title_txt';

    /**
     * The most results one page may hold, on every server-side surface: the
     * block form's input, the saved setting's clamp (BlockSettings) and the
     * SSR snapshot's `per_page` (InitialResponseRenderer). Three copies of
     * `50` could drift apart, and a form that accepts a size the renderer
     * then clamps shows the reader a first page that doesn't match the
     * setting. The client's `?per=` allowlist (urlState.ts PAGE_SIZES) tops
     * out at the same figure.
     */
    public const MAX_RESULTS_PER_PAGE = 50;

    /**
     * Above-the-fold facet stack for the full content corpus, ordered
     * coarse → fine: type, then geography, publisher, the entity
     * authorities, then the grouped sentiment trio.
     *
     * ONE list, three consumers: the standalone /search shell, the
     * federated page's Content tab (both via
     * SearchController::contentBootstrap) and the page-block form's default
     * for new custom blocks (IwacSearchBlock::form) — the block default had
     * silently drifted from the controller copy before it was shared.
     *
     * NOTE: PresetCatalog's per-scope stacks (CONTENT_ALL_FACETS etc.)
     * differ deliberately — presets are curated scopes, not the corpus-wide
     * default (e.g. the 'all' preset leads with Country and adds Language).
     *
     * @var list<string>
     */
    public const CONTENT_PROMINENT_FACETS = [
        'type_s',                // article | publication | document | audiovisual
        'has_fulltext',          // full text publicly readable (primary sources only)
        'country_ss',            // country
        'newspaper_ss',          // newspaper (press subsets)
        'channel_ss',            // channel / producer (audiovisual)
        'places_ss',             // locations
        'persons_ss',            // persons
        'organisations_ss',      // organisations
        'topics_ss',             // subjects
        // Sentiment trio — grouped under one collapsible section in the
        // client. Named for the annotating model (gpt-5.6-luna); the two
        // other annotators are indexed but not surfaced. See data/schema.yaml.
        'gpt_5_6_luna_polarite_ss',    // polarity
        'gpt_5_6_luna_centralite_ss',  // centrality (of Islam/Muslims)
        'gpt_5_6_luna_subjectivite',   // subjectivity (1–5)
    ];
}
