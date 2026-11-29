import { afterEach, describe, expect, it } from 'vitest';
import { flushSync, mount, unmount } from 'svelte';
import type { IwacDoc, IwacHit } from '../../src/svelte/lib/types';
import HeadingsHarness from './HeadingsHarness.svelte';
import { defined } from './defined';

/**
 * A card's record text carries `dir="auto"` beside its `lang`, as the theme's
 * item page does: an Arabic title or excerpt under a left-to-right page then
 * lays out right-to-left, its punctuation on the correct side.
 */

let app: ReturnType<typeof mount> | null = null;

afterEach(() => {
  if (app) void unmount(app);
  app = null;
  document.body.innerHTML = '';
});

function render(hit: IwacHit): void {
  app = mount(HeadingsHarness, { target: document.body, props: { facets: [], hit } });
  flushSync();
}

const doc: IwacDoc = {
  id: '9',
  title: 'الإسلام في النيجر',
  type_s: 'article',
  language_ss: ['Arabe'],
};

describe('record text direction', () => {
  it('marks the title and abstract dir=auto with their lang', () => {
    render({ document: { ...doc, abstract: 'ملخص المقال' } });
    const title = defined(document.querySelector('.iwac-card__title a'), 'the title link');
    expect(title.getAttribute('lang')).toBe('ar');
    expect(title.getAttribute('dir')).toBe('auto');
    const body = defined(document.querySelector('.iwac-card__snippet'), 'the abstract');
    expect(body.getAttribute('lang')).toBe('ar');
    expect(body.getAttribute('dir')).toBe('auto');
  });

  it('marks a highlighted title and snippet the same way', () => {
    render({
      document: doc,
      highlights: [
        { field: 'title_txt', value: '<mark>الإسلام</mark> في النيجر' },
        { field: 'ocr_text', snippet: 'نص <mark>الإسلام</mark>' },
      ],
    });
    const title = defined(document.querySelector('.iwac-card__title a'), 'the title link');
    expect(title.querySelector('mark')).not.toBeNull();
    expect(title.getAttribute('dir')).toBe('auto');
    const body = defined(document.querySelector('.iwac-card__snippet'), 'the snippet');
    expect(body.querySelector('mark')).not.toBeNull();
    expect(body.getAttribute('dir')).toBe('auto');
  });
});
