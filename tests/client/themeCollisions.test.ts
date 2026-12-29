import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { compile } from 'svelte/compiler';
import { afterEach, describe, expect, it } from 'vitest';

/**
 * The theme styles bare elements, and a few of its rules outrank a component's
 * single scoped class: `button:hover:not(:disabled):not(.disabled)` is (0,3,1),
 * `.cls.svelte-x:hover` only (0,3,0). Each case below puts the theme rule AFTER
 * the component's compiled CSS, so source order cannot rescue the module and
 * only specificity decides. jsdom matches neither :hover nor :focus-visible, so
 * both are rewritten to classes in both sheets — a pseudo-class and a class
 * weigh the same.
 */

const THEME_INK = 'rgb(1, 2, 3)';

function compiledCss(component: string): string {
  const path = resolve(component);
  const out = compile(readFileSync(path, 'utf8'), {
    filename: path,
    generate: 'client',
    css: 'external',
  });
  // jsdom applies no @media block; the phone toolbar's rules sit in one.
  return (out.css?.code ?? '').replaceAll('(max-width: 767px)', 'all');
}

const asClasses = (css: string): string =>
  css.replaceAll(':hover', '.is-hover').replaceAll(':focus-visible', '.is-fv');

function mount(
  css: string,
  theme: string,
  tag: string,
  className: string,
  attrs: Record<string, string> = {},
): HTMLElement {
  const scoped = css.match(new RegExp(`\\.${className}\\.(svelte-[\\w-]+)`))?.[1];
  expect(scoped, `${className} is styled`).toBeTruthy();
  const style = document.createElement('style');
  style.dataset.testThemeCollision = '';
  style.textContent = `${asClasses(css)}\n${asClasses(theme)}`;
  document.head.appendChild(style);
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
  el.className = `${className} ${scoped} is-hover is-fv`;
  document.body.appendChild(el);
  return el;
}

afterEach(() => {
  document.body.innerHTML = '';
  document.head.querySelectorAll('[data-test-theme-collision]').forEach((n) => n.remove());
});

const HOVER_THEME = `button:hover:not(:disabled):not(.disabled) { color: ${THEME_INK}; }`;

const BUTTONS: [component: string, className: string][] = [
  ['src/svelte/components/ResultItem.svelte', 'iwac-card__type--filter'],
  ['src/svelte/components/ResultItem.svelte', 'iwac-card__author'],
  ['src/svelte/components/ResultItem.svelte', 'iwac-card__cite-link'],
  ['src/svelte/components/ResultItem.svelte', 'iwac-card__chip--filter'],
  ['src/svelte/components/SuggestDropdown.svelte', 'iwac-suggest__item'],
  ['src/svelte/components/SuggestDropdown.svelte', 'iwac-suggest__clear'],
  ['src/svelte/components/ExportMenu.svelte', 'iwac-export__item'],
  ['src/svelte/components/ResultsToolbar.svelte', 'iwac-search__filters-trigger'],
  ['src/svelte/components/FilterChip.svelte', 'iwac-chip'],
  ['src/svelte/components/ResultSummary.svelte', 'iwac-summary__clear'],
  ['src/svelte/components/ResultsEmpty.svelte', 'iwac-empty__clear'],
  ['src/svelte/components/DidYouMean.svelte', 'iwac-search__didyoumean-chip'],
  ['src/svelte/components/FacetGroup.svelte', 'iwac-facet__heading'],
  ['src/svelte/components/FacetGroup.svelte', 'iwac-facet__more'],
  ['src/svelte/components/FacetGroup.svelte', 'iwac-facet__search-clear'],
  ['src/svelte/components/FacetPanel.svelte', 'iwac-facets__clear-all'],
  ['src/svelte/components/FacetPanel.svelte', 'iwac-facets__group-heading'],
  ['src/svelte/components/DateRangeSlider.svelte', 'iwac-daterange__reset'],
  ['src/svelte/components/SearchInput.svelte', 'iwac-input__clear'],
  ['src/svelte/components/Pagination.svelte', 'iwac-pager__nav'],
  ['src/svelte-shared/components/Drawer.svelte', 'iwac-drawer__close'],
];

describe('module button hovers outrank the theme button base', () => {
  it('the harness sees the collision a bare scoped :hover loses', () => {
    const css = '.iwac-x.svelte-test:hover { color: rgb(9, 9, 9); }';
    const el = mount(css, HOVER_THEME, 'button', 'iwac-x');
    expect(getComputedStyle(el).color).toBe(THEME_INK);
  });
  it.each(BUTTONS)('%s .%s', (component, className) => {
    const el = mount(compiledCss(component), HOVER_THEME, 'button', className);
    expect(getComputedStyle(el).color).not.toBe(THEME_INK);
  });

  it('the masthead typeahead rows (header.css, unscoped)', () => {
    const style = document.createElement('style');
    style.dataset.testThemeCollision = '';
    style.textContent = asClasses(
      `${readFileSync(resolve('src/svelte/header.css'), 'utf8')}\n${HOVER_THEME}`,
    );
    document.head.appendChild(style);
    const el = document.createElement('button');
    el.className = 'iwac-header-suggest__item is-hover';
    document.body.appendChild(el);
    expect(getComputedStyle(el).color).not.toBe(THEME_INK);
  });
});

describe('module focus indicators replace the theme field ring', () => {
  const RING = 'rgb(1, 2, 3) 0px 0px 0px 3px';
  it.each([
    ['src/svelte/components/SearchInput.svelte', 'iwac-input__field', 'input', 'search', ':focus'],
    [
      'src/svelte/components/FacetGroup.svelte',
      'iwac-facet__search-input',
      'input',
      'search',
      ':focus',
    ],
    [
      'src/svelte/components/Pagination.svelte',
      'iwac-pager__jump-input',
      'input',
      'number',
      ':focus',
    ],
    ['src/svelte/components/FacetGroup.svelte', 'iwac-facet__checkbox', 'input', 'checkbox', ''],
  ])('%s .%s', (component, className, tag, type, focus) => {
    // The module's text fields style :focus; rewrite it like :focus-visible.
    const css = compiledCss(component).replaceAll(focus || ':focus-visible', '.is-fv');
    const theme = `input[type='${type}']:focus-visible { box-shadow: ${RING}; }`;
    const el = mount(css, theme, tag, className, { type });
    expect(getComputedStyle(el).boxShadow).not.toBe(RING);
  });
});

describe('selects keep the theme caret and centre their label', () => {
  it.each([
    ['src/svelte/components/SortSelect.svelte', 'iwac-sort__select'],
    ['src/svelte/components/Pagination.svelte', 'iwac-pager__size-select'],
  ])('%s .%s', (component, className) => {
    const theme = `select { background-image: url(caret.svg); width: 100%; padding: 8px 16px; padding-inline-end: 40px; }`;
    // The theme sheet comes FIRST here: an element rule loses to the class on
    // specificity whatever the order, so only a shorthand reset can drop it.
    const style = document.createElement('style');
    style.dataset.testThemeCollision = '';
    style.textContent = theme;
    document.head.appendChild(style);
    const el = mount(compiledCss(component), '', 'select', className);
    const cs = getComputedStyle(el);
    expect(cs.backgroundImage).toContain('caret.svg');
    expect(cs.paddingInlineEnd || cs.paddingRight).toBe('40px');
    expect(cs.paddingBlockStart || cs.paddingTop).toBe('0px');
    expect(cs.paddingBlockEnd || cs.paddingBottom).toBe('0px');
    expect(cs.width).not.toBe('100%');
  });
});
