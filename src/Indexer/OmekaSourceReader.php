<?php

declare(strict_types=1);

namespace IwacSearch\Indexer;

use Doctrine\DBAL\Connection;
use Generator;
use Omeka\Entity\Item;

/**
 * Reads content + authority records straight from the Omeka S MySQL database
 * via Doctrine DBAL — the replacement for the Hugging Face ingestion path.
 *
 * This is the ONLY class that touches SQL. Everything above it (mappers,
 * reindexers) works on the plain arrays it yields, so the rest of the indexer
 * is transport-agnostic and unit-testable without a database.
 *
 * The query shapes are lifted from the sibling DRE-Search module's proven
 * reindexer: keyset pagination over `resource` (by id), one grouped
 * `value`-join per page for the configured property terms, and a media-table
 * lookup for thumbnails. Memory stays flat regardless of corpus size — only
 * one page (500 items) of values is held at a time.
 *
 * Omeka schema touched (read-only):
 *   resource(id, title, is_public, resource_type, resource_class_id)
 *   value(resource_id, property_id, value, uri, value_resource_id, lang, is_public)
 *   property(id, vocabulary_id, local_name) · vocabulary(id, prefix)
 *   item(id, primary_media_id) · item_item_set(item_id, item_set_id)
 *   media(item_id, storage_id, …)
 *
 * DBAL VERSION NOTE — array parameters bind through the legacy
 * `Connection::PARAM_INT_ARRAY` / `PARAM_STR_ARRAY` constants, NOT
 * `Doctrine\DBAL\ArrayParameterType`. The latter only exists from DBAL 3.6,
 * and Omeka S 4.x pins `doctrine/dbal ^2.13.8` — so the modern spelling is a
 * fatal "class not found" on every Omeka install. The two spellings resolve to
 * the same ints (101 / 102) and the legacy constants still work on DBAL 3.x,
 * so this is the portable choice. Do not "modernise" it without first checking
 * what Omeka core's vendor/ actually ships.
 */
final class OmekaSourceReader
{
    /** Items read per keyset page. */
    private const PAGE = 500;
    /** Resources whose titles one query reads. */
    private const TITLE_CHUNK = 1000;

    /**
     * Every public `dcterms:title` of a set of resources, for
     * {@see preferredTitles()} to choose from: one indexed scan per page,
     * where a correlated subquery used to run once per linked value. Public
     * so the selection can be tested on the very SQL that runs.
     */
    public const TITLE_SQL = 'SELECT resource_id AS rid, value AS val, lang FROM `value`'
        . ' WHERE resource_id IN (:ids) AND property_id = :title_id AND is_public = 1'
        . ' ORDER BY resource_id ASC, id ASC';
    /** @var array<int, string>|null */
    private ?array $propertyTerms = null;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * Stream items of the given resource classes, each already enriched with
     * its grouped property values and (optionally) a thumbnail URL — so the
     * caller just maps. Only public items: a private one has no document in
     * the index at all, whatever its values say. A public item with private
     * values is read, each value carrying its own visibility ({@see
     * loadValues()}). Value-loading is batched per keyset page, so a full
     * corpus costs ~ (rows / 500) value queries, not one per item.
     *
     * @param  list<int>      $classIds  resource_class_id allowlist (e.g. [36] for articles)
     * @param  list<string>   $terms     property terms to SELECT (e.g. ['dcterms:title', …])
     * @param  list<int>|null $itemSetIds optional item-set scope (AND membership)
     * @param  bool           $withThumbnail resolve the item's first thumbnailed media
     * @return Generator<int, array{
     *     item: array{id:int,title:string,is_public:bool,class:int,template:?int,item_sets:list<int>,public_item_sets:list<int>},
     *     values: PropertyValues,
     *     thumbnail: ?string
     * }>
     */
    public function streamDocs(
        array $classIds,
        array $terms,
        ?array $itemSetIds = null,
        bool $withThumbnail = true,
    ): Generator {
        if ($classIds === []) {
            return;
        }
        $classList = implode(',', array_map('intval', $classIds));

        $setClause = '';
        if ($itemSetIds !== null && $itemSetIds !== []) {
            $setList = implode(',', array_map('intval', $itemSetIds));
            $setClause = " AND id IN (SELECT item_id FROM item_item_set WHERE item_set_id IN ($setList))";
        }

        // The one place that still inlines ids rather than binding an
        // array-parameter list (every other query here binds): the class and
        // item-set lists are LOOP-INVARIANT, so inlining them keeps :rt and
        // :lastId the only bound params and the keyset page a single stable
        // prepared statement re-executed per page. Both are cast through
        // intval, so the inlining is safe by construction.
        $sql = 'SELECT id, title, is_public, resource_class_id, resource_template_id FROM resource'
            . ' WHERE resource_type = :rt AND is_public = 1'
            . ' AND resource_class_id IN (' . $classList . ')'
            . ' AND id > :lastId'
            . $setClause
            . ' ORDER BY id ASC LIMIT ' . self::PAGE;

        $lastId = 0;
        while (true) {
            $rows = $this->connection
                ->executeQuery($sql, ['rt' => Item::class, 'lastId' => $lastId])
                ->fetchAllAssociative();
            if ($rows === []) {
                break;
            }

            $ids = array_values(array_map(static fn(array $r): int => (int) $r['id'], $rows));
            $lastId = (int) end($ids);

            $valuesByItem = $this->loadValues($ids, array_values(array_unique([...$terms, 'dcterms:title'])));
            $titles = $this->loadTitles($ids);
            $sets = $this->loadItemSets($ids);
            $thumbs = $withThumbnail ? $this->mediaThumbnails($ids) : [];

            foreach ($rows as $r) {
                yield $this->record($r, $valuesByItem, $titles, $sets, $thumbs);
            }
        }
    }

    /**
     * Load specific resources by id (resource_type = Item), each enriched with
     * its values / item-sets / thumbnail — the same shape streamDocs() yields.
     * Used by the incremental indexer (the one changed content item) and by
     * EntityAuthority's on-demand entity loading. A private item is missing
     * from the result like a deleted one, so its document is removed.
     *
     * @param  list<int>    $ids
     * @param  list<string> $terms
     * @return array<int, array{
     *     item: array{id:int,title:string,is_public:bool,class:int,template:?int,item_sets:list<int>,public_item_sets:list<int>},
     *     values: PropertyValues,
     *     thumbnail: ?string
     * }>
     */
    public function loadResources(array $ids, array $terms): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->connection->executeQuery(
            'SELECT id, title, is_public, resource_class_id, resource_template_id FROM resource'
            . ' WHERE resource_type = :rt AND is_public = 1 AND id IN (:ids)',
            ['rt' => Item::class, 'ids' => $ids],
            ['ids' => Connection::PARAM_INT_ARRAY],
        )->fetchAllAssociative();
        if ($rows === []) {
            return [];
        }

        $found = array_values(array_map(static fn(array $r): int => (int) $r['id'], $rows));
        $valuesByItem = $this->loadValues($found, array_values(array_unique([...$terms, 'dcterms:title'])));
        $titles = $this->loadTitles($found);
        $sets = $this->loadItemSets($found);
        $thumbs = $this->mediaThumbnails($found);

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = $this->record($r, $valuesByItem, $titles, $sets, $thumbs);
        }
        return $out;
    }

    /**
     * One resource row plus its values, sets and thumbnail, in the shape
     * streamDocs() and loadResources() both return. The title is chosen by
     * the rule a linked target's is ({@see preferredTitles()}), so an
     * authority's own entity card and the facet values that point at it name
     * it identically.
     *
     * @param  array<string, mixed> $row
     * @param  array<int, array<string, list<array{vrid:?int,value:?string,uri:?string,title:?string,vpub:bool}>>> $valuesByItem
     * @param  array<int, string>    $titles
     * @param  array<int, array{all: list<int>, public: list<int>}> $sets
     * @param  array<int, string>    $thumbs
     * @return array{
     *     item: array{id:int,title:string,is_public:bool,class:int,template:?int,item_sets:list<int>,public_item_sets:list<int>},
     *     values: PropertyValues,
     *     thumbnail: ?string
     * }
     */
    private function record(array $row, array $valuesByItem, array $titles, array $sets, array $thumbs): array
    {
        $id = (int) $row['id'];
        $values = PropertyValues::fromRows($valuesByItem[$id] ?? []);
        return [
            'item' => [
                'id'        => $id,
                'title'     => $titles[$id] ?? '',
                'is_public' => (bool) $row['is_public'],
                'class'     => (int) $row['resource_class_id'],
                // Some fields are AI-generated only on a given template (the
                // periodical-issue ToC, template 21) — see
                // IwacInstance::AI_TABLE_OF_CONTENTS_TEMPLATES.
                'template'  => $row['resource_template_id'] !== null ? (int) $row['resource_template_id'] : null,
                'item_sets' => $sets[$id]['all'] ?? [],
                'public_item_sets' => $sets[$id]['public'] ?? [],
            ],
            'values'    => $values,
            'thumbnail' => $thumbs[$id] ?? null,
        ];
    }

    /**
     * Grouped property values for a set of resource ids, limited to the given
     * terms. Returns, per resource: term → list of value rows, each carrying
     * the linked-resource id + its title (for value_resource links), the
     * literal value, the uri, and the VALUE-LEVEL visibility (`vpub`,
     * value.is_public — drives the has_fulltext flag: licensing-restricted
     * bibo:content is indexed but flagged as not publicly readable).
     * Mirrors DRE-Search::loadValues.
     *
     * @param  list<int>    $ids
     * @param  list<string> $terms
     * @return array<int, array<string, list<array{vrid:?int,value:?string,uri:?string,title:?string,vpub:bool}>>>
     */
    public function loadValues(array $ids, array $terms): array
    {
        if ($ids === [] || $terms === []) {
            return [];
        }

        $propertyTerms = $this->propertyTerms();
        $propertyIds = array_keys(array_intersect($propertyTerms, $terms));
        if ($propertyIds === []) {
            return [];
        }
        $sql = 'SELECT v.resource_id AS rid, v.property_id AS pid,'
            . ' v.value_resource_id AS vrid, v.value AS val, v.uri AS turi,'
            . ' (v.is_public = 1 AND (v.value_resource_id IS NULL OR t.is_public = 1)) AS vpub'
            . ' FROM `value` v LEFT JOIN resource t ON v.value_resource_id = t.id'
            . ' WHERE v.resource_id IN (:ids) AND v.property_id IN (:properties)'
            . ' ORDER BY v.resource_id ASC, v.id ASC';
        $params = ['ids' => $ids, 'properties' => $propertyIds];
        $types = ['ids' => Connection::PARAM_INT_ARRAY, 'properties' => Connection::PARAM_INT_ARRAY];

        $rows = $this->connection->executeQuery($sql, $params, $types)->fetchAllAssociative();
        $targets = [];
        foreach ($rows as $row) {
            if ($row['vrid'] !== null) {
                $targets[(int) $row['vrid']] = true;
            }
        }
        // Linked targets' titles in one grouped read, not a subquery per row.
        $titles = $this->loadTitles(array_keys($targets));

        $out = [];
        foreach ($rows as $row) {
            $vrid = $row['vrid'] !== null ? (int) $row['vrid'] : null;
            $out[(int) $row['rid']][$propertyTerms[(int) $row['pid']]][] = [
                'vrid'  => $vrid,
                'value' => $row['val'] !== null ? (string) $row['val'] : null,
                'uri'   => $row['turi'] !== null ? (string) $row['turi'] : null,
                'title' => $vrid !== null ? ($titles[$vrid] ?? null) : null,
                'vpub'  => (bool) $row['vpub'],
            ];
        }
        return $out;
    }

    /**
     * The display title of each resource: its public `dcterms:title`, chosen
     * by {@see preferredTitles()}. A resource with none is absent.
     *
     * @param  list<int> $ids
     * @return array<int, string>
     */
    private function loadTitles(array $ids): array
    {
        $titleId = array_search('dcterms:title', $this->propertyTerms(), true);
        if ($ids === [] || $titleId === false) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, self::TITLE_CHUNK) as $chunk) {
            $rows = $this->connection->executeQuery(
                self::TITLE_SQL,
                ['ids' => $chunk, 'title_id' => $titleId],
                ['ids' => Connection::PARAM_INT_ARRAY],
            )->fetchAllAssociative();
            $out += self::preferredTitles($rows);
        }
        return $out;
    }

    /**
     * Which title names a resource that has several. A bilingual authority
     * carries, say, "Union islamique" (fr) and "Islamic Union" (en): the
     * first French title wins, else the first untagged one, else the first of
     * any language — "first" meaning lowest value id, the order of
     * {@see TITLE_SQL}. A record with one title, or titles all in one
     * language, keeps the lowest-id title it always had. A bilingual one no
     * longer changes name when its French title is re-saved (which gives that
     * value a new, higher id), so the French label tables keep matching.
     * Blank values never win.
     *
     * @param  iterable<array<string, mixed>> $rows rid, val, lang — in value-id order
     * @return array<int, string> resource id → title
     */
    public static function preferredTitles(iterable $rows): array
    {
        $rank = [];
        $out = [];
        foreach ($rows as $row) {
            $title = trim((string) ($row['val'] ?? ''));
            if ($title === '') {
                continue;
            }
            $lang = strtolower(trim((string) ($row['lang'] ?? '')));
            $r = match (true) {
                $lang === 'fr', str_starts_with($lang, 'fr-'), str_starts_with($lang, 'fr_') => 0,
                $lang === '' => 1,
                default => 2,
            };
            $rid = (int) $row['rid'];
            if (!isset($rank[$rid]) || $r < $rank[$rid]) {
                $rank[$rid] = $r;
                $out[$rid] = $title;
            }
        }
        return $out;
    }

    /**
     * Property id → term ("dcterms:title"), read once per reader.
     *
     * @return array<int, string>
     */
    private function propertyTerms(): array
    {
        if ($this->propertyTerms === null) {
            $this->propertyTerms = [];
            foreach ($this->connection->executeQuery("SELECT p.id, CONCAT(vo.prefix, ':', p.local_name) AS term FROM property p JOIN vocabulary vo ON p.vocabulary_id = vo.id")->fetchAllAssociative() as $property) {
                $this->propertyTerms[(int) $property['id']] = (string) $property['term'];
            }
        }
        return $this->propertyTerms;
    }

    /**
     * Item-set membership per resource id: `all` for the derivations that
     * read a set as a cataloguing signal (the 244 Sujets-vs-Notices split, the
     * country of a per-country set), `public` for `item_set_ids`, the one
     * field that publishes the memberships themselves.
     *
     * @param  list<int> $ids
     * @return array<int, array{all: list<int>, public: list<int>}>
     */
    private function loadItemSets(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $sql = 'SELECT m.item_id AS iid, m.item_set_id AS sid, s.is_public AS pub FROM item_item_set m'
            . ' LEFT JOIN resource s ON s.id = m.item_set_id WHERE m.item_id IN (:ids)'
            . ' ORDER BY m.item_id ASC, m.item_set_id ASC';
        $out = [];
        $rows = $this->connection
            ->executeQuery($sql, ['ids' => $ids], ['ids' => Connection::PARAM_INT_ARRAY])
            ->fetchAllAssociative();
        foreach ($rows as $row) {
            $iid = (int) $row['iid'];
            $out[$iid] ??= ['all' => [], 'public' => []];
            $out[$iid]['all'][] = (int) $row['sid'];
            if ((bool) $row['pub']) {
                $out[$iid]['public'][] = (int) $row['sid'];
            }
        }
        return $out;
    }

    /**
     * One thumbnail URL per item, at the medium derivative path Omeka serves
     * (/files/medium/<storage_id>.jpg): the primary media the cataloguer
     * chose, as the item page shows, when it is public and has a thumbnail;
     * else the first public thumbnailed media (lowest position). At most
     * those two rows are read per item, however many pages it has.
     *
     * @param  list<int> $ids
     * @return array<int, string>
     */
    public function mediaThumbnails(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $sql = 'SELECT m.item_id AS iid, m.storage_id AS sid FROM media m'
            . ' JOIN resource mr ON mr.id = m.id AND mr.is_public = 1'
            . ' LEFT JOIN item i ON i.id = m.item_id'
            . ' WHERE m.item_id IN (:ids) AND m.has_thumbnails = 1'
            . ' AND (m.id = i.primary_media_id OR NOT EXISTS (SELECT 1 FROM media earlier JOIN resource er ON er.id = earlier.id'
            . ' WHERE earlier.item_id = m.item_id AND earlier.has_thumbnails = 1 AND er.is_public = 1'
            . ' AND (earlier.position < m.position OR (earlier.position = m.position AND earlier.id < m.id))))'
            . ' ORDER BY m.item_id ASC, CASE WHEN m.id = i.primary_media_id THEN 0 ELSE 1 END ASC,'
            . ' m.position ASC, m.id ASC';

        $out = [];
        $rows = $this->connection
            ->executeQuery($sql, ['ids' => $ids], ['ids' => Connection::PARAM_INT_ARRAY])
            ->fetchAllAssociative();
        foreach ($rows as $row) {
            $iid = (int) $row['iid'];
            if (isset($out[$iid])) {
                continue; // the primary media, else the lowest position
            }
            $sid = (string) ($row['sid'] ?? '');
            if ($sid !== '') {
                $out[$iid] = '/files/medium/' . $sid . '.jpg';
            }
        }
        return $out;
    }
}
