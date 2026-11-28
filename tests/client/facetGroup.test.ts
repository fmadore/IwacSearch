import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushSync, mount, unmount } from 'svelte';
import FacetGroup from '../../src/svelte/components/FacetGroup.svelte';
import type { IwacFacetCount } from '../../src/svelte/lib/types';
import { defined } from './defined';
import { facetProps } from './facetProps.svelte';
import FacetGroupEnHarness from './FacetGroupEnHarness.svelte';

/**
 * A facet's value search, when the facet holds more values than were loaded:
 * the typed text is sent to the server (App's onFacetSearch), whose counts
 * replace the list.
 *
 * Two regressions pinned here. The search depended on the typed text only, so
 * a new query or another filter left the previous search's counts on screen.
 * And its live regions were mounted inside {#if}, together with their text,
 * which screen readers often do not announce.
 */

let app: ReturnType<typeof mount> | null = null;

afterEach(() => {
  if (app) void unmount(app);
  app = null;
  document.body.innerHTML = '';
  vi.useRealTimers();
});

const loaded = (n: number): IwacFacetCount[] =>
  Array.from({ length: n }, (_, i) => ({ value: `Valeur ${i}`, count: 100 - i }));

function setup() {
  vi.useFakeTimers();
  const onFacetSearch = vi.fn(async (_field: string, text: string) => [
    { value: `${text} (recherche ${onFacetSearch.mock.calls.length})`, count: 7 },
  ]);
  const props = facetProps({
    field: 'organisations_ss',
    counts: loaded(10),
    totalValues: 500,
    onFacetSearch,
  });
  app = mount(FacetGroup, { target: document.body, props });
  flushSync();
  const box = defined(
    document.querySelector<HTMLInputElement>('input[type="search"], .iwac-facet__search input'),
    'the value search box',
  );
  const live = (): string =>
    [...document.querySelectorAll('[aria-live]')].map((el) => el.textContent?.trim()).join('|');
  return { props, onFacetSearch, box, live };
}

async function typeAndSettle(box: HTMLInputElement, text: string): Promise<void> {
  box.value = text;
  box.dispatchEvent(new Event('input', { bubbles: true }));
  flushSync();
  await vi.advanceTimersByTimeAsync(250);
  flushSync();
}

describe('FacetGroup value search', () => {
  it('searches again when the search behind the counts changes', async () => {
    const { props, onFacetSearch, box } = setup();
    await typeAndSettle(box, 'Conseil');
    expect(onFacetSearch).toHaveBeenCalledTimes(1);
    expect(document.body.textContent).toContain('Conseil (recherche 1)');

    // A new query or another filter: the parent passes new counts.
    props.counts = loaded(10).map((c) => ({ ...c, count: c.count - 50 }));
    flushSync();
    await vi.advanceTimersByTimeAsync(250);
    flushSync();
    expect(onFacetSearch).toHaveBeenCalledTimes(2);
    expect(onFacetSearch).toHaveBeenLastCalledWith('organisations_ss', 'Conseil');
    expect(document.body.textContent).toContain('Conseil (recherche 2)');
  });

  it('keeps one live region mounted and changes its text', async () => {
    const { box, live } = setup();
    const regions = (): Element[] => [...document.querySelectorAll('[aria-live]')];
    const before = regions();
    expect(before).toHaveLength(1);
    expect(live()).toBe('');

    box.value = 'Conseil';
    box.dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();
    expect(live()).toBe('Recherche…');
    await vi.advanceTimersByTimeAsync(250);
    flushSync();
    expect(regions()).toEqual(before); // the same node, not a new one
    expect(live()).toMatch(/1/);
  });
});

/**
 * The search box matches what a row shows, not only what is indexed: the
 * English site lists "French" for the stored "Français", and typing "French"
 * found nothing (#137).
 */
describe('FacetGroup value search on translated labels', () => {
  const languages: IwacFacetCount[] = [
    { value: 'Français', count: 900 },
    { value: 'Arabe', count: 40 },
    { value: 'Anglais', count: 12 },
  ];

  function mountEn(
    extra: {
      totalValues?: number;
      onFacetSearch?: (field: string, text: string) => Promise<IwacFacetCount[]>;
    } = {},
  ): HTMLInputElement {
    vi.useFakeTimers();
    app = mount(FacetGroupEnHarness, {
      target: document.body,
      props: {
        field: 'language_ss',
        counts: languages,
        selected: [],
        searchThreshold: 0,
        onToggle: () => {},
        ...extra,
      },
    });
    flushSync();
    return defined(
      document.querySelector<HTMLInputElement>('.iwac-facet__search input'),
      'the value search box',
    );
  }

  const rows = (): string[] =>
    [...document.querySelectorAll('.iwac-facet__value')].map((el) => el.textContent ?? '');

  it('finds a value by its displayed label', async () => {
    const box = mountEn();
    expect(rows()).toContain('French');
    await typeAndSettle(box, 'french');
    expect(rows()).toEqual(['French']);
  });

  it('still finds a value by its indexed spelling', async () => {
    const box = mountEn();
    await typeAndSettle(box, 'arabe');
    expect(rows()).toEqual(['Arabic']);
  });

  it('keeps the loaded label matches beside the server search results', async () => {
    // facet_query matches the indexed value, so "english" finds nothing there;
    // the loaded "Anglais" still answers.
    const onFacetSearch = vi.fn(async (): Promise<IwacFacetCount[]> => []);
    const box = mountEn({ totalValues: 80, onFacetSearch });
    await typeAndSettle(box, 'english');
    expect(onFacetSearch).toHaveBeenCalledWith('language_ss', 'english');
    expect(rows()).toEqual(['English']);
    expect(document.body.textContent).not.toContain('No matches');
  });

  it('does not list a value twice when the server also returned it', async () => {
    const onFacetSearch = vi.fn(async () => [{ value: 'Arabe', count: 41 }]);
    const box = mountEn({ totalValues: 80, onFacetSearch });
    await typeAndSettle(box, 'arab');
    expect(rows()).toEqual(['Arabic']);
    expect(document.querySelector('.iwac-facet__count')?.textContent).toBe('41');
  });
});
