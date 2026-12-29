<?php

declare(strict_types=1);

namespace IwacSearch\Controller;

use IwacSearch\Indexer\CurationSync;
use IwacSearch\IwacInstance;
use IwacSearch\Search\HealthProbe;
use IwacSearch\Search\InitialResponseRenderer;
use IwacSearch\Search\PresetCatalog;
use IwacSearch\Search\RetiredQuery;
use IwacSearch\Search\SearchDefaults;
use IwacSearch\Search\SearchStateQuery;
use IwacSearch\Search\SurfaceBootstrap;
use IwacSearch\Search\TypesenseSearchKeyProvider;
use IwacSearch\Site\PublicRoutes;
use IwacSearch\Util\ExceptionMessage;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Public discovery controller.
 *
 *   GET /search             — HTML shell + Svelte bundle (standalone surface)
 *   GET /search/everything  — federated Content + Entities surface
 *   GET /discovery/token    — mints a 1h scoped key for the browser
 *   GET /discovery/health   — Typesense reachable and searchable + indexing backlog
 *   GET /browse[/:slug]     — legacy redirect to /search (the curated
 *                             browse-config system was retired)
 *
 * Same root + state script contract as IwacSearchBlock so the same
 * Svelte client mounts on every surface.
 *
 * Every JSON response carries an X-Request-ID header, and every JSON error
 * the {@see ErrorEnvelope} body (a stable `code` plus that `request_id`); the
 * cause goes to the Omeka log under the same id, never into the response.
 * A new action must also be added to Module::PUBLIC_ACTIONS, or anonymous
 * visitors are refused it before it runs.
 */
class SearchController extends AbstractActionController
{
    use HttpMessages;

    public function __construct(
        private readonly TypesenseSearchKeyProvider $keyProvider,
        private readonly InitialResponseRenderer $initialRenderer,
        /** @var array<string, mixed> */
        private readonly array $config = [],
        private readonly LoggerInterface $logger = new NullLogger(),
        // Defaults to a probe that can reach nothing: it reports unhealthy
        // rather than pretending, should a caller forget to wire it.
        private readonly HealthProbe $health = new HealthProbe(null, null, null),
        // The current site's UI locale, as the iwacLocale() view helper
        // answers it, read only by a redirect into a site. Unwired or
        // failing, it is French, as the helper's own fallback is.
        /** @var (\Closure(): string)|null */
        private readonly ?\Closure $locale = null,
    ) {
    }

    /**
     * GET /search — HTML shell. Emits the same root + state script the
     * page block uses, so the Svelte bundle treats both surfaces
     * identically.
     *
     * Requests still carrying the pre-3.0 `facet[…]` / `sort_by` query form are
     * answered with a permanent redirect instead: they resolve to this same
     * shell, so serving them 200 leaves every permutation looking like its own
     * page to a crawler. See {@see RetiredQuery}.
     */
    public function indexAction(): ViewModel|Response
    {
        $retired = RetiredQuery::redirectFor($this->params()->fromQuery());
        if ($retired !== null) {
            return $this->redirectToSearch($retired)->setStatusCode(Response::STATUS_CODE_301);
        }

        $bootstrap = $this->contentBootstrap('standalone');

        // SSR the first page of results + facets so the Svelte client
        // paints real content on first frame. If Typesense is down, the
        // renderer returns null and the client falls back to its own
        // scoped-key fetch — same end-state, one extra flash.
        //
        // Skipped for deep links (?q=…, ?f.*=…, ?sort=…, …): the snapshot is
        // the default first page, which the client would immediately discard
        // and refetch — the Typesense round trip would be pure waste.
        if (!$this->requestCarriesSearchState()) {
            $initial = $this->initialRenderer->render($bootstrap);
            if ($initial !== null) {
                $bootstrap['initial_response'] = $initial;
            }
        }

        $view = new ViewModel(['bootstrap' => $bootstrap]);
        $view->setTemplate('iwac-search/search/index');
        return $view;
    }

    /**
     * The shared content-corpus bootstrap: the standalone /search shell and
     * the federated page's Content tab must stay identical, so both build on
     * this and only override per-surface keys. Notes on the choices:
     *
     *   - prominent_facets: curatorial, ordered coarse → fine. The year-range
     *     slider (DateRangeSlider.svelte) renders separately; it's not a
     *     categorical facet so it doesn't appear in the list.
     *   - diversify_tag / diversity_lambda (Typesense 30.2 MMR): on a text
     *     query, push down near-duplicate syndicated articles so one wire
     *     story doesn't fill the first page. Activates the iwac_diversity
     *     curation set (CurationSync) via curation_tags; applied client-side
     *     and only when a query is present (browse mode stays date-sorted).
     *     Curated page blocks deliberately omit this — raw relevance order.
     *   - index_collection_alias: always advertised so the autocomplete can
     *     federate to the entity index.
     *   - query_by / highlight_fields come from SearchDefaults via the
     *     builder, so this surface's SSR search and its client search read
     *     the same field list (they used to be two independent copies — the
     *     PHP constant for SSR, the TS fallback for the client).
     *
     * @return array<string, mixed>
     */
    private function contentBootstrap(string $blockId): array
    {
        return SurfaceBootstrap::build(
            blockId:          $blockId,
            card:             PresetCatalog::CARD_CONTENT,
            contentAlias:     IwacInstance::CONTENT_ALIAS,
            indexAlias:       IwacInstance::INDEX_ALIAS,
            prominentFacets:  SearchDefaults::CONTENT_PROMINENT_FACETS,
            defaultSort:      '_text_match:desc',
            diversifyTag:     CurationSync::TAG,
        );
    }

    /**
     * Whether the request URL carries client search state that would make the
     * default-first-page SSR snapshot useless to the client (see
     * SearchStateQuery for why the raw query string is read).
     */
    private function requestCarriesSearchState(): bool
    {
        $request = $this->getRequest();
        $raw = method_exists($request, 'getUri') ? (string) $request->getUri()->getQuery() : '';
        return SearchStateQuery::carriesState($raw);
    }

    /**
     * GET /search/everything — the federated "search everything" surface.
     *
     * Two tabs over the two collections: Content (iwac_current) and the entity
     * Index (iwac_index_current). The Svelte FederatedApp owns one shared query,
     * runs a single counts-only multi_search across both collections for the
     * tab badges (one scoped key spans every collection), and reuses the
     * per-collection App for the active tab. We SSR the first page of BOTH tabs
     * for the empty-query landing so switching tabs paints instantly; with a
     * query present the client fetches per tab (the empty-query snapshot
     * wouldn't match), so SSR is skipped.
     */
    public function everythingAction(): ViewModel
    {
        // A repeated or bracketed parameter (?q[]=x) arrives as an array:
        // no query, rather than a warning and a search for "Array".
        $query      = $this->params()->fromQuery('q', '');
        $query      = is_scalar($query) ? (string) $query : '';
        $defaultTab = $this->params()->fromQuery('tab') === 'entities' ? 'entities' : 'content';

        // Content tab — whole corpus, identical to /search (incl. MMR
        // diversification of near-duplicate syndicated articles on a text query).
        $contentTab = $this->contentBootstrap('everything-content');

        // Entity tab — the index/authority collection. Facets + sort come from
        // the shared PresetCatalog 'index' scope so the block and the federated
        // page agree (defensive fallback if the preset is ever renamed).
        $indexPreset = PresetCatalog::get('index');
        $entityTab = SurfaceBootstrap::build(
            blockId:         'everything-entities',
            card:            PresetCatalog::CARD_ENTITY,
            contentAlias:    IwacInstance::CONTENT_ALIAS,
            indexAlias:      IwacInstance::INDEX_ALIAS,
            prominentFacets: $indexPreset?->facets ?? ['entity_type_s', 'country_ss'],
            defaultSort:     $indexPreset?->defaultSort ?? 'frequency:desc',
            resultsPerPage:  20,
            preset:          $indexPreset?->key,
        );

        if ($query === '') {
            // Both tabs in ONE Typesense round trip — multi_search takes a
            // list, and rendering them separately meant two sequential HTTP
            // calls inside a single PHP dispatch. Either entry can come back
            // null independently; that tab just falls back to its own fetch.
            [$contentSsr, $entitySsr] = $this->initialRenderer->renderMany([$contentTab, $entityTab]);
            if ($contentSsr !== null) {
                $contentTab['initial_response'] = $contentSsr;
            }
            if ($entitySsr !== null) {
                $entityTab['initial_response'] = $entitySsr;
            }
        }

        $bootstrap = [
            'variant'       => 'federated',
            'initial_query' => $query,
            'default_tab'   => $defaultTab,
            'tabs'          => [
                ['id' => 'content',  'bootstrap' => $contentTab],
                ['id' => 'entities', 'bootstrap' => $entityTab],
            ],
            'endpoints'     => SurfaceBootstrap::ENDPOINT_STEMS,
        ];

        $view = new ViewModel(['bootstrap' => $bootstrap]);
        $view->setTemplate('iwac-search/search/everything');
        return $view;
    }

    /**
     * GET /discovery/token — mints a short-lived public scoped key.
     *
     * No CSRF check needed: the response is a key with constraints
     * already baked in (filter_by + exclude_fields + expires_at). A
     * malicious form submission can only get the same public-shaped key
     * any anonymous visitor would receive.
     *
     * Every caller receives the public-shaped key, whatever their Omeka
     * session: there is no admin variant, and docs/engineering-roadmap.md
     * records why there should not be one without a concrete product need.
     */
    public function tokenAction(): JsonModel
    {
        $requestId = ErrorEnvelope::requestId();
        try {
            $expiresIn = (int) ($this->config['public_search_key']['expires_at_seconds'] ?? 3600);

            $minted = $this->keyProvider->mintPublicScopedKey(
                collectionAlias:  IwacInstance::CONTENT_ALIAS,
                expiresInSeconds: $expiresIn
            );

            // No-store: scoped keys are short-lived and per-request; if a
            // proxy cached this, every visitor would share one key.
            $this->jsonHeaders($requestId);

            return new JsonModel($minted);
        } catch (Throwable $e) {
            // The full exception chain (joined with " ← caused by: "
            // separators, bypassing Laminas's ServiceNotCreatedException
            // wrapper) goes to Omeka's log ONLY. It can name internal
            // hosts/ports and the Docker secret path, so it must never
            // reach the anonymous caller's response body.
            $this->logger->error('IwacSearch token mint failed', [
                'request_id' => $requestId,
                'detail'     => ExceptionMessage::chain($e),
            ]);

            return $this->jsonError(
                Response::STATUS_CODE_503,
                'token_unavailable',
                'Typesense scoped-key minting failed. Is the typesense service up?'
                    . ' Details are in the Omeka log.',
                $requestId
            );
        }
    }

    /**
     * GET /discovery/health — for an uptime monitor: 200 while a
     * visitor's search works and the change journal can be read, 503 (with the same status
     * body, plus the error envelope) otherwise. See {@see HealthProbe} for
     * what is checked and why nothing in it is secret.
     *
     * Never cached, by the browser or by a proxy: a cached 200 would hide
     * the outage it exists to report.
     */
    public function healthAction(): JsonModel
    {
        $requestId = ErrorEnvelope::requestId();
        $method = strtoupper($this->httpRequest()->getMethod());
        if ($method !== 'GET' && $method !== 'HEAD') {
            $this->httpResponse()->getHeaders()->addHeaderLine('Allow', 'GET, HEAD');
            return $this->jsonError(Response::STATUS_CODE_405, 'method_not_allowed', 'Use GET.', $requestId);
        }

        $status = $this->health->check();
        if ($status['ok']) {
            $this->jsonHeaders($requestId);
            return new JsonModel($status);
        }

        // The probe has already logged the cause; it is not repeated here,
        // since a monitor polls on through an outage.
        [$code, $message] = match (true) {
            !$status['typesense']['reachable']  => ['search_unavailable', 'Typesense is unreachable.'],
            !$status['typesense']['searchable'] => ['search_unavailable', 'Typesense answers, but the public search fails.'],
            default                             => ['journal_unavailable', 'The change journal could not be read.'],
        };
        return $this->jsonError(Response::STATUS_CODE_503, $code, $message, $requestId, $status);
    }

    /**
     * GET /browse[/:slug] (+ /parcourir + the site-scoped variants).
     *
     * The curated browse-config system was retired. These routes now exist
     * only to keep old bookmarks / external links working, redirecting each
     * legacy slug to its successor surface:
     *
     *   benin … togo  → /search?f.country_ss=<country>
     *   references    → /search?f.type_s=reference
     *   index         → /search/everything?tab=entities
     *   all / unknown → /search
     *
     * Site context (and therefore the UI locale) is preserved by redirecting
     * to the site-scoped route when the request carried a site-slug.
     */
    public function browseAction(): Response
    {
        $slug   = (string) ($this->params()->fromRoute('slug') ?? '');
        $preset = $slug !== '' ? PresetCatalog::findByLegacySlug($slug) : null;

        $siteSlug = $this->params()->fromRoute('site-slug');
        $params   = $siteSlug !== null ? ['site-slug' => $siteSlug] : [];

        // The entity index maps to the federated page's Entities tab.
        if ($preset !== null && $preset->isEntity()) {
            $route = $siteSlug !== null ? $this->siteRoute('iwac-search-everything') : 'iwac-search-everything';
            return $this->redirect()->toRoute($route, $params, ['query' => ['tab' => 'entities']]);
        }

        // Country / references presets re-apply their old scope as a facet on
        // /search (the client hydrates ?f.<field>= via urlState.ts) using the
        // redirectQuery the catalog declares next to each lockedFilters —
        // no reverse-parsing of the filter string. 'all' and unknown slugs
        // land on the bare /search shell.
        $query = $preset?->redirectQuery ?? [];

        return $this->redirectToSearch($query);
    }

    /**
     * Redirect to /search on the current language site (/recherche on the
     * French one), keeping $query. The site-slug is null on the site-less
     * root route, which has its own name.
     *
     * @param array<string,mixed> $query
     */
    private function redirectToSearch(array $query): Response
    {
        $siteSlug = $this->params()->fromRoute('site-slug');
        $route   = $siteSlug !== null ? $this->siteRoute('iwac-search') : 'iwac-search';
        $params  = $siteSlug !== null ? ['site-slug' => $siteSlug] : [];
        $options = $query === [] ? [] : ['query' => $query];
        return $this->redirect()->toRoute($route, $params, $options);
    }

    /**
     * The current site's route to $name in its own language — the choice
     * iwacSearchUrl() makes for the header form ({@see PublicRoutes::siteRoute()}).
     */
    private function siteRoute(string $name): string
    {
        try {
            $locale = $this->locale !== null ? ($this->locale)() : 'fr';
        } catch (Throwable) {
            $locale = 'fr';
        }
        return PublicRoutes::siteRoute($name, $locale);
    }

    /**
     * Answer with the error envelope. The message is written for an operator
     * reading a browser console, and is the same for every caller: nothing
     * request-specific goes in it except the id.
     *
     * @param array<string, mixed> $extra
     */
    private function jsonError(int $status, string $code, string $message, string $requestId, array $extra = []): JsonModel
    {
        $this->httpResponse()->setStatusCode($status);
        $this->jsonHeaders($requestId);
        return new JsonModel(ErrorEnvelope::body($code, $message, $requestId, $extra));
    }

    /**
     * Never cacheable, never indexed ({@see ErrorEnvelope::HEADERS}), and
     * traceable to the log lines of this request.
     */
    private function jsonHeaders(string $requestId): void
    {
        $headers = $this->httpResponse()->getHeaders();
        foreach (ErrorEnvelope::HEADERS as $name => $value) {
            $headers->addHeaderLine($name, $value);
        }
        $headers->addHeaderLine('X-Request-ID', $requestId);
    }
}
