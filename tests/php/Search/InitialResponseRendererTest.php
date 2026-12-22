<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Search;

use IwacSearch\Search\InitialResponseRenderer;
use IwacSearch\Search\SearchDefaults;
use IwacSearch\Search\SnapshotCache;
use IwacSearch\Search\SnapshotCacheInterface;
use IwacSearch\Tests\Support\CallLog;
use IwacSearch\Tests\Support\MemorySnapshotCache;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Typesense\Client as TypesenseClient;
use Typesense\MultiSearch;

/**
 * The SSR path runs with the ADMIN key, which bypasses every constraint the
 * public scoped key bakes in. So the two things worth pinning hardest are
 * that it re-imposes them itself (`is_public:=true`, no `ocr_text` in the
 * payload) and that it degrades to null — letting the client fetch — rather
 * than failing the page, whatever Typesense does.
 */
#[CoversClass(InitialResponseRenderer::class)]
final class InitialResponseRendererTest extends TestCase
{
    /** Bodies passed to multiSearch->perform(), in order. */
    private CallLog $sent;

    protected function setUp(): void
    {
        $this->sent = new CallLog();
    }

    /**
     * @param  list<mixed>|\Throwable $responses One perform() result per call,
     *   or a throwable to raise on every call.
     * @param ?\Closure(): string $cacheVersion
     * @param ?\Closure(): ?list<int> $hiddenIds
     */
    private function renderer(
        array|\Throwable $responses,
        ?SnapshotCacheInterface $cache = null,
        ?\Closure $cacheVersion = null,
        ?\Closure $hiddenIds = null,
    ): InitialResponseRenderer {
        $client = (new \ReflectionClass(TypesenseClient::class))->newInstanceWithoutConstructor();
        $client->multiSearch = new class ($responses, $this->sent) extends MultiSearch {
            private int $call = 0;

            /** @param list<mixed>|\Throwable $responses */
            public function __construct(private array|\Throwable $responses, private CallLog $sent)
            {
            }

            /**
             * @param  array<string, mixed> $searches
             * @param  array<string, mixed> $queryParameters
             * @return array<string, mixed>
             */
            public function perform(array $searches, array $queryParameters = []): array
            {
                $this->sent->record($searches);
                if ($this->responses instanceof \Throwable) {
                    throw $this->responses;
                }
                return $this->responses[min($this->call++, count($this->responses) - 1)];
            }
        };

        return new InitialResponseRenderer(
            clientFactory: static fn(): TypesenseClient => $client,
            cache: $cache,
            cacheVersion: $cacheVersion,
            hiddenIds: $hiddenIds,
        );
    }

    /**
     * @param  array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function bootstrap(array $overrides = []): array
    {
        return $overrides + [
            'collection_alias' => 'iwac_current',
            'prominent_facets' => ['country_ss'],
            'default_sort' => 'date:desc',
            'results_per_page' => 10,
        ];
    }

    /**
     * The `found` count of a rendered surface; the test fails where it fell
     * back to the client-side fetch (null) instead.
     *
     * @param array<string, mixed>|null $response
     */
    private static function found(?array $response): mixed
    {
        self::assertNotNull($response, 'the surface was not rendered');
        return $response['found'] ?? null;
    }

    /** @return array<string, mixed> */
    private static function page(int $found = 3): array
    {
        return ['hits' => [], 'found' => $found, 'page' => 1];
    }

    // ── The security constraints the admin key would otherwise bypass ────

    public function testThePublicVisibilityFilterIsAlwaysImposed(): void
    {
        $this->renderer([['results' => [self::page()]]])->render(self::bootstrap());

        self::assertSame('is_public:=true', $this->sent->entries[0]['searches'][0]['filter_by']);
        self::assertTrue($this->sent->entries[0]['searches'][0]['filter_curated_hits'], 'over curated hits too');
    }

    /** B8: without APCu there is no shared breaker, and each block waited out the timeout. */
    public function testAnOutageCostsOneTimeoutPerRequestWithoutTheSharedBreaker(): void
    {
        $renderer = $this->renderer(new \RuntimeException('cURL error 28: Operation timed out'));

        self::assertNull($renderer->render(self::bootstrap()));
        self::assertNull($renderer->render(self::bootstrap(['locked_filters' => 'country_ss:=`Togo`'])));
        self::assertSame(1, $this->sent->count());
    }

    public function testLockedFiltersAreAndedAfterThePublicGuard(): void
    {
        $this->renderer([['results' => [self::page()]]])
            ->render(self::bootstrap(['locked_filters' => 'country_ss:=`Bénin`']));

        self::assertSame(
            'is_public:=true && country_ss:=`Bénin`',
            $this->sent->entries[0]['searches'][0]['filter_by']
        );
    }

    public function testFullBodyFieldsNeverReachTheInlinedPayload(): void
    {
        // The SSR response is inlined into HTML; complete body blobs must not be.
        $this->renderer([['results' => [self::page()]]])->render(self::bootstrap());

        $excluded = $this->sent->entries[0]['searches'][0]['exclude_fields'];
        self::assertStringContainsString('ocr_text', $excluded);
        self::assertStringContainsString('toc_txt', $excluded);
    }

    public function testOrScopeIsGroupedInsideThePublicGuard(): void
    {
        $this->renderer([['results' => [self::page()]]])
            ->render(self::bootstrap(['locked_filters' => 'country_ss:=Bénin || country_ss:=Togo']));
        self::assertSame('is_public:=true && (country_ss:=Bénin || country_ss:=Togo)', $this->sent->entries[0]['searches'][0]['filter_by']);
    }

    public function testALockedFilterThatEscapesThePublicGuardIsNeverRun(): void
    {
        // Saved before the block form checked it: rendered, this would read
        // `is_public:=true && (type_s:=article) || (type_s:=document)` and
        // inline private documents into the page and the shared cache.
        $out = $this->renderer([['results' => [self::page()]]])
            ->render(self::bootstrap(['locked_filters' => 'type_s:=article) || (type_s:=document']));

        self::assertNull($out);
        self::assertSame([], $this->sent->entries, 'nothing may be sent with the admin key');
    }

    public function testARefusedSurfaceDoesNotCostItsSiblingTheSnapshot(): void
    {
        $renderer = $this->renderer([['results' => [self::page(2)]]]);

        $out = $renderer->renderMany([
            self::bootstrap(['locked_filters' => 'is_public:=false']),
            self::bootstrap(['collection_alias' => 'iwac_index_current']),
        ]);

        self::assertNull($out[0]);
        self::assertSame(2, $out[1]['found'] ?? null);
        self::assertCount(1, $this->sent->entries[0]['searches']);
        self::assertSame('iwac_index_current', $this->sent->entries[0]['searches'][0]['collection']);
    }

    // ── Pending changes: what the drain has not applied yet ─────────────

    public function testResourcesWithAPendingChangeAreLeftOutOfTheSnapshot(): void
    {
        // Their indexed copy may predate a withdrawal: with the admin key it
        // would be served, and cached for every visitor.
        $this->renderer([['results' => [self::page()]]], hiddenIds: static fn (): array => [41, 7])
            ->render(self::bootstrap(['locked_filters' => 'country_ss:=Bénin || country_ss:=Togo']));

        self::assertSame(
            'is_public:=true && id:!=[41,7] && (country_ss:=Bénin || country_ss:=Togo)',
            $this->sent->entries[0]['searches'][0]['filter_by']
        );
    }

    public function testAnEmptyJournalLeavesTheFilterUnchanged(): void
    {
        $this->renderer([['results' => [self::page()]]], hiddenIds: static fn (): array => [])->render(self::bootstrap());

        self::assertSame('is_public:=true', $this->sent->entries[0]['searches'][0]['filter_by']);
    }

    public function testMorePendingChangesThanCanBeListedSkipTheSsr(): void
    {
        $out = $this->renderer([['results' => [self::page()]]], hiddenIds: static fn (): ?array => null)
            ->renderMany([self::bootstrap(), self::bootstrap(['collection_alias' => 'iwac_index_current'])]);

        self::assertSame([null, null], $out, 'every surface falls back to the client, whose key hides them');
        self::assertSame([], $this->sent->entries);
    }

    public function testAJournalThatCannotBeReadSkipsTheSsr(): void
    {
        $out = $this->renderer([['results' => [self::page()]]], hiddenIds: static function (): array {
            throw new RuntimeException('Table iwac_search_change does not exist');
        })->render(self::bootstrap());

        self::assertNull($out);
        self::assertSame([], $this->sent->entries, 'fail closed: nothing runs with the admin key');
    }

    public function testADrainedChangeMissesTheCachedSnapshot(): void
    {
        $pending = [7];
        $cache = new MemorySnapshotCache();
        // One renderer per request, sharing the cache as APCu does.
        $request = function () use ($cache, &$pending): InitialResponseRenderer {
            return $this->renderer([['results' => [self::page()]]], $cache, hiddenIds: static function () use (&$pending): array {
                return $pending;
            });
        };
        $request()->render(self::bootstrap());
        $request()->render(self::bootstrap());
        $pending = [];
        $request()->render(self::bootstrap());

        self::assertCount(2, $this->sent->entries);
        self::assertSame('is_public:=true', $this->sent->entries[1]['searches'][0]['filter_by']);
    }

    public function testAppliedChangesInvalidateAnOtherwiseIdenticalSsrSnapshot(): void
    {
        $version = 'before';
        $cache = new MemorySnapshotCache();
        $request = function () use ($cache, &$version): InitialResponseRenderer {
            return $this->renderer([['results' => [self::page()]]], $cache, static function () use (&$version): string {
                return $version;
            });
        };
        $request()->render(self::bootstrap());
        $request()->render(self::bootstrap());
        self::assertCount(1, $this->sent->entries);
        $version = 'after';
        $request()->render(self::bootstrap());
        self::assertCount(2, $this->sent->entries);
        self::assertArrayNotHasKey('_epoch', $this->sent->entries[1]);
    }

    // ── Request shaping ─────────────────────────────────────────────────

    public function testRelevanceSortBecomesDateSortInBrowseMode(): void
    {
        // The snapshot is always the empty-query first page, where text-match
        // scoring is meaningless — mirrors the client's own browse behaviour.
        $this->renderer([['results' => [self::page()]]])
            ->render(self::bootstrap(['default_sort' => '_text_match:desc']));

        self::assertSame('*', $this->sent->entries[0]['searches'][0]['q']);
        self::assertSame('date:desc', $this->sent->entries[0]['searches'][0]['sort_by']);
    }

    public function testTheOptionalAuthorSortGetsItsMissingValuesRule(): void
    {
        // Typesense errors on an optional sort field with no explicit rule,
        // which would cost an author-sorted block its snapshot entirely.
        $this->renderer([['results' => [self::page()]]])
            ->render(self::bootstrap(['default_sort' => 'creator_sort:asc']));

        self::assertSame(
            'creator_sort(missing_values:last):asc',
            $this->sent->entries[0]['searches'][0]['sort_by']
        );
    }

    public function testUnknownFacetFieldsAreDroppedRatherThanFailingTheRequest(): void
    {
        // Typesense 400s the WHOLE request over one bad facet name, so a
        // stale bootstrap must not take the snapshot down with it.
        $this->renderer([['results' => [self::page()]]])
            ->render(self::bootstrap(['prominent_facets' => ['country_ss', 'not_a_field']]));

        self::assertSame('country_ss', $this->sent->entries[0]['searches'][0]['facet_by']);
    }

    public function testOnlyAFullModeSurfaceAsksForFacetCounts(): void
    {
        // Compact and results-only blocks mount no facet panel, and the
        // client drops their facet_by the same way: a snapshot carrying one
        // would cost counts nobody reads.
        $this->renderer([['results' => [self::page()]]])->renderMany([
            self::bootstrap(['mode' => 'full']),
            self::bootstrap(['mode' => 'compact']),
            self::bootstrap(['mode' => 'results-only']),
            self::bootstrap(),
        ]);

        $searches = $this->sent->entries[0]['searches'];
        self::assertSame('country_ss', $searches[0]['facet_by']);
        self::assertArrayNotHasKey('facet_by', $searches[1]);
        self::assertArrayNotHasKey('facet_by', $searches[2]);
        self::assertSame('country_ss', $searches[3]['facet_by'], 'a bootstrap without a mode is full');
    }

    public function testTheEntityCollectionKeepsItsOwnQueryBy(): void
    {
        // The entity schema has no ocr_text / abstract / embedding — passing
        // content's field list at it makes Typesense reject the search.
        $this->renderer([['results' => [self::page()]]])
            ->render(self::bootstrap(['query_by' => SearchDefaults::ENTITY_QUERY_BY]));

        self::assertSame(SearchDefaults::ENTITY_QUERY_BY, $this->sent->entries[0]['searches'][0]['query_by']);
    }

    // ── renderMany ──────────────────────────────────────────────────────

    public function testRenderManyIssuesOneRequestForEverySurface(): void
    {
        $renderer = $this->renderer([['results' => [self::page(1), self::page(2)]]]);

        $out = $renderer->renderMany([
            self::bootstrap(),
            self::bootstrap(['collection_alias' => 'iwac_index_current']),
        ]);

        self::assertCount(1, $this->sent->entries, 'both surfaces must share one round trip');
        self::assertCount(2, $this->sent->entries[0]['searches']);
        self::assertSame([1, 2], [self::found($out[0]), self::found($out[1])]);
    }

    public function testResultsComeBackInInputOrder(): void
    {
        $renderer = $this->renderer([['results' => [self::page(1), self::page(2)]]]);

        $out = $renderer->renderMany([
            self::bootstrap(['collection_alias' => 'a']),
            self::bootstrap(['collection_alias' => 'b']),
        ]);

        self::assertSame('a', $this->sent->entries[0]['searches'][0]['collection']);
        self::assertSame('b', $this->sent->entries[0]['searches'][1]['collection']);
        self::assertSame(2, self::found($out[1]));
    }

    public function testOneFailingSurfaceDoesNotCostTheOtherItsSnapshot(): void
    {
        // A federated tab that can't pre-render should fall back on its own,
        // not blank its sibling.
        $renderer = $this->renderer([[
            'results' => [self::page(1), ['error' => 'Field `nope` not found in schema.']],
        ]]);

        $out = $renderer->renderMany([self::bootstrap(), self::bootstrap()]);

        self::assertSame(1, self::found($out[0]));
        self::assertNull($out[1]);
    }

    public function testAResultMissingHitsIsRejected(): void
    {
        // A half-baked initial_response crashes the Svelte client mid-render.
        $renderer = $this->renderer([['results' => [['found' => 3]]]]);

        self::assertNull($renderer->render(self::bootstrap()));
    }

    public function testAnEmptyInputListShortCircuits(): void
    {
        self::assertSame([], $this->renderer([])->renderMany([]));
        self::assertSame([], $this->sent->entries);
    }

    // ── Degradation ─────────────────────────────────────────────────────

    public function testAnUnreachableTypesenseYieldsNullRatherThanFailingThePage(): void
    {
        $renderer = $this->renderer(new RuntimeException('connection refused'));

        self::assertNull($renderer->render(self::bootstrap()));
        self::assertSame([null, null], $renderer->renderMany([self::bootstrap(), self::bootstrap()]));
    }

    public function testAMissingStopwordSetRetriesOnceWithoutStopwords(): void
    {
        // A fresh Typesense volume has no fr_default set until a reindex
        // provisions it. Stopwords are an enhancement, so the snapshot should
        // still render rather than silently disappearing.
        $renderer = $this->renderer([
            ['results' => [['error' => 'Could not find a stopword set named `fr_default`.']]],
            ['results' => [self::page()]],
        ]);

        $out = $renderer->render(self::bootstrap());

        self::assertNotNull($out);
        self::assertCount(2, $this->sent->entries);
        self::assertArrayHasKey('stopwords', $this->sent->entries[0]['searches'][0]);
        self::assertArrayNotHasKey('stopwords', $this->sent->entries[1]['searches'][0]);
    }

    public function testTheStopwordRetryDropsThemFromEverySubSearch(): void
    {
        // They all name the same set, so they would all fail the same way.
        $renderer = $this->renderer([
            ['results' => [self::page(), ['error' => 'unknown stopword set `fr_default`']]],
            ['results' => [self::page(1), self::page(2)]],
        ]);

        $out = $renderer->renderMany([self::bootstrap(), self::bootstrap()]);

        self::assertCount(2, $this->sent->entries);
        foreach ($this->sent->entries[1]['searches'] as $search) {
            self::assertArrayNotHasKey('stopwords', $search);
        }
        self::assertSame([1, 2], [self::found($out[0]), self::found($out[1])]);
    }

    // ── Snapshot cache ──────────────────────────────────────────────────

    public function testAnIdenticalRenderIsServedFromCache(): void
    {
        // Every anonymous visitor of a landing page produces the same request.
        $cache = new MemorySnapshotCache();
        $renderer = $this->renderer([['results' => [self::page(7)]]], $cache);

        $first = $renderer->render(self::bootstrap());
        $second = $renderer->render(self::bootstrap());

        self::assertSame(7, self::found($first));
        self::assertSame(7, self::found($second));
        self::assertCount(1, $this->sent->entries, 'the second render must not hit Typesense');
    }

    public function testSurfacesWithDifferentParamsDoNotShareAnEntry(): void
    {
        $cache = new MemorySnapshotCache();
        $renderer = $this->renderer([['results' => [self::page(1)]], ['results' => [self::page(2)]]], $cache);

        $a = $renderer->render(self::bootstrap(['locked_filters' => 'country_ss:=`Niger`']));
        $b = $renderer->render(self::bootstrap(['locked_filters' => 'country_ss:=`Bénin`']));

        self::assertSame([1, 2], [self::found($a), self::found($b)]);
        self::assertCount(2, $this->sent->entries);
    }

    public function testAFailedRenderIsNotCached(): void
    {
        // Otherwise a transient Typesense blip would be pinned in front of
        // every visitor for the whole TTL, turning a hiccup into an outage.
        $cache = new MemorySnapshotCache();
        $renderer = $this->renderer(new RuntimeException('connection refused'), $cache);

        self::assertNull($renderer->render(self::bootstrap()));
        self::assertSame([], $cache->store);
    }

    /**
     * S-18: the failure is not cached as a snapshot, but it IS remembered for a
     * few seconds — otherwise every page view during a slowdown paid the full
     * timeout before the client fetched the same first page anyway.
     */
    public function testAnUnreachableTypesenseSuspendsTheSsrBriefly(): void
    {
        $cache = new MemorySnapshotCache();
        $renderer = $this->renderer(new RuntimeException('timed out'), $cache);

        self::assertNull($renderer->render(self::bootstrap()));
        self::assertSame(20, $cache->unavailableFor);
        self::assertCount(1, $this->sent->entries);

        // The next pages skip the attempt entirely.
        self::assertSame([null, null], $renderer->renderMany([self::bootstrap(), self::bootstrap()]));
        self::assertCount(1, $this->sent->entries);
    }

    public function testAPerSearchErrorDoesNotSuspendTheSsr(): void
    {
        $cache = new MemorySnapshotCache();
        $renderer = $this->renderer([['results' => [['code' => 422, 'error' => 'bad filter']]]], $cache);

        self::assertNull($renderer->render(self::bootstrap()));
        self::assertNull($cache->unavailableFor);
    }

    public function testAPartiallyFailedRenderIsNotCachedEither(): void
    {
        $cache = new MemorySnapshotCache();
        $renderer = $this->renderer([[
            'results' => [self::page(1), ['error' => 'Field `nope` not found in schema.']],
        ]], $cache);

        $renderer->renderMany([self::bootstrap(), self::bootstrap()]);

        self::assertSame([], $cache->store);
    }

    public function testANewChangeEpochMissesTheCache(): void
    {
        $cache = new MemorySnapshotCache();
        $epoch = 'a';
        $request = function (int $page) use ($cache, &$epoch): InitialResponseRenderer {
            return $this->renderer([['results' => [self::page($page)]]], $cache, static function () use (&$epoch): string {
                return $epoch;
            });
        };

        $request(1)->render(self::bootstrap());
        $epoch = 'b'; // a save was journaled
        $after = $request(2)->render(self::bootstrap());

        self::assertSame(2, self::found($after));
        self::assertCount(2, $this->sent->entries);
    }

    /**
     * Several blocks on one page render through one renderer: the journal is
     * read once for all of them, not once per block.
     */
    public function testTheJournalIsReadOncePerRequest(): void
    {
        $epochReads = 0;
        $pendingReads = 0;
        $renderer = $this->renderer(
            [['results' => [self::page(1)]], ['results' => [self::page(2)]]],
            new MemorySnapshotCache(),
            static function () use (&$epochReads): string {
                $epochReads++;
                return 'epoch';
            },
            static function () use (&$pendingReads): array {
                $pendingReads++;
                return [7];
            },
        );

        $renderer->render(self::bootstrap());
        $renderer->render(self::bootstrap(['default_sort' => 'title_sort:asc']));

        self::assertSame(1, $epochReads);
        self::assertSame(1, $pendingReads);
        self::assertCount(2, $this->sent->entries, 'two different surfaces, two searches');
        self::assertSame('is_public:=true && id:!=[7]', $this->sent->entries[1]['searches'][0]['filter_by']);
    }

    public function testADisabledCacheSkipsTheEpochQueries(): void
    {
        // The epoch costs SQL on every render; with nothing to key, skip it.
        $cache = new MemorySnapshotCache();
        $cache->enabled = false;
        $calls = 0;
        $renderer = $this->renderer([['results' => [self::page()]]], $cache, static function () use (&$calls): string {
            $calls++;
            return 'epoch';
        });

        self::assertNotNull($renderer->render(self::bootstrap()));
        self::assertSame(0, $calls);
        self::assertSame([], $cache->store);
    }

    public function testTheRealCacheIsANoOpRatherThanAnErrorWithoutApcu(): void
    {
        // The module must work on a PHP build with no APCu — it just pays the
        // round trip it pays today.
        $renderer = $this->renderer(
            [['results' => [self::page()]], ['results' => [self::page()]]],
            new SnapshotCache(30)
        );

        self::assertNotNull($renderer->render(self::bootstrap()));
        self::assertNotNull($renderer->render(self::bootstrap()));
    }

    public function testItGivesUpAfterOneRetryRatherThanLooping(): void
    {
        $renderer = $this->renderer([
            ['results' => [['error' => 'no stopword set `fr_default`']]],
        ]);

        self::assertNull($renderer->render(self::bootstrap()));
        self::assertCount(2, $this->sent->entries);
    }
}
