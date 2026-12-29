<script lang="ts">
  /**
   * Minimal mount harness for editorial-redesign regression tests in
   * tests/client/editorialRedesign.test.ts. Provides the i18n and heading
   * contexts the real components expect without touching the network.
   */
  import { provideI18n } from '../../src/svelte/lib/i18nContext';
  import { provideHeadingLevel } from '../../src/svelte/lib/headings';
  import type { Locale } from '../../src/svelte/lib/i18n';
  import type {
    ActiveFilters,
    IwacHit,
    IwacSearchResponse,
    ViewMode,
  } from '../../src/svelte/lib/types';
  import SearchSyntaxHint from '../../src/svelte/components/SearchSyntaxHint.svelte';
  import ResultSummary from '../../src/svelte/components/ResultSummary.svelte';
  import ResultsList from '../../src/svelte/components/ResultsList.svelte';
  import ResultItem from '../../src/svelte/components/ResultItem.svelte';
  import Drawer from '../../src/svelte-shared/components/Drawer.svelte';

  interface Props {
    locale?: Locale;
    surface: 'syntax' | 'summary' | 'empty-list' | 'drawer' | 'card';
    activeFilters?: ActiveFilters;
    hit?: IwacHit;
    layout?: ViewMode;
    onClose?: () => void;
  }

  const {
    locale = 'en',
    surface,
    activeFilters = {},
    hit,
    layout = 'list',
    onClose,
  }: Props = $props();

  // svelte-ignore state_referenced_locally
  provideI18n(locale, 'content');
  provideHeadingLevel(2);

  const noop = (): void => {};

  const emptyResponse: IwacSearchResponse = {
    found: 0,
    page: 1,
    request_params: { q: 'introuvable', per_page: 10 },
    search_time_ms: 42,
    hits: [],
  };
</script>

{#if surface === 'syntax'}
  <SearchSyntaxHint id="iwac-syntax-hint-test" />
{:else if surface === 'summary'}
  <ResultSummary
    found={1284}
    filters={activeFilters}
    yearRange={null}
    onRemoveChip={noop}
    onClearAll={noop}
  />
{:else if surface === 'empty-list'}
  <ResultsList
    response={emptyResponse}
    perPage={10}
    onPageChange={noop}
    {activeFilters}
    onFacetToggle={noop}
  />
{:else if surface === 'drawer'}
  <Drawer open={true} onClose={onClose ?? noop} title="Filtres" closeLabel="Fermer les filtres">
    <p>Contenu du tiroir</p>
  </Drawer>
{:else if surface === 'card' && hit}
  <ResultItem {hit} {activeFilters} onFacetToggle={noop} {layout} />
{/if}
