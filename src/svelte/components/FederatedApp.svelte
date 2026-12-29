<script lang="ts">
  import type { IwacBootstrap, IwacFederatedBootstrap, IwacSearchResponse } from '../lib/types';
  import { TypesenseClient } from '../lib/typesense';
  import { isAbortError } from '../lib/transport';
  import { createTypingBurst } from '../lib/urlState';
  import { createTabSeed } from '../lib/tabSeed.svelte';
  import { ssrTabCounts } from '../lib/federatedCounts';
  import { semanticView } from '../lib/semanticFallback';
  import { resultAnnouncement } from '../lib/announce';
  import { landOnResults, refocus, refocusAfterResponse } from '../lib/refocus';
  import { normalizeLocale, type Locale } from '../lib/i18n';
  import { provideI18n } from '../lib/i18nContext';
  import { provideHeadingLevel, type HeadingLevel } from '../lib/headings';
  import App from '../App.svelte';
  import ResultItem from './ResultItem.svelte';
  import Pagination from './Pagination.svelte';
  import SearchInput from './SearchInput.svelte';
  import SearchSyntaxHint from './SearchSyntaxHint.svelte';
  import SemanticFallback from './SemanticFallback.svelte';

  /**
   * The federated "search everything" page. One instance per page.
   *
   * Owns a shared query + the active tab (All | Content | Entities). On
   * every committed query it runs one counts-only multi_search across both
   * collections (TypesenseClient.countAcross) to label the tabs.
   *
   *   - The "All" tab is a Typesense v30 UNION search: ONE merged,
   *     relevance-ranked list across the content + entity collections
   *     (deduped server-side), rendered right here — union responses carry
   *     no facet_counts, so this tab is a lean ranked list; the
   *     per-collection tabs keep the full faceted experience. Clicking a
   *     card chip on the All tab hands the filter off to the right
   *     per-collection tab via bootstrap.initial_filters.
   *   - Content / Entities mount the existing per-collection {@link App}
   *     (its own search box suppressed) so facets, sort and paging keep
   *     working unchanged.
   *
   * `?q=` + `?tab=` are kept in the URL so a federated search is shareable.
   */

  type TabId = 'all' | 'content' | 'entities';

  interface Props {
    bootstrap: IwacFederatedBootstrap;
    /** The level of the page's own headings below its h1 (lib/headings.ts). */
    headingLevel?: HeadingLevel;
  }

  const { bootstrap, headingLevel = 2 }: Props = $props();

  // For the union tab's heading and cards; the per-tab Apps get it as a prop.
  // svelte-ignore state_referenced_locally
  provideHeadingLevel(headingLevel);

  // svelte-ignore state_referenced_locally
  const locale: Locale = normalizeLocale(bootstrap.locale);
  // Context for the union tab's ResultItems (they detect entity docs by
  // shape); the per-tab Apps provide their own context on top.
  const i18n = provideI18n(locale, 'content');
  const { t, formatNumber } = i18n;

  // svelte-ignore state_referenced_locally
  const tabs = bootstrap.tabs;

  function readTabFromUrl(): TabId {
    if (typeof window === 'undefined') return defaultTab();
    const param = new URLSearchParams(window.location.search).get('tab');
    return param === 'all' || param === 'entities' || param === 'content' ? param : defaultTab();
  }

  /**
   * Arriving WITH a query (header search box hand-off) lands on the merged
   * "All" ranking — the closest thing to "search everything". A bare visit
   * keeps the configured browse tab (content, date-sorted).
   */
  function defaultTab(): TabId {
    return (bootstrap.initial_query ?? '').trim() !== '' ? 'all' : bootstrap.default_tab;
  }

  // svelte-ignore state_referenced_locally
  let query = $state(bootstrap.initial_query ?? '');
  // svelte-ignore state_referenced_locally
  let inputValue = $state(bootstrap.initial_query ?? '');
  let activeTab = $state<TabId>(readTabFromUrl());
  /**
   * The tab holding the roving tabindex. It follows FOCUS, not selection:
   * activation is manual (Enter / Space / click), because selecting a tab
   * mounts a whole surface and runs its search — arrowing across three tabs
   * used to fire three searches.
   */
  // svelte-ignore state_referenced_locally
  let focusTab = $state<TabId>(activeTab);
  let counts = $state.raw<Record<string, number | null>>({});
  let countsReady = $state(false);

  // Filter handed off from a union-tab chip to a per-collection tab, for the
  // one mount it opens (lib/tabSeed.svelte.ts says why only that one).
  const seed = createTabSeed<TabId>();

  // One client just for the counts call; the active tab's App holds its own.
  // svelte-ignore state_referenced_locally
  const countClient = new TypesenseClient({
    block_id: 'federated-counts',
    mode: 'compact',
    locale,
    locked_filters: '',
    prominent_facets: [],
    default_sort: '_text_match:desc',
    results_per_page: 0,
    endpoints: bootstrap.endpoints,
  });

  /**
   * One search spec per collection tab — the same shape feeds both the
   * counts-only multi_search (tab badges) and the union "All" search.
   */
  const collectionSearches = tabs.map((tab) => ({
    collection: tab.bootstrap.collection_alias ?? 'iwac_current',
    queryBy: tab.bootstrap.query_by ?? 'title_txt',
    // The union cards need the body matches (OCR, ToC, abstract…), not only
    // the title's, or a card matched outside its title shows no context.
    highlightFields: tab.bootstrap.highlight_fields,
    filterBy: tab.bootstrap.locked_filters || undefined,
  }));

  let countReq = 0;
  async function loadCounts(q: string): Promise<void> {
    const myId = ++countReq;
    try {
      const found = await countClient.countAcross(q, collectionSearches);
      if (myId !== countReq) return;
      const next: Record<string, number | null> = {};
      tabs.forEach((tab, i) => {
        next[tab.id] = found[i] ?? null;
      });
      counts = next;
      countsReady = true;
    } catch {
      if (myId !== countReq) return;
      // Counts are best-effort — a failure just blanks the badges. The active
      // tab's App surfaces any real Typesense outage on its own.
      counts = {};
      countsReady = true;
    }
  }

  // Re-run counts whenever the committed query changes (incl. on mount).
  // With no query the server-rendered first pages already carry every tab's
  // total (lib/federatedCounts.ts), so no request is made for them.
  $effect(() => {
    const seeded = ssrTabCounts(tabs, query);
    if (seeded) {
      countReq++; // a count still in flight for an older query must not land
      counts = seeded;
      countsReady = true;
      return;
    }
    void loadCounts(query);
  });

  // ── Union "All" tab ─────────────────────────────────────────────────
  const unionPerPage = tabs[0]?.bootstrap.results_per_page || 20;

  let unionResponse = $state.raw<IwacSearchResponse | null>(null);
  let unionPage = $state(1);
  let unionLoading = $state(false);
  let unionError = $state<string | null>(null);
  /** Bumped by the error state's Retry; read by the union effect to re-run it. */
  let unionRetry = $state(0);

  $effect(() => {
    if (activeTab !== 'all') return;
    const q = query;
    const p = unionPage;
    const semantic = unionSemanticOptInFor === q;
    void unionRetry;
    unionLoading = true;
    unionError = null;
    countClient
      .unionSearch({ q, page: p, perPage: unionPerPage, semantic, searches: collectionSearches })
      .then((r) => {
        unionResponse = r;
        unionLoading = false;
      })
      .catch((e: unknown) => {
        if (isAbortError(e)) return; // superseded — a newer union call settles the state
        // Operator detail to the console; the page says it in the reader's language.
        console.error('[iwac-search] union search failed', e);
        unionError = e instanceof Error ? e.message : String(e);
        unionResponse = null;
        unionLoading = false;
      });
  });

  /**
   * Same contract as App.svelte (lib/semanticFallback.ts): the union lists
   * keyword matches, and the content leg's related documents are offered
   * behind an opt-in. Merged with the entity collection and labelled "N
   * results", a vector top-k would read as a federated finding — the
   * strongest claim on the site. Keyed to the query so the opt-in pages
   * within it without carrying over to the next.
   */
  let unionSemanticOptInFor = $state<string | null>(null);
  const unionSemantic = $derived(semanticView(unionResponse, query));

  /**
   * The merged ranking is capped rather than fully pageable. Deep paging a
   * union has no stable meaning — the interleaving of two collections shifts
   * as scores tighten — and nobody reads to page 51 of a relevance list. The
   * per-collection tabs page through everything, which is where a user who
   * genuinely wants the tail should be.
   */
  const UNION_MAX_PAGES = 50;

  const unionNaturalPages = $derived(
    unionResponse ? Math.max(1, Math.ceil(unionResponse.found / unionPerPage)) : 1,
  );
  const unionTotalPages = $derived(Math.min(UNION_MAX_PAGES, unionNaturalPages));
  /** True when the cap is actually hiding pages, not merely equal to them. */
  const unionCapped = $derived(unionNaturalPages > UNION_MAX_PAGES);

  /** The merged list — where focus and the scroll land on a page change. */
  let unionListEl: HTMLElement | null = $state(null);
  let rootEl: HTMLElement | null = $state(null);

  /**
   * Union paging used to set the page and nothing else: no scroll, no focus
   * (the pressed pager button re-renders, so focus fell to <body>) and no
   * announcement — on the tab every masthead search lands on. Same landing
   * as App's pager now.
   */
  function changeUnionPage(next: number): void {
    if (next === unionPage) return;
    unionPage = next;
    landOnResults(unionListEl);
  }

  /**
   * The offer and the banner are different buttons: focus follows to the
   * other one once the union has answered (the banner only exists then), or
   * else to the merged list.
   */
  const unionSemanticRefocus = refocusAfterResponse(
    () => rootEl?.querySelector<HTMLElement>('.iwac-search__semantic-btn'),
    () => unionListEl,
  );
  $effect(() => unionSemanticRefocus.settle(unionLoading));

  function setUnionSemantic(optIn: boolean): void {
    unionSemanticRefocus.arm(unionLoading);
    unionSemanticOptInFor = optIn ? query : null;
    unionPage = 1;
  }

  /** The notice and its Retry are replaced by the answer: focus goes to the list. */
  function retryUnion(): void {
    unionRetry += 1;
    void refocus(() => unionListEl);
  }

  /** The union tab's sentence for the live region — App speaks for the other tabs. */
  const unionAnnouncement = $derived(
    activeTab === 'all' && !unionLoading
      ? resultAnnouncement(
          {
            response: unionResponse,
            offered: unionSemantic.related,
            semanticOnly: unionSemantic.only,
            page: unionPage,
            totalPages: unionTotalPages,
          },
          i18n,
        )
      : '',
  );

  /**
   * A chip clicked on a union card hands off to the right per-collection
   * tab, pre-filtered via bootstrap.initial_filters — union responses have
   * no facets, so filtering happens where the facet panel lives.
   */
  function handleUnionChip(field: string, value: string, nextChecked: boolean): void {
    if (!nextChecked) return; // nothing is ever active on the union tab
    const target: TabId =
      field === 'entity_type_s' || field === 'is_part_of_ss' ? 'entities' : 'content';
    seed.handOff(target, field, value);
    activeTab = focusTab = target;
    // The card and its chip leave with this tab: land on the one now open.
    void refocus(() => document.getElementById(`iwac-fed-tab-${target}`));
  }

  // Mirror state into the URL so a federated search is shareable /
  // bookmarkable. A changed committed query or tab PUSHES (back-button-able,
  // matching the per-collection App); the first sync after mount replaces.
  // The early return when the URL already matches is what keeps popstate
  // re-hydration from pushing a duplicate entry. A typing burst writes one
  // entry, not one per debounced commit (lib/urlState.ts, createTypingBurst).
  let prevUrlState: { q: string; tab: TabId } | null = null;
  const typingBurst = createTypingBurst();
  let typingCommit = false;
  $effect(() => {
    if (typeof window === 'undefined') return;
    const next = { q: query, tab: activeTab };
    const url = new URL(window.location.href);
    if (next.q) {
      url.searchParams.set('q', next.q);
    } else {
      url.searchParams.delete('q');
    }
    url.searchParams.set('tab', next.tab);

    const prev = prevUrlState;
    prevUrlState = next;
    const typed = typingCommit;
    typingCommit = false;
    let continuesBurst = false;
    if (typed) continuesBurst = typingBurst.typed();
    else typingBurst.end();
    if (url.toString() === window.location.href) return;
    if (prev === null || continuesBurst) {
      window.history.replaceState(window.history.state, '', url.toString());
    } else {
      window.history.pushState(window.history.state, '', url.toString());
    }
  });

  /** The search box, so Back/Forward can cancel its pending commit (as App does). */
  let searchInput: ReturnType<typeof SearchInput> | null = $state(null);

  // Back / forward → re-hydrate query + tab from the URL.
  $effect(() => {
    if (typeof window === 'undefined') return;
    const onPop = (): void => {
      const params = new URLSearchParams(window.location.search);
      const q = params.get('q') ?? '';
      if (q !== query) unionPage = 1;
      query = q;
      inputValue = q;
      // Cancels a commit still pending from typing just before Back: within
      // the debounce window it used to land after this and undo the pop.
      searchInput?.reset(q);
      seed.end();
      activeTab = focusTab = readTabFromUrl();
    };
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  });

  /**
   * SearchInput owns the debounce and the clear button, and calls this for
   * both — so committing a typed query and clearing it are the same path.
   */
  function commitQuery(next: string): void {
    inputValue = next;
    // Stop re-seeding the hand-off on a later tab switch. A filter already
    // applied inside the mounted tab stays applied — same as typing a new
    // query on /search, where filters are the scope you search WITHIN.
    seed.end();
    if (next.trim() !== query) {
      typingCommit = true;
      // A new query restarts the merged list — in the handler, not in an
      // effect that watched `query` to undo a write it could not see coming.
      unionPage = 1;
    }
    query = next.trim();
  }

  function selectTab(id: TabId): void {
    if (id === activeTab) return;
    // A tab the reader chose is not the hand-off's mount: returning to the
    // seeded tab must not re-apply a filter they may have removed there.
    seed.end();
    activeTab = focusTab = id;
  }

  /** Switch from the union "All" tab's inline filter guidance to a faceted tab. */
  function switchToTab(id: 'content' | 'entities'): void {
    selectTab(id);
    // The union panel unmounts with the button that was clicked: land on the chosen tab.
    void refocus(() => document.getElementById(`iwac-fed-tab-${id}`));
  }

  const hasContentTab = tabs.some((tab) => tab.id === 'content');
  const hasEntitiesTab = tabs.some((tab) => tab.id === 'entities');

  /** Tab order: the merged ranking first, then the per-collection views. */
  const tabIds: TabId[] = ['all', ...tabs.map((tab) => tab.id)];

  /**
   * Keyboard support for the roving-tabindex tablist (WAI-ARIA tabs
   * pattern, manual activation): arrows move focus, Home/End jump to the
   * ends, Enter/Space (the buttons' own click) select. Without this, the
   * inactive tabs (tabindex="-1") are unreachable by keyboard entirely.
   */
  function onTablistKeydown(e: KeyboardEvent): void {
    if (e.altKey || e.ctrlKey || e.metaKey) return; // Alt+Left is Back
    const idx = tabIds.indexOf(focusTab);
    let nextIdx: number;
    switch (e.key) {
      case 'ArrowRight':
        nextIdx = (idx + 1) % tabIds.length;
        break;
      case 'ArrowLeft':
        nextIdx = (idx - 1 + tabIds.length) % tabIds.length;
        break;
      case 'Home':
        nextIdx = 0;
        break;
      case 'End':
        nextIdx = tabIds.length - 1;
        break;
      default:
        return;
    }
    const next = tabIds[nextIdx];
    if (!next) return;
    e.preventDefault();
    focusTab = next;
    document.getElementById(`iwac-fed-tab-${next}`)?.focus();
  }

  /** Leaving the tablist hands the tab stop back to the selected tab. */
  function onTablistFocusout(e: FocusEvent): void {
    const next = e.relatedTarget;
    if (!(next instanceof Node && (e.currentTarget as HTMLElement).contains(next))) {
      focusTab = activeTab;
    }
  }

  function tabLabel(id: TabId): string {
    if (id === 'all') return t('tab_all');
    return id === 'entities' ? t('tab_entities') : t('tab_content');
  }

  function countLabel(id: string): string {
    if (id === 'all') {
      // The collections share no document, so their counts add up to the
      // merged list's own total.
      const values = tabs.map((tab) => counts[tab.id]);
      if (values.some((v) => typeof v !== 'number')) return '';
      return formatNumber(values.reduce((a: number, b) => a + (b as number), 0));
    }
    const n = counts[id];
    return typeof n === 'number' ? formatNumber(n) : '';
  }

  /**
   * The active tab's per-collection bootstrap, plus any union-chip filter
   * hand-off. Deliberately does NOT depend on `query` — that arrives as a
   * live prop (App's `sharedQuery`), so typing a new query updates the
   * mounted tab in place. Only a TAB switch remounts (see the {#key}
   * below), which is honest: it's a different collection, different facets,
   * different sort vocabulary.
   */
  const activeBootstrap = $derived.by<IwacBootstrap>(() => {
    const base = tabs.find((tab) => tab.id === activeTab)?.bootstrap ?? tabs[0].bootstrap;
    return {
      ...base,
      initial_filters: seed.filtersFor(activeTab),
    };
  });
</script>

<div class="iwac-fed" bind:this={rootEl}>
  <!-- Bubbling delegations from the input inside (see App's search form). -->
  <!-- svelte-ignore a11y_no_noninteractive_element_interactions -->
  <div
    class="iwac-fed__search"
    role="search"
    onfocusout={() => typingBurst.end()}
    onkeydown={(e) => e.key === 'Enter' && typingBurst.end()}
  >
    <SearchInput
      bind:this={searchInput}
      value={inputValue}
      placeholder={t('search_everything')}
      ariaLabel={t('search_everything')}
      onChange={commitQuery}
      describedBy="iwac-syntax-hint-federated"
    />
  </div>
  <SearchSyntaxHint id="iwac-syntax-hint-federated" />

  <!-- Focus lives on the tab buttons (roving tabindex); the tablist itself
       only routes arrow keys, so it needs no tabindex of its own. -->
  <!-- svelte-ignore a11y_interactive_supports_focus -->
  <div
    class="iwac-fed__tabs"
    role="tablist"
    aria-label={t('result_types')}
    onkeydown={onTablistKeydown}
    onfocusout={onTablistFocusout}
  >
    {#each tabIds as id (id)}
      <button
        type="button"
        role="tab"
        id="iwac-fed-tab-{id}"
        aria-selected={id === activeTab}
        aria-controls="iwac-fed-panel"
        class={[
          'iwac-fed__tab',
          {
            'iwac-fed__tab--active': id === activeTab,
            'iwac-fed__tab--empty': id !== 'all' && countsReady && (counts[id] ?? 0) === 0,
          },
        ]}
        tabindex={id === focusTab ? 0 : -1}
        onclick={() => selectTab(id)}
      >
        <span class="iwac-fed__tab-label">{tabLabel(id)}</span>
        {#if countLabel(id) !== ''}
          <span class="iwac-fed__tab-count">{countLabel(id)}</span>
        {/if}
      </button>
    {/each}
  </div>

  <!-- The union tab's live region; persistent, so it announces (App speaks
       for the per-collection tabs). -->
  <p class="iwac-sr-only" role="status">{unionAnnouncement}</p>

  <div
    class="iwac-fed__panel"
    id="iwac-fed-panel"
    role="tabpanel"
    aria-labelledby="iwac-fed-tab-{activeTab}"
  >
    {#if activeTab === 'all'}
      <!-- Union tab: one merged relevance ranking across both collections
           (no facets — union responses carry none; the per-collection tabs
           keep the full faceted experience). -->
      <div class="iwac-fed__union" aria-busy={unionLoading} tabindex="-1" bind:this={unionListEl}>
        <!-- The heading the per-collection tabs get from App: without it the
             merged list's card titles sat a level below a heading that was
             never there. -->
        {#if headingLevel === 3}
          <h3 class="iwac-sr-only">{t('results_heading')}</h3>
        {:else}
          <h2 class="iwac-sr-only">{t('results_heading')}</h2>
        {/if}
        {#if unionError}
          <div class="iwac-fed__union-error" role="alert">
            <strong>{t('search_unavailable')}</strong>
            <span>{t('search_failed_hint')}</span>
            <button type="button" onclick={retryUnion}>{t('retry_search')}</button>
          </div>
        {:else if unionLoading && !unionResponse}
          <p class="iwac-fed__union-status">{t('searching')}</p>
        {:else if unionResponse}
          {#if unionResponse.found === 0}
            <!-- The union tab has no filters: avoid telling the reader to
                 remove a nonexisting filter, and still offer related documents. -->
            <div class="iwac-fed__union-empty">
              <strong>{t('no_results_title')}</strong>
              <p class="iwac-fed__union-status">
                {query.trim() !== '' ? t('results_empty_no_filters') : t('corpus_empty')}
              </p>
            </div>
            {#if unionSemantic.offer}
              <SemanticFallback
                found={unionSemantic.related}
                {query}
                shown={false}
                onShow={() => setUnionSemantic(true)}
                onHide={() => setUnionSemantic(false)}
              />
            {/if}
          {:else}
            {#if unionSemantic.blended}
              <!-- Opted in: rendered, but never unlabelled. -->
              <SemanticFallback
                found={unionSemantic.related}
                matches={unionResponse.keyword_found ?? 0}
                {query}
                shown={true}
                onShow={() => setUnionSemantic(true)}
                onHide={() => setUnionSemantic(false)}
              />
            {/if}
            <div class="iwac-fed__union-bar">
              <p class="iwac-fed__union-count">
                <span class="iwac-fed__union-n">{formatNumber(unionResponse.found)}</span>
                <span>
                  {i18n.tp(unionSemantic.only ? 'semantic_result' : 'result', unionResponse.found)}
                </span>
              </p>
              {#if hasContentTab && hasEntitiesTab}
                <p class="iwac-fed__union-filter-hint">
                  {t('union_filter_hint')}
                  <button
                    type="button"
                    class="iwac-fed__union-switch"
                    onclick={() => switchToTab('content')}
                  >
                    {t('tab_content')}
                  </button>
                  {t('union_filter_or')}
                  <button
                    type="button"
                    class="iwac-fed__union-switch"
                    onclick={() => switchToTab('entities')}
                  >
                    {t('tab_entities')}
                  </button>
                </p>
              {/if}
            </div>
            <ol class="iwac-fed__union-list">
              {#each unionResponse.hits as hit (hit.document.id)}
                <li>
                  <ResultItem {hit} activeFilters={{}} onFacetToggle={handleUnionChip} />
                </li>
              {/each}
            </ol>
            {#if unionTotalPages > 1}
              <Pagination
                currentPage={unionPage}
                totalPages={unionTotalPages}
                onPageChange={changeUnionPage}
              />
            {/if}
            {#if unionCapped && unionPage >= unionTotalPages}
              <!-- Only at the cap: saying this up front would read as a
                   limitation on a list most people never page through. -->
              <p class="iwac-fed__cap">{t('union_cap_hint')}</p>
            {/if}
            {#if unionSemantic.offer}
              <SemanticFallback
                found={unionSemantic.related}
                {query}
                shown={false}
                onShow={() => setUnionSemantic(true)}
                onHide={() => setUnionSemantic(false)}
              />
            {/if}
          {/if}
        {/if}
      </div>
    {:else}
      {#key activeTab}
        <App bootstrap={activeBootstrap} showSearchBox={false} sharedQuery={query} {headingLevel} />
      {/key}
    {/if}
  </div>
</div>

<style>
  .iwac-fed {
    display: flex;
    flex-direction: column;
    gap: var(--space-4, 1rem);
    color: var(--ink, #13161c);
  }

  /*
   * Shared query box. The field itself is SearchInput (same component the
   * per-tab surfaces use); it fills the column like the per-collection
   * surfaces' box — the 44rem measure it used to stop at left an empty half
   * beside it.
   */
  .iwac-fed__search {
    max-width: none;
  }
  .iwac-fed__search :global(.iwac-input) {
    width: 100%;
  }

  /*
   * End-of-merged-list note. Quiet — it is guidance at a boundary, not a
   * warning: the answer is almost always to narrow the query or switch to a
   * per-collection tab, both of which are one click away.
   */
  .iwac-fed__cap {
    margin: var(--space-4, 1rem) 0 0;
    color: var(--ink-subtle, #5a5e63);
    font-size: var(--text-sm, 0.9375rem);
    text-align: center;
  }

  /*
   * Result-type tabs — the stack's RULED tab (the grammar of the theme's
   * "How to cite" strip): a sentence-case strip on a hairline (tracked
   * capitals are the masthead nav's and the datelines' alone), ink labels,
   * and the selected tab in ink-strong over a 2px --primary underline. No
   * fill, no pill, no radius: a filled tab was
   * the one control here DESIGN-PHILOSOPHY rules out by name, and it needed
   * twenty !importants to beat the theme's button base. The descendant
   * selectors below outrank that base's hover rule
   * (button:hover:not(:disabled):not(.disabled)) on specificity alone.
   */
  .iwac-fed__tabs {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-6, 1.5rem);
    border-block-end: 1px solid var(--border, #ced1d6);
  }
  .iwac-fed__tabs .iwac-fed__tab {
    display: inline-flex;
    align-items: baseline;
    gap: 0.4rem;
    margin: 0 0 -1px; /* sit the underline on the strip's hairline */
    padding: var(--space-2, 0.5rem) 0;
    background: none;
    color: var(--ink, #13161c);
    border: 0;
    border-block-end: 2px solid transparent;
    border-radius: 0;
    font: inherit;
    font-size: var(--text-sm, 0.9375rem);
    font-weight: 600;
    transition:
      color var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1)),
      border-color var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1));
  }
  .iwac-fed__tabs .iwac-fed__tab:hover:not(:disabled) {
    background: none;
    color: var(--ink-strong, #05070c);
    border-color: transparent;
    border-block-end-color: var(--border-strong, #aeb1b7);
  }
  .iwac-fed__tabs .iwac-fed__tab--active,
  .iwac-fed__tabs .iwac-fed__tab--active:hover:not(:disabled) {
    color: var(--ink-strong, #05070c);
    border-block-end-color: var(--primary, #18298d);
  }
  /* An empty tab steps down by colour, never by opacity: it is still a
     control, and --muted is the token built to clear 4.5:1. */
  .iwac-fed__tabs .iwac-fed__tab--empty:not(.iwac-fed__tab--active):not(:hover) {
    color: var(--muted, #66696e);
  }
  .iwac-fed__tabs .iwac-fed__tab:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
  .iwac-fed__tab-count {
    font-variant-numeric: tabular-nums;
    color: var(--ink-subtle, #5a5e63);
  }

  /* Union "All" tab — a lean merged list (ResultItem rows + pagination). */
  .iwac-fed__union {
    display: flex;
    flex-direction: column;
    gap: var(--space-3, 0.75rem);
    min-width: 0;
  }
  /* Focused programmatically after a page change; :focus-visible untouched. */
  .iwac-fed__union:focus:not(:focus-visible) {
    outline: none;
  }
  .iwac-fed__union-bar {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: var(--space-1, 0.25rem) var(--space-4, 1rem);
    padding-block-end: var(--space-2, 0.5rem);
    border-block-end: 2px solid var(--ink-strong, #05070c);
  }
  /* The ruled ledger of ResultsList: hairlines between rows, closed top and
     bottom, and none of the theme's `ol li` spacing. */
  .iwac-fed__union-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    border-block-end: 1px solid var(--border-light, #e2e5e8);
  }
  .iwac-fed__union-list > li {
    margin: 0;
    border-block-start: 1px solid var(--border-light, #e2e5e8);
  }
  .iwac-fed__union-count {
    margin: 0;
    display: inline-flex;
    align-items: baseline;
    gap: 0.375rem;
    color: var(--ink-light, #3f4349);
    font-size: var(--text-sm, 0.9375rem);
    font-weight: 500;
  }
  .iwac-fed__union-n {
    color: var(--ink-strong, #05070c);
    font-family: var(
      --font-headings,
      'Besley',
      'Source Serif 4',
      Georgia,
      'Times New Roman',
      serif
    );
    font-size: var(--text-xl, 1.5rem);
    font-weight: 800;
    line-height: 1;
    font-variant-numeric: normal;
    font-feature-settings:
      'kern' 1,
      'liga' 1,
      'lnum' 1;
    letter-spacing: var(--tracking-display, -0.01em);
  }
  .iwac-fed__union-filter-hint {
    margin: 0;
    color: var(--ink-subtle, #5a5e63);
    font-size: var(--text-xs, 0.8125rem);
    line-height: var(--line-height-normal, 1.5);
  }
  .iwac-fed__union-switch {
    display: inline;
    margin: 0;
    padding: 0.15rem 0;
    border: 0;
    border-radius: 0;
    background: none;
    box-shadow: none;
    color: var(--primary-hover, #132278);
    font: inherit;
    font-weight: 600;
    text-decoration: underline;
    text-underline-offset: 2px;
    cursor: pointer;
  }
  .iwac-fed__union-switch:hover:not(:disabled):not(.disabled) {
    background: none;
    color: var(--primary-hover, #132278);
    box-shadow: none;
    transform: none;
  }
  .iwac-fed__union-switch:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
  .iwac-fed__union-empty {
    padding: var(--space-8, 2rem) var(--space-4, 1rem);
    border-block-end: 1px solid var(--border-light, #e2e5e8);
    text-align: center;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--space-2, 0.5rem);
  }
  .iwac-fed__union-empty strong {
    color: var(--ink-strong, #05070c);
    font-size: var(--text-lg, 1.1875rem);
  }
  .iwac-fed__union-status {
    margin: 0;
    color: var(--ink-subtle, #5a5e63);
    font-size: var(--text-sm, 0.9375rem);
  }

  @media (max-width: 767px) {
    .iwac-fed {
      gap: var(--space-3, 0.75rem);
    }
    .iwac-fed__tabs {
      gap: var(--space-4, 1rem);
    }
    .iwac-fed__tabs .iwac-fed__tab {
      min-height: var(--size-control-lg, 2.75rem);
      align-items: center;
    }
    .iwac-fed__union {
      gap: var(--space-2, 0.5rem);
    }
    .iwac-fed__union-bar {
      padding-block-end: var(--space-1, 0.25rem);
    }
    .iwac-fed__union-n {
      font-size: var(--text-lg, 1.1875rem);
    }
  }

  .iwac-fed__union-error {
    align-items: flex-start;
    background: color-mix(in oklab, var(--error, #c9222b) 12%, var(--surface, #fdfcfb));
    border: 1px solid color-mix(in oklab, var(--error, #c9222b) 35%, transparent);
    border-radius: var(--radius-md, 0);
    padding: var(--space-4, 1rem);
    color: var(--ink-strong, #05070c);
    display: flex;
    flex-direction: column;
    gap: var(--space-1, 0.25rem);
  }
</style>
