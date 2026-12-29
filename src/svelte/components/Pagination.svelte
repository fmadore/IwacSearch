<script lang="ts">
  /**
   * Numbered pagination bar.
   *
   *   ‹ Prev   1 … 4 [5] 6 … 12   Next ›
   *
   * Wired to App.svelte's `page` state. Click → `onPageChange(next)`,
   * which the parent uses to update its `page` $state and trigger a
   * fresh search via the existing reactive effect. The parent also
   * scrolls back to the top of the results column so page 5 lands
   * starting at the first result, not partway through page 4.
   *
   * Renders nothing when there's only one page — pagination on a
   * single-page result set is just visual noise.
   */

  import { useI18n } from '../lib/i18nContext';
  import { pageWindow } from '../lib/pageWindow';
  import { PAGE_SIZES } from '../lib/urlState';
  import Icon from './Icon.svelte';

  interface Props {
    currentPage: number;
    totalPages: number;
    onPageChange: (next: number) => void;
    /**
     * Results per page, and the handler that changes it. Omitted on surfaces
     * that don't own the setting (the federated union tabs), where the bar
     * renders exactly as before.
     */
    perPage?: number;
    onPerPageChange?: (next: number) => void;
  }

  const { currentPage, totalPages, onPageChange, perPage, onPerPageChange }: Props = $props();

  const { t, formatNumber } = useI18n();
  // Unique per mount: several search blocks can share one page, and a
  // duplicated `for`/`id` pair points every label at the first control.
  const uid = $props.id();

  const items = $derived(pageWindow(currentPage, totalPages));
  const hasPrev = $derived(currentPage > 1);
  const hasNext = $derived(currentPage < totalPages);

  function go(n: number): void {
    if (n < 1 || n > totalPages || n === currentPage) return;
    onPageChange(n);
  }

  /**
   * ── Deep sets need more than a window ────────────────────────────────
   *
   * 16,544 results at ten a page is 1,655 pages, and the windowed bar
   * (1 … 4 [5] 6 … 1655) offers exactly four of them plus the two ends. Two
   * controls close that gap, and both belong HERE rather than in the toolbar:
   * the pager is where the reader learns how deep the set is.
   *
   *   - a page-size select, so 1,655 pages can become 331;
   *   - a jump box, shown only once the window actually elides pages
   *     (> 7 of them), so a shallow set keeps the bar it already had.
   */
  const showJump = $derived(totalPages > 7);
  /**
   * The offered sizes plus whatever this surface is configured with — a page
   * block's admin may set any 1–50, and a select that cannot show the current
   * value would silently change it the moment the reader touched it.
   */
  const sizeOptions = $derived(
    perPage === undefined
      ? []
      : Array.from(new Set([...PAGE_SIZES, perPage])).sort((a, b) => a - b),
  );

  // `bind:value` on a number input yields a number, or null while the field
  // is empty (or holds something the browser could not read as a number).
  let jumpValue = $state<number | string | null>(null);
  function submitJump(e: SubmitEvent): void {
    e.preventDefault();
    // An empty field is "no page asked for", not page 0: Number('') and
    // Number(null) are both 0, which the clamp below turned into page 1.
    const raw = jumpValue === null ? '' : String(jumpValue).trim();
    if (raw === '') return;
    const n = Number(raw);
    if (!Number.isFinite(n)) return;
    jumpValue = null;
    go(Math.max(1, Math.min(totalPages, Math.trunc(n))));
  }
</script>

{#if totalPages > 1}
  <nav class="iwac-pager" aria-label={t('results_pagination')}>
    <button
      type="button"
      class="iwac-pager__nav"
      disabled={!hasPrev}
      onclick={() => go(currentPage - 1)}
      aria-label={t('previous_page')}
    >
      <span aria-hidden="true"><Icon name="chevron-left" /></span>
      <span class="iwac-pager__nav-label">{t('prev')}</span>
    </button>

    <ol class="iwac-pager__list">
      {#each items as it, i (i + ':' + it)}
        <li class="iwac-pager__item">
          {#if it === 'gap'}
            <span class="iwac-pager__gap" aria-hidden="true">…</span>
          {:else}
            <button
              type="button"
              class={['iwac-pager__page', { 'is-current': it === currentPage }]}
              aria-current={it === currentPage ? 'page' : undefined}
              aria-label={t('page_n', { n: formatNumber(it) })}
              onclick={() => go(it)}
            >
              {formatNumber(it)}
            </button>
          {/if}
        </li>
      {/each}
    </ol>

    <button
      type="button"
      class="iwac-pager__nav"
      disabled={!hasNext}
      onclick={() => go(currentPage + 1)}
      aria-label={t('next_page')}
    >
      <span class="iwac-pager__nav-label">{t('next')}</span>
      <span aria-hidden="true"><Icon name="chevron-right" /></span>
    </button>
  </nav>

  <!-- The size picker needs onPerPageChange too: without it, a row with
       neither control rendered empty, padding and all. -->
  {#if showJump || (sizeOptions.length > 1 && onPerPageChange)}
    <div class="iwac-pager__tools">
      {#if showJump}
        <form class="iwac-pager__jump" onsubmit={submitJump}>
          <label class="iwac-pager__jump-label" for="{uid}-jump">{t('jump_to_page')}</label>
          <input
            id="{uid}-jump"
            class="iwac-pager__jump-input"
            type="number"
            inputmode="numeric"
            min="1"
            max={totalPages}
            placeholder={String(currentPage)}
            bind:value={jumpValue}
          />
          <span class="iwac-pager__jump-total">
            {t('jump_of_total', { total: formatNumber(totalPages) })}
          </span>
          <button type="submit" class="iwac-pager__jump-go iwac-quiet-btn">{t('jump_go')}</button>
        </form>
      {/if}
      {#if sizeOptions.length > 1 && onPerPageChange}
        <div class="iwac-pager__size">
          <label class="iwac-pager__size-label" for="{uid}-size">{t('per_page_label')}</label>
          <select
            id="{uid}-size"
            class="iwac-pager__size-select"
            value={perPage}
            onchange={(e) => onPerPageChange(Number(e.currentTarget.value))}
          >
            {#each sizeOptions as n (n)}
              <option value={n}>{t('per_page_n', { n })}</option>
            {/each}
          </select>
        </div>
      {/if}
    </div>
  {/if}
{/if}

<style>
  .iwac-pager {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--space-2, 0.5rem);
    flex-wrap: wrap;
    padding-block: var(--space-4, 1rem);
  }
  .iwac-pager__list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    align-items: center;
    gap: var(--space-1, 0.25rem);
  }
  .iwac-pager__item {
    margin: 0;
  }
  .iwac-pager__page,
  .iwac-pager__nav {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: var(--space-1, 0.25rem);
    /* Explicit, because the current page carries a 2px border where the rest
       carry 1px and the row must not step up by a pixel around it. */
    box-sizing: border-box;
    min-width: var(--size-control-md, 2.5rem);
    height: var(--size-control-md, 2.5rem);
    padding-inline: var(--space-2, 0.5rem);
    background: var(--surface, #fdfcfb);
    color: var(--ink, #13161c);
    border: 1px solid var(--border, #ced1d6);
    border-radius: var(--radius-md, 0);
    box-shadow: none;
    font: inherit;
    font-size: var(--text-sm, 0.9375rem);
    font-variant-numeric: tabular-nums;
    cursor: pointer;
    transition:
      border-color var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1)),
      background var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1)),
      color var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1));
  }
  .iwac-pager__page:hover:not(.is-current),
  .iwac-pager__nav:hover:not(:disabled) {
    background: var(--surface, #fdfcfb);
    border-color: var(--primary, #18298d);
    color: var(--primary-hover, #132278);
  }
  .iwac-pager__page:focus-visible,
  .iwac-pager__nav:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
  .iwac-pager__page.is-current {
    /*
     * Outlined, not filled. Under the old orange a --primary fill with a
     * --white label measured 3.23:1 in dark mode, where --primary is lighter;
     * --ink-on-primary has since fixed the label, but the page number stays
     * ruled rather than filled: the theme spends its one filled control on
     * the primary action, not on pager state. A 2px brand border under an ink-strong bold numeral reads as
     * "you are here" at 15.7:1 light and ~16:1 dark, and matches the
     * ViewToggle's ruled current-state grammar.
     */
    background: var(--surface, #fdfcfb);
    border-color: var(--primary, #18298d);
    border-width: 2px;
    color: var(--ink-strong, #05070c);
    /* NO `box-shadow: none` here. It used to sit after the :focus-visible rule
       at equal specificity (class + pseudo-class are both 0,2,0), so it won
       on source order and the CURRENT page was the one control on the surface
       with no focus indicator at all — an outright 2.4.7 failure. It was also
       redundant: it dated from the theme's old loud-<button> base, and since
       2.10 a bare button carries no shadow. The base .iwac-pager__page rule
       already sets `box-shadow: none`, which keeps the UNFOCUSED current page
       ring-free at lower specificity while :focus-visible still wins. */
    transform: none;
    font-weight: 600;
    cursor: default;
  }
  .iwac-pager__nav {
    padding-inline: var(--space-4, 1rem);
  }
  .iwac-pager__nav:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }
  .iwac-pager__nav-label {
    font-weight: 500;
  }
  .iwac-pager__gap {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 1.5rem;
    color: var(--ink-subtle, #5a5e63);
    font-size: var(--text-sm, 0.9375rem);
  }

  /*
   * Below the bar, quieter than it: a dateline-weight row of two utilities,
   * not a second navigation. Both read as running text with an inset field —
   * "Go to page [   ] of 1,655" — so the pager keeps one visual centre.
   */
  .iwac-pager__tools {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;
    gap: var(--space-2, 0.5rem) var(--space-6, 1.5rem);
    padding-block-end: var(--space-4, 1rem);
    color: var(--ink-subtle, #5a5e63);
    font-size: var(--text-xs, 0.8125rem);
  }
  .iwac-pager__jump,
  .iwac-pager__size {
    display: inline-flex;
    flex-wrap: wrap;
    justify-content: center;
    align-items: center;
    gap: var(--space-1, 0.25rem);
  }
  .iwac-pager__jump-input {
    /* Theme global field rule adds margin-bottom and block padding — this
       row owns its rhythm and keeps the value centred in the 36px box. */
    margin: 0;
    box-sizing: border-box;
    width: 5rem;
    height: var(--size-control-sm, 2.25rem);
    padding-block: 0;
    padding-inline: var(--space-2, 0.5rem);
    background: var(--surface, #fdfcfb);
    color: var(--ink, #13161c);
    border: 1px solid var(--border, #ced1d6);
    border-radius: var(--radius-md, 0);
    box-shadow: none;
    font: inherit;
    font-size: var(--text-sm, 0.9375rem);
    font-variant-numeric: tabular-nums;
  }
  /* box-shadow: the theme's input:focus-visible ring (0,2,1) beat the base
     rule's reset; the outline is the one indicator. */
  .iwac-pager__jump-input:focus {
    border-color: var(--primary, #18298d);
    box-shadow: none;
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
  /* A SUBMIT control, which the theme paints filled-and-glowing ("the loud
     one opts in" — submit opts in implicitly). This is a utility beside a
     pager, not the page's primary action: it is the module's quiet control
     (.iwac-quiet-btn), whose rules outrank the theme's submit treatment. */
  .iwac-pager__jump-go {
    height: var(--size-control-sm, 2.25rem);
  }
  .iwac-pager__size-select:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
  .iwac-pager__jump-total {
    font-variant-numeric: tabular-nums;
  }
  .iwac-pager__size-select {
    margin: 0;
    box-sizing: border-box;
    /* The theme's select rule sets `width: 100%`, vertical padding
       (`--space-2`), the end padding and the caret (a background-image):
       keep the last two, drop the block padding so the label sits centred
       in the 36px control, and set only the start padding and background
       colour here. */
    width: auto;
    height: var(--size-control-sm, 2.25rem);
    padding-block: 0;
    padding-inline-start: var(--space-2, 0.5rem);
    background-color: var(--surface, #fdfcfb);
    color: var(--ink, #13161c);
    border: 1px solid var(--border, #ced1d6);
    border-radius: var(--radius-md, 0);
    box-shadow: none;
    font: inherit;
    font-size: var(--text-sm, 0.9375rem);
    cursor: pointer;
  }
  /* The visible labels ARE the accessible names; nothing is hidden here — a
     select whose only name is a placeholder option is a select you have to
     open to understand. */
  .iwac-pager__jump-label,
  .iwac-pager__size-label {
    color: var(--ink-subtle, #5a5e63);
  }

  @media (max-width: 767px) {
    .iwac-pager__page,
    .iwac-pager__nav {
      min-width: var(--size-control-lg, 2.75rem);
      height: var(--size-control-lg, 2.75rem);
    }
    .iwac-pager__jump-input,
    .iwac-pager__jump-go,
    .iwac-pager__size-select {
      height: var(--size-control-lg, 2.75rem);
    }
  }

  @media (max-width: 599px) {
    /* Hide "Previous"/"Next" word labels on tiny screens — chevrons keep
       the meaning, and the row stops wrapping awkwardly. */
    .iwac-pager__nav-label {
      display: none;
    }
    .iwac-pager__nav {
      padding-inline: var(--space-2, 0.5rem);
    }
    .iwac-pager__gap {
      min-width: 1rem;
    }
  }
</style>
