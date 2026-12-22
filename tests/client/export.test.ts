import { afterEach, describe, expect, it } from 'vitest';
import { EXPORT_FORMATS, serialize } from '../../src/svelte/lib/export';
import { resetSiteLinks, setSiteLinks } from '../../src/svelte/lib/siteUrl';
import type { IwacDoc } from '../../src/svelte/lib/types';

const reference: IwacDoc = {
  id: '42',
  identifier: 'iwac-42',
  title: 'Islam & société',
  type_s: 'reference',
  reference_type_ss: ['Article de revue'],
  creator_ss: ['Aminata Diallo'],
  publisher_s: 'Cahiers africains',
  volume_s: '12',
  issue_s: '2',
  pages_s: '185–209',
  pub_year: 2024,
  subjects_ss: ['Islam', 'Société'],
  abstract: 'Résumé de référence',
  doi: '10.1234/example',
  omeka_url: 'https://islam.zmo.de/s/afrique_ouest/item/42',
};

const publication: IwacDoc = {
  id: '84',
  title: 'Al Mawadda no 48–49',
  type_s: 'publication',
  newspaper_ss: ['Al Mawadda'],
  date: Date.UTC(2020, 5, 1) / 1000,
  abstract: 'Sommaire de la publication',
  omeka_url: 'https://islam.zmo.de/s/afrique_ouest/item/84',
};

/**
 * A YouTube video (class 38, resource template 23). Its provenance lives in
 * `channel_ss` rather than `newspaper_ss`, and its canonical watch URL is
 * separate from the IWAC record — an export that dropped either would strip
 * the row of everything that identifies it.
 */
const video: IwacDoc = {
  id: '110631',
  title: 'Les leaders musulmans de la province du Bazèga',
  type_s: 'audiovisual',
  channel_ss: ["Cercle d'études, de Recherches et de Formation Islamiques"],
  media_kind_s: 'video',
  media_platform_s: 'youtube',
  duration_seconds: 332,
  country_ss: ['Burkina Faso'],
  date: Date.UTC(2026, 7, 11) / 1000,
  pub_year: 2026,
  abstract: 'Reportage de CERFI TV',
  omeka_url: 'https://islam.zmo.de/s/afrique_ouest/item/110631',
  source_url: 'https://www.youtube.com/watch?v=vtrJSbeZNsg',
};

const meta = { query: 'éducation', found: 27 };

describe('result export serializers', () => {
  it('advertises every format requested by issue #15', () => {
    expect(EXPORT_FORMATS.map((format) => format.format)).toEqual(['txt', 'json', 'ris', 'bibtex']);
  });

  it('writes a readable text export with query and cap metadata', () => {
    const text = serialize('txt', [reference, publication], meta, 'en');

    expect(text).toContain('Search: éducation');
    expect(text).toContain('Exported results: 2 / 27');
    expect(text).toContain('Aminata Diallo (2024). Islam & société');
    expect(text).toContain('[Islamic publication]');
  });

  it('keeps structured documents and provenance in JSON', () => {
    const data = JSON.parse(serialize('json', [reference], meta, 'fr'));

    expect(data).toMatchObject({
      source: 'Islam West Africa Collection (https://islam.zmo.de/)',
      query: 'éducation',
      total_found: 27,
      exported: 1,
      results: [reference],
    });
    expect(data.exported_at).toMatch(/^\d{4}-\d{2}-\d{2}T/);
  });

  it('produces importable RIS fields for reference managers', () => {
    const ris = serialize('ris', [reference], meta, 'fr');

    expect(ris).toContain('TY  - JOUR');
    expect(ris).toContain('AU  - Aminata Diallo');
    expect(ris).toContain('T2  - Cahiers africains');
    expect(ris).toContain('SP  - 185');
    expect(ris).toContain('EP  - 209');
    expect(ris).toContain('ER  - ');
    // A human abstract carries no AI note.
    expect(ris).not.toContain('N1  - ');
  });

  /**
   * #132: an epoch before 1970 is negative and 1970-01-01 is 0. Both are
   * dates (an undated record has no `date` field), so both keep their DA.
   */
  it('writes the RIS DA for 1965-05-12 and 1970-01-01', () => {
    const early: IwacDoc = { ...publication, date: Date.UTC(1965, 4, 12) / 1000 };
    const epochDay: IwacDoc = { ...publication, date: 0 };
    const ris = serialize('ris', [early, epochDay], meta, 'fr');
    expect(ris).toContain('DA  - 1965/05/12');
    expect(ris).toContain('PY  - 1965');
    expect(ris).toContain('DA  - 1970/01/01');
    expect(ris).toContain('PY  - 1970');
    const undated: IwacDoc = { ...publication, date: undefined };
    expect(serialize('ris', [undated], meta, 'fr')).not.toContain('DA  - ');
  });

  /**
   * `1994-03` is indexed as 1 March and `1994` as 1 January: the precision is
   * what keeps either from being cited as a day nobody catalogued.
   */
  it('writes only the catalogued parts of the date into RIS DA', () => {
    const firstOfMarch = Date.UTC(1994, 2, 1) / 1000;
    const month: IwacDoc = { ...publication, date: firstOfMarch, date_precision_s: 'month' };
    const day: IwacDoc = { ...publication, date: firstOfMarch, date_precision_s: 'day' };
    const yearOnly: IwacDoc = {
      ...publication,
      date: Date.UTC(1994, 0, 1) / 1000,
      date_precision_s: 'year',
    };

    const monthRis = serialize('ris', [month], meta, 'fr');
    expect(monthRis).toContain('DA  - 1994/03//');
    expect(monthRis).not.toContain('1994/03/01');
    expect(serialize('ris', [day], meta, 'fr')).toContain('DA  - 1994/03/01');
    const yearRis = serialize('ris', [yearOnly], meta, 'fr');
    expect(yearRis).toContain('PY  - 1994');
    expect(yearRis).not.toContain('DA  - ');
  });

  /** The card marks an AI body with the EU label; the export must not launder it. */
  it('notes an AI-written abstract next to it in RIS', () => {
    const summarised: IwacDoc = { ...publication, abstract_ai: true };
    const fr = serialize('ris', [summarised], meta, 'fr');
    expect(fr).toContain('AB  - Sommaire de la publication');
    expect(fr).toContain('N1  - Résumé généré par IA');
    expect(serialize('ris', [summarised], meta, 'en')).toContain(
      'N1  - Abstract generated by an AI model',
    );
  });

  it('produces BibTeX with stable keys and escaped special characters', () => {
    const bibtex = serialize('bibtex', [reference, publication], meta, 'fr');

    expect(bibtex).toContain('@article{iwac42,');
    expect(bibtex).toContain('title = {Islam \\& société}');
    expect(bibtex).toContain('pages = {185--209}');
    expect(bibtex).toContain('@article{iwac84,');
    expect(bibtex).toContain('journal = {Al Mawadda}');
  });

  /** A backslash or brace in a title must not open a command or a group. */
  it('drops backslashes and braces from BibTeX values', () => {
    const marked: IwacDoc = { ...reference, title: 'A \\textbf{bold} 50% _note_' };
    expect(serialize('bibtex', [marked], meta, 'fr')).toContain(
      'title = {A textbf bold 50\\% \\_note\\_}',
    );
  });

  describe('audiovisual rows', () => {
    it('carries the channel, the running time and the watch URL in text', () => {
      const text = serialize('txt', [video], meta, 'en');

      expect(text).toContain("Cercle d'études, de Recherches et de Formation Islamiques");
      expect(text).toContain('[Audiovisual, 5:32]');
      // Provenance first, the third-party link after it.
      expect(text).toContain(
        'https://islam.zmo.de/s/afrique_ouest/item/110631. https://www.youtube.com/watch?v=vtrJSbeZNsg',
      );
    });

    it('files the channel as the RIS studio, and the watch URL beside UR', () => {
      const ris = serialize('ris', [video], meta, 'fr');

      expect(ris).toContain('TY  - VIDEO');
      // PB, not T2: the channel is the producer, not a series this belongs to.
      expect(ris).toContain("PB  - Cercle d'études, de Recherches et de Formation Islamiques");
      expect(ris).not.toContain('T2  - ');
      expect(ris).toContain('UR  - https://islam.zmo.de/s/afrique_ouest/item/110631');
      expect(ris).toContain('L2  - https://www.youtube.com/watch?v=vtrJSbeZNsg');
    });

    it('keeps url on the IWAC record in BibTeX and puts the source in note', () => {
      const bibtex = serialize('bibtex', [video], meta, 'fr');

      expect(bibtex).toContain('@misc{iwac110631,');
      expect(bibtex).toContain(
        "howpublished = {Cercle d'études, de Recherches et de Formation Islamiques}",
      );
      // Verbatim: an escaped `_` in the site slug was a dead link.
      expect(bibtex).toContain('url = {https://islam.zmo.de/s/afrique_ouest/item/110631}');
      expect(bibtex).toContain('note = {https://www.youtube.com/watch?v=vtrJSbeZNsg}');
    });
  });
});

describe('BibTeX names and identifiers', () => {
  const doc = {
    id: '9',
    title: 'T',
    type_s: 'reference',
    reference_type_ss: ['Livre'],
    creator_ss: ['Peace and Development Institute', 'Madore, Frédérick'],
    doi: '10.1163/15700666_12340_01}',
  } as IwacDoc;

  it('keeps a corporate name holding “and” in one piece', () => {
    expect(serialize('bibtex', [doc], { query: '', found: 1 }, 'fr')).toContain(
      'author = {{Peace and Development Institute} and Madore, Frédérick}',
    );
  });

  it('writes a DOI verbatim, minus what would close its field', () => {
    expect(serialize('bibtex', [doc], { query: '', found: 1 }, 'fr')).toContain(
      'doi = {10.1163/15700666_12340_01}',
    );
  });
});

describe('export details (S-19)', () => {
  it('keeps every RIS value on one line', () => {
    const ris = serialize(
      'ris',
      [{ ...publication, abstract: 'First paragraph.\n\nSecond paragraph.\r\nThird.' }],
      meta,
      'en',
    );
    expect(ris).toContain('AB  - First paragraph. Second paragraph. Third.');
  });
});

/**
 * Every format cites the record link the result card carries (siteUrl.ts):
 * absolute, on the reader's site, by IWAC key when identifier URLs resolve.
 * The fixtures above run without site links, which is the stored-URL
 * fallback of a page cached before the bootstrap carried them.
 */
describe('record URLs from the site links', () => {
  afterEach(() => {
    resetSiteLinks();
  });

  const keyed: IwacDoc = { ...video, identifier: 'iwac-video-0000077' };

  for (const identifierUrls of [true, false]) {
    it(`cites the reader's site in all four formats (identifier URLs ${identifierUrls ? 'on' : 'off'})`, () => {
      setSiteLinks({
        slug: 'westafrica',
        base: '/westafrica',
        search: '/westafrica/search',
        identifier_urls: identifierUrls,
      });
      const expected = `${window.location.origin}/westafrica/item/${identifierUrls ? 'iwac-video-0000077' : '110631'}`;

      expect(serialize('txt', [keyed], meta, 'en')).toContain(expected);
      expect(serialize('ris', [keyed], meta, 'en')).toContain(`UR  - ${expected}`);
      expect(serialize('bibtex', [keyed], meta, 'en')).toContain(`url = {${expected}}`);
      const json = JSON.parse(serialize('json', [keyed], meta, 'en')) as {
        results: Array<{ omeka_url: string }>;
      };
      expect(json.results[0]?.omeka_url).toBe(expected);
      for (const format of ['txt', 'ris', 'bibtex', 'json'] as const) {
        expect(serialize(format, [keyed], meta, 'en')).not.toContain('afrique');
      }
    });
  }

  it('builds a record URL even for a document with no stored URL', () => {
    setSiteLinks({
      slug: null,
      base: '/s/afrique_ouest',
      search: '/search',
      identifier_urls: false,
    });
    const { omeka_url: _dropped, ...bare } = publication;
    expect(serialize('ris', [bare], meta, 'fr')).toContain(
      `UR  - ${window.location.origin}/s/afrique_ouest/item/84`,
    );
  });
});
