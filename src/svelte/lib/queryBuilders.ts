import type { ActiveFilters, YearRange } from './types';
import { BOOLEAN_FACET_FIELDS, NUMERIC_FACET_FIELDS } from './i18n';

/**
 * Pure builders for Typesense query parameters — extracted from
 * TypesenseClient, where four methods (search / yearDistribution /
 * searchFacetValues / fetchForExport) had each grown its own copy of the
 * filter / sort / exact-mode logic. No fetch, no state: everything here is
 * a string-in/string-out function the client methods compose.
 */

/** Default content query_by — mirrors SearchDefaults::CONTENT_QUERY_BY. */
export const CONTENT_QUERY_BY_FALLBACK =
  'title_txt,alt_title_txt,ocr_text,toc_txt,abstract,' +
  'creator_ss,subjects_ss,places_ss,publisher_s,book_title_s,channel_ss,' +
  'entity_aliases_txt,embedding';
export const CONTENT_HIGHLIGHT_FALLBACK =
  'title_txt,alt_title_txt,ocr_text,toc_txt,abstract,' +
  'creator_ss,subjects_ss,places_ss,publisher_s,book_title_s,channel_ss,' +
  'entity_aliases_txt';

/**
 * Build a Typesense `filter_by` string from the active facet selections.
 *
 *   { country_ss: ['Burkina Faso', 'Niger'], newspaper_ss: ['Sidwaya'] }
 *     →  country_ss:=[`Burkina Faso`,`Niger`] && newspaper_ss:=[`Sidwaya`]
 *
 * Backticks around values escape spaces and most punctuation. We
 * defensively strip backticks from values themselves (no IWAC entity
 * name contains one, but better safe than sorry).
 */
export function buildFilterBy(filters: ActiveFilters): string {
  const parts: string[] = [];
  for (const [field, values] of Object.entries(filters)) {
    if (!values || values.length === 0) continue;
    if (NUMERIC_FACET_FIELDS.has(field)) {
      // Numeric exact-match-any: bare numbers, NO backticks. Typesense
      // rejects a backticked number ("Numerical field has an invalid
      // comparator"), so e.g. gpt_5_6_luna_subjectivite:=[1,2] — never
      // [`1`,`2`].
      // A DECIMAL literal only. Number.isFinite(Number(v)) also passed
      // "0x10", "1e3" and " 4", which Typesense rejects with a 422 — so a
      // crafted ?f.…_subjectivite=0x10 error-stated the whole surface.
      const nums = values.filter((v) => /^-?\d+(\.\d+)?$/.test(v));
      if (nums.length === 0) continue;
      parts.push(`${field}:=[${nums.join(',')}]`);
    } else if (BOOLEAN_FACET_FIELDS.has(field)) {
      // Booleans are bare like numerics: has_fulltext:=[true] — never
      // backticked. Anything other than true/false is dropped.
      const bools = values.filter((v) => v === 'true' || v === 'false');
      if (bools.length === 0) continue;
      parts.push(`${field}:=[${bools.join(',')}]`);
    } else {
      const escaped = values.map((v) => v.replaceAll('`', '')).map((v) => `\`${v}\``);
      parts.push(`${field}:=[${escaped.join(',')}]`);
    }
  }
  return parts.join(' && ');
}

/**
 * Build the pub_year range filter clause. Returns "" when no bounds.
 *   { from: 1990, to: 2010 }  →  pub_year:>=1990 && pub_year:<=2010
 *   { from: 1990 }            →  pub_year:>=1990
 *   { to: 2010 }              →  pub_year:<=2010
 */
export function buildYearRangeFilter(range: YearRange | null): string {
  if (!range) return '';
  const parts: string[] = [];
  if (typeof range.from === 'number' && Number.isFinite(range.from)) {
    parts.push(`pub_year:>=${Math.trunc(range.from)}`);
  }
  if (typeof range.to === 'number' && Number.isFinite(range.to)) {
    parts.push(`pub_year:<=${Math.trunc(range.to)}`);
  }
  return parts.join(' && ');
}

/**
 * Facet union: always request counts for the prominent facets AND any facet
 * currently selected, so a selected value doesn't vanish from the panel just
 * because its field falls outside the prominent list.
 */
export function facetUnion(prominent: readonly string[], filters: ActiveFilters): string[] {
  return Array.from(new Set([...prominent, ...Object.keys(filters)]));
}

/** AND-join the non-empty filter clauses. */
export function combineFilters(...parts: Array<string | undefined | null>): string {
  return parts
    .map((p) => p?.trim())
    .filter((p): p is string => !!p)
    .map((p) => (p.includes('||') ? `(${p})` : p))
    .join(' && ');
}

/**
 * Does the query carry an exact-match operator — a "quoted phrase" or a
 * -excluded term? Such queries switch to strict keyword matching (see the
 * exact-mode handling in TypesenseClient.search()), so Typesense's operators
 * behave literally instead of being softened by hybrid/semantic ranking and
 * typo tolerance.
 *
 * Typesense `q` syntax supports phrases (`"…"`) and exclusion (`-term`) only;
 * it has no free-text AND/OR — set logic lives in the facet filters
 * (filter_by). So this intentionally detects just those two operators.
 */
export function isExactQuery(q: string): boolean {
  if (q.includes('"')) return true;
  // A '-' that starts a term (string start or after whitespace) is an
  // exclusion operator; a hyphen inside a word (e.g. "Faso-Dan") is not.
  return /(^|\s)-\S/.test(q);
}

/**
 * Drop one comma-separated entry from a query_by / field list, trimming
 * whitespace. Used to strip `embedding` from query_by for exact queries so
 * the search runs pure-keyword (no semantic vector blending).
 */
export function withoutField(list: string, field: string): string {
  return list
    .split(',')
    .map((s) => s.trim())
    .filter((s) => s !== '' && s !== field)
    .join(',');
}

/** Typo/typing-fuzz parameters switched OFF for an exact query. */
export const EXACT_MODE_PARAMS = {
  prefix: false,
  num_typos: 0,
  typo_tokens_threshold: 0,
  drop_tokens_threshold: 0,
} as const;

/**
 * The sort order the surface will ACTUALLY apply, as a plain sort-option
 * value (one the surface offers, i18n's isSortValue — no Typesense decoration).
 *
 * Relevance sort is meaningless in browse mode (`q=*`), so it falls back to
 * date:desc unless the surface configured its own default. That substitution
 * is why this is exported separately from {@link resolveSortBy}: the result
 * summary and the sort dropdown must READ what the engine will do, not the
 * state value that asked for it. Labelling the unresolved value is how the
 * resting state of /references and FR /parcourir came to say "sorted by
 * Relevance" over strictly date-ordered results.
 *
 * With a query, a requested relevance sort is honoured. The state starts at
 * the surface's own default (urlState), so `_text_match:desc` there is the
 * reader's pick; treating it as "unset" made Relevance unselectable on every
 * block whose default is a date order — the dropdown snapped back.
 */
export function effectiveSortValue(
  requested: string | undefined,
  isBrowse: boolean,
  defaultSort: string | undefined,
): string {
  if (requested && (requested !== RELEVANCE_SORT || !isBrowse)) return requested;
  return isBrowse ? 'date:desc' : (defaultSort ?? RELEVANCE_SORT);
}

/** The relevance sort value. */
export const RELEVANCE_SORT = '_text_match:desc';

/**
 * Can this search offer the vector leg's related documents?
 *
 * Only a relevance-ranked text query can. Hybrid search returns every keyword
 * match PLUS the embedding's nearest neighbours, which match no query word.
 * Any other order interleaves them with the matches: on a date-sorted block,
 * `koudouss` (11 matches) came back as 108 results, led by ten 1980s articles
 * on a Kérékou visit to Libya, none containing the word. So every search
 * lists keyword matches; a relevance-ranked one also counts the hybrid set,
 * and the reader's opt-in lists it (see lib/semanticFallback.ts). Exact
 * queries (isExactQuery) never offer it.
 */
export function offersSemantic(
  q: string,
  requestedSort: string | undefined,
  defaultSort: string | undefined,
): boolean {
  const query = q.trim();
  if (query === '' || query === '*' || isExactQuery(query)) return false;
  return effectiveSortValue(requestedSort, false, defaultSort) === RELEVANCE_SORT;
}

/**
 * Does this search LIST the vector leg? Only when it can offer it and the
 * reader opted in. The single rule for the main search, its histogram,
 * facet-value search and export, so all of them count the same population.
 */
export function blendsSemantic(
  q: string,
  requestedSort: string | undefined,
  defaultSort: string | undefined,
  optedIn: boolean,
): boolean {
  return optedIn && offersSemantic(q, requestedSort, defaultSort);
}

/**
 * Resolve the effective sort_by for the wire.
 *
 * {@link effectiveSortValue}, plus the one Typesense decoration: creator_sort
 * is an optional field (only docs with an author have it), and Typesense needs
 * an explicit missing-values rule for optional sort fields or it errors. Push
 * author-less docs (e.g. unsigned press) to the end. Done here, not in the
 * sort-option value, so the URL and the dropdown stay clean
 * (`creator_sort:asc`).
 */
export function resolveSortBy(
  requested: string | undefined,
  isBrowse: boolean,
  defaultSort: string | undefined,
): string {
  const sortBy = effectiveSortValue(requested, isBrowse, defaultSort);
  return sortBy.startsWith('creator_sort:')
    ? sortBy.replace('creator_sort:', 'creator_sort(missing_values:last):')
    : sortBy;
}
