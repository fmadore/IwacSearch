<?php

/**
 * The three APCu functions SnapshotCache calls, over FakeApcu, declared only
 * when the extension is absent. Required by the tests that need them, never
 * by the bootstrap: FakeApcu is off by default, so they answer "disabled"
 * to every other test.
 */

declare(strict_types=1);

use IwacSearch\Tests\Support\FakeApcu;

if (!function_exists('apcu_enabled')) {
    function apcu_enabled(): bool
    {
        return FakeApcu::$enabled;
    }

    function apcu_store(string $key, mixed $value, int $ttl = 0): bool
    {
        FakeApcu::$store[$key] = $value;
        FakeApcu::$ttls[$key] = $ttl;
        return true;
    }

    /** @param-out bool $success */
    function apcu_fetch(string $key, ?bool &$success = null): mixed
    {
        $success = array_key_exists($key, FakeApcu::$store);
        return $success ? FakeApcu::$store[$key] : false;
    }
}
