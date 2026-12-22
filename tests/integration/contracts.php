<?php

declare(strict_types=1);

// This harness intentionally accepts no production host, database, or credential.
// Run setup-local.sh first. Omeka's vendor must load before the module's vendor.
$omeka = '/tmp/iwac-integration/omeka-s';
require $omeka . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($omeka): void {
    if (str_starts_with($class, 'Omeka\\')) {
        $file = $omeka . '/application/src/' . str_replace('\\', '/', substr($class, 6)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

use Doctrine\DBAL\DriverManager;
use IwacSearch\Indexer\{ChangeDrainer, ChangeJournal, CollectionOps, CollectionRetention, CountryResolver, DatabaseLock, EntityAuthority, IncrementalIndexer, ItemEventListener, OmekaSourceReader};
use IwacSearch\Indexer\Mapper\MapperRegistry;
use IwacSearch\Search\{PublicSearchPolicy, ScopeFilters, TypesenseSearchKeyProvider};
use Typesense\Client;

function check(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}
$params = ['driver' => 'pdo_mysql', 'user' => 'root', 'dbname' => 'iwac_search_test', 'unix_socket' => '/run/mysqld/mysqld.sock', 'charset' => 'utf8mb4'];
$db = DriverManager::getConnection($params);
check($db->executeQuery('SELECT DATABASE()')->fetchOne() === 'iwac_search_test', 'isolated database');
$db->executeStatement('SET FOREIGN_KEY_CHECKS=0');
foreach ($db->fetchFirstColumn('SHOW TABLES') as $table) {
    $db->executeStatement('DROP TABLE `' . str_replace('`', '``', $table) . '`');
}
foreach (explode(';', file_get_contents($omeka . '/application/data/install/schema.sql')) as $sql) {
    if (trim($sql) !== '') {
        $db->executeStatement($sql);
    }
}
$db->executeStatement('SET FOREIGN_KEY_CHECKS=0'); // Sparse fixtures retain the official column/index contracts.
$dashboard = new class (journal: new ChangeJournal($db)) extends \IwacSearch\Controller\Admin\MaintenanceController {
    public function getForm($name, $options = [])
    {
        return new \Laminas\Form\Form();
    }
};
$missing = $dashboard->indexAction();
check($missing->getVariable('queue') === null && str_contains($missing->getVariable('queueError'), 'upgrade IWAC Search'), 'dashboard survives missing journal with upgrade guidance');
// 3.19–3.26 recorded the outgoing alias targets in iwac_search_rollback; the
// upgrade folds them into the generation ledger as rollback targets.
$db->executeStatement('CREATE TABLE iwac_search_rollback (alias_name VARCHAR(190) NOT NULL PRIMARY KEY, collection_name VARCHAR(190) NULL) ENGINE=InnoDB');
$db->executeStatement("INSERT INTO iwac_search_rollback VALUES ('iwac_current', 'iwac_v8_20260101_000000_aaaaaaaaaaaa'), ('iwac_index_current', NULL)");
ChangeJournal::install($db);
check((new IwacSearch\Indexer\DatabaseGenerationLedger($db))->generations() === ['iwac_v8_20260101_000000_aaaaaaaaaaaa' => ['alias' => 'iwac_current', 'status' => 'previous']]
    && $db->fetchOne("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'iwac_search_rollback'") == 0, 'upgrade carries the rollback record into the generation ledger');
$db->executeStatement('DELETE FROM iwac_search_generation');
$db->executeStatement('DROP TABLE iwac_search_generation');
check($dashboard->indexAction()->getVariable('queueError') !== null, 'dashboard detects partial schema installation');
ChangeJournal::install($db);
$db->insert('iwac_search_change', ['item_id' => 999999]);
ChangeJournal::install($db);
check((new ChangeJournal($db))->status()['pending'] === 1, 'repeated schema repair preserves queued work');
$db->executeStatement('DELETE FROM iwac_search_change');
check($dashboard->indexAction()->getVariable('queueError') === null, 'dashboard recovers after schema installation');
$db->insert('vocabulary', ['id' => 1, 'namespace_uri' => 'http://purl.org/dc/terms/', 'prefix' => 'dcterms', 'label' => 'DC']);
$db->insert('vocabulary', ['id' => 2, 'namespace_uri' => 'http://purl.org/ontology/bibo/', 'prefix' => 'bibo', 'label' => 'BIBO']);
foreach ([1 => [1, 'title'], 2 => [1, 'subject'], 3 => [1, 'abstract'], 4 => [2, 'content'], 5 => [1, 'alternative']] as $id => [$vocab, $name]) {
    $db->insert('property', ['id' => $id, 'vocabulary_id' => $vocab, 'local_name' => $name, 'label' => $name]);
}
function item(int $id, int $class, string $title, bool $public = true): void
{
    global $db;
    $db->insert('resource', ['id' => $id, 'resource_type' => Omeka\Entity\Item::class, 'resource_class_id' => $class, 'title' => $title, 'is_public' => (int) $public, 'created' => '2026-01-01 00:00:00']);
    $db->insert('item', ['id' => $id]);
    value($id, 1, $title);
}
function value(int $id, int $property, ?string $text, bool $public = true, ?int $target = null): void
{
    global $db;
    $db->insert('`value`', ['resource_id' => $id, 'property_id' => $property, '`value`' => $text, 'value_resource_id' => $target, 'is_public' => (int) $public, 'type' => $target ? 'resource:item' : 'literal']);
}
function media(int $id, int $item, int $position, bool $public = true, bool $thumbnail = true): void
{
    global $db;
    $db->insert('resource', ['id' => $id, 'resource_type' => Omeka\Entity\Media::class, 'is_public' => (int) $public, 'created' => '2026-01-01 00:00:00']);
    $db->insert('media', ['id' => $id, 'item_id' => $item, 'ingester' => 'upload', 'renderer' => 'file', 'storage_id' => "media$id", 'has_original' => 1, 'has_thumbnails' => (int) $thumbnail, 'position' => $position]);
}
function itemSet(int $id, string $title, bool $public = true): void
{
    global $db;
    $db->insert('resource', ['id' => $id, 'resource_type' => Omeka\Entity\ItemSet::class, 'title' => $title, 'is_public' => (int) $public, 'created' => '2026-01-01 00:00:00']);
    $db->insert('item_set', ['id' => $id, 'is_open' => 0]);
}
item(1, 36, 'Public article');
item(2, 36, 'Private article', false);
item(10, 94, 'Authority');
item(11, 94, 'Hidden authority', false);
value(1, 2, null, true, 10);
value(1, 2, null, true, 11);
value(1, 3, 'CONFIDENTIAL ABSTRACT', false);
value(10, 5, 'CONFIDENTIAL ALIAS', false);
value(1, 4, str_repeat('context ', 80) . 'needle ' . str_repeat('context ', 80), false);
$reader = new OmekaSourceReader($db);
$authority = new EntityAuthority();
$registry = MapperRegistry::default($authority, new CountryResolver(dirname(__DIR__, 2) . '/data/newspaper-countries.json'));
$authority->build($reader);
$row = $reader->loadResources([1], $registry->allReadTerms())[1];
$doc = $registry->get('articles')->map($row['item'], $row['values'], null);
check(!str_contains(json_encode($doc), 'CONFIDENTIAL') && !str_contains(json_encode($doc), 'Hidden authority'), 'private values and linked private authorities excluded');
check(str_contains($doc['ocr_text'], 'needle') && !$doc['has_fulltext'], 'restricted OCR remains searchable with visibility flag');
check($reader->loadResources([2, 11], $registry->allReadTerms()) === []
    && array_map(static fn (array $row): int => $row['item']['id'], iterator_to_array($reader->streamDocs([36, 94], []), false)) === [1, 10], 'private items are never read for the index, public items with private values are');
$db->executeStatement('UPDATE `value` SET is_public=0 WHERE resource_id=10 AND property_id=1');
check($reader->loadResources([10], [])[10]['item']['title'] === '', 'cached private resource title never leaks');
$db->executeStatement('UPDATE `value` SET is_public=1 WHERE resource_id=10 AND property_id=1');

// The thumbnail: never a private media's, and the cataloguer's primary media
// before the first one, whenever a visitor could see it.
media(101, 1, 1, public: false);
media(102, 1, 2);
media(103, 1, 3);
media(104, 1, 4, thumbnail: false);
$thumbnail = static fn (?int $primary): ?string => $db->update('item', ['primary_media_id' => $primary], ['id' => 1]) >= 0 ? ($reader->mediaThumbnails([1, 2])[1] ?? null) : null;
check($thumbnail(null) === '/files/medium/media102.jpg', 'a private first media gives no thumbnail; the next public one does');
check($thumbnail(103) === '/files/medium/media103.jpg', 'the primary media wins over the first one');
check($thumbnail(101) === '/files/medium/media102.jpg' && $thumbnail(104) === '/files/medium/media102.jpg', 'a private or thumbnail-less primary media falls back to the first public one');
check($thumbnail(null) !== null && array_keys($reader->mediaThumbnails([1, 2])) === [1], 'an item without media has no thumbnail');

// A private set still says something about an item (its country, say) but its
// ID is never published.
itemSet(60, 'Public set');
itemSet(61, 'Private set', false);
$db->insert('item_item_set', ['item_id' => 1, 'item_set_id' => 60]);
$db->insert('item_item_set', ['item_id' => 1, 'item_set_id' => 61]);
$row = $reader->loadResources([1], $registry->allReadTerms())[1];
check($row['item']['item_sets'] === [60, 61] && $row['item']['public_item_sets'] === [60], 'the reader tells public item sets from private ones');
check($registry->get('articles')->map($row['item'], $row['values'], null)['item_set_ids'] === [60], 'only public item sets are indexed');

// More than one keyset page (500 rows): every item once, in ID order.
$many = range(20001, 21001);
foreach (array_chunk($many, 500) as $chunk) {
    $db->executeStatement('INSERT INTO resource (id, resource_type, resource_class_id, title, is_public, created) VALUES '
        . implode(',', array_map(static fn (int $id): string => "($id, 'Omeka\\\\Entity\\\\Item', 7777, 'Page', 1, '2026-01-01 00:00:00')", $chunk)));
}
$streamed = [];
foreach ($reader->streamDocs([7777], ['dcterms:title'], null, false) as $row) {
    $streamed[] = $row['item']['id'];
}
check($streamed === $many, 'streaming crosses keyset pages without losing or repeating an item');
$db->executeStatement('DELETE FROM resource WHERE resource_class_id = 7777');

$client = new Client(['api_key' => 'iwac-disposable-test-key', 'nodes' => [['host' => '127.0.0.1', 'port' => '18108', 'protocol' => 'http']], 'num_retries' => 0]);
$ops = new CollectionOps(fn() => $client);
foreach ($client->collections->retrieve() as $c) {
    $client->collections[$c['name']]->delete();
}
foreach (['iwac_v99_20200101_000000_aaaaaaaaaaaa', 'iwac_index_v99_20200101_000000_aaaaaaaaaaaa'] as $name) {
    $client->collections->create(['name' => $name, 'fields' => [['name' => '.*', 'type' => 'auto', 'optional' => true], ['name' => 'is_public', 'type' => 'bool'], ['name' => 'country_ss', 'type' => 'string[]', 'facet' => true, 'optional' => true], ['name' => 'type_s', 'type' => 'string', 'facet' => true, 'optional' => true]]]);
}
$client->aliases->upsert('iwac_current', ['collection_name' => 'iwac_v99_20200101_000000_aaaaaaaaaaaa']);
$client->aliases->upsert('iwac_index_current', ['collection_name' => 'iwac_index_v99_20200101_000000_aaaaaaaaaaaa']);
$incremental = new IncrementalIndexer($ops, $reader, $registry, $authority);
$incremental->reindexItems([1, 2, 10, 11]);
check($ops->document('iwac_current', '1') !== null && $ops->document('iwac_current', '2') === null && $ops->document('iwac_index_current', '11') === null, 'private items get no document in either collection');
$indexed = static fn (): array => [$ops->document('iwac_current', '1') !== null, $ops->document('iwac_index_current', '10') !== null];
$db->executeStatement('UPDATE resource SET is_public=0 WHERE id IN (1, 10)');
$incremental->reindexItems([1, 10]);
check($indexed() === [false, false], 'making an item private deletes its document');
$db->executeStatement('UPDATE resource SET is_public=1 WHERE id IN (1, 10)');
$incremental->reindexItems([1, 10]);
check($indexed() === [true, true], 'and making it public again brings it back');
$doc['embedding'] = [0.1, 0.2];
$ops->flushBatch('iwac_current', [$doc]);
check($ops->document('iwac_index_current', '10')['title'] === 'Authority', 'entity metadata indexed incrementally');
// The drain usually holds the content item alone: the authorities it links
// must be loaded for it, or its facets would silently be emptied.
$alone = $incremental->snapshot([1])[0]['content'];
check(($alone['persons_ss'] ?? null) === ['Authority'] && ($alone['entity_ids'] ?? null) === [10], 'a content item drained alone keeps its linked authorities');

// #131: the entity imports while Typesense rejects every content document (a
// bool field sent an array stands in for the embedding model being down).
// The drain must throw before deleting anything, so its rows stay pending.
[$authorityChange] = $incremental->snapshot([10]);
[$contentChange] = $incremental->snapshot([1]);
$contentChange['content']['is_public'] = ['not-a-bool'];
try {
    $incremental->applySnapshot([$authorityChange, $contentChange], tolerateRejected: true);
    $threw = false;
} catch (RuntimeException) {
    $threw = true;
}
check($threw && $ops->document('iwac_current', '1') !== null && $ops->document('iwac_index_current', '10') !== null, 'an accepted entity does not let a wholly rejected content batch empty the index');

$journal = new ChangeJournal($db);
$listener = new ItemEventListener($db, static function (): void {
});
require_once dirname(__DIR__, 2) . '/Module.php';
$services = new Laminas\ServiceManager\ServiceManager(['services' => ['Omeka\Connection' => $db, ItemEventListener::class => $listener]]);
$module = new IwacSearch\Module();
$module->setServiceLocator($services);
$module->install($services);
$module->upgrade('3.18.0', '3.19.0', $services);
$shared = new Laminas\EventManager\SharedEventManager();
$module->attachListeners($shared);
$events = new Laminas\EventManager\EventManager($shared, [Omeka\Api\Adapter\ItemAdapter::class]);
$events->trigger('api.execute.pre', null, ['request' => new Omeka\Api\Request('read', 'items')]);
check(true, 'real Omeka module lifecycle and read-event wiring');
$request = (new Omeka\Api\Request('update', 'items'))->setId(10);
$event = new Laminas\EventManager\Event('api.execute.pre', null, ['request' => $request]);
$listener->onBeforeWrite($event, 'items');
$db->executeStatement("UPDATE `value` SET value='Renamed authority' WHERE resource_id=10 AND property_id=1");
$listener->onAfterWrite($event, 'items');
check(in_array(1, $journal->pendingIds()['ids'], true), 'real Omeka update request journals reverse dependencies');
(new ChangeDrainer($db, $incremental))->run();
check(str_contains(json_encode($ops->document('iwac_current', '1')), 'Renamed authority'), 'authority rename refreshes linked content');

// Raw entities are the real api.execute.post payload, before representation conversion.
$entity = new Omeka\Entity\Item();
$idProperty = new ReflectionProperty(Omeka\Entity\Resource::class, 'id');
$idProperty->setValue($entity, 10);
$create = new Omeka\Api\Request('create', 'items');
$response = new Omeka\Api\Response();
$response->setContent($entity);
$createEvent = new Laminas\EventManager\Event('api.execute.post', null, ['request' => $create, 'response' => $response]);
$listener->onBeforeWrite($createEvent, 'items');
$listener->onAfterWrite($createEvent, 'items');
check(in_array(10, $journal->pendingIds()['ids'], true), 'raw create response journals generated ID');

$delete = (new Omeka\Api\Request('delete', 'items'))->setId(10);
$deleteEvent = new Laminas\EventManager\Event('api.execute.pre', null, ['request' => $delete]);
$listener->onBeforeWrite($deleteEvent, 'items');
$db->executeStatement('DELETE FROM resource WHERE id=10');
$db->executeStatement('DELETE FROM `value` WHERE value_resource_id=10 OR resource_id=10');
$listener->onAfterWrite($deleteEvent, 'items');
(new ChangeDrainer($db, $incremental))->run();
check($ops->document('iwac_index_current', '10') === null, 'deleted authority removed from entity index');
check(!str_contains(json_encode($ops->document('iwac_current', '1')), 'Renamed authority'), 'delete tombstone refreshes former referrers');
check($journal->status()['pending'] === 0, 'successful journal rows acknowledged');
$journal->append([1]);
$batch = $journal->batch();
$journal->append([1]);
check($journal->acknowledgeThrough($batch['items'], $batch['through']) === 1 && $journal->status()['pending'] === 1, 'acknowledgment cannot swallow a concurrent update');
$db->executeStatement('UPDATE iwac_search_change SET processed = 1');

// #133: a save journals each item before and after the write; a batch takes
// distinct items and acknowledges both copies, so none is applied twice.
$journal->append(range(1001, 1030));
$journal->append(range(1001, 1030));
$batch = $journal->batch(50);
check($batch['items'] === range(1001, 1030) && $journal->acknowledgeThrough($batch['items'], $batch['through']) === 60 && $journal->status()['pending'] === 0, 'a batch takes distinct items and acknowledges every copy');

// #133: members index only their sets' IDs, so editing a set journals the
// resources that link it as a value, not its members; removing it does both.
$db->insert('resource', ['id' => 50, 'resource_type' => Omeka\Entity\ItemSet::class, 'title' => 'Press', 'is_public' => 1, 'created' => '2026-01-01 00:00:00']);
$db->insert('item_set', ['id' => 50, 'is_open' => 0]);
$db->insert('item_item_set', ['item_id' => 1, 'item_set_id' => 50]);
value(2, 2, null, true, 50);
$setUpdate = (new Omeka\Api\Request('update', 'item_sets'))->setId(50);
$setUpdateEvent = new Laminas\EventManager\Event('api.execute.pre', null, ['request' => $setUpdate]);
$listener->onBeforeWrite($setUpdateEvent, 'item_sets');
$listener->onAfterWrite($setUpdateEvent, 'item_sets');
$queued = $journal->pendingIds()['ids'];
check(in_array(2, $queued, true) && !in_array(1, $queued, true), 'an item set update journals its referrers, not its members');
$db->executeStatement('UPDATE iwac_search_change SET processed = 1');
$setDelete = (new Omeka\Api\Request('delete', 'item_sets'))->setId(50);
$setDeleteEvent = new Laminas\EventManager\Event('api.execute.pre', null, ['request' => $setDelete]);
$listener->onBeforeWrite($setDeleteEvent, 'item_sets');
$db->executeStatement('DELETE FROM item_item_set WHERE item_set_id = 50');
$db->executeStatement('DELETE FROM `value` WHERE value_resource_id = 50');
$db->executeStatement('DELETE FROM item_set WHERE id = 50');
$db->executeStatement('DELETE FROM resource WHERE id = 50');
$listener->onAfterWrite($setDeleteEvent, 'item_sets');
$queued = $journal->pendingIds()['ids'];
check(in_array(1, $queued, true) && in_array(2, $queued, true), 'an item set delete journals its members and referrers');
$db->executeStatement('UPDATE iwac_search_change SET processed = 1');

// The same writes through the module's own event wiring, adapter by adapter.
$fire = static function (string $adapter, string $phase, array $params) use ($shared): void {
    (new Laminas\EventManager\EventManager($shared, [$adapter]))->trigger("api.execute.$phase", null, $params);
};
$save = static function (string $adapter, string $resource, int $id, ?Closure $write = null, string $operation = 'update') use ($fire): void {
    $request = (new Omeka\Api\Request($operation, $resource))->setId($id);
    $fire($adapter, 'pre', ['request' => $request]);
    if ($write !== null) {
        $write();
    }
    $fire($adapter, 'post', ['request' => $request]);
};
$queuedBy = static function (Closure $act) use ($db, $journal): array {
    $db->executeStatement('UPDATE iwac_search_change SET processed = 1');
    $act();
    $ids = $journal->pendingIds()['ids'];
    sort($ids);
    return $ids;
};
$mediaAdapter = Omeka\Api\Adapter\MediaAdapter::class;
$setAdapter = Omeka\Api\Adapter\ItemSetAdapter::class;
check($queuedBy(static fn () => $save($mediaAdapter, 'media', 102)) === [1], 'saving a media journals its item');
check($queuedBy(static fn () => $save($mediaAdapter, 'media', 104, static fn () => $db->executeStatement('DELETE FROM media WHERE id = 104'), 'delete')) === [1], 'deleting a media journals the item it was in');
$parent = new Omeka\Entity\Item();
$idProperty->setValue($parent, 2);
$added = new Omeka\Entity\Media();
$added->setItem($parent);
$mediaCreate = new Omeka\Api\Request('create', 'media');
$mediaResponse = new Omeka\Api\Response();
$mediaResponse->setContent($added);
check($queuedBy(static function () use ($fire, $mediaAdapter, $mediaCreate, $mediaResponse): void {
    $fire($mediaAdapter, 'pre', ['request' => $mediaCreate]);
    $fire($mediaAdapter, 'post', ['request' => $mediaCreate, 'response' => $mediaResponse]);
}) === [2], 'adding a media journals the item it was added to');

// A set made private: its ID must leave its members' documents, and come back
// when it is public again. Nothing else about a set touches its members.
$setVisible = static fn (int $id, int $public) => static fn () => $db->executeStatement('UPDATE resource SET is_public = ? WHERE id = ?', [$public, $id]);
$incremental->reindexItems([1]);
check($ops->document('iwac_current', '1')['item_set_ids'] === [60], 'the document names its public set only');
check($queuedBy(static fn () => $save($setAdapter, 'item_sets', 60, static fn () => $db->executeStatement("UPDATE resource SET title = 'Renamed' WHERE id = 60"))) === [], 'an ordinary set edit journals none of its members');
check($queuedBy(static fn () => $save($setAdapter, 'item_sets', 60, $setVisible(60, 0))) === [1], 'making a set private journals its members');
(new ChangeDrainer($db, $incremental))->run();
check(!isset($ops->document('iwac_current', '1')['item_set_ids']), 'the private set is no longer named in the index');
check($queuedBy(static fn () => $save($setAdapter, 'item_sets', 60, $setVisible(60, 1))) === [1], 'making it public again journals them too');
(new ChangeDrainer($db, $incremental))->run();
check($ops->document('iwac_current', '1')['item_set_ids'] === [60], 'and its ID is back');

$lock = new DatabaseLock($db, 'rebuild');
$lock->acquire();
$other = new DatabaseLock(DriverManager::getConnection($params), 'rebuild');
try {
    $other->acquire();
    throw new LogicException('Second rebuild acquired lock');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'already running'), 'concurrent rebuild excluded');
}
$lock->release();
$publicationConnection = DriverManager::getConnection($params);
$publication = new DatabaseLock($publicationConnection, 'publish');
$publication->acquire();
check((new ChangeDrainer($db, $incremental))->run() === 0, 'duplicate worker yields without holding catalog saves');
$freeMutation = IwacSearch\Indexer\MutationLock::exclusive($publicationConnection);
check($freeMutation->tryAcquire(), 'busy worker releases its mutation gate');
$freeMutation->release();
$publication->release();

// The striped gate on the real server: saves do not wait for one another;
// the drain snapshot and the cutover still exclude every save.
$editorA = DriverManager::getConnection($params);
$editorB = DriverManager::getConnection($params);
$cutover = DriverManager::getConnection($params);
$listenerA = new ItemEventListener($editorA, static function (): void {
}, gate: new IwacSearch\Indexer\WriteGate(IwacSearch\Indexer\MutationLock::writer($editorA), 1));
$listenerB = new ItemEventListener($editorB, static function (): void {
}, gate: new IwacSearch\Indexer\WriteGate(IwacSearch\Indexer\MutationLock::writer($editorB), 1));
$saveA = new Laminas\EventManager\Event('api.execute.pre', null, ['request' => (new Omeka\Api\Request('update', 'items'))->setId(1)]);
$saveB = new Laminas\EventManager\Event('api.execute.pre', null, ['request' => (new Omeka\Api\Request('update', 'items'))->setId(10)]);
$listenerA->onBeforeWrite($saveA, 'items');
$listenerB->onBeforeWrite($saveB, 'items'); // the single global gate made this wait out A's save
check(true, 'two editors\' saves are in flight side by side');
check(!IwacSearch\Indexer\MutationLock::exclusive($cutover)->tryAcquire(), 'a save in flight excludes the drain snapshot and the cutover');
$asked = microtime(true);
check((new ChangeDrainer($db, $incremental, gateWaitSeconds: 1))->run() === 0 && $journal->status()['pending'] > 0, 'the drain yields to a save that outlasts its wait');
$waited = microtime(true) - $asked;
check($waited >= 0.9 && $waited < 4, 'and that wait is bounded');
$listenerA->onAfterWrite($saveA, 'items');
check(!IwacSearch\Indexer\MutationLock::exclusive($cutover)->tryAcquire(), 'every save in flight must finish first');
$listenerB->onAfterWrite($saveB, 'items');
$exclusive = IwacSearch\Indexer\MutationLock::exclusive($cutover);
check($exclusive->tryAcquire(), 'the gate is free once the saves are done');
try {
    $listenerA->onBeforeWrite($saveA, 'items');
    throw new LogicException('A save slipped past the cutover');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'write gate busy'), 'the cutover holds every save, which fails loudly once its wait runs out');
}
$exclusive->release();
(new ChangeDrainer($db, $incremental))->run();
check($journal->status()['pending'] === 0, 'the saves made side by side are drained');

// Under steady saving a stripe is always taken when the drain looks. It used
// to give up at once, so nothing was applied until the saving stopped; now it
// waits for the save in flight. A second process holds that save's stripe.
$journal->append([1]);
$held = 'iwac_search:' . substr(hash('sha256', 'iwac_search_test'), 0, 16) . ':mutation:3';
$saving = proc_open([PHP_BINARY, '-r', sprintf(
    '$db = new PDO(%s, "root"); echo $db->query(%s)->fetchColumn(), "\n"; usleep(1200000);',
    var_export('mysql:unix_socket=' . $params['unix_socket'] . ';dbname=iwac_search_test', true),
    var_export("SELECT GET_LOCK('$held', 0)", true)
)], [1 => ['pipe', 'w']], $pipes);
check($saving !== false && trim((string) fgets($pipes[1])) === '1', 'another process has a save in flight');
check((new ChangeDrainer($db, $incremental))->run() === 1, 'the drain waits out a short save instead of giving up');
proc_close($saving);

// The worker lease: one worker at a time, no lost wake-up, stale takeover.
$lease = new IwacSearch\Indexer\WorkerLease($db);
$lease->release();
$dispatched = 0;
$dispatch = static function () use (&$dispatched): void {
    $dispatched++;
};
check($lease->wake($dispatch) && !$lease->wake($dispatch) && $dispatched === 1 && $lease->status()['alive'], 'only the save that wins the worker lease dispatches a drain');
$lease->begin(); // the dispatched worker starts a pass…
$journal->append([1]); // …a save journals during it and asks again
check(!$lease->wake($dispatch) && $dispatched === 1 && !$lease->finish(), 'a request during a pass keeps the live worker from exiting');
$drainer = new ChangeDrainer($db, $incremental);
check($drainer->work($lease) >= 1 && $journal->status()['pending'] === 0 && !$lease->status()['alive'], 'the worker drains every request, then gives the lease back');
$lease->claim();
$lease->backoff();
check(!$lease->claim(), 'a failed worker holds the lease for one stale window');
$db->executeStatement("UPDATE iwac_search_worker SET heartbeat = NOW() - INTERVAL 1 HOUR");
check($lease->claim(), 'a dead worker\'s stale lease is taken over');
$lease->release();
try {
    $lease->wake(static function (): void {
        throw new RuntimeException('dispatcher down');
    });
    throw new LogicException('A failed dispatch went unnoticed');
} catch (RuntimeException $e) {
    check($e->getMessage() === 'dispatcher down' && !$lease->status()['alive'] && $lease->status()['requested'], 'a failed dispatch gives the lease back and keeps the request');
}
$journal->append([1]);
$publication->acquire(); // another drainer is busy: this worker can only wait
$successors = 0;
$lease->claim();
$applied = $drainer->work($lease, null, static function () use (&$successors): void {
    $successors++;
}, 1);
check($applied === 0 && $successors === 1 && $lease->status()['alive'] && $lease->status()['requested'], 'a worker out of time hands the lease to its successor');
$publication->release();
$drainer->work($lease);
check($journal->status()['pending'] === 0 && !$lease->status()['alive'], 'the successor drains what was left');

$ops->flushBatch('iwac_current', [['id' => '30', 'title_txt' => 'needle', 'is_public' => true, 'country_ss' => ['Bénin']], ['id' => '31', 'title_txt' => 'needle', 'is_public' => true, 'country_ss' => ['Togo']], ['id' => '32', 'title_txt' => 'needle', 'is_public' => false, 'country_ss' => ['Togo']]]);
$result = $client->collections['iwac_current']->documents->search(['q' => '*', 'filter_by' => ScopeFilters::combine('is_public:=true', 'country_ss:=Bénin || country_ss:=Togo')]);
check($result['found'] === 2, 'OR scope cannot bypass public guard on real Typesense');
$parent = $client->keys->create(['description' => 'Disposable public policy test', 'actions' => ['documents:search'], 'collections' => TypesenseSearchKeyProvider::DEFAULT_COLLECTION_SCOPE]);
$key = $client->keys->generateScopedSearchKey($parent['value'], ['filter_by' => 'is_public:=true', ...PublicSearchPolicy::parameters()]);
$public = new Client(['api_key' => $key, 'nodes' => [['host' => '127.0.0.1', 'port' => '18108', 'protocol' => 'http']], 'num_retries' => 0]);
$result = $public->collections['iwac_current']->documents->search(['q' => 'needle', 'query_by' => 'ocr_text', 'highlight_fields' => 'ocr_text', 'highlight_full_fields' => 'ocr_text', 'snippet_threshold' => 10000, 'highlight_affix_num_tokens' => 10000, 'exclude_fields' => '', 'include_fields' => '*']);
check($result['found'] === 1, 'alias-only parent authorizes live alias');
// Pinned hits are results the engine adds by ID. The key's filter has to
// cover them too, whatever the request asks for.
$idsOf = static function (array $result): array {
    $ids = array_map(static fn (array $hit): string => (string) $hit['document']['id'], $result['hits']);
    sort($ids);
    return $ids;
};
$pin = ['q' => 'needle', 'query_by' => 'title_txt', 'pinned_hits' => '32:1'];
$pinned = $client->collections['iwac_current']->documents->search(['filter_by' => 'is_public:=true', 'filter_curated_hits' => false] + $pin);
check($idsOf($pinned) === ['30', '31', '32'], 'Typesense leaves pinned hits outside filter_by by default');
foreach ([$pin, ['filter_curated_hits' => false] + $pin, ['filter_by' => 'is_public:=false', 'q' => '*'] + $pin] as $attempt) {
    $answer = $public->collections['iwac_current']->documents->search($attempt);
    check(!in_array('32', $idsOf($answer), true) && $answer['found'] === count($answer['hits']) && $answer['found'] <= 2, 'a public key cannot pin a private document');
}
check(!isset($result['hits'][0]['document']['ocr_text']), 'scoped exclusions cannot be widened');
check(!isset($result['hits'][0]['document']['embedding']), 'public response omits embedding vectors');
check(str_contains(json_encode($result['hits'][0]['highlights'] ?? []), 'needle'), 'restricted OCR snippets still render');
check(strlen(json_encode($result['hits'][0]['highlights'] ?? [])) < 1000, 'scoped highlight limits resist full-field and oversized-snippet overrides');
try {
    $public->collections['iwac_v99_20200101_000000_aaaaaaaaaaaa']->documents->search(['q' => '*']);
    throw new LogicException('Old generation accessible');
} catch (Typesense\Exceptions\RequestUnauthorized) {
    check(true, 'public key cannot search retained generation directly');
}
$client->keys[(string) $parent['id']]->delete();

// A change the drain has not applied yet is hidden from a freshly minted key
// (and the key is short-lived); once drained, a fresh key shows it again.
$settingsStore = new class implements Omeka\Settings\SettingsInterface {
    private array $values = [];
    public function set($id, $value)
    {
        $this->values[$id] = $value;
    }
    public function get($id, $default = null)
    {
        return $this->values[$id] ?? $default;
    }
    public function delete($id)
    {
        unset($this->values[$id]);
    }
};
$provider = new TypesenseSearchKeyProvider(
    clientFactory: static fn () => $client,
    settings: $settingsStore,
    searchKeyFile: '/nonexistent',
    pendingIds: static fn (): array => (new ChangeJournal($db))->pendingIds(ChangeJournal::HIDDEN_LIMIT),
);
$found = static function (array $minted, array $extra = []): array {
    $public = new Client(['api_key' => $minted['key'], 'nodes' => [['host' => '127.0.0.1', 'port' => '18108', 'protocol' => 'http']], 'num_retries' => 0]);
    $hits = $public->collections['iwac_current']->documents->search(['q' => 'needle', 'query_by' => 'title_txt'] + $extra)['hits'];
    $ids = array_map(static fn (array $hit): string => (string) $hit['document']['id'], $hits);
    sort($ids);
    return $ids;
};
$plain = $provider->mintPublicScopedKey();
check($found($plain) === ['30', '31'] && $plain['expires_in'] === 3600, 'with nothing pending the key is the plain one');
$journal->append([31]);
$hiding = $provider->mintPublicScopedKey();
check($found($hiding) === ['30'] && $hiding['expires_in'] === TypesenseSearchKeyProvider::PENDING_KEY_SECONDS, 'a pending change is hidden from a fresh short-lived key');
check($found($hiding, ['pinned_hits' => '31:1,32:1']) === ['30'], 'nor can it be pinned back');
check($found($plain) === ['30', '31'], 'keys minted before the change are not affected (the drain applies it within seconds)');
$db->executeStatement('UPDATE iwac_search_change SET processed = 1');
check($found($provider->mintPublicScopedKey()) === ['30', '31'], 'once drained, a fresh key shows it again');
$journal->append(range(5001, 5300));
$bounded = $journal->pendingIds(ChangeJournal::HIDDEN_LIMIT);
check(!$bounded['complete'] && count($bounded['ids']) === ChangeJournal::HIDDEN_LIMIT && $bounded['ids'][0] === 5300, 'the hidden list is bounded to the newest changes');
check(count($found($provider->mintPublicScopedKey())) === 2, 'a key hiding the bound still authorises searches');
$db->executeStatement('UPDATE iwac_search_change SET processed = 1');
echo "Integration contracts passed.\n";
