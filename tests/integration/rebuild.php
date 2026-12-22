<?php

declare(strict_types=1);

require __DIR__ . '/contracts.php';

use IwacSearch\Indexer\ReindexOrchestrator;

// One article and one entity that stay public throughout, beside the article
// (1) these cases withdraw: a build with nothing in it is never promoted.
item(4, 36, 'Lasting article');
$db->executeStatement('UPDATE resource SET is_public = 1 WHERE id = 11');

// Mutate the source after the article stream has finished. The real journal must
// replay both changes before either new alias becomes visible.
$logger = new class ($db, $listener) extends Psr\Log\AbstractLogger {
    private bool $mutated = false;
    public function __construct(private $db, private $listener)
    {
    }
    public function log($level, $message, array $context = []): void
    {
        echo "$level $message\n";
        if ($message !== 'Subset indexed' || ($context['subset'] ?? '') !== 'articles' || $this->mutated) {
            return;
        }
        $this->mutated = true;
        foreach ([1 => 'update', 2 => 'delete'] as $id => $operation) {
            $request = (new Omeka\Api\Request($operation, 'items'))->setId($id);
            $event = new Laminas\EventManager\Event('api.execute.pre', null, ['request' => $request]);
            $this->listener->onBeforeWrite($event, 'items');
            if ($operation === 'update') {
                $this->db->executeStatement('UPDATE resource SET is_public=0 WHERE id=?', [$id]);
            } else {
                $this->db->executeStatement('DELETE FROM resource WHERE id=?', [$id]);
            }
            $this->listener->onAfterWrite($event, 'items');
        }
    }
};
$previous = $ops->resolveAliasTarget('iwac_current');
$previousIndex = $ops->resolveAliasTarget('iwac_index_current');
// A rebuild killed mid-import leaves its build recorded as `building`.
$ledger = new IwacSearch\Indexer\DatabaseGenerationLedger($db);
$orphan = 'iwac_v99_20210101_000000_bbbbbbbbbbbb';
$ledger->recordBuilding($orphan, 'iwac_current');
$client->collections->create(['name' => $orphan, 'fields' => [['name' => 'is_public', 'type' => 'bool']]]);
$stats = (new ReindexOrchestrator($client, $db, dirname(__DIR__, 2), $logger))->run();
// The two edits land during the content stream, so they are replayed in the
// unlocked phase; nothing changed after the second watermark.
check($stats['catch_up']['ok'] && $stats['catch_up']['unlocked_items'] === 2 && $stats['catch_up']['items'] === 0, 'rebuild replays changes before cutover');
check($stats['catch_up']['acknowledged'] > 0 && $journal->status()['pending'] === 0, 'promotion acknowledges the replayed changes, so the drain does not apply them again');
check(isset($stats['gate_held_seconds']), 'cutover reports how long it held the write gate');
check($ops->document('iwac_current', '1') === null && $ops->document('iwac_current', '2') === null && $ops->document('iwac_current', '4') !== null, 'cutover includes privatization and deletion');
check($ops->documentCount($previous) > 0, 'previous collection retained after promotion');
check($stats['indexed'] === 1 && $stats['verified_counts']['article'] === 1, 'final source and server subset counts reconciled');
check($ops->documentCount('iwac_index_current') === 1, 'entity generation rebuilt from final source');
check($stats['generations']['recovered'] === [$orphan] && !in_array($orphan, array_column($client->collections->retrieve(), 'name'), true), 'rebuild start drops the build an interrupted rebuild left');
$first = ['content' => $stats['collection'], 'index' => $stats['index']['collection']];
$expectedLedger = [
    $first['content'] => ['alias' => 'iwac_current', 'status' => 'live'],
    $first['index'] => ['alias' => 'iwac_index_current', 'status' => 'live'],
    $previous => ['alias' => 'iwac_current', 'status' => 'previous'],
    $previousIndex => ['alias' => 'iwac_index_current', 'status' => 'previous'],
];
ksort($expectedLedger);
$recorded = static function () use ($ledger): array {
    $rows = $ledger->generations();
    ksort($rows);
    return $rows;
};
check($recorded() === $expectedLedger, 'ledger records both live generations and their rollback targets');

// An outage specifically during replay, whose withdrawals are deletes, must not move either alias.
$db->executeStatement('UPDATE resource SET is_public=1 WHERE id=1');
$transport = new class implements Psr\Http\Client\ClientInterface {
    public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface
    {
        if ($request->getMethod() === 'DELETE' && str_ends_with(rtrim($request->getUri()->getPath(), '/'), '/documents')) {
            throw new RuntimeException('Injected replay outage');
        }
        return (new GuzzleHttp\Client(['timeout' => 120]))->sendRequest($request);
    }
};
$failingClient = new Typesense\Client(['api_key' => 'iwac-disposable-test-key', 'nodes' => [['host' => '127.0.0.1', 'port' => '18108', 'protocol' => 'http']], 'num_retries' => 0, 'client' => $transport]);
$beforeContent = $ops->resolveAliasTarget('iwac_current');
$beforeIndex = $ops->resolveAliasTarget('iwac_index_current');
$loggerClass = $logger::class;
try {
    (new ReindexOrchestrator($failingClient, $db, dirname(__DIR__, 2), new $loggerClass($db, $listener)))->run();
    throw new LogicException('Replay failure went unnoticed');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'Injected replay outage'), 'replay failure reaches orchestrator');
}
check($ops->resolveAliasTarget('iwac_current') === $beforeContent && $ops->resolveAliasTarget('iwac_index_current') === $beforeIndex, 'failed replay preserves both aliases');
$generations = array_column($client->collections->retrieve(), 'name');
check(count(preg_grep('/^iwac_v[0-9]+_/', $generations)) === 2, 'failed build is dropped; live and previous generations remain');
check($ledger->generations('building') === [] && $recorded() === $expectedLedger, 'failed build leaves nothing in the ledger');
check($journal->status()['pending'] > 0, 'failed replay remains durably retryable');
(new IwacSearch\Indexer\ChangeDrainer($db, $incremental))->run();
check($journal->status()['pending'] === 0, 'recovery drains failed changes');
$db->executeStatement('UPDATE resource SET is_public = 1 WHERE id = 1');

// The other guards between a build and live search, each tripped by the
// fault it exists for. $fault sees every request before it is sent and may
// throw, change the server, or answer in its place.
$fault = null;
$faulty = new class ($fault) implements Psr\Http\Client\ClientInterface {
    /** @param ?Closure(string, string, Psr\Http\Message\RequestInterface): ?Psr\Http\Message\ResponseInterface $fault */
    public function __construct(private ?Closure &$fault)
    {
    }
    public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface
    {
        $answer = $this->fault === null ? null : ($this->fault)($request->getMethod(), $request->getUri()->getPath(), $request);
        return $answer ?? (new GuzzleHttp\Client(['timeout' => 120]))->sendRequest($request);
    }
};
$faultyClient = new Typesense\Client(['api_key' => 'iwac-disposable-test-key', 'nodes' => [['host' => '127.0.0.1', 'port' => '18108', 'protocol' => 'http']], 'num_retries' => 0, 'client' => $faulty]);
$onLog = static fn (Closure $hook): Psr\Log\LoggerInterface => new class ($hook) extends Psr\Log\AbstractLogger {
    public function __construct(private Closure $hook)
    {
    }
    public function log($level, $message, array $context = []): void
    {
        ($this->hook)((string) $message, $context);
    }
};
$silent = $onLog(static function (): void {
});
$refused = static function (string $case, string $expected, ?Psr\Log\LoggerInterface $log = null) use (&$fault, $faultyClient, $db, $ops, $ledger, $silent, $client): void {
    $aliases = [$ops->resolveAliasTarget('iwac_current'), $ops->resolveAliasTarget('iwac_index_current')];
    $collections = array_column($client->collections->retrieve(), 'name');
    sort($collections);
    try {
        (new ReindexOrchestrator($faultyClient, $db, dirname(__DIR__, 2), $log ?? $silent))->run();
        throw new LogicException("$case went unnoticed");
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), $expected), "$case: " . $e->getMessage());
    } finally {
        $fault = null;
    }
    $left = array_column($client->collections->retrieve(), 'name');
    sort($left);
    check([$ops->resolveAliasTarget('iwac_current'), $ops->resolveAliasTarget('iwac_index_current')] === $aliases
        && $left === $collections && $ledger->generations('building') === [], "$case: both aliases stay and the build is dropped");
    foreach (['rebuild', 'publish'] as $name) {
        check($db->fetchOne('SELECT IS_FREE_LOCK(?)', ['iwac_search:' . substr(hash('sha256', 'iwac_search_test'), 0, 16) . ':' . $name]) == 1, "$case: the $name lock is free again");
    }
};
$rejectImportsInto = static fn (string $prefix): Closure => static function (string $method, string $path, Psr\Http\Message\RequestInterface $request) use ($prefix): ?Psr\Http\Message\ResponseInterface {
    if (!str_starts_with($path, "/collections/$prefix") || !str_ends_with($path, '/import')) {
        return null;
    }
    $lines = array_fill(0, count(explode("\n", trim((string) $request->getBody()))), '{"success":false,"code":400,"error":"injected"}');
    return new GuzzleHttp\Psr7\Response(200, [], implode("\n", $lines));
};
$fault = $rejectImportsInto('iwac_v');
$refused('a rejected content document', 'rejected 2 documents (1, 4)');
$fault = $rejectImportsInto('iwac_index_v');
$refused('a rejected entity', 'rejected 1 document (11)');

$swaps = 0;
$fault = static function (string $method, string $path) use (&$swaps): null {
    if ($method === 'PUT' && $path === '/aliases/iwac_index_current' && ++$swaps === 1) {
        throw new RuntimeException('Injected alias outage');
    }
    return null;
};
$refused('a failed second alias swap', 'Injected alias outage');
check($swaps === 2, 'the entity alias was put back after its swap failed');

// The entity build is announced once the content build is complete, after
// the second watermark: what changes from there on is a late change.
$building = null;
$atEntityBuild = static fn (Closure $act): Psr\Log\LoggerInterface => $onLog(static function (string $message, array $context) use (&$building, $act): void {
    if ($message === 'Creating new collection') {
        $building = $context['name'];
    } elseif ($message === 'Creating new index collection') {
        $act($building);
    }
});
$refused('a content document lost before the cutover', 'document counts disagree', $atEntityBuild(static fn (string $new) => $ops->deleteDocuments($new, ['1'])));
$refused('a content document under another type', 'article (catalog 2, index 1)', $atEntityBuild(static function (string $new) use ($ops): void {
    $doc = $ops->document($new, '1');
    unset($doc['embedding']);
    $ops->flushBatch($new, [['type_s' => 'document'] + $doc]);
}));
$liveIndex = $ops->resolveAliasTarget('iwac_index_current');
$fault = static function (string $method, string $path) use ($ops, $liveIndex): null {
    // The one read of the new entity collection is the count under the gate.
    if ($method === 'GET' && preg_match('~^/collections/(iwac_index_v[^/]+)$~', $path, $m) === 1 && $m[1] !== $liveIndex) {
        $ops->deleteDocuments($m[1], ['11']);
    }
    return null;
};
$refused('an entity lost before the cutover', 'Entity index count mismatch');

// A save made after the second watermark is replayed under the gate.
$late = (new ReindexOrchestrator($client, $db, dirname(__DIR__, 2), $atEntityBuild(static function () use ($listener, $db): void {
    $request = (new Omeka\Api\Request('update', 'items'))->setId(1);
    $event = new Laminas\EventManager\Event('api.execute.pre', null, ['request' => $request]);
    $listener->onBeforeWrite($event, 'items');
    $db->executeStatement('UPDATE resource SET is_public = 0 WHERE id = 1');
    $listener->onAfterWrite($event, 'items');
})))->run();
check($late['catch_up']['items'] === 1 && $ops->document('iwac_current', '1') === null && $ops->document('iwac_current', '4') !== null, 'a privatisation made while the entities build reaches the promoted index');
check($journal->status()['pending'] === 0, 'and is acknowledged with the promotion');
$db->executeStatement('UPDATE resource SET is_public = 1 WHERE id = 1');
// That rebuild moved the generations on by one: they are what retires next.
[$previous, $previousIndex] = [$first['content'], $first['index']];
$first = ['content' => $late['collection'], 'index' => $late['index']['collection']];

// In the live drain the same rejection costs only the record itself: it
// leaves search, and the rows behind it are applied and acknowledged.
item(3, 36, 'Another article');
$journal->append([1, 3]);
$fault = static function (string $method, string $path, Psr\Http\Message\RequestInterface $request): ?Psr\Http\Message\ResponseInterface {
    if (!str_ends_with($path, '/import')) {
        return null;
    }
    $lines = array_map(
        static fn (string $line): string => json_decode($line, true)['id'] === '1' ? '{"success":false,"code":400,"error":"injected"}' : '{"success":true}',
        explode("\n", trim((string) $request->getBody()))
    );
    return new GuzzleHttp\Psr7\Response(200, [], implode("\n", $lines));
};
$tolerant = IwacSearch\Indexer\IncrementalIndexer::create(new IwacSearch\Indexer\CollectionOps(static fn () => $faultyClient), $db, dirname(__DIR__, 2));
check((new IwacSearch\Indexer\ChangeDrainer($db, $tolerant))->run() === 2 && $journal->status()['pending'] === 0, 'a record Typesense rejects does not hold the journal');
$fault = null;
check($ops->document('iwac_current', '1') === null, 'and its stale copy leaves search');
$db->executeStatement('DELETE FROM resource WHERE id = 3');
$incremental->reindexItems([1, 3]);

// The next promotion keeps live + one previous per alias and deletes the rest.
$stats = (new ReindexOrchestrator($client, $db, dirname(__DIR__, 2), new $loggerClass($db, $listener)))->run();
$removedAtPromotion = $stats['generations']['removed'];
sort($removedAtPromotion);
$expectedRemoved = [$previous, $previousIndex];
sort($expectedRemoved);
check($removedAtPromotion === $expectedRemoved && !array_intersect($expectedRemoved, array_column($client->collections->retrieve(), 'name')), 'promotion deletes the generations it retires');
$rollback = $ledger->generations('previous');
check(count($rollback) === 2 && isset($rollback[$first['content']], $rollback[$first['index']]), 'the replaced generations become the rollback targets');

$create = static fn (string $name) => $client->collections->create(['name' => $name, 'fields' => [['name' => 'is_public', 'type' => 'bool']]]);
// Collections the ledger never recorded (built before 3.27) keep the old rule.
$create('iwac_v99_20180101_000000_aaaaaaaaaaaa');
$client->aliases->upsert('protected_test_alias', ['collection_name' => 'iwac_v99_20180101_000000_aaaaaaaaaaaa']);
$create('iwac_v99_20170101_000000_aaaaaaaaaaaa');
$create('iwac_v99_20190101_000000_aaaaaaaaaaaa');
// Without a recorded rollback target, the newest unrecorded one is kept as it.
$client->collections[$first['index']]->delete();
$ledger->forget($first['index']);
$create('iwac_index_v99_20170101_000000_aaaaaaaaaaaa');
$create('iwac_index_v99_20190101_000000_aaaaaaaaaaaa');
// A retired generation a promotion could not delete, and an orphaned build.
$create('iwac_v99_20160101_000000_cccccccccccc');
$ledger->recordBuilding('iwac_v99_20160101_000000_cccccccccccc', 'iwac_current');
$ledger->mark('iwac_v99_20160101_000000_cccccccccccc', 'retired');
$create('iwac_v99_20260101_000000_dddddddddddd');
$ledger->recordBuilding('iwac_v99_20260101_000000_dddddddddddd', 'iwac_current');
$removed = (new IwacSearch\Indexer\CollectionRetention($db, $client))->prune();
check(in_array('iwac_v99_20160101_000000_cccccccccccc', $removed, true) && in_array('iwac_v99_20260101_000000_dddddddddddd', $removed, true), 'retention removes retired and orphaned ledger generations whatever their age');
check(in_array('iwac_v99_20170101_000000_aaaaaaaaaaaa', $removed, true) && in_array('iwac_v99_20190101_000000_aaaaaaaaaaaa', $removed, true), 'retention removes old unrecorded generations once a rollback target is recorded');
check(in_array('iwac_index_v99_20170101_000000_aaaaaaaaaaaa', $removed, true) && !in_array('iwac_index_v99_20190101_000000_aaaaaaaaaaaa', $removed, true), 'retention keeps the newest unrecorded generation while no rollback target is recorded');
check(!in_array('iwac_v99_20180101_000000_aaaaaaaaaaaa', $removed, true), 'retention protects every alias target');
check(!array_intersect([$first['content'], $stats['collection'], $stats['index']['collection']], $removed), 'retention keeps the live and previous generations');
// The admin job: a stop request is a notice, not an error, and drops the build.
$jobLog = new Laminas\Log\Writer\Mock();
$jobServices = new Laminas\ServiceManager\ServiceManager(['services' => [
    Typesense\Client::class => $client,
    'Omeka\Connection' => $db,
    'Omeka\Logger' => (new Laminas\Log\Logger())->addWriter($jobLog),
]]);
$runJob = static function (array $args, Closure $stop) use ($jobServices): void {
    $entity = new Omeka\Entity\Job();
    (new ReflectionProperty(Omeka\Entity\Job::class, 'id'))->setValue($entity, 7);
    $entity->setArgs($args);
    $job = new class ($entity, $jobServices, $stop) extends IwacSearch\Job\BulkReindex {
        public function __construct(Omeka\Entity\Job $job, Laminas\ServiceManager\ServiceLocatorInterface $services, private Closure $stop)
        {
            parent::__construct($job, $services);
        }
        public function shouldStop(): bool
        {
            return ($this->stop)();
        }
    };
    $job->perform();
};
$beforeContent = $ops->resolveAliasTarget('iwac_current');
$beforeIndex = $ops->resolveAliasTarget('iwac_index_current');
$collectionNames = static function () use ($client): array {
    $names = array_column($client->collections->retrieve(), 'name');
    sort($names);
    return $names;
};
$beforeCollections = $collectionNames();
$calls = 0;
// The first check passes; the next one, in the content import, asks to stop.
$runJob([], static function () use (&$calls): bool {
    return ++$calls >= 2;
});
$priorities = array_column($jobLog->events, 'priorityName', 'message');
check(isset($priorities['IwacSearch: bulk reindex stopped']) && $priorities['IwacSearch: bulk reindex stopped'] === 'NOTICE' && !in_array('ERR', $priorities, true), 'a stopped rebuild job logs a notice, not an error');
check($ops->resolveAliasTarget('iwac_current') === $beforeContent && $ops->resolveAliasTarget('iwac_index_current') === $beforeIndex
    && $collectionNames() === $beforeCollections && $ledger->generations('building') === [], 'a stopped rebuild drops its build and leaves the live generations');

// A healthy build far smaller than the live one is refused unless allowed.
$article = $ops->document('iwac_current', '4');
unset($article['embedding']);
$ops->flushBatch('iwac_current', array_map(static fn (int $id): array => ['id' => (string) $id] + $article, [901, 902, 903]));
// Private documents of a generation built while they were indexed do not count.
$ops->flushBatch('iwac_current', array_map(static fn (int $id): array => ['id' => (string) $id, 'is_public' => false] + $article, range(904, 910)));
try {
    (new ReindexOrchestrator($client, $db, dirname(__DIR__, 2), new $loggerClass($db, $listener)))->run();
    throw new LogicException('A shrunk build was promoted');
} catch (IwacSearch\Indexer\Exception\VerificationException $e) {
    check(str_contains($e->getMessage(), 'article: 4 → 1') && str_contains($e->getMessage(), '--allow-shrink'), 'a build below half of a live content type is refused');
}
check($ops->resolveAliasTarget('iwac_current') === $beforeContent && $ledger->generations('building') === [], 'the refused build is dropped and the live generation stays');
$runJob(['allow_shrink' => true], static fn (): bool => false);
check($ops->resolveAliasTarget('iwac_current') !== $beforeContent && $ops->documentCount('iwac_current') === 1, 'the job argument allows an intended shrink');

// Uninstall drops the tables and names the collections it leaves behind.
$uninstallLog = new Laminas\Log\Writer\Mock();
$services->setService('Omeka\Logger', (new Laminas\Log\Logger())->addWriter($uninstallLog));
$liveContent = (string) $ops->resolveAliasTarget('iwac_current');
$module->uninstall($services);
$tables = $db->fetchFirstColumn("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'iwac_search_%'");
$notices = implode("\n", array_column($uninstallLog->events, 'message'));
check($tables === [] && str_contains($notices, $liveContent) && $ops->documentCount('iwac_current') > 0, 'uninstall drops the module tables, leaves Typesense alone and logs the collections it created');
echo "Bulk integration passed.\n";
