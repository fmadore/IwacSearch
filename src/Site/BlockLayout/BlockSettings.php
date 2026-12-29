<?php

declare(strict_types=1);

namespace IwacSearch\Site\BlockLayout;

use IwacSearch\Browse\FacetCatalog;
use IwacSearch\Search\Preset;
use IwacSearch\Search\PresetCatalog;
use IwacSearch\Search\ScopeFilters;
use IwacSearch\Search\SearchDefaults;

/**
 * What a page block's stored data means: the catalogue rules
 * {@see IwacSearchBlock} applies on save and again on render.
 *
 * The two used to be written twice, once in onHydrate() and once in
 * render(), and had drifted: the save normalised the facet list and the
 * render only dropped non-strings, so a Custom block saved before a facet was
 * retired still asked Typesense for it (the SSR normalised it away; the
 * client did not, and failed on the first interaction). Both now read this.
 *
 * Pure functions over the block-data array, so the rules are unit-tested
 * without Omeka (the block layout itself extends Omeka classes PHPUnit cannot
 * load). intro_html purification and the locked_filters safety check are in
 * {@see BlockHydration}: they are the block's security boundary, not
 * catalogue normalisation.
 */
final class BlockSettings
{
    /** The render mode a block without a valid one falls back to. */
    public const DEFAULT_MODE = 'full';

    /**
     * The stored data with every catalogued field normalised, so invalid
     * state never reaches `site_page_block.data`. Keys this class does not
     * own (intro_html, locked_filters, …) pass through untouched.
     *
     * @param  mixed $data The block data as stored or posted; anything but
     *                    an array normalises from an empty block.
     * @return array<array-key, mixed>
     */
    public static function normalise(mixed $data): array
    {
        $data = is_array($data) ? $data : [];

        $data['title'] = self::title($data);

        // Scope: a catalog key or the `custom` sentinel; anything else
        // (a renamed preset, a hand-posted value) degrades to custom, which
        // is exactly how resolve() treats an unresolvable preset.
        $preset = self::preset($data);
        $data['preset'] = $preset?->key ?? PresetCatalog::CUSTOM;
        $card = $preset?->card ?? PresetCatalog::CARD_CONTENT;

        // The stored facet list is read only by the Custom scope, which
        // always searches the content collection — so it is held to that
        // collection whatever scope is selected now.
        $data['prominent_facets'] = self::facets($data, PresetCatalog::CARD_CONTENT);

        // Value pickers: structural normalisation, then the fields the
        // scope's collection has. Deliberately NOT checked against the live
        // index — a save made while Typesense is down, or a newspaper that
        // has left the corpus, must not silently strip a curated block's
        // scope. A field the collection does not declare is another matter:
        // Typesense refuses the whole search over it.
        $data['filter_values'] = self::filterValues($data, $card);

        $data['results_per_page'] = self::perPage($data);

        // Render mode drives which chrome the client mounts; an unknown value
        // silently rendered as a degraded "not full" surface.
        $data['mode'] = self::mode($data);

        // Default sort: '' means "use the scope's own default". A non-empty
        // value must be valid for the scope's collection.
        $sort = self::string($data, 'default_sort');
        $data['default_sort'] = ($sort !== '' && FacetCatalog::isValidSortFor($card, $sort)) ? $sort : '';

        return $data;
    }

    /**
     * The scope a stored block renders: collection, locked filter (with the
     * value pickers ANDed on), facet stack, sort and chrome.
     *
     * A preset drives the collection, locked filter, facets and default sort.
     * Blocks saved before the Scope dropdown existed have no `preset` key and
     * resolve to Custom, keeping their stored locked_filters / facets / sort
     * against the content collection.
     *
     * @param  mixed $data The stored block data; anything but an array
     *                    resolves as an empty block.
     * @return array{card: string, preset: ?string, lockedFilters: string, prominentFacets: list<string>, defaultSort: string,
     *               hideCountry: bool, mode: string, resultsPerPage: int}
     */
    public static function resolve(mixed $data): array
    {
        $data = is_array($data) ? $data : [];

        $preset = self::preset($data);
        if ($preset !== null) {
            $card             = $preset->card;
            $lockedFilters    = $preset->lockedFilters;
            $prominentFacets  = $preset->facets;
            $scopeDefaultSort = $preset->defaultSort;
            $hideCountry      = $preset->hideCountry;
        } else {
            $card             = PresetCatalog::CARD_CONTENT;
            $lockedFilters    = self::string($data, 'locked_filters');
            // Same normaliser as the save: a field retired since the block
            // was saved, or one only the entity index declares (saved before
            // the form offered each collection its own list), would
            // otherwise reach the client's facet_by.
            $prominentFacets  = self::facets($data, $card);
            $scopeDefaultSort = '_text_match:desc';
            // Custom blocks expose country however the editor configured it.
            $hideCountry      = false;
        }

        // The value pickers apply to EVERY scope, ANDed onto whatever that
        // scope already locks — which is what makes "Bénin + Togo" possible at
        // all (the country presets can only ever hold one). A block with no
        // filter_values compiles to '' and combine() drops it, so the string
        // handed to the client is byte-identical to what it was before.
        $lockedFilters = ScopeFilters::combine(
            $lockedFilters,
            ScopeFilters::compile(self::filterValues($data, $card))
        );

        // The admin's Default-sort choice (any scope) wins when it's a valid
        // order for this scope's collection; otherwise the scope's own
        // default. Empty / mismatched (a stale content sort left on an Entity
        // index block) → scope default, so the bootstrap sort always matches
        // what SortSelect offers.
        $adminSort = self::string($data, 'default_sort');

        return [
            'card'            => $card,
            'preset'          => $preset?->key,
            'lockedFilters'   => $lockedFilters,
            'prominentFacets' => $prominentFacets,
            'defaultSort'     => ($adminSort !== '' && FacetCatalog::isValidSortFor($card, $adminSort))
                ? $adminSort
                : $scopeDefaultSort,
            'hideCountry'     => $hideCountry,
            'mode'            => self::mode($data),
            'resultsPerPage'  => self::perPage($data),
        ];
    }

    /**
     * The block's heading, or '' for none. Trimmed: a title of spaces used to
     * render an empty h2, and to name the search region with it.
     *
     * @param array<array-key, mixed> $data
     */
    public static function title(array $data): string
    {
        return self::string($data, 'title');
    }

    /** @param array<array-key, mixed> $data */
    private static function preset(array $data): ?Preset
    {
        $key = self::string($data, 'preset', PresetCatalog::CUSTOM);
        return $key === PresetCatalog::CUSTOM ? null : PresetCatalog::get($key);
    }

    /**
     * @param  array<array-key, mixed> $data
     * @return list<string>
     */
    private static function facets(array $data, string $card): array
    {
        $facets = $data['prominent_facets'] ?? null;
        return FacetCatalog::normaliseFacets(is_iterable($facets) ? $facets : [], $card);
    }

    /**
     * @param  array<array-key, mixed> $data
     * @return array<string, list<string>>
     */
    private static function filterValues(array $data, string $card): array
    {
        return ScopeFilters::forCard(ScopeFilters::normalise($data['filter_values'] ?? null), $card);
    }

    /** @param array<array-key, mixed> $data */
    private static function mode(array $data): string
    {
        $mode = self::string($data, 'mode', self::DEFAULT_MODE);
        return isset(FacetCatalog::RENDER_MODES[$mode]) ? $mode : self::DEFAULT_MODE;
    }

    /** @param array<array-key, mixed> $data */
    private static function perPage(array $data): int
    {
        $perPage = $data['results_per_page'] ?? 10;
        $perPage = is_numeric($perPage) ? (int) $perPage : 10;
        return max(1, min(SearchDefaults::MAX_RESULTS_PER_PAGE, $perPage));
    }

    /** @param array<array-key, mixed> $data */
    private static function string(array $data, string $key, string $default = ''): string
    {
        $value = $data[$key] ?? $default;
        return is_scalar($value) ? trim((string) $value) : $default;
    }
}
