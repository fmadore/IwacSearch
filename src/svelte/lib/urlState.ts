import type { ActiveFilters, SearchState, ViewMode, YearRange } from './types';
import { isFacetField, isSortValue, type CardKind } from './i18n';
import { sameYearRange } from './yearBounds';

/**
 * URL state codec for search surfaces.
 *
 * Two encodings share this module, distinguished by `prefix`:
 *
 *   - Standalone /search (prefix '') → bare params, shareable & unchanged:
 *       ?q=ramadan&page=2&sort=date:desc&f.country_ss=Niger&date.from=1990
 *
 *   - Page blocks (prefix `b{block_id}.`) → every key namespaced by the block
 *     id, so several search blocks on one page never clobber each other (or
 *     the host page's own ?page=/?q=):
 *       ?b42.q=ramadan&b42.f.country_ss=Niger&b7.f.topics_ss=Islam
 *
 * Multi-value facets use repeated query params (URLSearchParams handles them
 * natively via getAll()). The encoding round-trips through every browser's URL
 * bar, copy-paste, and the GitHub Markdown URL parser.
 *
 * The key invariant for multiple blocks: {@link syncToUrl} MERGES. It clears
 * and rewrites only the keys under its OWN prefix and leaves every other param
 * (other blocks, the host page, unknown/tracking params) untouched. That is
 * what lets N blocks coexist in one query string.
 */

const FILTER_PREFIX = 'f.';

/**
 * Retired facet field name → current one, applied when DECODING a URL.
 *
 * Facet field names are part of the shareable URL contract — they sit in
 * every link a researcher has bookmarked, pasted into a paper, or cited — so
 * a renamed field's old spelling has to keep resolving. Decoding maps it
 * forward; encoding only ever writes the current names, so a shared legacy
 * link silently upgrades itself the first time the user touches a filter.
 *
 * EMPTY on purpose since v6 — see the long note on the server-side twin,
 * FacetCatalog::LEGACY_FIELD_ALIASES. In short: the only entries were the v4
 * sentiment rename, v6 dropped the generation-1 sentiment fields from the
 * index, and aliasing them onto a generation-2 model would make a bookmarked
 * link return a different model's judgement under the name it was shared
 * with. The two maps must stay in sync (enforced by
 * scripts/check-schema-drift.js), including when both are empty.
 */
const LEGACY_FILTER_FIELDS: Readonly<Record<string, string>> = {
  // (no retired field names in flight)
};

/**
 * Facet fields whose old comma-joined links (`?f.country_ss=Bénin,Togo`) still
 * decode as several values.
 *
 * The encoder has always written one repeated param per value, but early
 * links joined them with commas, and the decoder used to split EVERY field on
 * `,`. That broke the open fields, whose values carry commas of their own
 * ("Conseil Supérieur des Imams, des Mosquées et des Affaires islamiques" in
 * `organisations_ss`, dozens of `book_title_s` values): a reload, a shared link
 * or Back came back filtered on two values that exist nowhere, and found
 * nothing. Only these closed vocabularies keep the legacy split, because none
 * of their values can contain a comma: six countries, six types, and decades
 * spelled `1990s`. Any other field takes each param verbatim.
 */
const LEGACY_COMMA_FIELDS: ReadonlySet<string> = new Set([
  'country_ss',
  'type_s',
  'date_decade_ss',
]);

/**
 * Sort used when a surface declares none. Every caller should pass the
 * surface's own `bootstrap.default_sort` instead — this is only the
 * last-resort fallback for a bootstrap that omits it.
 */
export const FALLBACK_SORT = '_text_match:desc';

/**
 * Page sizes the reader may choose, and the allowlist `?per=` decodes against.
 *
 * ONE list, because the control and the codec have to agree: an option the
 * decoder rejects is a control that silently does nothing, and a value the
 * decoder accepts but the control never offers is a URL the UI can't display.
 * (The surface's own configured `results_per_page` — a page-block admin may
 * set any 1–50 — is offered alongside these by the control; it needs no entry
 * here because it is what an ABSENT `?per=` already means.)
 */
export const PAGE_SIZES: readonly number[] = [10, 20, 50];

/**
 * Decode the state a URL carries under `prefix`.
 *
 * `defaultSort` is the SURFACE's default (the preset's sort for a page block,
 * `_text_match:desc` for /search). It matters because the sort param is
 * omitted from the URL when it equals the default — so "absent" must decode
 * back to that same default, not to a global constant. Passing the wrong one
 * makes a block ignore its configured Default sort and, because the SSR
 * skip-check compares against `bootstrap.default_sort`, throw away the
 * server-rendered first page on every mount.
 *
 * `card` names the collection behind the surface: its facets and sort orders
 * are the ones a URL may ask for.
 */
export function readUrlState(
  href: string = window.location.href,
  prefix = '',
  defaultSort: string = FALLBACK_SORT,
  card: CardKind = 'content',
): SearchState {
  const url = new URL(href);
  const params = url.searchParams;
  // "f." for the standalone route, "b42.f." for a page block.
  const filterKey = `${prefix}${FILTER_PREFIX}`;

  const filters: ActiveFilters = {};
  for (const key of new Set(params.keys())) {
    if (!key.startsWith(filterKey)) continue;
    const rawField = key.slice(filterKey.length);
    if (!isValidFieldName(rawField)) continue;
    // Object.hasOwn on BOTH lookups below, never a bare `obj[key] ?? …`.
    // Field names come from the URL and `isValidFieldName` happily accepts
    // `constructor`, which a bare lookup resolves through Object.prototype
    // to a function — the alias hop would return the Object constructor, and
    // the merge below would throw trying to spread it.
    const alias = Object.hasOwn(LEGACY_FILTER_FIELDS, rawField)
      ? LEGACY_FILTER_FIELDS[rawField]
      : undefined;
    const field = alias ?? rawField;
    // A well-formed name this collection cannot filter on — a facet retired
    // since the link was made, the other collection's — is dropped: sent, it
    // failed the whole search, and Retry failed again.
    if (!isFacetField(field, card)) continue;
    // getAll handles repeated keys. A value is split on `,` ONLY for a
    // closed vocabulary (see LEGACY_COMMA_FIELDS): open fields carry real
    // values with commas in them, which a blanket split turned into two
    // values that exist nowhere, so a reload returned nothing.
    const raw = params
      .getAll(key)
      .flatMap((v) =>
        LEGACY_COMMA_FIELDS.has(field) ? v.split(',').map((s) => s.trim()) : [v.trim()],
      );
    // A URL naming both the old and the new spelling of one field merges
    // into a single entry rather than the second silently winning.
    const seen = Object.hasOwn(filters, field) ? (filters[field] ?? []) : [];
    const values = Array.from(new Set([...seen, ...raw.filter((v) => v !== '')]));
    if (values.length > 0) {
      filters[field] = values;
    }
  }

  return {
    q: params.get(`${prefix}q`) ?? '',
    // Sanity ceiling only — Pagination computes totalPages straight from
    // `found` ("every match is reachable"), so a shared deep link must not
    // be silently re-clamped to an arbitrary low page.
    page: clampInt(params.get(`${prefix}page`), 1, 10000, 1),
    sort: parseSort(params.get(`${prefix}sort`), defaultSort, card),
    filters,
    yearRange: parseYearRange(params, prefix),
    perPage: parsePerPage(params.get(`${prefix}per`)),
    view: parseView(params.get(`${prefix}view`)),
  };
}

/**
 * Decode `?per=`. Allowlisted like `?sort=` and `?view=`: the value becomes a
 * Typesense `per_page`, where anything outside 1–250 is a 422 rather than a
 * bad page size. An unrecognised value falls back to null — "the surface's
 * default" — which is exactly what an absent param means.
 */
function parsePerPage(raw: string | null): number | null {
  if (!raw) return null;
  const n = Number(raw);
  return PAGE_SIZES.includes(n) ? n : null;
}

/**
 * Decode `?view=`. An absent param is null — "the reader never chose" — and
 * an unrecognised value degrades to `list` rather than null, because a
 * mangled `?view=carousel` in a shared link is still someone having asked for
 * a specific presentation, and silently re-enabling the auto-suggest on top
 * of it would be a second surprise on top of the first.
 */
function parseView(raw: string | null): ViewMode | null {
  if (raw === null) return null;
  return raw === 'gallery' || raw === 'map' ? raw : 'list';
}

/**
 * Allowlist `?sort=` against the option set the surfaces actually offer, the
 * same way `?view=` is allowlisted just above.
 *
 * The value goes straight into a Typesense `sort_by`, where an unknown field
 * is not a bad sort but a 422 — which the client surfaces as the full-page
 * "Search unavailable" error. `?sort=junk` in a mangled share link (or a
 * crawler's guess) should degrade to the surface's default, exactly as an
 * absent param does. `defaultSort` itself is server-supplied and trusted, so
 * it is never filtered.
 */
function parseSort(raw: string | null, defaultSort: string, card: CardKind): string {
  if (!raw) return defaultSort;
  return isSortValue(raw, card) ? raw : defaultSort;
}

/*
 * There was a `urlHasView()` helper here, answering "did the reader choose a
 * view" by re-parsing the URL — because the decoded `view` collapsed "chose
 * List" and "chose nothing" into the same 'list'. Now that the decoder
 * distinguishes them with null, a second reader of the same param is one more
 * thing that can disagree with the first, so it is gone: ask the decoded
 * state.
 */

function parseYearRange(params: URLSearchParams, prefix: string): YearRange | null {
  const from = parseYearOrNull(params.get(`${prefix}date.from`));
  const to = parseYearOrNull(params.get(`${prefix}date.to`));
  if (from === null && to === null) return null;
  const out: YearRange = {};
  if (from !== null) out.from = from;
  if (to !== null) out.to = to;
  return out;
}

function parseYearOrNull(raw: string | null): number | null {
  if (!raw) return null;
  const n = Number(raw);
  // Sanity bounds — rejects garbage URL params like ?date.from=999999.
  if (!Number.isFinite(n) || n < 1800 || n > 2100) return null;
  return Math.trunc(n);
}

/**
 * Remove every key this prefix owns from `params`, in place. Scalar keys are
 * matched exactly (so the standalone `page` never deletes a block's `b42.page`)
 * and filter keys by the `${prefix}f.` stem.
 */
function clearPrefixedKeys(params: URLSearchParams, prefix: string): void {
  const owns = ownedKeyTest(prefix);
  // Collect first, then delete — mutating while iterating keys() is unsafe.
  const toDelete: string[] = [];
  for (const key of params.keys()) {
    if (owns(key)) {
      toDelete.push(key);
    }
  }
  for (const key of toDelete) params.delete(key);
}

/** Whether a query key belongs to the surface writing under `prefix`. */
function ownedKeyTest(prefix: string): (key: string) => boolean {
  const filterKey = `${prefix}${FILTER_PREFIX}`;
  const scalars = new Set([
    `${prefix}q`,
    `${prefix}page`,
    `${prefix}sort`,
    `${prefix}date.from`,
    `${prefix}date.to`,
    `${prefix}per`,
    `${prefix}view`,
  ]);
  return (key) => scalars.has(key) || key.startsWith(filterKey);
}

/**
 * Whether two query strings say the same thing for the surface under
 * `prefix`, whatever order its keys sit in. writeUrlState() re-appends a
 * surface's keys after its siblings', so on a page with two blocks the
 * address a popstate restored and the one the restored state rewrites differ
 * as strings while meaning the same search.
 */
function sameOwnedParams(a: string, b: string, prefix: string): boolean {
  const owns = ownedKeyTest(prefix);
  const entries = (search: string): string[] =>
    [...new URLSearchParams(search)]
      .filter(([key]) => owns(key))
      .map(([key, value]) => `${key}=${value}`)
      .sort();
  const ea = entries(a);
  const eb = entries(b);
  return ea.length === eb.length && ea.every((entry, i) => entry === eb[i]);
}

/** Write this prefix's keys into `params`, in place. Defaults are omitted. */
function applyState(
  params: URLSearchParams,
  state: SearchState,
  prefix: string,
  defaultSort: string,
): void {
  if (state.q.trim() !== '') {
    params.set(`${prefix}q`, state.q);
  }
  if (state.page > 1) {
    params.set(`${prefix}page`, String(state.page));
  }
  // Omitted when it matches the surface's own default — which is what
  // readUrlState() restores for an absent param, so the round trip holds
  // whatever the surface's default happens to be.
  if (state.sort && state.sort !== defaultSort) {
    params.set(`${prefix}sort`, state.sort);
  }
  for (const [field, values] of Object.entries(state.filters)) {
    if (!isValidFieldName(field)) continue;
    for (const v of values) {
      if (v) params.append(`${prefix}${FILTER_PREFIX}${field}`, v);
    }
  }
  if (state.yearRange) {
    if (typeof state.yearRange.from === 'number') {
      params.set(`${prefix}date.from`, String(state.yearRange.from));
    }
    if (typeof state.yearRange.to === 'number') {
      params.set(`${prefix}date.to`, String(state.yearRange.to));
    }
  }
  // Null means "whatever this surface is configured for", which is what an
  // absent param decodes back to — so only an explicit choice is written.
  if (state.perPage !== null) {
    params.set(`${prefix}per`, String(state.perPage));
  }
  // Every EXPLICIT view is written, `list` included — the param's job is to
  // reproduce what the sharer was looking at, and "List" is as much a choice
  // as "Gallery". Only null (no choice made) leaves the URL clean.
  if (state.view !== null) {
    params.set(`${prefix}view`, state.view);
  }
}

/**
 * Merge `state` into `baseSearch` (a `window.location.search` string) under
 * `prefix` and return the resulting query string (with leading `?`, or "" when
 * empty). Only this prefix's keys are touched; everything else in baseSearch is
 * preserved — that's what keeps sibling blocks intact.
 *
 * Defaults are omitted from the URL so a fresh surface has a clean URL, not
 * one littered with &page=1&sort=_text_match:desc.
 */
export function writeUrlState(
  state: SearchState,
  prefix = '',
  baseSearch = '',
  defaultSort: string = FALLBACK_SORT,
): string {
  const params = new URLSearchParams(baseSearch);
  clearPrefixedKeys(params, prefix);
  applyState(params, state, prefix, defaultSort);
  const qs = params.toString();
  return qs ? `?${qs}` : '';
}

/**
 * Push or replace history depending on what changed.
 *   - new query OR new sort OR added/removed filter → pushState (back-button-able)
 *   - just changed page                              → replaceState (avoid history spam)
 *
 * The first call after mount is always replaceState because we're
 * synchronising URL ↔ memory, not navigating.
 *
 * Reads the LIVE window.location.search each call so a block merges against
 * whatever sibling blocks have already written this tick.
 *
 * The `#hash` is kept, as FederatedApp keeps it.
 *
 * The entry's `history.state` is carried over, not replaced. It belongs to
 * the page, not to this surface: the theme, another script or a sibling
 * surface may keep its own data there, and writing `{}` on every keystroke
 * erased it (FederatedApp already kept it; this path did not).
 */
export function syncToUrl(
  next: SearchState,
  prev: SearchState | null,
  prefix = '',
  defaultSort: string = FALLBACK_SORT,
  pathname: string = window.location.pathname,
): void {
  const qs = writeUrlState(next, prefix, window.location.search, defaultSort);
  // The fragment is the page's, not this surface's: an anchor the reader
  // arrived on (or the theme set) used to vanish on the first interaction.
  const { hash } = window.location;
  const newUrl = `${pathname}${qs}${hash}`;
  if (newUrl === window.location.pathname + window.location.search + hash) {
    return;
  }
  // The address already holds this surface's state, its keys in another
  // order. That is the state Back or Forward just restored (onUrlPop), and
  // writing it would push a duplicate entry and discard the Forward history.
  // writeUrlState() leaves every other key as it found it, so only this
  // surface's keys can differ.
  if (
    pathname === window.location.pathname &&
    sameOwnedParams(qs, window.location.search, prefix)
  ) {
    return;
  }
  const onlyPaginationChanged =
    prev !== null &&
    prev.q === next.q &&
    prev.sort === next.sort &&
    sameFilters(prev.filters, next.filters) &&
    sameYearRange(prev.yearRange, next.yearRange);

  const entryState: unknown = window.history.state;
  if (prev === null || onlyPaginationChanged) {
    window.history.replaceState(entryState, '', newUrl);
  } else {
    window.history.pushState(entryState, '', newUrl);
  }
}

/**
 * A plain, proxy-free deep copy of `state` — the `prev` that {@link syncToUrl}
 * diffs the next state against.
 *
 * NOT structuredClone: `filters` and `yearRange` arrive as Svelte 5 deep
 * reactive proxies, and structuredClone throws DataCloneError on a proxy.
 */
export function snapshotState(state: SearchState): SearchState {
  return {
    q: state.q,
    page: state.page,
    sort: state.sort,
    filters: Object.fromEntries(Object.entries(state.filters).map(([k, v]) => [k, [...v]])),
    yearRange: state.yearRange ? { ...state.yearRange } : null,
    perPage: state.perPage,
    view: state.view,
  };
}

/**
 * State → URL for one surface: {@link syncToUrl} plus the previous snapshot it
 * needs to choose between pushState and replaceState. Call `push()` from an
 * `$effect` that reads every observable field, so any change lands in the
 * address bar.
 */
export function createUrlSync(
  prefix = '',
  defaultSort: string = FALLBACK_SORT,
): { push(next: SearchState): void; replaceNext(): void } {
  let prev: SearchState | null = null;
  let replace = false;
  return {
    push(next: SearchState): void {
      // A null `prev` is what makes syncToUrl replace rather than push.
      syncToUrl(next, replace ? null : prev, prefix, defaultSort);
      replace = false;
      prev = snapshotState(next);
    },
    /**
     * Write the next change with replaceState: a CORRECTION of the address
     * (a year range clamped to the data, say) rather than a step the reader
     * took, which Back should not have to walk through.
     */
    replaceNext(): void {
      replace = true;
    },
  };
}

/**
 * One history entry per typing burst.
 *
 * Search-as-you-type commits the query 250 ms after each pause, and every
 * commit that changed `q` used to PUSH a history entry — so Back stepped
 * through "tabaski", "tabaski au", "tabaski au Bur" before it left the page.
 * The first commit of a burst still pushes (Back returns to where the reader
 * was before they started typing); the commits after it REPLACE that entry,
 * so it ends up holding the query they settled on. A burst ends on Enter, on
 * leaving the box, on a pick or any other control (the caller says so with
 * `end()`), or after `idleMs` without a commit — a query the reader stopped
 * to read is a step worth going Back to.
 */
export function createTypingBurst(idleMs = 1500): {
  /** A typing commit happened: true when it should replace the current entry. */
  typed(now?: number): boolean;
  end(): void;
} {
  let open = false;
  let last = 0;
  return {
    typed(now = Date.now()): boolean {
      const replace = open && now - last < idleMs;
      open = true;
      last = now;
      return replace;
    },
    end(): void {
      open = false;
    },
  };
}

/**
 * Listen for popstate (back/forward button) and re-hydrate state from URL.
 * Returns a cleanup function suitable for $effect's destructor.
 */
export function onUrlPop(
  handler: (state: SearchState) => void,
  prefix = '',
  defaultSort: string = FALLBACK_SORT,
  card: CardKind = 'content',
): () => void {
  const listener = (): void =>
    handler(readUrlState(window.location.href, prefix, defaultSort, card));
  window.addEventListener('popstate', listener);
  return () => window.removeEventListener('popstate', listener);
}

function sameFilters(a: ActiveFilters, b: ActiveFilters): boolean {
  const ka = Object.keys(a);
  const kb = Object.keys(b);
  if (ka.length !== kb.length) return false;
  for (const k of ka) {
    const va = [...(a[k] ?? [])].sort();
    const vb = [...(b[k] ?? [])].sort();
    if (va.length !== vb.length) return false;
    for (let i = 0; i < va.length; i++) {
      if (va[i] !== vb[i]) return false;
    }
  }
  return true;
}

function clampInt(raw: string | null, min: number, max: number, fallback: number): number {
  const n = Number(raw);
  if (!Number.isFinite(n)) return fallback;
  return Math.max(min, Math.min(max, Math.floor(n)));
}

/**
 * The shape of a facet field name — it goes straight into a Typesense
 * filter_by, so the URL must not smuggle in filter syntax
 * (`f.is_public:=false`). Whether the collection HAS the field is
 * isFacetField's question, asked once legacy names are resolved.
 */
function isValidFieldName(name: string): boolean {
  return /^[a-z][a-z0-9_]{0,40}$/.test(name);
}
