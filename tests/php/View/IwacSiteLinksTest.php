<?php

declare(strict_types=1);

namespace IwacSearch\Tests\View;

use IwacSearch\Tests\Support\TemplateRenderer;
use IwacSearch\View\Helper\IwacSiteLinks;
use Laminas\View\Renderer\PhpRenderer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The `site` key every surface bootstrap and the header island carry. Every
 * path in it comes from the router, so it follows whoever owns Omeka's
 * `site` route: core (`/s/<slug>`) or IWAC-SEO with bare slugs
 * (fmadore/IWAC-SEO#8). The fake router below prints either form.
 */
#[CoversClass(IwacSiteLinks::class)]
final class IwacSiteLinksTest extends TestCase
{
    /**
     * A renderer whose router prints the `site` route under $prefix ('/s/' or
     * '/'), as core or IWAC-SEO would, below a '/omeka' base path.
     */
    private static function view(?string $slug, string $prefix = '/s/', string $locale = 'fr', bool $routerFails = false): PhpRenderer
    {
        return new class ($slug, $prefix, $locale, $routerFails) extends PhpRenderer {
            public function __construct(
                private readonly ?string $slug,
                private readonly string $prefix,
                private readonly string $locale,
                private readonly bool $routerFails,
            ) {
            }

            public function currentSite(): ?object
            {
                if ($this->slug === null) {
                    return null;
                }
                return new class ($this->slug) {
                    public function __construct(private readonly string $slug)
                    {
                    }

                    public function slug(): string
                    {
                        return $this->slug;
                    }
                };
            }

            public function iwacLocale(): string
            {
                return $this->locale;
            }

            /** @param array<string, mixed> $params */
            public function url(string $name, array $params = []): string
            {
                if ($this->routerFails) {
                    throw new RuntimeException('route not registered');
                }
                $site = isset($params['site-slug']) ? '/omeka' . $this->prefix . $params['site-slug'] : '/omeka';
                return match ($name) {
                    'site'               => $site,
                    'site/iwac-search'   => $site . '/search',
                    'site/iwac-recherche' => $site . '/recherche',
                    'iwac-search'        => '/omeka/search',
                    default              => throw new RuntimeException('unexpected route ' . $name),
                };
            }
        };
    }

    /** @return array<string, mixed>|null */
    private static function links(PhpRenderer $view, bool $identifierUrls = false): ?array
    {
        $helper = new IwacSiteLinks($identifierUrls);
        $helper->setView($view);
        return $helper();
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function prefixes(): iterable
    {
        yield 'core /s/ prefix' => ['/s/', '/omeka/s/'];
        yield 'IWAC-SEO bare slug' => ['/', '/omeka/'];
    }

    #[DataProvider('prefixes')]
    public function testTheEnglishSiteNamesItsOwnBaseAndSearchPage(string $prefix, string $printed): void
    {
        self::assertSame([
            'slug'            => 'westafrica',
            'base'            => $printed . 'westafrica',
            'search'          => $printed . 'westafrica/search',
            'identifier_urls' => true,
        ], self::links(self::view('westafrica', $prefix, 'en'), true));
    }

    #[DataProvider('prefixes')]
    public function testTheFrenchSiteLandsOnItsFrenchSearchPath(string $prefix, string $printed): void
    {
        self::assertSame([
            'slug'            => 'afrique_ouest',
            'base'            => $printed . 'afrique_ouest',
            'search'          => $printed . 'afrique_ouest/recherche',
            'identifier_urls' => false,
        ], self::links(self::view('afrique_ouest', $prefix, 'fr')));
    }

    #[DataProvider('prefixes')]
    public function testOffSiteTheFrenchBaseAndTheGlobalSearch(string $prefix, string $printed): void
    {
        foreach ([null, 'some_other_site'] as $slug) {
            self::assertSame([
                'slug'            => null,
                'base'            => $printed . 'afrique_ouest',
                'search'          => '/omeka/search',
                'identifier_urls' => false,
            ], self::links(self::view($slug, $prefix)), (string) $slug);
        }
    }

    public function testARouterFailureLeavesTheClientOnTheStoredUrls(): void
    {
        self::assertNull(self::links(self::view('westafrica', '/s/', 'en', true)));
    }

    public function testIdentifierUrlsAreOnOnlyWhenIwacSeoSaysTrue(): void
    {
        self::assertTrue(IwacSiteLinks::identifierUrlsFrom(['iwac_seo' => ['urls' => ['identifier_urls' => true]]]));
        self::assertFalse(IwacSiteLinks::identifierUrlsFrom(['iwac_seo' => ['urls' => ['identifier_urls' => false]]]));
        // IWAC-SEO inactive: its config is not merged at all.
        self::assertFalse(IwacSiteLinks::identifierUrlsFrom([]));
        self::assertFalse(IwacSiteLinks::identifierUrlsFrom(['iwac_seo' => ['urls' => ['bare_slugs' => ['westafrica']]]]));
        self::assertFalse(IwacSiteLinks::identifierUrlsFrom(['iwac_seo' => ['urls' => ['identifier_urls' => 1]]]));
        self::assertFalse(IwacSiteLinks::identifierUrlsFrom(['iwac_seo' => 'x']));
    }

    #[DataProvider('prefixes')]
    public function testTheNoscriptLinksComeFromTheRouter(string $prefix, string $printed): void
    {
        $view = new TemplateRenderer(false, $prefix);

        $html = $view->renderTemplate('common/iwac-search-noscript', ['isEn' => true]);

        self::assertStringContainsString('href="' . $printed . 'afrique_ouest"', $html);
        self::assertStringContainsString('href="' . $printed . 'westafrica"', $html);
    }

    public function testEveryMountStampsTheSiteLinks(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['view/common/iwac-search-mount.phtml', 'view/common/iwac-federated-mount.phtml'] as $file) {
            self::assertStringContainsString('$this->iwacSiteLinks()', (string) file_get_contents($root . '/' . $file), $file);
        }
        self::assertStringContainsString("'site' => \$view->iwacSiteLinks()", (string) file_get_contents($root . '/Module.php'));
    }
}
