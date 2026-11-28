import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushSync, mount, unmount } from 'svelte';
import Pagination from '../../src/svelte/components/Pagination.svelte';

/**
 * The pager's tools row (page jump, page size). A surface that does not own
 * the page size (the federated union tab) with few pages has neither control,
 * and the row used to render anyway: an empty div with its bottom padding.
 */

let app: ReturnType<typeof mount> | null = null;

afterEach(() => {
  if (app) void unmount(app);
  app = null;
  document.body.innerHTML = '';
});

const noop = (): void => {};

describe('Pagination tools row', () => {
  it('is absent when it would hold no control', () => {
    app = mount(Pagination, {
      target: document.body,
      props: { currentPage: 1, totalPages: 3, onPageChange: noop, perPage: 20 },
    });
    flushSync();
    expect(document.querySelector('.iwac-pager__tools')).toBeNull();
  });

  it('holds the size picker when the surface owns the page size', () => {
    app = mount(Pagination, {
      target: document.body,
      props: {
        currentPage: 1,
        totalPages: 3,
        onPageChange: noop,
        perPage: 20,
        onPerPageChange: noop,
      },
    });
    flushSync();
    expect(document.querySelector('.iwac-pager__tools select')).not.toBeNull();
  });
});

describe('Pagination page jump', () => {
  function mountDeep(onPageChange: (next: number) => void): {
    input: HTMLInputElement;
    form: HTMLFormElement;
  } {
    app = mount(Pagination, {
      target: document.body,
      props: { currentPage: 5, totalPages: 40, onPageChange },
    });
    flushSync();
    const form = document.querySelector<HTMLFormElement>('.iwac-pager__jump');
    const input = document.querySelector<HTMLInputElement>('.iwac-pager__jump-input');
    if (!form || !input) throw new Error('jump box not rendered');
    return { input, form };
  }

  function type(input: HTMLInputElement, value: string): void {
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();
  }

  function submit(form: HTMLFormElement): void {
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    flushSync();
  }

  /** #137: Number('') is 0, which the clamp used to turn into page 1. */
  it('ignores an empty or blank field instead of jumping to page 1', () => {
    const onPageChange = vi.fn();
    const { input, form } = mountDeep(onPageChange);
    submit(form);
    type(input, '   ');
    submit(form);
    type(input, 'abc');
    submit(form);
    expect(onPageChange).not.toHaveBeenCalled();
  });

  it('goes to the page typed, clamped to the last one', () => {
    const onPageChange = vi.fn();
    const { input, form } = mountDeep(onPageChange);
    type(input, '12');
    submit(form);
    expect(onPageChange).toHaveBeenLastCalledWith(12);
    type(input, '999');
    submit(form);
    expect(onPageChange).toHaveBeenLastCalledWith(40);
  });
});
