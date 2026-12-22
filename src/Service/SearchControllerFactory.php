<?php

declare(strict_types=1);

namespace IwacSearch\Service;

use IwacSearch\Controller\SearchController;
use IwacSearch\Indexer\AdvisoryLock;
use IwacSearch\Indexer\ChangeJournal;
use IwacSearch\Indexer\DatabaseLock;
use IwacSearch\Log\LoggerResolver;
use IwacSearch\Search\HealthProbe;
use IwacSearch\Search\InitialResponseRenderer;
use IwacSearch\Search\TypesenseSearchKeyProvider;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Laminas\View\Renderer\PhpRenderer;
use Psr\Container\ContainerInterface;

/**
 * Builds the SearchController with its real dependencies.
 *
 * Wires:
 *   - TypesenseSearchKeyProvider — mints scoped keys on /discovery/token
 *   - InitialResponseRenderer    — the SSR first page (admin key, public
 *                                  constraints applied explicitly)
 *   - HealthProbe                — /discovery/health: its own short-timeout
 *                                  clients and the change journal's backlog
 *   - module config              — typesense conn + scoped-key constraints
 *   - the iwacLocale() helper    — lazily, for the redirects into a site
 *
 * The TypesenseClient itself is not injected into the controller — the
 * key provider, the SSR renderer and the health probe own every
 * server-side Typesense call, and live searches go from the browser
 * through /search-api/.
 */
class SearchControllerFactory implements FactoryInterface
{
    /**
     * @param  mixed $requestedName
     * @param  array<string, mixed>|null $options
     */
    public function __invoke(
        ContainerInterface $container,
        $requestedName,
        ?array $options = null
    ): SearchController {
        $config = $container->get('Config')['iwac_search'] ?? [];

        $logger = LoggerResolver::fromContainer($container);

        // Collection scope of the search-only parent key. Read from config so
        // a deployment with custom alias names can match them without a code
        // change; the default is the anchored alias-only scope, and the
        // provider re-mints when the scope changes. A malformed value falls
        // back to the default rather than minting a key nobody can search
        // with.
        $scope = $config['public_search_key']['collections'] ?? null;
        $scope = is_array($scope) && $scope !== [] ? array_values(array_map('strval', $scope)) : null;

        $keyProvider = new TypesenseSearchKeyProvider(
            // Lazy TypesenseClient (see TypesenseClientLazy docblock) so a
            // missing Docker secret surfaces inside tokenAction's 503 path
            // instead of as a 500 HTML page before the action even runs.
            clientFactory:   TypesenseClientLazy::fromContainer($container),
            settings:        $container->get('Omeka\Settings'),
            // Resources whose change has not reached Typesense yet are hidden
            // from a freshly minted key (one indexed query per token request).
            pendingIds:      static fn(): array => (new ChangeJournal($container->get('Omeka\Connection')))
                ->pendingIds(ChangeJournal::HIDDEN_LIMIT),
            logger:          $logger,
            collectionScope: $scope ?? TypesenseSearchKeyProvider::DEFAULT_COLLECTION_SCOPE,
            // Resolved only on the rare request that has to MINT the parent key
            // (no secret, nothing cached), so a token request pays nothing for
            // them. The fresh read bypasses Omeka's per-request settings cache;
            // Omeka stores each setting JSON-encoded in `setting.value`.
            mintLock:        static fn(): AdvisoryLock => new DatabaseLock(
                $container->get('Omeka\Connection'),
                'search-key-bootstrap'
            ),
            freshSetting:    static function (string $id) use ($container): mixed {
                $raw = $container->get('Omeka\Connection')
                    ->executeQuery('SELECT value FROM setting WHERE id = ?', [$id])
                    ->fetchOne();
                return is_string($raw) ? json_decode($raw, true) : null;
            },
        );

        // These closures run only when /discovery/health is requested, so no
        // other action pays for them. The probe's client is NOT the shared
        // service: it waits HealthProbe::TIMEOUT_SECONDS, not the 4 s a page
        // render may.
        $health = new HealthProbe(
            clientFactory: static fn() => TypesenseClientFactory::build(
                $container,
                connectTimeout: HealthProbe::TIMEOUT_SECONDS,
                timeout:        HealthProbe::TIMEOUT_SECONDS,
                retries:        0,
            ),
            // The pending count is the journal's own definition; the age is
            // computed by the database, against the clock that stamped the
            // rows, so the server's time zone cannot skew it.
            backlog: static function () use ($container): array {
                $connection = $container->get('Omeka\Connection');
                $status = (new ChangeJournal($connection))->status();
                $age = $status['oldest'] === null ? null : (int) $connection
                    ->executeQuery('SELECT TIMESTAMPDIFF(SECOND, ?, NOW())', [$status['oldest']])
                    ->fetchOne();
                return ['pending' => $status['pending'], 'oldest_seconds' => $age];
            },
            // One search with a visitor's own kind of key, which also replaces
            // a cached parent key that no longer exists on the server.
            publicSearch: static function () use ($container, $keyProvider): void {
                $keyProvider->checkPublicSearch(static fn(string $key) => TypesenseClientFactory::withKey(
                    $container,
                    $key,
                    connectTimeout: HealthProbe::TIMEOUT_SECONDS,
                    timeout:        HealthProbe::TIMEOUT_SECONDS,
                    retries:        0,
                ));
            },
            logger: $logger,
        );

        return new SearchController(
            keyProvider:        $keyProvider,
            initialRenderer:    $container->get(InitialResponseRenderer::class),
            config:             $config,
            logger:             $logger,
            health:             $health,
            // Resolved only when a legacy URL is redirected into a site, so
            // the redirect lands on that site's own-language route.
            locale:             static function () use ($container): string {
                $view = $container->get('ViewRenderer');
                return $view instanceof PhpRenderer ? $view->iwacLocale() : 'fr';
            },
        );
    }
}
