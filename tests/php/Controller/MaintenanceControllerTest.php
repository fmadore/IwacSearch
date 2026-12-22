<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Controller;

use IwacSearch\Controller\Admin\MaintenanceController;
use IwacSearch\Tests\Support\CallLog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Typesense\Aliases;
use Typesense\Client as TypesenseClient;
use Typesense\Collection;
use Typesense\Collections;
use Typesense\Documents;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Health;
use Typesense\Metrics;

/**
 * The maintenance page's Typesense reads. With Typesense down, every call
 * waits out the client's timeout, so the page must stop at the first call
 * that gets no answer; with it up, the status rows come from the listings
 * the generation table already fetched, not from calls of their own.
 */
#[CoversClass(MaintenanceController::class)]
final class MaintenanceControllerTest extends TestCase
{
    /** Every Typesense call, as ['call' => name]. */
    private CallLog $calls;

    protected function setUp(): void
    {
        $this->calls = new CallLog();
    }

    /**
     * @param array<string, string>             $aliases     alias → collection
     * @param list<array<string, mixed>>        $collections listed collection rows
     * @param ?Throwable                        $failure     thrown by every call
     * @param ?Throwable                        $listFailure thrown by the collection listing only
     */
    private function client(array $aliases, array $collections, ?Throwable $failure = null, ?Throwable $listFailure = null): TypesenseClient
    {
        $calls = $this->calls;
        $answer = static function (string $call, mixed $value) use ($calls, $failure): mixed {
            $calls->record(['call' => $call]);
            if ($failure !== null) {
                throw $failure;
            }
            return $value instanceof Throwable ? throw $value : $value;
        };
        $rows = [];
        foreach ($collections as $row) {
            $rows[(string) $row['name']] = $row;
        }

        $client = (new \ReflectionClass(TypesenseClient::class))->newInstanceWithoutConstructor();
        $client->aliases = new class ($answer, $aliases) extends Aliases {
            /** @param array<string, string> $aliases */
            public function __construct(private \Closure $answer, private array $aliases)
            {
            }

            /** @return array<string, mixed> */
            public function retrieve(): array
            {
                $list = [];
                foreach ($this->aliases as $name => $collection) {
                    $list[] = ['name' => $name, 'collection_name' => $collection];
                }
                return ($this->answer)('aliases', ['aliases' => $list]);
            }
        };
        $client->collections = new class ($answer, $rows, $aliases, $listFailure) extends Collections {
            /**
             * @param array<string, array<string, mixed>> $rows
             * @param array<string, string>               $aliases
             */
            public function __construct(private \Closure $answer, private array $rows, private array $aliases, private ?Throwable $listFailure)
            {
            }

            /** @return array<mixed> */
            public function retrieve(): array
            {
                return ($this->answer)('collections', $this->listFailure ?? array_values($this->rows));
            }

            /** @param mixed $offset */
            public function offsetGet($offset): Collection
            {
                $name = $this->aliases[(string) $offset] ?? (string) $offset;
                $row = $this->rows[$name] ?? new ObjectNotFound('Not found');
                $answer = $this->answer;
                return new class ($answer, (string) $offset, $row) extends Collection {
                    /** @param array<string, mixed>|Throwable $row */
                    public function __construct(private \Closure $answer, private string $name, private array|Throwable $row)
                    {
                        $this->documents = new class ($answer, $name) extends Documents {
                            public function __construct(private \Closure $answer, private string $name)
                            {
                            }

                            /**
                             * @param  array<string, mixed> $searchParams
                             * @return array<string, mixed>
                             */
                            public function search(array $searchParams): array
                            {
                                return ($this->answer)('search ' . $this->name, ['hits' => [['document' => ['q' => 'ramadan', 'count' => 3]]]]);
                            }
                        };
                    }

                    /** @return array<string, mixed> */
                    public function retrieve(): array
                    {
                        return ($this->answer)('retrieve ' . $this->name, $this->row);
                    }
                };
            }
        };
        $client->health = new class ($answer) extends Health {
            public function __construct(private \Closure $answer)
            {
            }

            /** @return array<string, mixed> */
            public function retrieve(): array
            {
                return ($this->answer)('health', ['ok' => true]);
            }
        };
        $client->metrics = new class ($answer) extends Metrics {
            public function __construct(private \Closure $answer)
            {
            }

            /** @return array<string, mixed> */
            public function retrieve(): array
            {
                return ($this->answer)('metrics', ['typesense_memory_active_bytes' => '1048576', 'system_memory_used_bytes' => '2097152', 'system_memory_total_bytes' => '4194304']);
            }
        };
        return $client;
    }

    /** @return array<string, mixed> */
    private function state(TypesenseClient $client): array
    {
        $controller = new MaintenanceController('iwac_v12', static fn (): TypesenseClient => $client);
        $read = (new \ReflectionMethod($controller, 'collectServerState'))->invoke($controller);
        self::assertIsArray($read);
        return $read;
    }

    /** @return list<string> */
    private function callNames(): array
    {
        return array_map(static fn (array $entry): string => (string) $entry['call'], $this->calls->entries);
    }

    public function testStatusRowsComeFromTheListingsTheGenerationTableFetched(): void
    {
        $state = $this->state($this->client(
            ['iwac_current' => 'iwac_v12_20261101_000000', 'iwac_index_current' => 'iwac_index_v4_20261101_000000'],
            [
                ['name' => 'iwac_v12_20261101_000000', 'num_documents' => 14210, 'created_at' => 1761955200],
                ['name' => 'iwac_v12_20261001_000000', 'num_documents' => 14100, 'created_at' => 1759276800],
                ['name' => 'iwac_index_v4_20261101_000000', 'num_documents' => 5120, 'created_at' => 1761955300],
                ['name' => 'iwac_popular_queries', 'num_documents' => 40],
            ],
        ));

        self::assertSame([
            ['alias' => 'iwac_current', 'label' => 'Content (articles, documents, publications, references)', 'reachable' => true, 'documents' => 14210, 'error' => null],
            ['alias' => 'iwac_index_current', 'label' => 'Entity index (people, places, organisations, topics…)', 'reachable' => true, 'documents' => 5120, 'error' => null],
        ], $state['statuses']);
        self::assertSame(['iwac_v12_20261101_000000', 'iwac_v12_20261001_000000', 'iwac_index_v4_20261101_000000'], array_column($state['generations']['generations'], 'name'));
        self::assertSame(['iwac_current'], $state['generations']['generations'][0]['serves']);
        self::assertSame(['active' => 1048576, 'used' => 2097152, 'total' => 4194304], $state['generations']['memory']);
        self::assertTrue($state['analytics']['available']);
        self::assertSame([['q' => 'ramadan', 'count' => 3]], $state['analytics']['popular']);
        self::assertSame(
            ['aliases', 'collections', 'metrics', 'search iwac_popular_queries', 'search iwac_nohits_queries'],
            $this->callNames(),
            'no per-alias retrieve'
        );
    }

    public function testAnAliasNeverBuiltReadsAsReachableAndEmpty(): void
    {
        $state = $this->state($this->client([], []));

        self::assertTrue($state['statuses'][0]['reachable']);
        self::assertSame(0, $state['statuses'][0]['documents']);
        self::assertSame(0, $state['statuses'][1]['documents']);
        self::assertTrue($state['generations']['available']);
        self::assertNull($state['generations']['error']);
        self::assertSame([], $state['generations']['generations']);
    }

    public function testTheFirstUnansweredCallEndsTheProbing(): void
    {
        $state = $this->state($this->client([], [], new RuntimeException('cURL error 28: Connection timed out after 4001 milliseconds')));

        self::assertSame(['aliases'], $this->callNames(), 'one timeout, not six');
        foreach ($state['statuses'] as $row) {
            self::assertFalse($row['reachable']);
            self::assertNull($row['documents']);
            self::assertSame('cURL error 28: Connection timed out after 4001 milliseconds', $row['error']);
        }
        self::assertFalse($state['generations']['available']);
        self::assertSame('cURL error 28: Connection timed out after 4001 milliseconds', $state['generations']['error']);
        self::assertFalse($state['analytics']['available']);
        self::assertSame('cURL error 28: Connection timed out after 4001 milliseconds', $state['analytics']['reason']);
    }

    /**
     * A listing the server refuses (an HTTP error, so the server is up)
     * falls back to retrieving each alias, as the page always did.
     */
    public function testARefusedListingFallsBackToRetrievingEachAlias(): void
    {
        $state = $this->state($this->client(
            ['iwac_current' => 'iwac_v12_20261101_000000'],
            [['name' => 'iwac_v12_20261101_000000', 'num_documents' => 14210]],
            listFailure: new \Typesense\Exceptions\ServerError('Internal error'),
        ));

        self::assertFalse($state['generations']['available']);
        self::assertSame('Internal error', $state['generations']['error']);
        self::assertSame(14210, $state['statuses'][0]['documents']);
        self::assertTrue($state['statuses'][1]['reachable'], 'absent: a 404 is an answer');
        self::assertSame(0, $state['statuses'][1]['documents']);
        self::assertSame(
            ['aliases', 'collections', 'retrieve iwac_current', 'retrieve iwac_index_current', 'search iwac_popular_queries', 'search iwac_nohits_queries'],
            $this->callNames()
        );
    }

    /**
     * B4: with a wrong admin key the page said "Reachable, 0 documents" and
     * told the operator to run a full reindex.
     */
    public function testARefusedRequestIsNeitherEmptyNorDown(): void
    {
        $refusal = 'Forbidden - a valid `x-typesense-api-key` header must be sent.';
        $state = $this->state($this->client(
            ['iwac_current' => 'iwac_v12_20261101_000000'],
            [['name' => 'iwac_v12_20261101_000000', 'num_documents' => 14210]],
            new \Typesense\Exceptions\RequestUnauthorized($refusal),
        ));

        foreach ($state['statuses'] as $row) {
            self::assertTrue($row['reachable']);
            self::assertNull($row['documents']);
            self::assertSame($refusal, $row['error']);
        }
        self::assertSame($refusal, $state['generations']['error']);
        self::assertSame($refusal, $state['analytics']['reason']);
    }

    public function testAnalyticsNeverProvisionedIsGuidanceNotAnError(): void
    {
        $state = $this->state($this->client([], [], new ObjectNotFound('Could not find a collection')));

        self::assertNull($state['analytics']['reason']);
        self::assertFalse($state['analytics']['available']);
        self::assertSame(0, $state['statuses'][0]['documents']);
        self::assertNull($state['statuses'][0]['error']);
    }

    public function testAMissingSecretIsNamedAsTheCause(): void
    {
        $controller = new MaintenanceController('iwac_v12', static function (): TypesenseClient {
            throw new RuntimeException('Service could not be created', 0, new RuntimeException('/run/secrets/typesense_api_key is not readable'));
        });
        $state = (new \ReflectionMethod($controller, 'collectServerState'))->invoke($controller);

        self::assertIsArray($state);
        self::assertFalse($state['statuses'][0]['reachable']);
        self::assertSame('/run/secrets/typesense_api_key is not readable', $state['statuses'][0]['error']);
        self::assertSame('/run/secrets/typesense_api_key is not readable', $state['generations']['error']);
        self::assertSame('/run/secrets/typesense_api_key is not readable', $state['analytics']['reason']);
    }
}
