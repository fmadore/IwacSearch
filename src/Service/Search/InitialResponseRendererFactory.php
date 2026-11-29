<?php

declare(strict_types=1);

namespace IwacSearch\Service\Search;

use IwacSearch\Indexer\ChangeJournal;
use IwacSearch\IwacInstance;
use IwacSearch\Log\LoggerResolver;
use IwacSearch\Search\InitialResponseRenderer;
use IwacSearch\Search\SnapshotCache;
use IwacSearch\Service\TypesenseClientLazy;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

/**
 * Builds the SSR renderer with a lazy TypesenseClient factory so a
 * missing Docker secret or unreachable Typesense is a render-time
 * fallback (null response) rather than a request-time crash.
 */
final class InitialResponseRendererFactory implements FactoryInterface
{
    /**
     * @param  mixed $requestedName
     * @param  array<string, mixed>|null $options
     */
    public function __invoke(
        ContainerInterface $container,
        $requestedName,
        ?array $options = null
    ): InitialResponseRenderer {
        $config = $container->get('Config')['iwac_search'] ?? [];
        // 0 stores no snapshots (what a dev instance wants while iterating
        // on the schema or the mappers); the outage breaker still works.
        $ttl = (int) ($config['ssr_cache']['ttl_seconds'] ?? 30);

        return new InitialResponseRenderer(
            clientFactory:     TypesenseClientLazy::fromContainer($container),
            logger:            LoggerResolver::fromContainer($container),
            defaultCollection: IwacInstance::CONTENT_ALIAS,
            cache:             new SnapshotCache($ttl),
            cacheVersion:      static fn(): string => (new ChangeJournal($container->get('Omeka\Connection')))->cacheVersion(),
            // Pending changes are excluded from the snapshot; more than the
            // bound skips it (the client's scoped key carries the same list).
            hiddenIds:         static function () use ($container): ?array {
                $pending = (new ChangeJournal($container->get('Omeka\Connection')))->pendingIds(ChangeJournal::HIDDEN_LIMIT);
                return $pending['complete'] ? $pending['ids'] : null;
            },
        );
    }
}
