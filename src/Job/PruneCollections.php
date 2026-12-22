<?php

declare(strict_types=1);

namespace IwacSearch\Job;

use Doctrine\DBAL\Connection;
use IwacSearch\Indexer\CollectionRetention;
use Psr\Log\LoggerInterface;
use Typesense\Client as TypesenseClient;

/** The maintenance page's cleanup button (see CollectionRetention). */
final class PruneCollections extends AbstractTypesenseJob
{
    protected function label(): string
    {
        return 'index generation cleanup';
    }

    protected function operate(
        TypesenseClient $typesense,
        string $moduleRoot,
        LoggerInterface $logger
    ): array {
        /** @var Connection $connection */
        $connection = $this->getServiceLocator()->get('Omeka\Connection');

        return ['collections' => (new CollectionRetention($connection, $typesense, $logger))->prune()];
    }
}
