<?php

declare(strict_types=1);

namespace IwacSearch\Indexer;

use Closure;
use Doctrine\DBAL\Connection;
use Laminas\EventManager\Event;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/** Journal writes and dependencies while holding the short cutover gate. No Typesense I/O. */
final class ItemEventListener
{
    /**
     * Omeka API operations that change data. Module.php filters on this list
     * before resolving the listener, so reads never build the indexing graph.
     */
    public const WRITE_OPERATIONS = ['create', 'update', 'delete', 'batch_create', 'batch_update', 'batch_delete'];

    private bool $scheduled = false;
    private readonly WriteGate $gate;
    private readonly ChangeJournal $journal;

    /** @param Closure(): void $dispatch */
    public function __construct(
        private readonly Connection $connection,
        private readonly Closure $dispatch,
        private readonly LoggerInterface $logger = new NullLogger(),
        ?WriteGate $gate = null,
    ) {
        // One stripe of the mutation gate: concurrent saves do not wait for
        // each other, only for the drain snapshot or the rebuild cutover.
        $this->gate = $gate ?? new WriteGate(MutationLock::writer($connection));
        $this->journal = new ChangeJournal($connection);
    }

    public static function isWriteOperation(mixed $operation): bool
    {
        return in_array($operation, self::WRITE_OPERATIONS, true);
    }

    /**
     * Whether a write to an item set changes what its members' documents say.
     *
     * Members index only the IDs of their sets (`item_set_ids`, the country of
     * a per-country set, the Notices split), never a set's title, description
     * or visibility, and an item set write does not edit membership: that is
     * saved on the item. So only removing the set changes its members. An
     * update used to journal every member, which for the press set is the
     * whole press corpus (~16,700 items), each hidden from public search
     * until drained, for an edit that changes nothing in the index.
     */
    public static function changesSetMembership(mixed $operation): bool
    {
        return in_array($operation, ['delete', 'batch_delete'], true);
    }

    /**
     * Release gate levels left by writes that never reached their post event
     * (see WriteGate). Cheap; Module calls it on API reads once this listener
     * exists, so a job that caught a failed write does not keep the gate.
     */
    public function settle(): void
    {
        $this->gate->settle();
    }

    /**
     * @param Event<object, array<string, mixed>> $event api.execute.pre: the
     *   adapter is its target, the API request its `request` param
     */
    public function onBeforeWrite(Event $event, string $resource): void
    {
        $request = $event->getParam('request');
        if (!$this->isWrite($request)) {
            return;
        }
        $this->gate->enter($request);
        try {
            $ids = $this->ids($request);
            $affected = $resource === 'items' ? $ids : [];
            if ($ids !== []) {
                if ($resource === 'items') {
                    // Capture before deletes remove value_resource links. Also refresh
                    // denormalized titles when ANY linked resource is edited.
                    $linked = $this->connection->fetchFirstColumn(
                        'SELECT DISTINCT resource_id FROM `value` WHERE value_resource_id IN (?)',
                        [$ids],
                        [Connection::PARAM_INT_ARRAY]
                    );
                    array_push($affected, ...array_map('intval', $linked));
                } elseif ($resource === 'media') {
                    $affected = array_map('intval', $this->connection->fetchFirstColumn(
                        'SELECT DISTINCT item_id FROM media WHERE id IN (?)',
                        [$ids],
                        [Connection::PARAM_INT_ARRAY]
                    ));
                } elseif ($resource === 'item_sets') {
                    // A value linking the set carries its title and visibility
                    // into the referrer's document, as for items.
                    $affected = array_map('intval', $this->connection->fetchFirstColumn(
                        'SELECT DISTINCT resource_id FROM `value` WHERE value_resource_id IN (?)',
                        [$ids],
                        [Connection::PARAM_INT_ARRAY]
                    ));
                    if (method_exists($request, 'getOperation') && self::changesSetMembership($request->getOperation())) {
                        array_push($affected, ...array_map('intval', $this->connection->fetchFirstColumn(
                            'SELECT DISTINCT item_id FROM item_item_set WHERE item_set_id IN (?)',
                            [$ids],
                            [Connection::PARAM_INT_ARRAY]
                        )));
                    }
                }
            }
            // Persist tombstones/dependencies before a delete can remove them,
            // durably: if the process dies after the write commits, before the
            // post event, these rows still bring the drain back to them.
            // Workers snapshot only after the mutation gate has been released.
            $affected = array_values(array_unique($affected));
            $this->journal->append($affected);
            $this->gate->remember($request, $affected);
        } catch (Throwable $e) {
            $this->gate->leave($request);
            throw $e;
        }
    }

    /**
     * @param Event<object, array<string, mixed>> $event api.execute.post: as
     *   the pre event, plus the API response as its `response` param
     */
    public function onAfterWrite(Event $event, string $resource): void
    {
        $request = $event->getParam('request');
        if (!$this->isWrite($request)) {
            return;
        }
        try {
            // Null when the pre event was skipped (`initialize => false`):
            // then there are no captured dependencies and no gate level to give back.
            $ids = $this->gate->pending($request) ?? [];
            $response = $event->getParam('response');
            $content = $response?->getContent();
            foreach (is_array($content) ? $content : [$content] as $representation) {
                if (!is_object($representation)) {
                    continue;
                }
                if ($resource === 'items' && method_exists($representation, 'getId')) {
                    $ids[] = (int) $representation->getId();
                } elseif ($resource === 'media' && method_exists($representation, 'getItem')) {
                    $parent = $representation->getItem();
                    if ($parent !== null) {
                        $ids[] = (int) $parent->getId();
                    }
                } elseif ($resource === 'items' && method_exists($representation, 'id')) {
                    $ids[] = (int) $representation->id();
                } elseif ($resource === 'media' && method_exists($representation, 'item')) {
                    $parent = $representation->item();
                    if ($parent !== null) {
                        $ids[] = (int) $parent->id();
                    }
                }
            }
            $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
            // Journal the pre event's IDs again, now the write has committed:
            // the IDs a create generates are only known here, and a row newer
            // than any snapshot that could have read the old state keeps the
            // drain self-correcting where the gate did not exclude it (old and
            // new code overlapping at a deploy). The drain applies each item
            // once per batch and acknowledges both copies together
            // (ChangeJournal::batch()), so the repeat costs no second pass.
            $this->journal->append($ids);
            if ($ids !== [] && !$this->scheduled) {
                $this->scheduled = true;
                // Dispatch once after all nested/batch events have appended their IDs.
                register_shutdown_function(function (): void {
                    try {
                        ($this->dispatch)();
                    } catch (Throwable $e) {
                        $this->logger->error('IwacSearch pending changes need retry', ['error' => $e->getMessage()]);
                    }
                });
            }
        } finally {
            $this->gate->leave($request);
        }
    }

    /** @phpstan-assert-if-true object $request */
    private function isWrite(mixed $request): bool
    {
        return is_object($request) && method_exists($request, 'getOperation')
            && self::isWriteOperation($request->getOperation());
    }

    /** @return list<int> */
    private function ids(object $request): array
    {
        $ids = method_exists($request, 'getIds') ? (array) $request->getIds() : [];
        if ($ids === [] && method_exists($request, 'getId')) {
            $ids = [$request->getId()];
        }
        return array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
    }
}
