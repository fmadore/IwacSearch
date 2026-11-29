<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Indexer;

use IwacSearch\Indexer\EntityAuthority;
use IwacSearch\Indexer\OmekaSourceReader;
use IwacSearch\Indexer\PropertyValues;
use IwacSearch\IwacInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * resolve() turns a content item's linked authorities into its entity facets.
 * The authority cache is filled from MySQL, which this suite has no driver
 * for, so records go in through the same private hook build() uses.
 */
#[CoversClass(EntityAuthority::class)]
final class EntityAuthorityResolveTest extends TestCase
{
    private static function authority(): EntityAuthority
    {
        $authority = new EntityAuthority();
        $add = new ReflectionMethod(EntityAuthority::class, 'addRecord');
        $records = [
            [1, 'Ousmane Madani Haïdara', ['Haïdara']],
            // No public title: OmekaSourceReader yields '' for it.
            [2, '', ['Chérif Ousmane']],
        ];
        foreach ($records as [$id, $title, $aliases]) {
            $add->invoke(
                $authority,
                ['id' => $id, 'title' => $title, 'is_public' => true, 'class' => IwacInstance::CLASS_PERSON, 'template' => null, 'item_sets' => []],
                PropertyValues::fromRows(['dcterms:alternative' => array_map(
                    static fn(string $alias): array => ['vrid' => null, 'value' => $alias, 'uri' => null, 'title' => null, 'vpub' => true],
                    $aliases,
                )]),
                null,
            );
        }
        // Nothing to load: marks the cache usable without a reader.
        $authority->ensureLoaded(
            (new ReflectionClass(OmekaSourceReader::class))->newInstanceWithoutConstructor(),
            [],
        );
        return $authority;
    }

    public function testAnUntitledAuthorityAddsNoEmptyFacetValue(): void
    {
        $out = self::authority()->resolve([1, 2]);

        self::assertSame(['Ousmane Madani Haïdara'], $out['persons_ss'] ?? null);
        // Still a linked entity: its id and aliases keep counting.
        self::assertSame([1, 2], $out['entity_ids'] ?? null);
        self::assertSame(['Haïdara', 'Chérif Ousmane'], $out['entity_aliases_txt'] ?? null);
    }

    public function testOnlyUntitledLinksLeaveTheFacetAbsent(): void
    {
        $out = self::authority()->resolve([2]);

        self::assertArrayNotHasKey('persons_ss', $out);
        self::assertSame([2], $out['entity_ids'] ?? null);
    }
}
