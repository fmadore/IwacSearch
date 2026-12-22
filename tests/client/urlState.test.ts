import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  FALLBACK_SORT,
  createTypingBurst,
  createUrlSync,
  readUrlState,
  snapshotState,
  writeUrlState,
} from '../../src/svelte/lib/urlState';
import { createFilterState } from '../../src/svelte/lib/filterState.svelte';
import type { SearchState } from '../../src/svelte/lib/types';

/**
 * The URL codec is the module's share-link contract AND the source of the
 * initial state on every syncing surface, so a silent change here is a
 * silent behaviour change for users.
 *
 * The default-sort cases exist because of a real bug: `readUrlState` used to
 * hardcode `_text_match:desc`, so a full-mode page block never saw its own
 * configured default — the admin's Default-sort setting did nothing, the SSR
 * snapshot was discarded on every mount, and entity blocks rendered a sort
 * control that disagreed with the applied order. See A1 in
 * docs/module-review-2026-07.md.
 */

const base = 'https://islam.zmo.de/search';

function state(overrides: Partial<SearchState> = {}): SearchState {
  return {
    q: '',
    page: 1,
    sort: FALLBACK_SORT,
    filters: {},
    yearRange: null,
    // null, not the resolved number: the pristine state is "use whatever this
    // surface is configured for", which a page block's admin owns.
    perPage: null,
    // null, not 'list': the pristine state is "the reader has not chosen a
    // view", which is a different thing from having chosen the list.
    view: null,
    ...overrides,
  };
}

describe('readUrlState', () => {
  it('returns pristine state for a bare URL', () => {
    expect(readUrlState(base)).toEqual(state());
  });

  it('decodes query, page, sort and the year range', () => {
    const s = readUrlState(`${base}?q=ramadan&page=3&sort=date:asc&date.from=1990&date.to=1999`);
    expect(s.q).toBe('ramadan');
    expect(s.page).toBe(3);
    expect(s.sort).toBe('date:asc');
    expect(s.yearRange).toEqual({ from: 1990, to: 1999 });
  });

  it('round-trips a facet value that contains a comma', () => {
    // The decoder used to split every value on `,`, so this selection came
    // back as two values that exist nowhere and a reload found nothing.
    const organisation = 'Conseil Supérieur des Imams, des Mosquées et des Affaires islamiques';
    const book = 'Islam, État et société';
    const selected = state({
      filters: { organisations_ss: [organisation, 'CERFI'], book_title_s: [book] },
    });
    const decoded = readUrlState(`${base}${writeUrlState(selected)}`);
    expect(decoded.filters).toEqual({
      organisations_ss: [organisation, 'CERFI'],
      book_title_s: [book],
    });
    // The same through a page block's prefix.
    const block = readUrlState(`${base}${writeUrlState(selected, 'b42.')}`, 'b42.');
    expect(block.filters).toEqual(decoded.filters);
  });

  it('still splits old comma-joined links for closed vocabularies only', () => {
    const s = readUrlState(
      `${base}?f.country_ss=Niger&f.country_ss=T%C3%B3go,B%C3%A9nin` +
        '&f.type_s=article,%20document&f.date_decade_ss=1990s,2000s&f.subjects_ss=Islam,%20politique',
    );
    expect(s.filters).toEqual({
      country_ss: ['Niger', 'Tógo', 'Bénin'],
      type_s: ['article', 'document'],
      date_decade_ss: ['1990s', '2000s'],
      subjects_ss: ['Islam, politique'],
    });
  });

  it('drops a retired facet name, and neither remaps nor sends it', () => {
    // v6 dropped the generation-1 sentiment fields and emptied the alias map:
    // no generation-2 model is an honest stand-in, so a link predating the
    // change must NOT come back filtered on a different model's judgement.
    // Nor may it be sent: Typesense answers a filter on a field it does not
    // have with a 400, so the link opened on "Search unavailable".
    const s = readUrlState(`${base}?f.gemini_polarite_ss=Neutre&f.gpt_5_6_luna_subjectivite=4`);
    expect(s.filters).toEqual({ gpt_5_6_luna_subjectivite: ['4'] });
  });

  it('drops the other collection’s facets and sorts', () => {
    const url = `${base}?f.newspaper_ss=Sidwaya&f.entity_type_s=Lieux&sort=date:asc`;
    expect(readUrlState(url).filters).toEqual({ newspaper_ss: ['Sidwaya'] });
    const entity = readUrlState(url, '', 'frequency:desc', 'entity');
    expect(entity.filters).toEqual({ entity_type_s: ['Lieux'] });
    expect(entity.sort).toBe('frequency:desc');
  });

  it('round-trips a current sentiment facet name unchanged', () => {
    const s = readUrlState(`${base}?f.gpt_5_6_luna_polarite_ss=Neutre`);
    expect(writeUrlState(s)).toBe('?f.gpt_5_6_luna_polarite_ss=Neutre');
  });

  it('does not resolve a facet name through Object.prototype', () => {
    // `constructor` passes the schema-shaped name check, so the alias lookup
    // must be an own-property test — otherwise the field becomes a function
    // and stringifies into a garbage filter_by clause.
    const s = readUrlState(`${base}?f.constructor=x&f.country_ss=Niger`);
    expect(Object.keys(s.filters)).toEqual(['country_ss']);
  });

  it('drops facet fields whose names are not schema-shaped', () => {
    // The token goes straight into a Typesense filter_by, so a smuggled
    // `is_public:=false`-style key must never survive decoding.
    const s = readUrlState(`${base}?f.is_public:=false=x&f.Country=x&f.country_ss=Niger`);
    expect(Object.keys(s.filters)).toEqual(['country_ss']);
  });

  it('clamps the page to a sanity range without capping deep links', () => {
    expect(readUrlState(`${base}?page=0`).page).toBe(1);
    expect(readUrlState(`${base}?page=-4`).page).toBe(1);
    expect(readUrlState(`${base}?page=nonsense`).page).toBe(1);
    expect(readUrlState(`${base}?page=9999`).page).toBe(9999);
    expect(readUrlState(`${base}?page=99999`).page).toBe(10000);
  });

  it('rejects out-of-range and malformed years', () => {
    expect(readUrlState(`${base}?date.from=999999`).yearRange).toBeNull();
    expect(readUrlState(`${base}?date.from=abc`).yearRange).toBeNull();
    expect(readUrlState(`${base}?date.from=1799`).yearRange).toBeNull();
    expect(readUrlState(`${base}?date.from=1800`).yearRange).toEqual({ from: 1800 });
  });

  it('distinguishes a chosen view from no choice at all', () => {
    // The distinction the image-heavy auto-suggest turns on: `list` means the
    // reader chose List, null means they said nothing. Collapsing the two is
    // what let a copied link re-flip a recipient into the gallery the sharer
    // had explicitly rejected.
    expect(readUrlState(`${base}?view=gallery`).view).toBe('gallery');
    expect(readUrlState(`${base}?view=map`).view).toBe('map');
    expect(readUrlState(`${base}?view=list`).view).toBe('list');
    expect(readUrlState(base).view).toBeNull();
  });

  it('degrades an unrecognised view to list rather than to "no choice"', () => {
    // A mangled ?view= is still someone asking for a presentation; treating it
    // as absent would re-arm the auto-suggest on top of the mangling.
    expect(readUrlState(`${base}?view=carousel`).view).toBe('list');
    expect(readUrlState(`${base}?view=`).view).toBe('list');
  });

  describe('surface default sort', () => {
    it('falls back to the surface default when ?sort is absent', () => {
      expect(readUrlState(base, '', 'frequency:desc').sort).toBe('frequency:desc');
      expect(readUrlState(base, '', 'date:desc').sort).toBe('date:desc');
    });

    it('lets an explicit ?sort override the surface default', () => {
      expect(readUrlState(`${base}?sort=title:asc`, '', 'frequency:desc', 'entity').sort).toBe(
        'title:asc',
      );
    });

    it('falls back for an empty ?sort= rather than yielding an empty sort', () => {
      expect(readUrlState(`${base}?sort=`, '', 'date:desc').sort).toBe('date:desc');
    });

    it('uses the global fallback when no surface default is given', () => {
      expect(readUrlState(base).sort).toBe(FALLBACK_SORT);
    });

    /**
     * `sort` was the one URL param that reached Typesense unvalidated, while
     * `page` was clamped and `view` allowlisted. An unknown sort field is not
     * a bad ordering but a 422, which the client surfaces as the full-page
     * "Search unavailable" error — so a mangled share link took the whole
     * surface down (Phase-1 critique P2).
     */
    it('falls back to the surface default for a sort value no surface offers', () => {
      expect(readUrlState(`${base}?sort=junk`, '', 'date:desc').sort).toBe('date:desc');
      expect(readUrlState(`${base}?sort=is_public:desc`, '', 'date:desc').sort).toBe('date:desc');
      expect(readUrlState(`${base}?sort=date:sideways`, '', 'date:desc').sort).toBe('date:desc');
      expect(readUrlState(`${base}?sort=junk`).sort).toBe(FALLBACK_SORT);
    });

    it('accepts every value the surface offers', () => {
      for (const value of ['_text_match:desc', 'date:desc', 'date:asc', 'creator_sort:asc']) {
        expect(readUrlState(`${base}?sort=${value}`, '', 'x').sort).toBe(value);
      }
      for (const value of ['frequency:desc', 'frequency:asc', 'title:asc']) {
        expect(readUrlState(`${base}?sort=${value}`, '', 'x', 'entity').sort).toBe(value);
      }
    });
  });

  describe('page size', () => {
    it('decodes an offered size', () => {
      expect(readUrlState(`${base}?per=50`).perPage).toBe(50);
    });

    it('falls back to the surface default for a size nobody offers', () => {
      // Straight into a Typesense per_page, where 0 and 9999 are 422s rather
      // than odd page sizes — so an unoffered value must not reach the wire.
      for (const raw of ['0', '9999', '15', '-10', 'banana', '']) {
        expect(readUrlState(`${base}?per=${raw}`).perPage).toBeNull();
      }
    });

    it('is absent from a pristine URL', () => {
      expect(readUrlState(`${base}`).perPage).toBeNull();
      expect(writeUrlState(state(), '', '', FALLBACK_SORT)).toBe('');
    });

    it('is namespaced under a block prefix', () => {
      expect(writeUrlState(state({ perPage: 20 }), 'b42.', '', FALLBACK_SORT)).toBe('?b42.per=20');
      expect(readUrlState(`${base}?per=50&b42.per=20`, 'b42.').perPage).toBe(20);
    });
  });

  describe('block prefixes', () => {
    it('reads only its own prefix', () => {
      const url = `${base}?b42.q=ramadan&b42.page=2&b7.q=autre&q=global`;
      expect(readUrlState(url, 'b42.')).toMatchObject({ q: 'ramadan', page: 2 });
      expect(readUrlState(url, 'b7.').q).toBe('autre');
      expect(readUrlState(url, '').q).toBe('global');
    });

    it('reads only its own prefixed facets', () => {
      const url = `${base}?b42.f.country_ss=Niger&f.country_ss=T%C3%B3go`;
      expect(readUrlState(url, 'b42.').filters).toEqual({ country_ss: ['Niger'] });
      expect(readUrlState(url, '').filters).toEqual({ country_ss: ['Tógo'] });
    });
  });
});

describe('writeUrlState', () => {
  it('omits every default so a pristine surface has a clean URL', () => {
    expect(writeUrlState(state())).toBe('');
  });

  it('omits the sort when it equals the SURFACE default, not a global one', () => {
    // An entity block defaults to frequency:desc — writing it would litter
    // every link, and (worse) an explicit _text_match:desc pick would be the
    // one silently dropped.
    expect(writeUrlState(state({ sort: 'frequency:desc' }), '', '', 'frequency:desc')).toBe('');
    expect(writeUrlState(state({ sort: 'date:desc' }), '', '', 'frequency:desc')).toBe(
      '?sort=date%3Adesc',
    );
  });

  it('preserves params it does not own, including sibling blocks', () => {
    const qs = writeUrlState(state({ q: 'ramadan' }), 'b42.', 'utm_source=x&b7.q=autre');
    const params = new URLSearchParams(qs);
    expect(params.get('utm_source')).toBe('x');
    expect(params.get('b7.q')).toBe('autre');
    expect(params.get('b42.q')).toBe('ramadan');
  });

  it('clears its own stale keys before writing', () => {
    const qs = writeUrlState(state(), '', 'q=old&page=4&f.country_ss=Niger&view=map');
    expect(qs).toBe('');
  });

  it('does not clear a sibling block whose prefix shares a stem', () => {
    // `page` must not delete `b42.page` — exact-match scalars, prefixed facets.
    const qs = writeUrlState(state(), '', 'b42.page=3');
    expect(new URLSearchParams(qs).get('b42.page')).toBe('3');
  });
});

describe('round trip', () => {
  const cases: Array<[string, SearchState]> = [
    ['query only', state({ q: 'ramadan' })],
    ['paged', state({ q: 'a', page: 7 })],
    ['sorted', state({ sort: 'creator_sort:asc' })],
    ['multi-value facets', state({ filters: { country_ss: ['Bénin', "Côte d'Ivoire"] } })],
    ['year range', state({ yearRange: { from: 1990, to: 1999 } })],
    ['open-ended year range', state({ yearRange: { from: 1990 } })],
    ['explicit view', state({ view: 'gallery' })],
    // The case the old encoder dropped on the floor: choosing List wrote
    // nothing, so the link could not carry the choice.
    ['explicit list view', state({ view: 'list' })],
    ['explicit page size', state({ perPage: 50 })],
    [
      'everything at once',
      state({
        q: 'islam & état',
        page: 2,
        sort: 'date:asc',
        filters: { country_ss: ['Niger'], topics_ss: ['Éducation'] },
        yearRange: { from: 1980, to: 2000 },
        perPage: 20,
        view: 'map',
      }),
    ],
  ];

  it.each(cases)('%s survives write → read', (_label, original) => {
    const qs = writeUrlState(original, '', '', FALLBACK_SORT);
    expect(readUrlState(`${base}${qs}`, '', FALLBACK_SORT)).toEqual(original);
  });

  // Same states through a page block's namespaced prefix and a DIFFERENT
  // surface default — the combination that was broken before A1.
  it.each(cases)('%s survives write → read under a block prefix', (_label, original) => {
    const qs = writeUrlState(original, 'b42.', '', 'date:desc');
    expect(readUrlState(`${base}${qs}`, 'b42.', 'date:desc')).toEqual(original);
  });
});

describe('snapshotState', () => {
  it('copies Svelte state proxies into plain, cloneable data', () => {
    // The live filters are a deep $state proxy; structuredClone throws on one,
    // which is why the snapshot is built by hand.
    const live = createFilterState({ country_ss: ['Niger'] }, { from: 1990, to: 2000 }, () => {});
    const snap = snapshotState(state({ filters: live.filters, yearRange: live.yearRange }));
    expect(() => structuredClone(snap)).not.toThrow();
    expect(snap.filters).toEqual({ country_ss: ['Niger'] });
    expect(snap.yearRange).toEqual({ from: 1990, to: 2000 });
  });

  it('does not share arrays with the state it copied', () => {
    const filters = { country_ss: ['Niger'] };
    const snap = snapshotState(state({ filters }));
    filters.country_ss.push('Mali');
    expect(snap.filters.country_ss).toEqual(['Niger']);
  });
});

describe('createUrlSync', () => {
  afterEach(() => {
    window.history.replaceState({}, '', '/');
  });

  it('replaces on the first write, then pushes a new query and replaces a page turn', () => {
    window.history.replaceState({}, '', '/search');
    const push = vi.spyOn(window.history, 'pushState');
    const replace = vi.spyOn(window.history, 'replaceState');
    const sync = createUrlSync('', FALLBACK_SORT);

    sync.push(state({ q: 'islam' }));
    expect(replace).toHaveBeenCalledTimes(1);
    expect(push).not.toHaveBeenCalled();

    sync.push(state({ q: 'coran' }));
    expect(push).toHaveBeenCalledTimes(1);

    sync.push(state({ q: 'coran', page: 2 }));
    expect(push).toHaveBeenCalledTimes(1);
    expect(replace).toHaveBeenCalledTimes(2);
    expect(window.location.search).toBe('?q=coran&page=2');
  });

  it('diffs against the snapshot, not the live object the caller keeps mutating', () => {
    window.history.replaceState({}, '', '/search');
    const push = vi.spyOn(window.history, 'pushState');
    const sync = createUrlSync('', FALLBACK_SORT);
    const live = state({ filters: { country_ss: ['Niger'] } });
    sync.push(live);
    live.filters.country_ss?.push('Mali');
    sync.push(live);
    // A filter was added, so it is a navigation — had `prev` aliased `live`,
    // the two would compare equal and the change would be a silent replace.
    expect(push).toHaveBeenCalledTimes(1);
  });

  it("keeps the entry's history.state through a replace and a push", () => {
    // Someone else's data on the entry: the theme, another script, a sibling.
    window.history.replaceState({ owner: 'theme', scroll: 420 }, '', '/search');
    const sync = createUrlSync('', FALLBACK_SORT);

    sync.push(state({ q: 'islam' })); // first write: replace
    expect(window.location.search).toBe('?q=islam');
    expect(window.history.state).toEqual({ owner: 'theme', scroll: 420 });

    sync.push(state({ q: 'coran' })); // new query: push
    expect(window.location.search).toBe('?q=coran');
    expect(window.history.state).toEqual({ owner: 'theme', scroll: 420 });
  });

  /**
   * Two blocks on one page: Back restores an address whose keys the restored
   * block would write in another order. That write used to push a fresh
   * entry, which threw away the Forward history.
   */
  it('keeps Forward working after Back on a page with two blocks', () => {
    window.history.replaceState({}, '', '/page');
    const a = createUrlSync('b1.', FALLBACK_SORT);
    const b = createUrlSync('b2.', FALLBACK_SORT);

    a.push(state({ q: 'tabaski' })); // first write: replace
    b.push(state({ q: 'ramadan' })); // first write: replace
    a.push(state({ q: 'maouloud' })); // push: b1 now sits after b2
    const before = window.location.search;
    expect(before).toBe('?b2.q=ramadan&b1.q=maouloud');

    // What Back restores: the same search for b1, its keys first.
    window.history.replaceState({}, '', '/page?b1.q=maouloud&b2.q=ramadan');
    const push = vi.spyOn(window.history, 'pushState');
    const replace = vi.spyOn(window.history, 'replaceState');

    // onUrlPop hydrates b1 with that state; its effect writes it back.
    a.push(state({ q: 'maouloud' }));
    b.push(state({ q: 'ramadan' }));
    expect(push).not.toHaveBeenCalled();
    expect(replace).not.toHaveBeenCalled();
    expect(window.location.search).toBe('?b1.q=maouloud&b2.q=ramadan');
  });

  it('restores the revised search on Back and Forward with two blocks', async () => {
    window.history.replaceState({}, '', '/page');
    const a = createUrlSync('b1.', FALLBACK_SORT);
    const b = createUrlSync('b2.', FALLBACK_SORT);

    a.push(state({ q: 'tabaski' }));
    b.push(state({ q: 'ramadan' }));
    a.push(state({ q: 'tabaski', filters: { country_ss: ['Niger'] } })); // revise A: push
    const revised = window.location.search;

    const popped = (): Promise<void> =>
      new Promise((resolve) =>
        window.addEventListener('popstate', () => resolve(), { once: true }),
      );

    let wait = popped();
    window.history.back();
    await wait;
    const restoredA = readUrlState(window.location.href, 'b1.', FALLBACK_SORT);
    expect(restoredA.filters).toEqual({});
    a.push(restoredA); // the popstate hydration writes A's restored state back
    b.push(readUrlState(window.location.href, 'b2.', FALLBACK_SORT));

    wait = popped();
    window.history.forward();
    await wait;
    expect(window.location.search).toBe(revised);
  });

  /** #137: the first write used to rebuild the URL from path + query alone. */
  it('keeps the #hash through a replace and a push', () => {
    window.history.replaceState({}, '', '/search?b7.q=keep#resultats');
    const sync = createUrlSync('', FALLBACK_SORT);

    sync.push(state({ q: 'islam' })); // first write: replace
    expect(window.location.search).toBe('?b7.q=keep&q=islam');
    expect(window.location.hash).toBe('#resultats');

    sync.push(state({ q: 'coran' })); // new query: push
    expect(window.location.search).toBe('?b7.q=keep&q=coran');
    expect(window.location.hash).toBe('#resultats');
  });
});

/**
 * S-05: one history entry per typing burst, not one per debounced commit.
 */
describe('createTypingBurst', () => {
  it('pushes the first commit of a burst and replaces the ones after it', () => {
    const burst = createTypingBurst(1500);
    expect(burst.typed(0)).toBe(false); // "tabaski" — a new entry
    expect(burst.typed(400)).toBe(true); // "tabaski au" — the same entry
    expect(burst.typed(800)).toBe(true); // "tabaski au Bur"
  });

  it('starts a new entry after Enter, a blur or a pick', () => {
    const burst = createTypingBurst(1500);
    burst.typed(0);
    burst.end();
    expect(burst.typed(100)).toBe(false);
  });

  it('starts a new entry after the reader paused long enough to read', () => {
    const burst = createTypingBurst(1500);
    burst.typed(0);
    expect(burst.typed(2000)).toBe(false);
  });

  it('turns a burst into replaceState through createUrlSync', () => {
    window.history.replaceState({}, '', '/search');
    const push = vi.spyOn(window.history, 'pushState');
    const sync = createUrlSync('', FALLBACK_SORT);
    const burst = createTypingBurst(1500);
    sync.push(state({ q: '' }));
    for (const [q, at] of [
      ['tab', 0],
      ['tabaski', 300],
      ['tabaski au', 600],
    ] as const) {
      if (burst.typed(at)) sync.replaceNext();
      sync.push(state({ q }));
    }
    expect(push).toHaveBeenCalledTimes(1);
    expect(window.location.search).toBe('?q=tabaski+au');
    window.history.replaceState({}, '', '/');
  });
});
