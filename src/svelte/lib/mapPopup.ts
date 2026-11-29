import { escapeHtml } from './sanitize';

/** The GeoJSON properties MapView puts on every marker. */
export interface MapPointProps {
  id: string | number;
  title: string;
  entityType: string;
  frequency: number;
  url: string;
}

export interface MapPopupLabels {
  /** "Lieux" → "Places": the raw value is a French data string. */
  typeLabel(entityType: string): string;
  /** "12 mentions". */
  mentions(n: number): string;
  /** "3 entries at this location" — heads a popup listing several. */
  here(n: number): string;
}

/**
 * Only an http(s) URL or a site-relative path becomes an href, as in
 * resultCard.ts and export.ts: escaping keeps a value from breaking out of
 * the attribute, not a `javascript:` scheme from running on click.
 */
function isSafeHref(url: string | null | undefined): url is string {
  return typeof url === 'string' && /^(https?:\/\/|\/(?!\/))/i.test(url.trim());
}

/**
 * Popup markup for the entities at one spot on the map.
 *
 * One entity reads as it always did: its linked title over its type and
 * mention count. Several are the case clustering cannot resolve — entities
 * sharing identical coordinates stay one cluster up to `clusterMaxZoom` and
 * one stacked dot past it, where a click reaches only the top marker — so
 * they are listed together, most-mentioned first. Duplicates are dropped:
 * MapLibre can report one feature once per tile it straddles. A title is a
 * record's own text, possibly Arabic: `dir="auto"` lays it out by its
 * script, as the result cards do.
 */
export function mapPopupHtml(points: readonly MapPointProps[], labels: MapPopupLabels): string {
  const seen = new Set<string>();
  const unique = points.filter((p) => {
    const key = String(p.id);
    if (seen.has(key)) return false;
    seen.add(key);
    return true;
  });
  const entry = (p: MapPointProps): string => {
    const title = isSafeHref(p.url)
      ? `<a href="${escapeHtml(p.url)}">${escapeHtml(p.title)}</a>`
      : escapeHtml(p.title);
    return (
      `<strong dir="auto">${title}</strong>` +
      `<span>${escapeHtml(labels.typeLabel(p.entityType))} · ${escapeHtml(labels.mentions(p.frequency))}</span>`
    );
  };
  const only = unique.length === 1 ? unique[0] : undefined;
  if (only) return `<div class="iwac-map__popup">${entry(only)}</div>`;
  const sorted = [...unique].sort((a, b) => b.frequency - a.frequency);
  return (
    `<div class="iwac-map__popup iwac-map__popup--list">` +
    `<p class="iwac-map__popup-head">${escapeHtml(labels.here(sorted.length))}</p>` +
    `<ul>${sorted.map((p) => `<li>${entry(p)}</li>`).join('')}</ul></div>`
  );
}
