<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Indexer;

use IwacSearch\Indexer\CountryResolver;
use IwacSearch\Indexer\EntityAuthority;
use IwacSearch\Indexer\Mapper\AbstractMapper;
use IwacSearch\Indexer\Mapper\ArticleMapper;
use IwacSearch\Indexer\Mapper\AudiovisualMapper;
use IwacSearch\Indexer\Mapper\DocumentMapper;
use IwacSearch\Indexer\Mapper\MapperRegistry;
use IwacSearch\Indexer\Mapper\PhotographMapper;
use IwacSearch\Indexer\Mapper\PublicationMapper;
use IwacSearch\Indexer\Mapper\ReferenceMapper;
use IwacSearch\Indexer\OmekaSourceReader;
use IwacSearch\Indexer\PropertyValues;
use IwacSearch\Indexer\SchemaLoader;
use IwacSearch\IwacInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * One fully catalogued record per content type, and the whole document it
 * becomes. MapperTest says why each rule exists; this says that every field
 * is still there: a mapper that stops emitting one fails here, where a
 * search surface would only have looked a little emptier.
 *
 * {@see testTheGoldenRecordsExerciseEverySchemaField()} keeps the records
 * full: a field added to data/schema.yaml has to appear in one of them.
 */
#[CoversClass(AbstractMapper::class)]
#[CoversClass(ArticleMapper::class)]
#[CoversClass(PublicationMapper::class)]
#[CoversClass(DocumentMapper::class)]
#[CoversClass(AudiovisualMapper::class)]
#[CoversClass(PhotographMapper::class)]
#[CoversClass(ReferenceMapper::class)]
final class GoldenDocumentTest extends TestCase
{
    /** Set 7 is private: it belongs in `item_sets`, never in a document. */
    private const PRIVATE_SET = 7;

    /** @return array{vrid:?int,value:?string,uri:?string,title:?string,vpub:bool} */
    private static function text(string $value, bool $public = true): array
    {
        return ['vrid' => null, 'value' => $value, 'uri' => null, 'title' => null, 'vpub' => $public];
    }

    /** @return array{vrid:?int,value:?string,uri:?string,title:?string,vpub:bool} */
    private static function uri(string $uri, ?string $label = null): array
    {
        return ['vrid' => null, 'value' => $label, 'uri' => $uri, 'title' => null, 'vpub' => true];
    }

    /** @return array{vrid:?int,value:?string,uri:?string,title:?string,vpub:bool} */
    private static function link(int $id, string $title): array
    {
        return ['vrid' => $id, 'value' => null, 'uri' => null, 'title' => $title, 'vpub' => true];
    }

    private static function authority(): EntityAuthority
    {
        $authority = new EntityAuthority();
        $add = new ReflectionMethod(EntityAuthority::class, 'addRecord');
        $records = [
            [1, 'Idrissa Semdé', IwacInstance::CLASS_PERSON, [], ['El Hadj Semdé']],
            [2, 'Communauté musulmane', IwacInstance::CLASS_ORGANISATION, [], []],
            [3, 'Ouagadougou', IwacInstance::CLASS_PLACE, [], []],
            [4, 'Tabaski 1995', IwacInstance::CLASS_EVENT, [], []],
            [5, 'Pèlerinage', IwacInstance::CLASS_AUTHORITY_FILE, [], ['Hajj']],
            // A publisher or a byline: in the entity collection, never a facet.
            [6, 'Sidwaya', IwacInstance::CLASS_AUTHORITY_FILE, [IwacInstance::SET_NOTICES_AUTORITE], []],
            [8, 'Awa Traoré', IwacInstance::CLASS_PERSON, [], []],
            [9, 'Jean Dupont', IwacInstance::CLASS_PERSON, [], []],
        ];
        foreach ($records as [$id, $title, $class, $sets, $aliases]) {
            $add->invoke(
                $authority,
                ['id' => $id, 'title' => $title, 'is_public' => true, 'class' => $class, 'template' => null, 'item_sets' => $sets, 'public_item_sets' => $sets],
                PropertyValues::fromRows(['dcterms:alternative' => array_map(self::text(...), $aliases)]),
                null,
            );
        }
        // Nothing to load: marks the cache usable without a reader.
        $authority->ensureLoaded((new ReflectionClass(OmekaSourceReader::class))->newInstanceWithoutConstructor(), []);
        return $authority;
    }

    /** @return array<string, list<array{vrid:?int,value:?string,uri:?string,title:?string,vpub:bool}>> */
    private static function subjects(): array
    {
        return [
            'dcterms:subject' => [
                self::link(1, 'Idrissa Semdé'), self::link(2, 'Communauté musulmane'),
                self::link(4, 'Tabaski 1995'), self::link(5, 'Pèlerinage'), self::text('Laïcité'),
            ],
            'dcterms:spatial' => [self::link(3, 'Ouagadougou')],
        ];
    }

    /** What {@see subjects()} becomes. */
    private const SUBJECT_FIELDS = [
        'persons_ss' => ['Idrissa Semdé'],
        'organisations_ss' => ['Communauté musulmane'],
        'events_ss' => ['Tabaski 1995'],
        'topics_ss' => ['Pèlerinage'],
        'places_ss' => ['Ouagadougou'],
        'entity_ids' => [1, 2, 4, 5, 3],
        'entity_aliases_txt' => ['El Hadj Semdé', 'Hajj'],
        'subjects_ss' => ['Idrissa Semdé', 'Communauté musulmane', 'Tabaski 1995', 'Pèlerinage', 'Laïcité'],
    ];

    /**
     * @return array<string, array{
     *     string,
     *     array{id:int,title:string,is_public:bool,class:int,template:?int,item_sets:list<int>,public_item_sets:list<int>},
     *     array<string, list<array{vrid:?int,value:?string,uri:?string,title:?string,vpub:bool}>>,
     *     array<string, mixed>
     * }>
     */
    public static function records(): array
    {
        $sentiment = $sentimentFields = [];
        foreach (
            [
                'gpt56Luna' => 'gpt_5_6_luna', 'mistralSmall2603' => 'mistral_small_2603',
                'deepseekV4Flash0731' => 'deepseek_v4_flash_0731', 'gemma431bIt' => 'gemma_4_31b_it',
                'qwen3827b' => 'qwen3_8_27b', 'claudeHaiku55' => 'claude_haiku_5_5',
            ] as $model => $field
        ) {
            $sentiment["iwac:{$model}Centralite"] = [self::link(70, "Central {$field}")];
            $sentiment["iwac:{$model}Polarite"] = [self::link(71, "Positif {$field}")];
            $sentiment["iwac:{$model}SubjectiviteScore"] = [self::link(72, 'Plutôt objectif')];
            $sentimentFields["{$field}_centralite_ss"] = ["Central {$field}"];
            $sentimentFields["{$field}_polarite_ss"] = ["Positif {$field}"];
            $sentimentFields["{$field}_subjectivite"] = 2.0;
        }

        return [
            'articles' => [
                'articles',
                ['id' => 101, 'title' => 'Le hadj 1995', 'is_public' => true, 'class' => 36, 'template' => 8, 'item_sets' => [self::PRIVATE_SET, 2200], 'public_item_sets' => [2200]],
                [
                    'dcterms:identifier' => [
                        self::uri('https://www.wikidata.org/entity/Q42', 'Q42'),
                        self::text('iwac-article-0000101'),
                    ],
                    'dcterms:alternative' => [self::text('Pèlerinage à La Mecque')],
                    'dcterms:creator' => [self::link(8, 'Awa Traoré')],
                    'dcterms:language' => [self::text('Français')],
                    'dcterms:publisher' => [self::link(6, 'Sidwaya')],
                    'dcterms:date' => [self::text('1995-05-12')],
                    'fabio:hasURL' => [self::uri('https://sidwaya.example/hadj', 'Lire en ligne')],
                    'bibo:content' => [self::text('Les pèlerins sont partis.')],
                    'bibo:shortDescription' => [self::text('Un résumé.')],
                    ...self::subjects(),
                    ...$sentiment,
                ],
                [
                    'id' => '101', 'type_s' => 'article', 'title' => 'Le hadj 1995', 'title_txt' => 'Le hadj 1995',
                    'is_public' => true, 'omeka_url' => 'https://islam.zmo.de/s/afrique_ouest/item/101',
                    'item_set_ids' => [2200],
                    'identifier' => 'iwac-article-0000101', 'wikidata_id' => 'Q42',
                    'alt_title_txt' => ['Pèlerinage à La Mecque'],
                    'thumbnail_url' => '/files/medium/a.jpg', 'iiif_manifest' => 'https://islam.zmo.de/iiif/3/101/manifest',
                    'source_url' => 'https://sidwaya.example/hadj',
                    'creator_ss' => ['Awa Traoré'], 'creator_sort' => 'traore awa', 'author_entity_ids' => [8],
                    'language_ss' => ['Français'], 'newspaper_ss' => ['Sidwaya'], 'country_ss' => ['Burkina Faso'],
                    'date' => 800236800, 'date_precision_s' => 'day', 'pub_year' => 1995, 'date_decade_ss' => ['1990s'],
                    'has_fulltext' => true, 'ocr_text' => 'Les pèlerins sont partis.', 'nb_words' => 4,
                    'abstract' => 'Un résumé.', 'abstract_ai' => true,
                    ...self::SUBJECT_FIELDS,
                    ...$sentimentFields,
                ],
            ],
            'publications' => [
                'publications',
                ['id' => 102, 'title' => 'Islam Hebdo n° 3', 'is_public' => true, 'class' => 60, 'template' => 21, 'item_sets' => [2201], 'public_item_sets' => [2201]],
                [
                    'dcterms:identifier' => [self::text('iwac-issue-0000102')],
                    'dcterms:creator' => [self::link(8, 'Awa Traoré')],
                    'dcterms:language' => [self::text('Français'), self::text('Arabe')],
                    'dcterms:publisher' => [self::text('Islam Hebdo')],
                    'dcterms:date' => [self::text('2003-04')],
                    'bibo:content' => [self::text('Texte restreint', false)],
                    'dcterms:tableOfContents' => [self::text('p. 1 : Éditorial'), self::text('p. 2 : Zakat')],
                    ...self::subjects(),
                ],
                [
                    'id' => '102', 'type_s' => 'publication', 'title' => 'Islam Hebdo n° 3', 'title_txt' => 'Islam Hebdo n° 3',
                    'is_public' => true, 'omeka_url' => 'https://islam.zmo.de/s/afrique_ouest/item/102',
                    'item_set_ids' => [2201], 'identifier' => 'iwac-issue-0000102',
                    'thumbnail_url' => '/files/medium/a.jpg', 'iiif_manifest' => 'https://islam.zmo.de/iiif/3/102/manifest',
                    'creator_ss' => ['Awa Traoré'], 'creator_sort' => 'traore awa', 'author_entity_ids' => [8],
                    'language_ss' => ['Français', 'Arabe'], 'newspaper_ss' => ['Islam Hebdo'], 'country_ss' => ['Bénin'],
                    'date' => 1049155200, 'date_precision_s' => 'month', 'pub_year' => 2003, 'date_decade_ss' => ['2000s'],
                    'has_fulltext' => false, 'ocr_text' => 'Texte restreint', 'nb_words' => 2,
                    'toc_txt' => "p. 1 : Éditorial\n\np. 2 : Zakat",
                    'abstract' => "p. 1 : Éditorial\n\np. 2 : Zakat", 'abstract_ai' => true,
                    ...self::SUBJECT_FIELDS,
                ],
            ],
            'documents' => [
                'documents',
                // The country comes from a set a visitor may not know about.
                ['id' => 103, 'title' => 'Communiqué', 'is_public' => false, 'class' => 49, 'template' => 9, 'item_sets' => [26327], 'public_item_sets' => []],
                [
                    'dcterms:identifier' => [self::text('iwac-document-0000103')],
                    'dcterms:creator' => [self::link(2, 'Communauté musulmane')],
                    'dcterms:language' => [self::text('Français')],
                    'dcterms:publisher' => [self::text('Ronéotypé')],
                    'dcterms:date' => [self::text('1987')],
                    'bibo:content' => [self::text('Appel aux fidèles')],
                    'dcterms:description' => [self::text('Une feuille.')],
                    ...self::subjects(),
                ],
                [
                    'id' => '103', 'type_s' => 'document', 'title' => 'Communiqué', 'title_txt' => 'Communiqué',
                    'is_public' => false, 'omeka_url' => 'https://islam.zmo.de/s/afrique_ouest/item/103',
                    'identifier' => 'iwac-document-0000103',
                    'thumbnail_url' => '/files/medium/a.jpg', 'iiif_manifest' => 'https://islam.zmo.de/iiif/3/103/manifest',
                    'creator_ss' => ['Communauté musulmane'], 'creator_sort' => 'musulmane communaute', 'author_entity_ids' => [2],
                    'language_ss' => ['Français'], 'newspaper_ss' => ['Ronéotypé'], 'country_ss' => ['Togo'],
                    'date' => 536457600, 'date_precision_s' => 'year', 'pub_year' => 1987, 'date_decade_ss' => ['1980s'],
                    'has_fulltext' => true, 'ocr_text' => 'Appel aux fidèles', 'nb_words' => 3,
                    'abstract' => 'Une feuille.',
                    ...self::SUBJECT_FIELDS,
                ],
            ],
            'audiovisual' => [
                'audiovisual',
                ['id' => 104, 'title' => 'Sermon', 'is_public' => true, 'class' => 38, 'template' => 23, 'item_sets' => [108260], 'public_item_sets' => [108260]],
                [
                    'dcterms:identifier' => [self::text('iwac-video-0000104')],
                    'dcterms:creator' => [self::link(8, 'Awa Traoré')],
                    'dcterms:language' => [self::text('Mooré')],
                    // Linked, so the channel counts as an occurrence.
                    'dcterms:publisher' => [self::link(2, 'CERFI')],
                    'dcterms:date' => [self::text('2021-01-02')],
                    'dcterms:type' => [self::link(80, 'Enregistrement vidéo')],
                    'dcterms:medium' => [self::link(81, 'Vidéo sur le web')],
                    'dcterms:extent' => [self::text('PT5M32S')],
                    'dcterms:rights' => [self::uri('http://rightsstatements.org/vocab/InC/1.0/', 'In Copyright')],
                    'fabio:hasURL' => [self::uri('https://www.youtube.com/watch?v=abc', 'YouTube')],
                    'bibo:content' => [self::text('Transcription')],
                    'dcterms:description' => [self::text('Une vidéo.')],
                    ...self::subjects(),
                ],
                [
                    'id' => '104', 'type_s' => 'audiovisual', 'title' => 'Sermon', 'title_txt' => 'Sermon',
                    'is_public' => true, 'omeka_url' => 'https://islam.zmo.de/s/afrique_ouest/item/104',
                    'item_set_ids' => [108260], 'identifier' => 'iwac-video-0000104',
                    'thumbnail_url' => '/files/medium/a.jpg', // and no manifest: a web video has no file
                    'source_url' => 'https://www.youtube.com/watch?v=abc',
                    'creator_ss' => ['Awa Traoré'], 'creator_sort' => 'traore awa', 'author_entity_ids' => [8],
                    'language_ss' => ['Mooré'], 'channel_ss' => ['CERFI'], 'publisher_entity_ids' => [2], 'country_ss' => ['Burkina Faso'],
                    'date' => 1609545600, 'date_precision_s' => 'day', 'pub_year' => 2021, 'date_decade_ss' => ['2020s'],
                    'has_fulltext' => true, 'ocr_text' => 'Transcription', 'nb_words' => 1,
                    'media_kind_s' => 'video', 'media_platform_s' => 'youtube', 'duration_seconds' => 332, 'rights_s' => 'In Copyright',
                    'abstract' => 'Une vidéo.',
                    ...self::SUBJECT_FIELDS,
                ],
            ],
            'photographs' => [
                'photographs',
                ['id' => 105, 'title' => 'Mosquée', 'is_public' => true, 'class' => 58, 'template' => 15, 'item_sets' => [2216], 'public_item_sets' => [2216]],
                [
                    'dcterms:identifier' => [self::text('iwac-image-0000105')],
                    'dcterms:creator' => [self::link(9, 'Jean Dupont')],
                    'dcterms:date' => [self::text('2015')],
                    'dcterms:description' => [self::text('La façade.')],
                    ...self::subjects(),
                ],
                [
                    'id' => '105', 'type_s' => 'photograph', 'title' => 'Mosquée', 'title_txt' => 'Mosquée',
                    'is_public' => true, 'omeka_url' => 'https://islam.zmo.de/s/afrique_ouest/item/105',
                    'item_set_ids' => [2216], 'identifier' => 'iwac-image-0000105',
                    'thumbnail_url' => '/files/medium/a.jpg', 'iiif_manifest' => 'https://islam.zmo.de/iiif/3/105/manifest',
                    'creator_ss' => ['Jean Dupont'], 'creator_sort' => 'dupont jean', 'author_entity_ids' => [9],
                    'country_ss' => ["Côte d'Ivoire"],
                    'date' => 1420070400, 'date_precision_s' => 'year', 'pub_year' => 2015, 'date_decade_ss' => ['2010s'],
                    'has_fulltext' => false, 'abstract' => 'La façade.',
                    ...self::SUBJECT_FIELDS,
                ],
            ],
            'references' => [
                'references',
                ['id' => 106, 'title' => 'Islam et presse', 'is_public' => true, 'class' => 43, 'template' => 7, 'item_sets' => [2193], 'public_item_sets' => [2193]],
                [
                    'dcterms:identifier' => [
                        self::uri('https://openalex.org/W123', 'W123'),
                        self::text('iwac-reference-0000106'),
                    ],
                    'dcterms:alternative' => [self::text('Religions au Bénin')],
                    'bibo:authorList' => [self::link(8, 'Awa Traoré')],
                    'bibo:editorList' => [self::link(9, 'Jean Dupont')],
                    'dcterms:language' => [self::text('Français')],
                    'dcterms:publisher' => [self::link(6, 'Karthala')],
                    'dcterms:date' => [self::text('2010')],
                    'fabio:hasURL' => [self::text('https://hal.example/106')],
                    'bibo:doi' => [self::uri('https://doi.org/10.1000/182', 'DOI')],
                    'bibo:volume' => [self::text('12')],
                    'bibo:issue' => [self::text('3')],
                    'bibo:pageStart' => [self::text('185')],
                    'bibo:pageEnd' => [self::text('209')],
                    'bibo:edition' => [self::text('2e éd.')],
                    'dcterms:abstract' => [self::text('Un vrai résumé.')],
                    ...self::subjects(),
                ],
                [
                    'id' => '106', 'type_s' => 'reference', 'title' => 'Islam et presse', 'title_txt' => 'Islam et presse',
                    'is_public' => true, 'omeka_url' => 'https://islam.zmo.de/s/afrique_ouest/item/106',
                    'item_set_ids' => [2193], 'identifier' => 'iwac-reference-0000106', 'openalex_id' => 'W123',
                    'alt_title_txt' => ['Religions au Bénin'],
                    'thumbnail_url' => '/files/medium/a.jpg', 'iiif_manifest' => 'https://islam.zmo.de/iiif/3/106/manifest',
                    'source_url' => 'https://hal.example/106', 'doi' => '10.1000/182',
                    'creator_ss' => ['Awa Traoré'], 'creator_sort' => 'traore awa', 'editor_ss' => ['Jean Dupont'],
                    'author_entity_ids' => [8, 9], 'publisher_entity_ids' => [6],
                    'language_ss' => ['Français'], 'country_ss' => ['Bénin'], 'reference_type_ss' => ['Chapitre'],
                    'publisher_s' => 'Karthala', 'book_title_s' => 'Religions au Bénin', 'edition_s' => '2e éd.',
                    'volume_s' => '12', 'issue_s' => '3', 'pages_s' => '185–209',
                    'abstract' => 'Un vrai résumé.',
                    'date' => 1262304000, 'date_precision_s' => 'year', 'pub_year' => 2010, 'date_decade_ss' => ['2010s'],
                    ...self::SUBJECT_FIELDS,
                ],
            ],
        ];
    }

    /**
     * @param array{id:int,title:string,is_public:bool,class:int,template:?int,item_sets:list<int>,public_item_sets:list<int>} $item
     * @param array<string, list<array{vrid:?int,value:?string,uri:?string,title:?string,vpub:bool}>> $values
     * @param array<string, mixed> $expected
     */
    #[DataProvider('records')]
    public function testAFullRecordBecomesExactlyThisDocument(string $subset, array $item, array $values, array $expected): void
    {
        $mapper = MapperRegistry::default(
            self::authority(),
            new CountryResolver(dirname(__DIR__, 3) . '/data/newspaper-countries.json')
        )->get($subset);
        self::assertContains($item['class'], $mapper->classIds());
        // Every value given must be one the reader would load for this mapper,
        // or the document below could never be produced from the catalog.
        self::assertSame([], array_values(array_diff(array_keys($values), $mapper->readTerms())));

        $doc = $mapper->map($item, PropertyValues::fromRows($values), '/files/medium/a.jpg');

        self::assertNotNull($doc);
        ksort($doc);
        ksort($expected);
        self::assertSame($expected, $doc);
    }

    public function testTheGoldenRecordsExerciseEverySchemaField(): void
    {
        $emitted = [];
        foreach (self::records() as [, , , $expected]) {
            $emitted += $expected;
        }
        $schema = (new SchemaLoader(dirname(__DIR__, 3) . '/data/schema.yaml'))->loadForReindex();
        // Typesense computes the embedding from the other fields.
        $declared = array_diff(array_column($schema['fields'], 'name'), ['embedding']);

        self::assertSame([], array_values(array_diff($declared, array_keys($emitted))), 'a schema field no golden record carries');
        self::assertSame([], array_values(array_diff(array_keys($emitted), $declared)), 'a document field the schema does not declare');
    }
}
