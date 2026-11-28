import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushSync, mount, unmount } from 'svelte';
import FederatedApp from '../../src/svelte/components/FederatedApp.svelte';
import type { IwacBootstrap, IwacFederatedBootstrap } from '../../src/svelte/lib/types';

/**
 * The federated page's own wiring (FederatedApp.svelte), mounted for real on
 * the Everything tab with a stubbed Typesense: what focus and the search box
 * do around a response, which the library tests cannot see (#137).
 */

const TOKEN = { key: 'k', expires_at: 2 ** 31, host: '', collection: 'iwac_current' };
let tokenSeq = 0;

function tab(
  id: 'content' | 'entities',
  collection: string,
  queryBy: string,
  token: string,
): IwacBootstrap {
  return {
    block_id: `fed-${id}`,
    mode: 'full',
    card: id === 'entities' ? 'entity' : 'content',
    locked_filters: '',
    prominent_facets: [],
    default_sort: '_text_match:desc',
    results_per_page: 10,
    collection_alias: collection,
    query_by: queryBy,
    endpoints: { token, search: '/search-api/multi_search' },
  };
}

function bootstrap(query: string): IwacFederatedBootstrap {
  // A fresh token endpoint per mount: the key cache is keyed by endpoint.
  const token = `/token-fed-${++tokenSeq}`;
  return {
    variant: 'federated',
    locale: 'en',
    initial_query: query,
    default_tab: 'content',
    tabs: [
      { id: 'content', bootstrap: tab('content', 'iwac_current', 'title_txt,embedding', token) },
      { id: 'entities', bootstrap: tab('entities', 'iwac_index_current', 'title', token) },
    ],
    endpoints: { token, search: '/search-api/multi_search' },
  };
}

type Body = { union?: boolean; searches?: Array<{ query_by?: string }> };

const hits = (n: number) =>
  Array.from({ length: n }, (_, i) => ({
    document: { id: String(i + 1), title: `Tabaski ${i + 1}`, type_s: 'article' },
  }));

/**
 * Three keyword matches, twenty in the hybrid count: the offer shows. The
 * opted-in union answers only when `release` is called, so the test can look
 * at the page while it waits.
 */
function serve(): { release: () => void } {
  let release: () => void = () => {};
  const blendedGate = new Promise<void>((resolve) => {
    release = resolve;
  });
  // The per-collection tab's App watches the viewport (its filter drawer).
  vi.stubGlobal(
    'matchMedia',
    vi.fn(() => ({
      matches: false,
      addEventListener: () => {},
      removeEventListener: () => {},
    })),
  );
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      if (String(url).includes('/token-')) {
        return new Response(JSON.stringify(TOKEN), { status: 200 });
      }
      const body = JSON.parse(String(init?.body ?? '{}')) as Body;
      if (body.union) {
        // The listed legs drop `embedding` until the reader opts in.
        const optedIn = (body.searches ?? []).some((s) => s.query_by?.includes('embedding'));
        if (optedIn) await blendedGate;
        return new Response(JSON.stringify({ hits: hits(3), found: optedIn ? 20 : 3, page: 1 }), {
          status: 200,
        });
      }
      return new Response(
        JSON.stringify({
          results: (body.searches ?? []).map(() => ({ hits: [], found: 10, page: 1 })),
        }),
        { status: 200 },
      );
    }),
  );
  return { release };
}

let app: ReturnType<typeof mount> | null = null;

afterEach(() => {
  if (app) void unmount(app);
  app = null;
  document.body.innerHTML = '';
  vi.unstubAllGlobals();
  window.history.replaceState(null, '', '/');
});

function start(query: string, search: string): void {
  window.history.replaceState(null, '', `/search/everything${search}`);
  app = mount(FederatedApp, { target: document.body, props: { bootstrap: bootstrap(query) } });
  flushSync();
}

const semanticButton = () =>
  document.querySelector<HTMLButtonElement>('.iwac-search__semantic-btn');

describe('FederatedApp', () => {
  it('keeps focus on the related-documents toggle once the opted-in union answers', async () => {
    const { release } = serve();
    start('tabaski', '?q=tabaski&tab=all');

    const offer = await vi.waitFor(() => {
      const button = semanticButton();
      if (!button?.closest('.iwac-search__semantic-offer')) throw new Error('no offer yet');
      return button;
    });
    offer.focus();
    offer.click();
    flushSync();
    // Waiting on the response: the offer is still there, and still focused.
    await new Promise((resolve) => setTimeout(resolve, 20));
    expect(document.activeElement).toBe(offer);

    release();
    await vi.waitFor(() => {
      expect(document.querySelector('.iwac-search__semantic-banner')).not.toBeNull();
      // It used to fall to <body> here, when the banner replaced the offer.
      expect(document.activeElement).toBe(semanticButton());
      expect(document.activeElement?.closest('.iwac-search__semantic-banner')).not.toBeNull();
    });
  });

  it('Back within the debounce is not undone by the query being typed', async () => {
    serve();
    start('', '?tab=all');
    const input = document.querySelector<HTMLInputElement>('.iwac-input__field');
    if (!input) throw new Error('no search box');

    input.value = 'nig';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    flushSync(); // a keystroke and Back are separate tasks: the box renders between
    // Back, before the 250 ms debounce commits "nig", to an entry with the
    // same (empty) query: the box's `value` does not change, so only a reset
    // cancels the pending commit, which used to land and push q=nig.
    window.history.replaceState(null, '', '/search/everything?tab=content');
    window.dispatchEvent(new PopStateEvent('popstate'));
    flushSync();

    await new Promise((resolve) => setTimeout(resolve, 400));
    flushSync();
    expect(input.value).toBe('');
    const url = new URL(window.location.href);
    expect(url.searchParams.get('q')).toBeNull();
    expect(url.searchParams.get('tab')).toBe('content');
  });
});
