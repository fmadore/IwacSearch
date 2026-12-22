import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { SuggestResult } from '../../src/svelte/lib/types';

/**
 * header.ts — the masthead typeahead, on every public page of the site, and
 * the one piece of the client that had no tests at all.
 *
 * What is pinned: the ARIA combobox contract (the input keeps focus, rows are
 * options that are never Tab stops, and aria-activedescendant names the
 * highlighted row — the attribute whose absence made arrowing silent to a
 * screen reader, S-04), the listbox owning only options, the debounce and its
 * stale-response guard, and that nothing navigates without an explicit act.
 */

const runSuggest = vi.fn<(...args: unknown[]) => Promise<SuggestResult>>();
vi.mock('../../src/svelte/lib/suggestQuery', () => ({
  runSuggest: (...args: unknown[]) => runSuggest(...args),
}));

const { HeaderSearch, init, readConfig, CONFIG_ISLAND_ID } =
  await import('../../src/svelte/header');
const { resetSiteLinks } = await import('../../src/svelte/lib/siteUrl');

const RESULT: SuggestResult = {
  articles: [
    {
      document: {
        id: '7',
        title: 'Le Ramadan à Ouagadougou',
        identifier: 'iwac-article-0000007',
        omeka_url: 'https://islam.zmo.de/s/afrique_ouest/item/7',
      },
    },
  ],
  entities: [{ field: 'places_ss', value: 'Ouagadougou', count: 12 }],
};

function mount(): {
  form: HTMLFormElement;
  input: HTMLInputElement;
  navigate: ReturnType<typeof vi.fn>;
} {
  document.body.innerHTML = `
    <div class="main-header__search-form">
      <form data-iwac-header-search method="get" action="/s/afrique_ouest/recherche">
        <input name="q" type="search">
        <button type="submit">Search</button>
      </form>
    </div>`;
  const form = document.querySelector<HTMLFormElement>('form')!;
  const input = form.querySelector<HTMLInputElement>('input')!;
  const navigate = vi.fn();
  new HeaderSearch(
    form,
    input,
    { endpoints: { token: '/t', search: '/s' }, locale: 'fr', site: null, stylesheet: null },
    navigate,
  );
  return { form, input, navigate };
}

function type(input: HTMLInputElement, text: string): void {
  input.value = text;
  input.dispatchEvent(new Event('input'));
}

function key(input: HTMLInputElement, k: string): KeyboardEvent {
  const e = new KeyboardEvent('keydown', { key: k, cancelable: true });
  input.dispatchEvent(e);
  return e;
}

const listbox = () => document.querySelector<HTMLElement>('[role="listbox"]')!;
const options = () => [...listbox().querySelectorAll<HTMLElement>('[role="option"]')];

beforeEach(() => {
  vi.useFakeTimers();
  runSuggest.mockReset();
  runSuggest.mockResolvedValue(RESULT);
});

afterEach(() => {
  vi.useRealTimers();
  document.body.innerHTML = '';
  resetSiteLinks();
});

/** Type, let the debounce fire and the (mocked) request settle. */
async function typeAndSettle(input: HTMLInputElement, text: string): Promise<void> {
  type(input, text);
  await vi.advanceTimersByTimeAsync(200);
}

describe('combobox wiring', () => {
  it('marks the input as a combobox controlling the listbox', () => {
    const { input } = mount();
    expect(input.getAttribute('role')).toBe('combobox');
    expect(input.getAttribute('aria-autocomplete')).toBe('list');
    expect(input.getAttribute('aria-controls')).toBe(listbox().id);
    expect(input.getAttribute('aria-expanded')).toBe('false');
  });

  it('names the highlighted row with aria-activedescendant, and follows the arrows', async () => {
    const { input } = mount();
    await typeAndSettle(input, 'Ouaga');
    expect(input.getAttribute('aria-expanded')).toBe('true');

    const rows = options();
    expect(rows).toHaveLength(3); // "Search for…", one article, one entity
    expect(new Set(rows.map((r) => r.id)).size).toBe(3);
    expect(input.getAttribute('aria-activedescendant')).toBe(rows[0]?.id);
    expect(rows[0]?.getAttribute('aria-selected')).toBe('true');

    key(input, 'ArrowDown');
    expect(input.getAttribute('aria-activedescendant')).toBe(rows[1]?.id);
    expect(rows[1]?.getAttribute('aria-selected')).toBe('true');
    expect(rows[0]?.getAttribute('aria-selected')).toBe('false');

    key(input, 'ArrowUp');
    key(input, 'ArrowUp'); // wraps to the last row
    expect(input.getAttribute('aria-activedescendant')).toBe(rows[2]?.id);
  });

  /** A row that appears under a resting mouse is not a choice: Enter must still search. */
  it('highlights a row under the mouse only when the mouse moves', async () => {
    const { input } = mount();
    await typeAndSettle(input, 'Ouaga');
    const rows = options();
    const over = (type: string, moved: number): void => {
      const e = new MouseEvent(type, { bubbles: true });
      Object.defineProperty(e, 'movementY', { value: moved });
      rows[1]?.dispatchEvent(e);
    };
    over('mouseenter', 0);
    over('mousemove', 0);
    expect(input.getAttribute('aria-activedescendant')).toBe(rows[0]?.id);
    over('mousemove', 3);
    expect(input.getAttribute('aria-activedescendant')).toBe(rows[1]?.id);
  });

  it('clears aria-activedescendant when the panel closes', async () => {
    const { input } = mount();
    await typeAndSettle(input, 'Ouaga');
    expect(input.hasAttribute('aria-activedescendant')).toBe(true);
    key(input, 'Escape');
    expect(input.getAttribute('aria-expanded')).toBe('false');
    expect(input.hasAttribute('aria-activedescendant')).toBe(false);
  });

  it('closes on blur, unless focus comes back before the deferred close', async () => {
    const { input } = mount();
    await typeAndSettle(input, 'Ouaga');
    input.dispatchEvent(new Event('blur'));
    await vi.advanceTimersByTimeAsync(50);
    input.dispatchEvent(new Event('focus')); // back within BLUR_CLOSE_MS
    await vi.advanceTimersByTimeAsync(500);
    expect(input.getAttribute('aria-expanded')).toBe('true');

    input.dispatchEvent(new Event('blur'));
    await vi.advanceTimersByTimeAsync(500);
    expect(input.getAttribute('aria-expanded')).toBe('false');
  });

  it('keeps every row out of the Tab order', async () => {
    const { input } = mount();
    await typeAndSettle(input, 'Ouaga');
    for (const row of options()) expect(row.tabIndex).toBe(-1);
  });

  it('lets the listbox own options only; "No matches" lives outside it', async () => {
    runSuggest.mockResolvedValue({ articles: [], entities: [] });
    const { input } = mount();
    await typeAndSettle(input, 'zzzz');
    for (const child of listbox().children) expect(child.getAttribute('role')).toBe('option');
    const status = document.querySelector('[role="status"]')!;
    expect(listbox().contains(status)).toBe(false);
    expect(status.textContent).toBe('Aucune correspondance.');
  });
});

describe('fetching', () => {
  it('waits for the debounce, and ignores a response a newer keystroke superseded', async () => {
    let resolveFirst!: (r: SuggestResult) => void;
    runSuggest.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          resolveFirst = resolve;
        }),
    );
    const { input } = mount();
    type(input, 'Ou');
    expect(runSuggest).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(200);
    expect(runSuggest).toHaveBeenCalledTimes(1);

    await typeAndSettle(input, 'Ouaga'); // second request resolves with RESULT
    resolveFirst({ articles: [], entities: [] }); // the stale one lands last
    await vi.advanceTimersByTimeAsync(0);
    expect(options()).toHaveLength(3);
  });

  it('says the suggestions are unavailable when the request fails, not "No matches"', async () => {
    runSuggest.mockRejectedValueOnce(new TypeError('Failed to fetch'));
    const { input } = mount();
    await typeAndSettle(input, 'Ouaga');
    const status = document.querySelector('[role="status"]')!;
    expect(status.textContent).toBe('Suggestions indisponibles.');
    // The "Search for…" row stays: the plain search still works.
    expect(options()).toHaveLength(1);
    // The next answer is a real one again.
    runSuggest.mockResolvedValueOnce({ articles: [], entities: [] });
    await typeAndSettle(input, 'zzzz');
    expect(status.textContent).toBe('Aucune correspondance.');
  });

  it('says nothing in its live region until the answer arrives', async () => {
    // "No matches" used to be written into the role=status line on every
    // keystroke, before the debounce had even sent the request, so a screen
    // reader announced it while the reader was still typing.
    let resolve!: (r: SuggestResult) => void;
    runSuggest.mockImplementationOnce(() => new Promise((r) => (resolve = r)));
    const { input } = mount();
    const status = document.querySelector('[role="status"]')!;
    type(input, 'zzz');
    expect(status.textContent).toBe('');
    await vi.advanceTimersByTimeAsync(200); // request sent, not answered
    expect(status.textContent).toBe('');
    type(input, 'zzzz'); // a further keystroke while it is out
    expect(status.textContent).toBe('');
    runSuggest.mockResolvedValueOnce({ articles: [], entities: [] });
    await vi.advanceTimersByTimeAsync(200);
    expect(status.textContent).toBe('Aucune correspondance.');
    resolve({ articles: [], entities: [] });
  });

  it('aborts the request a newer keystroke supersedes', async () => {
    runSuggest.mockImplementation(() => new Promise(() => {}));
    const { input } = mount();
    type(input, 'Ou');
    await vi.advanceTimersByTimeAsync(200);
    const first = runSuggest.mock.calls[0]?.[3] as AbortSignal;
    expect(first).toBeInstanceOf(AbortSignal);
    expect(first.aborted).toBe(false);
    type(input, 'Oua');
    expect(first.aborted).toBe(true);
    await vi.advanceTimersByTimeAsync(200);
    const second = runSuggest.mock.calls[1]?.[3] as AbortSignal;
    expect(second.aborted).toBe(false);
    type(input, 'O'); // below the minimum: nothing left to wait for
    expect(second.aborted).toBe(true);
  });

  it('drops the fetch on Escape: no request, no answer, nothing announced', async () => {
    const { input } = mount();
    const status = document.querySelector('[role="status"]')!;
    type(input, 'zzz');
    key(input, 'Escape'); // inside the debounce
    await vi.advanceTimersByTimeAsync(200);
    expect(runSuggest).not.toHaveBeenCalled();
    expect(status.textContent).toBe('');
  });

  it('says nothing when an answer reaches a panel closed while it was out', async () => {
    let resolve!: (r: SuggestResult) => void;
    runSuggest.mockImplementationOnce(() => new Promise((r) => (resolve = r)));
    const { input } = mount();
    const status = document.querySelector('[role="status"]')!;
    type(input, 'zzz');
    await vi.advanceTimersByTimeAsync(200); // request sent
    const signal = runSuggest.mock.calls[0]?.[3] as AbortSignal;
    key(input, 'Escape');
    expect(signal.aborted).toBe(true);
    resolve({ articles: [], entities: [] }); // lands anyway
    await vi.advanceTimersByTimeAsync(0);
    expect(status.textContent).toBe('');
    expect(input.getAttribute('aria-expanded')).toBe('false');
  });

  it('clears its status line when the panel closes', async () => {
    runSuggest.mockResolvedValue({ articles: [], entities: [] });
    const { input } = mount();
    const status = document.querySelector('[role="status"]')!;
    await typeAndSettle(input, 'zzzz');
    expect(status.textContent).toBe('Aucune correspondance.');
    key(input, 'Escape');
    expect(status.textContent).toBe('');
  });

  it('fetches again on refocus when a close cut the last fetch short', async () => {
    const { input } = mount();
    type(input, 'Ouaga');
    key(input, 'Escape'); // before the answer
    input.dispatchEvent(new Event('focus'));
    await vi.advanceTimersByTimeAsync(200);
    expect(runSuggest).toHaveBeenCalledTimes(1);
    expect(input.getAttribute('aria-expanded')).toBe('true');
    expect(options()).toHaveLength(3);
  });

  it('stays closed below two characters', async () => {
    const { input } = mount();
    await typeAndSettle(input, 'O');
    expect(input.getAttribute('aria-expanded')).toBe('false');
    expect(runSuggest).not.toHaveBeenCalled();
  });
});

describe('navigation', () => {
  it('never navigates on a pause — only on an explicit act', async () => {
    const { input, navigate } = mount();
    await typeAndSettle(input, 'Ouaga');
    await vi.advanceTimersByTimeAsync(5000);
    expect(navigate).not.toHaveBeenCalled();
  });

  it('runs the typed search from the highlighted "Search for" row on Enter', async () => {
    const { input, navigate } = mount();
    await typeAndSettle(input, 'Ouaga');
    const e = key(input, 'Enter');
    expect(e.defaultPrevented).toBe(true);
    expect(navigate).toHaveBeenCalledWith(
      expect.stringContaining('/s/afrique_ouest/recherche?q=Ouaga'),
    );
  });

  it('follows an article row to its stored item page on a page without site links', async () => {
    const { input, navigate } = mount();
    await typeAndSettle(input, 'Ouaga');
    key(input, 'ArrowDown');
    key(input, 'Enter');
    expect(navigate).toHaveBeenCalledWith('https://islam.zmo.de/s/afrique_ouest/item/7');
  });

  for (const [identifierUrls, path] of [
    [true, '/westafrica/item/iwac-article-0000007'],
    [false, '/westafrica/item/7'],
  ] as const) {
    it(`follows an article row onto the island's site (identifier URLs ${identifierUrls ? 'on' : 'off'})`, async () => {
      document.head.innerHTML = `<script type="application/json" id="${CONFIG_ISLAND_ID}">${JSON.stringify(
        {
          site: {
            slug: 'westafrica',
            base: '/westafrica',
            search: '/westafrica/search',
            identifier_urls: identifierUrls,
          },
        },
      )}</script>`;
      document.body.innerHTML = `
        <form data-iwac-header-search action="/westafrica/search/everything"><input name="q"></form>`;
      init();
      document.head.innerHTML = '';
      const { input, navigate } = mount();
      await typeAndSettle(input, 'Ouaga');
      key(input, 'ArrowDown');
      key(input, 'Enter');
      expect(navigate).toHaveBeenCalledWith(path);
    });
  }
});

describe('init', () => {
  it('enhances each header form once', () => {
    document.body.innerHTML = `
      <form data-iwac-header-search action="/search/everything"><input name="q"></form>`;
    init();
    init();
    expect(document.querySelectorAll('[role="listbox"]')).toHaveLength(1);
    expect(document.querySelector('form')!.dataset.iwacHeaderEnhanced).toBe('1');
  });

  it('reads its config from the JSON island and loads the stylesheet once', () => {
    // An inert data island, not `window.IWAC_HEADER_SEARCH = …` in an inline
    // script, so the site can run a `script-src 'self'` CSP.
    document.head.innerHTML = `<script type="application/json" id="${CONFIG_ISLAND_ID}">${JSON.stringify(
      {
        endpoints: { token: '/s/token', search: '/s/multi' },
        locale: 'en',
        site: { slug: null, base: '/s/afrique_ouest', search: '/search', identifier_urls: false },
        stylesheet: '/asset/dist/iwac-search-header.css?v=1',
      },
    )}</script>`;
    document.body.innerHTML = `
      <form data-iwac-header-search action="/search/everything"><input name="q"></form>`;
    expect(readConfig()).toEqual({
      endpoints: { token: '/s/token', search: '/s/multi' },
      locale: 'en',
      site: { slug: null, base: '/s/afrique_ouest', search: '/search', identifier_urls: false },
      stylesheet: '/asset/dist/iwac-search-header.css?v=1',
    });
    init();
    init();
    const links = document.head.querySelectorAll<HTMLLinkElement>('link[rel="stylesheet"]');
    expect(links).toHaveLength(1);
    expect(links[0]!.getAttribute('href')).toBe('/asset/dist/iwac-search-header.css?v=1');
    document.head.innerHTML = '';
  });

  it('falls back to the defaults when the island is missing or broken', () => {
    document.documentElement.setAttribute('lang', 'en-GB');
    document.head.innerHTML = `<script type="application/json" id="${CONFIG_ISLAND_ID}">{oops</script>`;
    expect(readConfig()).toEqual({
      endpoints: { token: '/discovery/token', search: '/search-api/multi_search' },
      locale: 'en',
      site: null,
      stylesheet: null,
    });
    document.head.innerHTML = '';
    document.documentElement.removeAttribute('lang');
  });
});
