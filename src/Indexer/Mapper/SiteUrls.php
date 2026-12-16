<?php

declare(strict_types=1);

namespace IwacSearch\Indexer\Mapper;

use IwacSearch\IwacInstance;

/**
 * Public IWAC site URL construction, shared by the content mappers
 * (AbstractMapper) and the entity mapper (IndexEntityMapper).
 *
 * The base + slug themselves come from {@see IwacInstance} with everything
 * else this module assumes about the install.
 *
 * The stored `omeka_url` is deliberately numeric and stable — the French
 * site's `/s/<slug>/item/<o:id>` — and the client no longer relies on its
 * shape: it builds every record link from the site base the page passes it
 * (View\Helper\IwacSiteLinks → src/svelte/lib/siteUrl.ts), and reads this
 * URL only as a last resort, when a page carries no site base. When IWAC-SEO
 * changes the public URLs (identifier paths, no `/s/`), this form keeps
 * working through its single 301, so a URL change needs no reindex.
 */
final class SiteUrls
{
    /** Canonical public item page for an Omeka o:id. */
    public static function itemUrl(int $omekaId): string
    {
        return sprintf('%s/s/%s/item/%d', IwacInstance::SITE_BASE, IwacInstance::SITE_SLUG_FR, $omekaId);
    }

    /** IIIF Presentation 3 manifest URL for an Omeka o:id. */
    public static function iiifManifestUrl(int $omekaId): string
    {
        return sprintf('%s/iiif/3/%d/manifest', IwacInstance::SITE_BASE, $omekaId);
    }

    private function __construct()
    {
    }
}
