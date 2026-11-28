import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushSync, mount, unmount } from 'svelte';
import App from '../../src/svelte/App.svelte';
import type { IwacBootstrap } from '../../src/svelte/lib/types';

/**
 * #137 (WCAG 2.4.3): opting into related documents swaps the offer for the
 * banner only once the opted-in search answers. Focus used to be looked after
 * one tick after the click — the skeleton (full mode) or the offer itself
 * (compact) was still on screen — and fell to <body> with the response. The
 * real App is mounted against a stubbed Typesense whose opted-in answer waits
 * until the test releases it. The federated union tab: federatedApp.test.ts.
 */

const TOKEN = { key: 'k', expires_at: 2 ** 31, host: '', collection: 'iwac_current' };
let tokenSeq = 0;

function bootstrap(mode: IwacBootstrap['mode']): IwacBootstrap {
  return {
    block_id: `focus-${mode}`,
    mode,
    locale: 'en',
    locked_filters: '',
    prominent_facets: [],
    default_sort: '_text_match:desc',
    results_per_page: 10,
    collection_alias: 'iwac_current',
    query_by: 'title_txt,embedding',
    // A fresh token endpoint per mount: the key cache is keyed by endpoint.
    endpoints: { token: `/token-focus-${++tokenSeq}`, search: '/search-api/multi_search' },
  };
}

type Search = { query_by?: string; per_page?: number };

const hits = (n: number) =>
  Array.from({ length: n }, (_, i) => ({
    document: { id: String(i + 1), title: `Tabaski ${i + 1}`, type_s: 'article' },
  }));

/** Three keyword matches, twenty with the vector leg; the opted-in list waits for `release`. */
function serve(): { release: () => void } {
  let release: () => void = () => {};
  const gate = new Promise<void>((resolve) => {
    release = resolve;
  });
  vi.stubGlobal(
    'matchMedia',
    vi.fn(() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} })),
  );
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      if (String(url).includes('/token-')) {
        return new Response(JSON.stringify(TOKEN), { status: 200 });
      }
      const searches = (JSON.parse(String(init?.body ?? '{}')) as { searches?: Search[] }).searches;
      const main = searches?.[0];
      const optedIn = main?.per_page !== 0 && Boolean(main?.query_by?.includes('embedding'));
      if (optedIn) await gate;
      return new Response(
        JSON.stringify({
          // The list, then the count of the population not listed.
          results: (searches ?? []).map((_, i) =>
            i === 0
              ? { hits: hits(3), found: optedIn ? 20 : 3, page: 1 }
              : { hits: [], found: optedIn ? 3 : 20, page: 1 },
          ),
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
});

const semanticButton = () =>
  document.querySelector<HTMLButtonElement>('.iwac-search__semantic-btn');

describe.each(['full', 'compact'] as const)('App (%s): the related-documents toggle', (mode) => {
  it('keeps focus once the opted-in search answers', async () => {
    const { release } = serve();
    app = mount(App, {
      target: document.body,
      props: { bootstrap: bootstrap(mode), sharedQuery: 'tabaski' },
    });
    flushSync();

    const offer = await vi.waitFor(() => {
      const button = semanticButton();
      if (!button?.closest('.iwac-search__semantic-offer')) throw new Error('no offer yet');
      return button;
    });
    offer.focus();
    offer.click();
    flushSync();
    await new Promise((resolve) => setTimeout(resolve, 20));

    release();
    await vi.waitFor(() => {
      expect(document.querySelector('.iwac-search__semantic-banner')).not.toBeNull();
      expect(document.activeElement).toBe(semanticButton());
      expect(document.activeElement?.closest('.iwac-search__semantic-banner')).not.toBeNull();
    });
  });
});
