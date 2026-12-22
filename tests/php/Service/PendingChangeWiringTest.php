<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Service;

use IwacSearch\Controller\SearchController;
use IwacSearch\Search\InitialResponseRenderer;
use IwacSearch\Search\TypesenseSearchKeyProvider;
use IwacSearch\Service\Search\InitialResponseRendererFactory;
use IwacSearch\Service\SearchControllerFactory;
use IwacSearch\Tests\Support\ArrayContainer;
use IwacSearch\Tests\Support\CallLog;
use IwacSearch\Tests\Support\FakeSettings;
use IwacSearch\Tests\Support\PendingChangesConnection;
use IwacSearch\Tests\Support\RecordingKeyMinter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionParameter;
use ReflectionProperty;
use Typesense\Client as TypesenseClient;
use Typesense\MultiSearch;

/**
 * A resource whose change is still in the journal may be a withdrawal, so
 * both ways a visitor reaches the index must leave it out: the scoped key and
 * the server-side first page. Each class is tested for doing so when it is
 * given the journal; this holds the factories to giving it.
 */
#[CoversClass(SearchControllerFactory::class)]
#[CoversClass(InitialResponseRendererFactory::class)]
final class PendingChangeWiringTest extends TestCase
{
    private CallLog $searches;

    protected function setUp(): void
    {
        $this->searches = new CallLog();
    }

    private function container(): ArrayContainer
    {
        $client = (new ReflectionClass(TypesenseClient::class))->newInstanceWithoutConstructor();
        $client->multiSearch = new class ($this->searches) extends MultiSearch {
            public function __construct(private CallLog $searches)
            {
            }

            /**
             * @param  array<string, mixed> $searches
             * @param  array<string, mixed> $queryParameters
             * @return array<string, mixed>
             */
            public function perform(array $searches, array $queryParameters = []): array
            {
                $this->searches->record($searches);
                return ['results' => [['hits' => [], 'found' => 0]]];
            }
        };
        $connection = (new ReflectionClass(PendingChangesConnection::class))->newInstanceWithoutConstructor();
        $services = [
            'Config' => ['iwac_search' => ['ssr_cache' => ['ttl_seconds' => 0], 'public_search_key' => ['collections' => ['*']]]],
            'Omeka\Connection' => $connection,
            'Omeka\Settings' => new FakeSettings([TypesenseSearchKeyProvider::SETTINGS_KEY => 'parent-key']),
            TypesenseClient::class => $client,
        ];
        return new ArrayContainer($services + [
            InitialResponseRenderer::class => (new InitialResponseRendererFactory())(new ArrayContainer($services), ''),
        ]);
    }

    public function testTheServerRenderedPageLeavesPendingChangesOut(): void
    {
        $this->container()->get(InitialResponseRenderer::class)->render(['collection_alias' => 'iwac_current']);

        self::assertSame('is_public:=true && id:!=[41,7]', $this->searches->entries[0]['searches'][0]['filter_by']);
    }

    public function testTheVisitorsKeyLeavesPendingChangesOut(): void
    {
        $controller = (new SearchControllerFactory())($this->container(), SearchController::class);
        $provider = (new ReflectionProperty($controller, 'keyProvider'))->getValue($controller);
        self::assertInstanceOf(TypesenseSearchKeyProvider::class, $provider);

        $params = RecordingKeyMinter::decode($provider->mintPublicScopedKey()['key'])['params'];
        self::assertSame('is_public:=true && id:!=[41,7]', $params['filter_by']);
    }

    /** Left optional, forgetting the argument is silent: nothing fails, withdrawn documents reappear. */
    public function testNeitherClassCanBeBuiltWithoutSayingWhatIsPending(): void
    {
        self::assertFalse((new ReflectionParameter([TypesenseSearchKeyProvider::class, '__construct'], 'pendingIds'))->isOptional());
        self::assertFalse((new ReflectionParameter([InitialResponseRenderer::class, '__construct'], 'hiddenIds'))->isOptional());
    }
}
