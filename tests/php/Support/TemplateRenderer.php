<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Support;

use Laminas\View\Renderer\PhpRenderer;

/**
 * Renders one of the module's .phtml partials outside Omeka.
 *
 * Laminas's PhpRenderer extracts a partial's variables and includes the file
 * with `$this` bound to the renderer; this does the same, and answers the
 * helpers the partials call (and the `site` route). Escaping is htmlspecialchars, which
 * is not Laminas's escaper (that one hex-encodes far more), so tests assert
 * on structure and on values that survive both, never on escaped bytes.
 *
 * `translate()` wraps its argument in `⟦…⟧` when $markTranslations is on, so
 * a test can tell a translated source string from data printed verbatim.
 */
final class TemplateRenderer extends PhpRenderer
{
    /**
     * @param string $sitePrefix What `url('site', …)` prints before the slug:
     *   core's '/s/', or '/' as IWAC-SEO's bare slugs do.
     */
    public function __construct(
        private readonly bool $markTranslations = false,
        private readonly string $sitePrefix = '/s/',
    ) {
    }

    /**
     * The router, for the one route the public partials assemble: Omeka's
     * `site`, below an '/omeka' base path.
     *
     * @param array<string, mixed> $params
     */
    public function url(string $name, array $params = []): string
    {
        if ($name !== 'site' || !is_string($params['site-slug'] ?? null)) {
            throw new \LogicException('TemplateRenderer cannot assemble route ' . $name);
        }
        return '/omeka' . $this->sitePrefix . $params['site-slug'];
    }

    public function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function escapeHtmlAttr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function translate(string $message): string
    {
        return $this->markTranslations ? '⟦' . $message . '⟧' : $message;
    }

    /** No current site: the partials then leave out what only a site has. */
    public function currentSite(): null
    {
        return null;
    }

    /**
     * A nested partial, by name only: each is rendered by its own test.
     *
     * @param array<string, mixed> $variables
     */
    public function partial(string $name, array $variables = []): string
    {
        return '<!-- partial ' . $name . ' -->';
    }

    /** @param array<string, mixed> $variables */
    public function renderTemplate(string $template, array $variables): string
    {
        $file = dirname(__DIR__, 3) . '/view/' . $template . '.phtml';
        return (function () use ($file, $variables): string {
            extract($variables);
            ob_start();
            include $file;
            return (string) ob_get_clean();
        })();
    }
}
