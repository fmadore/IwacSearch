<?php

declare(strict_types=1);

namespace IwacSearch\View\Helper;

use IwacSearch\IwacInstance;
use IwacSearch\Site\PublicRoutes;
use Laminas\View\Helper\AbstractHelper;
use Laminas\View\Renderer\PhpRenderer;
use Throwable;

/**
 * Where record links point, as the client needs to build them: the `site`
 * key of every surface bootstrap and of the header data island.
 *
 *     {
 *       "slug": "westafrica" | null,   the IWAC site this page is on
 *       "base": "/westafrica",          that site's root, from the router
 *       "search": "/westafrica/search", its content search page, from the router
 *       "identifier_urls": true         `<base>/item/iwac-…` resolves
 *     }
 *
 * Every path comes from Omeka's router, never from string concatenation, so
 * it follows whatever owns the `site` route. IWAC-SEO (issue
 * fmadore/IWAC-SEO#8) may replace it to drop the `/s/` prefix for the IWAC
 * sites and to answer identifier URLs; when it is absent or switched off,
 * the router prints core's `/s/<slug>` and identifier links are off. The
 * client (src/svelte/lib/siteUrl.ts) builds `<base>/item/<identifier|id>`
 * from this alone, and falls back to a document's stored `omeka_url` only
 * when a page carries no `site` key (a page cached before it existed, or a
 * router failure here).
 *
 * Off an IWAC site (the global /search route, or a third site) the slug is
 * null and the base is the canonical French site's: the link the index has
 * always written, and a working one everywhere.
 */
final class IwacSiteLinks extends AbstractHelper
{
    /** The merged-config switch IWAC-SEO reads for identifier URLs. */
    public const CONFIG_PATH = ['iwac_seo', 'urls', 'identifier_urls'];

    public function __construct(private readonly bool $identifierUrls = false)
    {
    }

    /**
     * Whether identifier URLs are on, from the merged Omeka config. Strictly
     * `true` only: the key is absent when IWAC-SEO is not active, and any
     * other value is not the boolean IWAC-SEO documents.
     *
     * @param array<mixed> $config
     */
    public static function identifierUrlsFrom(array $config): bool
    {
        $value = $config;
        foreach (self::CONFIG_PATH as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return false;
            }
            $value = $value[$key];
        }
        return $value === true;
    }

    /**
     * @return array{slug: ?string, base: string, search: string, identifier_urls: bool}|null
     *   null when the router cannot assemble the paths; the client then
     *   falls back to the stored URLs.
     */
    public function __invoke(): ?array
    {
        $view = $this->getView();
        if (!$view instanceof PhpRenderer) {
            return null;
        }

        $slug = null;
        try {
            $site = $view->currentSite();
            $current = $site !== null ? (string) $site->slug() : '';
            if (in_array($current, [IwacInstance::SITE_SLUG_FR, IwacInstance::SITE_SLUG_EN], true)) {
                $slug = $current;
            }
        } catch (Throwable) {
            $slug = null;
        }

        try {
            $base = rtrim((string) $view->url('site', ['site-slug' => $slug ?? IwacInstance::SITE_SLUG_FR]), '/');
            if ($slug === null) {
                $search = (string) $view->url('iwac-search');
            } else {
                $locale = (string) $view->iwacLocale();
                $search = (string) $view->url(PublicRoutes::siteRoute('iwac-search', $locale), ['site-slug' => $slug]);
            }
        } catch (Throwable) {
            return null;
        }
        if ($base === '' || $search === '') {
            return null;
        }

        return [
            'slug'            => $slug,
            'base'            => $base,
            'search'          => $search,
            'identifier_urls' => $this->identifierUrls,
        ];
    }
}
