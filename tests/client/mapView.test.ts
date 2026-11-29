import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushSync, mount, tick, unmount } from 'svelte';
import type { IwacDoc } from '../../src/svelte/lib/types';
import MapView from '../../src/svelte/components/MapView.svelte';
import { mapViewProps } from './mapViewProps.svelte';
import { defined } from './defined';

/**
 * MapView against a fake MapLibre: the source is seeded by addSource, so the
 * first data pass does not send the same collection again; new docs replace
 * it and close a popup that listed the old ones; a failed cluster lookup is
 * caught rather than left as an unhandled rejection.
 */

type Handler = (e?: unknown) => void;

const fake = vi.hoisted(() => ({
  handlers: new Map<string, Handler>(),
  setData: [] as unknown[],
  popupsRemoved: 0,
  expansion: (): Promise<number> => Promise.resolve(5),
}));

vi.mock('../../src/svelte/lib/maplibreLoader', async (importOriginal) => {
  const real = await importOriginal<typeof import('../../src/svelte/lib/maplibreLoader')>();
  class Popup {
    setLngLat() {
      return this;
    }
    setHTML() {
      return this;
    }
    addTo() {
      return this;
    }
    remove() {
      fake.popupsRemoved++;
      return this;
    }
  }
  class FakeMap {
    on(event: string, layerOrHandler: unknown, handler?: Handler) {
      const key = handler ? `${event}:${String(layerOrHandler)}` : event;
      fake.handlers.set(key, (handler ?? layerOrHandler) as Handler);
    }
    addSource() {}
    getSource() {
      return {
        setData: (d: unknown) => fake.setData.push(d),
        getClusterExpansionZoom: () => fake.expansion(),
        getClusterLeaves: () => Promise.resolve([]),
      };
    }
    addLayer() {}
    addControl() {}
    fitBounds() {}
    easeTo() {}
    getZoom() {
      return 3;
    }
    getCanvas() {
      return document.createElement('canvas');
    }
    remove() {}
  }
  return {
    ...real,
    // It paints on a canvas, which jsdom lacks.
    normalizeColor: (_css: string, fallback: string) => fallback,
    loadMapLibre: () =>
      Promise.resolve({
        Map: FakeMap,
        Popup,
        NavigationControl: class {},
        FullscreenControl: class {},
      }),
  };
});

const place = (id: string, geo: [number, number]): IwacDoc => ({
  id,
  title: `Place ${id}`,
  entity_type_s: 'Lieux',
  geo,
});

let app: ReturnType<typeof mount> | null = null;

beforeEach(() => {
  fake.handlers.clear();
  fake.setData = [];
  fake.popupsRemoved = 0;
  fake.expansion = () => Promise.resolve(5);
});

afterEach(() => {
  if (app) void unmount(app);
  app = null;
  document.body.innerHTML = '';
  vi.restoreAllMocks();
});

async function mountLoaded(props: ReturnType<typeof mapViewProps>): Promise<void> {
  app = mount(MapView, { target: document.body, props });
  flushSync();
  await tick();
  await new Promise((r) => setTimeout(r, 0));
  defined(fake.handlers.get('load'), 'the load handler')();
  flushSync();
}

describe('MapView', () => {
  it('does not re-send the seeded collection, and sends new docs', async () => {
    const props = mapViewProps([place('1', [12, -1])]);
    await mountLoaded(props);
    expect(fake.setData).toHaveLength(0);
    props.docs = [place('2', [13, 2])];
    flushSync();
    expect(fake.setData).toHaveLength(1);
  });

  it('closes an open popup when the docs change', async () => {
    const props = mapViewProps([place('1', [12, -1])]);
    await mountLoaded(props);
    defined(
      fake.handlers.get('click:unclustered-point'),
      'the point click',
    )({
      features: [
        {
          geometry: { coordinates: [-1, 12] },
          properties: { id: '1', title: 'X', entityType: 'Lieux', frequency: 1, url: '' },
        },
      ],
    });
    expect(fake.popupsRemoved).toBe(0);
    props.docs = [];
    flushSync();
    expect(fake.popupsRemoved).toBe(1);
  });

  it('catches a failed cluster lookup', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    fake.expansion = () => Promise.reject(new Error('source replaced'));
    await mountLoaded(mapViewProps([place('1', [12, -1])]));
    defined(
      fake.handlers.get('click:clusters'),
      'the cluster click',
    )({
      features: [{ geometry: { coordinates: [-1, 12] }, properties: { cluster_id: 1 } }],
    });
    await new Promise((r) => setTimeout(r, 0));
    expect(warn).toHaveBeenCalledWith('[iwac-search] cluster lookup failed', expect.any(Error));
  });
});
