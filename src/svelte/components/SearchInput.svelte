<script lang="ts">
  /**
   * Debounced text input. Emits via onChange after 250 ms of typing
   * stillness — matches the M5 typeahead spec, so M5 won't need to
   * touch this component.
   *
   * URL state sync (write side) lives in App.svelte rather than here
   * to keep this component standalone-testable.
   */

  import Icon from './Icon.svelte';
  import { useI18n } from '../lib/i18nContext';
  import { refocus } from '../lib/refocus';

  interface Props {
    value: string;
    placeholder?: string;
    onChange: (next: string) => void;
    /**
     * Every keystroke, UNDEBOUNCED. `onChange` is the search commit; this is
     * what the box currently says. The typeahead needs the latter — fed the
     * committed query it was always 250 ms behind the text the reader was
     * looking at, and it could only ever open at the moment the results
     * rendered underneath it.
     */
    onInput?: (raw: string) => void;
    /**
     * ARIA combobox wiring. The parent (App.svelte) owns the suggestion
     * dropdown, so it passes the listbox id, whether it's expanded, and the
     * id of the active option so this input can advertise itself as a proper
     * combobox (input that controls a popup listbox). All optional: when the
     * surface has no typeahead, the input renders as a plain search box.
     */
    listboxId?: string;
    expanded?: boolean;
    activeDescendant?: string | null;
    /**
     * Accessible name. Defaults to the generic search label; the federated
     * page overrides it ("Search everything") because that box searches both
     * collections and the distinction matters to a screen-reader user.
     */
    ariaLabel?: string;
    /** Id of a hint the input names as its description (the search-syntax line). */
    describedBy?: string;
  }

  const {
    value,
    placeholder = '',
    onChange,
    onInput,
    listboxId,
    expanded = false,
    activeDescendant = null,
    ariaLabel,
    describedBy,
  }: Props = $props();

  const { t } = useI18n();

  const accessibleName = $derived(ariaLabel ?? (placeholder || t('search_placeholder')));

  // What the box says. A WRITABLE derived: typing overrides it, and a new
  // `value` from the parent (URL state restore, programmatic reset) resets
  // it — the job an effect mirroring the prop used to do, a tick late and
  // with an untrack() to keep typing from re-triggering it.
  let local = $derived(value);
  // Plain, not $state: nothing renders from it. Cleared on unmount, or a
  // box removed within 250 ms of a keystroke (a tab switch, a closed drawer)
  // still committed into a parent that had moved on.
  let timer: number | null = null;
  let inputEl: HTMLInputElement | null = $state(null);

  $effect(() => () => {
    if (timer !== null) {
      clearTimeout(timer);
      timer = null;
    }
  });

  function handleInput(e: Event): void {
    const target = e.target as HTMLInputElement;
    local = target.value;
    onInput?.(local);
    if (timer !== null) {
      clearTimeout(timer);
    }
    timer = window.setTimeout(() => {
      onChange(local);
      timer = null;
    }, 250);
  }

  /**
   * The parent set the query itself (a picked suggestion, Back): show `next`
   * and drop the commit still pending for the text it replaced.
   *
   * A new `value` already resets what the box says, but not when it equals
   * the old one — and a suggestion picked within the 250 ms of the last
   * keystroke clears a query that had not been committed yet, so `value`
   * stayed ''. The pending timer then committed the typed prefix on top of
   * the picked filter, and the box kept showing it.
   */
  export function reset(next: string): void {
    if (timer !== null) {
      clearTimeout(timer);
      timer = null;
    }
    local = next;
  }

  function handleClear(): void {
    local = '';
    if (timer !== null) {
      clearTimeout(timer);
      timer = null;
    }
    onInput?.('');
    onChange('');
    // The × removes itself with the text: keep the reader in the box.
    void refocus(inputEl);
  }
</script>

<div class="iwac-input">
  <!--
    Combobox input. aria-label gives it an accessible name without a separate
    <label for> (which would need a unique id per mount — multiple search
    surfaces can share a page). aria-controls / aria-activedescendant are only
    set while the listbox is actually in the DOM (expanded), so they never
    dangle at a removed element. role/aria-* are inert when listboxId is unset.
  -->
  <input
    bind:this={inputEl}
    class="iwac-input__field"
    type="search"
    role={listboxId ? 'combobox' : undefined}
    aria-label={accessibleName}
    aria-describedby={describedBy}
    aria-autocomplete={listboxId ? 'list' : undefined}
    aria-expanded={listboxId ? expanded : undefined}
    aria-controls={listboxId && expanded ? listboxId : undefined}
    aria-activedescendant={listboxId && expanded ? (activeDescendant ?? undefined) : undefined}
    autocomplete="off"
    autocapitalize="off"
    spellcheck="false"
    inputmode="search"
    {placeholder}
    value={local}
    oninput={handleInput}
  />
  {#if local !== ''}
    <button
      type="button"
      class="iwac-input__clear"
      aria-label={t('clear_search')}
      onclick={handleClear}
    >
      <Icon name="x" />
    </button>
  {/if}
</div>

<style>
  .iwac-input {
    position: relative;
    display: flex;
    align-items: center;
  }
  .iwac-input__field {
    width: 100%;
    /* Theme global field rule adds margin-bottom — the shell owns rhythm. */
    margin: 0;
    height: var(--size-control-lg, 2.75rem);
    padding-inline: var(--space-4, 1rem);
    padding-inline-end: var(--space-12, 3rem);
    font-size: var(--text-base, 1.0625rem);
    color: var(--ink, #13161c);
    background: var(--surface, #fdfcfb);
    border: 1px solid var(--border, #ced1d6);
    border-radius: var(--radius-md, 0);
    box-shadow: var(--shadow-xs, 0 0 0 0 transparent);
    transition:
      border-color var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1)),
      box-shadow var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1));
  }
  .iwac-input__field::placeholder {
    color: var(--ink-subtle, #5a5e63);
  }
  /* Suppress the browser's native type=search clear glyph. We render our
     own .iwac-input__clear button; without this, Chrome/Safari show a
     second × right next to it (the duplicate-X the user reported). */
  .iwac-input__field::-webkit-search-cancel-button {
    -webkit-appearance: none;
    appearance: none;
    display: none;
  }
  .iwac-input__field:hover {
    border-color: var(--border-strong, #aeb1b7);
  }
  /* box-shadow: the theme rings input[type=search]:focus-visible too. */
  .iwac-input__field:focus {
    border-color: var(--primary, #18298d);
    box-shadow: none;
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
  .iwac-input__clear {
    position: absolute;
    inset-inline-end: 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    width: var(--size-control-lg, 2.75rem);
    height: var(--size-control-lg, 2.75rem);
    padding: 0;
    margin: 0;
    border: none;
    background: transparent;
    box-shadow: none;
    color: var(--ink-subtle, #5a5e63);
    font-size: var(--text-lg, 1.1875rem);
    line-height: 1;
    cursor: pointer;
    border-radius: var(--radius-sm, 0);
  }
  .iwac-input__clear:hover:not(:disabled):not(.disabled) {
    background: var(--surface-sunken, #f4f1ef);
    color: var(--ink-strong, #05070c);
    box-shadow: none;
    transform: none;
  }
  .iwac-input__clear:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
</style>
