<?php

declare(strict_types=1);

namespace IwacSearch\Search;

use IwacSearch\IwacInstance;

/**
 * The search surface on an item set's page: the set's items as the content
 * collection holds them — searchable, faceted, sorted and paged by Typesense
 * — in place of the theme's ledger of core's browse.
 *
 * The scope is `item_set_ids:=[N]`, which every content mapper emits
 * ({@see \IwacSearch\Indexer\Mapper\AbstractMapper}). Like any page block's
 * locked filter it is COSMETIC scoping, not a privacy boundary: the scoped
 * key's `is_public:=true` and field exclusions apply exactly as on /search.
 *
 * Not every set is content. The authority sets ("Sujets", "Notices
 * d'autorité"…) hold entity records, which live in the entity collection and
 * carry no item_set_ids, so a Typesense surface on them would list nothing —
 * and a set mixing indexed and unindexed classes would silently lose the
 * unindexed ones. {@see covers()} is the guard: the surface is offered only
 * when the index holds (nearly) every item core counts in the set. It also
 * sends a signed-in editor, whose core count includes private items the
 * public key can never return, back to core's ledger, which shows them.
 */
final class ItemSetSurface
{
    /**
     * The mount id — and so the URL-state prefix (`bset.q`, `bset.f.type_s`,
     * `bset.page`): disjoint from core's `page` / `sort_by` and the theme's
     * `lr_*`, which the same page carries.
     */
    public const BLOCK_ID = 'set';

    /**
     * Share of core's count the index must hold. Slack for the incremental
     * indexer's lag (an item added to the set a moment ago), never for a
     * class the index does not carry.
     */
    public const MIN_COVERAGE = 0.98;

    public const RESULTS_PER_PAGE = 20;

    /** The order the theme's ledger and Linked resources block open on too. */
    public const DEFAULT_SORT = 'date:desc';

    public static function lockedFilter(int $itemSetId): string
    {
        return 'item_set_ids:=[' . $itemSetId . ']';
    }

    /**
     * @return array<string, mixed>
     */
    public static function bootstrap(
        int $itemSetId,
        string $contentAlias = IwacInstance::CONTENT_ALIAS,
        string $indexAlias = IwacInstance::INDEX_ALIAS,
    ): array {
        return SurfaceBootstrap::build(
            blockId:         self::BLOCK_ID,
            card:            PresetCatalog::CARD_CONTENT,
            contentAlias:    $contentAlias,
            indexAlias:      $indexAlias,
            prominentFacets: SearchDefaults::CONTENT_PROMINENT_FACETS,
            defaultSort:     self::DEFAULT_SORT,
            mode:            'full',
            lockedFilters:   self::lockedFilter($itemSetId),
            resultsPerPage:  self::RESULTS_PER_PAGE,
        );
    }

    /**
     * The facets, of those offered, that can narrow the set (#95).
     *
     * The bootstrap offers the corpus-wide stack, so most sets showed groups
     * that select nothing: a newspaper set's one newspaper, a YouTube
     * channel's one channel, the channel group on a press set (no values at
     * all), the type on a single-class set. A group is kept when the set's
     * base distribution — its default page, which carries the locked filter
     * and nothing else — has two or more values, or one value that only part
     * of the set carries (selecting it still narrows). The base distribution,
     * never the reader's filtered one, so a group does not vanish while the
     * reader narrows it; a value a stale link selects in a dropped group
     * still shows, because the client facets on every selected field.
     *
     * A facet the response says nothing about is kept: no evidence is not a
     * reason to hide it.
     *
     * @param  list<string>            $facets       Offered facets, in order.
     * @param  array<array-key, mixed> $facetCounts  The default page's `facet_counts`.
     * @param  int                     $found        The default page's `found`.
     * @return list<string>                          The ones to keep, order preserved.
     */
    public static function narrowingFacets(array $facets, array $facetCounts, int $found): array
    {
        $values = [];
        foreach ($facetCounts as $entry) {
            if (is_array($entry) && is_string($entry['field_name'] ?? null) && is_array($entry['counts'] ?? null)) {
                $values[$entry['field_name']] = $entry['counts'];
            }
        }
        return array_values(array_filter($facets, static function (string $field) use ($values, $found): bool {
            if (!isset($values[$field])) {
                return true;
            }
            $counts = $values[$field];
            if (count($counts) >= 2) {
                return true;
            }
            if (count($counts) === 0) {
                return false;
            }
            $only = reset($counts);
            $count = is_array($only) && is_numeric($only['count'] ?? null) ? (int) $only['count'] : $found;
            return $count < $found;
        }));
    }

    /**
     * The default page with only the kept facets' counts: the client renders
     * whatever `facet_counts` the adopted snapshot holds, so a dropped group
     * would otherwise paint on the first frame and vanish on the next fetch.
     *
     * @param  array<string, mixed> $response
     * @param  list<string>         $facets
     * @return array<string, mixed>
     */
    public static function withFacetCounts(array $response, array $facets): array
    {
        if (!is_array($response['facet_counts'] ?? null)) {
            return $response;
        }
        $keep = array_fill_keys($facets, true);
        $response['facet_counts'] = array_values(array_filter(
            $response['facet_counts'],
            static fn (mixed $entry): bool => is_array($entry) && isset($keep[$entry['field_name'] ?? null]),
        ));
        return $response;
    }

    /**
     * Whether the index can stand in for core's listing of the set.
     *
     * @param ?int $found      Typesense's count for the set's default page, or
     *                         null when Typesense did not answer.
     * @param int  $coreCount  Core's count of the set's items, as the current
     *                         visitor may see them.
     * @param bool $exact      The visitor is signed in. Core's count then
     *                         includes the private items they may see and
     *                         the public index never holds, and the slack
     *                         cannot tell those from indexer lag: 99 public
     *                         of 100 would pass, and the editor would lose
     *                         the private one. Only a full match stands in.
     */
    public static function covers(?int $found, int $coreCount, bool $exact = false): bool
    {
        if ($found === null || $found <= 0 || $coreCount <= 0) {
            return false;
        }
        if ($exact) {
            return $found >= $coreCount;
        }
        return $found >= (int) ceil($coreCount * self::MIN_COVERAGE);
    }
}
