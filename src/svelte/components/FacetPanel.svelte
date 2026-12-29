<script module lang="ts">
  // Per-instance counter so the sentiment group's body id is page-unique
  // (multiple search surfaces can render a panel each).
  let panelUid = 0;
  function nextSentimentBodyId(): string {
    return `iwac-sentiment-body-${++panelUid}`;
  }
</script>

<script lang="ts">
  import type {
    ActiveFilters,
    IwacFacet,
    IwacFacetCount,
    YearBucket,
    YearRange,
  } from '../lib/types';
  import { SENTIMENT_FIELDS, NUMERIC_FACET_FIELDS } from '../lib/i18n';
  import { useI18n } from '../lib/i18nContext';
  import { deriveActiveChips } from '../lib/filterChips';
  import { DEFAULT_YEAR_MIN, defaultYearMax, type YearBounds } from '../lib/yearBounds';
  import FacetGroup from './FacetGroup.svelte';
  import DateRangeSlider from './DateRangeSlider.svelte';
  import FilterChip from './FilterChip.svelte';
  import Icon from './Icon.svelte';
  import { refocus } from '../lib/refocus';
  import { headingLevel } from '../lib/headings';

  /**
   * Filters sidebar.
   *
   *   FILTERS                     Clear all
   *   ──────────────────────────────────────
   *   [Burkina Faso ✕] [Niger ✕]            (the phone's drawer only)
   *   ──────────────────────────────────────
   *   Year
   *     1989 ── 2010
   *   ──────────────────────────────────────
   *   Country                              ▾
   *     ☐ Burkina Faso  1,234
   *     ☐ Côte d'Ivoire   892
   *     …
   *
   * Visual choices:
   *   - No outer card frame. The sidebar lives inside the page layout
   *     and getting a border AND background here meant we had a card
   *     inside a card inside a card (the search block root, then the
   *     facet panel, then each facet group). The new design keeps the
   *     column transparent and uses thin section dividers for rhythm.
   *   - The "Filters" eyebrow + Clear all sit at the very top so the
   *     whole panel always announces what it is, even when no filters
   *     are active yet.
   *
   * Order of facet groups = bootstrap.prominent_facets order, so the
   * block admin owns the order and we render whatever they picked. A facet
   * with no value in the current results and nothing selected is left out: a
   * search that found nothing used to leave a column of "No values".
   */

  interface Props {
    facets: IwacFacet[];
    selected: ActiveFilters;
    yearRange: YearRange | null;
    /**
     * Year slider bounds — the surface's data span, resolved by App
     * (lib/yearBounds.ts). The default is only the pre-span fallback.
     */
    yearBounds?: YearBounds;
    /** Per-year document counts, drawn as a mini histogram on the slider. */
    distribution?: YearBucket[];
    /** Schema field name → display label override (rare). */
    labels?: Record<string, string>;
    onToggle: (field: string, value: string, nextChecked: boolean) => void;
    onClearAll: () => void;
    onYearRangeChange: (next: YearRange | null) => void;
    /**
     * Search a facet field's values server-side (beyond the top-N the main
     * response carries). Passed straight to each FacetGroup; when absent, the
     * group falls back to filtering its loaded values client-side only.
     */
    onFacetSearch?: (field: string, text: string) => Promise<IwacFacetCount[]>;
    /**
     * List the active filters at the top: in the drawer, which covers the
     * result summary, and after an error, when there is none. Beside the
     * summary, the same chips stood on screen twice.
     */
    showActive?: boolean;
  }

  const {
    facets,
    selected,
    yearRange,
    yearBounds = { min: DEFAULT_YEAR_MIN, max: defaultYearMax() },
    distribution = [],
    labels,
    onToggle,
    onClearAll,
    onYearRangeChange,
    onFacetSearch,
    showActive = false,
  }: Props = $props();

  const { locale, t } = useI18n();

  // "Filters" at the surface's own level, the sentiment group one below it
  // (lib/headings.ts): under a titled block, h3 and 4 rather than beside it.
  const level = headingLevel();

  // Active-filter chips come from the shared deriveActiveChips() so the sidebar,
  // the result-summary strip and the empty state can never disagree about scope.
  const activeChips = $derived(
    deriveActiveChips({ selected, yearRange, locale, t, yearBounds, labels }),
  );

  const hasActive = $derived(activeChips.length > 0);

  // Sentiment facets (polarity / centrality / subjectivity) collapse into
  // one parent group so they open and close together; everything else
  // renders as a flat list of facet groups. Order within each bucket is
  // preserved from the prominent_facets list the server sent.
  const usableFacets = $derived(
    facets.filter((f) => f.counts.length > 0 || (selected[f.field_name]?.length ?? 0) > 0),
  );
  const regularFacets = $derived(usableFacets.filter((f) => !SENTIMENT_FIELDS.has(f.field_name)));
  const sentimentFacets = $derived(usableFacets.filter((f) => SENTIMENT_FIELDS.has(f.field_name)));
  let sentimentOpen = $state(false);
  const sentimentBodyId = nextSentimentBodyId();
  const sentimentActiveCount = $derived(
    sentimentFacets.reduce((n, f) => n + (selected[f.field_name]?.length ?? 0), 0),
  );

  let panelEl: HTMLElement | null = $state(null);

  /** The first control left in the panel — where focus goes when its own control vanished. */
  function firstControl(): HTMLElement | null {
    return panelEl?.querySelector<HTMLElement>('button, input, [tabindex="0"]') ?? null;
  }

  function handleChipClick(
    chip: { field: string; kind: 'facet' | 'year'; value: string },
    index: number,
  ): void {
    if (chip.kind === 'year') {
      onYearRangeChange(null);
    } else {
      onToggle(chip.field, chip.value, false);
    }
    // The chip removed itself: the one that took its place, else the last,
    // else the panel's first control (same rule as ResultSummary's strip).
    void refocus(() => {
      const chips = panelEl?.querySelectorAll<HTMLElement>('.iwac-facets__chips .iwac-chip');
      return chips?.length ? chips[Math.min(index, chips.length - 1)] : null;
    }, firstControl);
  }

  function handleClearAll(): void {
    onClearAll();
    void refocus(firstControl);
  }
</script>

<!-- A div, not an <aside>: the panel is rendered INTO the page's filter
     landmark (App's sticky column) or the Drawer dialog, and an aside of its
     own nested a second "Filters" landmark inside the first. -->
<div class="iwac-facets" bind:this={panelEl}>
  <header class="iwac-facets__header">
    {#if level === 3}
      <h3 class="iwac-facets__heading">{t('filters')}</h3>
    {:else}
      <h2 class="iwac-facets__heading">{t('filters')}</h2>
    {/if}
    {#if hasActive}
      <button type="button" class="iwac-facets__clear-all" onclick={handleClearAll}>
        {t('clear_all')}
      </button>
    {/if}
  </header>

  {#if showActive && hasActive}
    <!-- Not a named region: the summary strip is the page's one "Active
         filters" region; here the list names itself. -->
    <div class="iwac-facets__section iwac-facets__section--active">
      <ul class="iwac-facets__chips" aria-label={t('active_filters')}>
        {#each activeChips as chip, i (chip.field + '|' + chip.value)}
          <li>
            <FilterChip {chip} onRemove={(c) => handleChipClick(c, i)} />
          </li>
        {/each}
      </ul>
    </div>
  {/if}

  <!-- The slider labels its own group; a named section around it was a
       second region for the same control. -->
  <div class="iwac-facets__section iwac-facets__section--year">
    <DateRangeSlider
      value={yearRange}
      min={yearBounds.min}
      max={yearBounds.max}
      {distribution}
      onChange={onYearRangeChange}
    />
  </div>

  {#if facets.length === 0}
    <p class="iwac-facets__empty">{t('search_to_see_options')}</p>
  {:else}
    <div class="iwac-facets__groups">
      {#each regularFacets as f (f.field_name)}
        <FacetGroup
          field={f.field_name}
          counts={f.counts}
          totalValues={f.stats?.total_values}
          selected={selected[f.field_name] ?? []}
          label={labels?.[f.field_name]}
          {onToggle}
          {onFacetSearch}
        />
      {/each}

      {#if sentimentFacets.length > 0}
        <section class={['iwac-facets__group', { 'iwac-facets__group--open': sentimentOpen }]}>
          <!-- role=heading, like FacetGroup's: the button inside resets the
               font, so no heading element's own styles ever showed here. -->
          <div class="iwac-facets__group-h" role="heading" aria-level={level + 1}>
            <button
              type="button"
              class="iwac-facets__group-heading"
              aria-expanded={sentimentOpen}
              aria-controls={sentimentOpen ? sentimentBodyId : undefined}
              onclick={() => (sentimentOpen = !sentimentOpen)}
            >
              <span class="iwac-facets__group-label">{t('sentiment')}</span>
              {#if sentimentActiveCount > 0}
                <span class="iwac-facets__group-count">{sentimentActiveCount}</span>
              {/if}
              <span class="iwac-facets__group-chevron" aria-hidden="true">
                <Icon name={sentimentOpen ? 'chevron-down' : 'chevron-right'} />
              </span>
            </button>
          </div>
          {#if sentimentOpen}
            <div class="iwac-facets__group-body" id={sentimentBodyId}>
              {#each sentimentFacets as f (f.field_name)}
                <FacetGroup
                  field={f.field_name}
                  counts={f.counts}
                  totalValues={f.stats?.total_values}
                  selected={selected[f.field_name] ?? []}
                  label={labels?.[f.field_name]}
                  sortMode={NUMERIC_FACET_FIELDS.has(f.field_name) ? 'value-asc' : 'count'}
                  nested
                  {onToggle}
                  {onFacetSearch}
                />
              {/each}
            </div>
          {/if}
        </section>
      {/if}
    </div>
  {/if}
</div>

<style>
  .iwac-facets {
    /* No background, no outer border — the sidebar is a transparent
       column. Section dividers carry the rhythm; nested-card stacking
       is gone. */
    display: flex;
    flex-direction: column;
    gap: 0;
  }
  .iwac-facets__header {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: var(--space-2, 0.5rem);
    padding-block: var(--space-1, 0.25rem) var(--space-2, 0.5rem);
    border-bottom: 1px solid var(--border, #ced1d6);
  }
  /* Sentence case, untracked: tracked capitals are rationed to the theme's
     nav strip and the result datelines (IWAC-theme 2.33 stance). */
  .iwac-facets__heading {
    margin: 0;
    font-size: var(--text-base, 1.0625rem);
    /* Besley loads 500, 600 and 800: a 700 was the browser's pick. */
    font-weight: 600;
    color: var(--ink-strong, #05070c);
  }
  .iwac-facets__clear-all {
    background: none;
    border: none;
    box-shadow: none;
    color: var(--primary-hover, #132278);
    cursor: pointer;
    font-size: var(--text-xs, 0.8125rem);
    font-weight: 500;
    padding: 0;
  }
  .iwac-facets__clear-all:hover:not(:disabled) {
    background: none;
    color: var(--primary-hover, #132278);
    text-decoration: underline;
    text-underline-offset: 2px;
  }
  .iwac-facets__clear-all:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }

  .iwac-facets__section {
    padding-block: var(--space-4, 1rem);
    border-bottom: 1px solid var(--border-light, #e2e5e8);
  }
  .iwac-facets__section--year {
    border-bottom: none;
  }
  .iwac-facets__section--active {
    /* The chips themselves carry the active state (primary dot + border);
       the old block-level orange wash made the whole corner shout. */
    padding-block-start: var(--space-2, 0.5rem);
  }
  /* Same reset as the summary strip's chip list, lost in the same FilterChip
     extraction: left to the theme's base `ul` rules, each chip sat behind a
     primary bullet on a 2rem indent. */
  .iwac-facets__chips {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-1, 0.25rem);
  }
  .iwac-facets__chips li {
    margin: 0;
  }

  .iwac-facets__groups {
    display: flex;
    flex-direction: column;
  }

  /*
   * Sentiment parent group — wraps the polarity / centrality /
   * subjectivity sub-facets so they collapse together. Heading mirrors
   * the FacetGroup eyebrow, so it resets the border, padding and background
   * of the theme's base <button>, which is otherwise quiet (IWAC-theme 2.10+).
   */
  .iwac-facets__group {
    padding-block: var(--space-4, 1rem);
    border-bottom: 1px solid var(--border-light, #e2e5e8);
  }
  .iwac-facets__group:last-child {
    border-bottom: none;
  }
  .iwac-facets__group-heading {
    display: flex;
    align-items: center;
    gap: var(--space-1, 0.25rem);
    width: 100%;
    padding: 0;
    background: none;
    border: none;
    box-shadow: none;
    cursor: pointer;
    font: inherit;
    color: var(--ink-strong, #05070c);
    font-size: var(--text-sm, 0.9375rem);
    font-weight: 600;
    text-align: start;
    transition: color var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1));
  }
  .iwac-facets__group-heading:hover:not(:disabled) {
    color: var(--primary-hover, #132278);
    background: none;
  }
  .iwac-facets__group-heading:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
  .iwac-facets__group-label {
    flex: 1;
  }
  .iwac-facets__group-h {
    margin: 0;
    font: inherit;
    letter-spacing: normal;
  }
  .iwac-facets__group-count {
    color: var(--primary-hover, #132278);
    font-size: var(--text-xs, 0.8125rem);
    font-weight: 700;
    font-variant-numeric: tabular-nums;
  }
  .iwac-facets__group-chevron {
    display: inline-flex;
    align-items: center;
    color: var(--ink-subtle, #5a5e63);
    font-size: var(--text-xs, 0.8125rem);
  }
  .iwac-facets__group-body {
    margin-block-start: var(--space-1, 0.25rem);
    padding-inline-start: var(--space-4, 1rem);
    /* Indentation alone groups the sub-facets; no accent rail. */
  }
  /* Tighten the nested sub-facets; the parent owns the section rhythm. */
  .iwac-facets__group-body :global(.iwac-facet) {
    padding-block: var(--space-2, 0.5rem);
  }
  .iwac-facets__group-body :global(.iwac-facet:first-child) {
    padding-block-start: var(--space-1, 0.25rem);
  }

  .iwac-facets__empty {
    padding-block: var(--space-4, 1rem);
    color: var(--ink-subtle, #5a5e63);
    font-size: var(--text-sm, 0.9375rem);
    margin: 0;
  }

  @media (max-width: 767px) {
    .iwac-facets__clear-all {
      display: inline-flex;
      align-items: center;
      min-height: var(--size-control-lg, 2.75rem);
      padding-inline: var(--space-2, 0.5rem);
    }
    .iwac-facets__group-heading {
      min-height: var(--size-control-lg, 2.75rem);
    }
  }
</style>
