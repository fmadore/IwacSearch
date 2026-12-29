<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Site;

use IwacSearch\Search\PresetCatalog;
use IwacSearch\Site\BlockLayout\BlockSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The page block's stored data: what a save keeps (normalise(), applied by
 * IwacSearchBlock::onHydrate()) and what a render asks Typesense for
 * (resolve(), read by IwacSearchBlock::render()).
 *
 * The pair is the contract. A rule applied on save only leaves every block
 * saved before it misbehaving at render time; a rule applied on render only
 * leaves invalid state in `site_page_block.data`.
 */
#[CoversClass(BlockSettings::class)]
final class BlockSettingsTest extends TestCase
{
    // ── normalise(): what a save keeps ───────────────────────────────────

    public function testAnEmptyBlockSavesAsTheDocumentedDefaults(): void
    {
        $data = BlockSettings::normalise(null);

        self::assertSame(PresetCatalog::CUSTOM, $data['preset']);
        self::assertSame([], $data['prominent_facets']);
        self::assertSame([], $data['filter_values']);
        self::assertSame(10, $data['results_per_page']);
        self::assertSame('full', $data['mode']);
        self::assertSame('', $data['default_sort']);
    }

    public function testUnknownCatalogValuesDegradeRatherThanPersist(): void
    {
        $data = BlockSettings::normalise([
            'preset'           => 'a-renamed-preset',
            'mode'             => 'sideways',
            'default_sort'     => 'nonsense:desc',
            'results_per_page' => 500,
            'prominent_facets' => ['country_ss', 'not_a_field', 'country_ss', 42],
        ]);

        self::assertSame(PresetCatalog::CUSTOM, $data['preset']);
        self::assertSame('full', $data['mode']);
        self::assertSame('', $data['default_sort']);
        self::assertSame(50, $data['results_per_page']);
        self::assertSame(['country_ss'], $data['prominent_facets']);
    }

    /** A block saved as " " before this rule rendered an empty heading. */
    public function testATitleOfSpacesIsNoTitle(): void
    {
        self::assertSame('', BlockSettings::title(['title' => "  \n"]));
        self::assertSame('Latest', BlockSettings::normalise(['title' => ' Latest '])['title']);
        self::assertSame('', BlockSettings::normalise([])['title']);
    }

    public function testKeysItDoesNotOwnPassThrough(): void
    {
        $data = BlockSettings::normalise(['locked_filters' => 'type_s:=article']);

        self::assertSame('type_s:=article', $data['locked_filters']);
    }

    public function testAnEntityIndexBlockKeepsOnlyThePickersItsCollectionHas(): void
    {
        // The entity index declares country_ss and none of the content
        // pickers: a filter on type_s there fails every search the block runs.
        $data = BlockSettings::normalise([
            'preset'        => 'index',
            'filter_values' => ['type_s' => ['article'], 'country_ss' => ['Togo']],
        ]);

        self::assertSame(['country_ss' => ['Togo']], $data['filter_values']);
    }

    public function testAContentBlockKeepsEveryPicker(): void
    {
        $filters = ['type_s' => ['article'], 'country_ss' => ['Togo'], 'language_ss' => ['Français']];

        self::assertSame($filters, BlockSettings::normalise(['preset' => 'all', 'filter_values' => $filters])['filter_values']);
        self::assertSame($filters, BlockSettings::normalise(['filter_values' => $filters])['filter_values']);
    }

    public function testTheSortIsCheckedAgainstTheScopesCollection(): void
    {
        self::assertSame('frequency:desc', BlockSettings::normalise(['preset' => 'index', 'default_sort' => 'frequency:desc'])['default_sort']);
        self::assertSame('', BlockSettings::normalise(['preset' => 'index', 'default_sort' => 'creator_sort:asc'])['default_sort']);
        self::assertSame('', BlockSettings::normalise(['preset' => 'all', 'default_sort' => 'frequency:desc'])['default_sort']);
    }

    // ── resolve(): what a render asks for ────────────────────────────────

    public function testAPresetDrivesTheScope(): void
    {
        $preset = PresetCatalog::get('references');
        self::assertNotNull($preset);

        $scope = BlockSettings::resolve(['preset' => 'references', 'locked_filters' => 'ignored:=x', 'prominent_facets' => ['type_s']]);

        self::assertSame('references', $scope['preset']);
        self::assertSame(PresetCatalog::CARD_CONTENT, $scope['card']);
        self::assertSame($preset->lockedFilters, $scope['lockedFilters']);
        self::assertSame($preset->facets, $scope['prominentFacets']);
        self::assertSame($preset->defaultSort, $scope['defaultSort']);
    }

    public function testACustomBlockSavedBeforeAFacetWasRetiredRendersWithoutIt(): void
    {
        // Normalised on save but not on render, the stale name reached the
        // client's facet_by and failed its first search.
        $scope = BlockSettings::resolve([
            'preset'           => PresetCatalog::CUSTOM,
            'prominent_facets' => ['gemini_polarite_ss', 'country_ss', 'type_s', 'country_ss'],
        ]);

        self::assertNull($scope['preset']);
        self::assertSame(['country_ss', 'type_s'], $scope['prominentFacets']);
        self::assertSame('_text_match:desc', $scope['defaultSort']);
    }

    public function testACustomBlockNeverAsksTheContentCollectionForAnEntityOnlyFacet(): void
    {
        // The form used to offer entity_type_s / is_part_of_ss on a Custom
        // block, which always searches the content collection: Typesense
        // then refused the block's whole search. A block saved that way
        // recovers on render; a new save drops them.
        $stored = [
            'preset'           => PresetCatalog::CUSTOM,
            'prominent_facets' => ['entity_type_s', 'country_ss', 'is_part_of_ss', 'type_s'],
        ];

        $scope = BlockSettings::resolve($stored);
        self::assertSame(PresetCatalog::CARD_CONTENT, $scope['card']);
        self::assertSame(['country_ss', 'type_s'], $scope['prominentFacets']);
        self::assertSame(['country_ss', 'type_s'], BlockSettings::normalise($stored)['prominent_facets']);
    }

    public function testABlockSwitchedToTheEntityIndexDropsItsContentPickersOnRender(): void
    {
        // Stored before the save rule existed: the render must not hand the
        // client (or the SSR) a filter on a field the collection lacks.
        $scope = BlockSettings::resolve([
            'preset'        => 'index',
            'filter_values' => ['type_s' => ['article'], 'country_ss' => ['Togo']],
        ]);

        self::assertSame(PresetCatalog::CARD_ENTITY, $scope['card']);
        self::assertSame('country_ss:=[`Togo`]', $scope['lockedFilters']);

        self::assertSame('', BlockSettings::resolve(['preset' => 'index', 'filter_values' => ['type_s' => ['article']]])['lockedFilters']);
    }

    public function testPickersAreAndedOntoACustomLock(): void
    {
        $scope = BlockSettings::resolve([
            'locked_filters' => 'newspaper_ss:=Sidwaya',
            'filter_values'  => ['type_s' => ['article']],
        ]);

        self::assertSame('newspaper_ss:=Sidwaya && type_s:=[`article`]', $scope['lockedFilters']);
    }

    public function testAStaleSortFallsBackToTheScopeDefault(): void
    {
        self::assertSame('frequency:desc', BlockSettings::resolve(['preset' => 'index', 'default_sort' => 'date:asc'])['defaultSort']);
        self::assertSame('title:asc', BlockSettings::resolve(['preset' => 'index', 'default_sort' => 'title:asc'])['defaultSort']);
    }

    public function testModeAndPageSizeAreNormalisedOnRenderToo(): void
    {
        $scope = BlockSettings::resolve(['mode' => 'sideways', 'results_per_page' => 0]);

        self::assertSame('full', $scope['mode']);
        self::assertSame(1, $scope['resultsPerPage']);
        self::assertSame('compact', BlockSettings::resolve(['mode' => 'compact'])['mode']);
    }

    public function testWhatASaveKeepsRendersTheSameAsTheRawData(): void
    {
        // Normalising first must not change what the block renders: render()
        // applies the same rules to whatever was stored.
        $raw = [
            'preset'           => 'index',
            'mode'             => 'results-only',
            'default_sort'     => 'creator_sort:asc',
            'results_per_page' => '25',
            'filter_values'    => ['type_s' => ['article'], 'country_ss' => ['Niger', '']],
            'prominent_facets' => ['not_a_field'],
        ];

        self::assertSame(BlockSettings::resolve($raw), BlockSettings::resolve(BlockSettings::normalise($raw)));
    }
}
