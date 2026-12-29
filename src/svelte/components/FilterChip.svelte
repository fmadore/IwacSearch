<script lang="ts">
  /**
   * One removable active-filter chip.
   *
   * The chip DATA was already shared (`deriveActiveChips`), but the markup and
   * ~40 lines of CSS were triplicated across FacetPanel, ResultSummary and
   * ResultsEmpty — three copies of the same outlined pill that had already
   * drifted in padding and weight while claiming, in their own comments, to
   * "read as one system".
   *
   * Two variants, which is what the three call sites actually needed:
   *
   *   size="sm"  sidebar + summary strip — dense, xs type
   *   size="md"  empty state — the offending value is the headline there, so
   *              it carries more weight
   *
   * `showField` prints the `Country:` prefix. The empty state omits it because
   * the surrounding sentence already supplies the context ("No results for …
   * in Bénin"), where the sidebar and strip stand alone and need it.
   */
  import type { ActiveFilterChip } from '../lib/filterChips';
  import { fieldColon } from '../lib/i18n';
  import { useI18n } from '../lib/i18nContext';
  import Icon from './Icon.svelte';

  interface Props {
    chip: ActiveFilterChip;
    onRemove: (chip: ActiveFilterChip) => void;
    /** Show the `Field:` prefix. Default true. */
    showField?: boolean;
    size?: 'sm' | 'md';
  }

  const { chip, onRemove, showField = true, size = 'sm' }: Props = $props();

  const { locale, t } = useI18n();
</script>

<button
  type="button"
  class="iwac-chip iwac-chip--{size}"
  onclick={() => onRemove(chip)}
  aria-label={t('remove_filter', { label: chip.label, value: chip.displayValue })}
>
  {#if showField}<span class="iwac-chip__field">{chip.label}{fieldColon(locale)}</span>{/if}
  <span class="iwac-chip__value">{chip.displayValue}</span>
  <span class="iwac-chip__x" aria-hidden="true"><Icon name="x" /></span>
</button>

<style>
  /*
   * Outlined chip, primary border, value in ink; square, like every control
   * since the theme's flat redesign (pills are kept for dots). It sets its own border and
   * background; the theme's base <button> is quiet (IWAC-theme 2.10+).
   */
  .iwac-chip {
    display: inline-flex;
    align-items: center;
    gap: var(--space-1, 0.25rem);
    background: transparent;
    border: 1px solid var(--primary, #18298d);
    border-radius: var(--radius-sm, 0);
    box-shadow: none;
    cursor: pointer;
    font: inherit;
    color: var(--ink, #13161c);
    line-height: 1.4;
    transition:
      background var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1)),
      border-color var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1)),
      color var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1));
  }
  .iwac-chip--sm {
    padding: 0.2rem 0.55rem;
    font-size: var(--text-xs, 0.8125rem);
  }
  .iwac-chip--md {
    padding: 0.1rem 0.55rem;
    font-size: var(--text-sm, 0.9375rem);
    color: var(--ink-strong, #05070c);
  }
  .iwac-chip:hover:not(:disabled) {
    background: color-mix(in oklab, var(--primary, #18298d) 10%, transparent);
    border-color: var(--primary, #18298d);
    color: var(--ink-strong, #05070c);
  }
  .iwac-chip:hover .iwac-chip__field,
  .iwac-chip:hover .iwac-chip__x {
    color: inherit;
    opacity: 0.85;
  }
  .iwac-chip:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
  .iwac-chip__field {
    color: var(--ink-subtle, #5a5e63);
    font-weight: 500;
  }
  .iwac-chip__value {
    font-weight: 600;
  }
  .iwac-chip__x {
    display: inline-flex;
    color: var(--ink-subtle, #5a5e63);
    font-size: var(--text-sm, 0.9375rem);
  }
  @media (max-width: 767px) {
    .iwac-chip {
      min-height: var(--size-control-lg, 2.75rem);
      padding-inline: var(--space-3, 0.75rem);
    }
  }
</style>
