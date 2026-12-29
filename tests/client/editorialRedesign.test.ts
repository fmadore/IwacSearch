import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushSync, mount, unmount } from 'svelte';
import type { IwacHit } from '../../src/svelte/lib/types';
import EditorialHarness from './EditorialHarness.svelte';
import { defined } from './defined';

const SAMPLE_HIT: IwacHit = {
  document: {
    id: '101',
    title: 'Le Ramadan à Ouagadougou',
    type_s: 'article',
    date: Date.parse('1995-02-03T00:00:00Z') / 1000,
    pub_year: 1995,
    country_ss: ['Burkina Faso'],
    newspaper_ss: ['Sidwaya'],
    abstract: 'Le jeûne du mois de Ramadan dans la capitale.',
    thumbnail_url: '/files/medium/101.jpg',
    omeka_url: '/s/afrique_ouest/item/101',
  },
};

let app: ReturnType<typeof mount> | null = null;

afterEach(() => {
  if (app) void unmount(app);
  app = null;
  document.body.innerHTML = '';
});

describe('SearchSyntaxHint disclosure', () => {
  it('starts collapsed with aria-describedby in the DOM and toggles open', () => {
    app = mount(EditorialHarness, {
      target: document.body,
      props: { locale: 'fr', surface: 'syntax' },
    });
    flushSync();

    const details = defined(
      document.querySelector<HTMLDetailsElement>('.iwac-syntax'),
      'syntax help',
    );
    const toggle = defined(details.querySelector('summary'), 'syntax summary');
    const body = defined(details.querySelector('#iwac-syntax-hint-test'), 'syntax hint');
    expect(toggle.textContent?.trim()).toBe('Syntaxe de recherche');
    expect(body.textContent).toContain('"expression exacte"');
    expect(details.open).toBe(false);
    toggle.click();
    expect(details.open).toBe(true);
    toggle.click();
    expect(details.open).toBe(false);
  });
});

describe('ResultSummary without ms timing', () => {
  it('renders the result count without any ms timing readout', () => {
    app = mount(EditorialHarness, {
      target: document.body,
      props: { locale: 'en', surface: 'summary' },
    });
    flushSync();

    const strip = defined(document.querySelector<HTMLElement>('.iwac-summary'), 'summary strip');
    expect(strip.textContent).toContain('1\u202f284');
    expect(strip.textContent).toContain('results');
    expect(strip.textContent).not.toMatch(/\bms\b/i);
    expect(strip.querySelector('.iwac-summary__timing')).toBeNull();
  });
});

describe('ResultsList empty state', () => {
  it('avoids mentioning nonexisting filters when no filters are active', () => {
    app = mount(EditorialHarness, {
      target: document.body,
      props: { locale: 'fr', surface: 'empty-list', activeFilters: {} },
    });
    flushSync();

    const empty = defined(
      document.querySelector<HTMLElement>('.iwac-results__empty'),
      'empty message',
    );
    expect(empty.textContent).not.toMatch(/filtre/i);
  });

  it('suggests removing a filter only when filters are active', () => {
    app = mount(EditorialHarness, {
      target: document.body,
      props: { locale: 'en', surface: 'empty-list', activeFilters: { country_ss: ['Niger'] } },
    });
    flushSync();

    const empty = defined(
      document.querySelector<HTMLElement>('.iwac-results__empty'),
      'empty message',
    );
    expect(empty.textContent).toMatch(/remove a filter/i);
  });
});

describe('Drawer close control', () => {
  it('renders an accessible close button with a non-empty inline SVG icon', () => {
    const onClose = vi.fn();
    app = mount(EditorialHarness, {
      target: document.body,
      props: { locale: 'fr', surface: 'drawer', onClose },
    });
    flushSync();

    const btn = defined(
      document.querySelector<HTMLButtonElement>('.iwac-drawer__close'),
      'drawer close button',
    );
    const svg = defined(btn.querySelector('svg'), 'close svg icon');
    expect(btn.getAttribute('aria-label')).toBe('Fermer les filtres');
    expect(svg.getAttribute('width')).toBe('1em');
    expect(svg.getAttribute('height')).toBe('1em');

    btn.click();
    expect(onClose).toHaveBeenCalledTimes(1);
  });
});

describe('ResultItem broadsheet list vs gallery structure', () => {
  it('places dateline and title in .iwac-card__lead ahead of the narrow list thumb', () => {
    app = mount(EditorialHarness, {
      target: document.body,
      props: { locale: 'fr', surface: 'card', hit: SAMPLE_HIT, layout: 'list' },
    });
    flushSync();

    const card = defined(document.querySelector<HTMLElement>('.iwac-card--list'), 'list card');
    const children = [...card.children].map((el) => el.className);
    expect(children[0]).toContain('iwac-card__lead');
    expect(children[1]).toContain('iwac-card__thumb');
    expect(children[2]).toContain('iwac-card__details');
    expect(card.querySelector('.iwac-card__lead .iwac-card__head')).not.toBeNull();
    expect(card.querySelector('.iwac-card__lead .iwac-card__title')).not.toBeNull();
    expect(card.querySelector('.iwac-card__thumb img')?.getAttribute('sizes')).toBe(
      '(max-width: 599px) 72px, 112px',
    );
  });

  it('keeps gallery tile layout and responsive image sizes unchanged', () => {
    app = mount(EditorialHarness, {
      target: document.body,
      props: { locale: 'fr', surface: 'card', hit: SAMPLE_HIT, layout: 'gallery' },
    });
    flushSync();

    const card = defined(
      document.querySelector<HTMLElement>('.iwac-card--gallery'),
      'gallery card',
    );
    expect(card.querySelector('.iwac-card__thumb--gallery img')?.getAttribute('sizes')).toBe(
      '(max-width: 599px) 45vw, 200px',
    );
    expect(card.querySelector('.iwac-card__body--gallery')).not.toBeNull();
  });
});
