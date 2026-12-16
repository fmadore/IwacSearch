import { afterEach, describe, expect, it } from 'vitest';
import {
  IWAC_IDENTIFIER_RE,
  documentsSearchUrl,
  parseSiteLinks,
  recordPath,
  recordUrl,
  resetSiteLinks,
  setSiteLinks,
  siteLinks,
  type SiteLinks,
} from '../../src/svelte/lib/siteUrl';

/**
 * Every record link is built from the site links the server passes
 * (View\Helper\IwacSiteLinks, from Omeka's router), never from the shape of
 * the URL. IWAC-SEO (fmadore/IWAC-SEO#8) may drop the `/s/` prefix and
 * serve identifier URLs, each behind its own switch, or be absent — so the
 * client must print the right link in every combination, and fall back to
 * the stored `omeka_url` only on a page that carries no site links at all.
 */

const STORED = 'https://islam.zmo.de/s/afrique_ouest/item/110631';

const docs = {
  iwac: { id: '110631', identifier: 'iwac-article-0000123', omeka_url: STORED },
  // A reference indexed before the reader picked the IWAC key: its Wikidata
  // label. An identifier URL built from it would 404.
  nonIwac: { id: '110631', identifier: 'Q141697087', omeka_url: STORED },
  none: { id: '110631', omeka_url: STORED },
} as const;

const prefixes = {
  bare: '/westafrica',
  's/': '/s/westafrica',
} as const;

function links(base: string, identifierUrls: boolean): SiteLinks {
  return { slug: 'westafrica', base, search: `${base}/search`, identifier_urls: identifierUrls };
}

afterEach(() => {
  resetSiteLinks();
});

describe('recordPath — {prefix} × {identifier URLs} × {identifier}', () => {
  for (const [prefix, base] of Object.entries(prefixes)) {
    describe(`${prefix} prefix`, () => {
      it('identifier URLs on: an IWAC key becomes the path', () => {
        expect(recordPath(docs.iwac, links(base, true))).toBe(`${base}/item/iwac-article-0000123`);
      });

      it('identifier URLs on: any other identifier keeps the numeric id', () => {
        expect(recordPath(docs.nonIwac, links(base, true))).toBe(`${base}/item/110631`);
      });

      it('identifier URLs on: no identifier keeps the numeric id', () => {
        expect(recordPath(docs.none, links(base, true))).toBe(`${base}/item/110631`);
      });

      it('identifier URLs off: always the numeric id', () => {
        expect(recordPath(docs.iwac, links(base, false))).toBe(`${base}/item/110631`);
        expect(recordPath(docs.nonIwac, links(base, false))).toBe(`${base}/item/110631`);
        expect(recordPath(docs.none, links(base, false))).toBe(`${base}/item/110631`);
      });
    });
  }

  it('never reads the stored URL while site links are present', () => {
    expect(recordPath({ id: 7, omeka_url: STORED }, links('/afrique_ouest', false))).toBe(
      '/afrique_ouest/item/7',
    );
    expect(recordPath({ id: 7 }, links('/afrique_ouest', false))).toBe('/afrique_ouest/item/7');
  });

  it('falls back to the stored omeka_url only without site links', () => {
    expect(recordPath(docs.iwac, null)).toBe(STORED);
    expect(recordPath(docs.none, null)).toBe(STORED);
    expect(recordPath({ id: 7 }, null)).toBe('');
  });

  it('defaults to the links the page recorded', () => {
    expect(recordPath(docs.iwac)).toBe(STORED);
    setSiteLinks(links('/westafrica', true));
    expect(recordPath(docs.iwac)).toBe('/westafrica/item/iwac-article-0000123');
  });
});

describe('IWAC_IDENTIFIER_RE', () => {
  it('accepts exactly the seven record kinds with a seven-digit number', () => {
    for (const kind of ['article', 'issue', 'video', 'document', 'image', 'reference', 'index']) {
      expect(IWAC_IDENTIFIER_RE.test(`iwac-${kind}-0001234`)).toBe(true);
    }
  });

  it('refuses near misses', () => {
    for (const id of [
      'iwac-0001234',
      'iwac-article-123',
      'iwac-article-00001234',
      'IWAC-article-0001234',
      'iwac-person-0001234',
      ' iwac-article-0001234',
      'iwac-article-0001234/x',
      'Q141697087',
      '0000-0002-4340-465X',
    ]) {
      expect(IWAC_IDENTIFIER_RE.test(id), id).toBe(false);
    }
  });
});

describe('recordUrl — what an export cites', () => {
  it('is absolute, on the page origin', () => {
    const url = recordUrl(docs.iwac, links('/westafrica', true));
    expect(url).toBe(`${window.location.origin}/westafrica/item/iwac-article-0000123`);
  });

  it('keeps the stored absolute URL without site links', () => {
    expect(recordUrl(docs.iwac, null)).toBe(STORED);
    expect(recordUrl({ id: 1 }, null)).toBe('');
  });
});

describe('documentsSearchUrl', () => {
  it('lands on the search page the server named, filtered on the value', () => {
    expect(
      documentsSearchUrl('persons_ss', 'Cheikh Ibrahim Niass', {
        ...links('/afrique_ouest', false),
        search: '/afrique_ouest/recherche',
      }),
    ).toBe('/afrique_ouest/recherche?f.persons_ss=Cheikh+Ibrahim+Niass');
    expect(documentsSearchUrl('places_ss', 'Bobo-Dioulasso', links('/s/westafrica', false))).toBe(
      '/s/westafrica/search?f.places_ss=Bobo-Dioulasso',
    );
  });

  it('uses the global route without site links, and encodes what a URL cannot carry', () => {
    expect(documentsSearchUrl('topics_ss', 'Laïcité & État', null)).toBe(
      '/search?f.topics_ss=La%C3%AFcit%C3%A9+%26+%C3%89tat',
    );
  });
});

describe('parseSiteLinks / setSiteLinks', () => {
  it('accepts the server shape and trims a trailing slash off the base', () => {
    expect(
      parseSiteLinks({
        slug: 'westafrica',
        base: '/westafrica/',
        search: '/westafrica/search',
        identifier_urls: true,
      }),
    ).toEqual({
      slug: 'westafrica',
      base: '/westafrica',
      search: '/westafrica/search',
      identifier_urls: true,
    });
  });

  it('reads identifier_urls as true only when it is exactly true', () => {
    expect(parseSiteLinks({ base: '/a', search: '/a/search', identifier_urls: 'yes' })).toEqual({
      slug: null,
      base: '/a',
      search: '/a/search',
      identifier_urls: false,
    });
  });

  it('refuses a value without a base or a search page', () => {
    expect(parseSiteLinks(undefined)).toBeNull();
    expect(parseSiteLinks(null)).toBeNull();
    expect(parseSiteLinks('x')).toBeNull();
    expect(parseSiteLinks({ base: '', search: '/s' })).toBeNull();
    expect(parseSiteLinks({ base: '/a' })).toBeNull();
  });

  it('keeps earlier links when a later surface carries none', () => {
    setSiteLinks(links('/westafrica', true));
    setSiteLinks(undefined);
    expect(siteLinks()?.base).toBe('/westafrica');
  });
});
