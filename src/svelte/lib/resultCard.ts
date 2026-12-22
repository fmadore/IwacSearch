import type { DatePrecision, IwacDoc, IwacHit } from './types';
import type { Locale } from './i18n';
import { countryLabel, facetLabel, mediaPlatformLabel } from './i18n';
import { languageTag } from './languages';
import { sanitizeHighlight } from './sanitize';
import { documentsSearchUrl, siteLinks, type SiteLinks } from './siteUrl';
import { ENTITY_TYPE_FACET } from './suggestQuery';

/**
 * Every field a result card displays, derived from one Typesense hit.
 *
 * The RULES a card's fields follow — which highlight becomes the snippet,
 * how a reference's citation line is assembled, when a date is a date and
 * when it's only a year. Split out of ResultItem.svelte because rules
 * deserve tests, and inside the component they were reachable only by
 * mounting it. Covered by tests/client/resultCard.test.ts.
 *
 * Plain module, no runes: these are functions of their arguments. The
 * reactive wiring that feeds them a component's props lives next door in
 * resultCard.svelte.ts, and the layout, CSS and interaction handlers stay
 * in the component.
 */

/** A clickable card badge: a facet field + its raw filter value + display. */
export interface CardChip {
  field: string;
  value: string;
  display: string;
}

/** A metadata-channel match worth naming ("Matched in: Sujet …"). */
export interface MatchedIn {
  field: string;
  label: string;
  snippet: string;
}

/**
 * Highlight fields already visible in the card body — a match there needs no
 * "matched in" attribution, because the user can see it.
 */
const VISIBLE_MATCH_FIELDS = ['title_txt', 'ocr_text', 'toc_txt', 'abstract'];

/** Source-line chip icons — the Bootstrap Icons set the IWAC theme uses. */
export const CHIP_ICONS: Record<string, 'newspaper' | 'globe' | 'camera-video'> = {
  newspaper_ss: 'newspaper',
  channel_ss: 'camera-video',
  country_ss: 'globe',
};

/** Highlight fields that can stand in for the card body, most contextual first. */
const SNIPPET_FIELDS = ['ocr_text', 'toc_txt', 'abstract'] as const;

/** Which field the body snippet comes from, or null when none matched. */
export function snippetField(hit: IwacHit): (typeof SNIPPET_FIELDS)[number] | null {
  for (const field of SNIPPET_FIELDS) {
    if (hit.highlights?.some((h) => h.field === field && h.snippet)) return field;
  }
  return null;
}

/**
 * Body snippet: the OCR match first (most contextual), then the publication
 * table of contents, else the abstract match. Empty when none matched — the
 * caller falls back to the plain abstract. Sanitised: escaped client-side,
 * with only literal <mark> tags reinstated (see lib/sanitize.ts).
 */
export function pickSnippet(hit: IwacHit): string {
  const field = snippetField(hit);
  const raw = field ? (hit.highlights?.find((h) => h.field === field)?.snippet ?? '') : '';
  return raw && withEllipses(raw, field === 'abstract' ? hit.document.abstract : undefined);
}

/**
 * Mark where Typesense cut the snippet out of its field. Exact when the whole
 * field is at hand (the abstract); the OCR and the contents never reach the
 * browser, so there an end that does not look like a sentence's counts as a cut.
 */
function withEllipses(raw: string, full: string | undefined): string {
  const text = raw.replace(/<\/?mark>/g, '').trim();
  const whole = full?.trim();
  const cutBefore = whole ? !whole.startsWith(text) : !/^[\p{Lu}\p{N}«“"(]/u.test(text);
  const cutAfter = whole ? !whole.endsWith(text) : !/[.!?…»”"]$/.test(text);
  return `${cutBefore ? '…' : ''}${sanitizeHighlight(raw.trim())}${cutAfter ? '…' : ''}`;
}

/**
 * Keep French punctuation with its word: catalogue titles carry a plain space
 * before « : ; ? ! » », so a line could begin with the colon.
 */
export function bindPunctuation(s: string): string {
  return s.replace(/ (?=[:;?!»])/g, '\u00a0').replace(/« /g, '«\u00a0');
}

/**
 * Is the body text the card shows a model's? True when the document flags
 * its `abstract` as AI (`abstract_ai`) and that is what is on the card: the
 * plain abstract, an abstract highlight, or — the ToC being what a
 * publication's abstract is excerpted from — a toc_txt highlight. An OCR
 * snippet is the source's own words, whatever the record's summary is.
 *
 * DESIGN-PHILOSOPHY principle 7: AI text is never blended unmarked into the
 * human record. The item page marks the same field with the EU label; a search
 * card used to show it as a plain snippet.
 */
export function isAiBody(hit: IwacHit): boolean {
  if (hit.document.abstract_ai !== true) return false;
  const field = snippetField(hit);
  if (field === 'ocr_text') return false;
  return field !== null || (hit.document.abstract ?? '').trim() !== '';
}

/**
 * The title with the query match marked, or '' to render the plain title.
 * `highlight_full_fields` covers title_txt, so `value` carries the COMPLETE
 * title — preferred over `snippet`, which would truncate it.
 */
export function pickTitleMarkup(hit: IwacHit): string {
  const h = hit.highlights?.find((x) => x.field === 'title_txt');
  const s = h?.value ?? h?.snippet ?? '';
  return s.includes('<mark>') ? bindPunctuation(sanitizeHighlight(s)) : '';
}

/**
 * Why is this hit here? Surfaces matches in metadata channels (subject,
 * spatial, author, journal, alias…) that the card body doesn't show. One
 * entry per field, capped at 3 — beyond that the line stops being a hint
 * and becomes a wall.
 */
export function pickMatchedIn(hit: IwacHit, locale: Locale): MatchedIn[] {
  const out: MatchedIn[] = [];
  for (const h of hit.highlights ?? []) {
    if (VISIBLE_MATCH_FIELDS.includes(h.field)) continue;
    if (out.some((m) => m.field === h.field)) continue;
    const raw = h.snippet ?? h.snippets?.[0] ?? '';
    if (!raw.includes('<mark>')) continue;
    out.push({
      field: h.field,
      label: facetLabel(h.field, locale),
      snippet: sanitizeHighlight(raw),
    });
  }
  return out.slice(0, 3);
}

/**
 * One run of a citation line: plain text, or a container name — the journal,
 * the book, the publisher — that filters the results to that container when
 * clicked (`chip`).
 */
export interface CitationPart {
  text: string;
  chip?: CardChip;
  /** A container title (the journal, the book): set in italic, as a
   *  citation would. Volume, pages, editors and publishers stay roman. */
  title?: true;
}

/**
 * Bibliographic source line for a reference, shaped by its reference type:
 * a chapter cites its book + editors, an article its journal + volume (issue)
 * + pages, everything else falls back to book — publisher — edition.
 * Every part is optional, so the separators are added only between parts
 * that exist (a stray " — " reads as missing data).
 *
 * The journal or publisher (`publisher_s`), the containing book
 * (`book_title_s`) and each of a chapter's editors (`editor_ss`) come back as
 * chips: all are facets, so the card can narrow the results to everything
 * else in that journal, book or catalogue, or edited by that person — the way
 * a reader follows a citation. Volume, pages and edition stay text (the index
 * does not facet them).
 *
 * @param citeEds Localised "eds." label, from the caller's translator.
 */
export function buildCitationParts(d: IwacDoc, citeEds: string): CitationPart[] {
  const rt = d.reference_type_ss?.[0] ?? '';
  const pub = (d.publisher_s ?? '').trim();
  const book = (d.book_title_s ?? '').trim();
  const vol = (d.volume_s ?? '').trim();
  const iss = (d.issue_s ?? '').trim();
  const pages = (d.pages_s ?? '').trim();
  const edition = (d.edition_s ?? '').trim();
  const editors = (d.editor_ss ?? []).filter((e) => e.trim() !== '');
  const volIss = vol && iss ? `${vol} (${iss})` : vol || (iss ? `(${iss})` : '');

  const parts: CitationPart[] = [];
  const text = (s: string): void => {
    if (s) parts.push({ text: s });
  };
  // The chip carries the INDEXED value (the filter must match it exactly);
  // it was only trimmed for display, which the facet value never needs.
  const chip = (
    field: 'publisher_s' | 'book_title_s' | 'editor_ss',
    value: string,
    title = field === 'book_title_s',
  ): void => {
    if (!value) return;
    const part: CitationPart = { text: value, chip: { field, value, display: value } };
    if (title) part.title = true;
    parts.push(part);
  };
  const sep = (s: string): void => {
    if (parts.length > 0) text(s);
  };

  if (rt === 'Chapitre') {
    chip('book_title_s', book);
    if (editors.length > 0) {
      text(`${parts.length > 0 ? ' ' : ''}(${citeEds} `);
      editors.forEach((editor, i) => {
        if (i > 0) text(', ');
        chip('editor_ss', editor);
      });
      text(')');
    }
    if (pages) {
      sep(', ');
      text(pages);
    }
    if (pub) {
      sep(' — ');
      chip('publisher_s', pub);
    }
    return parts;
  }
  if (rt === 'Article de revue' || rt === 'Compte rendu') {
    // An article's publisher_s is its journal: a title.
    chip('publisher_s', pub, true);
    if (volIss) {
      sep(' ');
      text(volIss);
    }
    if (pages) {
      sep(', ');
      text(pages);
    }
    return parts;
  }
  for (const [field, value] of [
    ['book_title_s', book],
    ['publisher_s', pub],
    [null, edition],
  ] as const) {
    if (!value) continue;
    sep(' — ');
    if (field) chip(field, value);
    else text(value);
  }
  return parts;
}

/**
 * Who made the work, for the card's byline: its authors, each a facet chip;
 * or, when it has none of its own — an edited volume catalogues only its
 * editors (`bibo:editorList`) — those editors, marked "(eds.)", so the card
 * no longer shows nobody at all. A chapter's editors are its BOOK's: they stay
 * in the citation line and never stand in for its author.
 *
 * @param citeEds Localised "eds." label, from the caller's translator.
 */
export function buildByline(d: IwacDoc, citeEds: string): { chips: CardChip[]; role: string } {
  const authors = (d.creator_ss ?? []).filter((a) => a.trim() !== '');
  if (authors.length > 0) {
    return {
      chips: authors.map((a) => ({ field: 'creator_ss', value: a, display: a })),
      role: '',
    };
  }
  const editors =
    d.reference_type_ss?.[0] === 'Chapitre'
      ? []
      : (d.editor_ss ?? []).filter((e) => e.trim() !== '');
  return {
    chips: editors.map((e) => ({ field: 'editor_ss', value: e, display: e })),
    role: editors.length > 0 ? `(${citeEds})` : '',
  };
}

/** The citation line as plain text — {@link buildCitationParts}, joined. */
export function buildCitation(d: IwacDoc, citeEds: string): string {
  return buildCitationParts(d, citeEds)
    .map((p) => p.text)
    .join('');
}

/** An outbound identifier link: a DOI, an ORCID iD, an OpenAlex or a Wikidata entity. */
export interface IdentifierLink {
  scheme: 'doi' | 'orcid' | 'openalex' | 'wikidata';
  /** The identifier as printed: "10.48734/…", "0000-0002-4340-465X", "W4256569460", "Q141697087". */
  id: string;
  url: string;
  /** The scheme's name, which the mark stands for: "DOI", "ORCID", "OpenAlex", "Wikidata". */
  label: string;
}

const DOI = /^(?:https?:\/\/(?:dx\.)?doi\.org\/|doi:\s*)?(10\.\d{4,9}\/\S+)$/i;
const QID = /^Q[1-9]\d*$/i;
const ORCID = /^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/i;
const OPENALEX = /^[WASIPFTC][1-9]\d*$/i;

/**
 * The record's DOI, ORCID iD, OpenAlex and Wikidata entities, as links that
 * leave the site, in that order: the publisher's identifier first, then the
 * person's own, then the two open catalogues. The fields are stored bare by
 * the indexer (src/Indexer/ExternalIds.php); the DOI is still read
 * tolerantly, because a collection built before iwac_v11 holds whatever
 * bibo:doi carried. A value that is not an identifier yields no link rather
 * than a dead one. The URL is built here, never taken from the index.
 */
export function pickIdentifierLinks(d: IwacDoc): IdentifierLink[] {
  const out: IdentifierLink[] = [];
  const doi = DOI.exec((d.doi ?? '').trim())?.[1];
  if (doi) {
    // doi.org resolves / ( ) ; : unencoded; only what ends a URL path is escaped.
    const path = doi.replace(/[%#?"<>]/g, (c) => encodeURIComponent(c));
    out.push({ scheme: 'doi', id: doi, url: `https://doi.org/${path}`, label: 'DOI' });
  }
  const orcid = (d.orcid ?? '').trim();
  if (ORCID.test(orcid)) {
    const id = orcid.toUpperCase();
    out.push({ scheme: 'orcid', id, url: `https://orcid.org/${id}`, label: 'ORCID' });
  }
  const openalex = (d.openalex_id ?? '').trim();
  if (OPENALEX.test(openalex)) {
    const id = openalex.toUpperCase();
    out.push({ scheme: 'openalex', id, url: `https://openalex.org/${id}`, label: 'OpenAlex' });
  }
  const qid = (d.wikidata_id ?? '').trim();
  if (QID.test(qid)) {
    const id = qid.toUpperCase();
    out.push({
      scheme: 'wikidata',
      id,
      url: `https://www.wikidata.org/wiki/${id}`,
      label: 'Wikidata',
    });
  }
  return out;
}

/**
 * Display date, to `precision` ({@link cardDatePrecision}): the indexer
 * stores `1994-03` as 1 March and `1994` as 1 January, so printing the day
 * would invent a precision the source never had — "mars 1994", not
 * "1 mars 1994". References always show the year alone.
 *
 * Always formatted in UTC. The indexer stores a date-only `dcterms:date` as
 * MIDNIGHT UTC (AbstractMapper::parseDate), so formatting it in the
 * reader's zone printed the day before for everyone west of Greenwich —
 * 1989-11-04 read "3 novembre 1989" in New York — while the exports, which
 * read the getUTC* parts, said the 4th. The card and the export now agree.
 *
 * Any finite epoch is a date, zero and negatives included: the indexer stores
 * `strtotime()` of the day, so 1965-05-12 is negative and 1970-01-01 is 0,
 * and an undated record carries no `date` field at all (it is optional in the
 * schema and AbstractMapper::addDateFields() leaves it out). The old
 * `epoch > 0` guard printed the year alone for every record before 1970.
 */
export function formatDate(
  locale: Locale,
  epoch?: number,
  year?: number,
  precision: DatePrecision = 'day',
): string {
  const date = precision === 'year' ? null : epochDate(epoch);
  if (date) {
    try {
      return date.toLocaleDateString(locale, {
        year: 'numeric',
        month: 'long',
        ...(precision === 'day' ? { day: 'numeric' } : {}),
        timeZone: 'UTC',
      });
    } catch {
      // Invalid locale — fall through to the year.
    }
  }
  return year ? String(year) : '';
}

/**
 * The machine-readable twin of {@link formatDate}, for `<time datetime>`:
 * `YYYY-MM-DD` (the stored calendar day, so UTC), `YYYY-MM` for a month, or
 * just `YYYY` where the card shows only a year. Undefined for an undated
 * record.
 */
export function isoDate(
  epoch?: number,
  year?: number,
  precision: DatePrecision = 'day',
): string | undefined {
  const date = precision === 'year' ? null : epochDate(epoch);
  if (date) return date.toISOString().slice(0, precision === 'month' ? 7 : 10);
  return year ? String(year).padStart(4, '0') : undefined;
}

/**
 * How much of a record's date its card shows: a reference shows its year
 * alone, as a citation does; anything else what was catalogued. A document
 * from a collection built before iwac_v13 carries no precision and reads as
 * a full day, as it always did.
 */
export function cardDatePrecision(doc: IwacDoc): DatePrecision {
  if (doc.type_s === 'reference') return 'year';
  return doc.date_precision_s ?? 'day';
}

/**
 * Epoch seconds → Date, or null when there is no usable epoch. Zero and
 * negative values are real dates (1970-01-01, anything earlier); only a
 * missing or non-finite value, or one outside what Date can hold (which
 * `toISOString()` would throw on), is "no date".
 */
function epochDate(epoch?: number): Date | null {
  if (typeof epoch !== 'number' || !Number.isFinite(epoch)) return null;
  const date = new Date(epoch * 1000);
  return Number.isNaN(date.getTime()) ? null : date;
}

/** The mention span an entity card shows as its eyebrow: "1989 – 2004". */
export function formatYearRange(first?: number, last?: number): string {
  if (first && last) return first === last ? String(first) : `${first} – ${last}`;
  return first ? String(first) : last ? String(last) : '';
}

/**
 * Running time for an audiovisual card: `5:32`, or `9:33:00` once it passes
 * an hour. Colon-separated rather than "5 min 32 s" because it is the form
 * every video player uses, and it needs no translation. Returns '' for a
 * missing / non-finite / non-positive duration, so the card omits the field
 * rather than printing "0:00".
 */
export function formatDuration(seconds?: number): string {
  if (typeof seconds !== 'number' || !Number.isFinite(seconds) || seconds <= 0) return '';
  const total = Math.round(seconds);
  const h = Math.floor(total / 3600);
  const m = Math.floor((total % 3600) / 60);
  const s = total % 60;
  const pad = (n: number): string => String(n).padStart(2, '0');
  return h > 0 ? `${h}:${pad(m)}:${pad(s)}` : `${m}:${pad(s)}`;
}

/**
 * The external link a card may offer BESIDE (never instead of) the IWAC item
 * link: the canonical watch URL of a YouTube video, or whatever other source
 * URL the record carries. Only http(s) — a `javascript:` or `data:` value in
 * the index must never become an href.
 *
 * Returns the URL plus the i18n key for its label, so the platform names
 * itself ("Watch on YouTube") where we know it.
 */
export function pickExternalLink(d: IwacDoc): { url: string; labelKey: string } | null {
  const url = (d.source_url ?? '').trim();
  if (!/^https?:\/\//i.test(url)) return null;
  return {
    url,
    labelKey: d.media_platform_s === 'youtube' ? 'watch_on_youtube' : 'view_source',
  };
}

/**
 * The card's source line: where this record comes from, each token a
 * clickable facet.
 *
 *   press        Sidwaya · Burkina Faso
 *   audiovisual  RTB · Burkina Faso            (+ a watch link, rendered
 *                                               separately by the component)
 *   a DVD        Daarul Hadeethis Salafiyyah · Nigeria · DVD
 *
 * The publisher token reads `newspaper_ss` OR `channel_ss` — the indexer
 * routes `dcterms:publisher` to one or the other by subset, so a YouTube
 * channel is never labelled "Journal". Both are read here rather than
 * branching on `type_s`, so a card is right whichever field the document
 * carries.
 *
 * The carrier token is deliberately conditional: it appears only when the
 * row has no watch link, because a video whose line already ends in "Watch
 * on YouTube" does not need a "YouTube" chip too. What it is for is the
 * deposited DVDs and CDs, which have no link and would otherwise be
 * indistinguishable from a web video on the card.
 */
export function buildSourceChips(
  d: IwacDoc,
  opts: { hideCountry: boolean; locale: Locale },
): CardChip[] {
  const out: CardChip[] = [];
  const publisher = d.newspaper_ss?.[0]
    ? ({ field: 'newspaper_ss', value: d.newspaper_ss[0] } as const)
    : d.channel_ss?.[0]
      ? ({ field: 'channel_ss', value: d.channel_ss[0] } as const)
      : null;
  if (publisher) {
    out.push({ ...publisher, display: publisher.value });
  }
  if (!opts.hideCountry && d.country_ss?.[0]) {
    out.push({
      field: 'country_ss',
      value: d.country_ss[0],
      display: countryLabel(d.country_ss[0], opts.locale),
    });
  }
  if (d.media_platform_s && !pickExternalLink(d)) {
    out.push({
      field: 'media_platform_s',
      value: d.media_platform_s,
      display: mediaPlatformLabel(d.media_platform_s, opts.locale),
    });
  }
  return out;
}

/**
 * BCP-47 tag for a result's text, or undefined when the record names no
 * language this table knows, or more than one. A multilingual record has no
 * single tag for its title and `lang` takes exactly one, so it gets none
 * rather than a guess — the rule of IWAC-theme's ResourceLanguage helper,
 * which the item page follows: values this table cannot map are ignored, two
 * spellings of one language count once, two languages mean no tag.
 */
export function resultLanguageTag(d: IwacDoc): string | undefined {
  const tags = new Set<string>();
  for (const raw of d.language_ss ?? []) {
    const tag = languageTag(raw);
    if (tag) tags.add(tag);
  }
  return tags.size === 1 ? [...tags][0] : undefined;
}

/**
 * An entity card's way into the documents that mention it (#144): the
 * content search filtered on the entity, through the facet its type feeds.
 * Null for a type that feeds none (authority records) or an untitled entry.
 */
export function entityDocumentsUrl(
  d: IwacDoc,
  links: SiteLinks | null = siteLinks(),
): string | null {
  const field = d.entity_type_s ? ENTITY_TYPE_FACET[d.entity_type_s] : undefined;
  const value = (d.title ?? '').trim();
  return field && value ? documentsSearchUrl(field, value, links) : null;
}
