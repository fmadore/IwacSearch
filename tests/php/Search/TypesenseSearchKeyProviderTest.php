<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Search;

use IwacSearch\Search\TypesenseSearchKeyProvider;
use IwacSearch\Search\ValidatedKeyMemo;
use IwacSearch\Tests\Support\CallLog;
use IwacSearch\Tests\Support\CountingLock;
use IwacSearch\Tests\Support\FakeSettings;
use IwacSearch\Tests\Support\RecordingKeyMinter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Typesense\Client as TypesenseClient;
use Typesense\Collection;
use Typesense\Collections;
use Typesense\Documents;
use Typesense\Exceptions\RequestUnauthorized;
use Typesense\Key;
use Typesense\Keys;

/**
 * This class is the module's privacy boundary: everything the browser is
 * allowed to see is decided here. The assertions that matter are therefore
 * the constraints baked into the scoped key (they are hardcoded on purpose —
 * no config may loosen them), and the cache behaviour around the parent key,
 * where the failure mode is silent: a key minted under a wide scope being
 * reused after someone tightened the scope would look exactly like success.
 */
#[CoversClass(TypesenseSearchKeyProvider::class)]
final class TypesenseSearchKeyProviderTest extends TestCase
{
    /** Schemas passed to keys->create(), in order. */
    private CallLog $created;

    /** Minted keys, read back: ['key' => scoped key, 'prefix' => parent prefix, 'params' => …]. */
    private CallLog $signed;

    /** keys->retrieve() calls — the admin listing a mounted secret is validated against. */
    private CallLog $listed;

    protected function setUp(): void
    {
        $this->created = new CallLog();
        $this->signed  = new CallLog();
        $this->listed  = new CallLog();
    }

    /** @param list<string>|null $scope */
    private function provider(
        FakeSettings $settings,
        ?array $scope = null,
        string $searchKeyFile = '/nonexistent/typesense_search_key',
        ?ValidatedKeyMemo $memo = null,
        ?\Closure $mintLock = null,
        ?\Closure $freshSetting = null,
        ?\Closure $pendingIds = null,
    ): RecordingKeyMinter {
        $client = (new \ReflectionClass(TypesenseClient::class))->newInstanceWithoutConstructor();
        $client->keys = new class ($this->created, $this->listed) extends Keys {
            public function __construct(private CallLog $created, private CallLog $listed)
            {
            }

            /**
             * @param  array<string, mixed> $schema
             * @return array<string, mixed>
             */
            public function create(array $schema): array
            {
                $this->created->record($schema);
                // Numbered off the shared log, not a per-instance counter:
                // several tests build more than one provider and each gets
                // its own fake client, but the keys must stay distinguishable.
                $n = $this->created->count();
                return ['id' => $n, 'value' => 'parent-key-' . $n];
            }

            /** @return array<string, mixed> */
            public function retrieve(): array
            {
                $this->listed->record([]);
                return ['keys' => [['value_prefix' => 'key-', 'collections' => ['*'], 'actions' => ['documents:search']]]];
            }

            /** @param array<string, mixed> $parameters */
            public function generateScopedSearchKey(string $key, array $parameters): string
            {
                throw new \LogicException('scoped keys are signed without the admin client');
            }
        };

        return new RecordingKeyMinter(new TypesenseSearchKeyProvider(
            clientFactory:   static fn(): TypesenseClient => $client,
            settings:        $settings,
            searchKeyFile:   $searchKeyFile,
            collectionScope: $scope ?? TypesenseSearchKeyProvider::DEFAULT_COLLECTION_SCOPE,
            validated:       $memo ?? new ValidatedKeyMemo(0),
            mintLock:        $mintLock,
            freshSetting:    $freshSetting,
            pendingIds:      $pendingIds,
        ), $this->signed);
    }

    /**
     * What typesense-php's own Keys::generateScopedSearchKey() returns for
     * these inputs — the reference the local signer must match byte for byte.
     *
     * @param array<mixed> $parameters
     */
    private static function librarySigned(string $parent, array $parameters): string
    {
        $keys = (new \ReflectionClass(Keys::class))->newInstanceWithoutConstructor();
        return $keys->generateScopedSearchKey($parent, $parameters);
    }

    /** The Nth minted key was signed by $parent, exactly as the library signs. */
    private function assertSignedBy(string $parent, int $n = 0): void
    {
        $entry = $this->signed->entries[$n];
        self::assertSame(substr($parent, 0, 4), $entry['prefix']);
        self::assertSame(self::librarySigned($parent, $entry['params']), $entry['key']);
    }

    // ---- the constraints that make the key safe to hand to a browser ----

    public function testScopedKeyAlwaysCarriesBothPrivacyConstraints(): void
    {
        $this->provider(new FakeSettings())->mintPublicScopedKey();

        $params = $this->signed->entries[0]['params'];
        self::assertSame('is_public:=true', $params['filter_by']);
        self::assertSame('ocr_text,toc_txt,embedding', $params['exclude_fields']);
        self::assertTrue($params['filter_curated_hits'], 'filter_by must cover curated and pinned hits');
    }

    /**
     * A change the drain has not applied yet may be a withdrawal: the
     * resource's indexed copy is hidden from a fresh key until it is, and the
     * key is short-lived so the browser stops hiding it soon after.
     */
    public function testAPendingChangeIsHiddenFromAFreshShortLivedKey(): void
    {
        $minted = $this->provider(
            new FakeSettings(),
            pendingIds: static fn (): array => ['ids' => [41, 7], 'complete' => true],
        )->mintPublicScopedKey(expiresInSeconds: 3600);

        $params = $this->signed->entries[0]['params'];
        self::assertSame('is_public:=true && id:!=[41,7]', $params['filter_by']);
        self::assertSame('ocr_text,toc_txt,embedding', $params['exclude_fields'], 'the other constraints are untouched');
        self::assertSame(TypesenseSearchKeyProvider::PENDING_KEY_SECONDS, $minted['expires_in']);
        self::assertSame($minted['expires_at'], $params['expires_at']);
    }

    public function testAnEmptyJournalLeavesTheKeyExactlyAsItWas(): void
    {
        $minted = $this->provider(
            new FakeSettings(),
            pendingIds: static fn (): array => ['ids' => [], 'complete' => true],
        )->mintPublicScopedKey(expiresInSeconds: 3600);

        self::assertSame('is_public:=true', $this->signed->entries[0]['params']['filter_by']);
        self::assertSame(3600, $minted['expires_in']);
    }

    public function testBeyondTheBoundTheNewestPendingChangesAreHidden(): void
    {
        $ids = range(1000, 751, -1);
        $this->provider(
            new FakeSettings(),
            pendingIds: static fn (): array => ['ids' => $ids, 'complete' => false],
        )->mintPublicScopedKey();

        self::assertSame('is_public:=true && id:!=[' . implode(',', $ids) . ']', $this->signed->entries[0]['params']['filter_by']);
    }

    public function testAnUnreadableJournalKeepsThePublicGuardAndShortensTheKey(): void
    {
        $minted = $this->provider(new FakeSettings(), pendingIds: static function (): array {
            throw new RuntimeException('Table iwac_search_change does not exist');
        })->mintPublicScopedKey(expiresInSeconds: 3600);

        self::assertSame('is_public:=true', $this->signed->entries[0]['params']['filter_by']);
        self::assertSame(TypesenseSearchKeyProvider::PENDING_KEY_SECONDS, $minted['expires_in']);
    }

    /**
     * The client renews a key RENEW_MARGIN_SECONDS before it expires. A
     * pending-change key shorter than twice that margin would be renewed on
     * every search — one Omeka bootstrap per keystroke.
     */
    public function testAPendingChangeKeyOutlivesTheClientsRenewalMargin(): void
    {
        $client = (string) file_get_contents(dirname(__DIR__, 3) . '/src/svelte/lib/scopedKey.ts');
        if (preg_match('/const RENEW_MARGIN_SECONDS = (\d+);/', $client, $m) !== 1) {
            self::fail('the client constant moved; update this test');
        }

        self::assertGreaterThanOrEqual(2 * (int) $m[1], TypesenseSearchKeyProvider::PENDING_KEY_SECONDS);
    }

    public function testScopedKeyCapsSearchesPerRequest(): void
    {
        $this->provider(new FakeSettings())->mintPublicScopedKey();

        self::assertSame(
            TypesenseSearchKeyProvider::MAX_MULTI_SEARCHES,
            $this->signed->entries[0]['params']['limit_multi_searches']
        );
    }

    public function testScopedKeyExpires(): void
    {
        $before = time();
        $minted = $this->provider(new FakeSettings())->mintPublicScopedKey(expiresInSeconds: 600);

        self::assertGreaterThanOrEqual($before + 600, $minted['expires_at']);
        self::assertSame($minted['expires_at'], $this->signed->entries[0]['params']['expires_at']);
    }

    /**
     * A caller asking for a 1-second key would otherwise mint something that
     * expires before the page finishes loading.
     */
    public function testExpiryIsFloored(): void
    {
        $before = time();
        $minted = $this->provider(new FakeSettings())->mintPublicScopedKey(expiresInSeconds: 1);

        self::assertGreaterThanOrEqual($before + 60, $minted['expires_at']);
    }

    public function testMintedPayloadCarriesAliasAndBrowserHost(): void
    {
        $minted = $this->provider(new FakeSettings())->mintPublicScopedKey(
            collectionAlias: 'iwac_index_current',
            browserHost: '/search-api'
        );

        self::assertSame('iwac_index_current', $minted['collection']);
        self::assertSame('/search-api', $minted['host']);
        $this->assertSignedBy('parent-key-1');
    }

    /** S-18: the browser renews from a duration, never by comparing two clocks. */
    public function testMintedPayloadCarriesARelativeLifetime(): void
    {
        $minted = $this->provider(new FakeSettings())->mintPublicScopedKey(expiresInSeconds: 900);

        self::assertSame(900, $minted['expires_in']);
        self::assertEqualsWithDelta(time() + 900, $minted['expires_at'], 2);
    }

    /**
     * S-18: two first requests used to mint two parent keys, orphaning one in
     * Typesense. Under the lock, a request that finds a key minted meanwhile
     * (read fresh, past Omeka's per-request settings cache) uses it.
     */
    public function testTheBootstrapRunsUnderTheLockAndReusesAKeyMintedMeanwhile(): void
    {
        $lock = new CountingLock();
        $depthDuringRead = null;
        $provider = $this->provider(
            new FakeSettings(),
            mintLock: static fn(): CountingLock => $lock,
            freshSetting: static function () use ($lock, &$depthDuringRead): string {
                $depthDuringRead = $lock->depth;
                return 'parent-key-from-the-other-request';
            },
        );

        $provider->mintPublicScopedKey();

        $this->assertSignedBy('parent-key-from-the-other-request');
        self::assertSame(1, $depthDuringRead, 'the fresh read must happen under the lock');
        self::assertSame(0, $lock->depth, 'the lock is released');
        self::assertSame(0, $this->created->count(), 'no second parent key');
    }

    public function testTheBootstrapStillMintsWhenNobodyElseDid(): void
    {
        $lock = new CountingLock();
        $provider = $this->provider(
            new FakeSettings(),
            mintLock: static fn(): CountingLock => $lock,
            freshSetting: static fn(): ?string => null,
        );

        $provider->mintPublicScopedKey();
        $this->assertSignedBy('parent-key-1');
        self::assertSame(1, $this->created->count());
        self::assertSame(0, $lock->depth);
    }

    // ---- signing ----

    /**
     * The local signer replaced the library call: for the same parent and
     * parameters, the key must be the same bytes — the parameters Typesense
     * enforces are read back out of it.
     */
    public function testTheLocalSignerMatchesTheLibraryByteForByte(): void
    {
        $cases = [
            ['parent-key-1', [
                'filter_by' => 'is_public:=true',
                ...\IwacSearch\Search\PublicSearchPolicy::parameters(),
                'limit_multi_searches' => TypesenseSearchKeyProvider::MAX_MULTI_SEARCHES,
                'expires_at' => 1_900_000_000,
            ]],
            ['RN23GFr1s6jQ9kgSNg2O7fYcAUXU7127', [
                'filter_by' => 'is_public:=true && id:!=[41,7]',
                'exclude_fields' => 'ocr_text,toc_txt,embedding',
                'expires_at' => 1_700_000_120,
            ]],
            // Slashes, non-ASCII text and an empty object, as the library encodes them.
            ['abc', ['filter_by' => 'title:=`Côte d\'Ivoire/Bénin`']],
            ['k', []],
        ];
        foreach ($cases as [$parent, $parameters]) {
            self::assertSame(
                self::librarySigned($parent, $parameters),
                TypesenseSearchKeyProvider::signScopedKey($parent, $parameters)
            );
        }
    }

    /**
     * Signing needs only the parent key. With one cached, a missing admin
     * secret (the client factory throws) must not cost visitors their key.
     */
    public function testACachedParentSignsWithoutTheAdminClient(): void
    {
        $settings = new FakeSettings();
        $this->provider($settings)->mintPublicScopedKey();
        $provider = new RecordingKeyMinter(new TypesenseSearchKeyProvider(
            clientFactory: static function (): TypesenseClient {
                throw new RuntimeException('/run/secrets/typesense_api_key is not readable');
            },
            settings:      $settings,
            pendingIds:    null,
            searchKeyFile: '/nonexistent/typesense_search_key',
        ), $this->signed);

        $provider->mintPublicScopedKey();

        $this->assertSignedBy('parent-key-1', 1);
        self::assertSame('is_public:=true', $this->signed->entries[1]['params']['filter_by']);
    }

    // ---- parent key resolution ----

    public function testParentKeyIsCreatedOnceAndCached(): void
    {
        $settings = new FakeSettings();
        $provider = $this->provider($settings);

        $provider->mintPublicScopedKey();
        $provider->mintPublicScopedKey();

        self::assertCount(1, $this->created->entries, 'second mint must reuse the cached parent key');
        self::assertContains('parent-key-1', $settings->all());
    }

    public function testParentKeyIsSearchOnly(): void
    {
        $this->provider(new FakeSettings())->mintPublicScopedKey();

        self::assertSame(['documents:search'], $this->created->entries[0]['actions']);
    }

    public function testSecretFileWinsOverSettings(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'iwac');
        self::assertIsString($file);
        file_put_contents($file, "  key-from-secret-file\n");

        $settings = new FakeSettings(['iwac_search_typesense_search_key' => 'key-from-settings']);
        try {
            $this->provider($settings, ['*'], searchKeyFile: $file)->mintPublicScopedKey();
        } finally {
            unlink($file);
        }

        self::assertSame([], $this->created->entries, 'a mounted secret must not trigger a bootstrap');
        $this->assertSignedBy('key-from-secret-file');
    }

    public function testAValidatedSecretIsNotReListedOnEveryMint(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'iwac');
        self::assertIsString($file);
        file_put_contents($file, 'key-from-secret-file');
        $memo = new ValidatedKeyMemo(0);
        try {
            $provider = $this->provider(new FakeSettings(), ['*'], searchKeyFile: $file, memo: $memo);
            $provider->mintPublicScopedKey();
            $provider->mintPublicScopedKey();
            self::assertCount(1, $this->listed->entries, 'the second mint reuses the validation');

            // A rotated secret is a different key: validate it again.
            file_put_contents($file, 'key-rotated');
            $provider->mintPublicScopedKey();
            self::assertCount(2, $this->listed->entries);
        } finally {
            unlink($file);
        }
    }

    public function testEmptySecretFileFallsBackToSettings(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'iwac');
        self::assertIsString($file);
        file_put_contents($file, "\n");

        $settings = new FakeSettings(['iwac_search_typesense_search_key' => 'key-from-settings']);
        try {
            $this->provider($settings, ['*'], searchKeyFile: $file)->mintPublicScopedKey();
        } finally {
            unlink($file);
        }

        $this->assertSignedBy('key-from-settings');
    }

    // ---- collection scope ----

    public function testDefaultScopeRestrictsAliasesAndNeverReusesTheLegacyParent(): void
    {
        $settings = new FakeSettings(['iwac_search_typesense_search_key' => 'legacy-wide-key']);
        $this->provider($settings)->mintPublicScopedKey();
        self::assertSame(['^iwac_current$', '^iwac_index_current$'], $this->created->entries[0]['collections']);
        $this->assertSignedBy('parent-key-1');
    }

    public function testConfiguredScopeIsPassedToTypesense(): void
    {
        $scope = TypesenseSearchKeyProvider::DEFAULT_COLLECTION_SCOPE;
        $this->provider(new FakeSettings(), $scope)->mintPublicScopedKey();

        self::assertSame($scope, $this->created->entries[0]['collections']);
    }

    /**
     * The whole point of hashing the scope into the settings slot: a key
     * minted while the scope was `*` must never be served after someone
     * tightened it, or the tightening is a no-op nobody notices.
     */
    public function testTighteningTheScopeReMintsTheParentKey(): void
    {
        $settings = new FakeSettings();
        $this->provider($settings, ['*'])->mintPublicScopedKey();
        $this->provider($settings, TypesenseSearchKeyProvider::DEFAULT_COLLECTION_SCOPE)
            ->mintPublicScopedKey();

        self::assertCount(2, $this->created->entries);
        self::assertSame(['*'], $this->created->entries[0]['collections']);
        $this->assertSignedBy('parent-key-2', 1);
    }

    /** Reverting the config finds the old key again — rollback needs no surgery. */
    public function testRevertingTheScopeReusesTheOriginalKey(): void
    {
        $settings = new FakeSettings();
        $this->provider($settings, ['*'])->mintPublicScopedKey();
        $this->provider($settings, TypesenseSearchKeyProvider::DEFAULT_COLLECTION_SCOPE)
            ->mintPublicScopedKey();
        $this->provider($settings, ['*'])->mintPublicScopedKey();

        self::assertCount(2, $this->created->entries, 'the reverted scope must hit its cached key');
        $this->assertSignedBy('parent-key-1', 2);
    }

    /** Order is presentation, not meaning — reordering the list is not a new scope. */
    public function testScopeOrderDoesNotAffectTheCacheSlot(): void
    {
        $settings = new FakeSettings();
        $this->provider($settings, ['iwac_current', 'iwac_index_current'])->mintPublicScopedKey();
        $this->provider($settings, ['iwac_index_current', 'iwac_current'])->mintPublicScopedKey();

        self::assertCount(1, $this->created->entries);
    }

    // ---- the health probe's search ----

    /**
     * An admin client whose key list is $listed, minting `new-parent-N`.
     *
     * @param list<array<string, mixed>> $listed
     * @return \Closure(): TypesenseClient
     */
    private function keyList(array $listed): \Closure
    {
        $client = (new \ReflectionClass(TypesenseClient::class))->newInstanceWithoutConstructor();
        $client->keys = new class ($this->created, $this->listed, $listed) extends Keys {
            /** @param list<array<string, mixed>> $rows */
            public function __construct(private CallLog $created, private CallLog $listed, private array $rows)
            {
            }

            /**
             * @param  array<string, mixed> $schema
             * @return array<string, mixed>
             */
            public function create(array $schema): array
            {
                $this->created->record($schema);
                return ['id' => 9, 'value' => 'new-parent-' . $this->created->count()];
            }

            /** @return array<string, mixed> */
            public function retrieve(): array
            {
                $this->listed->record([]);
                return ['keys' => $this->rows];
            }
        };
        return static fn(): TypesenseClient => $client;
    }

    /**
     * A visitor's client that accepts keys signed by parents starting with
     * one of $live, and records each search with its key.
     *
     * @param  list<string> $live
     * @return \Closure(string): TypesenseClient
     */
    private static function visitor(array $live, CallLog $searches): \Closure
    {
        return static function (string $key) use ($live, $searches): TypesenseClient {
            $client = (new \ReflectionClass(TypesenseClient::class))->newInstanceWithoutConstructor();
            $documents = new class ($key, $live, $searches) extends Documents {
                /** @param list<string> $live */
                public function __construct(private string $key, private array $live, private CallLog $searches)
                {
                }

                /**
                 * @param  array<string, mixed> $searchParams
                 * @return array<string, mixed>
                 */
                public function search(array $searchParams): array
                {
                    $prefix = RecordingKeyMinter::decode($this->key)['prefix'];
                    $this->searches->record(['prefix' => $prefix, 'params' => $searchParams]);
                    if (!in_array($prefix, $this->live, true)) {
                        throw new RequestUnauthorized('Forbidden - a valid `x-typesense-api-key` header must be sent.');
                    }
                    return ['found' => 1, 'hits' => []];
                }
            };
            $client->collections = new class ($documents) extends Collections {
                public function __construct(private Documents $documents)
                {
                }

                /** @param mixed $offset */
                public function offsetGet($offset): Collection
                {
                    if ($offset !== 'iwac_current') {
                        throw new \LogicException('searched ' . $offset);
                    }
                    return new class ($this->documents) extends Collection {
                        public function __construct(Documents $documents)
                        {
                            $this->documents = $documents;
                        }
                    };
                }
            };
            return $client;
        };
    }

    /** @param \Closure(): TypesenseClient $admin */
    private static function probed(\Closure $admin, FakeSettings $settings, ?\Closure $freshSetting = null): TypesenseSearchKeyProvider
    {
        return new TypesenseSearchKeyProvider(
            clientFactory:   $admin,
            settings:        $settings,
            pendingIds:      null,
            searchKeyFile:   '/nonexistent/typesense_search_key',
            collectionScope: ['*'],
            freshSetting:    $freshSetting,
        );
    }

    public function testAWorkingPublicSearchNeedsNoAdminClient(): void
    {
        $searches = new CallLog();
        self::probed(
            static fn(): TypesenseClient => throw new RuntimeException('/run/secrets/typesense_api_key is not readable'),
            new FakeSettings([TypesenseSearchKeyProvider::SETTINGS_KEY => 'good-parent']),
        )->checkPublicSearch(self::visitor(['good'], $searches));

        self::assertCount(1, $searches->entries);
        self::assertSame(0, $searches->entries[0]['params']['per_page'], 'the probe reads no documents');
    }

    /** B3: a parent key deleted on the server used to break search until someone cleared the setting. */
    public function testAParentKeyDeletedOnTheServerIsReplaced(): void
    {
        $searches = new CallLog();
        $settings = new FakeSettings([TypesenseSearchKeyProvider::SETTINGS_KEY => 'gone-parent']);
        self::probed($this->keyList([['id' => 3, 'value_prefix' => 'othe']]), $settings)
            ->checkPublicSearch(self::visitor(['new-'], $searches));

        self::assertSame(['gone', 'new-'], array_column($searches->entries, 'prefix'));
        self::assertSame('new-parent-1', $settings->get(TypesenseSearchKeyProvider::SETTINGS_KEY));
    }

    /** Refused for another reason (its scope): a new key would be refused too, once per probe. */
    public function testAParentKeyTheServerStillListsIsNotReplaced(): void
    {
        $settings = new FakeSettings([TypesenseSearchKeyProvider::SETTINGS_KEY => 'gone-parent']);
        $provider = self::probed($this->keyList([['id' => 3, 'value_prefix' => 'gone']]), $settings);
        try {
            $provider->checkPublicSearch(self::visitor(['new-'], new CallLog()));
            self::fail('the refusal must reach the probe');
        } catch (RequestUnauthorized) {
        }

        self::assertSame(0, $this->created->count());
        self::assertSame('gone-parent', $settings->get(TypesenseSearchKeyProvider::SETTINGS_KEY));
    }

    public function testAKeyAnotherRequestReplacedMeanwhileIsUsed(): void
    {
        $searches = new CallLog();
        $settings = new FakeSettings([TypesenseSearchKeyProvider::SETTINGS_KEY => 'gone-parent']);
        self::probed($this->keyList([]), $settings, static fn(): string => 'new-from-the-other-request')
            ->checkPublicSearch(self::visitor(['new-'], $searches));

        self::assertSame(0, $this->created->count(), 'no second parent key');
        self::assertSame('new-from-the-other-request', $settings->get(TypesenseSearchKeyProvider::SETTINGS_KEY));
    }

    /** A mounted secret is the operator's to rotate; the settings slot is not in use. */
    public function testARefusedMountedKeyIsReportedNotReplaced(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'iwac');
        self::assertIsString($file);
        file_put_contents($file, 'key-mounted');
        $settings = new FakeSettings([TypesenseSearchKeyProvider::SETTINGS_KEY => 'unused-parent']);
        $provider = new TypesenseSearchKeyProvider(
            clientFactory:   $this->keyList([['value_prefix' => 'key-', 'collections' => ['*'], 'actions' => ['documents:search']]]),
            settings:        $settings,
            pendingIds:      null,
            searchKeyFile:   $file,
            collectionScope: ['*'],
            validated:       new ValidatedKeyMemo(0),
        );
        try {
            $provider->checkPublicSearch(self::visitor(['new-'], new CallLog()));
            self::fail('the refusal must reach the probe');
        } catch (RequestUnauthorized) {
        } finally {
            unlink($file);
        }
        self::assertSame(0, $this->created->count());
    }

    // ---- failure modes ----

    public function testCreateFailureIsWrappedWithTheFullChain(): void
    {
        $client = (new \ReflectionClass(TypesenseClient::class))->newInstanceWithoutConstructor();
        $client->keys = new class extends Keys {
            public function __construct()
            {
            }

            /**
             * @param  array<string, mixed> $schema
             * @return array<string, mixed>
             */
            public function create(array $schema): array
            {
                throw new RuntimeException('connection refused', 0, new RuntimeException('no route'));
            }
        };

        $provider = new TypesenseSearchKeyProvider(
            clientFactory: static fn(): TypesenseClient => $client,
            settings:      new FakeSettings(),
            pendingIds:    null,
            searchKeyFile: '/nonexistent/typesense_search_key',
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/connection refused.*no route/s');
        $provider->mintPublicScopedKey();
    }

    // ---- uninstall ----

    /**
     * @param  list<array<string, mixed>> $listed keys->retrieve() rows
     * @return \Closure(): TypesenseClient
     */
    private static function keyServer(array $listed, CallLog $deleted): \Closure
    {
        $client = (new \ReflectionClass(TypesenseClient::class))->newInstanceWithoutConstructor();
        $client->keys = new class ($listed, $deleted) extends Keys {
            /** @param list<array<string, mixed>> $listed */
            public function __construct(private array $listed, private CallLog $deleted)
            {
            }

            /** @return array<string, mixed> */
            public function retrieve(): array
            {
                return ['keys' => $this->listed];
            }

            /** @param mixed $offset */
            public function offsetGet($offset): Key
            {
                $deleted = $this->deleted;
                return new class ((string) $offset, $deleted) extends Key {
                    public function __construct(private string $id, private CallLog $deleted)
                    {
                    }

                    /** @return array<string, mixed> */
                    public function delete(): array
                    {
                        $this->deleted->record(['id' => $this->id]);
                        return ['id' => $this->id];
                    }
                };
            }
        };
        return static fn(): TypesenseClient => $client;
    }

    public function testUninstallRevokesOnlyTheKeysThisInstallMinted(): void
    {
        $deleted = new CallLog();
        $minted = 'IwacSearch public search-only parent (auto-created)';
        $server = self::keyServer([
            ['id' => 11, 'value_prefix' => 'abcd', 'description' => $minted],
            // A mounted secret or an operator's key with the same prefix.
            ['id' => 12, 'value_prefix' => 'wxyz', 'description' => 'Production search key'],
            ['id' => 13, 'value_prefix' => 'efgh', 'description' => $minted],
        ], $deleted);

        $revoked = TypesenseSearchKeyProvider::revokeCached(['abcd-cached-value', 'wxyz-cached-value'], $server);

        self::assertSame(1, $revoked);
        self::assertSame([['id' => '11']], $deleted->entries);
    }

    public function testUninstallLeavesAnAmbiguousMatchAlone(): void
    {
        // Two installs sharing one Typesense can mint keys with one prefix.
        $deleted = new CallLog();
        $minted = 'IwacSearch public search-only parent (auto-created)';
        $server = self::keyServer([
            ['id' => 11, 'value_prefix' => 'abcd', 'description' => $minted],
            ['id' => 14, 'value_prefix' => 'abcd', 'description' => $minted],
        ], $deleted);

        self::assertSame(0, TypesenseSearchKeyProvider::revokeCached(['abcd-cached-value'], $server));
        self::assertSame([], $deleted->entries);
    }

    public function testUninstallWithNothingCachedNeverReachesTypesense(): void
    {
        self::assertSame(0, TypesenseSearchKeyProvider::revokeCached([], static function (): TypesenseClient {
            throw new RuntimeException('Typesense must not be contacted');
        }));
    }

    /** A key that was never returned must not be cached as the empty string. */
    public function testValuelessCreateResponseIsRejected(): void
    {
        $client = (new \ReflectionClass(TypesenseClient::class))->newInstanceWithoutConstructor();
        $client->keys = new class extends Keys {
            public function __construct()
            {
            }

            /**
             * @param  array<string, mixed> $schema
             * @return array<string, mixed>
             */
            public function create(array $schema): array
            {
                return ['id' => 7];
            }
        };

        $settings = new FakeSettings();
        $provider = new TypesenseSearchKeyProvider(
            clientFactory: static fn(): TypesenseClient => $client,
            settings:      $settings,
            pendingIds:    null,
            searchKeyFile: '/nonexistent/typesense_search_key',
        );

        try {
            $provider->mintPublicScopedKey();
            self::fail('expected a RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('did not return a key value', $e->getMessage());
        }
        self::assertSame([], $settings->all());
    }
}
