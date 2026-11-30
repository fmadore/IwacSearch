<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Indexer;

use IwacSearch\Indexer\ChangeJournal;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/**
 * The drain's batch: distinct items, acknowledged up to the snapshot's newest
 * row (#133); and the rebuild's acknowledgement of everything its promoted
 * generations hold (#141).
 *
 * ChangeJournal talks to Doctrine DBAL, which Omeka ships and this suite does
 * not, so these tests run the class's own two statements against SQLite —
 * plain SQL both engines read alike — with DBAL's `IN (?)` list expansion
 * done by hand. The real MySQL path is exercised by tests/integration.
 */
#[CoversClass(ChangeJournal::class)]
final class ChangeJournalBatchTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE iwac_search_change (id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' item_id INT NOT NULL, processed TINYINT NOT NULL DEFAULT 0)');
    }

    public function testASaveJournaledBeforeAndAfterIsOneItemInOneBatch(): void
    {
        // A write touching 30 items: 60 rows, which a 50-row batch split, so
        // the 10 items whose second copies fell into the next batch were
        // read, embedded and written twice.
        $items = range(101, 130);
        $this->append($items); // api.execute.pre
        $this->append($items); // api.execute.post

        $batch = $this->batch(50);
        self::assertSame($items, $batch['items']);
        self::assertSame(60, $batch['through']);

        self::assertSame(60, $this->acknowledge($batch['items'], $batch['through']));
        self::assertSame([], $this->batch(50)['items']);
    }

    public function testARowJournaledAfterTheSnapshotStaysPending(): void
    {
        $this->append([7, 8]);
        $this->append([7]);
        $batch = $this->batch(50);
        // A save of item 7 lands between the snapshot and its acknowledgement.
        $this->append([7]);

        self::assertSame(3, $this->acknowledge($batch['items'], $batch['through']));
        $next = $this->batch(50);
        self::assertSame([7], $next['items']);
        self::assertSame(4, $next['through']);
    }

    public function testAnItemOutsideTheBatchKeepsItsRows(): void
    {
        $this->append([1, 2, 3]);
        $this->append([3]);
        $batch = $this->batch(2);
        self::assertSame([1, 2], $batch['items']);

        $this->acknowledge($batch['items'], $batch['through']);
        $next = $this->batch(50);
        self::assertSame([3], $next['items']);
        self::assertSame(4, $next['through']);
    }

    public function testOldestChangeFirstAndAHotItemTakesOneSlot(): void
    {
        $this->append([5]);
        $this->append([9, 9, 9, 9]);
        $this->append([5, 6]);

        self::assertSame([5, 9], $this->batch(2)['items']);
        self::assertSame([5, 9, 6], $this->batch(50)['items']);
    }

    public function testARebuildAcknowledgesEveryRowItsGenerationsHold(): void
    {
        // Rows from before the rebuild, from the unlocked replay and from the
        // gated replay: the promoted generations hold them all (#141).
        $this->append([1, 2]);
        $this->append([3, 3]);
        $this->append([4]);
        $through = 5;
        // A save journaled after the gate's watermark (its pre event, waiting
        // on the gate) stays for the drain.
        $this->append([2]);

        self::assertSame(5, $this->acknowledgeAll($through));
        $next = $this->batch(50);
        self::assertSame([2], $next['items']);
        self::assertSame(6, $next['through']);
    }

    public function testARebuildLeavesAcknowledgedRowsAlone(): void
    {
        // The drain applied item 1 to the old generation while the rebuild ran.
        $this->append([1, 2]);
        $this->acknowledge([1], 1);

        self::assertSame(1, $this->acknowledgeAll(2));
        self::assertSame([], $this->batch(50)['items']);
    }

    public function testAnEmptyJournalYieldsNoBatch(): void
    {
        self::assertSame(['items' => [], 'through' => 0], $this->batch(50));
    }

    /** @param list<int> $ids */
    private function append(array $ids): void
    {
        $insert = $this->db->prepare('INSERT INTO iwac_search_change (item_id) VALUES (?)');
        foreach ($ids as $id) {
            $insert->execute([$id]);
        }
    }

    /** @return array{items: list<int>, through: int} as ChangeJournal::batch() builds it */
    private function batch(int $limit): array
    {
        $rows = $this->db->query(sprintf(self::sql('BATCH_SQL'), $limit), PDO::FETCH_ASSOC);
        self::assertNotFalse($rows);
        $items = [];
        $through = 0;
        foreach ($rows as $row) {
            self::assertIsArray($row);
            $items[] = (int) $row['item_id'];
            $through = max($through, (int) $row['newest']);
        }
        return ['items' => $items, 'through' => $through];
    }

    /** @param list<int> $items */
    private function acknowledge(array $items, int $through): int
    {
        $sql = str_replace('IN (?)', 'IN (' . implode(',', array_fill(0, count($items), '?')) . ')', self::sql('ACKNOWLEDGE_SQL'));
        $statement = $this->db->prepare($sql);
        $statement->execute([...$items, $through]);
        return $statement->rowCount();
    }

    private function acknowledgeAll(int $through): int
    {
        $statement = $this->db->prepare(self::sql('ACKNOWLEDGE_ALL_SQL'));
        $statement->execute([$through]);
        return $statement->rowCount();
    }

    private static function sql(string $constant): string
    {
        $sql = (new ReflectionClassConstant(ChangeJournal::class, $constant))->getValue();
        self::assertIsString($sql);
        return $sql;
    }
}
