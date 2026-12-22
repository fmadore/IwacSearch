<?php

declare(strict_types=1);

namespace IwacSearch\Indexer;

use IwacSearch\Indexer\Exception\ReindexCancelledException;
use IwacSearch\Indexer\Exception\VerificationException;
use IwacSearch\Indexer\Mapper\IndexEntityMapper;
use IwacSearch\IwacInstance;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Builds the INDEX (authority) collection — the entity browse surface.
 *
 * No database pass of its own: it iterates the EntityAuthority cache,
 * merging in each entity's occurrence aggregate (frequency / first–last year
 * / countries). ReindexOrchestrator fills both in its second, metadata-only
 * pass over the catalog, so this MUST run after it.
 *
 * Same safety property as {@see Reindexer}: a fresh timestamped collection,
 * dropped on any failure and never promoted here.
 */
final class IndexReindexer
{
    private const BATCH_SIZE = 200;

    public function __construct(
        private readonly CollectionOps $ops,
        private readonly SchemaLoader $schemaLoader,
        private readonly EntityAuthority $authority,
        private readonly EntityOccurrences $occurrences,
        private readonly IndexEntityMapper $mapper,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly string $aliasTarget = IwacInstance::INDEX_ALIAS
    ) {
    }

    /** @var list<int> IDs of the entity documents the last run() imported. */
    private array $indexedIds = [];

    /**
     * @return array{collection: string, alias: string, indexed: int, errors: int, duration_seconds: float}
     */
    public function run(): array
    {
        $this->indexedIds = [];
        $start = microtime(true);

        if ($this->authority->size() === 0) {
            $this->logger->warning('IndexReindexer: entity authority is empty: was it built first?');
        }

        $schema   = $this->schemaLoader->loadForReindex($this->aliasTarget);
        $newName  = $schema['name'];
        $alias    = $schema['_alias_target'];

        $this->logger->info('Creating new index collection', ['name' => $newName, 'alias' => $alias]);
        $this->ops->createVersioned($schema);

        try {
            [$indexed, $errors, $rejected] = $this->ops->importAll($newName, $this->mapEntities(), self::BATCH_SIZE);
        } catch (Throwable $e) {
            $this->logger->log($e instanceof ReindexCancelledException ? 'notice' : 'error', 'Index reindex did not finish; dropping half-built collection', [
                'collection' => $newName,
                'error'      => $e->getMessage(),
            ]);
            $this->ops->safelyDropCollection($newName);
            throw $e;
        }

        // Every rejection blocks promotion (and drops the unpromotable build).
        if ($errors > 0) {
            $this->ops->safelyDropCollection($newName);
            throw new VerificationException(sprintf(
                'Reindex import rejected %s; refusing promotion.',
                CollectionOps::nameRejected($errors, $rejected)
            ));
        }

        return [
            'collection'       => $newName,
            'alias'            => $alias,
            'indexed'          => $indexed,
            'errors'           => $errors,
            'duration_seconds' => round(microtime(true) - $start, 2),
        ];
    }

    /**
     * IDs of the entity documents the last run() imported — the orchestrator's
     * starting point for reconciling the entity collection after replay.
     *
     * @return list<int>
     */
    public function indexedIds(): array
    {
        return $this->indexedIds;
    }

    /**
     * Map every cached entity to its index document, merging in the
     * occurrence aggregate ({@see EntityOccurrences}).
     *
     * @return \Generator<array<string,mixed>>
     */
    private function mapEntities(): \Generator
    {
        foreach ($this->authority->entities() as $entity) {
            $doc = $this->mapper->map($entity, $this->occurrences->aggregate($entity['id']));
            if ($doc === null) {
                continue;
            }
            $this->indexedIds[] = $entity['id'];
            yield $doc;
        }
    }
}
