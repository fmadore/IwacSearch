<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Support;

use IwacSearch\IwacInstance;
use IwacSearch\Search\TypesenseSearchKeyProvider;
use RuntimeException;

/**
 * Mints through a real provider and records what each key embeds.
 *
 * The provider signs keys locally, so the test can no longer intercept the
 * library call to see the parameters: it reads them back out of the key
 * instead — what Typesense itself does. A scoped key is base64 of the
 * 44-character HMAC digest, the parent's 4-character prefix and the JSON
 * parameters. Entries: ['key' => scoped key, 'prefix' => …, 'params' => …].
 */
final class RecordingKeyMinter
{
    public function __construct(
        private readonly TypesenseSearchKeyProvider $provider,
        private readonly CallLog $signed,
    ) {
    }

    /** @return array{key: string, expires_at: int, expires_in: int, host: string, collection: string} */
    public function mintPublicScopedKey(
        string $collectionAlias = IwacInstance::CONTENT_ALIAS,
        int $expiresInSeconds = 3600,
        string $browserHost = '/search-api'
    ): array {
        $minted = $this->provider->mintPublicScopedKey($collectionAlias, $expiresInSeconds, $browserHost);
        $this->signed->record(['key' => $minted['key'], ...self::decode($minted['key'])]);
        return $minted;
    }

    /** @return array{prefix: string, params: array<mixed>} */
    public static function decode(string $scoped): array
    {
        $raw = base64_decode($scoped, true);
        if ($raw === false || strlen($raw) < 48) {
            throw new RuntimeException('not a scoped key');
        }
        $params = json_decode(substr($raw, 48), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($params)) {
            throw new RuntimeException('scoped key parameters are not an object');
        }
        return ['prefix' => substr($raw, 44, 4), 'params' => $params];
    }
}
