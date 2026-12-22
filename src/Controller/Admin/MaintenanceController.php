<?php

declare(strict_types=1);

namespace IwacSearch\Controller\Admin;

use Closure;
use Doctrine\DBAL\Exception\TableNotFoundException;
use IwacSearch\Controller\HttpMessages;
use IwacSearch\Form\MaintenanceForm;
use IwacSearch\Indexer\AnalyticsSync;
use IwacSearch\IwacInstance;
use IwacSearch\Job\BulkReindex;
use IwacSearch\Job\ProvisionAnalytics;
use IwacSearch\Job\SyncStopwords;
use IwacSearch\Job\SyncSynonyms;
use IwacSearch\Util\ExceptionMessage;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
use Omeka\Stdlib\Message;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Typesense\Client as TypesenseClient;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Exceptions\TypesenseClientError;

/**
 * Admin maintenance page for the IwacSearch module.
 *
 * All POST actions dispatch Omeka jobs so none blocks the request and
 * each leaves an audit trail at /admin/job/{id}/log:
 *
 *   indexAction          GET   /admin/iwac-search/maintenance
 *     Renders the page: index status, search-analytics digest (top /
 *     no-hit queries), and the action forms.
 *
 *   reindexAction        POST  …/maintenance/reindex
 *     Dispatches IwacSearch\Job\BulkReindex (~5–15 min).
 *     Equivalent to running cli/reindex.php inside the php container.
 *
 *   syncStopwordsAction  POST  …/maintenance/sync-stopwords
 *     Dispatches IwacSearch\Job\SyncStopwords (~1 s).
 *
 *   syncSynonymsAction   POST  …/maintenance/sync-synonyms
 *     Dispatches IwacSearch\Job\SyncSynonyms (~1 s). Synonym expansion is
 *     search-time, so edits to data/synonyms-fr.json go live immediately.
 *
 *   provisionAnalyticsAction POST …/maintenance/provision-analytics
 *     Dispatches IwacSearch\Job\ProvisionAnalytics — creates the
 *     popular/no-hit analytics rules once the server flags are enabled.
 *
 *   retryChangesAction   POST  …/maintenance/retry-changes
 *     Dispatches IwacSearch\Job\DrainChanges for pending journal rows,
 *     even while the worker lease is held (after a failure the lease backs
 *     off for two minutes; this is the operator's "retry now").
 *
 *   pruneCollectionsAction POST …/maintenance/prune-collections
 *     Dispatches IwacSearch\Job\PruneCollections (retention cleanup).
 *
 * ACL: editor + site-admin + global-admin (granted in Module::onBootstrap).
 * The /admin/ parent route already enforces authentication, so the ACL
 * grant just narrows which logged-in roles can reach the page.
 */
class MaintenanceController extends AbstractActionController
{
    use HttpMessages;

    /**
     * @param string $collectionBaseName Base collection name from
     *   data/schema.yaml (e.g. "iwac_v1"). Each reindex builds a
     *   timestamped variant — `${baseName}_YYYYMMDD_HHMMSS` — and
     *   atomic-swaps the iwac_current alias to it. We surface the
     *   base name in the page description and flash messages so the
     *   prose stays accurate after every schema bump.
     * @param Closure(): TypesenseClient|null $clientFactory Lazy, memoizing
     *   client factory (TypesenseClientLazy) so a missing Docker secret /
     *   unreachable Typesense degrades to an "unreachable" status panel
     *   rather than a 500.
     */
    public function __construct(
        private readonly string $collectionBaseName = 'iwac_v1',
        private readonly ?Closure $clientFactory = null,
        private readonly string $contentAlias = IwacInstance::CONTENT_ALIAS,
        private readonly string $indexAlias = IwacInstance::INDEX_ALIAS,
        private readonly ?\IwacSearch\Indexer\ChangeJournal $journal = null,
        // Read for the generation list's status column; null hides it.
        private readonly ?\IwacSearch\Indexer\GenerationLedger $ledger = null,
        // Read for the drain worker's status line; null hides it.
        private readonly ?\IwacSearch\Indexer\WorkerLease $lease = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Render the maintenance page.
     *
     * One POST form per maintenance action, each carrying its own CSRF
     * token (re-issued per render via Laminas\Form\Element\Csrf) and
     * wrapping a single submit button. Posting redirects to one of the
     * action handlers below.
     *
     * Also passes the live `collectionBaseName` to the view so the
     * description prose can spell out the actual collection name
     * the reindex will build, instead of hardcoding "iwac_v1".
     */
    public function indexAction(): ViewModel
    {
        $queue = null;
        $queueError = null;
        $worker = null;
        try {
            $this->journal?->assertInstalled();
            $queue = $this->journal?->status();
            $worker = $this->lease?->status();
        } catch (TableNotFoundException) {
            $queueError = 'IWAC Search database setup is incomplete. Open Modules and upgrade IWAC Search. If no upgrade is offered, ask your administrator to run php cli/repair-schema.php from the IwacSearch module directory, then reload this page. Run a full reindex after recovery.'; // @translate
        } catch (Throwable) {
            $queueError = 'IWAC Search could not read its indexing queue. Check the Omeka database connection and permissions before running maintenance.'; // @translate
        }
        return new ViewModel([
            'queue' => $queue,
            'queueError' => $queueError,
            'worker' => $worker,
            'retryForm' => $this->getForm(MaintenanceForm::class),
            'pruneForm' => $this->getForm(MaintenanceForm::class),
            'reindexForm'         => $this->getForm(MaintenanceForm::class),
            'stopwordsForm'       => $this->getForm(MaintenanceForm::class),
            'synonymsForm'        => $this->getForm(MaintenanceForm::class),
            'analyticsForm'       => $this->getForm(MaintenanceForm::class),
            'collectionBaseName'  => $this->collectionBaseName,
            ...$this->collectServerState(),
        ]);
    }

    /**
     * Everything the page reads from Typesense, in as few calls as it can.
     *
     * The collection and alias listings the generation table needs also
     * answer the status rows (an alias's document count is its target's), so
     * those cost no call of their own while the listings answer. The first
     * call that gets no HTTP answer at all (refused, timed out) ends the
     * probing: each later one would wait out the same timeout, so the page
     * renders every panel as unreachable, with that error, after one wait
     * instead of six.
     *
     * A client that cannot be built (no admin secret) is reported the same
     * way, with its cause. A call Typesense REFUSES (a wrong admin key, an
     * internal error) is neither down nor empty: the row says so, because
     * reading it as "0 documents" sent operators to a full reindex the same
     * key could not have run.
     *
     * @return array{
     *   statuses: list<array{alias: string, label: string, reachable: bool, documents: ?int, error: ?string}>,
     *   generations: array{available: bool, error: ?string, generations: list<array{name: string, documents: int, created: ?int, serves: list<string>, ledger: ?string}>, memory: ?array{active: ?int, used: ?int, total: ?int}},
     *   analytics: array{available: bool, reason: ?string, popular: list<array{q: string, count: int}>, nohits: list<array{q: string, count: int}>}
     * }
     */
    private function collectServerState(): array
    {
        $client = null;
        $listing = null;
        $down = null;
        $refused = null;
        try {
            $client = $this->clientFactory !== null ? ($this->clientFactory)() : null;
        } catch (Throwable $e) {
            $this->logger->error('IwacSearch maintenance: no Typesense client', ['error' => ExceptionMessage::chain($e)]);
            $down = self::rootCause($e);
        }
        if ($client !== null) {
            try {
                $listing = [
                    'aliases'     => $client->aliases->retrieve()['aliases'] ?? [],
                    'collections' => $client->collections->retrieve(),
                ];
            } catch (Throwable $e) {
                $down = self::unanswered($e);
                $refused = $down === null ? $e : null;
            }
        }
        $generations = $this->collectGenerations($client, $listing, $down);
        $generations['error'] ??= ($down ?? $refused)?->getMessage();
        $statuses = $this->collectStatuses($client, $listing, $down);
        return [
            'statuses'    => $statuses,
            'generations' => $generations,
            'analytics'   => $this->collectAnalytics($client, $down),
        ];
    }

    /**
     * The exception when a request got no HTTP answer, else null: Typesense's
     * own errors (TypesenseClientError) carry a status code, so the server is up.
     */
    private static function unanswered(Throwable $e): ?Throwable
    {
        return $e instanceof TypesenseClientError ? null : $e;
    }

    /** What an operator can act on, below Laminas's ServiceNotCreatedException wrapper. */
    private static function rootCause(Throwable $e): Throwable
    {
        while (($previous = $e->getPrevious()) !== null) {
            $e = $previous;
        }
        return $e;
    }

    /**
     * Read back the aggregated search analytics for the dashboard: top
     * queries with results + top queries WITHOUT results (the curator
     * worklist — missing transliterations become synonym candidates).
     *
     * available:false with a null reason means "not provisioned yet" —
     * rendered as setup guidance, not an error.
     *
     * @return array{
     *   available: bool, reason: ?string,
     *   popular: list<array{q: string, count: int}>,
     *   nohits: list<array{q: string, count: int}>
     * }
     */
    private function collectAnalytics(?TypesenseClient $client, ?Throwable $down): array
    {
        $out = ['available' => false, 'reason' => null, 'popular' => [], 'nohits' => []];
        if ($down !== null) {
            $out['reason'] = $down->getMessage();
            return $out;
        }
        if ($client === null) {
            return $out;
        }

        try {
            $out['popular']   = $this->topQueries($client, AnalyticsSync::POPULAR_COLLECTION);
            $out['nohits']    = $this->topQueries($client, AnalyticsSync::NOHITS_COLLECTION);
            $out['available'] = true;
        } catch (ObjectNotFound) {
            // No destination collection = analytics never provisioned (or
            // server flags absent). The reason stays null in that common case,
            // so the view shows setup guidance instead of an error.
            return $out;
        } catch (Throwable $e) {
            $out['reason'] = $e->getMessage();
        }
        return $out;
    }

    /**
     * @return list<array{q: string, count: int}>
     */
    private function topQueries(TypesenseClient $client, string $collection): array
    {
        $response = $client->collections[$collection]->documents->search([
            'q'        => '*',
            'query_by' => 'q',
            'sort_by'  => 'count:desc',
            'per_page' => 15,
        ]);

        $rows = [];
        foreach ($response['hits'] ?? [] as $hit) {
            $doc = $hit['document'] ?? null;
            if (is_array($doc) && isset($doc['q'])) {
                $rows[] = ['q' => (string) $doc['q'], 'count' => (int) ($doc['count'] ?? 0)];
            }
        }
        return $rows;
    }

    /**
     * One status row per Typesense collection (content + entity index):
     * whether it's reachable and its live document count. `documents` is 0
     * only when Typesense says the collection does not exist (never built);
     * it is null, with an `error`, when the server is unreachable or refuses
     * the request.
     *
     * Read from the listings when they answered; otherwise each alias is
     * retrieved.
     *
     * @param  ?array{aliases: mixed, collections: mixed} $listing null when it did not answer
     * @return list<array{alias: string, label: string, reachable: bool, documents: ?int, error: ?string}>
     */
    private function collectStatuses(?TypesenseClient $client, ?array $listing, ?Throwable &$down): array
    {
        $targets = [
            ['alias' => $this->contentAlias, 'label' => 'Content (articles, documents, publications, references)'], // @translate
            ['alias' => $this->indexAlias,   'label' => 'Entity index (people, places, organisations, topics…)'], // @translate
        ];

        $rows = [];
        foreach ($targets as $target) {
            $row = [
                'alias'     => $target['alias'],
                'label'     => $target['label'],
                'reachable' => false,
                'documents' => null,
                'error'     => null,
            ];

            if ($down !== null) {
                $row['error'] = $down->getMessage();
            } elseif ($listing !== null) {
                // What retrieving the alias would answer: its target's row,
                // or a 404 (never reindexed) from a server that is up.
                $info = self::listedCollection($listing, $target['alias']);
                $row['reachable'] = true;
                $row['documents'] = $info === null ? 0 : (isset($info['num_documents']) ? (int) $info['num_documents'] : null);
            } elseif ($client !== null) {
                try {
                    $info = $client->collections[$target['alias']]->retrieve();
                    $row['reachable'] = true;
                    $row['documents'] = isset($info['num_documents']) ? (int) $info['num_documents'] : null;
                } catch (ObjectNotFound) {
                    // A 404 is an answer: the collection was never built.
                    $row['reachable'] = true;
                    $row['documents'] = 0;
                } catch (Throwable $e) {
                    $down = self::unanswered($e);
                    $row['reachable'] = $down === null;
                    $row['error'] = $e->getMessage();
                }
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The listed collection a name resolves to, as retrieving it would: an
     * alias's target, else a collection of that name; null when neither.
     *
     * @param  array{aliases: mixed, collections: mixed} $listing
     * @return ?array<mixed>
     */
    private static function listedCollection(array $listing, string $name): ?array
    {
        $target = $name;
        foreach (is_array($listing['aliases']) ? $listing['aliases'] : [] as $alias) {
            if (is_array($alias) && ($alias['name'] ?? null) === $name) {
                $target = (string) ($alias['collection_name'] ?? '');
                break;
            }
        }
        foreach (is_array($listing['collections']) ? $listing['collections'] : [] as $collection) {
            if (is_array($collection) && ($collection['name'] ?? null) === $target) {
                return $collection;
            }
        }
        return null;
    }

    /**
     * Every IWAC index generation on the server — live, retained for
     * rollback, or left by a failed build — with its size and the aliases it
     * serves, plus Typesense's own memory figure. Typesense keeps every
     * collection in RAM, so this is the number to check before a rebuild and
     * the reason to run the retention cleanup.
     *
     * `ledger` is the generation ledger's status (live / previous / retired /
     * building), null for a collection it never recorded (built before 3.27)
     * or when the ledger cannot be read.
     *
     * @param  ?array{aliases: mixed, collections: mixed} $listing null when it did not answer
     * @return array{
     *   available: bool,
     *   error: ?string,
     *   generations: list<array{name: string, documents: int, created: ?int, serves: list<string>, ledger: ?string}>,
     *   memory: ?array{active: ?int, used: ?int, total: ?int}
     * }
     */
    private function collectGenerations(?TypesenseClient $client, ?array $listing, ?Throwable &$down): array
    {
        $out = ['available' => false, 'error' => null, 'generations' => [], 'memory' => null];
        if ($client === null || $listing === null) {
            return $out;
        }
        try {
            $recorded = [];
            try {
                $recorded = $this->ledger?->generations() ?? [];
            } catch (Throwable) {
                // The ledger is informational here; the server's list stands alone.
            }
            $serves = [];
            foreach (is_array($listing['aliases']) ? $listing['aliases'] : [] as $alias) {
                $serves[(string) ($alias['collection_name'] ?? '')][] = (string) ($alias['name'] ?? '');
            }
            foreach (is_array($listing['collections']) ? $listing['collections'] : [] as $collection) {
                $name = (string) ($collection['name'] ?? '');
                if (preg_match('/^iwac_(?:index_)?v[0-9]+_/', $name) !== 1) {
                    continue;
                }
                $out['generations'][] = [
                    'name'      => $name,
                    'documents' => (int) ($collection['num_documents'] ?? 0),
                    'created'   => isset($collection['created_at']) ? (int) $collection['created_at'] : null,
                    'serves'    => $serves[$name] ?? [],
                    'ledger'    => $recorded[$name]['status'] ?? null,
                ];
            }
            usort($out['generations'], static fn (array $a, array $b): int => strcmp($b['name'], $a['name']));
            $out['available'] = true;
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
            return $out;
        }
        try {
            $metrics = $client->metrics->retrieve();
            $bytes = static fn (string $key): ?int => is_numeric($metrics[$key] ?? null) ? (int) $metrics[$key] : null;
            $out['memory'] = [
                'active' => $bytes('typesense_memory_active_bytes'),
                'used'   => $bytes('system_memory_used_bytes'),
                'total'  => $bytes('system_memory_total_bytes'),
            ];
        } catch (Throwable $e) {
            // Metrics are informational; the generation list stands alone.
            $down = self::unanswered($e);
        }
        return $out;
    }

    /**
     * POST: dispatch a BulkReindex job, flash a link to the job log,
     * redirect back to the maintenance page. The form's `allow_shrink`
     * checkbox becomes the job argument that lifts the shrink guard.
     */
    public function reindexAction(): Response
    {
        $request = $this->httpRequest();
        $allowShrink = $request->isPost() && (string) $request->getPost('allow_shrink', '') === '1';
        $description = sprintf(
            $this->translate('Bulk reindex queued — reads fresh data from the Omeka database, builds a fresh %s_<timestamp> collection alongside the live one, and atomic-swaps the iwac_current alias once verification passes.'),
            $this->collectionBaseName
        );
        if ($allowShrink) {
            $description .= ' ' . $this->translate('The smaller-corpus check is off for this run.');
        }
        return $this->dispatchJob(
            BulkReindex::class,
            $description,
            $allowShrink ? ['allow_shrink' => true] : []
        );
    }

    /**
     * POST: dispatch a SyncStopwords job. Quick (<1 s); the redirect
     * round-trip arrives faster than the user can blink.
     */
    public function syncStopwordsAction(): Response
    {
        return $this->dispatchJob(
            SyncStopwords::class,
            $this->translate('Stopwords sync queued — refreshes the fr_default set from data/stopwords-fr.json.')
        );
    }

    /**
     * POST: dispatch a SyncSynonyms job. Synonym expansion is search-time,
     * so the refreshed set is live the moment the job finishes.
     */
    public function syncSynonymsAction(): Response
    {
        return $this->dispatchJob(
            SyncSynonyms::class,
            $this->translate('Synonyms sync queued — refreshes the iwac_synonyms set from data/synonyms-fr.json.')
        );
    }

    /**
     * POST: dispatch a ProvisionAnalytics job — creates the popular / no-hit
     * query analytics rules + destination collections. Fails loudly in the
     * job log if the server lacks the analytics flags.
     */
    public function provisionAnalyticsAction(): Response
    {
        return $this->dispatchJob(
            ProvisionAnalytics::class,
            $this->translate('Analytics provisioning queued — creates the popular-queries and no-hit-queries rules.')
        );
    }

    /**
     * POST: dispatch a DrainChanges job — retries journaled changes that a
     * previous drain could not apply (e.g. during a Typesense outage).
     */
    public function retryChangesAction(): Response
    {
        return $this->dispatchJob(
            \IwacSearch\Job\DrainChanges::class,
            $this->translate('Pending index changes queued for retry.')
        );
    }

    /**
     * POST: dispatch a PruneCollections job — removes old, inactive index
     * generations under the rebuild lock (see CollectionRetention). A
     * rebuild already removes the generations it retires; this catches what
     * an interrupted rebuild left and builds from before the ledger.
     */
    public function pruneCollectionsAction(): Response
    {
        return $this->dispatchJob(
            \IwacSearch\Job\PruneCollections::class,
            $this->translate('Old index generations queued for cleanup; every alias target and each alias\'s previous generation are retained.')
        );
    }

    /**
     * Shared dispatch path: validate the form (= validate CSRF), dispatch
     * the job, attach a flash message linking to the job log, redirect
     * back to the maintenance page.
     *
     * `$description` arrives translated, as plain text: the messenger
     * translates the flash message's own text ("%1$s Track progress: …"),
     * never its arguments, and prints it unescaped for the job link.
     *
     * @param class-string $jobClass
     * @param array<string, mixed> $args job arguments
     */
    private function dispatchJob(string $jobClass, string $description, array $args = []): Response
    {
        $request = $this->httpRequest();
        if (!$request->isPost()) {
            // GETting the dispatch URL directly = land on the form page.
            return $this->redirect()->toRoute('admin/iwac-search/maintenance');
        }

        $form = $this->getForm(MaintenanceForm::class);
        $form->setData($request->getPost()->toArray());
        if (!$form->isValid()) {
            $this->messenger()->addError('Invalid form submission. Please reload the page and try again.'); // @translate
            return $this->redirect()->toRoute('admin/iwac-search/maintenance');
        }

        try {
            $this->journal?->assertInstalled();
        } catch (Throwable) {
            $this->messenger()->addError('IWAC Search database setup is unavailable. Open the maintenance page for recovery instructions before retrying.'); // @translate
            return $this->redirect()->toRoute('admin/iwac-search/maintenance');
        }

        $job = $this->jobDispatcher()->dispatch($jobClass, $args);

        $jobUrl = $this->url()->fromRoute(
            'admin/id',
            ['controller' => 'job', 'id' => $job->getId()]
        );
        // The message carries the job link's markup, so it is not escaped
        // as a whole: the description is plain text and is escaped here, or
        // a literal `<timestamp>` in it reaches the browser as an unknown tag
        // and disappears.
        $message = new Message(
            '%1$s Track progress: %2$sjob #%3$d%4$s', // @translate
            htmlspecialchars($description, ENT_QUOTES, 'UTF-8'),
            sprintf('<a href="%s">', htmlspecialchars($jobUrl, ENT_QUOTES, 'UTF-8')),
            $job->getId(),
            '</a>'
        );
        $message->setEscapeHtml(false);
        $this->messenger()->addSuccess($message);

        return $this->redirect()->toRoute('admin/iwac-search/maintenance');
    }
}
