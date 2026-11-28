<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Controller;

use Laminas\View\Renderer\PhpRenderer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The <title> segment the /search and /search/everything shells contribute.
 *
 * The theme's layout appends the site title and the installation title to
 * whatever the page sets, so the shell sets its own name and nothing else:
 * a hard-coded "· Islam West Africa Collection" put the English collection
 * name in the middle of the French site's title, and twice in the English
 * one's.
 */
#[CoversNothing]
final class SearchShellTitleTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function shells(): iterable
    {
        yield 'search, French'     => ['index', 'fr', 'Recherche'];
        yield 'search, English'    => ['index', 'en', 'Search'];
        yield 'everything, French' => ['everything', 'fr', 'Tout rechercher'];
        yield 'everything, English' => ['everything', 'en', 'Search everything'];
    }

    #[DataProvider('shells')]
    public function testTheShellNamesOnlyItself(string $template, string $locale, string $title): void
    {
        $view = new class ($locale) extends PhpRenderer {
            /** @var list<string> */
            public array $titles = [];

            public function __construct(private readonly string $locale)
            {
            }

            public function iwacLocale(): string
            {
                return $this->locale;
            }

            public function headTitle(string $title): void
            {
                $this->titles[] = $title;
            }

            public function escapeHtml(string $value): string
            {
                return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            public function escapeHtmlAttr(string $value): string
            {
                return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            public function basePath(string $file): string
            {
                return $file;
            }

            /** @param array<string, mixed> $values */
            public function partial(string $name, array $values): string
            {
                return '';
            }

            public function renderShell(string $file): string
            {
                $bootstrap = [];
                ob_start();
                include $file;
                return (string) ob_get_clean();
            }
        };

        $view->renderShell(dirname(__DIR__, 3) . '/view/iwac-search/search/' . $template . '.phtml');

        self::assertSame([$title], $view->titles);
    }
}
