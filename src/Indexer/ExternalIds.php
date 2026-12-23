<?php

declare(strict_types=1);

namespace IwacSearch\Indexer;

/**
 * The external identifiers a result card links out to, reduced to their bare
 * form so the card (and the exports) never have to guess a spelling:
 *
 *   wikidata_id ← a `dcterms:identifier` URI on wikidata.org  → "Q141697087"
 *   openalex_id ← a `dcterms:identifier` URI on openalex.org  → "W4256569460"
 *   orcid       ← a `dcterms:identifier` URI on orcid.org     → "0000-0002-4340-465X"
 *   doi         ← `bibo:doi`, a doi.org URI or a typed DOI    → "10.48734/…"
 *
 * IWAC catalogues them as URI values labelled with the bare identifier — on
 * references (Wikidata, OpenAlex work), on the journals and publishers
 * reconciled with them, and on the index entities (Wikidata; a researcher's
 * ORCID and OpenAlex author). The same reading is done by IWAC-theme's ExternalIdentifier
 * helper for the item page; keep the two patterns in step.
 */
final class ExternalIds
{
    private const WIKIDATA = '~^https?://(?:www\.|m\.)?wikidata\.org/(?:wiki|entity)/(?:Special:EntityPage/)?(Q[1-9][0-9]*)/?$~i';

    /** Any OpenAlex entity: work, author, source, institution, publisher, funder, topic, concept. */
    private const OPENALEX = '~^https?://(?:api\.)?openalex\.org/(?:(?:works|authors|sources|institutions|publishers|funders|topics|concepts)/)?([WASIPFTC][1-9][0-9]*)/?$~i';

    private const ORCID = '~^https?://(?:www\.)?orcid\.org/([0-9]{4}-[0-9]{4}-[0-9]{4}-[0-9]{3}[0-9X])/?$~i';

    /**
     * The DOI is the resolver URL's path. A query or fragment (`?utm_source=…`,
     * pasted from a browser) belongs to the URL, and is cut before the path is
     * decoded; a `?` that belongs to the DOI arrives encoded as `%3F`.
     */
    private const DOI_URL = '~^https?://(?:dx\.)?doi\.org/(10\.[0-9]{4,9}/[^\s?#]+)(?:[?#]\S*)?$~i';

    private const DOI_LITERAL = '~^(?:doi:\s*)?(10\.[0-9]{4,9}/\S+)$~i';

    /**
     * The first Wikidata entity among a value list's URIs, or ''. Only an
     * entity (Q…) counts: a property or lexeme page is not a reconciliation.
     *
     * @param list<string> $uris
     */
    public static function wikidataQid(array $uris): string
    {
        foreach ($uris as $uri) {
            if (preg_match(self::WIKIDATA, trim($uri), $m)) {
                return strtoupper($m[1]);
            }
        }
        return '';
    }

    /**
     * The first OpenAlex entity among a value list's URIs ("W…" for a work,
     * "A…" for an author), or ''. Some references carry two work ids —
     * OpenAlex has split one publication — and the first catalogued wins, as
     * for Wikidata.
     *
     * @param list<string> $uris
     */
    public static function openalexId(array $uris): string
    {
        foreach ($uris as $uri) {
            if (preg_match(self::OPENALEX, trim($uri), $m)) {
                return strtoupper($m[1]);
            }
        }
        return '';
    }

    /**
     * The first ORCID iD among a value list's URIs, as the bare
     * "0000-0002-4340-465X", or ''. Only an orcid.org address counts: a bare
     * sixteen-digit string on dcterms:identifier says nothing of its scheme.
     *
     * @param list<string> $uris
     */
    public static function orcid(array $uris): string
    {
        foreach ($uris as $uri) {
            if (preg_match(self::ORCID, trim($uri), $m)) {
                return strtoupper($m[1]);
            }
        }
        return '';
    }

    /**
     * The first candidate that reads as a DOI, as the bare `10.…` string, or
     * ''. A doi.org address is percent-decoded, so the card prints the DOI a
     * reader would cite rather than its URL encoding — unless the bytes it
     * decodes to are not UTF-8 (an escape typed in Latin-1, `caf%E9`): no JSON
     * document can hold those, so such an address keeps its encoded form,
     * which still resolves.
     *
     * @param list<string> $candidates
     */
    public static function doi(array $candidates): string
    {
        foreach ($candidates as $raw) {
            $raw = trim($raw);
            if (preg_match(self::DOI_URL, $raw, $m)) {
                $decoded = rawurldecode($m[1]);
                return mb_check_encoding($decoded, 'UTF-8') ? $decoded : $m[1];
            }
            if (preg_match(self::DOI_LITERAL, $raw, $m)) {
                return $m[1];
            }
        }
        return '';
    }
}
