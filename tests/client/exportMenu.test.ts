import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushSync, mount, tick, unmount } from 'svelte';
import type { IwacDoc } from '../../src/svelte/lib/types';
import ExportMenuHarness from './ExportMenuHarness.svelte';
import { exportMenuProps } from './exportMenuProps.svelte';
import { defined } from './defined';

/**
 * The export menu while an export is out: the file names the search it holds,
 * whatever has been typed since, and focus is never left on the page's body.
 */

const serialize = vi.fn((..._args: unknown[]) => 'file');
vi.mock('../../src/svelte/lib/export', async (original) => ({
  ...(await original<object>()),
  serialize: (...args: unknown[]) => serialize(...args),
  download: () => {},
}));

let app: ReturnType<typeof mount> | null = null;
afterEach(() => {
  if (app) void unmount(app);
  app = null;
  document.body.innerHTML = '';
  serialize.mockClear();
  vi.restoreAllMocks();
});

type Answer = { docs: IwacDoc[]; found: number };

/** Open the menu and pick JSON; the export then waits on `settle`. */
function startExport() {
  let settle!: { resolve: (a: Answer) => void; reject: (e: unknown) => void };
  const props = exportMenuProps(
    () => new Promise((resolve, reject) => (settle = { resolve, reject })),
  );
  app = mount(ExportMenuHarness, { target: document.body, props });
  flushSync();
  const trigger = defined(document.querySelector('button'), 'the trigger');
  trigger.click();
  flushSync();
  const json = [...document.querySelectorAll('button')].find((b) => /json/i.test(b.textContent));
  defined(json, 'the JSON row').focus();
  defined(json, 'the JSON row').click();
  flushSync();
  return { props, trigger, settle };
}

const settled = async (): Promise<void> => {
  for (let i = 0; i < 5; i++) await Promise.resolve();
  await tick();
};

describe('ExportMenu', () => {
  it('names the query the export was started for', async () => {
    const { props, settle } = startExport();
    props.query = 'tabaski';
    flushSync();
    settle.resolve({ docs: [], found: 7 });
    await settled();
    expect(serialize).toHaveBeenCalledExactlyOnceWith(
      'json',
      [],
      { query: 'hadj', found: 7 },
      'en',
    );
  });

  it('gives focus back to its trigger when the export fails', async () => {
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    const { trigger, settle } = startExport();
    // A browser drops focus from the button that was disabled; jsdom keeps it.
    (document.activeElement as HTMLElement).blur();
    settle.reject(new Error('HTTP 503'));
    await settled();
    expect(document.activeElement).toBe(trigger);
  });
});
