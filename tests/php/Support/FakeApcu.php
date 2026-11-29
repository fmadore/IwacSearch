<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Support;

/**
 * The store behind tests/php/apcu-stubs.php: the APCu functions, for a PHP
 * build without the extension (CI has none), so SnapshotCache's behaviour
 * with APCu can be tested at all.
 *
 * Off unless a test turns it on (and off again in tearDown): once the stub
 * functions are declared they stay declared for the whole run, and every
 * other test must keep seeing "APCu absent", as it would without them.
 */
final class FakeApcu
{
    public static bool $enabled = false;

    /** @var array<string, mixed> */
    public static array $store = [];

    /**
     * TTLs passed to apcu_store(), by key.
     *
     * @var array<string, int>
     */
    public static array $ttls = [];

    public static function reset(bool $enabled): void
    {
        self::$enabled = $enabled;
        self::$store = [];
        self::$ttls = [];
    }
}
