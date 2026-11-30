import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushSync, mount, unmount } from 'svelte';
import DateRangeSlider from '../../src/svelte/components/DateRangeSlider.svelte';
import type { YearRange } from '../../src/svelte/lib/types';
import { defined } from './defined';

/**
 * The year slider's pointer and key commits (#137).
 *
 * Pinned: two thumbs at the same year are dragged by the first move's
 * direction (the later `to` thumb always took the press and could not go
 * below `from`, so at the top of the span the range could not be widened);
 * a reset or a drag cancels a key commit still waiting, which emitted the
 * same range a second time 400 ms later; and a track with no width yields a
 * year, not NaN.
 */

let app: ReturnType<typeof mount> | null = null;
let width = 100;

beforeEach(() => {
  vi.useFakeTimers();
  width = 100;
  // jsdom lays nothing out and has no pointer capture.
  vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(
    () => ({ left: 0, top: 0, width, height: 10, right: width, bottom: 10 }) as DOMRect,
  );
  Object.assign(HTMLElement.prototype, {
    setPointerCapture: () => {},
    releasePointerCapture: () => {},
    hasPointerCapture: () => true,
  });
});

afterEach(() => {
  if (app) void unmount(app);
  app = null;
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.useRealTimers();
});

/** 2000–2100 on a 100px track: one pixel per year. */
function setup(value: YearRange | null) {
  const onChange = vi.fn<(next: YearRange | null) => void>();
  app = mount(DateRangeSlider, {
    target: document.body,
    props: { value, min: 2000, max: 2100, onChange },
  });
  flushSync();
  const thumbs = [...document.querySelectorAll<HTMLElement>('[role="slider"]')];
  const from = defined(thumbs[0], 'the from thumb');
  const to = defined(thumbs[1], 'the to thumb');
  return { onChange, from, to };
}

function pointer(el: HTMLElement, type: string, clientX: number): void {
  el.dispatchEvent(new MouseEvent(type, { clientX, bubbles: true, cancelable: true }));
  flushSync();
}

describe('DateRangeSlider', () => {
  it('drags the lower thumb down when both sit at the top of the span', () => {
    const { onChange, from, to } = setup({ from: 2100 });
    expect(from.getAttribute('aria-valuenow')).toBe('2100');
    expect(to.getAttribute('aria-valuenow')).toBe('2100');
    // The press lands on `to`, the later thumb, as it does in a browser.
    pointer(to, 'pointerdown', 100);
    pointer(to, 'pointermove', 90);
    pointer(to, 'pointermove', 80);
    pointer(to, 'pointerup', 80);
    expect(from.getAttribute('aria-valuenow')).toBe('2080');
    expect(to.getAttribute('aria-valuenow')).toBe('2100');
    expect(onChange).toHaveBeenLastCalledWith({ from: 2080 });
  });

  it('drags the upper thumb up when overlapping thumbs move right', () => {
    const { onChange, from, to } = setup({ from: 2050, to: 2050 });
    pointer(from, 'pointerdown', 50);
    pointer(from, 'pointermove', 50); // no direction yet
    pointer(from, 'pointermove', 70);
    pointer(from, 'pointerup', 70);
    expect(from.getAttribute('aria-valuenow')).toBe('2050');
    expect(to.getAttribute('aria-valuenow')).toBe('2070');
    expect(onChange).toHaveBeenLastCalledWith({ from: 2050, to: 2070 });
  });

  it('commits a key move once, not again after a reset', async () => {
    const { onChange, from } = setup({ from: 2010 });
    from.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
    flushSync();
    const reset = defined(document.querySelector<HTMLButtonElement>('button'), 'reset');
    reset.click();
    flushSync();
    expect(onChange).toHaveBeenCalledTimes(1);
    expect(onChange).toHaveBeenLastCalledWith(null);
    await vi.advanceTimersByTimeAsync(1000);
    expect(onChange).toHaveBeenCalledTimes(1);
  });

  it('drops a waiting key commit when a drag starts', async () => {
    const { onChange, from, to } = setup({ from: 2010, to: 2090 });
    from.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
    flushSync();
    pointer(to, 'pointerdown', 90);
    await vi.advanceTimersByTimeAsync(1000); // mid-drag: nothing emitted
    expect(onChange).not.toHaveBeenCalled();
    pointer(to, 'pointerup', 60);
    expect(onChange).toHaveBeenCalledTimes(1);
    expect(onChange).toHaveBeenLastCalledWith({ from: 2011, to: 2090 });
  });

  it('commits a typed year, clamped to the span, and orders a reversed pair', () => {
    const { onChange, from, to } = setup({ from: 2010, to: 2090 });
    const [fromBox, toBox] = [
      ...document.querySelectorAll<HTMLInputElement>('input[type="number"]'),
    ];
    const type = (box: HTMLInputElement | undefined, text: string): void => {
      const el = defined(box, 'a year box');
      el.value = text;
      el.dispatchEvent(new Event('change', { bubbles: true }));
      flushSync();
    };

    type(fromBox, '2042');
    expect(onChange).toHaveBeenLastCalledWith({ from: 2042, to: 2090 });
    expect(from.getAttribute('aria-valuenow')).toBe('2042');

    type(toBox, '3000'); // past the span: clamps to its end, which is no bound at all
    expect(onChange).toHaveBeenLastCalledWith({ from: 2042 });
    expect(defined(toBox, 'to box').value).toBe('2100');

    type(toBox, '2020'); // below From: the pair is ordered, not refused
    expect(onChange).toHaveBeenLastCalledWith({ from: 2020, to: 2042 });
    expect(to.getAttribute('aria-valuenow')).toBe('2042');

    type(fromBox, 'abc'); // not a year: that end goes back to its bound
    expect(onChange).toHaveBeenLastCalledWith({ to: 2042 });
    expect(defined(fromBox, 'from box').value).toBe('2000');
  });

  it('reads a year, not NaN, from a track with no width', () => {
    width = 0;
    const { onChange, from, to } = setup({ from: 2010, to: 2090 });
    pointer(to, 'pointerdown', 0); // 0 / 0
    pointer(to, 'pointerup', 0);
    expect(to.getAttribute('aria-valuenow')).not.toBe('NaN');
    expect(from.getAttribute('aria-valuenow')).toBe('2010');
    expect(onChange.mock.calls.flat().some((r) => r && Object.values(r).some(Number.isNaN))).toBe(
      false,
    );
  });
});
