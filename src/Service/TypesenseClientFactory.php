<?php

declare(strict_types=1);

namespace IwacSearch\Service;

use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Typesense\Client as TypesenseClient;

/**
 * Builds a configured Typesense\Client.
 *
 * The admin API key is read from /run/secrets/typesense_api_key (mounted by
 * IWAC-docker as a Docker secret). It is NEVER read from app config or env
 * vars in production — keeping it as a file means it's not in the process
 * environment, not in `docker inspect`, and not in any error log dump.
 *
 * For local dev outside Docker, set IWAC_TYPESENSE_API_KEY in the env as a
 * fallback. This is intentionally less convenient — production should use
 * the secret file path.
 */
class TypesenseClientFactory implements FactoryInterface
{
    /**
     * @param  mixed $requestedName
     * @param  array<string, mixed>|null $options
     */
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): TypesenseClient
    {
        return self::build(
            $container,
            connectTimeout: 2,
            timeout:        PHP_SAPI === 'cli' ? 120 : 4,
            retries:        PHP_SAPI === 'cli' ? 2 : 0,
        );
    }

    /**
     * A client on the configured node with the admin key, and timeouts of
     * its own. The service above is the one every search, render and job
     * shares; this exists for a caller that must not wait as long as they
     * may — the health probe ({@see \IwacSearch\Search\HealthProbe}) — and
     * keeps the secret read in this one class all the same.
     *
     * @throws RuntimeException when no API key can be found
     */
    public static function build(
        ContainerInterface $container,
        float $connectTimeout,
        float $timeout,
        int $retries,
    ): TypesenseClient {
        $config = $container->get('Config')['iwac_search']['typesense'] ?? [];
        $apiKey = self::readApiKey($config['api_key_file'] ?? '/run/secrets/typesense_api_key');
        return self::withKey($container, $apiKey, $connectTimeout, $timeout, $retries);
    }

    /**
     * A client on the configured node that authenticates with $apiKey. The
     * health probe searches with a visitor's scoped key this way, which needs
     * no admin secret.
     */
    public static function withKey(
        ContainerInterface $container,
        string $apiKey,
        float $connectTimeout,
        float $timeout,
        int $retries,
    ): TypesenseClient {
        $config = $container->get('Config')['iwac_search']['typesense'] ?? [];

        $host     = $config['host']     ?? 'typesense';
        $port     = (int) ($config['port'] ?? 8108);
        $protocol = $config['protocol'] ?? 'http';

        return new TypesenseClient([
            'api_key'         => $apiKey,
            'nodes'           => [[
                'host'     => $host,
                'port'     => (string) $port,
                'protocol' => $protocol,
            ]],
            'num_retries' => $retries,
            'retry_interval_seconds' => 0.5,
            'client' => new \GuzzleHttp\Client([
                'connect_timeout' => $connectTimeout,
                'timeout' => $timeout,
            ]),
        ]);
    }

    /**
     * Resolve the API key with three tiers:
     *   1. Docker secret file (production)
     *   2. IWAC_TYPESENSE_API_KEY env var (local dev fallback)
     *   3. throw — never silently mint an empty key
     */
    private static function readApiKey(string $secretPath): string
    {
        if (is_readable($secretPath)) {
            $key = trim((string) file_get_contents($secretPath));
            if ($key !== '') {
                return $key;
            }
        }

        $envKey = getenv('IWAC_TYPESENSE_API_KEY');
        if (is_string($envKey) && trim($envKey) !== '') {
            return trim($envKey);
        }

        throw new RuntimeException(sprintf(
            'IwacSearch: Typesense API key not found. Expected secret file at %s '
            . 'or IWAC_TYPESENSE_API_KEY env var.',
            $secretPath
        ));
    }
}
