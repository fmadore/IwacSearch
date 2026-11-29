<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Search;

use IwacSearch\Search\SnapshotCache;
use IwacSearch\Tests\Support\FakeApcu;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The real cache over APCu (the stubbed functions when the extension is
 * absent). A TTL of 0 stores no snapshots, but must not switch off the
 * outage breaker, which used to share the TTL's switch.
 */
#[CoversClass(SnapshotCache::class)]
final class SnapshotCacheTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/apcu-stubs.php';
    }

    protected function setUp(): void
    {
        if (extension_loaded('apcu')) {
            if (!apcu_enabled()) {
                self::markTestSkipped('APCu is loaded but disabled for the CLI (apc.enable_cli=0).');
            }
            apcu_clear_cache();
            return;
        }
        FakeApcu::reset(true);
    }

    protected function tearDown(): void
    {
        if (!extension_loaded('apcu')) {
            FakeApcu::reset(false);
        }
    }

    public function testATtlOfZeroStoresNoSnapshotButKeepsTheOutageBreaker(): void
    {
        $cache = new SnapshotCache(0);
        $key = $cache->key(['searches' => []]);

        self::assertFalse($cache->enabled());
        $cache->set($key, [['found' => 1]]);
        self::assertNull($cache->get($key));

        self::assertFalse($cache->isUnavailable());
        $cache->markUnavailable(20);
        self::assertTrue($cache->isUnavailable());
    }

    public function testAPositiveTtlStoresSnapshotsForThatLong(): void
    {
        $cache = new SnapshotCache(30);
        $key = $cache->key(['searches' => []]);

        $cache->set($key, [['found' => 1]]);

        self::assertSame([['found' => 1]], $cache->get($key));
        if (!extension_loaded('apcu')) {
            self::assertSame(30, FakeApcu::$ttls[$key]);
        }
    }

    public function testWithoutApcuNeitherSnapshotsNorTheBreakerAreKept(): void
    {
        if (extension_loaded('apcu')) {
            self::markTestSkipped('APCu is really there.');
        }
        FakeApcu::reset(false);
        $cache = new SnapshotCache(30);

        $cache->markUnavailable(20);

        self::assertFalse($cache->enabled());
        self::assertFalse($cache->isUnavailable());
        self::assertSame([], FakeApcu::$store);
    }
}
