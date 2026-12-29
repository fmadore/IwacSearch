<script lang="ts">
  import type { ActiveFilters, IwacSearchResponse, ViewMode } from '../lib/types';
  import { useI18n } from '../lib/i18nContext';
  import ResultItem from './ResultItem.svelte';
  import Pagination from './Pagination.svelte';

  /**
   * Renders the result list and the numbered pagination bar.
   *
   * The result count + sort dropdown live in App.svelte's toolbar so
   * they sit on the same line and never duplicate. This component
   * focuses on rendering hits and paging through them.
   *
   * Pagination strategy: numbered (1 … 4 [5] 6 … 12  ‹ ›). The earlier
   * "Load more" affordance was scrapped because:
   *   - users couldn't jump to a specific page (e.g. share a deep link
   *     to "page 5 of the Nigeria results"),
   *   - long-running browse sessions accumulated DOM as they paged,
   *   - the URL state already carried `page` for back-button support
   *     but the UI never surfaced the page number. Numbered pagination
   *     finishes that loop.
   *
   * No hits cap: the search request sends no `limit_hits`, so totalPages is
   * computed straight from `found` — every match is reachable. Pagination
   * windows the bar (1 … 4998 [4999] 5000), so a deep result set is fine.
   */

  interface Props {
    response: IwacSearchResponse;
    perPage: number;
    onPageChange: (next: number) => void;
    /** Change the page size. Absent on surfaces that don't own the setting. */
    onPerPageChange?: (next: number) => void;
    /** Currently-active categorical filters — drives the cards' badge state. */
    activeFilters: ActiveFilters;
    /** Toggle a facet from a result-card badge (author, newspaper, type…). */
    onFacetToggle: (field: string, value: string, nextChecked: boolean) => void;
    /** Hide the country chip on cards (single-country scopes). */
    hideCountry?: boolean;
    /** List ledger (default) or image-forward gallery grid. */
    view?: ViewMode;
  }

  const {
    response,
    perPage,
    onPageChange,
    onPerPageChange,
    activeFilters,
    onFacetToggle,
    hideCountry = false,
    view = 'list',
  }: Props = $props();

  const { t } = useI18n();

  const totalPages = $derived(Math.max(1, Math.ceil(response.found / Math.max(1, perPage))));
  const hasActiveFilters = $derived(Object.keys(activeFilters).length > 0);
</script>

<div class="iwac-results">
  {#if response.hits.length === 0}
    <p class="iwac-results__empty">
      {hasActiveFilters ? t('results_empty_list') : t('results_empty_no_filters')}
    </p>
  {:else if view === 'gallery'}
    <!-- An <ol>, like the List ledger. The gallery was a bare <div> of
         <article>s: sighted readers get the extent from the grid, but assistive
         tech was told nothing about how many tiles there were or where one
         ended — on the view that is the browse default. Same markup contract in
         both views; only the geometry differs. -->
    <ol class="iwac-results__gallery">
      {#each response.hits as hit (hit.document.id)}
        <li class="iwac-results__tile">
          <ResultItem {hit} {activeFilters} {onFacetToggle} {hideCountry} layout="gallery" />
        </li>
      {/each}
    </ol>

    <Pagination
      currentPage={response.page}
      {totalPages}
      {onPageChange}
      {onPerPageChange}
      {perPage}
    />
  {:else}
    <ol class="iwac-results__list">
      {#each response.hits as hit (hit.document.id)}
        <li class="iwac-results__item">
          <ResultItem {hit} {activeFilters} {onFacetToggle} {hideCountry} layout="list" />
        </li>
      {/each}
    </ol>

    <Pagination
      currentPage={response.page}
      {totalPages}
      {onPageChange}
      {onPerPageChange}
      {perPage}
    />
  {/if}
</div>

<style>
  .iwac-results {
    display: flex;
    flex-direction: column;
    gap: var(--space-4, 1rem);
  }
  /* Ruled ledger: hairlines between rows, closed top and bottom. */
  .iwac-results__list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0;
    border-block-end: 1px solid var(--border-light, #e2e5e8);
  }
  .iwac-results__item {
    margin: 0;
    border-block-start: 1px solid var(--border-light, #e2e5e8);
  }
  /*
   * Gallery grid: image-forward tiles, no boxy cards. auto-fill keeps tiles a
   * comfortable browsing size and reflows to the column count that fits — wide
   * on desktop, two-up on a phone. Matches ResultSkeleton's gallery geometry.
   */
  .iwac-results__gallery {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr));
    gap: var(--space-6, 1.5rem);
  }
  .iwac-results__tile {
    margin: 0;
    /* The <li> is now the grid item; let its card fill it so rows stay even. */
    display: flex;
  }
  .iwac-results__tile > :global(.iwac-card) {
    flex: 1 1 auto;
    min-width: 0;
  }
  @media (max-width: 599px) {
    .iwac-results__gallery {
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: var(--space-4, 1rem);
    }
  }
  .iwac-results__empty {
    color: var(--ink-subtle, #5a5e63);
    padding: var(--space-4, 1rem);
    background: var(--surface-sunken, #f4f1ef);
    border-radius: var(--radius-md, 0);
    margin: 0;
  }
</style>
