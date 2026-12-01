<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Search;

use IwacSearch\Browse\FacetCatalog;
use IwacSearch\Search\ItemSetSurface;
use IwacSearch\Search\PresetCatalog;
use IwacSearch\Search\SearchDefaults;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An item set's page lists the set through Typesense only when the index can
 * stand in for core: the authority sets live in the entity collection, which
 * carries no item_set_ids, and a signed-in editor's count includes private
 * items the public key never returns. Both must keep core's ledger.
 */
#[CoversClass(ItemSetSurface::class)]
final class ItemSetSurfaceTest extends TestCase
{
    public function testTheScopeIsTheSetsMembership(): void
    {
        self::assertSame('item_set_ids:=[2200]', ItemSetSurface::lockedFilter(2200));
    }

    public function testTheBootstrapIsAFullContentSurfaceUnderItsOwnPrefix(): void
    {
        $bootstrap = ItemSetSurface::bootstrap(2200, 'iwac_current', 'iwac_index_current');

        self::assertSame('set', $bootstrap['block_id'], 'the URL state lives under bset.');
        self::assertSame('full', $bootstrap['mode']);
        self::assertSame(PresetCatalog::CARD_CONTENT, $bootstrap['card']);
        self::assertSame('iwac_current', $bootstrap['collection_alias']);
        self::assertSame('item_set_ids:=[2200]', $bootstrap['locked_filters']);
        self::assertSame(SearchDefaults::CONTENT_PROMINENT_FACETS, $bootstrap['prominent_facets']);
        self::assertTrue(FacetCatalog::isValidSortFor(PresetCatalog::CARD_CONTENT, $bootstrap['default_sort']));
        self::assertSame(ItemSetSurface::RESULTS_PER_PAGE, $bootstrap['results_per_page']);
        self::assertArrayNotHasKey('diversify_tag', $bootstrap, 'a curated scope keeps raw order');
    }

    /**
     * @param list<array{value: string, count: int}> $counts
     * @return array{field_name: string, counts: list<array{value: string, count: int}>}
     */
    private static function facet(string $field, array $counts): array
    {
        return ['field_name' => $field, 'counts' => $counts];
    }

    public function testANewspaperSetDropsTheFacetsThatCannotNarrowIt(): void
    {
        // Set 2201, Le Pays: 400 articles, one newspaper, one country, no channel.
        $kept = ItemSetSurface::narrowingFacets(
            ['type_s', 'country_ss', 'newspaper_ss', 'channel_ss', 'persons_ss', 'topics_ss'],
            [
                self::facet('type_s', [['value' => 'article', 'count' => 400]]),
                self::facet('country_ss', [['value' => 'Burkina Faso', 'count' => 400]]),
                self::facet('newspaper_ss', [['value' => 'Le Pays', 'count' => 400]]),
                self::facet('channel_ss', []),
                self::facet('persons_ss', [['value' => 'A', 'count' => 30], ['value' => 'B', 'count' => 12]]),
                self::facet('topics_ss', [['value' => 'Ramadan', 'count' => 40], ['value' => 'Hadj', 'count' => 9]]),
            ],
            400,
        );

        self::assertSame(['persons_ss', 'topics_ss'], $kept);
    }

    public function testOneValueThatOnlyPartOfTheSetCarriesStillNarrows(): void
    {
        $kept = ItemSetSurface::narrowingFacets(
            ['persons_ss', 'has_fulltext'],
            [
                self::facet('persons_ss', [['value' => 'A', 'count' => 3]]),
                self::facet('has_fulltext', [['value' => 'true', 'count' => 120]]),
            ],
            120,
        );

        self::assertSame(['persons_ss'], $kept, 'full text on every item narrows nothing');
    }

    public function testAFacetTheResponseIsSilentAboutIsKept(): void
    {
        self::assertSame(['type_s', 'topics_ss'], ItemSetSurface::narrowingFacets(['type_s', 'topics_ss'], [], 25));
        self::assertSame(
            ['topics_ss'],
            ItemSetSurface::narrowingFacets(['topics_ss'], [['field_name' => 'topics_ss']], 25),
            'a malformed entry is no evidence either',
        );
    }

    public function testTheSnapshotKeepsOnlyTheKeptFacetsCounts(): void
    {
        $response = [
            'found' => 400,
            'facet_counts' => [
                self::facet('newspaper_ss', [['value' => 'Le Pays', 'count' => 400]]),
                self::facet('topics_ss', [['value' => 'Ramadan', 'count' => 40]]),
            ],
        ];

        $pruned = ItemSetSurface::withFacetCounts($response, ['topics_ss']);

        self::assertSame([self::facet('topics_ss', [['value' => 'Ramadan', 'count' => 40]])], $pruned['facet_counts']);
        self::assertSame(400, $pruned['found']);
        self::assertSame(['found' => 1], ItemSetSurface::withFacetCounts(['found' => 1], []), 'no facet_counts, nothing to prune');
    }

    public function testTheIndexCoversASetItHoldsWhole(): void
    {
        self::assertTrue(ItemSetSurface::covers(1234, 1234));
        self::assertTrue(ItemSetSurface::covers(1240, 1234), 'an index a moment behind a removal still covers');
        self::assertTrue(ItemSetSurface::covers(980, 1000), "the incremental indexer's lag is tolerated");
    }

    public function testASetTheIndexDoesNotHoldKeepsCoresListing(): void
    {
        self::assertFalse(ItemSetSurface::covers(null, 1000), 'Typesense did not answer');
        self::assertFalse(ItemSetSurface::covers(0, 244), 'an authority set: no content carries its id');
        self::assertFalse(ItemSetSurface::covers(979, 1000), 'a class the index does not carry');
        self::assertFalse(ItemSetSurface::covers(40, 47), "an editor's count includes private items");
        self::assertFalse(ItemSetSurface::covers(3, 0), 'an empty set has nothing to search');

        // Signed in: core's count holds the private items the index never
        // will, so the slack is off. 99 of 100 is one private item hidden.
        self::assertFalse(ItemSetSurface::covers(99, 100, true), 'one private item a signed-in editor may see');
        self::assertTrue(ItemSetSurface::covers(100, 100, true));
        self::assertTrue(ItemSetSurface::covers(99, 100), 'anonymous: the same count is lag, and covers');
    }
}
