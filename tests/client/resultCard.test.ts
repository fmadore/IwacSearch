import { describe, expect, it } from 'vitest';
import type { IwacDoc, IwacHit } from '../../src/svelte/lib/types';
import {
  bindPunctuation,
  buildByline,
  buildCitation,
  buildCitationParts,
  buildSourceChips,
  entityDocumentsUrl,
  cardDatePrecision,
  formatDate,
  formatDuration,
  formatYearRange,
  isAiBody,
  isoDate,
  pickExternalLink,
  pickIdentifierLinks,
  pickMatchedIn,
  pickSnippet,
  pickTitleMarkup,
  resultLanguageTag,
  snippetField,
} from '../../src/svelte/lib/resultCard';

/**
 * The rules behind every result card. They used to live inside
 * ResultItem.svelte, where the only way to check them was to look at a page
 * — so what's pinned here is the behaviour that is easy to break and hard to
 * notice: which highlight wins, how a half-empty citation punctuates, and
 * that a reference's Jan-1 epoch never prints as a precise date.
 */

function hit(highlights: IwacHit['highlights'], document: Partial<IwacDoc> = {}): IwacHit {
  return { document: { id: '1', title: 'T', ...document } as IwacDoc, highlights };
}

describe('pickSnippet', () => {
  it('prefers the OCR match — it is the most contextual one', () => {
    const h = hit([
      { field: 'abstract', snippet: 'from the <mark>abstract</mark>' },
      { field: 'ocr_text', snippet: 'from the <mark>page</mark>' },
    ]);
    expect(pickSnippet(h)).toBe('…from the <mark>page</mark>…');
  });

  it('falls back to the abstract when the OCR did not match', () => {
    expect(pickSnippet(hit([{ field: 'abstract', snippet: 'the <mark>abstract</mark>' }]))).toBe(
      '…the <mark>abstract</mark>…',
    );
  });

  it('uses a publication ToC match before the generic card excerpt', () => {
    const h = hit([
      { field: 'abstract', snippet: 'the short <mark>excerpt</mark>' },
      { field: 'toc_txt', snippet: 'p. 5: article about <mark>education</mark>' },
    ]);
    expect(pickSnippet(h)).toBe('…p. 5: article about <mark>education</mark>…');
  });

  it('is empty on a browse response, which carries no highlights at all', () => {
    expect(pickSnippet(hit(undefined))).toBe('');
  });

  /** The snippet is {@html}-rendered, so this is a security property. */
  it('escapes everything except the mark tags', () => {
    const h = hit([
      { field: 'ocr_text', snippet: '<img src=x onerror=alert(1)> <mark>hit</mark>' },
    ]);
    expect(pickSnippet(h)).toBe('…&lt;img src=x onerror=alert(1)&gt; <mark>hit</mark>…');
  });

  it('marks a cut exactly when the whole abstract is there to compare', () => {
    const abstract = 'A report on education. It names schools';
    const of = (snippet: string) =>
      pickSnippet(hit([{ field: 'abstract', snippet }], { abstract }));
    expect(of('A report on <mark>education</mark>.')).toBe('A report on <mark>education</mark>.…');
    expect(of('It names <mark>schools</mark>')).toBe('…It names <mark>schools</mark>');
    expect(of('A report on <mark>education</mark>. It names schools')).toBe(
      'A report on <mark>education</mark>. It names schools',
    );
  });

  it('takes a sentence’s own ends for the ends of an OCR snippet', () => {
    const h = hit([{ field: 'ocr_text', snippet: 'Le <mark>hadj</mark> commence demain.' }]);
    expect(pickSnippet(h)).toBe('Le <mark>hadj</mark> commence demain.');
  });
});

describe('bindPunctuation', () => {
  it('keeps French punctuation on its word’s line', () => {
    expect(bindPunctuation('Hadj 2010 : « tout est prêt » ?')).toBe(
      'Hadj 2010\u00a0: «\u00a0tout est prêt\u00a0»\u00a0?',
    );
    expect(bindPunctuation('Hadj 2010: the return')).toBe('Hadj 2010: the return');
  });
});

/**
 * X-05: an AI-written body (the DescriptionAI summary, an AI-summarised ToC)
 * carries the EU mark; the source's own OCR words never do, whatever the
 * record's summary is.
 */
describe('isAiBody', () => {
  const ai = { abstract: 'Résumé', abstract_ai: true };

  it('marks the plain AI abstract a browse card shows', () => {
    expect(isAiBody(hit(undefined, ai))).toBe(true);
  });

  it('marks an abstract or ToC highlight standing in for the body', () => {
    expect(isAiBody(hit([{ field: 'abstract', snippet: '<mark>R</mark>' }], ai))).toBe(true);
    expect(isAiBody(hit([{ field: 'toc_txt', snippet: 'p. 2 <mark>x</mark>' }], ai))).toBe(true);
  });

  it('does not mark an OCR snippet, which is the source itself', () => {
    const h = hit(
      [
        { field: 'ocr_text', snippet: 'le <mark>texte</mark>' },
        { field: 'abstract', snippet: '<mark>R</mark>' },
      ],
      ai,
    );
    expect(snippetField(h)).toBe('ocr_text');
    expect(isAiBody(h)).toBe(false);
  });

  it('does not mark a human abstract, or a card with no body at all', () => {
    expect(isAiBody(hit(undefined, { abstract: 'Human' }))).toBe(false);
    expect(isAiBody(hit(undefined, { abstract_ai: true }))).toBe(false);
  });
});

describe('pickTitleMarkup', () => {
  it('uses `value`, not `snippet` — the full title, not a truncation', () => {
    const h = hit([
      {
        field: 'title_txt',
        snippet: '…<mark>Tijaniyya</mark>…',
        value: 'La <mark>Tijaniyya</mark> au Sénégal',
      },
    ]);
    expect(pickTitleMarkup(h)).toBe('La <mark>Tijaniyya</mark> au Sénégal');
  });

  it('returns empty when the title did not actually match, so the plain title renders', () => {
    expect(pickTitleMarkup(hit([{ field: 'title_txt', value: 'No match here' }]))).toBe('');
    expect(pickTitleMarkup(hit([{ field: 'ocr_text', snippet: '<mark>x</mark>' }]))).toBe('');
  });
});

describe('pickMatchedIn', () => {
  it('names only the channels the card body does not already show', () => {
    const h = hit([
      { field: 'ocr_text', snippet: '<mark>a</mark>' },
      { field: 'title_txt', value: '<mark>a</mark>' },
      { field: 'abstract', snippet: '<mark>a</mark>' },
      { field: 'toc_txt', snippet: '<mark>a</mark>' },
      { field: 'subjects_ss', snippet: '<mark>Islam</mark>' },
    ]);
    expect(pickMatchedIn(h, 'fr').map((m) => m.field)).toEqual(['subjects_ss']);
  });

  it('keeps one entry per field and caps the line at three', () => {
    const h = hit([
      { field: 'subjects_ss', snippet: '<mark>a</mark>' },
      { field: 'subjects_ss', snippet: '<mark>b</mark>' },
      { field: 'spatial_ss', snippet: '<mark>c</mark>' },
      { field: 'creator_ss', snippet: '<mark>d</mark>' },
      { field: 'newspaper_ss', snippet: '<mark>e</mark>' },
    ]);
    const fields = pickMatchedIn(h, 'fr').map((m) => m.field);
    expect(fields).toEqual(['subjects_ss', 'spatial_ss', 'creator_ss']);
  });

  it('ignores a highlight that carries no mark — it explains nothing', () => {
    expect(pickMatchedIn(hit([{ field: 'subjects_ss', snippet: 'Islam' }]), 'fr')).toEqual([]);
  });

  it('reads the first entry of `snippets` when there is no single `snippet`', () => {
    const h = hit([{ field: 'subjects_ss', snippets: ['<mark>Islam</mark>', 'other'] }]);
    expect(pickMatchedIn(h, 'fr')[0]?.snippet).toBe('<mark>Islam</mark>');
  });
});

describe('buildCitation', () => {
  const doc = (d: Partial<IwacDoc>): IwacDoc => ({ id: '1', title: 'T', ...d }) as IwacDoc;

  it('cites a chapter as book (eds. …), pages — publisher', () => {
    const s = buildCitation(
      doc({
        reference_type_ss: ['Chapitre'],
        book_title_s: 'Islam et société',
        editor_ss: ['Madore', 'Sounaye'],
        pages_s: '45-67',
        publisher_s: 'Brill',
      }),
      'éds.',
    );
    expect(s).toBe('Islam et société (éds. Madore, Sounaye), 45-67 — Brill');
  });

  it('cites a journal article as journal volume (issue), pages', () => {
    const s = buildCitation(
      doc({
        reference_type_ss: ['Article de revue'],
        publisher_s: 'Islamic Africa',
        volume_s: '12',
        issue_s: '2',
        pages_s: '200-220',
      }),
      'éds.',
    );
    expect(s).toBe('Islamic Africa 12 (2), 200-220');
  });

  it('reviews cite like journal articles', () => {
    const s = buildCitation(
      doc({ reference_type_ss: ['Compte rendu'], publisher_s: 'JRA', issue_s: '3' }),
      'éds.',
    );
    expect(s).toBe('JRA (3)');
  });

  /** Separators only ever join parts that exist — a stray "—" reads as missing data. */
  it('never emits a dangling separator when parts are missing', () => {
    expect(buildCitation(doc({ reference_type_ss: ['Chapitre'], pages_s: '45-67' }), 'éds.')).toBe(
      '45-67',
    );
    expect(
      buildCitation(doc({ reference_type_ss: ['Livre'], publisher_s: 'Karthala' }), 'éds.'),
    ).toBe('Karthala');
    expect(buildCitation(doc({}), 'éds.')).toBe('');
  });
});

describe('buildCitationParts', () => {
  const doc = (d: Partial<IwacDoc>): IwacDoc => ({ id: '1', title: 'T', ...d }) as IwacDoc;
  /** The chips of a line, as field=value. */
  const chips = (d: Partial<IwacDoc>): string[] =>
    buildCitationParts(doc(d), 'éds.').flatMap((p) =>
      p.chip ? [`${p.chip.field}=${p.chip.value}`] : [],
    );

  it("makes a journal article's journal a filter, and nothing else", () => {
    const parts = buildCitationParts(
      doc({
        reference_type_ss: ['Article de revue'],
        publisher_s: 'Revue Akofena',
        volume_s: '18',
        issue_s: '1',
        pages_s: '155-168',
      }),
      'éds.',
    );
    expect(parts).toEqual([
      {
        text: 'Revue Akofena',
        chip: { field: 'publisher_s', value: 'Revue Akofena', display: 'Revue Akofena' },
        title: true,
      },
      { text: ' ' },
      { text: '18 (1)' },
      { text: ', ' },
      { text: '155-168' },
    ]);
  });

  it("makes a chapter's book, each of its editors and its publisher filters", () => {
    expect(
      chips({
        reference_type_ss: ['Chapitre'],
        book_title_s: 'Islam et société',
        editor_ss: ['Madore', 'Sounaye'],
        publisher_s: 'Brill',
      }),
    ).toEqual([
      'book_title_s=Islam et société',
      'editor_ss=Madore',
      'editor_ss=Sounaye',
      'publisher_s=Brill',
    ]);
  });

  it("makes a book's publisher a filter and leaves the edition as text", () => {
    expect(
      chips({ reference_type_ss: ['Livre'], publisher_s: 'Karthala', edition_s: '2e éd.' }),
    ).toEqual(['publisher_s=Karthala']);
    expect(
      buildCitation(
        doc({ reference_type_ss: ['Livre'], publisher_s: 'Karthala', edition_s: '2e éd.' }),
        'éds.',
      ),
    ).toBe('Karthala — 2e éd.');
  });

  /** Only the container title is italic: the journal, the book — never the
   *  volume, pages, editors or a publisher. */
  it('marks the journal and the book as titles, and nothing else', () => {
    const titles = (d: Partial<IwacDoc>): string[] =>
      buildCitationParts(doc(d), 'éds.').flatMap((p) => (p.title ? [p.text] : []));
    expect(
      titles({
        reference_type_ss: ['Article de revue'],
        publisher_s: 'Mazayu',
        pages_s: '135-149',
      }),
    ).toEqual(['Mazayu']);
    expect(
      titles({
        reference_type_ss: ['Chapitre'],
        book_title_s: 'Islam et société',
        editor_ss: ['Madore'],
        publisher_s: 'Brill',
      }),
    ).toEqual(['Islam et société']);
    expect(titles({ reference_type_ss: ['Livre'], publisher_s: 'Karthala' })).toEqual([]);
  });

  it('offers no chip for a container the record does not name', () => {
    expect(chips({ reference_type_ss: ['Article de revue'], volume_s: '3' })).toEqual([]);
    expect(buildCitationParts(doc({}), 'éds.')).toEqual([]);
  });
});

describe('buildByline', () => {
  const doc = (d: Partial<IwacDoc>): IwacDoc => ({ id: '1', title: 'T', ...d }) as IwacDoc;
  const fields = (d: Partial<IwacDoc>): string[] =>
    buildByline(doc(d), 'dir.').chips.map((c) => `${c.field}=${c.value}`);

  it('names the authors, with no role', () => {
    expect(
      buildByline(doc({ creator_ss: ['Mara Vitale'], editor_ss: ['Alice Degorce'] }), 'dir.'),
    ).toEqual({
      chips: [{ field: 'creator_ss', value: 'Mara Vitale', display: 'Mara Vitale' }],
      role: '',
    });
  });

  /** As catalogued live (item 15710): editors only, on bibo:editorList. */
  it('gives an edited volume with no author its editors, marked as such', () => {
    const byline = buildByline(
      doc({ reference_type_ss: ['Ouvrage collectif'], editor_ss: ['Gilles Holder', 'Moussa Sow'] }),
      'dir.',
    );
    expect(byline.chips.map((c) => `${c.field}=${c.value}`)).toEqual([
      'editor_ss=Gilles Holder',
      'editor_ss=Moussa Sow',
    ]);
    expect(byline.role).toBe('(dir.)');
  });

  it("never credits a chapter to its book's editors", () => {
    expect(fields({ reference_type_ss: ['Chapitre'], editor_ss: ['Alice Degorce'] })).toEqual([]);
  });

  it('is empty when nobody is named', () => {
    expect(buildByline(doc({ creator_ss: [' '] }), 'dir.')).toEqual({ chips: [], role: '' });
  });
});

describe('pickIdentifierLinks', () => {
  const doc = (d: Partial<IwacDoc>): IwacDoc => ({ id: '1', title: 'T', ...d }) as IwacDoc;

  it('links the DOI and the Wikidata entity, in that order', () => {
    expect(
      pickIdentifierLinks(
        doc({ doi: '10.48734/akofena.n018.vol.1.13.2025', wikidata_id: 'Q141697087' }),
      ),
    ).toEqual([
      {
        scheme: 'doi',
        id: '10.48734/akofena.n018.vol.1.13.2025',
        url: 'https://doi.org/10.48734/akofena.n018.vol.1.13.2025',
        label: 'DOI',
      },
      {
        scheme: 'wikidata',
        id: 'Q141697087',
        url: 'https://www.wikidata.org/wiki/Q141697087',
        label: 'Wikidata',
      },
    ]);
  });

  it("links a researcher's ORCID iD and OpenAlex author before Wikidata", () => {
    expect(
      pickIdentifierLinks(
        doc({ wikidata_id: 'Q55620682', orcid: '0000-0002-5768-284x', openalex_id: 'a5027693883' }),
      ),
    ).toEqual([
      {
        scheme: 'orcid',
        id: '0000-0002-5768-284X',
        url: 'https://orcid.org/0000-0002-5768-284X',
        label: 'ORCID',
      },
      {
        scheme: 'openalex',
        id: 'A5027693883',
        url: 'https://openalex.org/A5027693883',
        label: 'OpenAlex',
      },
      {
        scheme: 'wikidata',
        id: 'Q55620682',
        url: 'https://www.wikidata.org/wiki/Q55620682',
        label: 'Wikidata',
      },
    ]);
  });

  it("links a reference's OpenAlex work between its DOI and Wikidata", () => {
    expect(
      pickIdentifierLinks(
        doc({ doi: '10.1000/182', openalex_id: 'W4256569460', wikidata_id: 'Q1' }),
      ).map((l) => l.scheme),
    ).toEqual(['doi', 'openalex', 'wikidata']);
  });

  /** A collection built before iwac_v11 holds whatever bibo:doi carried. */
  it('reads a DOI stored as a doi.org address or with a doi: prefix', () => {
    for (const raw of [
      'https://doi.org/10.1000/182',
      'http://dx.doi.org/10.1000/182',
      'doi:10.1000/182',
    ]) {
      expect(pickIdentifierLinks(doc({ doi: raw }))[0]?.url).toBe('https://doi.org/10.1000/182');
    }
  });

  it('escapes only the characters that would end the URL path', () => {
    const [link] = pickIdentifierLinks(doc({ doi: '10.1002/(SICI)49:8<693::AID>3.0.CO;2-#' }));
    expect(link?.id).toBe('10.1002/(SICI)49:8<693::AID>3.0.CO;2-#');
    expect(link?.url).toBe('https://doi.org/10.1002/(SICI)49:8%3C693::AID%3E3.0.CO;2-%23');
  });

  it('offers no link for a value that is not an identifier', () => {
    expect(pickIdentifierLinks(doc({ doi: 'en cours', wikidata_id: 'P31' }))).toEqual([]);
    expect(pickIdentifierLinks(doc({ doi: 'javascript:alert(1)' }))).toEqual([]);
    expect(
      pickIdentifierLinks(
        doc({ orcid: 'https://orcid.org/0000-0002-5768-2845', openalex_id: 'X1' }),
      ),
    ).toEqual([]);
    expect(pickIdentifierLinks(doc({}))).toEqual([]);
  });
});

describe('formatDate', () => {
  // 1989-11-04T00:00:00Z
  const epoch = 626140800;

  it('prints the full date for dated content', () => {
    expect(formatDate('en', epoch, 1989)).toBe('November 4, 1989');
    expect(formatDate('fr', epoch, 1989)).toBe('4 novembre 1989');
  });

  /**
   * The suite runs in America/New_York (vitest.config.ts), where this epoch is
   * the evening of the 3rd. The stored value is a date, not an instant, so the
   * card must print the 4th wherever the reader is — the same day the
   * export's getUTC* parts write.
   */
  it('prints the stored calendar day, not the reader-local one', () => {
    expect(new Date(epoch * 1000).getDate()).toBe(3);
    expect(formatDate('en', epoch, 1989)).toContain('4');
    expect(formatDate('en', epoch, 1989)).not.toContain('3,');
  });

  /**
   * The indexer stores `1994-03` as 1 March and `1994` as 1 January; only
   * the precision says the day (or month) was never catalogued.
   */
  it('prints a month-precision date as the month and year', () => {
    const march = Date.UTC(1994, 2, 1) / 1000;
    expect(formatDate('en', march, 1994, 'month')).toBe('March 1994');
    expect(formatDate('fr', march, 1994, 'month')).toBe('mars 1994');
  });

  it('keeps the day of a genuine first of the month', () => {
    expect(formatDate('fr', Date.UTC(1994, 2, 1) / 1000, 1994, 'day')).toBe('1 mars 1994');
  });

  /** References carry a Jan-1 epoch: printing a day would invent precision. */
  it('prints the year only when asked, ignoring the epoch entirely', () => {
    expect(formatDate('en', epoch, 1989, 'year')).toBe('1989');
  });

  it('falls back to the year when there is no usable epoch', () => {
    expect(formatDate('en', undefined, 2016)).toBe('2016');
    expect(formatDate('en', Number.NaN, 2016)).toBe('2016');
  });

  /**
   * #132: the indexer stores strtotime() of the day, negative before 1970 and
   * 0 on 1970-01-01. An undated record has no `date` field at all, so neither
   * value means "undated" and both keep their day and month.
   */
  it('prints the full date before 1970 and on 1970-01-01', () => {
    const before = Date.UTC(1965, 4, 12) / 1000;
    expect(before).toBeLessThan(0);
    expect(formatDate('en', before, 1965)).toBe('May 12, 1965');
    expect(formatDate('fr', before, 1965)).toBe('12 mai 1965');
    expect(formatDate('en', 0, 1970)).toBe('January 1, 1970');
  });

  it('is empty when the document is undated', () => {
    expect(formatDate('en', undefined, undefined)).toBe('');
    expect(formatDate('en')).toBe('');
  });
});

describe('cardDatePrecision', () => {
  it('is what the record catalogued, the year for a reference, and a day by default', () => {
    expect(
      cardDatePrecision({ id: '1', title: 't', type_s: 'article', date_precision_s: 'month' }),
    ).toBe('month');
    expect(
      cardDatePrecision({ id: '1', title: 't', type_s: 'reference', date_precision_s: 'day' }),
    ).toBe('year');
    expect(cardDatePrecision({ id: '1', title: 't', type_s: 'article' })).toBe('day');
  });
});

/** S-19: the <time datetime> beside each date label — the stored day, in UTC. */
describe('isoDate', () => {
  it('is the stored calendar day for dated content, wherever the reader is', () => {
    expect(isoDate(626140800, 1989)).toBe('1989-11-04');
  });

  it('is the year alone where the card shows only a year, and undefined when undated', () => {
    expect(isoDate(626140800, 1989, 'year')).toBe('1989');
    expect(isoDate(undefined, 2016)).toBe('2016');
    expect(isoDate(undefined, undefined)).toBeUndefined();
  });

  it('is the year and month for a month-precision date', () => {
    expect(isoDate(Date.UTC(1994, 2, 1) / 1000, 1994, 'month')).toBe('1994-03');
  });

  it('keeps the day for 1970-01-01 and earlier (#132)', () => {
    expect(isoDate(Date.UTC(1965, 4, 12) / 1000, 1965)).toBe('1965-05-12');
    expect(isoDate(0, 1970)).toBe('1970-01-01');
    expect(isoDate(Date.UTC(1965, 4, 12) / 1000, 1965, 'year')).toBe('1965');
  });
});

describe('formatYearRange', () => {
  it('renders a span, collapses a single year, and tolerates one open end', () => {
    expect(formatYearRange(1989, 2004)).toBe('1989 – 2004');
    expect(formatYearRange(1989, 1989)).toBe('1989');
    expect(formatYearRange(1989, undefined)).toBe('1989');
    expect(formatYearRange(undefined, 2004)).toBe('2004');
    expect(formatYearRange(undefined, undefined)).toBe('');
  });
});

describe('formatDuration', () => {
  it('reads like a video player: m:ss under an hour, h:mm:ss over it', () => {
    expect(formatDuration(332)).toBe('5:32');
    expect(formatDuration(59)).toBe('0:59');
    expect(formatDuration(3600)).toBe('1:00:00');
    // The 9½-hour sermon set (PT573M) the deposited corpus actually holds.
    expect(formatDuration(34380)).toBe('9:33:00');
  });

  it('is empty for a missing or nonsensical duration, never "0:00"', () => {
    expect(formatDuration(undefined)).toBe('');
    expect(formatDuration(0)).toBe('');
    expect(formatDuration(-5)).toBe('');
    expect(formatDuration(Number.NaN)).toBe('');
  });
});

describe('buildSourceChips', () => {
  const doc = (d: Partial<IwacDoc>): IwacDoc => ({ id: '1', title: 'T', ...d }) as IwacDoc;
  const chips = (d: Partial<IwacDoc>, hideCountry = false): Array<[string, string]> =>
    buildSourceChips(doc(d), { hideCountry, locale: 'fr' }).map((c) => [c.field, c.display]);

  it('files a press publisher under newspaper_ss', () => {
    expect(chips({ newspaper_ss: ['Sidwaya'], country_ss: ['Burkina Faso'] })).toEqual([
      ['newspaper_ss', 'Sidwaya'],
      ['country_ss', 'Burkina Faso'],
    ]);
  });

  /** The acceptance criterion of issue #50: a channel is not a newspaper. */
  it('files a broadcaster under channel_ss, never newspaper_ss', () => {
    const out = chips({
      type_s: 'audiovisual',
      channel_ss: ['RTB - Radiodiffusion Télévision du Burkina'],
      country_ss: ['Burkina Faso'],
      media_platform_s: 'youtube',
      source_url: 'https://www.youtube.com/watch?v=abc',
    });

    expect(out[0]).toEqual(['channel_ss', 'RTB - Radiodiffusion Télévision du Burkina']);
    expect(out.some(([field]) => field === 'newspaper_ss')).toBe(false);
  });

  it('names the carrier only when there is no watch link to name it', () => {
    // A deposited DVD: nothing else on the card says it is not a web video.
    expect(
      chips({
        type_s: 'audiovisual',
        channel_ss: ['Daarul Hadeethis Salafiyyah'],
        country_ss: ['Nigeria'],
        media_platform_s: 'dvd',
      }),
    ).toEqual([
      ['channel_ss', 'Daarul Hadeethis Salafiyyah'],
      // Displayed accented in French; the FILTER value stays the unaccented
      // facet value, asserted below.
      ['country_ss', 'Nigéria'],
      ['media_platform_s', 'DVD'],
    ]);
    expect(
      buildSourceChips(doc({ country_ss: ['Nigeria'] }), { hideCountry: false, locale: 'fr' })[0]
        ?.value,
    ).toBe('Nigeria');

    // A YouTube video already ends its line with "Voir sur YouTube".
    expect(
      chips({
        media_platform_s: 'youtube',
        source_url: 'https://www.youtube.com/watch?v=abc',
      }).some(([field]) => field === 'media_platform_s'),
    ).toBe(false);
  });

  it('drops the country on a single-country scope, and copes with an empty doc', () => {
    expect(chips({ newspaper_ss: ['Sidwaya'], country_ss: ['Burkina Faso'] }, true)).toEqual([
      ['newspaper_ss', 'Sidwaya'],
    ]);
    expect(chips({})).toEqual([]);
  });
});

describe('pickExternalLink', () => {
  const doc = (d: Partial<IwacDoc>): IwacDoc => ({ id: '1', title: 'T', ...d }) as IwacDoc;

  it('names the platform when we know it, and stays generic otherwise', () => {
    expect(
      pickExternalLink(
        doc({ source_url: 'https://www.youtube.com/watch?v=abc', media_platform_s: 'youtube' }),
      ),
    ).toEqual({ url: 'https://www.youtube.com/watch?v=abc', labelKey: 'watch_on_youtube' });

    expect(pickExternalLink(doc({ source_url: 'https://lefaso.net/article' }))?.labelKey).toBe(
      'view_source',
    );
  });

  it('is null without a source URL — the card then links only to the IWAC item', () => {
    expect(pickExternalLink(doc({}))).toBeNull();
    expect(pickExternalLink(doc({ source_url: '   ' }))).toBeNull();
  });

  /** The URL becomes an href, so a non-http scheme must never survive. */
  it('rejects any scheme that is not http(s)', () => {
    expect(pickExternalLink(doc({ source_url: 'javascript:alert(1)' }))).toBeNull();
    expect(pickExternalLink(doc({ source_url: 'data:text/html,<script>' }))).toBeNull();
  });
});

describe('resultLanguageTag', () => {
  const doc = (d: Partial<IwacDoc>): IwacDoc => ({ id: '1', title: 'T', ...d }) as IwacDoc;

  /**
   * The corpus stores dcterms:language as French DISPLAY names — a live facet
   * count over the article subset returns Français 12,291 · Ewé 32 · Kabyè 11
   * · Anglais 7 · Dendi 2 — so the accented French spellings are the ones that
   * have to work, not the ISO codes.
   */
  it('maps the display names the corpus actually carries', () => {
    expect(resultLanguageTag(doc({ language_ss: ['Français'] }))).toBe('fr');
    expect(resultLanguageTag(doc({ language_ss: ['Anglais'] }))).toBe('en');
    expect(resultLanguageTag(doc({ language_ss: ['Ewé'] }))).toBe('ee');
    expect(resultLanguageTag(doc({ language_ss: ['Kabyè'] }))).toBe('kbp');
    // Both spellings the theme's ResourceLanguage table carries.
    expect(resultLanguageTag(doc({ language_ss: ['Kabiyè'] }))).toBe('kbp');
    expect(resultLanguageTag(doc({ language_ss: ['Dyula'] }))).toBe('dyu');
    expect(resultLanguageTag(doc({ language_ss: ['Dendi'] }))).toBe('ddn');
  });

  it('also accepts English names and ISO codes a future record might use', () => {
    expect(resultLanguageTag(doc({ language_ss: ['French'] }))).toBe('fr');
    expect(resultLanguageTag(doc({ language_ss: ['ara'] }))).toBe('ar');
    expect(resultLanguageTag(doc({ language_ss: ['  EN  '] }))).toBe('en');
  });

  /**
   * The point of the whole helper: a WRONG lang is worse than none, because it
   * changes a screen reader's pronunciation with confidence. Anything the map
   * doesn't recognise leaves the element inheriting the document language.
   */
  it('returns undefined rather than guessing', () => {
    expect(resultLanguageTag(doc({}))).toBeUndefined();
    expect(resultLanguageTag(doc({ language_ss: [] }))).toBeUndefined();
    expect(resultLanguageTag(doc({ language_ss: ['Gulmancema'] }))).toBeUndefined();
  });

  /**
   * `lang` takes exactly one tag, and a multilingual record has no single
   * one: it gets none, as on the theme's item page (ResourceLanguage), rather
   * than its first language.
   */
  it('tags a multilingual record with nothing', () => {
    expect(resultLanguageTag(doc({ language_ss: ['Arabe', 'Français'] }))).toBeUndefined();
    expect(resultLanguageTag(doc({ language_ss: ['Français', 'Anglais', 'Ewé'] }))).toBeUndefined();
  });

  it('counts two spellings of one language once and ignores unknown values', () => {
    expect(resultLanguageTag(doc({ language_ss: ['Français', 'French'] }))).toBe('fr');
    expect(resultLanguageTag(doc({ language_ss: ['Kabyè', 'Kabiyè'] }))).toBe('kbp');
    expect(resultLanguageTag(doc({ language_ss: ['Gulmancema', 'Arabe'] }))).toBe('ar');
  });
});

describe('entityDocumentsUrl', () => {
  const entity = (d: Partial<IwacDoc>): IwacDoc => ({ id: '1', ...d }) as IwacDoc;
  const site = (search: string) => ({ slug: null, base: '/x', search, identifier_urls: false });

  it("filters the search page the server named on the facet the entity's type feeds", () => {
    expect(
      entityDocumentsUrl(
        entity({ entity_type_s: 'Personnes', title: ' Hamallah ' }),
        site('/westafrica/search'),
      ),
    ).toBe('/westafrica/search?f.persons_ss=Hamallah');
    expect(
      entityDocumentsUrl(
        entity({ entity_type_s: 'Sujets', title: 'Hadj' }),
        site('/s/afrique_ouest/recherche'),
      ),
    ).toBe('/s/afrique_ouest/recherche?f.topics_ss=Hadj');
    // A page without site links: the global search page.
    expect(entityDocumentsUrl(entity({ entity_type_s: 'Lieux', title: 'Kano' }), null)).toBe(
      '/search?f.places_ss=Kano',
    );
  });

  it('gives no link for a type that feeds no facet, or an untitled entry', () => {
    expect(
      entityDocumentsUrl(entity({ entity_type_s: "Notices d'autorité", title: 'X' }), null),
    ).toBeNull();
    expect(entityDocumentsUrl(entity({ entity_type_s: 'Lieux', title: '  ' }), null)).toBeNull();
    expect(entityDocumentsUrl(entity({ title: 'Ouagadougou' }), null)).toBeNull();
  });
});
