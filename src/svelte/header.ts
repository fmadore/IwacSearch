/**
 * Header search autocomplete — a tiny, framework-free enhancer for the
 * IWAC-theme site header search box.
 *
 * The theme renders a plain GET form:
 *
 *   <form data-iwac-header-search method="get" action="…/recherche">
 *     <input name="q"> <button type="submit">⌕</button>
 *   </form>
 *
 * Without JS that already works — submitting navigates to the module's
 * faceted /search (or /recherche) landing page, whose Svelte client
 * hydrates `?q=` straight from the URL (see lib/urlState.ts). This script
 * progressively enhances it with a Typesense typeahead, reusing the
 * module's own `runSuggest()` so the suggest contract (scoped-key mint,
 * facet_query, locked-filter scope) lives in exactly one place. It imports
 * the free function rather than TypesenseClient on purpose: class methods
 * are never tree-shaken, so importing the client would ship export / map /
 * union / histogram / facet-value code on EVERY public page of the site for
 * the sake of one method.
 *
 * Rows mirror the in-app SuggestDropdown:
 *   1. "Search for «q»"  → landing?q=<q>
 *   2. article hits      → the item page on the reader's site (lib/siteUrl.ts;
 *                          fallback landing?q=<title>)
 *   3. entity values     → landing?q=<value> (the landing page is the federated
 *                          "search everything" surface, which reads ?q rather
 *                          than the ?f.<field>= facet params standalone /search
 *                          hydrates — so an entity click searches its name)
 *
 * It ships as its own IIFE bundle (vite --mode header) injected by
 * Module.php on every public site page, NOT the full search app — see
 * scripts/check-bundle-size.js for both budgets. Its strings come from
 * `translateSuggest()`, never `translate()`: the latter reads the app's whole
 * STRINGS table, which the size check refuses to find in this bundle.
 * Endpoints, locale, site links and the stylesheet URL come from a JSON data island the
 * module prints in the head (`Site\HeaderSearchIsland`, never an executable
 * inline script, so a `script-src 'self'` CSP holds); the landing URL is read
 * from the form's own action.
 */

import { runSuggest } from './lib/suggestQuery';
import { facetLabel, normalizeLocale, translateSuggest, type Locale } from './lib/i18n';
import {
  actionOf,
  buildSuggestRows,
  titleMarkupOf,
  urlOf,
  type SuggestRow,
} from './lib/suggestions';
import { parseSiteLinks, setSiteLinks, type SiteLinks } from './lib/siteUrl';
import type { IwacBootstrap, SuggestResult } from './lib/types';

import './header.css';

const DEFAULT_TOKEN_ENDPOINT = '/discovery/token';
const DEFAULT_SEARCH_ENDPOINT = '/search-api/multi_search';
const DEBOUNCE_MS = 140;
const MIN_CHARS = 2;
const BLUR_CLOSE_MS = 140;

/** The island's id: `Site\HeaderSearchIsland::ID` (tests/php pins the two). */
export const CONFIG_ISLAND_ID = 'iwac-header-search-config';

interface RawConfig {
  endpoints?: { token?: string; search?: string };
  locale?: string;
  site?: unknown;
  stylesheet?: string;
}

export interface HeaderConfig {
  endpoints: { token: string; search: string };
  locale: Locale;
  /** Where rows link (lib/siteUrl.ts); null → the stored URLs. */
  site: SiteLinks | null;
  /** The dropdown's stylesheet; absent → none is loaded. */
  stylesheet: string | null;
}

let uid = 0;

/** The island's object, or {} when it is missing or not JSON. */
function readIsland(): RawConfig {
  const text = document.getElementById(CONFIG_ISLAND_ID)?.textContent;
  if (!text) return {};
  try {
    const parsed: unknown = JSON.parse(text);
    return parsed !== null && typeof parsed === 'object' ? (parsed as RawConfig) : {};
  } catch {
    return {};
  }
}

export function readConfig(): HeaderConfig {
  const raw = readIsland();
  const token = raw.endpoints?.token || DEFAULT_TOKEN_ENDPOINT;
  const search = raw.endpoints?.search || DEFAULT_SEARCH_ENDPOINT;
  // Prefer the server-stamped locale; fall back to <html lang>; default fr.
  const langAttr = document.documentElement.getAttribute('lang') ?? '';
  const locale = normalizeLocale(raw.locale ?? langAttr.slice(0, 2));
  const stylesheet = typeof raw.stylesheet === 'string' && raw.stylesheet ? raw.stylesheet : null;
  return { endpoints: { token, search }, locale, site: parseSiteLinks(raw.site), stylesheet };
}

/**
 * Load the dropdown's stylesheet, once. Appended from here rather than linked
 * in the head because it styles a panel that stays hidden until the reader
 * types, so it must never hold the first paint, and only a page with a form
 * to enhance needs it.
 */
function loadStylesheet(href: string | null): void {
  if (!href || document.querySelector(`link[data-iwac-header-css]`)) return;
  const link = document.createElement('link');
  link.rel = 'stylesheet';
  link.href = href;
  link.dataset.iwacHeaderCss = '';
  document.head.appendChild(link);
}

/** Minimal bootstrap — `suggest()` only touches endpoints + (optional) scope. */
function buildBootstrap(cfg: HeaderConfig): IwacBootstrap {
  return {
    block_id: 'header',
    mode: 'compact',
    locale: cfg.locale,
    locked_filters: '',
    prominent_facets: [],
    default_sort: '_text_match:desc',
    results_per_page: 10,
    // Lets the typeahead reconcile entity aliases ("RCI" → "Radio Côte
    // d'Ivoire") via the index collection, like the in-app surfaces.
    index_collection_alias: 'iwac_index_current',
    endpoints: cfg.endpoints,
  };
}

/** Append/override query params on a (possibly relative) base URL. */
function withParams(base: string, params: Record<string, string>): string {
  const url = new URL(base, window.location.origin);
  for (const [key, value] of Object.entries(params)) {
    url.searchParams.set(key, value);
  }
  return url.toString();
}

export class HeaderSearch {
  private readonly bootstrap: IwacBootstrap;
  private readonly locale: Locale;
  private readonly landing: string;
  /** The positioned, visible dropdown — holds the listbox and its status line. */
  private readonly panel: HTMLDivElement;
  /** role=listbox: options only, so a screen reader can count and walk them. */
  private readonly listbox: HTMLDivElement;
  /**
   * "No matches." — a persistent polite region OUTSIDE the listbox. It used to
   * be a role=status div appended among the options (a listbox may own only
   * options), and re-created on every render, which a live region that
   * arrives already populated never announces.
   */
  private readonly status: HTMLDivElement;
  private readonly host: HTMLElement;

  private rows: SuggestRow[] = [];
  private highlighted = 0;
  private isOpen = false;
  private debounceTimer: number | null = null;
  /** The blur's deferred close: a refocus inside BLUR_CLOSE_MS cancels it. */
  private blurTimer: number | null = null;
  private inflight = 0;
  /**
   * Suggestions for the current text are on their way (the debounce or the
   * request). The status line stays empty meanwhile: it is a live region,
   * and writing "No matches" into it before the answer arrived made a screen
   * reader say so on every keystroke.
   */
  private pending = false;
  /** The request a newer keystroke supersedes: aborted, not merely ignored. */
  private request: AbortController | null = null;
  /** A close cancelled the fetch for the text in the box: its rows are not its answer. */
  private unanswered = false;
  /**
   * The suggestions for the current text failed (network, timeout, server).
   * The status line then says the suggestions are unavailable rather than
   * "No matches": a screen reader was told there was nothing to find when the
   * request had only failed, and the plain submit still works either way.
   */
  private failed = false;

  constructor(
    private readonly form: HTMLFormElement,
    private readonly input: HTMLInputElement,
    cfg: HeaderConfig,
    /** Every action here is a page load; injectable so the tests can watch it. */
    private readonly navigate: (url: string) => void = (url) => window.location.assign(url),
  ) {
    this.bootstrap = buildBootstrap(cfg);
    this.locale = cfg.locale;
    // The landing page lives on the form's action — set by the theme via the
    // iwacSearchUrl helper (locale-correct, the federated page). Fall back to
    // the global federated route.
    this.landing = form.getAttribute('action') || '/search/everything';

    this.host = this.resolveHost();
    this.panel = document.createElement('div');
    this.panel.className = 'iwac-header-suggest';
    this.listbox = document.createElement('div');
    this.listbox.className = 'iwac-header-suggest__list';
    this.listbox.id = `iwac-header-suggest-${++uid}`;
    this.listbox.setAttribute('role', 'listbox');
    this.listbox.setAttribute('aria-label', translateSuggest(this.locale, 'suggestions'));
    this.status = document.createElement('div');
    this.status.className = 'iwac-header-suggest__empty';
    this.status.setAttribute('role', 'status');
    this.panel.append(this.listbox, this.status);
    this.host.appendChild(this.panel);

    // ARIA combobox wiring on the existing input.
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', this.listbox.id);
    input.setAttribute('autocomplete', 'off');

    this.wire();
  }

  /**
   * Anchor the dropdown to the `.main-header__search-form` wrapper (a block
   * box) rather than the inner flex pill, and guarantee it's a positioned
   * ancestor even if the theme CSS hasn't been rebuilt yet.
   */
  private resolveHost(): HTMLElement {
    const host =
      this.form.closest<HTMLElement>('.main-header__search-form') ??
      this.form.parentElement ??
      this.form;
    if (getComputedStyle(host).position === 'static') {
      host.style.position = 'relative';
    }
    return host;
  }

  /**
   * The panel's life — the same contract the in-app dropdown keeps
   * (lib/typeahead.svelte.ts), expressed in plain listeners:
   *
   *   opens   on a keystroke that leaves >= MIN_CHARS in the box, on focus
   *           with that much already there, and on ArrowDown
   *   closes  on a pointer press outside it, on blur, on Escape, on picking a
   *           row, and when the box drops below MIN_CHARS (emptying included)
   *
   * A typing PAUSE is in neither column, and never has been here: the debounce
   * below fetches suggestions and re-renders the rows, and that is all it does.
   * Nothing on this surface navigates without an explicit act — Enter (native
   * submit, or the highlighted row) or a click on a row. The masthead sits on
   * every public page of the site, so a pause-triggered page load would be the
   * worst version of the bug 3.16.1 fixes in the search block; the assertion
   * is worth writing down even though the code has always honoured it.
   */
  private wire(): void {
    this.input.addEventListener('input', () => this.onInput());
    this.input.addEventListener('keydown', (e) => this.onKeydown(e));
    this.input.addEventListener('focus', () => {
      // Back before the blur's close fired: keep the panel, rather than
      // reopening it here and letting that timer shut it a moment later.
      if (this.blurTimer !== null) clearTimeout(this.blurTimer);
      this.blurTimer = null;
      if (this.input.value.trim().length < MIN_CHARS) return;
      // A close that cut the fetch short left the rows of no answer: fetch again.
      if (this.unanswered) this.onInput();
      else this.open();
    });
    this.input.addEventListener('blur', () => {
      // Defer so a click on a row lands before the dropdown is hidden.
      if (this.blurTimer !== null) clearTimeout(this.blurTimer);
      this.blurTimer = window.setTimeout(() => {
        this.blurTimer = null;
        this.close();
      }, BLUR_CLOSE_MS);
    });
    // A pointer press that isn't for the typeahead closes it immediately —
    // including one on the panel's own dead space, which is where a reader
    // aiming at the masthead or page content underneath actually lands. The
    // blur handler alone waits BLUR_CLOSE_MS and doesn't fire at all for a
    // press on a non-focusable region of the panel itself.
    document.addEventListener(
      'pointerdown',
      (e) => {
        if (!this.isOpen) return;
        const target = e.target;
        if (target instanceof Node && (this.input.contains(target) || target === this.input)) {
          return;
        }
        if (target instanceof Element && target.closest('.iwac-header-suggest__item')) return;
        this.close();
      },
      true,
    );
    // Re-clamp to the viewport on resize/rotate while the panel is open.
    window.addEventListener(
      'resize',
      () => {
        if (this.isOpen) this.clampHorizontal();
      },
      { passive: true },
    );
    // Submit (button click, or Enter while the dropdown is closed) runs a
    // full-text search for exactly what was typed.
    this.form.addEventListener('submit', (e) => {
      const q = this.input.value.trim();
      if (q.length === 0) return; // let the empty form no-op
      e.preventDefault();
      this.navigate(withParams(this.landing, { q }));
    });
  }

  /**
   * Drop the suggestions on their way: the debounce, the request (aborted),
   * and through the token any answer already in flight. A newer keystroke
   * supersedes them, and so does a close — an answer reaching a closed panel
   * used to write "No matches" into its live region.
   */
  private cancel(): void {
    if (this.debounceTimer !== null) clearTimeout(this.debounceTimer);
    this.debounceTimer = null;
    this.request?.abort();
    this.request = null;
    this.inflight++;
    this.pending = false;
    this.failed = false;
  }

  private onInput(): void {
    const q = this.input.value.trim();
    this.cancel();
    this.unanswered = false;
    if (q.length < MIN_CHARS) {
      this.rows = [];
      this.close();
      return;
    }
    this.pending = true;
    this.setRows({ articles: [], entities: [] }); // show the "Search for…" row immediately
    this.open();
    const token = ++this.inflight;
    this.debounceTimer = window.setTimeout(() => {
      this.debounceTimer = null;
      const request = new AbortController();
      this.request = request;
      runSuggest(this.bootstrap, q, undefined, request.signal)
        .then((r) => {
          if (token !== this.inflight) return; // superseded by a newer keystroke
          this.pending = false;
          this.setRows(r);
        })
        .catch(() => {
          // A failure keeps the "Search for…" row — the plain submit still
          // works — and says so in the status line (see `failed`). An abort
          // lands here too, always for a superseded token.
          if (token !== this.inflight) return;
          this.pending = false;
          this.failed = true;
          this.setRows({ articles: [], entities: [] });
        });
    }, DEBOUNCE_MS);
  }

  private setRows(result: SuggestResult): void {
    // Shared row model (lib/suggestions.ts) — same order as the in-app
    // dropdown: the "Search for…" action first, then articles, then entities.
    this.rows = buildSuggestRows(this.input.value.trim(), result.articles, result.entities);
    this.highlighted = 0; // re-arm on the "Search for…" action
    this.render();
  }

  private render(): void {
    const q = this.input.value.trim();
    this.listbox.textContent = '';
    this.rows.forEach((row, i) => this.listbox.appendChild(this.renderRow(row, i, q)));
    const hasSuggestions = this.rows.some((r) => r.kind !== 'search');
    this.status.textContent =
      hasSuggestions || this.pending || !this.isOpen
        ? ''
        : translateSuggest(this.locale, this.failed ? 'suggestions_unavailable' : 'no_matches');
    this.renderHighlight();
    // Row content (and therefore the panel's width) just changed — re-clamp.
    if (this.isOpen) this.clampHorizontal();
  }

  private renderRow(row: SuggestRow, index: number, q: string): HTMLElement {
    const el: HTMLElement =
      row.kind === 'article' ? document.createElement('a') : document.createElement('button');
    el.className = 'iwac-header-suggest__item';
    el.setAttribute('role', 'option');
    // Addressable by aria-activedescendant, and never a Tab stop: focus stays
    // in the input for the whole combobox, as the pattern requires.
    el.id = `${this.listbox.id}-opt-${index}`;
    el.tabIndex = -1;
    el.dataset.index = String(index);
    if (el instanceof HTMLButtonElement) el.type = 'button';

    if (row.kind === 'search' || row.kind === 'history') {
      el.classList.add('iwac-header-suggest__item--search');
      // No leading magnifying-glass here: the header input already has its
      // own search-submit icon right above the panel, so a second ⌕ on this
      // row read as a duplicated search icon. The bold "Search for «q»" label
      // carries the affordance on its own (entity rows are text + tag too).
      // ('history' rows never occur here — the header builds prefix rows
      // only — but the shared SuggestRow union includes them.)
      const title = document.createElement('span');
      title.className = 'iwac-header-suggest__title';
      title.textContent = translateSuggest(this.locale, 'search_for', { q });
      el.append(title);
    } else if (row.kind === 'entity') {
      el.classList.add('iwac-header-suggest__item--entity');
      const title = document.createElement('span');
      title.className = 'iwac-header-suggest__title';
      title.textContent = row.entity.value;
      const tag = document.createElement('span');
      tag.className = 'iwac-header-suggest__tag';
      tag.textContent = facetLabel(row.entity.field, this.locale);
      el.append(title, tag);
    } else {
      (el as HTMLAnchorElement).href = urlOf(row.hit) ?? '#';
      const title = document.createElement('span');
      title.className = 'iwac-header-suggest__title';
      title.innerHTML = titleMarkupOf(row.hit); // sanitized: <mark> only
      el.appendChild(title);
    }

    // Keep input focus so the dropdown survives the click long enough to act.
    el.addEventListener('mousedown', (e) => e.preventDefault());
    // Only a mouse that MOVES chooses a row: rows appear under a resting one,
    // and Enter must still run the search (as in SuggestDropdown.svelte).
    el.addEventListener('mousemove', (e) => {
      if (!e.movementX && !e.movementY) return;
      this.highlighted = index;
      this.renderHighlight();
    });
    el.addEventListener('click', (e) => {
      // Let cmd/ctrl/middle-click open an article in a new tab.
      if (row.kind === 'article' && urlOf(row.hit) && (e.metaKey || e.ctrlKey || e.button === 1)) {
        return;
      }
      e.preventDefault();
      this.activate(row);
    });
    return el;
  }

  /**
   * Paint the highlighted row and point the input's aria-activedescendant at
   * it. Without the pointer, arrowing through the suggestions moved a visual
   * highlight and told a screen reader nothing (WCAG 4.1.2) — on every page
   * of the site, since this box is the masthead's.
   */
  private renderHighlight(): void {
    let activeId: string | null = null;
    const items = this.listbox.querySelectorAll<HTMLElement>('.iwac-header-suggest__item');
    items.forEach((el) => {
      const active = Number(el.dataset.index) === this.highlighted;
      el.classList.toggle('iwac-header-suggest__item--active', active);
      el.setAttribute('aria-selected', active ? 'true' : 'false');
      if (active) activeId = el.id;
    });
    if (this.isOpen && activeId) {
      this.input.setAttribute('aria-activedescendant', activeId);
    } else {
      this.input.removeAttribute('aria-activedescendant');
    }
  }

  private activate(row: SuggestRow): void {
    // Shared activation semantics (lib/suggestions.ts), mapped onto the
    // header's navigate-to-landing behaviour: unlike the in-app dropdown
    // (which mutates live search state), every action here is a navigation.
    const action = actionOf(row);
    switch (action.type) {
      case 'navigate':
        this.navigate(action.url);
        return;
      case 'pick-entity':
        // The landing page is the federated "search everything" surface,
        // which reads ?q (not the ?f.<field>= facet params standalone
        // /search hydrates). Search the entity's name as text so the click
        // lands on matching content plus the entity itself.
        this.navigate(withParams(this.landing, { q: action.value }));
        return;
      case 'run-search':
      case 'pick-query': {
        const q = action.query || this.input.value.trim();
        if (q.length > 0) this.navigate(withParams(this.landing, { q }));
        return;
      }
    }
  }

  private onKeydown(e: KeyboardEvent): void {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      if (!this.isOpen && this.input.value.trim().length >= MIN_CHARS) this.open();
      this.move(1);
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      this.move(-1);
    } else if (e.key === 'Enter') {
      const row = this.isOpen ? (this.rows[this.highlighted] ?? this.rows[0]) : undefined;
      if (row) {
        e.preventDefault();
        this.activate(row);
      }
      // else: dropdown closed → let the native form submit handler run.
    } else if (e.key === 'Escape') {
      if (this.isOpen) {
        e.preventDefault();
        this.close();
      }
    }
  }

  private move(delta: number): void {
    if (this.rows.length === 0) return;
    this.highlighted = (this.highlighted + delta + this.rows.length) % this.rows.length;
    this.renderHighlight();
  }

  private open(): void {
    if (this.isOpen) return;
    this.isOpen = true;
    this.panel.classList.add('iwac-header-suggest--open');
    this.input.setAttribute('aria-expanded', 'true');
    this.renderHighlight();
    this.clampHorizontal();
  }

  private close(): void {
    if (this.pending) this.unanswered = true;
    this.cancel();
    if (!this.isOpen) return;
    this.isOpen = false;
    // A closed panel has nothing to report.
    this.status.textContent = '';
    this.panel.classList.remove('iwac-header-suggest--open');
    this.input.setAttribute('aria-expanded', 'false');
    // A pointer at an option nobody can see would be read out as current.
    this.input.removeAttribute('aria-activedescendant');
    // Drop the inline clamp so the next open re-measures from the CSS anchor.
    this.panel.style.left = '';
    this.panel.style.right = '';
  }

  /**
   * Keep the dropdown within the viewport at any screen size.
   *
   * CSS anchors the panel to one edge of the search box (its right edge ≥md,
   * its left edge <md). But the box floats in the middle of the header with
   * variable-width language/theme toggles beside it, so a wide panel — long
   * article titles stretch it toward its max-width — can spill past the
   * opposite viewport edge. After CSS has placed it, measure; if either edge
   * crosses an 8px gutter, pin an explicit physical `left` that pulls it back
   * in. Physical-pixel math is RTL-safe, and `left` never collides with the
   * open animation's `transform: translateY`.
   */
  private clampHorizontal(): void {
    const panel = this.panel;
    // Re-measure from the CSS baseline every call: drop any prior nudge first.
    panel.style.left = '';
    panel.style.right = '';
    if (!this.isOpen) return;

    const gutter = 8;
    const viewport = document.documentElement.clientWidth;
    const rect = panel.getBoundingClientRect();

    let targetLeft = rect.left;
    // Pull in from the right edge first, then guarantee the left edge — so if
    // the panel is somehow wider than the viewport the left gutter wins and
    // the start of each row stays readable rather than being clipped.
    if (targetLeft + rect.width > viewport - gutter) {
      targetLeft = viewport - gutter - rect.width;
    }
    if (targetLeft < gutter) {
      targetLeft = gutter;
    }
    if (Math.abs(targetLeft - rect.left) < 0.5) return; // already in bounds

    const hostLeft = this.host.getBoundingClientRect().left;
    panel.style.left = `${Math.round(targetLeft - hostLeft)}px`;
    panel.style.right = 'auto';
  }
}

/** Enhance every header search form on the page (idempotent). Exported for the tests. */
export function init(): void {
  const forms = document.querySelectorAll<HTMLFormElement>('form[data-iwac-header-search]');
  if (forms.length === 0) return;
  const cfg = readConfig();
  setSiteLinks(cfg.site);
  loadStylesheet(cfg.stylesheet);
  forms.forEach((form) => {
    if (form.dataset.iwacHeaderEnhanced === '1') return;
    const input = form.querySelector<HTMLInputElement>(
      'input[name="q"], input[type="search"], input[type="text"]',
    );
    if (!input) return;
    form.dataset.iwacHeaderEnhanced = '1';
    new HeaderSearch(form, input, cfg);
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', init, { once: true });
} else {
  init();
}
