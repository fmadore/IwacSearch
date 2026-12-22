<?php

declare(strict_types=1);

namespace IwacSearch\Search;

use Closure;
use IwacSearch\Indexer\AdvisoryLock;
use IwacSearch\IwacInstance;
use IwacSearch\Util\ExceptionMessage;
use Omeka\Settings\SettingsInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use Typesense\Client as TypesenseClient;
use Typesense\Exceptions\RequestUnauthorized;

/**
 * Issues short-lived Typesense scoped search keys for the public client.
 *
 * Two-tier key model:
 *
 *   1. ADMIN key  — read from /run/secrets/typesense_api_key by
 *      TypesenseClientFactory. Full read/write. Never reaches the browser
 *      or the database. Used only by PHP-side indexer and key bootstrap.
 *
 *   2. SEARCH-ONLY parent key — created ONCE in Typesense via the admin
 *      key, restricted to documents:search over $collectionScope.
 *      Cached in Omeka settings (`iwac_search_typesense_search_key`)
 *      because Typesense never echoes a key value back after creation.
 *      Still never sent to the browser directly — only used to sign
 *      scoped keys.
 *
 *   3. SCOPED key  — minted server-side by HMAC-signing a small JSON
 *      payload (filter_by + exclude_fields + expires_at) with the
 *      parent search-only key. The browser receives THIS, valid for
 *      $expiresInSeconds (default 1h).
 *
 * Production hardening: instead of caching the search-only key in Omeka
 * settings, mount it as a second Docker secret at $searchKeyFile
 * (/run/secrets/typesense_search_key by default), which wins over the
 * settings slot. Settings storage is convenient for dev but the value is
 * plaintext in the database.
 *
 * The admin client is needed only to create the parent key, and to check a
 * mounted one's scope once per memo lifetime; signing is local
 * ({@see signScopedKey()}).
 *
 * A cached parent key is used without asking Typesense whether it still
 * exists: that would cost every token request a round trip. The health probe
 * asks instead ({@see checkPublicSearch()}), and replaces one that was
 * deleted on the server.
 */
final class TypesenseSearchKeyProvider
{
    /** Legacy slot; every scoped slot is this plus `_` and a scope hash ({@see settingsKey()}). */
    public const SETTINGS_KEY     = 'iwac_search_typesense_search_key';
    private const KEY_DESCRIPTION = 'IwacSearch public search-only parent (auto-created)';

    /**
     * Most searches one public multi_search request may carry, embedded in
     * every scoped key as `limit_multi_searches` (Typesense's default is 50).
     * nginx rate-limits HTTP requests, not searches, so without this one
     * request could carry 50 searches past the per-IP limit. The client's
     * largest request is the typeahead's 7 (title + up to 5 facet
     * suggestions + entities); transport.ts MULTI_SEARCH_LIMIT mirrors this
     * value and check-schema-drift.js keeps the two equal.
     */
    public const MAX_MULTI_SEARCHES = 10;

    /**
     * Lifetime of a key minted while the change journal lists pending
     * resources (see mintPublicScopedKey()). Short, so the browser soon
     * renews it and stops hiding what has been drained meanwhile; longer than
     * twice the client's renewal margin (`RENEW_MARGIN_SECONDS`, 60 s, in
     * src/svelte/lib/scopedKey.ts), so a key is reused for a minute rather
     * than renewed on every search.
     */
    public const PENDING_KEY_SECONDS = 120;

    /** Alias-only authorization prevents reading retained generations directly. @var list<string> */
    public const DEFAULT_COLLECTION_SCOPE = ['^' . IwacInstance::CONTENT_ALIAS . '$', '^' . IwacInstance::INDEX_ALIAS . '$'];

    public function __construct(
        // Lazily-resolved, memoizing client factory (TypesenseClientLazy):
        // construction is deferred to first use (bootstrapping the parent
        // key, validating a mounted one) so any missing Docker secret /
        // unreachable Typesense surfaces inside mintPublicScopedKey(), where
        // SearchController::tokenAction can catch and return a clean JSON 503
        // (instead of a 500 HTML page from an exception escaping the Laminas
        // dispatcher). Never resolved when the parent key is cached.
        /** @var Closure(): TypesenseClient */
        private readonly Closure $clientFactory,
        private readonly SettingsInterface $settings,
        // The change journal's pending resources (ChangeJournal::pendingIds()),
        // excluded from the key while there are any. Required, because leaving
        // it out would stop hiding withdrawn documents with nothing failing:
        // a caller with no journal (tests) says null, and the key is then
        // always the plain one.
        /** @var (Closure(): array{ids: list<int>, complete: bool})|null */
        private readonly ?Closure $pendingIds,
        private readonly LoggerInterface $logger = new NullLogger(),
        // Optional override file for production deployments that prefer
        // not to keep the search-only key in the database.
        private readonly string $searchKeyFile = '/run/secrets/typesense_search_key',
        // Collections the parent key may search. Changing this re-mints the
        // key on next use (the settings slot is keyed by the scope), so an
        // operator can change the scope and roll back with a single config
        // line.
        /** @var list<string> */
        private readonly array $collectionScope = self::DEFAULT_COLLECTION_SCOPE,
        // Mounted-secret validations that already passed (see ValidatedKeyMemo).
        private readonly ValidatedKeyMemo $validated = new ValidatedKeyMemo(),
        // Serialises the parent-key bootstrap across concurrent requests, with
        // a FRESH read of the settings slot once the lock is held (Omeka's
        // settings service caches every value for the request, so it cannot
        // see a key another request minted meanwhile). Both null in tests and
        // wherever no database is at hand: the bootstrap then runs unguarded,
        // as it always used to.
        /** @var (Closure(): AdvisoryLock)|null */
        private readonly ?Closure $mintLock = null,
        /** @var (Closure(string): mixed)|null */
        private readonly ?Closure $freshSetting = null,
    ) {
    }

    /**
     * Mint a short-lived scoped key for the public client.
     *
     * Public constraints (belt-and-suspenders, see CLAUDE.md "OCR privacy"):
     *   - filter_by: is_public:=true   — only public docs ever returned
     *   - … && id:!=[…]                 — while the change journal lists
     *     resources not yet drained, those are hidden too (their indexed copy
     *     may predate a withdrawal or a privatisation), and the key lives
     *     only PENDING_KEY_SECONDS, so the browser renews it soon. With an
     *     empty journal the key is exactly the plain one. Beyond
     *     ChangeJournal::HIDDEN_LIMIT pending resources the newest changes
     *     are hidden; a journal that cannot be read hides nothing but still
     *     shortens the key, so the lapse lasts one renewal
     *   - PublicSearchPolicy::parameters() — exclude_fields
     *     ocr_text,toc_txt,embedding plus fixed highlight/snippet bounds, so
     *     full bodies and vectors never ship, only bounded excerpts; and
     *     filter_curated_hits, so filter_by covers curated and pinned hits
     *   - limit_multi_searches         — MAX_MULTI_SEARCHES per request
     *   - expires_at                   — defaults to now+1h
     *
     * `expires_in` rides beside the absolute `expires_at` because the browser
     * must not compare the SERVER's clock with its own: a visitor whose clock
     * runs an hour fast treated every fresh key as expired (and one running
     * slow kept an expired key). The client renews from expires_in.
     *
     * @return array{key: string, expires_at: int, expires_in: int, host: string, collection: string}
     */
    public function mintPublicScopedKey(
        string $collectionAlias = IwacInstance::CONTENT_ALIAS,
        int $expiresInSeconds = 3600,
        string $browserHost = '/search-api'
    ): array {
        $parent    = $this->resolveSearchOnlyKey();
        $expiresIn = max(60, $expiresInSeconds);
        $filterBy  = 'is_public:=true';
        $pending   = $this->pendingIds();
        if ($pending === null || $pending !== []) {
            $expiresIn = min($expiresIn, self::PENDING_KEY_SECONDS);
        }
        if ($pending !== null && $pending !== []) {
            $filterBy .= ' && id:!=[' . implode(',', array_map('intval', $pending)) . ']';
        }
        $expiresAt = time() + $expiresIn;

        // Signed locally: the admin client (and so the admin secret) is not
        // needed once the parent key is known.
        $scoped = self::signScopedKey($parent, [
            'filter_by'      => $filterBy,
            ...PublicSearchPolicy::parameters(),
            // Per-request, not per-search, so it lives here rather than in
            // PublicSearchPolicy (whose parameters the SSR spreads into each
            // sub-search body).
            'limit_multi_searches' => self::MAX_MULTI_SEARCHES,
            'expires_at'     => $expiresAt,
        ]);

        return [
            'key'        => $scoped,
            'expires_at' => $expiresAt,
            'expires_in' => $expiresIn,
            'host'       => $browserHost,
            'collection' => $collectionAlias,
        ];
    }

    /**
     * A scoped search key: the parameters, signed with the parent key.
     *
     * Byte for byte what typesense-php's Keys::generateScopedSearchKey()
     * returns (pinned by a test against the library): an HMAC-SHA256 that
     * involves no request, so the client — whose construction reads the
     * admin secret — was never needed for it. Without it, a missing or
     * unreadable admin secret no longer stops a parent key that is already
     * cached or mounted from signing keys.
     *
     * @param array<string, mixed> $parameters
     * @throws \JsonException
     */
    public static function signScopedKey(string $parentKey, array $parameters): string
    {
        $paramStr = json_encode((object) $parameters, JSON_THROW_ON_ERROR);
        $digest = base64_encode(hash_hmac(
            'sha256',
            mb_convert_encoding($paramStr, 'UTF-8', 'ISO-8859-1'),
            mb_convert_encoding($parentKey, 'UTF-8', 'ISO-8859-1'),
            true
        ));
        $raw = mb_convert_encoding($digest, 'ISO-8859-1', 'UTF-8') . substr($parentKey, 0, 4) . $paramStr;
        return base64_encode(mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1'));
    }

    /**
     * The pending resources to hide: a list (empty = nothing pending), or
     * null when the journal could not be read.
     *
     * @return list<int>|null
     */
    private function pendingIds(): ?array
    {
        if ($this->pendingIds === null) {
            return [];
        }
        try {
            $pending = ($this->pendingIds)();
        } catch (Throwable $e) {
            $this->logger->warning('IwacSearch: pending changes could not be read; minting a short-lived key without hiding them', [
                'error' => ExceptionMessage::chain($e),
            ]);
            return null;
        }
        if (!$pending['complete']) {
            $this->logger->info('IwacSearch: more pending changes than a key can hide; hiding the newest', [
                'hidden' => count($pending['ids']),
            ]);
        }
        return $pending['ids'];
    }

    /**
     * Returns the search-only parent key, bootstrapping it on first use.
     *
     * Resolution order:
     *   1. /run/secrets/typesense_search_key (production override)
     *   2. Cached value in Omeka settings (default path)
     *   3. Create a new key in Typesense, cache, return
     */
    private function resolveSearchOnlyKey(): string
    {
        $fromFile = $this->mountedKey();
        if ($fromFile !== null) {
            $this->validateSecretScope($fromFile);
            return $fromFile;
        }

        $cached = $this->settings->get($this->settingsKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        return $this->bootstrapOnce();
    }

    /** The parent key mounted as a secret, or null without one. */
    private function mountedKey(): ?string
    {
        if (!is_readable($this->searchKeyFile)) {
            return null;
        }
        $fromFile = trim((string) file_get_contents($this->searchKeyFile));
        return $fromFile === '' ? null : $fromFile;
    }

    /**
     * Run one empty search as a visitor would, with a freshly minted key, and
     * throw when it fails. For the health probe: `GET /health` answers without
     * a key, so it stays green while every visitor's search is refused.
     *
     * When Typesense refuses the key because the cached parent was deleted
     * there (a rotation, a restored data directory), a new parent is minted
     * and the search tried once more, so the probe repairs what it finds.
     *
     * @param Closure(string): TypesenseClient $searchClient a client that
     *     authenticates with the given scoped key instead of the admin key
     * @throws Throwable when the public search does not work
     */
    public function checkPublicSearch(Closure $searchClient): void
    {
        try {
            $this->searchOnce($searchClient);
        } catch (RequestUnauthorized $refused) {
            if (!$this->replaceDeletedParent()) {
                throw $refused;
            }
            $this->searchOnce($searchClient);
        }
    }

    /** @param Closure(string): TypesenseClient $searchClient */
    private function searchOnce(Closure $searchClient): void
    {
        $minted = $this->mintPublicScopedKey();
        $searchClient($minted['key'])->collections[$minted['collection']]->documents->search([
            'q'        => '*',
            'query_by' => 'title_txt',
            'per_page' => 0,
        ]);
    }

    /**
     * Replace a cached parent key that Typesense no longer has.
     *
     * Only when the server's own key list confirms it is gone. A key can also
     * be refused for its scope (an alias renamed in config, say); minting
     * another would then fail the same way, and leave one more live key behind
     * on every probe.
     *
     * @return bool whether the slot now holds another key
     */
    private function replaceDeletedParent(): bool
    {
        $rejected = $this->settings->get($this->settingsKey());
        // A mounted secret is the operator's to rotate.
        if ($this->mountedKey() !== null || !is_string($rejected) || $rejected === '') {
            return false;
        }

        return $this->underMintLock(function () use ($rejected): bool {
            $current = $this->freshParent();
            if ($current !== null && $current !== $rejected) {
                // Another request replaced it meanwhile. Written back so that
                // this request's settings cache serves it too.
                $this->settings->set($this->settingsKey(), $current);
                return true;
            }

            $listed = ($this->clientFactory)()->keys->retrieve()['keys'] ?? null;
            if (!is_array($listed)) {
                return false;
            }
            foreach ($listed as $key) {
                if (is_array($key) && ($key['value_prefix'] ?? null) === substr($rejected, 0, 4)) {
                    $this->logger->error('IwacSearch: Typesense refuses the search-only parent key although it still lists it; check public_search_key.collections', [
                        'key_id' => $key['id'] ?? null,
                    ]);
                    return false;
                }
            }

            $this->logger->warning('IwacSearch: the cached search-only parent key no longer exists in Typesense; minting another');
            $this->bootstrapSearchOnlyKey();
            return true;
        });
    }

    /**
     * Bootstrap the parent key under the mint lock. Two concurrent first
     * requests used to create TWO parent keys: the loser's value overwrote
     * the winner's in settings, and the winner's key stayed in Typesense,
     * orphaned and still able to sign search keys. The second request now
     * waits, re-reads the slot, and uses the key the first one minted.
     */
    private function bootstrapOnce(): string
    {
        return $this->underMintLock(fn(): string => $this->freshParent() ?? $this->bootstrapSearchOnlyKey());
    }

    /**
     * @template T
     * @param  Closure(): T $work
     * @return T
     */
    private function underMintLock(Closure $work): mixed
    {
        if ($this->mintLock === null) {
            return $work();
        }
        $lock = ($this->mintLock)();
        $lock->acquire(10);
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /** The settings slot as the database holds it now, past Omeka's per-request cache. */
    private function freshParent(): ?string
    {
        $value = $this->freshSetting !== null ? ($this->freshSetting)($this->settingsKey()) : null;
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Uninstall: revoke the parent keys this install minted and cached.
     *
     * A key is revoked only when exactly one listed key carries both the
     * cached value's prefix and the auto-created description — never a
     * mounted secret, and never an ambiguous match that could be another
     * install's. Unlike the collections, which uninstall leaves in place,
     * these are this install's own credentials.
     *
     * @param  list<string> $values cached parent-key values
     * @param  Closure(): TypesenseClient $clientFactory
     * @return int keys revoked
     */
    public static function revokeCached(array $values, Closure $clientFactory): int
    {
        if ($values === []) {
            return 0;
        }
        $keys = $clientFactory()->keys;
        $listed = $keys->retrieve()['keys'] ?? [];
        $revoked = 0;
        foreach ($values as $value) {
            $matches = array_values(array_filter(
                is_array($listed) ? $listed : [],
                static fn(mixed $key): bool => is_array($key)
                    && ($key['description'] ?? null) === self::KEY_DESCRIPTION
                    && ($key['value_prefix'] ?? null) === substr($value, 0, 4)
            ));
            if (count($matches) !== 1 || !isset($matches[0]['id'])) {
                continue;
            }
            $keys[(string) $matches[0]['id']]->delete();
            $revoked++;
        }
        return $revoked;
    }

    /** Mounted secrets cannot silently bypass the configured collection/action restrictions. */
    private function validateSecretScope(string $value): void
    {
        $scope = $this->collectionScope;
        sort($scope);
        $fingerprint = hash('sha256', $value . "\0" . implode("\0", $scope));
        if ($this->validated->has($fingerprint)) {
            return;
        }
        $keys = ($this->clientFactory)()->keys->retrieve()['keys'] ?? [];
        $matches = array_values(array_filter($keys, static fn(array $key): bool => ($key['value_prefix'] ?? '') === substr($value, 0, 4)));
        if (count($matches) !== 1) {
            throw new RuntimeException('Cannot identify search-key secret uniquely; rotate it and retry.');
        }
        $key = $matches[0];
        $actual = $key['collections'] ?? [];
        $expected = $this->collectionScope;
        sort($actual);
        sort($expected);
        if ($actual !== $expected || ($key['actions'] ?? []) !== ['documents:search']) {
            throw new RuntimeException('Search-key secret scope differs from public_search_key.collections; rotate the mounted parent key.');
        }
        $this->validated->remember($fingerprint);
    }

    /**
     * Settings slot holding the cached parent key.
     *
     * The slot name carries a hash of the collection scope, so a key minted
     * under one scope is never reused under another: change the config and
     * the next request mints a fresh key with the new scope; change it back
     * and the original key is found again, still valid. This replaces the
     * old manual ritual of editing a constant to invalidate the cache, which
     * only worked if whoever tightened the scope remembered to do it — and
     * silently kept serving a wide-scope key if they didn't.
     *
     * Only an explicitly configured legacy wildcard uses the old settings slot.
     */
    private function settingsKey(): string
    {
        $scope = $this->collectionScope;
        sort($scope); // order is not part of the scope's meaning
        if ($scope === ['*']) {
            return self::SETTINGS_KEY;
        }
        return self::SETTINGS_KEY . '_' . substr(hash('xxh128', implode(',', $scope)), 0, 12);
    }

    private function bootstrapSearchOnlyKey(): string
    {
        $this->logger->info('Bootstrapping Typesense search-only parent key', [
            'collections' => $this->collectionScope,
        ]);

        try {
            $response = ($this->clientFactory)()->keys->create([
                'description' => self::KEY_DESCRIPTION,
                // documents:search is the ONLY allowed action — anything
                // else (e.g. documents:create) would let scoped keys derived
                // from this one perform writes if a downstream signing call
                // forgot to constrain them.
                'actions'     => ['documents:search'],
                // Anchored live-alias regexes exclude old snapshots and analytics.
                'collections' => $this->collectionScope,
            ]);
        } catch (Throwable $e) {
            // Flatten the whole exception chain into the message so the
            // line tokenAction logs names the root cause (e.g. Laminas
            // wraps `ServiceNotCreatedException` around the real "secret
            // file not readable" or "connection refused" error). The
            // anonymous 503 body never carries it.
            throw new RuntimeException(
                'Failed to bootstrap Typesense search-only key: ' . ExceptionMessage::chain($e),
                0,
                $e
            );
        }

        $value = $response['value'] ?? null;
        if (!is_string($value) || $value === '') {
            throw new RuntimeException(
                'Typesense did not return a key value on creation — cannot proceed'
            );
        }

        // Persist immediately. Typesense will not echo this value back
        // again on subsequent /keys calls — only metadata.
        $this->settings->set($this->settingsKey(), $value);
        $this->logger->info('Search-only key cached in Omeka settings', [
            'key_id' => $response['id'] ?? null,
        ]);

        return $value;
    }
}
