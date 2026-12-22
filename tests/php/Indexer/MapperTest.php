<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Indexer;

use IwacSearch\Indexer\CountryResolver;
use IwacSearch\Indexer\EntityAuthority;
use IwacSearch\Indexer\Mapper\AbstractMapper;
use IwacSearch\Indexer\Mapper\MapperInterface;
use IwacSearch\Indexer\Mapper\MapperRegistry;
use IwacSearch\Indexer\PropertyValues;
use IwacSearch\IwacInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The mappers turn one Omeka item into one Typesense document. Every
 * derivation here is invisible until it's wrong in production — a bad
 * `has_fulltext` mislabels the "Full text available" filter, a bad
 * `creator_sort` scrambles the bibliography, a missing `country_ss` drops
 * an item out of a country scope entirely.
 *
 * No database: the mappers take plain arrays and a {@see PropertyValues},
 * which is exactly why they were worth extracting.
 */
#[CoversClass(MapperRegistry::class)]
final class MapperTest extends TestCase
{
    private MapperRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = MapperRegistry::default(
            new EntityAuthority(),
            new CountryResolver(dirname(__DIR__, 3) . '/data/newspaper-countries.json')
        );
    }

    /**
     * @param array<string, list<array<string, mixed>>> $terms
     */
    private static function values(array $terms): PropertyValues
    {
        $rows = [];
        foreach ($terms as $term => $entries) {
            foreach ($entries as $entry) {
                $rows[$term][] = $entry + [
                    'vrid' => null, 'value' => null, 'uri' => null,
                    'title' => null, 'vpub' => true,
                ];
            }
        }
        return PropertyValues::fromRows($rows);
    }

    /**
     * Item sets are public unless a test says otherwise.
     *
     * @param array{id?:int,title?:string,is_public?:bool,class?:int,template?:?int,item_sets?:list<int>,public_item_sets?:list<int>} $overrides
     * @return array{id:int,title:string,is_public:bool,class:int,template:?int,item_sets:list<int>,public_item_sets:list<int>}
     */
    private static function item(array $overrides = []): array
    {
        return $overrides + [
            'id' => 123,
            'title' => 'Le ramadan à Cotonou',
            'is_public' => true,
            'class' => IwacInstance::CLASS_ARTICLE,
            'template' => null,
            'item_sets' => [],
            'public_item_sets' => $overrides['item_sets'] ?? [],
        ];
    }

    /**
     * The document a mapper builds for an item it does not skip; the test
     * fails where it does.
     *
     * @param array{id:int,title:string,is_public:bool,class:int,template:?int,item_sets:list<int>,public_item_sets:list<int>} $item
     * @return array<string, mixed>
     */
    private static function doc(MapperInterface $mapper, array $item, PropertyValues $values, ?string $thumbnailUrl): array
    {
        $doc = $mapper->map($item, $values, $thumbnailUrl);
        self::assertNotNull($doc, 'the mapper skipped the item');
        return $doc;
    }

    // ── Registry ─────────────────────────────────────────────────────────

    public function testPrivateMetadataIsExcludedButRestrictedOcrKeepsItsExplicitPolicy(): void
    {
        $values = self::values([
            'dcterms:abstract' => [['value' => 'Private abstract', 'vpub' => false]],
            'dcterms:creator' => [['value' => 'Private creator', 'vpub' => false]],
            'bibo:content' => [['value' => 'Restricted OCR', 'vpub' => false]],
        ]);
        foreach ($this->registry->subsets() as $subset) {
            $mapper = $this->registry->get($subset);
            $doc = self::doc($mapper, self::item(['class' => $mapper->classIds()[0]]), $values, null);
            self::assertStringNotContainsString('Private abstract', json_encode($doc, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('Private creator', json_encode($doc, JSON_THROW_ON_ERROR));
        }
        $doc = self::doc($this->registry->get('articles'), self::item(), $values, null);
        self::assertSame('Restricted OCR', $doc['ocr_text']);
        self::assertFalse($doc['has_fulltext']);
    }

    public function testEveryContentClassResolvesToExactlyOneMapper(): void
    {
        $expected = [
            IwacInstance::CLASS_ARTICLE => 'articles',
            IwacInstance::CLASS_PUBLICATION => 'publications',
            IwacInstance::CLASS_DOCUMENT => 'documents',
            IwacInstance::CLASS_AUDIOVISUAL => 'audiovisual',
            IwacInstance::CLASS_PHOTOGRAPH => 'photographs',
            IwacInstance::CLASS_CHAPTER => 'references',
        ];
        foreach ($expected as $classId => $subset) {
            self::assertSame($subset, $this->registry->forClass($classId)?->subsetName());
        }
    }

    public function testAuthorityClassesResolveToNoMapper(): void
    {
        // An authority record is not content; the incremental indexer relies
        // on this null to skip (and to delete a stale doc).
        foreach (IwacInstance::ENTITY_CLASSES as $classId) {
            self::assertNull($this->registry->forClass($classId));
        }
        self::assertNull($this->registry->forClass(999999));
    }

    public function testRegistryRejectsTwoMappersClaimingTheSameClass(): void
    {
        $authority = new EntityAuthority();
        $countries = new CountryResolver(dirname(__DIR__, 3) . '/data/newspaper-countries.json');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('claimed by both');

        // Two DIFFERENT subsets claiming one resource class: whichever
        // registered first used to silently win, so an item could be mapped
        // by the wrong subset with no signal at all.
        new MapperRegistry([
            new \IwacSearch\Indexer\Mapper\ArticleMapper($authority, $countries),
            new class ($authority, $countries) extends \IwacSearch\Indexer\Mapper\AbstractMapper {
                public function subsetName(): string
                {
                    return 'articles-clone';
                }

                public function classIds(): array
                {
                    return [IwacInstance::CLASS_ARTICLE];
                }

                public function readTerms(): array
                {
                    return [];
                }

                protected function typeTag(): string
                {
                    return 'clone';
                }

                public function map(array $item, PropertyValues $values, ?string $thumbnailUrl): array
                {
                    return $this->buildBase($item, $values, $thumbnailUrl);
                }
            },
        ]);
    }

    public function testAllReadTermsIsTheUnionOfEverySubset(): void
    {
        $terms = $this->registry->allReadTerms();

        self::assertSame($terms, array_values(array_unique($terms)), 'union must be deduplicated');
        // A term only references declare, and one only the primary sources do.
        self::assertContains('bibo:authorList', $terms);
        self::assertContains('bibo:content', $terms);
        self::assertContains('dcterms:description', $terms);
        self::assertContains('dcterms:tableOfContents', $terms);
    }

    public function testEveryEntityLinkTermIsActuallyLoadedFromTheDatabase(): void
    {
        // IncrementalIndexer preloads the authority targets of
        // ENTITY_LINK_TERMS, reading them off a PropertyValues built with
        // allReadTerms(). A term missing from that union yields no rows, so
        // the preload silently skips it, resolveAuthorIds() then drops the
        // ids it never loaded, and the document is written with a role
        // missing — no error anywhere. Superset here, or nothing catches it.
        $terms = $this->registry->allReadTerms();

        foreach (AbstractMapper::ENTITY_LINK_TERMS as $term) {
            self::assertContains(
                $term,
                $terms,
                "ENTITY_LINK_TERMS declares {$term}, but no mapper reads it — the "
                . 'incremental preload would silently resolve nothing for it.'
            );
        }
    }

    // ── Identity / base fields ───────────────────────────────────────────

    public function testBaseFieldsAreDerivedFromTheItem(): void
    {
        $doc = self::doc($this->registry->get('articles'), self::item(), self::values([]), null);

        self::assertSame('123', $doc['id']);
        self::assertSame('article', $doc['type_s']);
        self::assertSame('Le ramadan à Cotonou', $doc['title']);
        self::assertTrue($doc['is_public']);
        self::assertSame('https://islam.zmo.de/s/afrique_ouest/item/123', $doc['omeka_url']);
    }

    public function testAnUntitledItemGetsAnIdentifiableDisplayTitle(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(['title' => '   ']),
            self::values([]),
            null
        );

        self::assertSame('[Untitled #123]', $doc['title']);
        // …but the FTS field stays empty rather than indexing the placeholder.
        self::assertSame('', $doc['title_txt']);
    }

    public function testTheIiifManifestIsEmittedOnlyAlongsideAThumbnail(): void
    {
        // A thumbnailed media is the proxy for "has primary media", which is
        // the precondition for a manifest existing at all.
        $withMedia = self::doc($this->registry->get('articles'), self::item(), self::values([]), '/files/medium/abc.jpg');
        self::assertSame('/files/medium/abc.jpg', $withMedia['thumbnail_url']);
        self::assertSame('https://islam.zmo.de/iiif/3/123/manifest', $withMedia['iiif_manifest']);

        $without = self::doc($this->registry->get('articles'), self::item(), self::values([]), null);
        self::assertArrayNotHasKey('thumbnail_url', $without);
        self::assertArrayNotHasKey('iiif_manifest', $without);
    }

    public function testAWikidataIdentifierBecomesTheBareQidBesideTheIwacKey(): void
    {
        // As catalogued live (item 125674): the Wikidata URI, labelled with
        // its QID, on dcterms:identifier — alone, or beside the IWAC key.
        $doc = self::doc(
            $this->registry->get('references'),
            self::item(['class' => IwacInstance::CLASS_CHAPTER]),
            self::values(['dcterms:identifier' => [
                ['uri' => 'https://www.wikidata.org/wiki/Q141697087', 'value' => 'Q141697087'],
                ['value' => 'iwac-reference-0000123'],
            ]]),
            null
        );
        self::assertSame('Q141697087', $doc['wikidata_id']);
        self::assertArrayNotHasKey('openalex_id', $doc);
        // The identifier is the IWAC key, though the Wikidata label comes
        // first: the client builds identifier URLs from it.
        self::assertSame('iwac-reference-0000123', $doc['identifier']);

        // Any other URI on the property is not a reconciliation.
        $other = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['dcterms:identifier' => [['uri' => 'https://example.org/Q1', 'value' => 'Q1']]]),
            null
        );
        self::assertArrayNotHasKey('wikidata_id', $other);
    }

    public function testWithoutAnIwacKeyTheIdentifierIsTheFirstValue(): void
    {
        $wikidataOnly = self::doc(
            $this->registry->get('references'),
            self::item(['class' => IwacInstance::CLASS_CHAPTER]),
            self::values(['dcterms:identifier' => [
                ['uri' => 'https://www.wikidata.org/wiki/Q141697087', 'value' => 'Q141697087'],
                // Near misses are not IWAC keys.
                ['value' => 'iwac-reference-123'],
                ['value' => 'IWAC-reference-0000123'],
            ]]),
            null
        );
        self::assertSame('Q141697087', $wikidataOnly['identifier']);

        $none = self::doc($this->registry->get('articles'), self::item(), self::values([]), null);
        self::assertArrayNotHasKey('identifier', $none);
    }

    public function testTheStoredItemUrlStaysNumericOnTheFrenchSite(): void
    {
        // The client builds record links from the page's site links; the
        // stored URL is its last-resort fallback and must stay stable.
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['dcterms:identifier' => [['value' => 'iwac-article-0000123']]]),
            null
        );
        self::assertSame('https://islam.zmo.de/s/afrique_ouest/item/123', $doc['omeka_url']);
        self::assertSame('iwac-article-0000123', $doc['identifier']);
    }

    public function testAnOpenAlexWorkBecomesTheBareIdBesideTheWikidataEntity(): void
    {
        // As catalogued live (item 5131): two OpenAlex work ids where OpenAlex
        // split the publication, beside the Wikidata entity.
        $doc = self::doc(
            $this->registry->get('references'),
            self::item(['class' => IwacInstance::CLASS_CHAPTER]),
            self::values(['dcterms:identifier' => [
                ['uri' => 'https://www.wikidata.org/wiki/Q141697087', 'value' => 'Q141697087'],
                ['uri' => 'https://openalex.org/W4244244784', 'value' => 'W4244244784'],
                ['uri' => 'https://openalex.org/W2027411898', 'value' => 'W2027411898'],
            ]]),
            null
        );
        self::assertSame('Q141697087', $doc['wikidata_id']);
        self::assertSame('W4244244784', $doc['openalex_id']);
    }

    /**
     * A chapter's document, catalogued with these bibo:doi values.
     *
     * @param list<array<string, mixed>> $doi
     * @return array<string, mixed>
     */
    private function chapterWithDoi(array $doi): array
    {
        return self::doc(
            $this->registry->get('references'),
            self::item(['class' => IwacInstance::CLASS_CHAPTER]),
            self::values(['bibo:doi' => $doi]),
            null
        );
    }

    public function testTheDoiIsStoredBareWhicheverWayItWasCatalogued(): void
    {
        // A URI value: its address wins, whatever its label says.
        self::assertSame('10.48734/akofena.n018.vol.1.13.2025', $this->chapterWithDoi([
            ['uri' => 'https://doi.org/10.48734/akofena.n018.vol.1.13.2025', 'value' => 'DOI'],
        ])['doi']);
        // A typed DOI, bare or prefixed.
        self::assertSame('10.1017/S0001972000000000', $this->chapterWithDoi([['value' => 'doi:10.1017/S0001972000000000']])['doi']);
        // Not a DOI at all: nothing, rather than a broken link on the card.
        self::assertArrayNotHasKey('doi', $this->chapterWithDoi([['value' => 'en cours']]));
    }

    public function testItemSetIdsAreOmittedWhenTheItemBelongsToNoSet(): void
    {
        $doc = self::doc($this->registry->get('articles'), self::item(), self::values([]), null);
        self::assertArrayNotHasKey('item_set_ids', $doc);

        $doc = self::doc($this->registry->get('articles'), self::item(['item_sets' => [2193, 7]]), self::values([]), null);
        self::assertSame([2193, 7], $doc['item_set_ids']);
    }

    public function testAPrivateSetStillGivesACountryButIsNeverNamed(): void
    {
        $doc = self::doc(
            $this->registry->get('documents'),
            self::item(['class' => IwacInstance::CLASS_DOCUMENT, 'item_sets' => [23452, 7, 12], 'public_item_sets' => [12]]),
            self::values([]),
            null
        );
        self::assertSame(['Bénin'], $doc['country_ss']);
        self::assertSame([12], $doc['item_set_ids']);

        // In private sets only: the field is absent, not an empty list.
        $hidden = self::doc($this->registry->get('articles'), self::item(['item_sets' => [7], 'public_item_sets' => []]), self::values([]), null);
        self::assertArrayNotHasKey('item_set_ids', $hidden);
    }

    public function testTheSourceLinkIsTheAddressNeverItsLabel(): void
    {
        foreach (['articles' => IwacInstance::CLASS_ARTICLE, 'audiovisual' => IwacInstance::CLASS_AUDIOVISUAL, 'references' => IwacInstance::CLASS_CHAPTER] as $subset => $class) {
            $doc = self::doc(
                $this->registry->get($subset),
                self::item(['class' => $class]),
                self::values(['fabio:hasURL' => [['uri' => 'https://example.org/a', 'value' => 'Lire en ligne']]]),
                null
            );
            self::assertSame('https://example.org/a', $doc['source_url'], $subset);
        }
    }

    // ── Dates ────────────────────────────────────────────────────────────

    /**
     * @return list<array{0:string,1:?int,2:?string}>
     */
    public static function dateCases(): array
    {
        return [
            ['1994-03-15', 1994, '1990s'],
            ['1994-03', 1994, '1990s'],   // year-month → period start
            ['1994', 1994, '1990s'],      // year only → 1 January
            ['2000-01-01', 2000, '2000s'],
            ['1999-12-31', 1999, '1990s'], // decade boundary
            ['not a date', null, null],
            ['', null, null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dateCases')]
    public function testPartialIsoDatesResolveToAYearAndDecade(
        string $iso,
        ?int $year,
        ?string $decade
    ): void {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['dcterms:date' => [['value' => $iso]]]),
            null
        );

        if ($year === null) {
            self::assertArrayNotHasKey('pub_year', $doc);
            self::assertArrayNotHasKey('date_decade_ss', $doc);
            return;
        }
        self::assertSame($year, $doc['pub_year']);
        self::assertSame([$decade], $doc['date_decade_ss']);
    }

    public function testTheEpochIsTheUtcStartOfThePeriod(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['dcterms:date' => [['value' => '1994-03']]]),
            null
        );

        self::assertSame(gmmktime(0, 0, 0, 3, 1, 1994), $doc['date']);
    }

    /**
     * value → [epoch or null, pub_year or null]. Epochs are midnight UTC of
     * the period's first day; a value refused a day still keeps the year it
     * starts with, as before (#140).
     *
     * @return array<string, array{0:string,1:?int,2:?int,3:?string}>
     */
    public static function epochCases(): array
    {
        return [
            'full date'                => ['1994-03-15', self::utcDay('1994-03-15'), 1994, 'day'],
            'year-month'               => ['1994-03', self::utcDay('1994-03-01'), 1994, 'month'],
            'genuine first of month'   => ['1994-03-01', self::utcDay('1994-03-01'), 1994, 'day'],
            'bare year'                => ['1994', self::utcDay('1994-01-01'), 1994, 'year'],
            'pre-1970 is negative'     => ['1960-07-01', self::utcDay('1960-07-01'), 1960, 'day'],
            'unix epoch day is zero'   => ['1970-01-01', 0, 1970, 'day'],
            'unknown month and day'    => ['1990-00-00', self::utcDay('1990-01-01'), 1990, 'year'],
            'unknown month'            => ['1990-00', self::utcDay('1990-01-01'), 1990, 'year'],
            'unknown day'              => ['1990-05-00', self::utcDay('1990-05-01'), 1990, 'month'],
            'day under unknown month'  => ['1990-00-15', self::utcDay('1990-01-01'), 1990, 'year'],
            'time of day is ignored'   => ['1990-05-12T08:30:00', self::utcDay('1990-05-12'), 1990, 'day'],
            'impossible day'           => ['1990-02-30', null, 1990, null],
            'impossible month'         => ['1990-13-01', null, 1990, null],
            'leap day'                 => ['2000-02-29', self::utcDay('2000-02-29'), 2000, 'day'],
            'not a leap year'          => ['1900-02-29', null, 1900, null],
            'range'                    => ['1990/1995', null, 1990, null],
            'doubtful year'            => ['1990?', null, 1990, null],
            'circa'                    => ['c. 1990', null, null, null],
            'unknown year'             => ['0000', null, null, null],
            'unknown year, full form'  => ['0000-00-00', null, null, null],
            'slashed day-month-year'   => ['12/05/1990', null, null, null],
            'surrounding space'        => [' 1990-05-12 ', self::utcDay('1990-05-12'), 1990, 'day'],
        ];
    }

    /** Midnight UTC of a calendar day, as an epoch. */
    private static function utcDay(string $ymd): int
    {
        return (new \DateTimeImmutable($ymd, new \DateTimeZone('UTC')))->getTimestamp();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('epochCases')]
    public function testOnlyAWellFormedDateBecomesAnEpoch(
        string $value,
        ?int $epoch,
        ?int $year,
        ?string $precision
    ): void {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['dcterms:date' => [['value' => $value]]]),
            null
        );

        if ($epoch === null) {
            self::assertArrayNotHasKey('date', $doc, $value);
        } else {
            self::assertSame($epoch, $doc['date'] ?? null, $value);
        }
        self::assertSame($year, $doc['pub_year'] ?? null, $value);
        self::assertSame($precision, $doc['date_precision_s'] ?? null, $value);
    }

    // ── has_fulltext / OCR ───────────────────────────────────────────────

    public function testPublicOcrSetsHasFulltextAndCountsWordsUnicodeAware(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['bibo:content' => [['value' => "Café des élus à Cotonou", 'vpub' => true]]]),
            null
        );

        self::assertTrue($doc['has_fulltext']);
        // Accented words count as ONE word each, not split on the accent.
        self::assertSame(5, $doc['nb_words']);
        self::assertSame('Café des élus à Cotonou', $doc['ocr_text']);
    }

    public function testRestrictedOcrIsStillIndexedButFlaggedNotPubliclyReadable(): void
    {
        // Licensing-restricted OCR keeps snippet highlighting working while
        // the "Full text available" filter tells the truth about what a
        // visitor can actually open.
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['bibo:content' => [['value' => 'restricted text', 'vpub' => false]]]),
            null
        );

        self::assertFalse($doc['has_fulltext']);
        self::assertSame('restricted text', $doc['ocr_text']);
    }

    public function testOnePublicValueAmongRestrictedOnesIsEnough(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['bibo:content' => [
                ['value' => 'restricted', 'vpub' => false],
                ['value' => 'public', 'vpub' => true],
            ]]),
            null
        );

        self::assertTrue($doc['has_fulltext']);
        // The readable value is the indexed body, so the flag and the text
        // (and its word count) describe the same thing (#140).
        self::assertSame('public', $doc['ocr_text']);
        self::assertSame(1, $doc['nb_words']);
    }

    public function testWithNoPublicValueTheFirstRestrictedOneIsTheBody(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['bibo:content' => [
                ['value' => '  ', 'vpub' => true],
                ['value' => 'first restricted', 'vpub' => false],
                ['value' => 'second restricted', 'vpub' => false],
            ]]),
            null
        );

        self::assertFalse($doc['has_fulltext']);
        self::assertSame('first restricted', $doc['ocr_text']);
    }

    public function testMalformedUtf8OcrGetsNoWordCount(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['bibo:content' => [['value' => "bad \xC3\x28 bytes", 'vpub' => true]]]),
            null
        );

        // preg_match_all() returns false here; the count must be absent, not false.
        self::assertArrayNotHasKey('nb_words', $doc);
    }

    public function testAnAudiovisualTranscriptIsIndexedLikeAnyOtherFullText(): void
    {
        // Recordings were mapped for years on the assumption that class 38
        // carries no bibo:content, so the term was never even read — the
        // deposited recordings that DO have a transcript were unsearchable in
        // their own words, and transcription is an ongoing pass.
        self::assertContains('bibo:content', $this->registry->get('audiovisual')->readTerms());

        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
            self::values(['bibo:content' => [['value' => 'Sermon transcrit en haoussa', 'vpub' => true]]]),
            null
        );

        self::assertTrue($doc['has_fulltext']);
        self::assertSame('Sermon transcrit en haoussa', $doc['ocr_text']);
        self::assertSame(4, $doc['nb_words']);
    }

    public function testSubsetsWithoutOcrGetAnHonestFalseRatherThanAMissingField(): void
    {
        // Keeps the "Full text available" facet counts complete across the
        // primary-source subsets.
        foreach (['audiovisual', 'photographs'] as $subset) {
            $mapper = $this->registry->get($subset);
            $doc = self::doc(
                $mapper,
                self::item(['class' => $mapper->classIds()[0]]),
                self::values([]),
                null
            );
            self::assertFalse($doc['has_fulltext'], $subset);
            self::assertArrayNotHasKey('ocr_text', $doc);
        }
    }

    public function testReferencesCarryNoHasFulltextFieldAtAll(): void
    {
        // References have no OCR concept, so the facet stays hidden for them
        // instead of showing a meaningless "no".
        $doc = self::doc(
            $this->registry->get('references'),
            self::item(['class' => IwacInstance::CLASS_CHAPTER]),
            self::values([]),
            null
        );

        self::assertArrayNotHasKey('has_fulltext', $doc);
    }

    public function testPublicationTableOfContentsIsIndexedAsOneBlobAndDisplayed(): void
    {
        $doc = self::doc(
            $this->registry->get('publications'),
            self::item(['class' => IwacInstance::CLASS_PUBLICATION]),
            self::values(['dcterms:tableOfContents' => [
                ['value' => 'private editorial note', 'vpub' => false],
                ['value' => 'p. 2 : Entretien intime'],
                ['value' => 'p. 5 : La jeunesse musulmane'],
                // Exact duplicate values are collapsed by PropertyValues.
                ['value' => 'p. 5 : La jeunesse musulmane'],
            ]]),
            null
        );

        $expected = "p. 2 : Entretien intime\n\np. 5 : La jeunesse musulmane";
        self::assertSame($expected, $doc['toc_txt']);
        self::assertSame($expected, $doc['abstract']);
        self::assertStringNotContainsString('private editorial note', $doc['toc_txt']);
    }

    public function testPublicationCardExcerptIsBoundedWithoutBreakingUnicode(): void
    {
        $toc = str_repeat('é', 650);
        $doc = self::doc(
            $this->registry->get('publications'),
            self::item(['class' => IwacInstance::CLASS_PUBLICATION]),
            self::values(['dcterms:tableOfContents' => [['value' => $toc]]]),
            null
        );

        self::assertSame($toc, $doc['toc_txt'], 'the searchable field must keep the whole ToC');
        self::assertSame(600, mb_strlen($doc['abstract'], 'UTF-8'));
        self::assertStringEndsWith('…', $doc['abstract']);
    }

    public function testSparseNonPressRecordsFallBackToDublinCoreDescription(): void
    {
        foreach (['audiovisual', 'photographs'] as $subset) {
            $mapper = $this->registry->get($subset);
            $doc = self::doc(
                $mapper,
                self::item(['class' => $mapper->classIds()[0]]),
                self::values(['dcterms:description' => [['value' => 'Curated description']]]),
                null
            );

            self::assertSame('Curated description', $doc['abstract'], $subset);
            self::assertArrayNotHasKey('abstract_ai', $doc, "$subset: a human description is not AI text");
        }
    }

    public function testAiSummaryStillWinsOverTheDescriptionFallback(): void
    {
        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
            self::values([
                'bibo:shortDescription' => [['value' => 'AI summary']],
                'dcterms:description' => [['value' => 'Ordinary description']],
            ]),
            null
        );

        self::assertSame('AI summary', $doc['abstract']);
        self::assertTrue($doc['abstract_ai'], 'the card must be able to mark it as AI-generated');
    }

    /**
     * The template-21 ToC is a model's per-page summary (IWAC-theme marks it
     * on the item page), so its card excerpt is flagged; the same field on
     * another template is not assumed to be.
     */
    public function testPublicationTocIsFlaggedAsAiOnlyOnItsTemplate(): void
    {
        $values = self::values(['dcterms:tableOfContents' => [['value' => 'p. 2 : Entretien']]]);
        $publications = $this->registry->get('publications');

        $ai = self::doc(
            $publications,
            self::item(['class' => IwacInstance::CLASS_PUBLICATION, 'template' => 21]),
            $values,
            null
        );
        self::assertTrue($ai['abstract_ai']);

        $other = self::doc(
            $publications,
            self::item(['class' => IwacInstance::CLASS_PUBLICATION, 'template' => null]),
            $values,
            null
        );
        self::assertArrayNotHasKey('abstract_ai', $other);
    }

    // ── country_ss ───────────────────────────────────────────────────────

    public function testCountryIsDerivedFromTheNewspaperName(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['dcterms:publisher' => [['value' => 'La Nation']]]),
            null
        );

        self::assertSame(['La Nation'], $doc['newspaper_ss']);
        self::assertSame(['Bénin'], $doc['country_ss']);
    }

    public function testAnUnknownNewspaperYieldsNoCountryRatherThanABogusOne(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['dcterms:publisher' => [['value' => 'Some Unknown Paper']]]),
            null
        );

        self::assertArrayNotHasKey('country_ss', $doc);
    }

    public function testOnlyThePressRecordsAPublisherWithNoCountry(): void
    {
        // Articles and publications have no other country signal, so an
        // unknown title is a gap the reindex must name; a recording's
        // producer is not (the place heading takes over).
        $countries = new CountryResolver(dirname(__DIR__, 3) . '/data/newspaper-countries.json');
        $registry = MapperRegistry::default(new EntityAuthority(), $countries);
        $unknown = self::values(['dcterms:publisher' => [['value' => 'Nouveau Journal']]]);

        self::doc($registry->get('articles'), self::item(), $unknown, null);
        self::doc($registry->get('publications'), self::item(['class' => IwacInstance::CLASS_PUBLICATION]), $unknown, null);
        self::doc($registry->get('audiovisual'), self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]), self::values(self::depositedRecording()), null);

        self::assertSame(['Nouveau Journal' => 2], $countries->unmappedPress());
    }

    public function testDocumentsFallBackToTheirCountryItemSet(): void
    {
        // Documents rarely carry a publisher; membership of the per-country
        // "Documents divers" set is the fallback.
        $doc = self::doc(
            $this->registry->get('documents'),
            self::item(['class' => IwacInstance::CLASS_DOCUMENT, 'item_sets' => [23453]]),
            self::values([]),
            null
        );

        self::assertSame(['Burkina Faso'], $doc['country_ss']);
    }

    public function testAudiovisualFallsBackToItsPlaceHeading(): void
    {
        // The regression this guards: recordings carry a producer, not a
        // newspaper, and sit in topical sets, so both the publisher and the
        // item-set paths resolve nothing. Without the place fallback every
        // Nigerian recording indexed with no country_ss and /browse/nigeria
        // came back empty (country presets exclude references, which were
        // the only other Nigerian material).
        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
            self::values([
                'dcterms:publisher' => [['value' => 'Daarul Hadeethis Salafiyyah']],
                'dcterms:spatial' => [['title' => 'Zaria'], ['title' => 'Nigéria']],
            ]),
            null
        );

        self::assertSame(['Nigeria'], $doc['country_ss']);
    }

    public function testAudiovisualWithNoCountryPlaceStaysUncountried(): void
    {
        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
            self::values(['dcterms:spatial' => [['title' => 'Zaria']]]),
            null
        );

        self::assertArrayNotHasKey('country_ss', $doc);
    }

    public function testThePlaceFallbackIsAudiovisualOnly(): void
    {
        // An article merely MENTIONING a neighbouring country must not
        // acquire its flag — the press subsets keep the newspaper as their
        // single country signal.
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['dcterms:spatial' => [['title' => 'Nigéria']]]),
            null
        );

        self::assertArrayNotHasKey('country_ss', $doc);
    }

    public function testTheNewspaperDerivationWinsOverThePlaceFallback(): void
    {
        // Radio Oméga is Burkinabè; if a recording's producer IS in the map,
        // that beats a place heading naming somewhere else.
        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
            self::values([
                'dcterms:publisher' => [['value' => 'La Nation']], // Bénin
                'dcterms:spatial' => [['title' => 'Nigéria']],
            ]),
            null
        );

        self::assertSame(['Bénin'], $doc['country_ss']);
    }

    public function testTheNewspaperDerivationWinsOverTheItemSetFallback(): void
    {
        $doc = self::doc(
            $this->registry->get('documents'),
            self::item([
                'class' => IwacInstance::CLASS_DOCUMENT,
                'item_sets' => [23453], // Burkina Faso set
            ]),
            self::values(['dcterms:publisher' => [['value' => 'La Nation']]]), // Bénin
            null
        );

        self::assertSame(['Bénin'], $doc['country_ss']);
    }

    // ── Audiovisual: two populations, one class ──────────────────────────

    /**
     * A deposited recording, as catalogued on resource template 19: producer,
     * physical carrier, no URL. Modelled on item 15851 (a Nigerian DVD).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function depositedRecording(): array
    {
        return [
            'dcterms:publisher' => [['value' => 'Daarul Hadeethis Salafiyyah']],
            // Place headings without a vrid: resolving linked entities needs a
            // built EntityAuthority, which is a different unit's contract (see
            // EntityPipelineTest). What matters here is the country fallback.
            'dcterms:spatial'   => [['title' => 'Zaria'], ['title' => 'Nigéria']],
            'dcterms:type'      => [['vrid' => 67571, 'title' => 'Enregistrement vidéo']],
            'dcterms:medium'    => [['vrid' => 8765, 'title' => 'DVD']],
            'dcterms:extent'    => [['value' => 'PT126M']],
            'dcterms:rights'    => [[
                'uri'   => 'http://rightsstatements.org/vocab/InC-RUU/1.0/',
                'value' => 'In Copyright - Rights-Holder(s) Unlocatable or Unidentifiable',
            ]],
            'dcterms:language'  => [['vrid' => 8364, 'title' => 'Haoussa']],
        ];
    }

    /**
     * A YouTube video, as catalogued on resource template 23: channel, web
     * medium, ISO duration, canonical watch URL, public description, no
     * transcript. Modelled on item 110631 (a CERFI report from Burkina Faso).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function youtubeVideo(): array
    {
        return [
            'dcterms:publisher'   => [['vrid' => 571, 'title' => "Cercle d'études, de Recherches et de Formation Islamiques"]],
            'dcterms:description' => [['value' => 'Le projet Djama Bêog-Nêrê du CERFI a formé les leaders musulmans.']],
            'dcterms:date'        => [['value' => '2026-08-11']],
            'dcterms:extent'      => [['value' => 'PT5M32S']],
            'dcterms:type'        => [['vrid' => 67571, 'title' => 'Enregistrement vidéo']],
            'dcterms:medium'      => [['vrid' => 108261, 'title' => 'Vidéo sur le web']],
            'dcterms:spatial'     => [['title' => 'Burkina Faso']],
            'dcterms:rights'      => [['uri' => 'http://rightsstatements.org/vocab/InC/1.0/', 'value' => 'In Copyright']],
            'dcterms:language'    => [['vrid' => 8355, 'title' => 'Français']],
            'fabio:hasURL'        => [['uri' => 'https://www.youtube.com/watch?v=vtrJSbeZNsg']],
        ];
    }

    public function testAYoutubeVideoIsIndexedWithItsChannelDateDurationAndWatchUrl(): void
    {
        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL, 'item_sets' => [108260]]),
            self::values(self::youtubeVideo()),
            '/files/medium/feb505.jpg'
        );

        // The channel is a channel, NOT a newspaper — the whole point of the
        // separate facet.
        self::assertSame(
            ["Cercle d'études, de Recherches et de Formation Islamiques"],
            $doc['channel_ss']
        );
        self::assertArrayNotHasKey('newspaper_ss', $doc);

        // Its YouTube set (108260) and its place heading agree.
        self::assertSame(['Burkina Faso'], $doc['country_ss']);
        self::assertSame(2026, $doc['pub_year']);
        self::assertSame('https://www.youtube.com/watch?v=vtrJSbeZNsg', $doc['source_url']);
        self::assertSame('video', $doc['media_kind_s']);
        self::assertSame('youtube', $doc['media_platform_s']);
        self::assertSame(332, $doc['duration_seconds']);
        self::assertSame('In Copyright', $doc['rights_s']);
        // The public channel description is the card body — these have no
        // transcript, so without it the card would be a bare title.
        self::assertStringContainsString('Djama Bêog-Nêrê', $doc['abstract']);
        self::assertFalse($doc['has_fulltext']);
    }

    public function testAYoutubeVideoTakesItsCountryFromItsSetBeforeThePlaceHeading(): void
    {
        $values = self::youtubeVideo();
        unset($values['dcterms:spatial']);
        $mapper = $this->registry->get('audiovisual');

        // No place heading at all: the Togo YouTube set is the signal.
        $doc = self::doc(
            $mapper,
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL, 'item_sets' => [110812]]),
            self::values($values),
            null
        );
        self::assertSame(['Togo'], $doc['country_ss']);

        // The set outranks a heading naming another country...
        $doc = self::doc(
            $mapper,
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL, 'item_sets' => [2194]]),
            self::values(self::youtubeVideo()),
            null
        );
        self::assertSame(['Bénin'], $doc['country_ss']);

        // ...and a publisher the newspaper table knows outranks the set.
        $values = self::youtubeVideo();
        $values['dcterms:publisher'] = [['value' => 'La Nation']];
        $doc = self::doc(
            $mapper,
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL, 'item_sets' => [110812]]),
            self::values($values),
            null
        );
        self::assertSame(['Bénin'], $doc['country_ss']);
    }

    public function testAYoutubeRecordKeepsItsPosterFrameButNotTheEmptyIiifManifest(): void
    {
        // Omeka's youtube ingester stores thumbnail derivatives and NO file,
        // so the item's IIIF manifest resolves 200 with zero canvases. The
        // thumbnail is real; the manifest is a link to nothing.
        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
            self::values(self::youtubeVideo()),
            '/files/medium/feb505.jpg'
        );

        self::assertSame('/files/medium/feb505.jpg', $doc['thumbnail_url']);
        self::assertArrayNotHasKey('iiif_manifest', $doc);
    }

    public function testADepositedRecordingKeepsItsCarrierCountryAndManifest(): void
    {
        // The regression guard for the legacy population: the YouTube work
        // must not cost the 47 deposited recordings anything they had.
        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
            self::values(self::depositedRecording()),
            '/files/medium/dvd.jpg'
        );

        self::assertSame(['Nigeria'], $doc['country_ss']);
        self::assertSame(['Daarul Hadeethis Salafiyyah'], $doc['channel_ss']);
        self::assertSame('dvd', $doc['media_platform_s']);
        self::assertSame('video', $doc['media_kind_s']);
        self::assertSame(126 * 60, $doc['duration_seconds']);
        // A deposited DVD has a real media file behind its thumbnail.
        self::assertSame('https://islam.zmo.de/iiif/3/123/manifest', $doc['iiif_manifest']);
        self::assertArrayNotHasKey('source_url', $doc);
    }

    /**
     * @return list<array{0:string,1:?int}>
     */
    public static function durationCases(): array
    {
        return [
            ['PT5M32S', 332],
            ['PT573M', 34380],
            ['PT1H2M3S', 3723],
            ['PT2H', 7200],
            ['P1DT30M', 88200],
            ['PT30.7S', 31],       // fractional seconds round to the nearest
            ['PT0S', null],        // a zero runtime is no runtime
            ['P', null],
            ['126 min', null],     // free text is not a duration
            ['P1Y', null],         // calendar-dependent, so not convertible
            ['', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('durationCases')]
    public function testIsoDurationsBecomeSeconds(string $extent, ?int $seconds): void
    {
        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
            self::values(['dcterms:extent' => [['value' => $extent]]]),
            null
        );

        if ($seconds === null) {
            self::assertArrayNotHasKey('duration_seconds', $doc, $extent);
            return;
        }
        self::assertSame($seconds, $doc['duration_seconds'], $extent);
    }

    public function testAnUnrecognisedMediumOrTypeHeadingIsDroppedRatherThanGuessed(): void
    {
        // Same rule the sentiment labels follow: a new carrier shows up as a
        // gap in the facet counts, never as a made-up value.
        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
            self::values([
                'dcterms:type'   => [['vrid' => 1, 'title' => 'Bande magnétique']],
                'dcterms:medium' => [['vrid' => 2, 'title' => 'Cassette VHS']],
            ]),
            null
        );

        self::assertArrayNotHasKey('media_kind_s', $doc);
        self::assertArrayNotHasKey('media_platform_s', $doc);
    }

    public function testAWebVideoOnAnUnknownHostIsNotClaimedForYoutube(): void
    {
        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
            self::values([
                'dcterms:medium' => [['vrid' => 108261, 'title' => 'Vidéo sur le web']],
                'fabio:hasURL'   => [['uri' => 'https://vimeo.com/12345']],
            ]),
            null
        );

        self::assertSame('web', $doc['media_platform_s']);
        // …and it gets no manifest either: a web video has no stored file.
        self::assertArrayNotHasKey('iiif_manifest', $doc);
    }

    public function testTheYoutubeHostIsMatchedOnTheHostNotAsASubstring(): void
    {
        // A URL that merely MENTIONS youtube.com (a tracker, a search page on
        // another host) must not claim the platform.
        $doc = self::doc(
            $this->registry->get('audiovisual'),
            self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
            self::values(['fabio:hasURL' => [['uri' => 'https://example.org/out?to=youtube.com/watch']]]),
            null
        );

        self::assertArrayNotHasKey('media_platform_s', $doc);

        foreach (['https://youtu.be/vtrJSbeZNsg', 'https://m.youtube.com/watch?v=x'] as $url) {
            $doc = self::doc(
                $this->registry->get('audiovisual'),
                self::item(['class' => IwacInstance::CLASS_AUDIOVISUAL]),
                self::values(['fabio:hasURL' => [['uri' => $url]]]),
                null
            );
            self::assertSame('youtube', $doc['media_platform_s'], $url);
        }
    }

    public function testOnlyAudiovisualRoutesItsPublisherToTheChannelFacet(): void
    {
        // The press subsets keep newspaper_ss; a stray channel_ss on an
        // article would put a newspaper under a "Channel" heading, which is
        // the same mislabelling in the other direction.
        foreach (['articles', 'publications', 'documents', 'photographs'] as $subset) {
            $mapper = $this->registry->get($subset);
            $doc = self::doc(
                $mapper,
                self::item(['class' => $mapper->classIds()[0]]),
                self::values(['dcterms:publisher' => [['value' => 'Sidwaya']]]),
                null
            );
            self::assertSame(['Sidwaya'], $doc['newspaper_ss'], $subset);
            self::assertArrayNotHasKey('channel_ss', $doc, $subset);
        }
    }

    // ── creator_sort ─────────────────────────────────────────────────────

    /**
     * @return list<array{0:string,1:string}>
     */
    public static function authorSortCases(): array
    {
        return [
            ['Awa Traoré', 'traore awa'],
            ['Jean-Pierre Dupont', 'dupont jean-pierre'],
            ["Marie N'Diaye", "n'diaye marie"],
            ['Cheikh Ahmadou Bamba', 'bamba cheikh ahmadou'],
            ['Plato', 'plato'],
            ['  Élise  Müller  ', 'muller elise'],
            ['', ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('authorSortCases')]
    public function testAuthorSortKeyIsSurnameFirstFoldedAndLowercased(
        string $author,
        string $expected
    ): void {
        // "Sort by author" has to read like a bibliography and collate A–Z
        // regardless of the diacritics French bylines are full of.
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['dcterms:creator' => [['value' => $author]]]),
            null
        );

        if ($expected === '') {
            self::assertArrayNotHasKey('creator_sort', $doc);
            return;
        }
        self::assertSame($expected, $doc['creator_sort']);
    }

    public function testTheSortKeyComesFromTheFirstAuthorOnly(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['dcterms:creator' => [
                ['value' => 'Awa Traoré'],
                ['value' => 'Jean Dupont'],
            ]]),
            null
        );

        self::assertSame(['Awa Traoré', 'Jean Dupont'], $doc['creator_ss']);
        self::assertSame('traore awa', $doc['creator_sort']);
    }

    // ── AI sentiment ─────────────────────────────────────────────────────

    public function testSubjectivityLabelsAreConvertedToTheirNumericScore(): void
    {
        $labels = [
            'Très objectif' => 1.0,
            'Plutôt objectif' => 2.0,
            'Mixte' => 3.0,
            'Plutôt subjectif' => 4.0,
            'Très subjectif' => 5.0,
        ];
        foreach ($labels as $label => $score) {
            $doc = self::doc(
                $this->registry->get('articles'),
                self::item(),
                // Catalogued as a LINKED category, so the title carries it.
                self::values(['iwac:gpt56LunaSubjectiviteScore' => [['vrid' => 5, 'title' => $label]]]),
                null
            );
            self::assertSame($score, $doc['gpt_5_6_luna_subjectivite'], $label);
        }
    }

    public function testANumericSubjectivityValueIsAcceptedDirectly(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['iwac:mistralSmall2603SubjectiviteScore' => [['value' => '4']]]),
            null
        );

        self::assertSame(4.0, $doc['mistral_small_2603_subjectivite']);
    }

    public function testAnUnrecognisedSubjectivityLabelIsDroppedRatherThanGuessed(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['iwac:gpt56LunaSubjectiviteScore' => [['value' => 'Assez objectif']]]),
            null
        );

        self::assertArrayNotHasKey('gpt_5_6_luna_subjectivite', $doc);
    }

    /** Omeka term infix => document field prefix, for all six annotators. */
    private const SENTIMENT_MODELS = [
        'gpt56Luna' => 'gpt_5_6_luna',
        'mistralSmall2603' => 'mistral_small_2603',
        'deepseekV4Flash0731' => 'deepseek_v4_flash_0731',
        'gemma431bIt' => 'gemma_4_31b_it',
        'qwen3827b' => 'qwen3_8_27b',
        'claudeHaiku55' => 'claude_haiku_5_5',
    ];

    /**
     * Each model's Omeka terms feed its OWN document fields — no bleed between
     * the six. Every model gets a distinct value on every reading, so a
     * mapper that read one model's term into another's field would show up as
     * a wrong value, not just a missing one. Asserting the camelCase →
     * snake_case crossover explicitly (`iwac:qwen3827b*` → `qwen3_8_27b_*`),
     * because a mapper that echoed the Omeka infix straight through would
     * still populate something that looked plausible.
     */
    public function testAllSixSentimentModelsAreMappedIndependently(): void
    {
        $scale = ['Très objectif', 'Plutôt objectif', 'Mixte', 'Plutôt subjectif', 'Très subjectif'];
        $terms = [];
        $i = 0;
        foreach (self::SENTIMENT_MODELS as $model => $prefix) {
            $terms["iwac:{$model}Polarite"] = [['value' => "polarite {$prefix}"]];
            $terms["iwac:{$model}Centralite"] = [['vrid' => 10 + $i, 'title' => "centralite {$prefix}"]];
            // Subjectivité links to one of the five scale items (the sixth
            // model wraps round to the first).
            $terms["iwac:{$model}SubjectiviteScore"] = [['vrid' => 78043 + $i % 5, 'title' => $scale[$i % 5]]];
            $i++;
        }

        $doc = self::doc($this->registry->get('articles'), self::item(), self::values($terms), null);

        $i = 0;
        foreach (self::SENTIMENT_MODELS as $prefix) {
            self::assertSame(["polarite {$prefix}"], $doc["{$prefix}_polarite_ss"]);
            self::assertSame(["centralite {$prefix}"], $doc["{$prefix}_centralite_ss"]);
            self::assertSame((float) ($i % 5 + 1), $doc["{$prefix}_subjectivite"]);
            $i++;
        }
        self::assertArrayNotHasKey('qwen3827b_polarite_ss', $doc);
        self::assertArrayNotHasKey('gemma431bIt_polarite_ss', $doc);
        $sentiment = preg_grep('/_(centralite_ss|polarite_ss|subjectivite)$/', array_keys($doc));
        self::assertArrayNotHasKey('claudeHaiku55_polarite_ss', $doc);
        self::assertSame(18, count($sentiment ?: []), 'three readings for each of six models, nothing else');
    }

    /**
     * The reader only loads the terms a mapper declares, so a model mapped
     * in addAiSentiment() but missing from readTerms() indexes nothing — no
     * error, just empty fields on every article.
     */
    public function testArticlesReadEverySentimentTermOfEveryModel(): void
    {
        $read = $this->registry->get('articles')->readTerms();
        foreach (array_keys(self::SENTIMENT_MODELS) as $model) {
            foreach (['Centralite', 'Polarite', 'SubjectiviteScore'] as $property) {
                self::assertContains("iwac:{$model}{$property}", $read);
            }
        }
    }

    /**
     * Nothing guarantees a model wrote all three readings — Qwen's failed
     * runs were exactly a null subjectivité beside a centralité (retired
     * upstream rather than written, but a partial write is one pipeline
     * change away). Each reading stands on its own: the article keeps the
     * centralité it has, and no subjectivité is invented.
     */
    public function testAModelThatAnsweredOnlySomeReadingsKeepsThoseItHas(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values(['iwac:qwen3827bCentralite' => [['vrid' => 4, 'title' => 'Marginal']]]),
            null
        );

        self::assertSame(['Marginal'], $doc['qwen3_8_27b_centralite_ss']);
        self::assertArrayNotHasKey('qwen3_8_27b_polarite_ss', $doc);
        self::assertArrayNotHasKey('qwen3_8_27b_subjectivite', $doc);
    }

    /**
     * Omeka also holds `iwac:qwen35A3b*` / `iwac:qwen35A10b*` — other Qwen
     * runs IwacVisualizations hides. They share the `iwac:qwen3` stem with the
     * indexed Qwen3.8 27B, so a loose match would file their readings under it.
     */
    public function testOtherQwenRunsAreNotIndexedAsQwen38(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values([
                'iwac:qwen35A3bPolarite' => [['value' => 'Négative']],
                'iwac:qwen35A10bPolarite' => [['value' => 'Positive']],
            ]),
            null
        );

        self::assertArrayNotHasKey('qwen3_8_27b_polarite_ss', $doc);
    }

    /**
     * `iwac:deepseekV4Flash*` is a RETIRED preview run that still holds
     * ~11.5k annotations in Omeka, alongside the current
     * `iwac:deepseekV4Flash0731*`. The infix of one is a prefix of the other,
     * so a loose match would silently index the retired run's values as the
     * current model's.
     */
    public function testTheRetiredDeepSeekPreviewIsNotIndexedAsTheCurrentRun(): void
    {
        $doc = self::doc(
            $this->registry->get('articles'),
            self::item(),
            self::values([
                'iwac:deepseekV4FlashPolarite' => [['value' => 'Négative']],
                'iwac:deepseekV4Flash0731Polarite' => [['value' => 'Neutre']],
            ]),
            null
        );

        self::assertSame(['Neutre'], $doc['deepseek_v4_flash_0731_polarite_ss']);
    }

    public function testPublicationsCarryNoSentimentFields(): void
    {
        // Sentiment is computed per article upstream, not per issue.
        $doc = self::doc(
            $this->registry->get('publications'),
            self::item(['class' => IwacInstance::CLASS_PUBLICATION]),
            self::values(['iwac:gpt56LunaPolarite' => [['value' => 'Neutre']]]),
            null
        );

        self::assertArrayNotHasKey('gpt_5_6_luna_polarite_ss', $doc);
    }

    // ── References ───────────────────────────────────────────────────────

    public function testReferencesReadAuthorsFromBiboAuthorListNotDctermsCreator(): void
    {
        $doc = self::doc(
            $this->registry->get('references'),
            self::item(['class' => IwacInstance::CLASS_CHAPTER]),
            self::values([
                'bibo:authorList' => [['value' => 'Awa Traoré']],
                'dcterms:creator' => [['value' => 'Should Be Ignored']],
            ]),
            null
        );

        self::assertSame(['Awa Traoré'], $doc['creator_ss']);
    }

    public function testTheReferenceTypeComesFromTheResourceClass(): void
    {
        foreach (IwacInstance::REFERENCE_CLASS_LABELS as $classId => $label) {
            $doc = self::doc(
                $this->registry->get('references'),
                self::item(['class' => $classId]),
                self::values([]),
                null
            );
            self::assertSame('reference', $doc['type_s']);
            self::assertSame([$label], $doc['reference_type_ss']);
        }
    }

    public function testAChapterTakesItsBookTitleFromDctermsAlternative(): void
    {
        // IWAC's convention (verified live); isPartOf is the fallback for
        // records catalogued the other way.
        $doc = self::doc(
            $this->registry->get('references'),
            self::item(['class' => IwacInstance::CLASS_CHAPTER]),
            self::values([
                'dcterms:alternative' => [['value' => 'Le grand livre']],
                'dcterms:isPartOf' => [['value' => 'Ignored when alternative is set']],
            ]),
            null
        );

        self::assertSame('Le grand livre', $doc['book_title_s']);
    }

    public function testAChapterFallsBackToIsPartOfWhenAlternativeIsAbsent(): void
    {
        $doc = self::doc(
            $this->registry->get('references'),
            self::item(['class' => IwacInstance::CLASS_CHAPTER]),
            self::values(['dcterms:isPartOf' => [['value' => 'Le grand livre']]]),
            null
        );

        self::assertSame('Le grand livre', $doc['book_title_s']);
    }

    public function testNonChapterReferencesUseIsPartOfForTheContainerTitle(): void
    {
        $doc = self::doc(
            $this->registry->get('references'),
            self::item(['class' => 40]), // Livre
            self::values([
                'dcterms:alternative' => [['value' => 'A variant title, not a container']],
                'dcterms:isPartOf' => [['value' => 'The series']],
            ]),
            null
        );

        self::assertSame('The series', $doc['book_title_s']);
    }

    /**
     * @return list<array{0:string,1:string,2:string}>
     */
    public static function pageRangeCases(): array
    {
        return [
            ['185', '209', '185–209'],  // en dash, not hyphen
            ['185', '185', '185'],      // single page, not "185–185"
            ['185', '', '185'],
            ['', '209', '209'],
            ['', '', ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pageRangeCases')]
    public function testPageRangesAreFormattedForDisplay(
        string $start,
        string $end,
        string $expected
    ): void {
        $doc = self::doc(
            $this->registry->get('references'),
            self::item(['class' => IwacInstance::CLASS_CHAPTER]),
            self::values([
                'bibo:pageStart' => [['value' => $start]],
                'bibo:pageEnd' => [['value' => $end]],
            ]),
            null
        );

        if ($expected === '') {
            self::assertArrayNotHasKey('pages_s', $doc);
            return;
        }
        self::assertSame($expected, $doc['pages_s']);
    }

    public function testReferencesTakeTheirCountryFromTheReferencesItemSet(): void
    {
        $doc = self::doc(
            $this->registry->get('references'),
            self::item(['class' => IwacInstance::CLASS_CHAPTER, 'item_sets' => [2217]]),
            self::values([]),
            null
        );

        self::assertSame(["Côte d'Ivoire"], $doc['country_ss']);
    }

    public function testReferencesUseTheRealAbstractNotAnAiSummary(): void
    {
        $doc = self::doc(
            $this->registry->get('references'),
            self::item(['class' => IwacInstance::CLASS_CHAPTER]),
            self::values([
                'dcterms:abstract' => [['value' => 'A human-written abstract']],
                'bibo:shortDescription' => [['value' => 'An AI summary']],
            ]),
            null
        );

        self::assertSame('A human-written abstract', $doc['abstract']);
        self::assertArrayNotHasKey('abstract_ai', $doc);
    }
}
