<script lang="ts">
  import type { EntitySuggestion, IwacHit, SuggestResult } from '../lib/types';
  import type { TypesenseClient } from '../lib/typesense';
  import { isAbortError } from '../lib/transport';
  import {
    actionOf,
    buildHistoryRows,
    buildSuggestRows,
    rowKey,
    titleMarkupOf,
    urlOf,
    type SuggestRow,
  } from '../lib/suggestions';
  import { clearHistory, readHistory } from '../lib/searchHistory';
  import { facetLabel } from '../lib/i18n';
  import { useI18n } from '../lib/i18nContext';
  import Icon from './Icon.svelte';
  import { refocus } from '../lib/refocus';

  /**
   * Floating typeahead dropdown shown just under the SearchInput.
   *
   * Row model (top → bottom), all keyboard-navigable:
   *   1. "Search for «query»" — ALWAYS first and highlighted by default,
   *      so pressing Enter runs a full-text search for what was typed
   *      instead of jumping into the first suggested article (the old
   *      behaviour the brief flagged). Arrow down to reach suggestions.
   *   2. Article title hits.
   *   3. Entity suggestions (places / topics / persons / organisations)
   *      surfaced via Typesense facet_query — picking one applies it as a
   *      facet filter rather than a text query.
   *
   * UX details that matter:
   *   - 120 ms debounce so a fast typist doesn't fire one suggest per
   *     keystroke. Shorter than the main search debounce (250 ms).
   *   - `query` is the RAW box contents, not the committed search query, so
   *     the rows describe what is on screen rather than trailing it by the
   *     250 ms main debounce.
   *   - Pointerdown on a ROW does not blur the parent input (intercepted via
   *     onmousedown) so its click registers before close. This used to sit on
   *     the panel CONTAINER, which meant a press on the panel's dead space —
   *     over the toolbar it covers — also held focus and kept the panel open,
   *     so the occluded control could not be reached by clicking at all.
   *   - The same scoped key + locked_filters apply, so suggestions respect
   *     the surface's curatorial scope.
   */
  interface Props {
    query: string;
    client: TypesenseClient;
    enabled: boolean;
    /**
     * Stable id of this listbox, shared with the SearchInput's aria-controls.
     * Option ids derive from it so the input's aria-activedescendant can point
     * at the highlighted row.
     */
    listboxId: string;
    /** Seed the query with chosen text (article-with-no-URL fallback). */
    onPickQuery: (next: string) => void;
    /** Run a full-text search for the typed text and close the dropdown. */
    onRunSearch: (text: string) => void;
    /** Apply an entity as a facet filter (field + value). */
    onPickEntity: (field: string, value: string) => void;
    /** Close the dropdown (e.g. after navigation). */
    onClose: () => void;
    /**
     * Report the active option's id (or null when the listbox is closed/empty)
     * so the parent can mirror it onto the input's aria-activedescendant.
     */
    onActiveChange?: (id: string | null) => void;
  }

  const {
    query,
    client,
    enabled,
    listboxId,
    onPickQuery,
    onRunSearch,
    onPickEntity,
    onClose,
    onActiveChange,
  }: Props = $props();

  /** Stable per-row id for aria-activedescendant wiring. */
  const optionId = (i: number): string => `${listboxId}-opt-${i}`;

  const { locale, t } = useI18n();

  let articles = $state.raw<IwacHit[]>([]);
  let entities = $state.raw<EntitySuggestion[]>([]);
  let highlightedIndex = $state(0);
  let suggestFailed = $state(false);
  // Between a keystroke and its answer there is nothing true to report yet:
  // "No matches" used to show (and would now be announced) while loading.
  let pending = $state(false);
  let debounceTimer: number | null = null;
  let inFlightToken = 0;

  // Recent searches for the empty-focused state, refreshed each time the
  // dropdown (re)opens so a search committed elsewhere shows up.
  let history = $state<string[]>([]);
  $effect(() => {
    if (enabled) history = readHistory();
  });

  // The rows below describe `query` as typed; the ones still on screen answer
  // the text before it. Enter must run what is in the box, so every keystroke
  // re-arms the search action rather than waiting for the answer to do it.
  $effect(() => {
    void query;
    highlightedIndex = 0;
  });

  // Two row modes share one flat, keyboard-navigable list (shared model in
  // lib/suggestions.ts): a typed prefix builds search + article + entity
  // rows (the search action first, so Enter runs the search); an EMPTY
  // focused box shows recent searches instead.
  const isPrefixMode = $derived(query.trim().length >= 2);
  const rows = $derived.by<SuggestRow[]>(
    () =>
      isPrefixMode
        ? buildSuggestRows(query, articles, entities)
        : query.trim() === ''
          ? buildHistoryRows(history)
          : [], // one letter: too short to suggest from, and not a request for the history
  );

  const hasSuggestions = $derived(articles.length > 0 || entities.length > 0);

  /**
   * Clearing the history empties the list, so the panel — and this button —
   * unmount: focus goes back to the search box it belongs to.
   */
  function handleClearHistory(e: MouseEvent): void {
    const input = (e.currentTarget as HTMLElement).closest('form')?.querySelector('input');
    clearHistory();
    history = [];
    void refocus(input);
  }

  /**
   * What the status line says: nothing while a request is out, a short
   * notice if one failed, "No matches" if the answer was empty. Shown in the panel and
   * spoken by the persistent region below it — which lives OUTSIDE the
   * listbox (a listbox may own only options) and outside the panel's {#if},
   * since a live region created already populated announces nothing.
   */
  const statusText = $derived(
    !isPrefixMode || pending
      ? ''
      : suggestFailed
        ? t('suggestions_unavailable')
        : hasSuggestions
          ? ''
          : t('no_matches'),
  );

  // Re-fetch suggestions whenever the query (or enabled flag) changes.
  $effect(() => {
    const q = query;
    const isOpen = enabled;

    if (!isOpen || q.trim().length < 2) {
      articles = [];
      entities = [];
      suggestFailed = false;
      highlightedIndex = 0;
      pending = false;
      // A request already out answers a box that has since closed or emptied.
      inFlightToken++;
      return;
    }

    const myToken = ++inFlightToken;
    pending = true;
    debounceTimer = window.setTimeout(() => {
      debounceTimer = null;
      client
        .suggest(q)
        .then((r: SuggestResult) => {
          if (myToken !== inFlightToken) return; // superseded
          articles = r.articles;
          entities = r.entities;
          highlightedIndex = 0; // re-arm on the search action
          suggestFailed = false;
          pending = false;
        })
        .catch((e: unknown) => {
          if (myToken !== inFlightToken) return;
          // A superseded (aborted) request means a newer one is in flight —
          // never an error state. Other typeahead failures shouldn't bother
          // the user either; the main search bar still works.
          if (isAbortError(e)) return;
          // The transport message is operator detail, in English on the
          // French site: the console gets it, the status line a short notice.
          console.warn('[iwac-search] typeahead failed', e);
          suggestFailed = true;
          articles = [];
          entities = [];
          pending = false;
        });
    }, 120);
    // Cancel a pending fetch when the box changes again, the panel closes or
    // the component goes away. Without it a timer armed just before close
    // still fired its seven-sub-search suggest into a panel nobody could see.
    return () => {
      if (debounceTimer !== null) {
        clearTimeout(debounceTimer);
        debounceTimer = null;
      }
    };
  });

  // Mirror the active option's id onto the parent so it can set the input's
  // aria-activedescendant; null when closed/empty so the input drops the
  // stale reference.
  $effect(() => {
    onActiveChange?.(enabled && rows.length > 0 ? optionId(highlightedIndex) : null);
  });

  function act(row: SuggestRow): void {
    const action = actionOf(row);
    switch (action.type) {
      case 'run-search':
        if (action.query !== '') onRunSearch(action.query);
        break;
      case 'pick-entity':
        onPickEntity(action.field, action.value);
        break;
      case 'navigate':
        window.location.assign(action.url);
        break;
      case 'pick-query':
        onPickQuery(action.query);
        break;
    }
    onClose();
  }

  /**
   * The mouse highlights a row only by MOVING onto it. Rows that appear under
   * a resting one fire mouseenter, and a mousemove with no movement; taking
   * either as a choice made Enter open whichever record landed there instead
   * of running the search.
   */
  function hover(e: MouseEvent, i: number): void {
    if (e.movementX || e.movementY) highlightedIndex = i;
  }

  // Public keydown handler — the parent passes input keydown into us so
  // navigation works while focus stays on the <input>.
  export function handleKeydown(e: KeyboardEvent): boolean {
    if (!enabled || rows.length === 0) {
      return false;
    }
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      highlightedIndex = (highlightedIndex + 1) % rows.length;
      return true;
    }
    if (e.key === 'ArrowUp') {
      e.preventDefault();
      highlightedIndex = (highlightedIndex - 1 + rows.length) % rows.length;
      return true;
    }
    if (e.key === 'Enter') {
      const row = rows[highlightedIndex] ?? rows[0];
      if (!row) return false;
      // Article rows with a real URL hand off to the browser via
      // location.assign in act(); for those we must preventDefault so the
      // form doesn't also submit. Search/entity rows always preventDefault.
      e.preventDefault();
      act(row);
      return true;
    }
    if (e.key === 'Escape') {
      e.preventDefault();
      onClose();
      return true;
    }
    return false;
  }

  function onRowClick(row: SuggestRow, i: number, e: MouseEvent): void {
    // Let middle-click / cmd-click on an article open in a new tab.
    if (row.kind === 'article' && urlOf(row.hit) && (e.metaKey || e.ctrlKey || e.button === 1)) {
      return;
    }
    e.preventDefault();
    highlightedIndex = i;
    act(row);
  }

  function hrefOf(row: SuggestRow): string {
    return row.kind === 'article' ? (urlOf(row.hit) ?? '#') : '#';
  }

  // Stop pointerdown on a ROW from blurring the input — otherwise the parent's
  // onblur handler closes the dropdown before the click can register. Bound
  // per row, never on the container: the container's dead space is precisely
  // where a press aimed at the occluded toolbar lands, and suppressing the
  // blur there is what made the panel un-dismissable by pointer.
  function preventBlur(e: MouseEvent): void {
    e.preventDefault();
  }
</script>

{#if enabled && rows.length > 0}
  <!-- The panel: heading and status line around a listbox that owns options
       only. Rows are never Tab stops (tabindex -1) — focus stays in the input
       for the whole combobox, as the pattern requires. -->
  <div class="iwac-suggest">
    {#if !isPrefixMode}
      <div class="iwac-suggest__heading">
        <span>{t('recent_searches')}</span>
        <!-- Not arrow-navigable (focus stays in the input); reachable by Tab,
             and the search form keeps the panel open while focus is on it. -->
        <button type="button" class="iwac-suggest__clear" onclick={handleClearHistory}>
          {t('clear_history')}
        </button>
      </div>
    {/if}
    <div
      class="iwac-suggest__list"
      id={listboxId}
      role="listbox"
      aria-label={isPrefixMode ? t('suggestions') : t('recent_searches')}
    >
      {#each rows as row, i (rowKey(row))}
        {#if row.kind === 'search'}
          <button
            type="button"
            id={optionId(i)}
            class={[
              'iwac-suggest__item iwac-suggest__item--search',
              { 'iwac-suggest__item--active': i === highlightedIndex },
            ]}
            onmousedown={preventBlur}
            onclick={(e) => onRowClick(row, i, e)}
            onmousemove={(e) => hover(e, i)}
            role="option"
            tabindex="-1"
            aria-selected={i === highlightedIndex}
          >
            <span class="iwac-suggest__icon" aria-hidden="true"><Icon name="search" /></span>
            <span class="iwac-suggest__title">{t('search_for', { q: query.trim() })}</span>
          </button>
        {:else if row.kind === 'history'}
          <button
            type="button"
            id={optionId(i)}
            class={[
              'iwac-suggest__item iwac-suggest__item--history',
              { 'iwac-suggest__item--active': i === highlightedIndex },
            ]}
            onmousedown={preventBlur}
            onclick={(e) => onRowClick(row, i, e)}
            onmousemove={(e) => hover(e, i)}
            role="option"
            tabindex="-1"
            aria-selected={i === highlightedIndex}
          >
            <span class="iwac-suggest__icon iwac-suggest__icon--muted" aria-hidden="true">
              <Icon name="clock" />
            </span>
            <span class="iwac-suggest__title">{row.query}</span>
          </button>
        {:else if row.kind === 'article'}
          <a
            id={optionId(i)}
            class={['iwac-suggest__item', { 'iwac-suggest__item--active': i === highlightedIndex }]}
            href={hrefOf(row)}
            onmousedown={preventBlur}
            onclick={(e) => onRowClick(row, i, e)}
            onmousemove={(e) => hover(e, i)}
            role="option"
            tabindex="-1"
            aria-selected={i === highlightedIndex}
          >
            <span class="iwac-suggest__title">
              <!-- eslint-disable-next-line svelte/no-at-html-tags -->
              {@html titleMarkupOf(row.hit)}
            </span>
          </a>
        {:else}
          <button
            type="button"
            id={optionId(i)}
            class={[
              'iwac-suggest__item iwac-suggest__item--entity',
              { 'iwac-suggest__item--active': i === highlightedIndex },
            ]}
            onmousedown={preventBlur}
            onclick={(e) => onRowClick(row, i, e)}
            onmousemove={(e) => hover(e, i)}
            role="option"
            tabindex="-1"
            aria-selected={i === highlightedIndex}
          >
            <span class="iwac-suggest__title">{row.entity.value}</span>
            <span class="iwac-suggest__tag">{facetLabel(row.entity.field, locale)}</span>
          </button>
        {/if}
      {/each}
    </div>
    {#if statusText}
      <div class="iwac-suggest__empty" aria-hidden="true">{statusText}</div>
    {/if}
  </div>
{/if}
<p class="iwac-sr-only iwac-suggest__status" role="status">{enabled ? statusText : ''}</p>

<style>
  .iwac-suggest {
    position: absolute;
    inset-inline: 0;
    inset-block-start: calc(100% + var(--space-1, 0.25rem));
    z-index: var(--z-dropdown, 100);
    background: var(--surface, #fdfcfb);
    border: 1px solid var(--border, #ced1d6);
    border-radius: var(--radius-md, 0);
    /* Square, but it keeps the published overlay shadow (dark-variant aware):
       a floating panel is where the flat theme still separates a layer. */
    box-shadow: var(
      --shadow-lg,
      0 4px 12px -4px rgba(9, 11, 15, 0.18),
      0 1px 3px 0 rgba(20, 22, 27, 0.06)
    );
    overflow: hidden;
    /* Bounded against the VIEWPORT too, not just an absolute cap: 24rem is two
       thirds of a 375×812 phone screen, and the panel is floating over the
       results the reader came for. Matches the masthead enhancer's clamp. */
    max-height: min(24rem, 60vh);
    overflow-y: auto;
    animation: iwac-suggest-in 120ms ease;
  }
  @keyframes iwac-suggest-in {
    from {
      opacity: 0;
      transform: translateY(-4px);
    }
    to {
      opacity: 1;
      transform: translateY(0);
    }
  }
  /*
   * Rows are a mix of <a> (article hits → real links, new-tab friendly)
   * and <button> (the "Search for…" + entity actions). This rule gives both
   * element types one row look, resetting the border, padding and radius of
   * the theme's base <button>, which is otherwise quiet (IWAC-theme 2.10+).
   */
  .iwac-suggest__item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-2, 0.5rem);
    width: 100%;
    margin: 0;
    padding: var(--space-2, 0.5rem) var(--space-4, 1rem);
    appearance: none;
    -webkit-appearance: none;
    text-decoration: none;
    text-align: start;
    color: var(--ink, #13161c);
    background: transparent;
    border: 0;
    border-bottom: 1px solid var(--border-light, #e2e5e8);
    box-shadow: none;
    font: inherit;
    transition: background 80ms ease;
    cursor: pointer;
  }
  .iwac-suggest__item:last-child {
    border-bottom: none;
  }
  .iwac-suggest__item--active,
  .iwac-suggest__item:hover:not(:disabled),
  .iwac-suggest__item:focus-visible {
    background: color-mix(in oklab, var(--primary, #18298d) 8%, var(--surface, #fdfcfb));
    color: var(--ink-strong, #05070c);
  }
  /* --active is the aria-activedescendant highlight (focus stays in the
     input), so it keeps the tint alone. Real keyboard focus on the row gets a
     solid indicator, drawn INSET because the panel is clipped. */
  .iwac-suggest__item:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: -2px;
  }
  /* Forced colours drop the tint, the highlighted row's only mark. */
  @media (forced-colors: active) {
    .iwac-suggest__item--active {
      outline: 2px solid Highlight;
      outline-offset: -2px;
    }
  }
  /* The "Search for …" action reads as the primary affordance. */
  .iwac-suggest__item--search {
    font-weight: 500;
    color: var(--ink-strong, #05070c);
  }
  .iwac-suggest__icon {
    display: inline-flex;
    align-items: center;
    flex-shrink: 0;
    color: var(--primary, #18298d);
    font-size: var(--text-base, 1.0625rem);
    line-height: 1;
  }
  .iwac-suggest__icon--muted {
    color: var(--muted, #66696e);
  }
  /* Recent-searches header row: label left, quiet clear action right. */
  .iwac-suggest__heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-2, 0.5rem);
    padding: var(--space-1, 0.25rem) var(--space-4, 1rem);
    font-size: var(--text-xs, 0.8125rem);
    color: var(--muted, #66696e);
    border-bottom: 1px solid var(--border-light, #e2e5e8);
  }
  .iwac-suggest__clear {
    appearance: none;
    -webkit-appearance: none;
    margin: 0;
    padding: 0.125rem 0.375rem;
    background: transparent;
    border: 0;
    border-radius: var(--radius-sm, 0);
    box-shadow: none;
    font: inherit;
    font-size: var(--text-xs, 0.8125rem);
    color: var(--muted, #66696e);
    cursor: pointer;
  }
  .iwac-suggest__clear:hover:not(:disabled),
  .iwac-suggest__clear:focus-visible {
    color: var(--primary-hover, #132278);
    background: transparent;
    text-decoration: underline;
  }
  .iwac-suggest__clear:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: -2px;
  }
  .iwac-suggest__title {
    flex: 1;
    font-size: var(--text-sm, 0.9375rem);
    line-height: 1.35;
    color: inherit;
    /* Single-line truncation: dropdowns rarely look right when wrapping. */
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  /* Inherited <mark> from the highlight snippet. */
  .iwac-suggest__title :global(mark) {
    background: color-mix(in oklab, var(--primary, #18298d) 22%, transparent);
    color: var(--ink-strong, #05070c);
    border-radius: 0;
    padding: 0 0.125em;
    font-weight: 500;
  }
  /* Entity rows get a small field-type tag (Place / Subject / …). */
  .iwac-suggest__tag {
    flex-shrink: 0;
    font-size: var(--text-xs, 0.8125rem);
    color: var(--muted, #66696e);
    background: var(--surface-sunken, #f4f1ef);
    padding: 0.125rem 0.5rem;
    border-radius: var(--radius-sm, 0);
  }
  .iwac-suggest__empty {
    padding: var(--space-2, 0.5rem) var(--space-4, 1rem);
    font-size: var(--text-xs, 0.8125rem);
    color: var(--muted, #66696e);
    border-top: 1px solid var(--border-light, #e2e5e8);
  }
</style>
