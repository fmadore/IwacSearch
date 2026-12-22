import { afterEach, describe, expect, it, vi } from 'vitest';
import { defined } from './defined';
import { TypesenseClient } from '../../src/svelte/lib/typesense';
import type { IwacBootstrap } from '../../src/svelte/lib/types';

/**
 * Request shapes and ordering for the client's multi-search calls — the parts
 * no other test pinned: which sub-searches a search carries (the year span,
 * S-02), what the federated union and count calls send (S-14), and that a
 * newer search always beats an older one still waiting on its key (S-09).
 */

const TOKEN = { key: 'k', expires_at: 2 ** 31, host: '', collection: 'iwac_current' };

let tokenSeq = 0;

function bootstrap(overrides: Partial<IwacBootstrap> = {}): IwacBootstrap {
  return {
    block_id: 'test',
    mode: 'full',
    locked_filters: '',
    prominent_facets: ['country_ss'],
    default_sort: '_text_match:desc',
    results_per_page: 10,
    collection_alias: 'iwac_current',
    // A fresh token endpoint per client: the key cache is module-scoped and
    // keyed by endpoint, so tests never share (or wait on) each other's mint.
    endpoints: { token: `/token-${++tokenSeq}`, search: '/search-api/multi_search' },
    ...overrides,
  } as IwacBootstrap;
}

type Body = { searches?: Array<Record<string, unknown>>; union?: boolean };

function serve(
  answer: (body: Body, url: string) => unknown,
  tokenGate?: Promise<void>,
): { bodies: Body[]; urls: string[] } {
  const bodies: Body[] = [];
  const urls: string[] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      if (String(url).includes('/token-')) {
        await tokenGate;
        return new Response(JSON.stringify(TOKEN), { status: 200 });
      }
      const body = JSON.parse(String(init?.body ?? '{}')) as Body;
      bodies.push(body);
      urls.push(String(url));
      return new Response(JSON.stringify(answer(body, String(url))), { status: 200 });
    }),
  );
  return { bodies, urls };
}

const page = (found: number, extra: object = {}) => ({ hits: [], found, page: 1, ...extra });

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe('search()', () => {
  it('appends the year-span sub-search: browse, locked filters only, stats only', async () => {
    const { bodies } = serve(() => ({
      results: [
        page(3),
        page(0, { facet_counts: [{ field_name: 'pub_year', counts: [] }] }),
        page(3),
        page(0, {
          facet_counts: [{ field_name: 'pub_year', counts: [], stats: { min: 1912, max: 2026 } }],
        }),
      ],
    }));
    const client = new TypesenseClient(bootstrap({ locked_filters: 'type_s:=reference' }));
    const out = await client.search({
      q: 'islam',
      activeFilters: { country_ss: ['Niger'] },
      yearRange: { from: 1990 },
      withYearDistribution: true,
      withYearSpan: true,
    });

    const searches = defined(bodies[0]?.searches, 'the searches sent');
    expect(searches).toHaveLength(5); // main, histogram, other count, span, open facet
    const span = defined(searches[3], 'the span sub-search');
    expect(span).toMatchObject({ q: '*', facet_by: 'pub_year', max_facet_values: 1, per_page: 0 });
    expect(span.filter_by).toBe('type_s:=reference');
    expect(out.span).toEqual({ min: 1912, max: 2026 });
    expect(out.response.keyword_found).toBe(3);
  });

  /**
   * Ticking one country must leave the others to tick: counted under its own
   * selection, a single-valued facet listed only the value already chosen.
   */
  it('counts a facet that has a selection without that selection', async () => {
    const { bodies } = serve(() => ({
      results: [
        page(3, {
          facet_counts: [
            { field_name: 'country_ss', counts: [{ value: 'Rare', count: 3 }] },
            { field_name: 'type_s', counts: [{ value: 'article', count: 3 }] },
          ],
        }),
        page(9, {
          facet_counts: [
            {
              field_name: 'country_ss',
              counts: [
                { value: 'Togo', count: 9 },
                { value: 'Rare', count: 2 },
              ],
              stats: { total_values: 40 },
            },
          ],
        }),
      ],
    }));
    const client = new TypesenseClient(bootstrap({ locked_filters: 'type_s:=article' }));
    const { response } = await client.search({
      q: '',
      facetBy: ['country_ss', 'type_s'],
      activeFilters: { country_ss: ['Rare', 'Gone'], language_ss: ['Français'] },
      yearRange: { from: 1990 },
    });

    const searches = defined(bodies[0]?.searches, 'the searches sent');
    expect(searches).toHaveLength(2);
    expect(searches[0]?.filter_by).toContain('country_ss');
    const open = defined(searches[1], 'the open facet');
    expect(open).toMatchObject({ facet_by: 'country_ss', per_page: 0, enable_analytics: false });
    expect(open.filter_by).not.toContain('country_ss');
    for (const kept of ['type_s:=article', 'language_ss', 'pub_year'])
      expect(open.filter_by).toContain(kept);

    const [country, type] = defined(response.facet_counts, 'the facets');
    // The selected values stay listed, with the count of the list on screen.
    expect(country?.counts).toEqual([
      { value: 'Rare', count: 3 },
      { value: 'Gone', count: 0 },
      { value: 'Togo', count: 9 },
    ]);
    expect(country?.stats?.total_values).toBe(40);
    expect(type?.counts).toEqual([{ value: 'article', count: 3 }]);
  });

  it('stays within the per-request limit however many facets are selected', async () => {
    const { bodies } = serve(() => ({ results: [page(1)] }));
    const fields = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'].map((x) => `${x}_ss`);
    await new TypesenseClient(bootstrap()).search({
      q: 'islam',
      facetBy: fields,
      activeFilters: Object.fromEntries(fields.map((f) => [f, ['x']])),
      withYearDistribution: true,
      withYearSpan: true,
    });
    expect(bodies[0]?.searches?.length).toBeLessThanOrEqual(10);
  });

  it('counts the related documents once per query and scope, not per page', async () => {
    const { bodies } = serve((body) => ({
      results: body.searches?.map((_, i) => page(i === 0 ? 5 : 105)),
    }));
    const client = new TypesenseClient(bootstrap({ query_by: 'title_txt,embedding' }));
    const search = async (args: object) =>
      (await client.search({ q: 'hadj', ...args })).response.hybrid_found;
    expect(await search({})).toBe(105);
    expect(await search({ page: 2 })).toBe(105);
    expect(bodies.map((b) => b.searches?.length)).toEqual([2, 1]);
    await search({ activeFilters: { country_ss: ['Niger'] } });
    expect(bodies[2]?.searches).toHaveLength(3); // counted again, plus the open facet
  });

  it('asks every hybrid search for the same number of neighbours', async () => {
    const { bodies } = serve((body) => ({ results: body.searches?.map(() => page(1)) }));
    const client = new TypesenseClient(bootstrap({ query_by: 'title_txt,embedding' }));
    await client.search({ q: 'hadj', semantic: true, page: 7 });
    await client.fetchForExport({ q: 'hadj', semantic: true });
    const hybrid = bodies
      .flatMap((b) => b.searches ?? [])
      .filter((s) => String(s.query_by).includes('embedding'));
    expect(hybrid.length).toBeGreaterThanOrEqual(2);
    for (const s of hybrid) expect(s.vector_query).toBe('embedding:([], k:100)');
    // A keyword search naming the vector field would be a hybrid one.
    await client.search({ q: '' });
    expect(bodies.at(-1)?.searches?.[0]).not.toHaveProperty('vector_query');
  });

  it('lets the newer search win when an older one is still waiting for its key', async () => {
    let release!: () => void;
    const gate = new Promise<void>((resolve) => (release = resolve));
    serve((body) => {
      const q = body.searches?.[0]?.q;
      return { results: [page(q === 'islam' ? 7 : 1), page(1), page(1)] };
    }, gate);
    const client = new TypesenseClient(bootstrap());
    // The older search has one more await (the histogram's filter), so it
    // reaches its POST after the newer one — and used to abort it there.
    const older = client.search({ q: 'isl', withYearDistribution: true });
    const newer = client.search({ q: 'islam' });
    release();
    await expect(older).rejects.toMatchObject({ name: 'AbortError' });
    expect((await newer).response.found).toBe(7);
  });
});

describe('unionSearch()', () => {
  it('pages in the URL, sorts every leg alike, and counts the hybrid legs alongside', async () => {
    const { bodies, urls } = serve((body) =>
      body.union ? page(12) : { results: [page(4), page(2)] },
    );
    const client = new TypesenseClient(bootstrap());
    const out = await client.unionSearch({
      q: 'tabaski',
      page: 3,
      perPage: 20,
      searches: [
        { collection: 'iwac_current', queryBy: 'title_txt,embedding' },
        { collection: 'iwac_index_current', queryBy: 'title', filterBy: 'entity_type_s:=Lieux' },
      ],
    });

    const unionAt = bodies.findIndex((b) => b.union);
    const union = defined(bodies[unionAt], 'the union body');
    const counts = defined(bodies[1 - unionAt], 'the hybrid-count body');
    const unionUrl = defined(urls[unionAt], 'the union URL');
    expect(bodies).toHaveLength(2);
    expect(new URL(unionUrl, 'http://x').searchParams.get('page')).toBe('3');
    expect(new URL(unionUrl, 'http://x').searchParams.get('per_page')).toBe('20');
    expect(union.searches!.map((s) => s.sort_by)).toEqual(['_text_match:desc', '_text_match:desc']);
    expect(union.searches?.[1]?.filter_by).toBe('entity_type_s:=Lieux');
    // The listed legs are keyword-only; the count beside them is hybrid.
    expect(union.searches?.[0]?.query_by).toBe('title_txt');
    expect(counts.searches?.[0]?.query_by).toBe('title_txt,embedding');
    expect(out).toMatchObject({ keyword_found: 12, hybrid_found: 6, blended: false });
  });

  it('lists the hybrid legs once opted in, counting the keyword legs alongside', async () => {
    const { bodies } = serve((body) => (body.union ? page(40) : { results: [page(3), page(2)] }));
    const out = await new TypesenseClient(bootstrap()).unionSearch({
      q: 'tabaski',
      semantic: true,
      searches: [
        { collection: 'iwac_current', queryBy: 'title_txt,embedding' },
        { collection: 'iwac_index_current', queryBy: 'title' },
      ],
    });
    const union = defined(
      bodies.find((b) => b.union),
      'the union body',
    );
    const counts = defined(
      bodies.find((b) => !b.union),
      'the keyword-count body',
    );
    expect(union.searches?.[0]?.query_by).toBe('title_txt,embedding');
    expect(counts.searches?.[0]?.query_by).toBe('title_txt');
    expect(out).toMatchObject({ keyword_found: 5, hybrid_found: 40, blended: true });
  });

  /**
   * The "All" tab once highlighted title_txt alone, so a card matched in its
   * OCR or table of contents showed the plain abstract with no trace of the
   * query. Each leg now highlights its own surface's fields.
   */
  it("highlights each leg's own fields, with search()'s snippet settings", async () => {
    const { bodies } = serve((body) => (body.union ? page(4) : { results: [page(1)] }));
    await new TypesenseClient(bootstrap()).unionSearch({
      q: 'magie',
      searches: [
        {
          collection: 'iwac_current',
          queryBy: 'title_txt,ocr_text,toc_txt',
          highlightFields: 'title_txt,ocr_text,toc_txt',
        },
        { collection: 'iwac_index_current', queryBy: 'title_txt' },
      ],
    });
    const union = defined(
      bodies.find((b) => b.union),
      'the union body',
    );
    const legs = union.searches as Array<Record<string, unknown>>;
    expect(legs.map((s) => s.highlight_fields)).toEqual([
      'title_txt,ocr_text,toc_txt',
      'title_txt',
    ]);
    expect(legs[0]).toMatchObject({
      highlight_full_fields: 'title_txt',
      snippet_threshold: 30,
      highlight_affix_num_tokens: 8,
    });
  });

  it('asks for the plain sum: the two collections share no document', async () => {
    const { bodies } = serve(() => page(4));
    await new TypesenseClient(bootstrap()).unionSearch({
      q: 'hadj',
      searches: [{ collection: 'iwac_current', queryBy: 'title_txt' }],
    });
    expect(bodies.find((b) => b.union)).toMatchObject({ remove_duplicates: false });
  });

  /** S-10: paging the merged list used to re-send the counts every time. */
  it('reuses the hybrid count when only the page changes', async () => {
    const { bodies } = serve((body) => (body.union ? page(4) : { results: [page(12)] }));
    const client = new TypesenseClient(bootstrap());
    const searches = [{ collection: 'iwac_current', queryBy: 'title_txt,embedding' }];
    await client.unionSearch({ q: 'tabaski', page: 1, searches });
    const second = await client.unionSearch({ q: 'tabaski', page: 2, searches });
    expect(bodies.filter((b) => !b.union)).toHaveLength(1);
    expect(second.hybrid_found).toBe(12);
    await client.unionSearch({ q: 'coran', page: 1, searches });
    expect(bodies.filter((b) => !b.union)).toHaveLength(2);
  });

  it('renders without the optional count when that count fails', async () => {
    // The count ran in the same Promise.all as the union and rethrew, so a
    // transient 429 on it failed the whole Everything tab.
    const bodies: Body[] = [];
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string, init?: RequestInit) => {
        if (String(url).includes('/token-')) {
          return new Response(JSON.stringify(TOKEN), { status: 200 });
        }
        const body = JSON.parse(String(init?.body ?? '{}')) as Body;
        bodies.push(body);
        return body.union
          ? new Response(JSON.stringify(page(12)), { status: 200 })
          : new Response('{"message":"Rate limit exceeded"}', { status: 429 });
      }),
    );
    const client = new TypesenseClient(bootstrap());
    const searches = [{ collection: 'iwac_current', queryBy: 'title_txt,embedding' }];
    const out = await client.unionSearch({ q: 'tabaski', searches });
    expect(out.found).toBe(12);
    expect(out.keyword_found).toBe(12);
    expect(out.hybrid_found).toBeUndefined();
    // A failed count is not cached: the next page asks again.
    await client.unionSearch({ q: 'tabaski', page: 2, searches });
    expect(bodies.filter((b) => !b.union)).toHaveLength(2);
  });

  it('sorts browse mode by date and asks for no keyword counts', async () => {
    const { bodies } = serve(() => page(40));
    await new TypesenseClient(bootstrap()).unionSearch({
      q: '  ',
      searches: [{ collection: 'iwac_current', queryBy: 'title_txt' }],
    });
    expect(bodies).toHaveLength(1);
    expect(bodies[0]?.searches?.[0]).toMatchObject({ q: '*', sort_by: 'date:desc' });
  });
});

describe('countAcross()', () => {
  it('badges each tab with its keyword matches, the count the tab lists', async () => {
    const { bodies } = serve(() => ({ results: [page(0), page(12)] }));
    const counts = await new TypesenseClient(bootstrap()).countAcross('zzkw', [
      { collection: 'iwac_current', queryBy: 'title_txt,embedding' },
      { collection: 'iwac_index_current', queryBy: 'title' },
    ]);

    const searches = defined(bodies[0]?.searches, 'the searches sent');
    expect(searches).toHaveLength(2);
    expect(searches.map((s) => s.per_page)).toEqual([0, 0]);
    expect(searches[0]?.query_by).toBe('title_txt');
    expect(counts).toEqual([0, 12]);
  });

  it('asks nothing for no collections', async () => {
    const { bodies } = serve(() => ({ results: [] }));
    expect(await new TypesenseClient(bootstrap()).countAcross('x', [])).toEqual([]);
    expect(bodies).toHaveLength(0);
  });
});
