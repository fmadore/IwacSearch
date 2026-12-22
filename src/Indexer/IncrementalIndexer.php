<?php

declare(strict_types=1);

namespace IwacSearch\Indexer;

use Doctrine\DBAL\Connection;
use IwacSearch\Indexer\Mapper\AbstractMapper;
use IwacSearch\Indexer\Mapper\IndexEntityMapper;
use IwacSearch\Indexer\Mapper\MapperRegistry;
use IwacSearch\IwacInstance;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Strict indexing core. Jobs acknowledge only successful writes; the live
 * drain alone tolerates documents Typesense rejects (see applySnapshot()).
 *
 * @phpstan-import-type AuthorityEntity from EntityAuthority
 */
final class IncrementalIndexer
{
    /**
     * Occurrence aggregates an entity document carries. They refresh on a full
     * rebuild only, so an incremental authority update reads them back from
     * the existing document and keeps them.
     */
    private const AGGREGATE_FIELDS = ['frequency', 'authored_count', 'country_ss', 'first_year', 'last_year', 'mentions_by_year_s'];

    public function __construct(
        private readonly CollectionOps $ops,
        private readonly OmekaSourceReader $reader,
        private readonly MapperRegistry $mappers,
        private readonly EntityAuthority $authority,
        private readonly string $collectionAlias = IwacInstance::CONTENT_ALIAS,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?string $indexAlias = IwacInstance::INDEX_ALIAS,
        private readonly ?CountryResolver $countries = null,
    ) {
    }

    /**
     * The one wiring of the incremental graph — used by the DrainChanges job
     * (via its service factory), `cli/maintenance.php drain`, and the rebuild
     * cutover, so the three cannot drift apart.
     *
     * @param string      $collection Content collection (or alias) to write.
     * @param string|null $index      Entity collection (or alias); null = content only.
     */
    public static function create(
        CollectionOps $ops,
        Connection $connection,
        string $moduleRoot,
        string $collection = IwacInstance::CONTENT_ALIAS,
        ?string $index = IwacInstance::INDEX_ALIAS,
        LoggerInterface $logger = new NullLogger(),
    ): self {
        $authority = new EntityAuthority();
        $countries = new CountryResolver($moduleRoot . '/data/newspaper-countries.json');
        return new self(
            $ops,
            new OmekaSourceReader($connection),
            MapperRegistry::default($authority, $countries),
            $authority,
            $collection,
            $logger,
            $index,
            $countries,
        );
    }

    /**
     * @param  list<int> $itemIds
     * @return array{content: array<int, ?string>, entity: array<int, bool>} see applySnapshot()
     */
    public function reindexItems(array $itemIds): array
    {
        $outcome = ['content' => [], 'entity' => []];
        foreach (array_chunk(array_values(array_unique($itemIds)), 100) as $batch) {
            $result = $this->applySnapshot($this->snapshot($batch));
            $outcome['content'] = array_replace($outcome['content'], $result['content']);
            $outcome['entity'] = array_replace($outcome['entity'], $result['entity']);
        }
        // A new title usually reaches the index through a save, long before
        // the next rebuild: say so here too.
        $this->countries?->reportUnmapped($this->logger);
        return $outcome;
    }

    /**
     * SQL and mapping only: the consumer holds the mutation gate during this
     * short phase, then releases it before any embedding/HTTP work.
     * @param list<int> $ids
     * @return list<array{id:int, content:?array<string,mixed>, entity:AuthorityEntity|null}>
     */
    public function snapshot(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        $this->authority->invalidate();
        $rows = $this->reader->loadResources($ids, $this->mappers->allReadTerms());
        $linked = $ids;
        foreach ($rows as $row) {
            $values = $row['values']->publicMetadata();
            foreach (AbstractMapper::ENTITY_LINK_TERMS as $term) {
                array_push($linked, ...$values->linkedIds($term));
            }
        }
        $this->authority->ensureLoaded($this->reader, $linked);
        $entities = [];
        foreach ($this->authority->entities() as $entity) {
            $entities[$entity['id']] = $entity;
        }
        $snapshot = [];
        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;
            $content = null;
            if ($row !== null) {
                $mapper = $this->mappers->forClass($row['item']['class']);
                if ($mapper !== null && $mapper->itemSetIds() !== null && array_intersect($mapper->itemSetIds(), $row['item']['item_sets']) === []) {
                    $mapper = null;
                }
                $content = $mapper?->map($row['item'], $row['values'], $row['thumbnail']);
            }
            $snapshot[] = ['id' => $id, 'content' => $content, 'entity' => $entities[$id] ?? null];
        }
        return $snapshot;
    }

    /**
     * Apply one snapshot with a constant number of requests per collection:
     * one filtered delete, one aggregate read (entities), one import.
     *
     * Order: withdrawals first (entity and content deletes), then authority
     * metadata, then content — whose import may run embedding inference.
     *
     * With $tolerateRejected (the live drain), a document Typesense rejects —
     * a schema violation in the source data — or that cannot be written as
     * JSON at all is removed from its collection
     * (fail closed: its old copy may show metadata that has since changed,
     * a withdrawal included) and reported, instead of failing the batch. One
     * bad record then no longer holds every later change in the journal
     * behind it. When a collection accepted none of the documents SENT to it,
     * the failure is treated as server-side (the embedding model not loaded, a
     * schema out of step) and still throws before anything is removed from
     * either collection, so an outage never empties the index — even when the
     * other collection's import succeeded. The rebuild cutover stays strict.
     *
     * @param  list<array{id:int, content:?array<string,mixed>, entity:AuthorityEntity|null}> $snapshot
     * @return array{content: array<int, ?string>, entity: array<int, bool>, rejected: list<int>}
     *   Per ID: the content type now indexed (null = no content document),
     *   and whether an entity document now exists (only when an entity
     *   collection is maintained); plus the IDs removed after a rejection.
     */
    public function applySnapshot(array $snapshot, bool $tolerateRejected = false): array
    {
        $outcome = ['content' => [], 'entity' => [], 'rejected' => []];
        $docs = $contentDeletes = [];
        foreach ($snapshot as $change) {
            if ($change['content'] === null) {
                $contentDeletes[] = (string) $change['id'];
                $outcome['content'][$change['id']] = null;
            } else {
                $docs[] = $change['content'];
                $outcome['content'][$change['id']] = (string) ($change['content']['type_s'] ?? '');
            }
        }

        $entityDocs = $entityDeletes = [];
        if ($this->indexAlias !== null) {
            $withEntity = [];
            foreach ($snapshot as $change) {
                if ($change['entity'] !== null) {
                    $withEntity[] = (string) $change['id'];
                }
            }
            $existing = $withEntity === []
                ? []
                : $this->ops->documentsById($this->indexAlias, $withEntity, self::AGGREGATE_FIELDS);
            $mapper = new IndexEntityMapper();
            foreach ($snapshot as $change) {
                $id = (string) $change['id'];
                $prior = $existing[$id] ?? [];
                $entityDoc = $change['entity'] === null ? null : $mapper->map($change['entity'], [
                    'frequency' => (int) ($prior['frequency'] ?? 0),
                    'authored_count' => (int) ($prior['authored_count'] ?? 0),
                    'countries' => $prior['country_ss'] ?? [],
                    'first_year' => $prior['first_year'] ?? null,
                    'last_year' => $prior['last_year'] ?? null,
                ]);
                if ($entityDoc === null) {
                    $entityDeletes[] = $id;
                    $outcome['entity'][$change['id']] = false;
                    continue;
                }
                if (isset($prior['mentions_by_year_s'])) {
                    $entityDoc['mentions_by_year_s'] = $prior['mentions_by_year_s'];
                }
                $entityDocs[] = $entityDoc;
                $outcome['entity'][$change['id']] = true;
            }
            $this->ops->deleteDocuments($this->indexAlias, $entityDeletes);
        }
        $this->ops->deleteDocuments($this->collectionAlias, $contentDeletes);

        // Authority visibility/metadata is applied before potentially expensive content embeddings.
        $accepted = $rejected = $unsendable = [];
        if ($this->indexAlias !== null) {
            [$accepted[$this->indexAlias], $rejected[$this->indexAlias], $unsendable[$this->indexAlias]] = $this->import($this->indexAlias, $entityDocs, $tolerateRejected);
        }
        [$accepted[$this->collectionAlias], $rejected[$this->collectionAlias], $unsendable[$this->collectionAlias]] = $this->import($this->collectionAlias, $docs, $tolerateRejected);

        // Judged per collection, before any delete: an entity accepted beside
        // a content batch the embedding model refused wholesale must not let
        // that refusal empty the content collection (#131). A document that
        // never left this process says nothing about the server.
        foreach ($rejected as $collection => $ids) {
            $refused = count($ids) - count($unsendable[$collection]);
            if ($refused > 0 && $accepted[$collection] === 0) {
                throw new RuntimeException(sprintf('Typesense rejected every document sent to %s (%d); not removing them.', $collection, $refused));
            }
        }

        $rejectedIds = array_merge(...array_values($rejected));
        if ($rejectedIds !== []) {
            foreach ($rejected as $collection => $ids) {
                $this->ops->deleteDocuments($collection, $ids);
            }
            foreach ($rejected[$this->collectionAlias] as $id) {
                $outcome['content'][(int) $id] = null;
            }
            foreach ($this->indexAlias === null ? [] : $rejected[$this->indexAlias] as $id) {
                $outcome['entity'][(int) $id] = false;
            }
            $outcome['rejected'] = array_values(array_unique(array_map('intval', $rejectedIds)));
            $this->logger->warning('Documents could not be indexed; they are removed from search until the items are fixed and saved again', [
                'ids' => $outcome['rejected'],
            ]);
        }
        $this->logger->debug('Processed index change batch', ['items' => count($snapshot)]);
        return $outcome;
    }

    /**
     * @param  list<array<string,mixed>> $docs
     * @return array{0: int, 1: list<string>, 2: list<string>} [accepted, IDs
     *   rejected (only when tolerated), those of them that were never sent]
     */
    private function import(string $collection, array $docs, bool $tolerateRejected): array
    {
        [$ok, $failed, $rejectedIds, $unsendable] = $this->ops->flushBatch($collection, $docs);
        if ($failed === 0 && $ok === count($docs)) {
            return [$ok, [], []];
        }
        if (!$tolerateRejected || $ok + count($rejectedIds) !== count($docs)) {
            throw new RuntimeException(sprintf('Incomplete import into %s: %d accepted, rejected %s.', $collection, $ok, CollectionOps::nameRejected($failed, $rejectedIds)));
        }
        return [$ok, $rejectedIds, $unsendable];
    }
}
