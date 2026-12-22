<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Indexer;

use IwacSearch\Indexer\CollectionOps;
use IwacSearch\Indexer\Exception\ReindexCancelledException;
use IwacSearch\Indexer\Exception\VerificationException;
use IwacSearch\Tests\Support\FakeTypesense;
use IwacSearch\Tests\Support\MemoryGenerationLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Typesense\Client as TypesenseClient;

/**
 * `promote()` is the code that protects live search: it decides whether a
 * freshly-built collection is healthy enough to swap the public alias onto.
 * Get it wrong and a systemic import failure (a schema/field-type mismatch
 * rejects every document) puts an EMPTY collection live and drops the last
 * good one — the corpus disappears from the public site until someone
 * notices and reindexes.
 *
 * Nothing here talks to a server; {@see FakeTypesense} stands in.
 */
#[CoversClass(CollectionOps::class)]
final class CollectionOpsTest extends TestCase
{
    private FakeTypesense $server;

    protected function setUp(): void
    {
        $this->server = new FakeTypesense();
    }

    private function ops(?MemoryGenerationLedger $ledger = null): CollectionOps
    {
        $client = $this->server->client();
        return new CollectionOps(static fn(): TypesenseClient => $client, ledger: $ledger);
    }

    // ── The health guard ─────────────────────────────────────────────────

    public function testPromoteSwapsTheAliasOnAHealthyImport(): void
    {
        $this->server->seedCollection('iwac_v1_old');
        $this->server->aliases['iwac_current'] = 'iwac_v1_old';
        $this->server->seedCollection('iwac_v1_new');

        $this->ops()->promote('iwac_current', 'iwac_v1_new', 14000, 0);

        self::assertSame('iwac_v1_new', $this->server->aliases['iwac_current']);
        self::assertSame([], $this->server->dropped);
    }

    public function testPromoteRefusesWhenNothingWasIndexed(): void
    {
        $this->server->aliases['iwac_current'] = 'iwac_v1_old';
        $this->server->seedCollection('iwac_v1_old');
        $this->server->seedCollection('iwac_v1_new');

        $this->expectException(VerificationException::class);
        $this->expectExceptionMessage('the previous collection stays live');

        try {
            $this->ops()->promote('iwac_current', 'iwac_v1_new', 0, 0);
        } finally {
            // The whole point: live search is untouched, and the half-built
            // collection is cleaned up rather than left leaking RAM.
            self::assertSame('iwac_v1_old', $this->server->aliases['iwac_current']);
            self::assertArrayHasKey('iwac_v1_old', $this->server->collections);
            self::assertSame(['iwac_v1_new'], $this->server->dropped);
        }
    }

    public function testPromoteRefusesEvenOneRejectedDocument(): void
    {
        // A rejected document is missing from search, so the build is not
        // the catalog: there is no tolerated "bad tail".
        $this->server->aliases['iwac_current'] = 'iwac_v1_old';
        $this->server->seedCollection('iwac_v1_old');
        $this->server->seedCollection('iwac_v1_new');

        try {
            $this->ops()->promote('iwac_current', 'iwac_v1_new', 999, 1);
            self::fail('one rejected document must refuse the swap');
        } catch (VerificationException $e) {
            self::assertStringContainsString('999 indexed, 1 errors', $e->getMessage());
        }

        self::assertSame('iwac_v1_old', $this->server->aliases['iwac_current']);
        self::assertSame(['iwac_v1_new'], $this->server->dropped);
    }

    public function testACancelledPromotionNeverSwaps(): void
    {
        $client = $this->server->client();
        $ops = new CollectionOps(static fn (): TypesenseClient => $client, shouldStop: static fn (): bool => true);
        $this->server->aliases['iwac_current'] = 'iwac_v1_old';

        $this->expectException(ReindexCancelledException::class);
        try {
            $ops->promote('iwac_current', 'iwac_v1_new', 10, 0);
        } finally {
            self::assertSame('iwac_v1_old', $this->server->aliases['iwac_current']);
        }
    }

    public function testPromoteHandlesAFirstEverBuildWithNoPreviousCollection(): void
    {
        $this->server->seedCollection('iwac_v1_new');

        $this->ops()->promote('iwac_current', 'iwac_v1_new', 10, 0);

        self::assertSame('iwac_v1_new', $this->server->aliases['iwac_current']);
        self::assertSame([], $this->server->dropped);
    }

    public function testPromoteDoesNotDropThePreviousCollectionWhenItIsAlsoTheNewOne(): void
    {
        // Defensive: a re-promote of the live collection must not delete it.
        $this->server->seedCollection('iwac_v1_new');

        $this->ops()->promote('iwac_current', 'iwac_v1_new', 10, 0);

        self::assertSame([], $this->server->dropped);
        self::assertArrayHasKey('iwac_v1_new', $this->server->collections);
    }

    // ── The generation ledger ────────────────────────────────────────────
    //
    // Promotion never deletes anything (GenerationCleanup does, from the
    // ledger); what CollectionOps owes the ledger is to record a build before
    // creating it and to forget a collection only once it is really gone.

    public function testABuildIsRecordedBeforeItsCollectionIsCreated(): void
    {
        // A create whose response is lost after Typesense accepted it must
        // still leave a record, or the collection leaks with nobody owning it.
        $ledger = new MemoryGenerationLedger();
        $this->server->createFailure = new RuntimeException('read timed out');

        try {
            $this->ops($ledger)->createVersioned([
                'name' => 'iwac_v1_20260101_000000_aaaaaaaaaaaa',
                'fields' => [],
                '_alias_target' => 'iwac_current',
            ]);
            self::fail('the create failure must propagate');
        } catch (RuntimeException) {
        }

        self::assertSame(['alias' => 'iwac_current', 'status' => 'building'], $ledger->rows['iwac_v1_20260101_000000_aaaaaaaaaaaa']);
    }

    public function testADroppedBuildIsForgotten(): void
    {
        $ledger = new MemoryGenerationLedger();
        $ops = $this->ops($ledger);
        $ops->createVersioned(['name' => 'iwac_v1_new', 'fields' => [], '_alias_target' => 'iwac_current']);

        self::assertTrue($ops->safelyDropCollection('iwac_v1_new'));
        self::assertSame([], $ledger->rows);
        self::assertSame(['iwac_v1_new'], $this->server->dropped);
    }

    public function testAnAlreadyAbsentCollectionCountsAsDropped(): void
    {
        $ledger = new MemoryGenerationLedger();
        $ledger->recordBuilding('iwac_v1_gone', 'iwac_current');

        self::assertTrue($this->ops($ledger)->safelyDropCollection('iwac_v1_gone'));
        self::assertSame([], $ledger->rows);
    }

    public function testAFailedDropKeepsTheLedgerRowForTheNextCleanup(): void
    {
        $ledger = new MemoryGenerationLedger();
        $this->server->seedCollection('iwac_v1_stuck');
        $ledger->recordBuilding('iwac_v1_stuck', 'iwac_current');
        $this->server->dropFailure = new RuntimeException('connection refused');

        self::assertFalse($this->ops($ledger)->safelyDropCollection('iwac_v1_stuck'));
        self::assertSame('building', $ledger->rows['iwac_v1_stuck']['status']);
    }

    public function testARefusedPromotionDropsAndForgetsTheBuild(): void
    {
        $ledger = new MemoryGenerationLedger();
        $ops = $this->ops($ledger);
        $this->server->aliases['iwac_current'] = 'iwac_v1_old';
        $ops->createVersioned(['name' => 'iwac_v1_new', 'fields' => [], '_alias_target' => 'iwac_current']);

        try {
            $ops->promote('iwac_current', 'iwac_v1_new', 0, 0);
            self::fail('an empty build must be refused');
        } catch (RuntimeException) {
        }

        self::assertSame([], $ledger->rows);
        self::assertSame('iwac_v1_old', $this->server->aliases['iwac_current']);
    }

    public function testAliasTargetsListsEveryAliasedCollection(): void
    {
        $this->server->aliases = ['iwac_current' => 'iwac_v1_a', 'iwac_index_current' => 'iwac_index_v1_a', 'other' => 'iwac_v1_a'];

        self::assertSame(['iwac_v1_a', 'iwac_index_v1_a'], $this->ops()->aliasTargets());
    }

    public function testSafelyDropCollectionSwallowsFailures(): void
    {
        $this->server->dropFailure = new RuntimeException('connection refused');

        $this->ops()->safelyDropCollection('iwac_v1_old');

        self::assertSame([], $this->server->dropped);
    }

    // ── Import + alias plumbing ──────────────────────────────────────────

    public function testImportAllBatchesAndTalliesResults(): void
    {
        $this->server->seedCollection('c');
        $docs = [];
        for ($i = 1; $i <= 25; $i++) {
            $docs[] = ['id' => (string) $i];
        }

        [$indexed, $errors] = $this->ops()->importAll('c', $docs, 10);

        self::assertSame([25, 0], [$indexed, $errors]);
        self::assertCount(25, $this->server->collections['c']);
    }

    public function testImportAllCountsRejectedDocumentsSeparately(): void
    {
        $this->server->seedCollection('c');
        $this->server->importDecision = static fn(array $doc): bool => ($doc['id'] ?? '') !== '2';

        [$indexed, $errors] = $this->ops()->importAll('c', [
            ['id' => '1'],
            ['id' => '2'],
            ['id' => '3'],
        ], 2);

        self::assertSame([2, 1], [$indexed, $errors]);
    }

    public function testImportAllHandlesAnEmptyStreamWithoutCallingTheServer(): void
    {
        self::assertSame([0, 0, []], $this->ops()->importAll('c', [], 10));
        self::assertSame([], $this->server->collections);
    }

    public function testImportAllPreservesUnicodeAndSlashesUnescaped(): void
    {
        $this->server->seedCollection('c');

        $this->ops()->importAll('c', [[
            'id' => '1',
            'title' => "Côte d'Ivoire / الإسلام",
            'omeka_url' => 'https://islam.zmo.de/s/afrique_ouest/item/1',
        ]], 10);

        self::assertSame(
            "Côte d'Ivoire / الإسلام",
            $this->server->collections['c'][0]['title']
        );
    }

    public function testResolveAliasTargetReturnsNullWhenTheAliasIsAbsent(): void
    {
        // A first-ever build: the alias doesn't exist yet, and that must not
        // be an error.
        self::assertNull($this->ops()->resolveAliasTarget('iwac_current'));

        $this->server->aliases['iwac_current'] = 'iwac_v1_x';
        self::assertSame('iwac_v1_x', $this->ops()->resolveAliasTarget('iwac_current'));
    }

    public function testCreateVersionedStripsTheLoaderPrivateKey(): void
    {
        $this->ops()->createVersioned([
            'name' => 'iwac_v1_20260101_000000',
            'fields' => [['name' => 'id', 'type' => 'string']],
            '_alias_target' => 'iwac_current',
        ]);

        // Typesense rejects unknown top-level schema keys, so the loader's
        // bookkeeping must not reach it.
        self::assertArrayHasKey('iwac_v1_20260101_000000', $this->server->collections);
        self::assertSame(['name', 'fields'], array_keys($this->server->created[0]));
    }

    public function testDeleteDocumentsCountsOnlyWhatExisted(): void
    {
        $this->server->collections['c'] = [['id' => '42'], ['id' => '43']];

        self::assertSame(1, $this->ops()->deleteDocuments('c', ['42', '999']));
        self::assertSame(0, $this->ops()->deleteDocuments('c', ['42']));
        self::assertSame(0, $this->ops()->deleteDocuments('c', []), 'nothing to delete sends nothing');
        self::assertCount(2, $this->server->filterDeletes);
        self::assertSame([['id' => '43']], $this->server->collections['c']);
    }

    public function testTruncatedImportResponseCannotLookSuccessful(): void
    {
        $this->server->importResponse = '{"success":true}';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('count does not match');
        $this->ops()->flushBatch('c', [['id' => '1'], ['id' => '2']]);
    }

    public function testMalformedImportOutcomeCannotLookSuccessful(): void
    {
        $this->server->importResponse = '{"success":"true"}';
        $this->expectException(RuntimeException::class);
        $this->ops()->flushBatch('c', [['id' => '1']]);
    }

    public function testADocumentThatCannotBeJsonIsRejectedAloneAndNeverSent(): void
    {
        // Typesense answers one line per document it was sent, so the
        // outcomes must be matched to those, not to the original batch.
        $this->server->importDecision = static fn (array $doc): bool => $doc['id'] !== '3';

        $result = $this->ops()->flushBatch('c', [
            ['id' => '1', 'ocr_text' => "\xB1\x31"],
            ['id' => '2', 'ocr_text' => 'été'],
            ['id' => '3', 'ocr_text' => 'refused by the server'],
            ['id' => '4', 'ocr_text' => 'fine'],
        ]);

        self::assertSame([2, 2, ['1', '3'], ['1']], $result);
        self::assertSame(['2', '4'], array_column($this->server->collections['c'], 'id'));
    }

    public function testABatchWithNothingToSendMakesNoRequest(): void
    {
        $this->server->importResponse = 'any answer would be malformed';

        self::assertSame([0, 1, ['1'], ['1']], $this->ops()->flushBatch('c', [['id' => '1', 'ocr_text' => "\xB1"]]));
    }

    public function testAnImportReportsEveryRejectedIdAcrossItsBatches(): void
    {
        $this->server->importDecision = static fn (array $doc): bool => (int) $doc['id'] % 3 !== 0;
        $docs = array_map(static fn (int $id): array => ['id' => (string) $id], range(1, 7));

        self::assertSame([5, 2, ['3', '6']], $this->ops()->importAll('c', $docs, 2));
    }

    public function testRejectedDocumentsAreNamedWithinReason(): void
    {
        self::assertSame('1 document (12)', CollectionOps::nameRejected(1, ['12']));
        self::assertSame('2 documents (12, 34)', CollectionOps::nameRejected(2, ['12', '34']));
        self::assertSame('11 documents (1, 2, 3, 4, 5, 6, 7, 8, 9, 10, …)', CollectionOps::nameRejected(11, array_map('strval', range(1, 11))));
        self::assertSame('3 documents', CollectionOps::nameRejected(3, []));
    }
}
