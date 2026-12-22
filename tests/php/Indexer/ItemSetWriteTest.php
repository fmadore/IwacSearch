<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Indexer;

use IwacSearch\Indexer\ItemEventListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which item set writes journal the set's members whatever they say (#133).
 * Members index only their public sets' IDs, so removing a set changes their
 * documents and an ordinary update does not; an update of the press set used
 * to queue the whole press corpus. The update that makes a set public or
 * private needs the catalog to tell, so the integration suite covers it.
 */
#[CoversClass(ItemEventListener::class)]
final class ItemSetWriteTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function operations(): iterable
    {
        yield 'create' => ['create', false];
        yield 'update' => ['update', false];
        yield 'delete' => ['delete', true];
        yield 'batch_create' => ['batch_create', false];
        yield 'batch_update' => ['batch_update', false];
        yield 'batch_delete' => ['batch_delete', true];
    }

    #[DataProvider('operations')]
    public function testOnlyRemovingASetJournalsItsMembers(string $operation, bool $members): void
    {
        self::assertSame($members, ItemEventListener::changesSetMembership($operation));
    }

    public function testEveryWriteOperationIsClassified(): void
    {
        $classified = array_map(static fn (array $case): string => $case[0], iterator_to_array(self::operations(), false));
        self::assertSame(ItemEventListener::WRITE_OPERATIONS, $classified);
        self::assertFalse(ItemEventListener::changesSetMembership('read'));
    }
}
