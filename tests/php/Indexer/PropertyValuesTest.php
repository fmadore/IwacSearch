<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Indexer;

use IwacSearch\Indexer\PropertyValues;
use IwacSearch\IwacInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The value-extraction primitives every mapper builds on. Omeka stores a
 * value three ways at once (literal / uri / linked resource), so "which one
 * is THE value" differs per field — and getting it wrong produces a document
 * that indexes fine and is simply missing or wrong in search results.
 */
#[CoversClass(PropertyValues::class)]
final class PropertyValuesTest extends TestCase
{
    /**
     * @param array{vrid?:?int,value?:?string,uri?:?string,title?:?string,vpub?:bool} $row
     * @return array{vrid:?int,value:?string,uri:?string,title:?string,vpub:bool}
     */
    private static function row(array $row): array
    {
        return $row + ['vrid' => null, 'value' => null, 'uri' => null, 'title' => null, 'vpub' => true];
    }

    public function testDisplaysPrefersTheLinkedTitleOverTheLiteral(): void
    {
        $v = PropertyValues::fromRows(['dcterms:subject' => [
            self::row(['vrid' => 7, 'title' => 'Islam', 'value' => 'ignored']),
            self::row(['value' => 'Tabaski']),
        ]]);

        self::assertSame(['Islam', 'Tabaski'], $v->displays('dcterms:subject'));
    }

    public function testDisplaysTrimsDedupesAndPreservesOrder(): void
    {
        $v = PropertyValues::fromRows(['dcterms:creator' => [
            self::row(['value' => '  Awa Traoré ']),
            self::row(['value' => 'Jean Dupont']),
            self::row(['value' => 'Awa Traoré']),
        ]]);

        self::assertSame(['Awa Traoré', 'Jean Dupont'], $v->displays('dcterms:creator'));
    }

    public function testDisplaysSkipsBlankValues(): void
    {
        $v = PropertyValues::fromRows(['dcterms:creator' => [
            self::row(['value' => '   ']),
            self::row(['title' => '']),
            self::row(['value' => 'Awa']),
        ]]);

        self::assertSame(['Awa'], $v->displays('dcterms:creator'));
    }

    public function testLiteralsIgnoreLinkedResourceTitles(): void
    {
        $v = PropertyValues::fromRows(['dcterms:alternative' => [
            self::row(['vrid' => 7, 'title' => 'A linked title']),
            self::row(['value' => 'A literal']),
        ]]);

        self::assertSame(['A literal'], $v->literals('dcterms:alternative'));
    }

    public function testPublicLiteralsExcludePrivateValues(): void
    {
        $v = PropertyValues::fromRows(['dcterms:description' => [
            self::row(['value' => 'private note', 'vpub' => false]),
            self::row(['value' => 'public description']),
        ]]);

        self::assertSame(
            ['private note', 'public description'],
            $v->literals('dcterms:description')
        );
        self::assertSame(['public description'], $v->publicLiterals('dcterms:description'));
        self::assertSame('public description', $v->firstPublicLiteral('dcterms:description'));
    }

    public function testFirstScalarFallsBackToTheUriButFirstLiteralDoesNot(): void
    {
        // dcterms:identifier is catalogued both ways; a URI identifier must
        // still reach the document.
        $v = PropertyValues::fromRows(['dcterms:identifier' => [
            self::row(['uri' => 'https://example.org/x']),
        ]]);

        self::assertSame('https://example.org/x', $v->firstScalar('dcterms:identifier'));
        self::assertSame('', $v->firstLiteral('dcterms:identifier'));
    }

    public function testFirstScalarPrefersTheLiteralWhenBothArePresent(): void
    {
        $v = PropertyValues::fromRows(['dcterms:date' => [
            self::row(['value' => '1994-03', 'uri' => 'https://example.org/1994']),
        ]]);

        self::assertSame('1994-03', $v->firstScalar('dcterms:date'));
    }

    public function testFirstScalarMatchingSkipsValuesThatDoNotMatch(): void
    {
        $v = PropertyValues::fromRows(['dcterms:identifier' => [
            self::row(['uri' => 'https://www.wikidata.org/wiki/Q216920', 'value' => 'Q216920']),
            self::row(['uri' => 'https://orcid.org/0000-0002-4340-465X', 'value' => '0000-0002-4340-465X']),
            self::row(['value' => ' iwac-index-0000001 ']),
            self::row(['value' => 'iwac-index-0000002']),
        ]]);

        self::assertSame('iwac-index-0000001', $v->firstScalarMatching('dcterms:identifier', IwacInstance::IDENTIFIER_PATTERN));
        self::assertSame('', $v->firstScalarMatching('dcterms:identifier', '/^nothing$/'));
        self::assertSame('', $v->firstScalarMatching('bibo:doi', IwacInstance::IDENTIFIER_PATTERN));
    }

    public function testUrisReturnTheAddressesNotTheirLabels(): void
    {
        // A URI value's label lands in `value` — what literals() would read.
        $v = PropertyValues::fromRows(['dcterms:identifier' => [
            self::row(['uri' => 'https://www.wikidata.org/wiki/Q216920', 'value' => 'Q216920']),
            self::row(['value' => 'iwac-index-0000001']),
            self::row(['uri' => 'https://www.wikidata.org/wiki/Q216920']),
        ]]);

        self::assertSame(['https://www.wikidata.org/wiki/Q216920'], $v->uris('dcterms:identifier'));
        self::assertSame([], $v->uris('bibo:doi'));
    }

    public function testLinkedIdsReturnOnlyResourceTargetsAndKeepRepeats(): void
    {
        // Not deduped on purpose: a repeated link is a repeated occurrence,
        // and EntityOccurrences counts them.
        $v = PropertyValues::fromRows(['dcterms:subject' => [
            self::row(['vrid' => 11]),
            self::row(['value' => 'a literal, not a link']),
            self::row(['vrid' => 11]),
            self::row(['vrid' => 12]),
        ]]);

        self::assertSame([11, 11, 12], $v->linkedIds('dcterms:subject'));
    }

    public function testRowsExposeValueLevelVisibility(): void
    {
        // has_fulltext reads `vpub` to tell "OCR exists" from "OCR is
        // publicly readable" — the one consumer that needs raw rows.
        $v = PropertyValues::fromRows(['bibo:content' => [
            self::row(['value' => 'restricted OCR', 'vpub' => false]),
        ]]);

        self::assertFalse($v->rows('bibo:content')[0]['vpub']);
    }

    public function testMissingTermsYieldEmptyResultsRatherThanErrors(): void
    {
        $v = PropertyValues::none();

        self::assertSame([], $v->displays('dcterms:subject'));
        self::assertSame([], $v->literals('dcterms:subject'));
        self::assertSame([], $v->publicLiterals('dcterms:subject'));
        self::assertSame([], $v->linkedIds('dcterms:subject'));
        self::assertSame([], $v->rows('dcterms:subject'));
        self::assertSame('', $v->firstDisplay('dcterms:subject'));
        self::assertSame('', $v->firstLiteral('dcterms:subject'));
        self::assertSame('', $v->firstPublicLiteral('dcterms:subject'));
        self::assertSame('', $v->firstScalar('dcterms:subject'));
    }

    public function testAWebUrlIsAnAddressWhicheverWayItWasCatalogued(): void
    {
        $url = static fn (array ...$rows): string => PropertyValues::fromRows(['fabio:hasURL' => array_map(self::row(...), array_values($rows))])->firstWebUrl('fabio:hasURL');

        self::assertSame('https://a.example/1', $url(['uri' => 'https://a.example/1', 'value' => 'Lire en ligne']));
        self::assertSame('http://a.example/2', $url(['value' => ' http://a.example/2 ']));
        // The URI value wins over a literal catalogued before it.
        self::assertSame('https://a.example/3', $url(['value' => 'https://b.example'], ['uri' => 'https://a.example/3']));
        // Nothing that could not be opened, or that a browser would run.
        self::assertSame('https://b.example', $url(['uri' => 'urn:isbn:123'], ['value' => 'https://b.example']));
        self::assertSame('', $url(['uri' => 'javascript:alert(1)', 'value' => 'www.example.org']));
        self::assertSame('', $url(['value' => 'https:///nohost']));
        self::assertSame('', $url());
    }
}
