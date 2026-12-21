<script lang="ts">
  /**
   * Map view for the entity index — plots every geo-tagged place (and any
   * other entity carrying curated coordinates) matching the current query +
   * filters. Purely presentational: App fetches the docs (fetchForMap) and
   * hands them down; this component owns only the MapLibre lifecycle.
   *
   * Conventions follow IwacVisualizations (the analytics module already on
   * the site): exact-pinned MapLibre from jsDelivr (shared browser cache),
   * CARTO positron basemap, cooperative gestures, compact attribution.
   * Markers cluster via the GeoJSON source's built-in clustering — click a
   * cluster to zoom in, click a point for a popup linking to the entity.
   * Entities sharing coordinates never split apart, so a cluster or dot that
   * stands for several of them opens one popup listing them all.
   */
  import type { IwacDoc } from '../lib/types';
  import { mapPopupHtml, type MapPointProps } from '../lib/mapPopup';
  import { MAP_MAX_HITS } from '../lib/typesense';
  import {
    basemapStyleUrl,
    loadMapLibre,
    normalizeColor,
    readTheme,
    watchTheme,
    type MapLibreGlobal,
    type MapLibreMapLike,
    type MapLibrePopupLike,
  } from '../lib/maplibreLoader';
  import { entityTypeLabel } from '../lib/i18n';
  import { useI18n } from '../lib/i18nContext';
  import { recordPath } from '../lib/siteUrl';

  interface Props {
    docs: IwacDoc[];
    loading: boolean;
    /** The places could not be fetched — said as such, not as "no places". */
    failed?: boolean;
    onRetry?: () => void;
  }

  const { docs, loading, failed = false, onRetry }: Props = $props();
  const { locale, t, tp, formatNumber } = useI18n();

  let container: HTMLDivElement | null = $state(null);
  let map: MapLibreMapLike | null = null;
  let lib: MapLibreGlobal | null = null;
  let styleReady = $state(false);
  let loadFailed = $state(false);
  /** The open popup, closed when another opens or the docs it lists change. */
  let popup: MapLibrePopupLike | null = null;
  /** The collection the source holds: addSource seeds it, so the first data pass need not re-send it. */
  let sourceData: unknown = null;

  const SOURCE_ID = 'iwac-entities';
  /** Above this zoom nothing clusters; a cluster that only splits past it is a stack. */
  const CLUSTER_MAX_ZOOM = 11;

  type PointFeature = {
    geometry: { coordinates: [number, number] };
    properties: MapPointProps;
  };

  /** One popup for every entity at a spot (mapPopup.ts decides the markup). */
  function openPopup(at: [number, number], points: MapPointProps[]): void {
    if (!lib || !map || points.length === 0) return;
    popup?.remove();
    popup = new lib.Popup({ maxWidth: '320px', closeButton: true })
      .setLngLat(at)
      .setHTML(
        mapPopupHtml(points, {
          typeLabel: (type) => entityTypeLabel(type, locale),
          mentions: (n) => tp('mention', n),
          here: (n) => tp('map_here', n),
        }),
      )
      .addTo(map);
  }

  /**
   * The page's theme, watched rather than sampled.
   *
   * MapLibre can't read `var()`, so its basemap and every marker colour are
   * resolved imperatively at mount — which used to mean the map kept whatever
   * palette the page was in the first time the Map view opened, and rendered a
   * white-paper basemap under the dark theme forever after. Re-keying the
   * mount effect on this rebuilds the map on a theme flip. The viewport is not
   * preserved, but the data effect re-fits the bounds and a theme change is a
   * deliberate, rare act; setStyle() would keep the camera at the cost of
   * re-installing every source and layer on `styledata`.
   */
  let theme = $state(readTheme());
  $effect(() => watchTheme((next) => (theme = next)));

  // West Africa initial framing — same viewport IwacVisualizations uses for
  // its spatial-exploration panel ([lng, lat] — MapLibre order).
  const DEFAULT_CENTER: [number, number] = [2, 10];
  const DEFAULT_ZOOM = 3.2;

  /** Docs with a parseable geopoint → GeoJSON (swapping [lat, lng] → [lng, lat]). */
  const featureCollection = $derived.by(() => ({
    type: 'FeatureCollection' as const,
    features: docs
      .filter((d) => Array.isArray(d.geo) && d.geo.length === 2)
      .map((d) => ({
        type: 'Feature' as const,
        properties: {
          id: d.id,
          title: d.title,
          entityType: d.entity_type_s ?? '',
          frequency: d.frequency ?? 0,
          // On the reader's site, like every other link out of a result (siteUrl.ts).
          url: recordPath(d),
        },
        geometry: {
          type: 'Point' as const,
          coordinates: [d.geo![1], d.geo![0]] as [number, number],
        },
      })),
  }));

  const isEmpty = $derived(!loading && featureCollection.features.length === 0);
  const isCapped = $derived(docs.length >= MAP_MAX_HITS);

  // Mount the map once the container exists; tear it down with the view.
  $effect(() => {
    const el = container;
    if (!el) return;
    // Tracked so a theme flip tears this map down and builds the other one.
    const mode = theme;
    let cancelled = false;

    // Read once per (re)mount, from the live cascade — the hex literals are the
    // degraded-mode fallbacks for a page without the theme, never the values a
    // themed page paints with. `--surface` is the page ground, so the marker
    // stroke and the cluster numeral track the basemap: near-white on positron,
    // near-black on dark-matter. It is also the one choice that keeps the
    // numeral legible on the marker fill in both themes: the dark theme
    // lightens --primary, so a fixed white numeral loses contrast there while
    // --surface moves the other way with it.
    const css = getComputedStyle(el);
    const readColor = (name: string, fallback: string): string =>
      normalizeColor(css.getPropertyValue(name).trim() || fallback, fallback);
    const primary = readColor('--primary', '#18298d');
    const ground = readColor('--surface', '#fdfcfb');

    loadMapLibre()
      .then((maplibre) => {
        if (cancelled || !el.isConnected) return;
        lib = maplibre;
        map = new maplibre.Map({
          container: el,
          style: basemapStyleUrl(mode),
          center: DEFAULT_CENTER,
          zoom: DEFAULT_ZOOM,
          // Scroll shouldn't hijack the page — require ctrl/cmd (or two
          // fingers), with MapLibre's hint overlay.
          cooperativeGestures: true,
          attributionControl: { compact: true },
          // MapLibre ships English labels only (the hint, the controls'
          // names, the popup's close button); it merges this over them.
          locale: {
            'Map.Title': t('map_ui_title'),
            'Popup.Close': t('map_ui_close_popup'),
            'NavigationControl.ZoomIn': t('map_ui_zoom_in'),
            'NavigationControl.ZoomOut': t('map_ui_zoom_out'),
            'NavigationControl.ResetBearing': t('map_ui_reset_bearing'),
            'FullscreenControl.Enter': t('map_ui_fullscreen_enter'),
            'FullscreenControl.Exit': t('map_ui_fullscreen_exit'),
            'AttributionControl.ToggleAttribution': t('map_ui_toggle_attribution'),
            'CooperativeGesturesHandler.WindowsHelpText': t('map_ui_gesture_windows'),
            'CooperativeGesturesHandler.MacHelpText': t('map_ui_gesture_mac'),
            'CooperativeGesturesHandler.MobileHelpText': t('map_ui_gesture_mobile'),
          },
        });
        map.addControl(new maplibre.NavigationControl({ visualizePitch: false }), 'top-right');
        map.addControl(new maplibre.FullscreenControl(), 'top-right');

        map.on('load', () => {
          if (cancelled || !map) return;
          sourceData = featureCollection;
          map.addSource(SOURCE_ID, {
            type: 'geojson',
            data: sourceData,
            cluster: true,
            clusterMaxZoom: CLUSTER_MAX_ZOOM,
            clusterRadius: 42,
          });
          map.addLayer({
            id: 'clusters',
            type: 'circle',
            source: SOURCE_ID,
            filter: ['has', 'point_count'],
            paint: {
              'circle-color': primary,
              'circle-opacity': 0.85,
              'circle-radius': ['step', ['get', 'point_count'], 14, 25, 20, 100, 26],
              'circle-stroke-width': 2,
              'circle-stroke-color': ground,
            },
          });
          map.addLayer({
            id: 'cluster-count',
            type: 'symbol',
            source: SOURCE_ID,
            filter: ['has', 'point_count'],
            layout: {
              'text-field': ['get', 'point_count_abbreviated'],
              'text-size': 12,
              'text-font': ['Montserrat Medium', 'Open Sans Regular', 'Noto Sans Regular'],
            },
            paint: { 'text-color': ground },
          });
          map.addLayer({
            id: 'unclustered-point',
            type: 'circle',
            source: SOURCE_ID,
            filter: ['!', ['has', 'point_count']],
            paint: {
              // Radius scales gently with how often the place is mentioned.
              'circle-radius': [
                'interpolate',
                ['linear'],
                ['get', 'frequency'],
                0,
                5,
                50,
                8,
                500,
                12,
              ],
              'circle-color': primary,
              'circle-opacity': 0.8,
              'circle-stroke-width': 1.5,
              'circle-stroke-color': ground,
            },
          });

          // Cluster click → zoom one expansion step in. The geometry is read
          // before the await: MapLibre deletes `features` from the event once
          // the handler returns, so reading it in `.then()` threw and the
          // click did nothing (3.25.0 and earlier).
          //
          // No reduced-motion branch here or in fitBounds below: MapLibre
          // itself sets the duration to 0 under prefers-reduced-motion for any
          // camera move not marked `essential`, and none of ours is.
          map.on('click', 'clusters', (e: unknown) => {
            const evt = e as {
              features?: Array<{
                geometry: { coordinates: [number, number] };
                properties: { cluster_id: number };
              }>;
            };
            const feature = evt.features?.[0];
            const src = map?.getSource(SOURCE_ID) as {
              getClusterExpansionZoom(id: number): Promise<number>;
              getClusterLeaves(id: number, limit: number, offset: number): Promise<PointFeature[]>;
            } | null;
            if (!feature || !src) return;
            const center = feature.geometry.coordinates;
            const clusterId = feature.properties.cluster_id;
            void src
              .getClusterExpansionZoom(clusterId)
              .then(async (zoom) => {
                if (zoom <= CLUSTER_MAX_ZOOM) {
                  map?.easeTo({ center, zoom });
                  return;
                }
                // Past clusterMaxZoom the cluster would only become a stack of
                // dots at one spot: its members share coordinates. List them.
                const leaves = await src.getClusterLeaves(clusterId, MAP_MAX_HITS, 0);
                map?.easeTo({ center, zoom: Math.max(map.getZoom(), CLUSTER_MAX_ZOOM) });
                openPopup(
                  center,
                  leaves.map((l) => l.properties),
                );
              })
              .catch((err: unknown) => {
                // A source replaced mid-lookup rejects: the click just does nothing.
                console.warn('[iwac-search] cluster lookup failed', err);
              });
          });

          // Point click → popup with the entity link. `features` holds every
          // marker under the pointer, so stacked dots are listed together.
          map.on('click', 'unclustered-point', (e: unknown) => {
            const evt = e as { features?: PointFeature[] };
            const f = evt.features?.[0];
            if (!f) return;
            openPopup(
              f.geometry.coordinates,
              (evt.features ?? []).map((p) => p.properties),
            );
          });

          // Pointer affordance on interactive layers.
          for (const layer of ['clusters', 'unclustered-point']) {
            map.on('mouseenter', layer, () => {
              if (map) map.getCanvas().style.cursor = 'pointer';
            });
            map.on('mouseleave', layer, () => {
              if (map) map.getCanvas().style.cursor = '';
            });
          }

          styleReady = true;
        });
      })
      .catch((e: unknown) => {
        // Operator detail, in English: the console, not the page.
        console.warn('[iwac-search] map library failed to load', e);
        if (!cancelled) loadFailed = true;
      });

    return () => {
      cancelled = true;
      styleReady = false;
      map?.remove();
      map = null;
      popup = null;
    };
  });

  // Push fresh data into the source whenever the docs change, and frame the
  // markers (padding keeps edge markers visible; maxZoom stops a one-marker
  // set from zooming to street level).
  $effect(() => {
    const fc = featureCollection;
    if (!map || !styleReady) return;
    const src = map.getSource(SOURCE_ID) as { setData(data: unknown): void } | null;
    if (!src) return;
    if (fc !== sourceData) {
      sourceData = fc;
      src.setData(fc);
      // Its entities may be gone from the new set.
      popup?.remove();
      popup = null;
    }
    if (fc.features.length > 0) {
      let minLng = Infinity;
      let minLat = Infinity;
      let maxLng = -Infinity;
      let maxLat = -Infinity;
      for (const f of fc.features) {
        const [lng, lat] = f.geometry.coordinates;
        minLng = Math.min(minLng, lng);
        minLat = Math.min(minLat, lat);
        maxLng = Math.max(maxLng, lng);
        maxLat = Math.max(maxLat, lat);
      }
      map.fitBounds(
        [
          [minLng, minLat],
          [maxLng, maxLat],
        ],
        { padding: 48, maxZoom: 8, duration: 600 },
      );
    }
  });
</script>

<div class="iwac-map" role="region" aria-label={t('map_label')}>
  {#if loadFailed}
    <p class="iwac-map__status" role="alert">{t('map_error')}</p>
  {:else}
    <div class="iwac-map__canvas" bind:this={container}></div>
    <!-- Mounted with the map, so its text changing is announced: a region
         inserted together with its text often is not. -->
    <p class="iwac-sr-only" aria-live="polite">
      {loading || !styleReady ? t('map_loading') : ''}
    </p>
    {#if loading || !styleReady}
      <p class="iwac-map__status" aria-hidden="true">{t('map_loading')}</p>
    {:else if failed}
      <p class="iwac-map__status" role="alert">
        {t('map_fetch_failed')}
        {#if onRetry}
          <button type="button" onclick={onRetry}>{t('retry_search')}</button>
        {/if}
      </p>
    {:else if isEmpty}
      <p class="iwac-map__status">{t('map_empty')}</p>
    {:else if isCapped}
      <p class="iwac-map__status iwac-map__status--note">
        {t('map_capped', { n: formatNumber(MAP_MAX_HITS) })}
      </p>
    {/if}
  {/if}
</div>

<style>
  .iwac-map {
    display: flex;
    flex-direction: column;
    gap: var(--space-2, 0.5rem);
  }
  .iwac-map__canvas {
    width: 100%;
    height: min(70vh, 34rem);
    border: 1px solid var(--border, #ced1d6);
    border-radius: var(--radius-md, 0);
    overflow: hidden;
    background: var(--surface-sunken, #f4f1ef);
  }
  .iwac-map__status {
    margin: 0;
    color: var(--muted, #66696e);
    font-size: var(--text-sm, 0.9375rem);
  }
  .iwac-map__status--note {
    font-style: italic;
  }
  /* MapLibre paints its popup white whatever the page's theme, and the dark
     theme's lightened primary/muted inks measure under 3:1 on white. The
     popup takes the page's own surface and ink instead, tip included. */
  .iwac-map :global(.maplibregl-popup-content) {
    /* The end padding is the close button's lane, so a long title wraps
       before it instead of running underneath. */
    padding-block: var(--space-3, 0.75rem);
    padding-inline: var(--space-3, 0.75rem) var(--space-8, 2rem);
    background: var(--surface, #fdfcfb);
    color: var(--ink, #13161c);
  }
  /* The tip is a border triangle: only the side facing the content is
     coloured, and which side that is depends on the anchor. */
  .iwac-map :global([class*='maplibregl-popup-anchor-top'] .maplibregl-popup-tip) {
    border-bottom-color: var(--surface, #fdfcfb);
  }
  .iwac-map :global([class*='maplibregl-popup-anchor-bottom'] .maplibregl-popup-tip) {
    border-top-color: var(--surface, #fdfcfb);
  }
  .iwac-map :global(.maplibregl-popup-anchor-left .maplibregl-popup-tip) {
    border-right-color: var(--surface, #fdfcfb);
  }
  .iwac-map :global(.maplibregl-popup-anchor-right .maplibregl-popup-tip) {
    border-left-color: var(--surface, #fdfcfb);
  }
  /* The theme's base <button> (padding 8px 24px, a hairline border) turned
     MapLibre's bare "×" into a 57×40 box over the title's end. A square
     glyph button in the content's top-end corner instead, above the 24px
     target floor. */
  .iwac-map :global(.maplibregl-popup-close-button) {
    inset-block-start: var(--space-1, 0.25rem);
    inset-inline-end: var(--space-1, 0.25rem);
    display: grid;
    place-items: center;
    width: var(--size-control-xs, 1.75rem);
    height: var(--size-control-xs, 1.75rem);
    min-height: 0;
    margin: 0;
    padding: 0;
    border: 0;
    border-radius: 0;
    background: none;
    box-shadow: none;
    color: var(--muted, #66696e);
    font-size: var(--text-lg, 1.1875rem);
    line-height: 1;
    transform: none;
  }
  .iwac-map :global(.maplibregl-popup-close-button:hover) {
    background: var(--surface-sunken, #f4f1ef);
    color: var(--ink, #13161c);
    transform: none;
    box-shadow: none;
  }
  .iwac-map :global(.maplibregl-popup-close-button:focus-visible) {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: -2px;
  }
  /* Popup body (rendered by MapLibre outside Svelte's scope). */
  .iwac-map :global(.iwac-map__popup) {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    font-size: var(--text-sm, 0.9375rem);
  }
  .iwac-map :global(.iwac-map__popup a) {
    color: var(--primary-hover, #132278);
  }
  .iwac-map :global(.iwac-map__popup span) {
    color: var(--muted, #66696e);
  }
  /* Several entities at one spot: a short scrolling ledger, one per row. */
  .iwac-map :global(.iwac-map__popup-head) {
    margin: 0;
    color: var(--muted, #66696e);
  }
  .iwac-map :global(.iwac-map__popup--list ul) {
    display: flex;
    flex-direction: column;
    gap: var(--space-2, 0.5rem);
    max-height: 16rem;
    margin: 0;
    padding: 0;
    overflow-y: auto;
    list-style: none;
  }
  .iwac-map :global(.iwac-map__popup--list li) {
    display: flex;
    flex-direction: column;
    gap: 0.125rem;
    padding-block-start: var(--space-2, 0.5rem);
    border-block-start: 1px solid var(--border, #ced1d6);
  }
</style>
