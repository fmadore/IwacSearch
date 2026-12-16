/**
 * Record links — the one place the client builds a URL into the IWAC sites.
 *
 * The server passes the page's site links in the bootstrap (`site`, from
 * View\Helper\IwacSiteLinks, built by Omeka's router) and in the header data
 * island. Every record link is then
 *
 *   <site base>/item/<iwac identifier>   when identifier URLs resolve and the
 *                                        document's `identifier` is an IWAC key
 *   <site base>/item/<numeric id>        otherwise
 *
 * The site base is whatever the router prints: core's `/s/<slug>`, or the
 * bare `/<slug>` IWAC-SEO installs (fmadore/IWAC-SEO#8). Nothing here knows
 * either shape, so neither is hardcoded, and nothing reads the slug from
 * `location.pathname`. Off an IWAC site the server hands over the canonical
 * French site's base, the link the index has always written.
 *
 * The indexed `omeka_url` (src/Indexer/Mapper/SiteUrls.php) is a last resort
 * only, for a page that carries no site links (one cached before they
 * existed): a numeric French URL, which keeps working through IWAC-SEO's 301.
 */

/** The `site` key of a bootstrap / the header island. */
export interface SiteLinks {
  /** The IWAC site this page is on, or null off-site. */
  slug: string | null;
  /** That site's root path (or the French site's off-site), no trailing slash. */
  base: string;
  /** Its content search page (the global /search off-site). */
  search: string;
  /** Whether `<base>/item/<iwac identifier>` resolves (IWAC-SEO's switch). */
  identifier_urls: boolean;
}

/**
 * An IWAC record key: IwacInstance::IDENTIFIER_PATTERN, which the schema-drift
 * check keeps equal to this. Strict on purpose — index and reference records
 * carry Wikidata / ORCID identifiers on the same property, and a URL built
 * from one of those would 404.
 */
export const IWAC_IDENTIFIER_RE =
  /^iwac-(article|issue|video|document|image|reference|index)-[0-9]{7}$/;

let current: SiteLinks | null = null;

/** A well-formed `site` value, or null — the bootstrap is untrusted input. */
export function parseSiteLinks(raw: unknown): SiteLinks | null {
  if (raw === null || typeof raw !== 'object') return null;
  const r = raw as Record<string, unknown>;
  if (
    typeof r.base !== 'string' ||
    r.base === '' ||
    typeof r.search !== 'string' ||
    r.search === ''
  ) {
    return null;
  }
  return {
    slug: typeof r.slug === 'string' && r.slug !== '' ? r.slug : null,
    base: r.base.replace(/\/+$/, ''),
    search: r.search,
    identifier_urls: r.identifier_urls === true,
  };
}

/**
 * Record the page's site links (main.ts for every mount, header.ts for the
 * island). A malformed or absent value keeps what an earlier surface set.
 */
export function setSiteLinks(raw: unknown): void {
  const links = parseSiteLinks(raw);
  if (links !== null) current = links;
}

/** The page's site links, or null when none were passed. */
export function siteLinks(): SiteLinks | null {
  return current;
}

/** Test seam: forget the page's site links. */
export function resetSiteLinks(): void {
  current = null;
}

/** What a record link is built from. */
export interface RecordRef {
  id: string | number;
  identifier?: string;
  omeka_url?: string;
}

/**
 * The record's page on the reader's site, root-relative (or the stored
 * absolute `omeka_url` when the page carries no site links). '' only when
 * there is neither, which no indexed document is.
 */
export function recordPath(doc: RecordRef, links: SiteLinks | null = current): string {
  if (links === null) {
    return (doc.omeka_url ?? '').trim();
  }
  const identifier = (doc.identifier ?? '').trim();
  const key =
    links.identifier_urls && IWAC_IDENTIFIER_RE.test(identifier) ? identifier : String(doc.id);
  return `${links.base}/item/${encodeURIComponent(key)}`;
}

/**
 * The same link, absolute — what an export cites. Resolved against the
 * page's origin; '' stays ''.
 */
export function recordUrl(doc: RecordRef, links: SiteLinks | null = current): string {
  const path = recordPath(doc, links);
  if (path === '' || typeof window === 'undefined') return path;
  try {
    return new URL(path, window.location.origin).href;
  } catch {
    return path;
  }
}

/**
 * The content search filtered on one facet value, on the reader's site: the
 * page the server named (`/recherche` on the French site, `/search` on the
 * English one, the global `/search` off-site). Bare `f.<field>` params, the
 * standalone surface's own encoding (urlState.ts). Without site links, the
 * global search page.
 */
export function documentsSearchUrl(
  field: string,
  value: string,
  links: SiteLinks | null = current,
): string {
  const base = links?.search ?? '/search';
  return `${base}?${new URLSearchParams({ [`f.${field}`]: value }).toString()}`;
}
