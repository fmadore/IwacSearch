<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Site;

use IwacSearch\Search\PresetCatalog;
use IwacSearch\Site\BlockLayout\BlockHydration;
use IwacSearch\Site\BlockLayout\IntroHtml;
use IwacSearch\Site\BlockLayout\IwacSearchBlock;
use IwacSearch\Tests\Support\TemplateRenderer;
use Omeka\Entity\SitePageBlock;
use Omeka\Stdlib\ErrorStore;
use Omeka\Stdlib\HtmlPurifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * Saving a page block. The intro is printed raw on the public page and the
 * locked filter runs with the admin key, so what is tested first is that
 * neither can be stored as an editor typed it.
 */
#[CoversClass(BlockHydration::class)]
#[CoversClass(IwacSearchBlock::class)]
final class BlockHydrationTest extends TestCase
{
    private static function purify(string $html): string
    {
        return '[purified]' . strip_tags($html);
    }

    public function testTheIntroIsPurifiedAndFlagged(): void
    {
        $data = BlockHydration::sanitise(['intro_html' => '<script>alert(1)</script>Hello'], self::purify(...))['data'];

        self::assertSame('[purified]alert(1)Hello', $data['intro_html']);
        self::assertTrue($data[IntroHtml::PURIFIED_FLAG]);
    }

    /** The flag is never taken from the request: it would skip the purifier. */
    public function testAPostedFlagDoesNotSkipThePurifier(): void
    {
        $data = BlockHydration::sanitise(
            ['intro_html' => '<img src=x onerror=alert(1)>', IntroHtml::PURIFIED_FLAG => true],
            self::purify(...)
        )['data'];

        self::assertStringNotContainsString('onerror', $data['intro_html']);
    }

    public function testAnEmptyOrMalformedIntroStaysEmpty(): void
    {
        foreach ([[], ['intro_html' => ''], ['intro_html' => ['<b>']], null, 'nonsense'] as $posted) {
            $data = BlockHydration::sanitise($posted, self::purify(...))['data'];
            self::assertSame('', $data['intro_html']);
            self::assertTrue($data[IntroHtml::PURIFIED_FLAG]);
        }
    }

    public function testAFilterThatEscapesThePublicGuardIsAnErrorInEveryScope(): void
    {
        foreach ([PresetCatalog::CUSTOM, PresetCatalog::DEFAULT_KEY] as $preset) {
            $result = BlockHydration::sanitise(
                ['preset' => $preset, 'locked_filters' => 'type_s:=article) || (type_s:=document'],
                self::purify(...)
            );
            self::assertArrayHasKey(BlockHydration::LOCKED_FILTERS_FIELD, $result['errors']);
        }
    }

    public function testASafeFilterIsTrimmedAndKept(): void
    {
        $result = BlockHydration::sanitise(['locked_filters' => '  date:>=1 '], self::purify(...));

        self::assertSame([], $result['errors']);
        self::assertSame('date:>=1', $result['data']['locked_filters']);
    }

    public function testEveryOtherFieldIsNormalised(): void
    {
        $data = BlockHydration::sanitise(['mode' => 'sideways', 'title' => '  '], self::purify(...))['data'];

        self::assertSame('full', $data['mode']);
        self::assertSame('', $data['title']);
    }

    /** The block hands Omeka the purified data and the error; the rules alone save nothing. */
    public function testTheBlockStoresWhatWasSanitisedAndReportsTheError(): void
    {
        $layout = (new ReflectionClass(IwacSearchBlock::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($layout, 'htmlPurifier'))->setValue($layout, new class extends HtmlPurifier {
            public function __construct()
            {
            }

            /**
             * @param  string $html
             * @return string
             */
            public function purify($html)
            {
                return '[purified]' . strip_tags($html);
            }
        });
        $block = new SitePageBlock();
        $block->setData(['intro_html' => '<script>x</script>', 'locked_filters' => 'a:=1)']);
        $errors = new ErrorStore();

        $layout->onHydrate($block, $errors);

        self::assertSame('[purified]x', $block->getData()['intro_html']);
        self::assertSame([BlockHydration::LOCKED_FILTERS_FIELD], array_keys($errors->getErrors()));
    }

    // ---- the public template ----

    /** @param array<string, mixed> $variables */
    private static function template(array $variables): string
    {
        $block = new class {
            public function id(): int
            {
                return 12;
            }
        };
        return (new TemplateRenderer())->renderTemplate(IwacSearchBlock::TEMPLATE, $variables + [
            'block' => $block, 'data' => [], 'bootstrap' => ['mode' => 'full'], 'title' => '', 'intro_html' => '',
        ]);
    }

    public function testTheSectionIsStyledByTheModeItRenders(): void
    {
        $html = self::template(['data' => ['mode' => 'retired-mode'], 'bootstrap' => ['mode' => 'full']]);

        self::assertStringContainsString('iwac-search-block--full', $html);
        self::assertStringNotContainsString('retired-mode', $html);
    }

    public function testWithoutATitleTheRegionIsNamedByTheFallback(): void
    {
        $html = self::template([]);
        self::assertStringNotContainsString('<h2', $html);
        self::assertStringContainsString('aria-label="Search and filter the collection"', $html);

        $html = self::template(['title' => 'Latest']);
        self::assertStringContainsString('aria-labelledby="iwac-search-heading-12"', $html);
        self::assertStringContainsString('<h2 id="iwac-search-heading-12"', $html);
    }
}
