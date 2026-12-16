<?php

declare(strict_types=1);

namespace IwacSearch\Indexer\Mapper;

use IwacSearch\Indexer\CountryResolver;
use IwacSearch\Indexer\EntityAuthority;
use IwacSearch\Indexer\ExternalIds;
use IwacSearch\Indexer\PropertyValues;
use IwacSearch\IwacInstance;

/**
 * Shared infrastructure for the content mappers.
 *
 * Reading Omeka's grouped property values is {@see PropertyValues}' job — this
 * class is only about turning them into DOCUMENT FIELDS. Subclasses declare
 * classIds()/typeTag()/readTerms() and compose map() from the protected
 * builders below; each builder owns one cluster of schema fields (identity,
 * facets, entities, dates, body, sentiment) so a subset opts in by calling it.
 *
 * Field derivations mirror the IWAC-Hugging-Face pipeline 1:1 (verified by the
 * Phase 0 parity spike) so the produced documents match the previous HF-built
 * collection.
 */
abstract class AbstractMapper implements MapperInterface
{
    /** Terms every content subset reads (identity, facets, entities, date, link). */
    protected const COMMON_TERMS = [
        'dcterms:identifier',
        'dcterms:alternative',
        'dcterms:creator',
        'dcterms:language',
        'dcterms:publisher',
        'dcterms:subject',
        'dcterms:spatial',
        'dcterms:date',
        'fabio:hasURL',
    ];

    /**
     * Every property term that can carry an AUTHORITY LINK on a content row —
     * the subject headings plus the non-subject occurrence roles (authorship,
     * publisher). Individual mappers resolve subsets of this; the incremental
     * indexer preloads the whole list so a mapper lookup can never miss.
     *
     * Shared deliberately. When these were two independent lists, the
     * incremental preload stayed on subject+spatial after the mappers grew to
     * resolve authorship — and because resolveAuthorIds() skips ids it has
     * not loaded, the failure mode was a silently incomplete document rather
     * than an error. Adding a role means adding it HERE.
     */
    public const ENTITY_LINK_TERMS = [
        'dcterms:subject',
        'dcterms:spatial',
        'dcterms:creator',
        'bibo:authorList',
        'bibo:editorList',
        'dcterms:publisher',
    ];

    protected const BODY_TERMS = ['bibo:content'];
    protected const DESCRIPTION_TERMS = [
        'bibo:shortDescription',
        'dcterms:description',
    ];
    /** Carrier / running time / rights — read by the audiovisual subset. */
    protected const MEDIA_TERMS = [
        'dcterms:type',
        'dcterms:medium',
        'dcterms:extent',
        'dcterms:rights',
    ];

    /**
     * Omeka term infix => document field prefix.
     *
     * Both sides name the MODEL. Generation 1 of the sentiment vocabulary
     * named a VENDOR SLOT instead (`iwac:geminiPolarite`) and carried no
     * `iwac:*Model` annotation, so the source recorded nothing about which
     * model produced a value and this map had to bridge the two spellings.
     * Generation 2 fixed that at the source: `iwac:gpt56LunaPolarite` says
     * which model ran, so the map is now a pure snake_case transliteration.
     *
     * Two DeepSeek prefixes exist in Omeka — `iwac:deepseekV4Flash*` is a
     * RETIRED preview run and `iwac:deepseekV4Flash0731*` the current one.
     * We read 0731; the two are different annotations of the same corpus and
     * must never be merged.
     *
     * Qwen has a near neighbour too: `iwac:qwen35A3b*` / `iwac:qwen35A10b*`
     * are other runs IwacVisualizations hides. Terms are matched exactly, so
     * neither can leak into `qwen3_8_27b_*`.
     *
     * These are the six annotators IwacVisualizations' dashboards show
     * (its `config/sentiment-models.json` is the registry: each `active[]`
     * entry's `stem` is a key here and its `id` the value); the field
     * prefixes are the Hugging Face column prefixes.
     * `scripts/check-schema-drift.js` holds data/schema.yaml and the client's
     * field sets to exactly this map, `scripts/check-sentiment-models.js`
     * holds this map to that registry (weekly, in sentiment-models.yml), and
     * {@see sentimentTerms()} derives what the reader loads from it — so
     * adding a row here, a schema bump and the i18n entries are the whole
     * change.
     *
     * Re-annotating with a different model = swap the row here for one with
     * new field names + a schema bump. Never repoint an existing prefix at a
     * new model: that silently changes what an already-published facet URL
     * means.
     */
    private const SENTIMENT_MODELS = [
        'gpt56Luna'           => 'gpt_5_6_luna',
        'mistralSmall2603'    => 'mistral_small_2603',
        'deepseekV4Flash0731' => 'deepseek_v4_flash_0731',
        'gemma431bIt'         => 'gemma_4_31b_it',
        'qwen3827b'           => 'qwen3_8_27b',
        'claudeHaiku55'       => 'claude_haiku_5_5',
    ];

    /**
     * The three readings every model records, as Omeka term suffixes:
     * `iwac:{model}Centralite` and so on.
     */
    private const SENTIMENT_PROPERTIES = ['Centralite', 'Polarite', 'SubjectiviteScore'];

    /**
     * Subjectivité is stored as a linked-resource CATEGORY (not a number) for
     * every model — confirmed live against the generation-2 properties, which
     * link to the same five scale items (78043–78047) generation 1 did, and
     * read the same way by IwacVisualizations for Gemma and Qwen.
     * The HF pipeline converts the label to the 1–5 score; we do the same.
     * Scale derived empirically by pairing the Omeka label against the HF
     * *_subjectivite_score for 25 articles.
     */
    private const SUBJECTIVITE_LABELS = [
        'Très objectif'    => 1.0,
        'Plutôt objectif'  => 2.0,
        'Mixte'            => 3.0,
        'Plutôt subjectif' => 4.0,
        'Très subjectif'   => 5.0,
    ];

    /**
     * `dcterms:type` heading → `media_kind_s`. Keys are the FOLDED heading
     * (lowercased, diacritics stripped) so "Enregistrement vidéo" and a
     * hand-typed "Enregistrement video" resolve the same.
     *
     * The archive's headings are French and controlled (linked authority
     * items), so the map is French-only; anything else yields no value at
     * all rather than a guess. Only "Enregistrement vidéo" is in use today
     * (1,144 of the 1,146 class-38 items) — the audio row is here because
     * the class is defined to hold sound recordings too, and a mapper that
     * silently filed them as video would be worse than one that says nothing.
     */
    private const MEDIA_KINDS = [
        'enregistrement video'  => 'video',
        'enregistrement audio'  => 'audio',
        'enregistrement sonore' => 'audio',
    ];

    /**
     * `dcterms:medium` heading → `media_platform_s`. Same folded keys.
     *
     * "Vidéo sur le web" resolves to `web`, which
     * {@see addMediaFields()} then narrows to `youtube` when the record's
     * canonical URL is a YouTube watch link — every template-23 record has
     * one, but the medium heading alone can't tell YouTube from any other
     * host, and "which platform" is exactly what a visitor filters on.
     */
    private const MEDIA_PLATFORMS = [
        'video sur le web' => 'web',
        'dvd'              => 'dvd',
        'cd'               => 'cd',
    ];

    public function __construct(
        protected readonly EntityAuthority $authority,
        protected readonly CountryResolver $countries,
    ) {
    }

    abstract public function subsetName(): string;

    /** @return list<int> */
    abstract public function classIds(): array;

    /** Value placed in the document's type_s field. */
    abstract protected function typeTag(): string;

    /** @return list<int>|null Most subsets are scoped by class alone. */
    public function itemSetIds(): ?array
    {
        return null;
    }

    // ────────────────────────────────────────────────────────────────────
    // Builders
    // ────────────────────────────────────────────────────────────────────

    /**
     * Identity + display + ACL skeleton common to every subset.
     *
     * @param array{id:int,title:string,is_public:bool,class:int,template:?int,item_sets:list<int>} $item
     * @return array<string, mixed>
     */
    protected function buildBase(array $item, PropertyValues $values, ?string $thumbnailUrl): array
    {
        $oid = $item['id'];
        $title = trim($item['title']);

        $doc = [
            'id'        => (string) $oid,
            'type_s'    => $this->typeTag(),
            'title'     => $title !== '' ? $title : sprintf('[Untitled #%d]', $oid),
            'title_txt' => $title,
            'is_public' => $item['is_public'],
            'omeka_url' => SiteUrls::itemUrl($oid),
        ];

        // Schema field item_set_ids (int32[], not faceted) — set memberships
        // for future ACL/collection filtering. Was declared in schema.yaml
        // from day one but never populated until 3.6.0 (caught by the
        // check-schema-drift guard).
        if ($item['item_sets'] !== []) {
            $doc['item_set_ids'] = array_values($item['item_sets']);
        }

        // The IWAC record key when the record has one — a reference may list
        // its Wikidata entity first — else the first identifier, as before.
        // The client builds identifier URLs from it (siteUrl.ts).
        $iwacKey = $values->firstScalarMatching('dcterms:identifier', IwacInstance::IDENTIFIER_PATTERN);
        $this->maybeAdd($doc, 'identifier', $iwacKey !== '' ? $iwacKey : $values->firstScalar('dcterms:identifier'));
        // The Wikidata entity the record is reconciled with (a URI on
        // dcterms:identifier, beside or instead of the IWAC key). The card
        // links it out with the Wikidata mark.
        $this->maybeAdd($doc, 'wikidata_id', ExternalIds::wikidataQid($values->uris('dcterms:identifier')));
        // The OpenAlex work a reference is reconciled with, linked out beside
        // its DOI and Wikidata entity.
        $this->maybeAdd($doc, 'openalex_id', ExternalIds::openalexId($values->uris('dcterms:identifier')));
        // Alternative titles (dcterms:alternative) — a second FTS channel so
        // searching a variant title finds the item (and the autocomplete can
        // reconcile it). Display keeps the main title.
        $this->maybeAddList($doc, 'alt_title_txt', $values->displays('dcterms:alternative'));

        // A thumbnailed media is our proxy for "has primary media", which is
        // the precondition the HF pipeline used to emit the IIIF manifest.
        if ($thumbnailUrl !== null) {
            $doc['thumbnail_url']  = $thumbnailUrl;
            $doc['iiif_manifest']  = SiteUrls::iiifManifestUrl($oid);
        }

        return $doc;
    }

    /**
     * creator / language / publisher facets, plus country_ss derived from the
     * publisher name. Used by articles / publications / documents / audiovisual
     * (references override creator + country — see ReferenceMapper).
     *
     * `$publisherField` is which facet `dcterms:publisher` lands in. It is
     * `newspaper_ss` everywhere except audiovisual, where the publisher is a
     * broadcaster or a YouTube channel and calling it a newspaper is simply
     * false (see AudiovisualMapper). The COUNTRY derivation is the same
     * either way: a publisher listed in `data/newspaper-countries.json` gives
     * its country. The broadcasters (Radio Oméga, Burkina Info, RTB,
     * L'Autregard, the CERFI channel) are NOT listed; AudiovisualMapper falls
     * back to the place heading for them.
     *
     * `$press` marks a record whose publisher is its only country signal
     * (articles, Islamic publications): a name the table does not know is
     * then recorded and reported at the end of the run, because those records
     * otherwise fall out of every country filter without a word.
     *
     * @param array<string, mixed> $doc
     */
    protected function addCommonFacets(
        array &$doc,
        PropertyValues $values,
        string $publisherField = 'newspaper_ss',
        bool $press = false,
    ): void {
        $creators = $values->displays('dcterms:creator');
        $this->maybeAddList($doc, 'creator_ss', $creators);
        if ($creators !== []) {
            // creator_ss is a string[]; Typesense can't sort on it, so the
            // references page's "sort by author" sorts on this scalar instead.
            $this->maybeAdd($doc, 'creator_sort', $this->authorSortKey($creators[0]));
        }

        $this->maybeAddList($doc, 'language_ss', $values->displays('dcterms:language'));

        $publishers = $values->displays('dcterms:publisher');
        $this->maybeAddList($doc, $publisherField, $publishers);
        $this->maybeAddList(
            $doc,
            'country_ss',
            $press ? $this->countries->forPress($publishers) : $this->countries->forNewspapers($publishers),
        );
    }

    /**
     * Carrier, running time and rights for an audiovisual record — the fields
     * that let a visitor tell a web video from a deposited DVD, and read how
     * long it runs.
     *
     * Both controlled headings are normalised to an internal enum rather than
     * indexed verbatim: the source values are French display strings
     * ("Vidéo sur le web"), so a facet URL built on them would break the day
     * a cataloguer retitles the authority item, and the English site would
     * show French filter values. An unrecognised heading yields NO field, so
     * a new carrier surfaces as a gap in the facet counts rather than as a
     * bogus value.
     *
     * Reads `source_url` off the document, so the caller must set it first.
     *
     * @param array<string, mixed> $doc
     */
    protected function addMediaFields(array &$doc, PropertyValues $values): void
    {
        $this->maybeAdd($doc, 'media_kind_s', self::MEDIA_KINDS[
            $this->foldDiacritics(mb_strtolower(trim($values->firstDisplay('dcterms:type')), 'UTF-8'))
        ] ?? '');

        $platform = self::MEDIA_PLATFORMS[
            $this->foldDiacritics(mb_strtolower(trim($values->firstDisplay('dcterms:medium')), 'UTF-8'))
        ] ?? '';
        // A web medium plus a YouTube watch URL IS the YouTube platform; a
        // record with no medium at all but a YouTube URL is one too (the
        // ingester always writes the URL, the medium is catalogued).
        if (($platform === '' || $platform === 'web') && self::isYoutubeUrl((string) ($doc['source_url'] ?? ''))) {
            $platform = 'youtube';
        }
        $this->maybeAdd($doc, 'media_platform_s', $platform);

        $seconds = self::isoDurationToSeconds($values->firstScalar('dcterms:extent'));
        if ($seconds !== null) {
            $doc['duration_seconds'] = $seconds;
        }

        // `dcterms:rights` is a rightsstatements.org URI value whose literal
        // is the human label ("In Copyright"); firstDisplay reads the label.
        $this->maybeAdd($doc, 'rights_s', $values->firstDisplay('dcterms:rights'));
    }

    /**
     * Resolve dcterms:subject + dcterms:spatial linked targets to the
     * persons_ss / places_ss / … buckets (+ entity_ids + alias FTS) via the
     * class-keyed EntityAuthority.
     *
     * Also resolves AUTHORSHIP into the separate `author_entity_ids` list.
     * `$authorTerms` is which properties carry it: `dcterms:creator` for the
     * content subsets, `bibo:authorList` + `bibo:editorList` for references
     * (which catalogue authorship there, not on dcterms:creator).
     *
     * `$countPublisher` adds the linked `dcterms:publisher` as an occurrence
     * role — true on references and audiovisual only, matching HF.
     *
     * @param array<string, mixed> $doc
     * @param list<string> $authorTerms
     */
    protected function addAuthorityEntities(
        array &$doc,
        PropertyValues $values,
        array $authorTerms = ['dcterms:creator'],
        bool $countPublisher = false
    ): void {
        $ids = array_merge(
            $values->linkedIds('dcterms:subject'),
            $values->linkedIds('dcterms:spatial'),
        );
        foreach ($this->authority->resolve($ids) as $field => $vals) {
            $doc[$field] = isset($doc[$field])
                ? array_values(array_unique(array_merge($doc[$field], $vals)))
                : $vals;
        }

        // MERGED subject facet: every dcterms:subject display value in one
        // list, regardless of which entity class it resolves to (persons,
        // organisations and topics together). dcterms:spatial stays out.
        $this->maybeAddList($doc, 'subjects_ss', $values->displays('dcterms:subject'));

        // AUTHORSHIP → its own id list: counted as an occurrence, never
        // added to the subject facet buckets above.
        // `dcterms:contributor` is deliberately absent from the default terms:
        // on this archive it holds the CURATOR, not an author (it points at
        // the same person on every article), so counting it would credit one
        // record with authoring the entire collection.
        $authorIds = [];
        foreach ($authorTerms as $term) {
            $authorIds = array_merge($authorIds, $values->linkedIds($term));
        }
        $resolved = $this->authority->resolveAuthorIds($authorIds);
        if ($resolved !== []) {
            $doc['author_entity_ids'] = $resolved;
        }

        // The publisher as an OCCURRENCE, on the two subsets where the HF
        // pipeline counts it (references, audiovisual — see the note in
        // EntityOccurrences). Off elsewhere so the figures keep matching the
        // published `index` subset; widening it to articles would give every
        // newspaper a five-figure count that Hugging Face does not report.
        if ($countPublisher) {
            $publisherIds = $this->authority->resolveAuthorIds($values->linkedIds('dcterms:publisher'));
            if ($publisherIds !== []) {
                $doc['publisher_entity_ids'] = $publisherIds;
            }
        }
    }

    /**
     * date / pub_year / date_decade_ss from dcterms:date.
     *
     * @param array<string, mixed> $doc
     */
    protected function addDateFields(array &$doc, PropertyValues $values): void
    {
        $iso = $values->firstScalar('dcterms:date');
        if ($iso === '') {
            return;
        }
        $parsed = $this->parseDate($iso);
        $year   = $this->dateToYear($iso);
        if ($parsed !== null) {
            $doc['date'] = $parsed['epoch'];
            // The epoch is the period's first day, for sorting and the year
            // slider; the precision is what the cataloguer actually said, so
            // a card or a citation never turns "March 1994" into 1 March.
            $doc['date_precision_s'] = $parsed['precision'];
        }
        if ($year !== null) {
            $doc['pub_year'] = $year;
            $decade = (int) (floor($year / 10) * 10);
            $doc['date_decade_ss'] = ["{$decade}s"];
        }
    }

    /**
     * OCR body + word count from bibo:content, plus the has_fulltext flag:
     * true only when a bibo:content value exists AND its Omeka value-level
     * visibility is public (vpub). Restricted OCR stays INDEXED (snippet
     * highlights keep working) but is flagged as not publicly readable, so
     * the "Full text available" filter reflects what a visitor can actually
     * open on the item page. Always sets the flag — primary-source subsets
     * without OCR get an honest `false`; references never call this, so
     * the field stays absent there (and the facet hidden).
     *
     * One value is the body. With several, the first PUBLIC one wins over an
     * earlier restricted one, so when the flag says the text is readable the
     * indexed body (and its word count) is the text a visitor can open; with
     * none public, the first value.
     *
     * (lda_topic_label is dropped in the MySQL model — HF-only LDA.)
     *
     * @param array<string, mixed> $doc
     */
    protected function addBodyFields(array &$doc, PropertyValues $values): void
    {
        $public = '';
        $restricted = '';
        foreach ($values->rows('bibo:content') as $v) {
            $s = trim((string) ($v['value'] ?? ''));
            if ($s === '') {
                continue;
            }
            if ($v['vpub'] ?? true) {
                $public = $s;
                break;
            }
            if ($restricted === '') {
                $restricted = $s;
            }
        }
        $doc['has_fulltext'] = $public !== '';
        $ocr = $public !== '' ? $public : $restricted;
        if ($ocr === '') {
            return;
        }
        $doc['ocr_text'] = $ocr;
        // Unicode-aware word count (French accents stay inside words). False
        // only on malformed UTF-8: then no count rather than a non-integer.
        $words = preg_match_all('/[\p{L}\p{N}]+/u', $ocr);
        if ($words !== false) {
            $doc['nb_words'] = $words;
        }
    }

    /**
     * Public-safe display body. Prefer the curated AI summary, then fall back
     * to the resource's ordinary Dublin Core description. The fallback gives
     * sparse non-press records (notably photographs and audiovisual items) a
     * useful card body without changing the article/document preference.
     *
     * The two sources are not the same kind of text, so the document says
     * which one it got: `abstract_ai` is true when the body is the
     * `bibo:shortDescription` model summary (DescriptionAI), so the result
     * card can carry the EU "AI generated" mark the item page shows for the
     * same field. Absent for the human `dcterms:description` fallback.
     *
     * @param array<string, mixed> $doc
     */
    protected function addDescription(array &$doc, PropertyValues $values): void
    {
        $description = $values->firstPublicLiteral('bibo:shortDescription');
        if ($description !== '') {
            $doc['abstract'] = $description;
            $doc['abstract_ai'] = true;
            return;
        }
        $this->maybeAdd($doc, 'abstract', $values->firstPublicLiteral('dcterms:description'));
    }

    /**
     * Every Omeka term {@see addAiSentiment()} reads — what a mapper that
     * calls it must declare in readTerms(). Derived, not listed: when this was
     * a second hand-kept list, a model added to SENTIMENT_MODELS but not here
     * would have been mapped from values the reader never loaded, i.e. an
     * empty field and no error.
     *
     * @return list<string>
     */
    protected static function sentimentTerms(): array
    {
        $terms = [];
        foreach (array_keys(self::SENTIMENT_MODELS) as $model) {
            foreach (self::SENTIMENT_PROPERTIES as $property) {
                $terms[] = "iwac:{$model}{$property}";
            }
        }
        return $terms;
    }

    /**
     * AI sentiment, one reading per annotating model. Centralité + polarité
     * are categorical labels (linked or literal — disp() handles both);
     * subjectivité is a linked category resolved to its 1–5 score for every
     * model. Each property is read independently: a model that answered one
     * and not another contributes the fields it has, and no reading is
     * inferred from the others.
     *
     * The Omeka term infix and the document field prefix name the same model
     * in two spellings — see {@see SENTIMENT_MODELS}.
     *
     * @param array<string, mixed> $doc
     */
    protected function addAiSentiment(array &$doc, PropertyValues $values): void
    {
        foreach (self::SENTIMENT_MODELS as $model => $field) {
            $cent = $values->firstDisplay("iwac:{$model}Centralite");
            $pol  = $values->firstDisplay("iwac:{$model}Polarite");
            if ($cent !== '') {
                $doc["{$field}_centralite_ss"] = [$cent];
            }
            if ($pol !== '') {
                $doc["{$field}_polarite_ss"] = [$pol];
            }

            $subjLabel = $values->firstDisplay("iwac:{$model}SubjectiviteScore");
            $score = self::SUBJECTIVITE_LABELS[$subjLabel]
                ?? (is_numeric($subjLabel) ? (float) $subjLabel : null);
            if ($score !== null) {
                $doc["{$field}_subjectivite"] = $score;
            }
        }
    }

    // ────────────────────────────────────────────────────────────────────
    // Document assembly (final — discourage subclass override)
    // ────────────────────────────────────────────────────────────────────

    /**
     * Set a scalar field, but only when it has a value — Typesense optional
     * fields are absent, not empty-string.
     *
     * @param array<string,mixed> $doc
     */
    final protected function maybeAdd(array &$doc, string $key, string $value): void
    {
        if ($value !== '') {
            $doc[$key] = $value;
        }
    }

    /**
     * @param array<string,mixed> $doc
     * @param list<string> $values
     */
    final protected function maybeAddList(array &$doc, string $key, array $values): void
    {
        if ($values !== []) {
            $doc[$key] = $values;
        }
    }

    /**
     * Surname-first, lowercased, diacritics-folded sort key from one author
     * name — so "sort by author" reads like a bibliography and collates A–Z.
     */
    final protected function authorSortKey(string $author): string
    {
        $name = trim($author);
        if ($name === '') {
            return '';
        }
        $parts = preg_split('/\s+/', $name) ?: [$name];
        if (count($parts) > 1) {
            $surname = array_pop($parts);
            $name = $surname . ' ' . implode(' ', $parts);
        }
        return $this->foldDiacritics(mb_strtolower($name, 'UTF-8'));
    }

    /** Fold the French/Latin-1 diacritics that occur in bylines down to ASCII. */
    final protected function foldDiacritics(string $s): string
    {
        static $map = [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
            'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
            'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss',
        ];
        return strtr($s, $map);
    }

    /**
     * `YYYY`, `YYYY-MM` or `YYYY-MM-DD` → Unix epoch seconds at midnight UTC
     * of the period's first day: a bare year is 1 January, a year-month the
     * 1st. The client formats `date` in UTC to the supplied precision, and
     * a negative epoch is a real pre-1970 date.
     *
     * Parsed strictly, never by strtotime(), which reads free text as
     * something: `1990-00-00` became 30 November 1989 under a `pub_year` of
     * 1990, and `c. 1990` today's date and time. A `00` month or day is the
     * cataloguer's "unknown", so it is absent (`1990-00-00` is 1990,
     * `1990-05-00` is May 1990; a day under an unknown month is dropped
     * with it). An Omeka timestamp's time of day (`1990-05-12T08:30:00`) is
     * ignored, for that midnight rule. Anything else — an impossible day
     * (`1990-02-30`), a range (`1990/1995`), a doubt (`1990?`), prose — gets
     * no `date`; {@see dateToYear()} still reads the year it starts with.
     *
     * The precision says how much of the date the value supplied: `day`,
     * `month` (`1994-03`, `1994-03-00`) or `year` (`1994`, `1994-00-00`).
     *
     * @return array{epoch: int, precision: 'year'|'month'|'day'}|null
     */
    final protected function parseDate(string $iso): ?array
    {
        $matched = preg_match(
            '/^(\d{4})(?:-(\d{2})(?:-(\d{2})(?:T\d{2}(?::\d{2}(?::\d{2})?)?)?)?)?$/',
            trim($iso),
            $m
        );
        if ($matched !== 1) {
            return null;
        }
        $year = (int) $m[1];
        $month = (int) ($m[2] ?? 0);
        $day = $month === 0 ? 0 : (int) ($m[3] ?? 0);
        if (!checkdate(max($month, 1), max($day, 1), $year)) {
            return null;
        }
        $epoch = gmmktime(0, 0, 0, max($month, 1), max($day, 1), $year);
        if ($epoch === false) {
            return null;
        }
        $precision = $month === 0 ? 'year' : ($day === 0 ? 'month' : 'day');
        return ['epoch' => $epoch, 'precision' => $precision];
    }

    /**
     * The year a `dcterms:date` value starts with, for `pub_year` and the
     * decade facet — read loosely on purpose, so `1990?` and `1990/1995`
     * still file under 1990 when {@see parseDate()} refuses them a day.
     *
     * `0000` is the cataloguer's "unknown", like a `00` month or day, so it
     * yields no year: one reference dated `0000` once made every year
     * slider over the references start at 0 instead of 1912.
     */
    final protected function dateToYear(string $iso): ?int
    {
        if (preg_match('/^(\d{4})/', $iso, $m) !== 1) {
            return null;
        }
        $year = (int) $m[1];
        return $year === 0 ? null : $year;
    }

    /**
     * ISO-8601 duration → whole seconds. `dcterms:extent` is stored as an
     * Omeka `numeric:duration` value, so the archive's 1,146 audiovisual
     * records are uniformly ISO ("PT5M32S", "PT573M" — verified live, 497
     * distinct values, none malformed).
     *
     * Weeks and days are accepted (a 9½-hour sermon set is already "PT573M",
     * so a day-scale extent is not far-fetched); the DATE-part year and month
     * designators are not, because their length depends on a calendar the
     * value doesn't carry. Anything unparseable — or a well-formed zero —
     * yields null, and the field stays absent rather than claiming a runtime
     * of 0 s.
     */
    final protected static function isoDurationToSeconds(string $extent): ?int
    {
        $extent = trim($extent);
        if ($extent === '') {
            return null;
        }
        $matched = preg_match(
            '/^P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?)?$/',
            $extent,
            $m
        );
        if ($matched !== 1) {
            return null;
        }
        $seconds = ((int) ($m[1] ?? 0)) * 604800
            + ((int) ($m[2] ?? 0)) * 86400
            + ((int) ($m[3] ?? 0)) * 3600
            + ((int) ($m[4] ?? 0)) * 60
            + (int) round((float) ($m[5] ?? 0));

        return $seconds > 0 ? $seconds : null;
    }

    /**
     * Is this the canonical watch URL of a YouTube video? Host-anchored (not
     * a substring test), so a URL that merely mentions youtube.com in a query
     * string can't claim the platform.
     */
    final protected static function isYoutubeUrl(string $url): bool
    {
        $host = strtolower((string) parse_url(trim($url), PHP_URL_HOST));

        return $host === 'youtu.be'
            || $host === 'youtube.com'
            || str_ends_with($host, '.youtube.com');
    }
}
