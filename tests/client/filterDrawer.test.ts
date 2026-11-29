import { afterEach, describe, expect, it, vi } from 'vitest';
import { createFilterDrawer } from '../../src/svelte/lib/filterDrawer.svelte';

/**
 * The narrow-viewport flag is right from the first render: it used to start
 * false and be corrected in an effect, so a phone mounted the desktop facet
 * panel and then swapped it for the drawer.
 */

function stubMatchMedia(matches: boolean): void {
  vi.stubGlobal(
    'matchMedia',
    vi.fn((query: string) => ({
      matches,
      media: query,
      addEventListener: () => {},
      removeEventListener: () => {},
    })),
  );
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('createFilterDrawer', () => {
  it('reads the viewport at creation, before any effect attaches', () => {
    stubMatchMedia(true);
    expect(createFilterDrawer().isNarrow).toBe(true);
    expect(window.matchMedia).toHaveBeenCalledWith('(max-width: 767px)');
    stubMatchMedia(false);
    expect(createFilterDrawer().isNarrow).toBe(false);
  });

  it('starts wide where there is no matchMedia', () => {
    vi.stubGlobal('matchMedia', undefined);
    expect(createFilterDrawer().isNarrow).toBe(false);
  });
});
