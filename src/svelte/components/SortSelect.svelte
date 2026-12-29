<script lang="ts">
  /**
   * Sort dropdown — sits at the top-right of the results column.
   *
   * Options + labels come from the locale-aware sortOptions() helper, so
   * adding a new sort order is one line in lib/i18n.ts.
   */
  import { sortOptions } from '../lib/i18n';
  import { useI18n } from '../lib/i18nContext';

  interface Props {
    value: string;
    onChange: (next: string) => void;
    /**
     * Is there a query to rank against? Relevance sort is meaningless without
     * one — Typesense scores nothing on `q=*` — so the engine substitutes
     * date:desc (resolveSortBy). The option is therefore offered as
     * unavailable rather than as a choice that silently does something else:
     * `value` shows the RESOLVED order, so letting the user pick a value that
     * resolves to a different one would put this control back in disagreement
     * with the summary strip a few pixels below it. Defaults true — surfaces
     * that don't pass it keep the full option set.
     */
    hasQuery?: boolean;
  }

  const { value, onChange, hasQuery = true }: Props = $props();

  const { locale, card, t } = useI18n();
  const options = $derived(sortOptions(locale, card));

  /** Only relevance is query-dependent; the entity vocabulary has no such option. */
  const isUnavailable = $derived((v: string) => !hasQuery && v === '_text_match:desc');
</script>

<label class="iwac-sort">
  <span class="iwac-sort__label">{t('sort_by')}</span>
  <select
    class="iwac-sort__select"
    {value}
    onchange={(e) => onChange((e.currentTarget as HTMLSelectElement).value)}
  >
    {#each options as opt (opt.value)}
      <option value={opt.value} disabled={isUnavailable(opt.value)}>{opt.label}</option>
    {/each}
  </select>
</label>

<style>
  .iwac-sort {
    display: inline-flex;
    align-items: center;
    gap: var(--space-1, 0.25rem);
    color: var(--ink-subtle, #5a5e63);
    font-size: var(--text-xs, 0.8125rem);
  }
  .iwac-sort__label {
    white-space: nowrap;
  }
  .iwac-sort__select {
    height: var(--size-control-sm, 2.25rem);
    /* The end padding and the caret are the theme's: it draws every <select>
       with `appearance: none` and a background-image caret, so this sets
       only the start padding and the background COLOUR (the `background`
       shorthand reset the caret to none). */
    padding-block: 0;
    padding-inline-start: var(--space-2, 0.5rem);
    /* The IWAC theme's global field rule puts `width: 100%` and
       `margin-bottom: var(--space-2)` on every <select>; the margin made
       the flex row centre the select's margin-box, floating the control
       ~4px above the Export/Filters buttons. Reset both explicitly. */
    width: auto;
    margin: 0;
    background-color: var(--surface, #fdfcfb);
    color: var(--ink, #13161c);
    border: 1px solid var(--border, #ced1d6);
    border-radius: var(--radius-md, 0);
    font: inherit;
    font-size: var(--text-sm, 0.9375rem);
    cursor: pointer;
    transition:
      border-color var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1)),
      box-shadow var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1));
  }
  .iwac-sort__select:hover {
    border-color: var(--border-strong, #aeb1b7);
  }
  /* box-shadow: the theme rings a focused field too; one indicator. */
  .iwac-sort__select:focus-visible {
    border-color: var(--primary, #18298d);
    box-shadow: none;
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
  @media (max-width: 767px) {
    .iwac-sort__select {
      height: var(--size-control-lg, 2.75rem);
    }
  }
</style>
