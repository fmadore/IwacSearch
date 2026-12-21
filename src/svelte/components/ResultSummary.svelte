<script lang="ts">
  /**
   * Persistent result-summary strip — the orientation line above the results,
   * on every viewport (design review §02). Reads as one sentence:
   *
   *   1,284 results in [Country: Burkina Faso ×] [Year: 1989 – 2010 ×]  Clear all   …  sorted by Newest
   *
   * Closed by a 2px ink rule, tying it to the section-head grammar and the
   * IwacVisualizations KPI "almanac" figures. The active-filter chips are
   * removable inline, so on a phone — where the FacetPanel hides behind the
   * drawer — this doubles as the filter readout: after applying filters and
   * closing the drawer, the screen still says what's being looked at.
   *
   * Chips come from the shared deriveActiveChips() so this can never disagree
   * with the FacetPanel sidebar or the empty state about the active scope.
   */
  import type { ActiveFilters, YearRange } from '../lib/types';
  import { sortOptions } from '../lib/i18n';
  import { useI18n } from '../lib/i18nContext';
  import { deriveActiveChips, type ActiveFilterChip } from '../lib/filterChips';
  import type { YearBounds } from '../lib/yearBounds';
  import FilterChip from './FilterChip.svelte';
  import { refocus } from '../lib/refocus';

  interface Props {
    found: number;
    searchTimeMs: number;
    filters: ActiveFilters;
    yearRange: YearRange | null;
    /** The slider's bounds, so an open-ended year chip names the same ends. */
    yearBounds?: YearBounds;
    sort: string;
    /** Remove one chip (the parent decides facet-toggle vs year-clear). */
    onRemoveChip: (chip: ActiveFilterChip) => void;
    onClearAll: () => void;
    /**
     * True when the set below is the vector leg's near-neighbours, shown
     * because the reader opted in after a query the keyword leg didn't match.
     * The count is then not a count of results, and must not say it is.
     */
    semantic?: boolean;
  }

  const {
    found,
    searchTimeMs,
    filters,
    yearRange,
    yearBounds,
    sort,
    onRemoveChip,
    onClearAll,
    semantic = false,
  }: Props = $props();

  const { locale, card, t, tp, formatNumber } = useI18n();

  const chips = $derived(
    deriveActiveChips({ selected: filters, yearRange, yearBounds, locale, t }),
  );
  const hasChips = $derived(chips.length > 0);

  /**
   * Where focus goes after a chip removes itself.
   *
   * The chip IS the button, so removing a filter destroys the focused element
   * and focus fell to <body> — the next Tab restarted at the top of the
   * document, which on this surface is ~100 stops from where the reader was.
   * Land on the chip that took its place, else the last one, else the strip's
   * own container (a real landmark with a name), so the reader stays put.
   */
  let stripEl: HTMLElement | null = $state(null);
  let chipsEl: HTMLElement | null = $state(null);

  function handleRemove(chip: ActiveFilterChip, index: number): void {
    onRemoveChip(chip);
    void refocus(() => {
      const buttons = chipsEl?.querySelectorAll<HTMLElement>('.iwac-chip');
      return buttons?.length ? buttons[Math.min(index, buttons.length - 1)] : null;
    }, stripEl);
  }

  function handleClearAll(): void {
    onClearAll();
    void refocus(stripEl);
  }

  // Human label for the active sort (e.g. "Newest first"); empty if the value
  // isn't in this surface's option set, in which case the readout is hidden.
  const sortLabel = $derived(sortOptions(locale, card).find((o) => o.value === sort)?.label ?? '');
</script>

<!--
  NOT a live region any more. It was the surface's only one, and a bad one:
  being inside `{#if response}` it was destroyed for every skeleton and
  re-created already populated, which announces nothing — while the ms figure
  changing on an otherwise identical search re-read all 78 characters aloud.
  App.svelte now owns one persistent, debounced region; this is just the
  visible strip.
-->
<section class="iwac-summary" aria-label={t('active_filters')} bind:this={stripEl} tabindex="-1">
  <div class="iwac-summary__line">
    <span class="iwac-summary__count-block">
      <span class="iwac-summary__count">{formatNumber(found)}</span>
      <span class="iwac-summary__count-label">
        {semantic ? tp('semantic_result', found) : tp('result', found)}
      </span>
      {#if searchTimeMs > 0}
        <span class="iwac-summary__timing">· {formatNumber(searchTimeMs)} ms</span>
      {/if}
      {#if hasChips}<span class="iwac-summary__in">{t('results_in_scope')}</span>{/if}
    </span>

    {#if hasChips}
      <ul class="iwac-summary__chips" bind:this={chipsEl}>
        {#each chips as chip, i (chip.field + '|' + chip.value)}
          <li>
            <FilterChip {chip} onRemove={(c) => handleRemove(c, i)} />
          </li>
        {/each}
      </ul>
      <button type="button" class="iwac-summary__clear" onclick={handleClearAll}>
        {t('clear_all')}
      </button>
    {/if}

    {#if sortLabel}
      <span class="iwac-summary__sort">
        {t('sorted_by')}
        <span class="iwac-summary__sort-value">{sortLabel}</span>
      </span>
    {/if}
  </div>
</section>

<style>
  .iwac-summary {
    /* 2px ink rule underneath — the section-head grammar (h1.title, footer top,
       KPI figures). The strip itself is transparent: chips carry their own
       outline, no block-level wash. */
    border-block-end: 2px solid var(--ink-strong, #05070c);
    padding-block-end: var(--space-2, 0.5rem);
  }
  /* Focused only programmatically (last chip removed). A ring around the whole
     strip would say nothing about where the next Tab goes; :focus-visible is
     untouched, so a keyboard user who lands here still sees one. */
  .iwac-summary:focus:not(:focus-visible) {
    outline: none;
  }
  .iwac-summary__line {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: var(--space-1, 0.25rem) var(--space-2, 0.5rem);
  }
  .iwac-summary__count-block {
    display: inline-flex;
    align-items: baseline;
    gap: 0.375rem;
    color: var(--muted, #66696e);
    font-size: var(--text-sm, 0.9375rem);
    font-variant-numeric: tabular-nums;
  }
  .iwac-summary__count {
    color: var(--ink-strong, #05070c);
    /* Ledger numeral: display serif, lining figures, display tracking. */
    font-family: var(
      --font-headings,
      'Besley',
      'Source Serif 4',
      Georgia,
      'Times New Roman',
      serif
    );
    font-size: var(--text-xl, 1.5rem);
    /* 800, not 700: the theme loads Besley at 500/600/800 only, so a 700
       has always rendered as 800 — saying so keeps the sheet honest, and the
       token guard's font-weight rule refuses the 700. */
    font-weight: 800;
    line-height: 1;
    /* Lining, NOT tabular — and the tabular-nums above is inherited, so it
       has to be cleared here explicitly. Besley's `tnum` zero is frozen at a
       55-unit advance on every weight while 1-9 track the weight axis (66 at
       700), so a tabular zero renders 17% narrow and reads as un-bolded
       ("4 100"). font-feature-settings because the theme's body sets an
       inherited "onum"/"pnum" that outranks font-variant-numeric. */
    font-variant-numeric: normal;
    font-feature-settings:
      'kern' 1,
      'liga' 1,
      'lnum' 1;
    letter-spacing: var(--tracking-display, -0.01em);
  }
  .iwac-summary__count-label {
    font-weight: 500;
  }
  .iwac-summary__timing {
    color: var(--muted, #66696e);
    font-size: var(--text-xs, 0.8125rem);
    white-space: nowrap;
  }
  .iwac-summary__in {
    color: var(--muted, #66696e);
    font-weight: 500;
  }
  /* A list for assistive tech, a run of chips for the eye. This reset left
     with the chip styles when FilterChip was extracted (7540821), and the
     theme's base `ul` rules took over: a 2rem indent, a 1.5rem bottom margin
     and a primary ::marker bullet in front of every chip, and the margin pushed
     the sort readout onto a line of its own. */
  .iwac-summary__chips {
    list-style: none;
    margin: 0;
    padding: 0;
    display: inline-flex;
    flex-wrap: wrap;
    gap: var(--space-1, 0.25rem);
  }
  .iwac-summary__chips li {
    margin: 0;
  }

  /*
   * Removable scope chip — outlined in primary (current state), value in ink.
   * Same vocabulary as the FacetPanel chips so the two read as one system
   * (FilterChip.svelte); the clear link below resets the base button to text.
   */

  .iwac-summary__clear {
    background: none;
    border: none;
    box-shadow: none;
    padding: 0;
    color: var(--primary-hover, #132278);
    cursor: pointer;
    font: inherit;
    font-size: var(--text-xs, 0.8125rem);
    font-weight: 500;
    text-decoration: underline;
    text-underline-offset: 2px;
  }
  .iwac-summary__clear:hover:not(:disabled) {
    background: none;
    color: var(--primary-hover, #132278);
  }
  .iwac-summary__clear:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }

  .iwac-summary__sort {
    /* Pushed to the end of the line — the dateline-style tail of the sentence. */
    margin-inline-start: auto;
    color: var(--muted, #66696e);
    font-size: var(--text-xs, 0.8125rem);
    white-space: nowrap;
  }
  .iwac-summary__sort-value {
    color: var(--ink-strong, #05070c);
    font-weight: 600;
  }

  @media (max-width: 767px) {
    /* Let the sort readout sit under the count/chips rather than be squeezed. */
    .iwac-summary__sort {
      margin-inline-start: 0;
    }
  }
</style>
