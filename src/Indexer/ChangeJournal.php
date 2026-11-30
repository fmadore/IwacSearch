<?php

declare(strict_types=1);

namespace IwacSearch\Indexer;

use Doctrine\DBAL\Connection;

/** Durable ID-only journal. Acknowledged rows remain available to in-flight rebuilds. */
final class ChangeJournal
{
    public const TABLE = 'iwac_search_change';

    /**
     * Most pending IDs hidden from public search at query time (see
     * pendingIds()): about 2 KB of filter, which keeps a scoped key well
     * inside a request header and a snapshot's filter_by short.
     */
    public const HIDDEN_LIMIT = 250;

    /** {@see batch()}; the unit suite runs these two against SQLite. */
    private const BATCH_SQL = 'SELECT item_id, MAX(id) AS newest FROM iwac_search_change WHERE processed = 0'
        . ' GROUP BY item_id ORDER BY MIN(id) LIMIT %d';

    /** {@see acknowledgeThrough()} */
    private const ACKNOWLEDGE_SQL = 'UPDATE iwac_search_change SET processed = 1'
        . ' WHERE processed = 0 AND item_id IN (?) AND id <= ?';

    /** {@see acknowledgeAllThrough()} */
    private const ACKNOWLEDGE_ALL_SQL = 'UPDATE iwac_search_change SET processed = 1'
        . ' WHERE processed = 0 AND id <= ?';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Create the journal and the module's other tables (see IndexingSchema),
     * which the dashboard probe below requires together. Only the integration
     * suite calls it; Module::install()/upgrade() call IndexingSchema itself.
     *
     * @internal
     */
    public static function install(Connection $connection): void
    {
        IndexingSchema::install($connection);
    }

    /** Read-only readiness probe; never create tables during a page or catalog write. */
    public function assertInstalled(): void
    {
        IndexingSchema::assertInstalled($this->connection);
    }

    /** @param list<int> $ids */
    public function append(array $ids): void
    {
        foreach (array_chunk(array_values(array_unique($ids)), 200) as $batch) {
            if ($batch === []) {
                continue;
            }
            $this->connection->executeStatement(
                'INSERT INTO iwac_search_change (item_id) VALUES ' . implode(',', array_fill(0, count($batch), '(?)')),
                $batch
            );
        }
    }

    public function watermark(): int
    {
        return (int) $this->connection->executeQuery('SELECT COALESCE(MAX(id), 0) FROM iwac_search_change')->fetchOne();
    }

    /**
     * Invalidate SSR on writes, successful replay and completed bulk
     * promotion — one round trip, since it runs on every cached SSR render.
     */
    public function cacheVersion(): string
    {
        $row = $this->connection->executeQuery(
            'SELECT (SELECT COALESCE(MAX(id), 0) FROM iwac_search_change) AS recorded,'
            . ' (SELECT COALESCE(MAX(id), 0) FROM iwac_search_change WHERE processed = 1) AS applied,'
            . " (SELECT GROUP_CONCAT(collection_name ORDER BY collection_name SEPARATOR ',') FROM iwac_search_generation WHERE status = 'live') AS generations"
        )->fetchAllAssociative()[0];
        return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
    }

    /** @return list<int> */
    public function changedSince(int $watermark): array
    {
        return array_values(array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT item_id FROM iwac_search_change WHERE id > ? ORDER BY item_id',
            [$watermark]
        )));
    }

    /** @return list<array{id:int, item_id:int}> */
    public function pending(int $limit = 200): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT id, item_id FROM iwac_search_change WHERE processed = 0 ORDER BY id LIMIT ' . max(1, min(200, $limit))
        )->fetchAllAssociative();
        return array_values(array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'item_id' => (int) $row['item_id']], $rows));
    }

    /**
     * The next drain batch: up to $limit DISTINCT pending items, oldest change
     * first, and `through`, the newest journal row among them.
     *
     * Items, not rows: a save journals each item twice (before and after the
     * write, see ItemEventListener), and an item edited again is journaled
     * once more. Reading raw rows let the copies of a write touching more
     * than half a batch fall into later batches, each item read, embedded and
     * written once per copy.
     *
     * Call it while holding the whole mutation gate, as the snapshot: no save
     * is then between its pre and post events, so every row up to `through`
     * was journaled before the snapshot read the catalog, and every row
     * journaled after it gets a higher id. {@see acknowledgeThrough()} relies
     * on that.
     *
     * @return array{items: list<int>, through: int}
     */
    public function batch(int $limit = 50): array
    {
        $rows = $this->connection->executeQuery(sprintf(self::BATCH_SQL, max(1, min(200, $limit))))->fetchAllAssociative();
        return [
            'items' => array_values(array_map(static fn (array $row): int => (int) $row['item_id'], $rows)),
            'through' => $rows === [] ? 0 : max(array_map(static fn (array $row): int => (int) $row['newest'], $rows)),
        ];
    }

    /**
     * Acknowledge every pending row of $items up to `through` from
     * {@see batch()} — all the copies the snapshot covered, never a row a
     * save appended after it (a concurrent update stays pending).
     *
     * @param  list<int> $items
     * @return int rows acknowledged
     */
    public function acknowledgeThrough(array $items, int $through): int
    {
        if ($items === []) {
            return 0;
        }
        return (int) $this->connection->executeStatement(
            self::ACKNOWLEDGE_SQL,
            [$items, $through],
            [Connection::PARAM_INT_ARRAY]
        );
    }

    /**
     * Acknowledge every pending row up to $through, whatever its item: for
     * the rebuild, right after it promoted generations that already hold
     * every change journaled up to that watermark ({@see ReindexOrchestrator}).
     * Left pending, those rows would be applied again by the next drain, and
     * kept hidden from public search until it did. A row journaled after the
     * watermark stays pending.
     *
     * Call it while holding the whole mutation gate and the publish lock, the
     * watermark read under that same gate.
     *
     * @return int rows acknowledged
     */
    public function acknowledgeAllThrough(int $through): int
    {
        if ($through <= 0) {
            return 0;
        }
        return (int) $this->connection->executeStatement(self::ACKNOWLEDGE_ALL_SQL, [$through]);
    }

    /**
     * The resources whose journaled change has not reached Typesense yet,
     * newest change first, at most $limit of them; `complete` says whether
     * that is all of them.
     *
     * Public search hides these until the drain applies them — the SSR and
     * freshly minted scoped keys both exclude them — so a withdrawal or
     * privatisation is not served from a stale document in the meantime, and
     * an edit briefly drops the item from results rather than showing what
     * it no longer says. The drain normally empties the journal within
     * seconds; a backlog beyond $limit (a large batch edit, a Typesense
     * outage) is where the bound applies.
     *
     * @return array{ids: list<int>, complete: bool}
     */
    public function pendingIds(int $limit = self::HIDDEN_LIMIT): array
    {
        $limit = max(1, $limit);
        $ids = array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT item_id FROM ' . self::TABLE . ' WHERE processed = 0'
            . ' GROUP BY item_id ORDER BY MAX(id) DESC LIMIT ' . ($limit + 1)
        ));
        return ['ids' => array_slice($ids, 0, $limit), 'complete' => count($ids) <= $limit];
    }

    /** Whether any row awaits the drain — one index probe, for the worker's exit check. */
    public function hasPending(): bool
    {
        return $this->connection->executeQuery('SELECT 1 FROM ' . self::TABLE . ' WHERE processed = 0 LIMIT 1')->fetchOne() !== false;
    }

    /** @return array{pending:int, oldest:?string} */
    public function status(): array
    {
        $row = $this->connection->executeQuery('SELECT COUNT(*) AS pending, MIN(created) AS oldest FROM iwac_search_change WHERE processed = 0')->fetchAllAssociative()[0];
        return ['pending' => (int) $row['pending'], 'oldest' => $row['oldest']];
    }

    /** Only call while holding the rebuild lock: no active rebuild may need these rows. */
    public function prune(): void
    {
        $this->connection->executeStatement('DELETE FROM iwac_search_change WHERE processed = 1 AND created < DATE_SUB(NOW(), INTERVAL 7 DAY)');
    }
}
