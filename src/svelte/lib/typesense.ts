import type {
  ActiveFilters,
  IwacBootstrap,
  IwacDoc,
  IwacFacetCount,
  IwacSearchResponse,
  ScopedKeyResponse,
  SuggestResult,
  YearBucket,
  YearRange,
  YearSpan,
} from './types';
import {
  CONTENT_HIGHLIGHT_FALLBACK,
  CONTENT_QUERY_BY_FALLBACK,
  offersSemantic,
  buildFilterBy,
  buildYearRangeFilter,
  combineFilters,
  isExactQuery,
  resolveSortBy,
  withoutField,
} from './queryBuilders';
import {
  AbortSlot,
  isAbortError,
  type MultiSearchEnvelope,
  type TypesensePerSearchError,
  perSearchError,
  validateSearchResult,
} from './transport';
import { queryPolicy } from './queryPolicy';
import { authenticatedSearch } from './authenticatedSearch';
import { getScopedKey } from './scopedKey';
import { runSuggest } from './suggestQuery';

/**
 * Hard cap on exported hits (Typesense pages at 250/request, so 4 pages).
 * Exports follow the CURRENT sort, so a truncated export keeps the most
 * relevant / newest results.
 */
export const EXPORT_MAX_HITS = 1000;

/**
 * Citation metadata only — no OCR, no embedding, no sentiment. Field
 * conventions follow the IWAC-SEO CitationMeta service: the container
 * (journal / newspaper / publisher) lives in publisher_s / newspaper_ss;
 * a chapter's containing book in book_title_s.
 */
const EXPORT_INCLUDE_FIELDS = [
  'id',
  'identifier',
  'title',
  'type_s',
  'reference_type_ss',
  'creator_ss',
  'editor_ss',
  'date',
  // How much of `date` is real, so a month or year is not exported as a day.
  'date_precision_s',
  'pub_year',
  'publisher_s',
  'book_title_s',
  'volume_s',
  'issue_s',
  'pages_s',
  'edition_s',
  'doi',
  'newspaper_ss',
  // Audiovisual provenance: the producing channel stands in for the
  // newspaper on those records, and the platform + running time are what
  // makes an exported video row intelligible.
  'channel_ss',
  'media_kind_s',
  'media_platform_s',
  'duration_seconds',
  'country_ss',
  'language_ss',
  'subjects_ss',
  'places_ss',
  'abstract',
  // So an exported AI summary keeps saying what it is (export.ts).
  'abstract_ai',
  'omeka_url',
  'source_url',
].join(',');

/** Cap on geo-tagged entities the map view fetches (Typesense pages at 250). */
export const MAP_MAX_HITS = 2000;

/**
 * Facet values requested per field on the main search — enough for "show
 * more" inside a facet group without paging the facet API. Exported so
 * FacetGroup can infer truncation ("are there more values server-side?")
 * from the same number instead of hardcoding its own copy.
 */
export const MAX_FACET_VALUES = 50;

/** Fields the map view needs per entity marker. */
const MAP_INCLUDE_FIELDS = [
  'id',
  'title',
  'entity_type_s',
  'frequency',
  'geo',
  // The record link is built from it when identifier URLs resolve (siteUrl.ts).
  'identifier',
  'omeka_url',
].join(',');

/**
 * Facets counted without their own selection, per search. The request may
 * already hold four searches (page, histogram, other count, span), and the
 * scoped key caps it at ten (MULTI_SEARCH_LIMIT).
 */
const MAX_OPEN_FACETS = 6;

/** `found` from one multi_search entry, or undefined for a per-search error. */
function readCount(
  result: IwacSearchResponse | TypesensePerSearchError | undefined,
): number | undefined {
  return result && 'found' in result && typeof result.found === 'number' ? result.found : undefined;
}

/**
 * Does this message mean the server has no `fr_default` stopword set?
 * Typesense phrases it the same way at the HTTP layer and inside a
 * per-search error, which is why one predicate covers both.
 */
function isStopwordError(message: string): boolean {
  return /stopword set/i.test(message);
}

/** `filters` without `field`'s own selection. */
function withoutOwnFilter(filters: ActiveFilters | undefined, field: string): ActiveFilters {
  return Object.fromEntries(Object.entries(filters ?? {}).filter(([name]) => name !== field));
}

/**
 * Put a facet's own-selection-free counts in place of the main search's.
 *
 * A value the reader selected keeps the main search's own count — the one
 * the list on screen shows — and stays listed even when it ranks below the
 * top values returned. (The two counts can differ by a few: Typesense widens
 * a search to near spellings when it finds little, so a query under a narrow
 * filter can match a little more than the same query without it.)
 */
function openFacet(
  response: IwacSearchResponse,
  field: string,
  selected: readonly string[],
  result: IwacSearchResponse | TypesensePerSearchError | undefined,
): void {
  if (!result || perSearchError(result)) return; // keep the narrowed counts
  const open = (result as IwacSearchResponse).facet_counts?.find((f) => f.field_name === field);
  if (!open) return;
  const values = [...new Set([...selected, ...open.counts.map((c) => c.value)])];
  response.facet_counts = response.facet_counts?.map((facet) =>
    facet.field_name === field
      ? {
          ...open,
          counts: values.map((value) => {
            const counted = selected.includes(value) ? facet : open;
            return counted.counts.find((c) => c.value === value) ?? { value, count: 0 };
          }),
        }
      : facet,
  );
}

/** What search() returns: the page of results, plus the histogram and span if asked. */
export interface SearchOutcome {
  response: IwacSearchResponse;
  /** Present only when `withYearDistribution` was requested. */
  years?: YearBucket[];
  yearsUnavailable?: boolean;
  /** Present only when `withYearSpan` was requested and the sub-search answered. */
  span?: YearSpan;
}

/** What yearDistribution() returns: the bars, plus the span if asked. */
export interface HistogramOutcome {
  years: YearBucket[];
  span?: YearSpan;
}

/**
 * The surface's year span out of a counts-only pub_year sub-search: Typesense
 * reports min/max over the WHOLE matched set in a numeric facet's stats, so
 * the sub-search needs only one facet value. Undefined (never an error) when
 * the sub-search failed or the scope holds no dated document — the slider
 * then keeps its fallback bounds.
 */
function readYearSpan(result: unknown): YearSpan | undefined {
  const typed = result as IwacSearchResponse | TypesensePerSearchError | undefined;
  if (!typed || perSearchError(typed)) return undefined;
  const stats = (typed as IwacSearchResponse).facet_counts?.find(
    (f) => f.field_name === 'pub_year',
  )?.stats;
  const min = stats?.min;
  const max = stats?.max;
  return typeof min === 'number' && typeof max === 'number' && min <= max
    ? { min: Math.trunc(min), max: Math.trunc(max) }
    : undefined;
}

/**
 * Pull the `pub_year` facet out of a counts-only sub-search into ascending
 * year buckets. Empty (not an error) when the sub-search is absent or the
 * facet came back empty — the slider still works without bars.
 */
function readYearBuckets(result: unknown): YearBucket[] {
  const error = perSearchError(result as IwacSearchResponse | TypesensePerSearchError | undefined);
  if (!result || error) throw new Error(error?.error ?? 'Histogram response missing');
  const counts = (result as IwacSearchResponse | undefined)?.facet_counts?.find(
    (f) => f.field_name === 'pub_year',
  );
  return (counts?.counts ?? [])
    .map((c) => ({ year: Number(c.value), count: c.count }))
    .filter((b) => Number.isFinite(b.year) && b.count > 0)
    .sort((a, b) => a.year - b.year);
}

interface SearchContext {
  key: ScopedKeyResponse;
  collection: string;
  filterBy: string;
  /** Empty query → Typesense's `*` wildcard. */
  isBrowse: boolean;
  q: string;
  /** Carries `embedding` only when {@link hybrid}. */
  queryBy: string;
  /** The surface's query_by with `embedding`: what the hybrid count probe runs. */
  hybridQueryBy: string;
  highlightFields: string;
  sortBy: string;
  exact: boolean;
  /** Related documents can be offered (see offersSemantic): the hybrid set is counted. */
  offers: boolean;
  /** The reader opted in, so the listed population includes the vector leg. */
  hybrid: boolean;
}

/**
 * Thin wrapper over the Typesense REST API for the public client.
 *
 * Why not the official typesense-js package: it bundles ~50 KB of
 * cluster-management code (admin keys, collection CRUD, alias swap)
 * the browser will never use. We make exactly two kinds of HTTP calls —
 * fetch scoped key, run multi_search — so a thin wrapper is the right
 * size. The pure query-building helpers live in queryBuilders.ts and the
 * fetch/validation plumbing in transport.ts; this class owns the scoped
 * key lifecycle and the per-surface request composition.
 */
export class TypesenseClient {
  /**
   * Per-channel abort slots: a new search/suggest/union call aborts its
   * still-in-flight predecessor, so a fast typist can't get
   * out-of-order responses (or pay for their bandwidth). Callers swallow
   * the resulting AbortError via transport.isAbortError().
   *
   * One slot per CALLER, not per method: the typeahead and the zero-result
   * "did you mean" both call suggest(), and on one shared slot each aborted
   * the other — a dead query's suggestions vanished whenever the reader
   * touched the box, and vice versa.
   */
  private readonly searchAbort = new AbortSlot();
  private readonly suggestAbort = { typeahead: new AbortSlot(), didYouMean: new AbortSlot() };
  private readonly unionAbort = new AbortSlot();

  /**
   * Last count of the population a search does NOT list (the hybrid set beside
   * a keyword list, the keyword matches beside an opted-in one), keyed by
   * everything it depends on. Counting the hybrid set embeds the query and
   * runs a nearest-neighbour search, so a page turn or a sort reuses it.
   */
  private otherCount: { key: string; value: number } | null = null;

  constructor(private readonly bootstrap: IwacBootstrap) {}

  /**
   * Run a search.
   *
   * Empty query issues a browse request (Typesense `q=*` wildcard), so
   * curated browse surfaces, page blocks with locked_filters, and the
   * standalone /search route all show results + facet counts immediately
   * on mount. The public scoped key still carries `filter_by:is_public:=true`,
   * so this never leaks private docs. `exclude_fields: ocr_text,toc_txt` is
   * also baked in at mint time, so browse responses stay lean.
   *
   * `activeFilters` are the in-memory selections from the facet panel,
   * one entry per facet field. They're combined with the block's
   * locked_filters using `&&`. Selections within a single field use OR
   * semantics — `country_ss:=[\`Burkina Faso\`,\`Niger\`]` matches docs
   * in either country. So that a second country can be ticked at all, each
   * facet with a selection is counted once more WITHOUT that selection
   * ({@link openFacet}): counted under it, a single-valued field lists only
   * the value already chosen.
   */
  async search(args: {
    q: string;
    page?: number;
    perPage?: number;
    sortBy?: string;
    /** The reader opted in to related documents (lib/semanticFallback.ts). */
    semantic?: boolean;
    activeFilters?: ActiveFilters;
    /** Numeric year range. Either bound may be omitted. */
    yearRange?: YearRange | null;
    /**
     * Names of facet fields to request counts for. We always request the
     * UNION of (prominent_facets ∪ currently selected) so a selection
     * on a non-prominent facet still shows its current values in the UI.
     */
    facetBy?: string[];
    /**
     * Also compute the year histogram, as a SECOND sub-search in the same
     * multi_search body — one POST instead of two.
     *
     * The caller opts in only when the histogram is actually stale, because
     * the bars depend on the query + categorical filters ONLY (never page,
     * sort, or the year range itself — the chart must show the full span so
     * dragging the slider just repaints which bars are highlighted). Passing
     * it on a mere page change would make Typesense recompute a facet nobody
     * is going to look at.
     */
    withYearDistribution?: boolean;
    /**
     * Also read the surface's year SPAN (see {@link YearSpan}), as one more
     * counts-only sub-search scoped by the locked filters alone. Asked until a
     * span has been received; it never changes for the life of a mount.
     */
    withYearSpan?: boolean;
  }): Promise<SearchOutcome> {
    // Take the signal BEFORE any await. It used to be taken at the POST, after
    // resolveContext (which can wait on a key mint): a newer search() that
    // began during that wait was aborted by the older one reaching its POST,
    // and the older, stale results rendered. Checked again after each await.
    const signal = this.searchAbort.next();
    const ctx = await this.resolveContext(args);
    signal.throwIfAborted();
    const { collection, q, filterBy, isBrowse } = ctx;

    let lastEnvelope: MultiSearchEnvelope | undefined;

    // The histogram sub-search needs the same filter MINUS the year range.
    // Built directly: a second resolveContext() only re-awaited the key.
    const filterByWithoutYears = args.withYearDistribution ? this.filterByOf(args, false) : '';

    const facets = args.facetBy ?? this.bootstrap.prominent_facets;
    const openFacets = facets
      .filter((field) => (args.activeFilters?.[field]?.length ?? 0) > 0)
      .slice(0, MAX_OPEN_FACETS);

    const otherKey = JSON.stringify([q, filterBy, ctx.hybrid]);
    const knownOther = this.otherCount?.key === otherKey ? this.otherCount.value : undefined;
    const countOther = ctx.offers && knownOther === undefined;

    // The body is built as a function so the stopword-recovery retry can
    // re-issue the request without the `stopwords` field.
    const buildBody = (includeStopwords: boolean) => ({
      searches: [
        {
          collection,
          // query_by is surface-specific (see queryBy above): content uses
          // title + ocr + abstract + aliases + embedding; the entity
          // collection uses only title + aliases. Typesense ignores
          // query_by when q=* so browse mode drops straight through. Exact
          // queries drop `embedding` (queryByEffective) for literal matching.
          // queryPolicy() also adds the stopwords (dropped by the recovery
          // retry, never on an exact query, so a quoted phrase keeps its
          // "en" and "de") and an exact query's strict-matching params: one
          // place, not a copy per request kind (lib/queryPolicy.ts).
          ...queryPolicy(q, ctx.queryBy, includeStopwords),
          filter_by: filterBy || undefined,
          sort_by: ctx.sortBy,
          page: args.page ?? 1,
          per_page: args.perPage ?? this.bootstrap.results_per_page,
          highlight_fields: ctx.highlightFields,
          highlight_full_fields: 'title_txt',
          snippet_threshold: 30,
          highlight_affix_num_tokens: 8,
          // No limit_hits: Typesense's default is no cap, so users can page
          // through every match (not just the first 250). per_page stays ≤ 50,
          // and Pagination windows the page bar, so deep result sets are fine.
          facet_by: facets.length > 0 ? facets.join(',') : undefined,
          max_facet_values: MAX_FACET_VALUES,
          // Result diversification (Typesense 30.2 MMR). Only on a real
          // query: browse mode (q=*) is date-sorted and must not be
          // reshuffled, and the clustering of near-identical syndicated
          // articles this fixes only happens under text-match ranking.
          // `curation_tags` activates the iwac_diversity curation set
          // linked on the collection (see CurationSync.php); the server
          // ignores it on collections without that link. diversity_lambda
          // tunes the relevance↔diversity balance (1 = relevance, 0 = max
          // variety).
          ...(!isBrowse && this.bootstrap.diversify_tag
            ? {
                curation_tags: this.bootstrap.diversify_tag,
                diversity_lambda: this.bootstrap.diversity_lambda ?? 0.7,
              }
            : {}),
        },
        // The histogram, when asked for: same query + categorical filters,
        // but WITHOUT the year range (see withYearDistribution above).
        ...(args.withYearDistribution
          ? [
              {
                collection,
                ...queryPolicy(q, ctx.queryBy, includeStopwords),
                filter_by: filterByWithoutYears || undefined,
                enable_analytics: false,
                facet_by: 'pub_year',
                // pub_year spans the whole corpus; 200 buckets is comfortably
                // above the distinct-year count, so no year is dropped.
                max_facet_values: 200,
                per_page: 0,
              },
            ]
          : []),
        // The population NOT listed, counted: the hybrid set beside a keyword
        // list (what the offer promises), or the keyword matches beside an
        // opted-in hybrid list. A search that offers nothing is its own count,
        // and one already counted (a page turn, a sort) is not counted again.
        ...(countOther
          ? [
              {
                collection,
                ...queryPolicy(q, ctx.hybridQueryBy, includeStopwords, ctx.hybrid),
                filter_by: filterBy || undefined,
                per_page: 0,
                enable_analytics: false,
              },
            ]
          : []),
        ...(args.withYearSpan ? [this.yearSpanSearch(ctx, includeStopwords)] : []),
        ...openFacets.map((field) => ({
          collection,
          ...queryPolicy(q, ctx.queryBy, includeStopwords),
          filter_by:
            this.filterByOf(
              { ...args, activeFilters: withoutOwnFilter(args.activeFilters, field) },
              true,
            ) || undefined,
          facet_by: field,
          max_facet_values: MAX_FACET_VALUES,
          per_page: 0,
          enable_analytics: false,
        })),
      ],
    });
    // Sub-search positions: [main, histogram?, other count?, span?, open facets…].
    const countIndex = args.withYearDistribution ? 2 : 1;
    const spanIndex = countIndex + (countOther ? 1 : 0);
    const facetIndex = spanIndex + (args.withYearSpan ? 1 : 0);

    return this.withStopwordRetry({
      label: 'Search',
      url: this.bootstrap.endpoints.search,
      key: ctx.key.key,
      // A newer search supersedes any in-flight one.
      signal,
      buildBody,
      pick: (raw) => (raw as MultiSearchEnvelope).results?.[0],
      // Keep the raw envelope so the histogram sub-search can be read off it.
      onRaw: (raw) => {
        lastEnvelope = raw as MultiSearchEnvelope;
      },
    }).then((response) => {
      if (!isBrowse) {
        const other = countOther ? readCount(lastEnvelope?.results?.[countIndex]) : knownOther;
        if (ctx.offers && other !== undefined) this.otherCount = { key: otherKey, value: other };
        response.keyword_found = ctx.hybrid ? other : response.found;
        if (ctx.offers) response.hybrid_found = ctx.hybrid ? response.found : other;
        response.blended = ctx.hybrid;
      }
      openFacets.forEach((field, i) =>
        openFacet(
          response,
          field,
          args.activeFilters?.[field] ?? [],
          lastEnvelope?.results?.[facetIndex + i],
        ),
      );
      const outcome: SearchOutcome = { response };
      if (args.withYearSpan) {
        const span = readYearSpan(lastEnvelope?.results?.[spanIndex]);
        if (span) outcome.span = span;
      }
      if (args.withYearDistribution) {
        try {
          outcome.years = readYearBuckets(lastEnvelope?.results?.[1]);
        } catch {
          outcome.yearsUnavailable = true;
        }
      }
      return outcome;
    });
  }

  /**
   * Year histogram on its own: the same query and filters as the live
   * results, WITHOUT the selected year range (the chart always shows the
   * full span). Used when a full-mode surface adopts the SSR snapshot, which
   * carries the first page but no histogram — and, with `withSpan`, no span.
   */
  async yearDistribution(
    q: string,
    withSpan = false,
    sortBy?: string,
    semantic = false,
  ): Promise<HistogramOutcome> {
    // The sort and the opt-in decide the population (blendsSemantic).
    const ctx = await this.resolveContext({ q, sortBy, semantic, includeYearRange: false });
    const json = await this.auxiliary(
      ctx.key.key,
      (stopwords) => ({
        searches: [
          {
            collection: ctx.collection,
            ...queryPolicy(q, ctx.queryBy, stopwords),
            filter_by: ctx.filterBy || undefined,
            facet_by: 'pub_year',
            max_facet_values: 200,
            per_page: 0,
            enable_analytics: false,
          },
          ...(withSpan ? [this.yearSpanSearch(ctx, stopwords)] : []),
        ],
      }),
      'Histogram',
    );
    const span = withSpan ? readYearSpan(json.results?.[1]) : undefined;
    return { years: readYearBuckets(json.results?.[0]), ...(span ? { span } : {}) };
  }

  /**
   * The span sub-search: browse (`*`), the surface's LOCKED filters only — no
   * query, no facet selection, no year range — and one facet value, because
   * only the stats are read (see readYearSpan).
   */
  private yearSpanSearch(ctx: SearchContext, stopwords: boolean): object {
    return {
      collection: ctx.collection,
      ...queryPolicy('*', ctx.queryBy, stopwords),
      filter_by: combineFilters(this.bootstrap.locked_filters) || undefined,
      facet_by: 'pub_year',
      max_facet_values: 1,
      per_page: 0,
      enable_analytics: false,
    };
  }

  /**
   * Search the VALUES of a single facet field server-side, so a user can find
   * and filter on a value that isn't in the top `max_facet_values` the main
   * search returns (e.g. an author beyond the first 50 on the references
   * surface). Uses Typesense `facet_query` — the same mechanism suggest() uses
   * for entities — scoped to the same locked_filters + year range + current
   * query as the live results and to every OTHER facet's selection. The
   * field's own is left out, as in search(): its values combine with OR, so
   * the ones not selected yet have to stay findable.
   *
   * Returns the matching facet counts (value + count). Blank query → [].
   */
  async searchFacetValues(args: {
    field: string;
    /** Text typed in the facet's search box. */
    query: string;
    /** The surface's current main query, for contextual counts. */
    q: string;
    /** The current sort and opt-in, which decide whether the vector leg is counted. */
    sortBy?: string;
    semantic?: boolean;
    activeFilters?: ActiveFilters;
    yearRange?: YearRange | null;
    maxValues?: number;
  }): Promise<IwacFacetCount[]> {
    const text = args.query.trim();
    if (!text) return [];

    const { key, collection, q, filterBy, queryBy } = await this.resolveContext({
      ...args,
      activeFilters: withoutOwnFilter(args.activeFilters, args.field),
    });

    const buildBody = (stopwords: boolean) => ({
      searches: [
        {
          collection,
          ...queryPolicy(q, queryBy, stopwords),
          enable_analytics: false,
          filter_by: filterBy || undefined,
          facet_by: args.field,
          // Typo-tolerant prefix/substring match of facet values vs the typed
          // text. Highlight is returned too, but we render the plain value.
          facet_query: `${args.field}:${text}`,
          max_facet_values: Math.max(1, Math.min(250, args.maxValues ?? 100)),
          // Counts only — a facet lookup needs no hits.
          per_page: 0,
        },
      ],
    });

    const json = await this.auxiliary(key.key, buildBody, 'Facet');
    const first = json.results?.[0];
    if (!first) {
      throw new Error('Facet response missing results[0]');
    }
    // per_page:0 responses carry no hits[], so we read facet_counts directly
    // (like suggest()) rather than validateSearchResult, which requires hits[].
    const err = perSearchError(first);
    if (err) {
      throw new Error(`Facet HTTP ${err.code}: ${err.error}`);
    }
    const fc = (first as IwacSearchResponse).facet_counts?.find((f) => f.field_name === args.field);
    return fc?.counts ?? [];
  }

  /**
   * Typeahead/suggest for a short prefix. The request shape lives in
   * suggestQuery.ts so the site-wide header bundle can run the identical
   * query without importing this class (see that module's header). This
   * wrapper adds only the per-instance abort channel: a keystroke-driven
   * call must not let a slow response for "ram" paint over "ramadan".
   */
  async suggest(
    prefix: string,
    perPage = 6,
    caller: 'typeahead' | 'didYouMean' = 'typeahead',
  ): Promise<SuggestResult> {
    return runSuggest(this.bootstrap, prefix, perPage, this.suggestAbort[caller].next());
  }

  /**
   * Fetch the documents of the CURRENT result set (same query, filters,
   * year range, sort and scope as the visible results) for a client-side
   * export — capped at {@link EXPORT_MAX_HITS}, paging at Typesense's
   * 250/request maximum. Only the citation metadata fields ship
   * (include_fields), no highlights, no facets.
   */
  async fetchForExport(args: {
    q: string;
    sortBy?: string;
    semantic?: boolean;
    activeFilters?: ActiveFilters;
    yearRange?: YearRange | null;
  }): Promise<{ docs: IwacDoc[]; found: number }> {
    const ctx = await this.resolveContext(args);
    return this.pageAll(
      ctx,
      {
        filter_by: ctx.filterBy || undefined,
        sort_by: ctx.sortBy,
        include_fields: EXPORT_INCLUDE_FIELDS,
      },
      EXPORT_MAX_HITS,
      'Export',
    );
  }

  /**
   * Fetch every geo-tagged entity matching the current query/filters for
   * the map view — hits with a `geo` point only (`has_coords:=true`),
   * paged at Typesense's 250/request, capped at {@link MAP_MAX_HITS}.
   * Marker fields only; no highlights, no facets.
   */
  async fetchForMap(args: {
    q: string;
    activeFilters?: ActiveFilters;
    yearRange?: YearRange | null;
    signal?: AbortSignal;
  }): Promise<IwacDoc[]> {
    const ctx = await this.resolveContext(args);
    const { docs } = await this.pageAll(
      ctx,
      {
        // Markers only exist for entities that parsed a geopoint.
        filter_by: combineFilters('has_coords:=true', ctx.filterBy),
        // Most-mentioned first, so the cap keeps the important markers.
        sort_by: ctx.isBrowse ? 'frequency:desc' : '_text_match:desc',
        include_fields: MAP_INCLUDE_FIELDS,
      },
      MAP_MAX_HITS,
      'Map',
      args.signal,
    );
    return docs;
  }

  /**
   * Every document of one result set, up to `max`, in Typesense's largest
   * pages (250). A missing stopword set degrades as everywhere else
   * ({@link auxiliary}).
   */
  private async pageAll(
    ctx: SearchContext,
    params: object,
    max: number,
    label: string,
    signal?: AbortSignal,
  ): Promise<{ docs: IwacDoc[]; found: number }> {
    const docs: IwacDoc[] = [];
    let found = 0;
    for (let page = 1; page <= Math.ceil(max / 250); page++) {
      signal?.throwIfAborted();
      const json = await this.auxiliary(
        ctx.key.key,
        (stopwords) => ({
          searches: [
            {
              collection: ctx.collection,
              ...queryPolicy(ctx.q, ctx.queryBy, stopwords),
              enable_analytics: false,
              ...params,
              page,
              per_page: 250,
              highlight_fields: 'none',
            },
          ],
        }),
        label,
        signal,
      );
      const result = validateSearchResult(label, json.results?.[0]);
      found = result.found;
      docs.push(...result.hits.map((h) => h.document));
      if (docs.length >= found || docs.length >= max) break;
    }
    return { docs: docs.slice(0, max), found };
  }

  /**
   * UNION search (Typesense v30): one merged, relevance-ranked result list
   * across several collections — powers the "All results" view on the
   * federated /search/everything page. Union responses have no per-hit
   * source marker, so callers dispatch on document shape instead
   * (entity_type_s present → entity card, else content card).
   *
   * Constraints honoured here (per the v30.2 docs):
   *   - pagination (`page` / `per_page`) goes in the URL query string —
   *     per-search pagination params are ignored in union mode;
   *   - every sub-search must sort by the same type/count/order of fields,
   *     so ALL sub-searches share one sort_by (relevance for a query,
   *     date:desc for browse — both collections carry `date`);
   *   - union responses carry no facet_counts, so this view offers no
   *     facet panel (the per-tab views do).
   *
   * Same one-shot stopword-recovery as search(). Aborts a superseded call.
   */
  async unionSearch(args: {
    q: string;
    page?: number;
    perPage?: number;
    /** The reader opted in to related documents (lib/semanticFallback.ts). */
    semantic?: boolean;
    searches: Array<{
      collection: string;
      queryBy: string;
      /** The leg's surface highlight_fields; title_txt alone when absent. */
      highlightFields?: string;
      filterBy?: string;
    }>;
  }): Promise<IwacSearchResponse> {
    // Signal first, for the same reason as search().
    const signal = this.unionAbort.next();
    const key = await this.getKey();
    signal.throwIfAborted();
    const isBrowse = !args.q.trim();
    const q = isBrowse ? '*' : args.q;
    const exact = !isBrowse && isExactQuery(q);
    const sortBy = isBrowse ? 'date:desc' : '_text_match:desc';
    // Relevance-ranked, so any text query can offer related documents, as on
    // the per-collection tabs: keyword legs by default, hybrid once opted in.
    const offers =
      !isBrowse &&
      !exact &&
      args.searches.some((s) => s.queryBy.split(',').some((f) => f.trim() === 'embedding'));
    const blended = offers && args.semantic === true;

    const buildBody = (includeStopwords: boolean) => ({
      union: true,
      // The default (true) is for overlapping searches. These two collections
      // share no document, and it under-reports `found`: "hadj" said 7,319
      // where the legs hold 7,392.
      remove_duplicates: false,
      searches: args.searches.map((s) => ({
        collection: s.collection,
        // The listed legs are keyword-only until the reader opts in.
        ...queryPolicy(q, s.queryBy, includeStopwords, !blended),
        filter_by: s.filterBy?.trim() || undefined,
        sort_by: sortBy,
        // Each leg highlights its own surface's fields, with search()'s
        // snippet settings, so a union card shows where a body match came
        // from (pickSnippet / pickMatchedIn) exactly as on the per-tab lists.
        // Title-only highlights left a card matched in its OCR or ToC with
        // the plain abstract and no trace of the query.
        highlight_fields: s.highlightFields?.trim() || 'title_txt',
        highlight_full_fields: 'title_txt',
        snippet_threshold: 30,
        highlight_affix_num_tokens: 8,
      })),
    });

    // Union pagination lives in the URL, not the body.
    const url = new URL(this.bootstrap.endpoints.search, window.location.origin);
    url.searchParams.set('page', String(args.page ?? 1));
    url.searchParams.set('per_page', String(args.perPage ?? this.bootstrap.results_per_page));

    // Union mode returns ONE merged result object, not {results: [...]},
    // so the payload IS the response — no `pick` needed.
    // The count of the population NOT listed (hybrid beside a keyword union,
    // keyword beside an opted-in one) runs alongside the union, once per
    // query and mode: paging reuses it.
    const countsKey = JSON.stringify([q, blended, args.searches]);
    const otherFound =
      !offers || this.unionOtherCounts?.key === countsKey
        ? Promise.resolve(offers ? this.unionOtherCounts?.value : undefined)
        : this.unionCountSum(key.key, q, args.searches, blended, signal).then((value) => {
            if (value !== undefined) this.unionOtherCounts = { key: countsKey, value };
            return value;
          });
    const [response, other] = await Promise.all([
      this.withStopwordRetry({
        label: 'Everything',
        url: url.toString(),
        key: key.key,
        signal,
        buildBody,
      }),
      otherFound,
    ]);
    if (!isBrowse) {
      response.keyword_found = blended ? other : response.found;
      if (offers) response.hybrid_found = blended ? response.found : other;
      response.blended = blended;
    }
    return response;
  }

  /** Last union count of the unlisted population, keyed by query + mode + legs. */
  private unionOtherCounts: { key: string; value: number } | null = null;

  /**
   * Sum of every union leg's keyword-only or hybrid count; undefined if any
   * failed.
   *
   * A transport failure (a 429, a timeout) is a missing count too, not a
   * failed search: it runs in the same Promise.all as the union itself, and
   * rethrowing used to reject the whole Everything tab over the one optional
   * number beside it. Only an abort still propagates, so a superseded search
   * stops here as it does everywhere else.
   */
  private async unionCountSum(
    key: string,
    q: string,
    searches: Array<{ collection: string; queryBy: string; filterBy?: string }>,
    keywordOnly: boolean,
    signal: AbortSignal,
  ): Promise<number | undefined> {
    let counts: MultiSearchEnvelope;
    try {
      counts = await this.auxiliary(
        key,
        (stopwords) => ({
          searches: searches.map((s) => ({
            collection: s.collection,
            ...queryPolicy(q, s.queryBy, stopwords, keywordOnly),
            filter_by: s.filterBy || undefined,
            per_page: 0,
            enable_analytics: false,
          })),
        }),
        'Union counts',
        signal,
      );
    } catch (error) {
      if (isAbortError(error) || signal.aborted) throw error;
      return undefined;
    }
    const values = counts.results?.map(readCount);
    return values?.length === searches.length && values.every((n): n is number => n !== undefined)
      ? values.reduce((a, b) => a + b, 0)
      : undefined;
  }

  /**
   * Keyword-only counts, one per tab: the number of matches each tab lists
   * before the reader opts in to related documents. Failed counts become
   * blank badges.
   */
  async countAcross(
    q: string,
    collections: Array<{ collection: string; queryBy: string; filterBy?: string }>,
  ): Promise<Array<number | null>> {
    if (collections.length === 0) {
      return [];
    }
    const key = await this.getKey();
    const json = await this.auxiliary(
      key.key,
      (stopwords) => ({
        searches: collections.map((c) => ({
          collection: c.collection,
          ...queryPolicy(q, c.queryBy, stopwords, true),
          filter_by: c.filterBy || undefined,
          per_page: 0,
          enable_analytics: false,
        })),
      }),
      'Counts',
    );
    return collections.map((_, i) => readCount(json.results?.[i]) ?? null);
  }

  /** Counts/facets share stopword degradation and validate each envelope. */
  private async auxiliary(
    key: string,
    build: (stopwords: boolean) => object,
    label: string,
    signal?: AbortSignal,
  ): Promise<MultiSearchEnvelope> {
    for (let attempt = 0; attempt < 2; attempt++) {
      try {
        const json = await this.post<MultiSearchEnvelope>(
          this.bootstrap.endpoints.search,
          key,
          build(attempt === 0),
          label,
          signal,
        );
        if (
          attempt === 0 &&
          json.results?.some((r) => isStopwordError(perSearchError(r)?.error ?? ''))
        ) {
          this.warnStopwords();
          continue;
        }
        return json;
      } catch (error) {
        if (attempt === 0 && error instanceof Error && isStopwordError(error.message)) {
          this.warnStopwords();
          continue;
        }
        throw error;
      }
    }
    throw new Error(label + ' failed');
  }

  private post<T>(
    url: string,
    key: string,
    body: unknown,
    label: string,
    signal?: AbortSignal,
  ): Promise<T> {
    return authenticatedSearch<T>(this.bootstrap.endpoints.token, url, key, body, label, signal);
  }

  private warnStopwords(): void {
    console.warn(
      '[iwac-search] Typesense stopword set missing; retrying without stopwords. Run discovery:reindex (or cli/stopwords-sync.php) to provision.',
    );
  }

  /** Locked + active facet filters, with or without the year range. */
  private filterByOf(
    args: { activeFilters?: ActiveFilters; yearRange?: YearRange | null },
    includeYearRange: boolean,
  ): string {
    return combineFilters(
      this.bootstrap.locked_filters,
      buildFilterBy(args.activeFilters ?? {}),
      includeYearRange ? buildYearRangeFilter(args.yearRange ?? null) : '',
    );
  }

  /**
   * Resolve the shared request context. See {@link SearchContext}.
   * `includeYearRange` is false only for the year histogram, which must show
   * the full span regardless of the selected window.
   */
  private async resolveContext(args: {
    q: string;
    activeFilters?: ActiveFilters;
    yearRange?: YearRange | null;
    sortBy?: string;
    semantic?: boolean;
    includeYearRange?: boolean;
  }): Promise<SearchContext> {
    const key = await this.getKey();
    const collection = this.bootstrap.collection_alias ?? key.collection;

    const filterBy = this.filterByOf(args, args.includeYearRange ?? true);

    // Browse mode: empty query becomes Typesense's wildcard `*`. Text-match
    // scoring is meaningless without a query, so resolveSortBy falls back to
    // date:desc unless the surface configured its own default.
    const isBrowse = !args.q.trim();
    const q = isBrowse ? '*' : args.q;

    // Per-surface field sets. The entity collection lacks ocr_text / abstract
    // / embedding, so the index surfaces pass their own query_by and
    // highlight_fields; content surfaces fall back to the full set.
    const baseQueryBy = this.bootstrap.query_by ?? CONTENT_QUERY_BY_FALLBACK;

    // Exact mode — the user typed a "quoted phrase" or a -excluded term, so
    // they mean it literally; queryPolicy() adds EXACT_MODE_PARAMS and skips
    // stopwords. Browse mode is never exact. See isExactQuery().
    const exact = !isBrowse && isExactQuery(q);
    // Every search lists keyword matches. A relevance-ranked text query on a
    // collection with embeddings also counts the hybrid set, and lists it
    // once the reader opts in (lib/semanticFallback.ts).
    const offers =
      offersSemantic(q, args.sortBy, this.bootstrap.default_sort) &&
      baseQueryBy.split(',').some((f) => f.trim() === 'embedding');
    const hybrid = offers && args.semantic === true;

    return {
      key,
      collection,
      filterBy,
      isBrowse,
      q,
      queryBy: hybrid ? baseQueryBy : withoutField(baseQueryBy, 'embedding'),
      hybridQueryBy: baseQueryBy,
      highlightFields: this.bootstrap.highlight_fields ?? CONTENT_HIGHLIGHT_FALLBACK,
      sortBy: resolveSortBy(args.sortBy, isBrowse, this.bootstrap.default_sort),
      exact,
      offers,
      hybrid,
    };
  }

  /**
   * POST a search body, retrying ONCE without the `stopwords` field when the
   * server reports the set missing.
   *
   * Typesense surfaces that failure two ways — an HTTP 404 at the wrapper, or
   * HTTP 200 with `{code: 404, error}` in the payload — so both paths funnel
   * through the same retry. Stopwords are an enhancement (filtering "le",
   * "la", "des" out of matches), never a correctness requirement, so degrading
   * beats failing the search. The operator should run `discovery:reindex` (or
   * cli/stopwords-sync.php) to restore the set.
   *
   * `pick` pulls the per-search payload out of whatever shape the endpoint
   * returned: plain multi_search nests it under `results[0]`, union mode
   * returns ONE merged object.
   */
  private async withStopwordRetry(opts: {
    label: string;
    url: string;
    /** The scoped key value (context.key.key). */
    key: string;
    signal?: AbortSignal;
    buildBody: (includeStopwords: boolean) => object;
    pick?: (raw: unknown) => IwacSearchResponse | TypesensePerSearchError | undefined;
    /** Called with the full envelope of the attempt that succeeded. */
    onRaw?: (raw: unknown) => void;
  }): Promise<IwacSearchResponse> {
    const pick =
      opts.pick ??
      ((raw: unknown) => raw as IwacSearchResponse | TypesensePerSearchError | undefined);
    let lastMessage = `${opts.label} failed`;

    // Two attempts max: the retry drops `stopwords`, so a stopword error
    // cannot recur on the second pass.
    for (let attempt = 0; attempt < 2; attempt++) {
      const includeStopwords = attempt === 0;
      let raw: unknown;
      try {
        raw = await this.post<unknown>(
          opts.url,
          opts.key,
          opts.buildBody(includeStopwords),
          opts.label,
          opts.signal,
        );
      } catch (e) {
        const message = e instanceof Error ? e.message : String(e);
        if (includeStopwords && isStopwordError(message)) {
          this.warnStopwords();
          lastMessage = message;
          continue;
        }
        throw e;
      }

      opts.onRaw?.(raw);
      const auxiliaryError = (raw as MultiSearchEnvelope).results
        ?.map(perSearchError)
        .find((e) => e && isStopwordError(e.error));
      if (includeStopwords && auxiliaryError) {
        this.warnStopwords();
        continue;
      }
      const payload = pick(raw);
      const err = perSearchError(payload);
      if (err && includeStopwords && isStopwordError(err.error)) {
        this.warnStopwords();
        lastMessage = `${opts.label} HTTP ${err.code}: ${err.error}`;
        continue;
      }
      return validateSearchResult(opts.label, payload);
    }
    throw new Error(lastMessage);
  }

  /**
   * Get a valid scoped key. The cache lives in scopedKey.ts and is
   * MODULE-scoped (keyed by token endpoint), not per-instance: several
   * client instances on one page (multiple blocks, the federated page's
   * per-tab App remounts, the header box) share one key and one refresh
   * cycle, and in-flight requests are coalesced.
   */
  private getKey(): Promise<ScopedKeyResponse> {
    return getScopedKey(this.bootstrap.endpoints.token);
  }
}
