<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Indexer;

use IwacSearch\Indexer\CountryResolver;
use IwacSearch\IwacInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/**
 * `country_ss` is not a stored Omeka property — it is derived, and it is the
 * facet the entire per-country browse experience hangs off. A value that
 * doesn't match the facet spelling EXACTLY silently drops the item out of
 * that country's scope, because Typesense filter_by is accent- and
 * case-sensitive.
 */
#[CoversClass(CountryResolver::class)]
final class CountryResolverTest extends TestCase
{
    private const MAP = __DIR__ . '/../../../data/newspaper-countries.json';

    private function resolver(): CountryResolver
    {
        return new CountryResolver(self::MAP);
    }

    public function testAKnownNewspaperResolvesToItsAccentedCountry(): void
    {
        self::assertSame(['Bénin'], $this->resolver()->forNewspapers(['La Nation']));
    }

    public function testTheLookupIsCaseAndWhitespaceInsensitive(): void
    {
        // Catalogue entries are hand-typed; the lookup normalises so a stray
        // capital or trailing space doesn't lose the country.
        self::assertSame(['Bénin'], $this->resolver()->forNewspapers(['  LA NATION ']));
    }

    public function testUnknownNewspapersYieldNothingRatherThanAGuess(): void
    {
        self::assertSame([], $this->resolver()->forNewspapers(['Some Unknown Paper']));
        self::assertSame([], $this->resolver()->forNewspapers([]));
    }

    public function testSeveralNewspapersDedupeToTheirDistinctCountries(): void
    {
        $out = $this->resolver()->forNewspapers(['La Nation', 'La Nation', 'Unknown']);

        self::assertSame(['Bénin'], $out);
    }

    public function testItemSetMembershipResolvesForSubsetsWithNoNewspaper(): void
    {
        // References / documents / photographs carry no publisher, so the
        // per-country set family is their only signal.
        self::assertSame(['Bénin'], $this->resolver()->forItemSets([2193]));
        self::assertSame(['Burkina Faso'], $this->resolver()->forItemSets([23453]));
        self::assertSame(['Togo'], $this->resolver()->forItemSets([2227]));
    }

    public function testTheYoutubeSetsResolveToTheirCountry(): void
    {
        // The per-country YouTube sets audiovisual reads before the place
        // heading (#140).
        self::assertSame(['Bénin'], $this->resolver()->forItemSets([2194]));
        self::assertSame(['Burkina Faso'], $this->resolver()->forItemSets([108260]));
        self::assertSame(['Togo'], $this->resolver()->forItemSets([110812]));
    }

    public function testPlaceHeadingsResolveForSubsetsWithNeitherSignal(): void
    {
        // Audiovisual carries a producer rather than a newspaper and sits in
        // topical sets, so the place authority is its only country signal.
        self::assertSame(['Nigeria'], $this->resolver()->forPlaces(['Nigéria']));
        self::assertSame(['Togo'], $this->resolver()->forPlaces(['Togo']));
    }

    public function testTheAccentedPlaceHeadingResolvesToTheUnaccentedFacetValue(): void
    {
        // The place authority is "Nigéria"; the country_ss facet — and the
        // preset locked filter — is "Nigeria". Emitting the accented form
        // would index the recordings under a country nothing filters on.
        self::assertSame(['Nigeria'], $this->resolver()->forPlaces(['Nigéria']));
        self::assertNotSame(['Nigéria'], $this->resolver()->forPlaces(['Nigéria']));
    }

    public function testCityHeadingsNameNoCountry(): void
    {
        // "Zaria" accompanies "Nigéria" on 43 recordings; only the country
        // heading may set the facet, so a city-only item stays uncountried
        // rather than being guessed at.
        self::assertSame([], $this->resolver()->forPlaces(['Zaria', 'Yola']));
        self::assertSame([], $this->resolver()->forPlaces([]));
    }

    public function testPlacesOutsideTheCollectionYieldNothing(): void
    {
        self::assertSame([], $this->resolver()->forPlaces(['Mali', 'France']));
    }

    public function testSeveralPlaceHeadingsDedupeToTheirDistinctCountries(): void
    {
        self::assertSame(
            ['Nigeria'],
            $this->resolver()->forPlaces(['Zaria', 'Nigéria', 'Nigeria'])
        );
    }

    public function testThePlaceLookupIsCaseAndWhitespaceInsensitive(): void
    {
        self::assertSame(['Nigeria'], $this->resolver()->forPlaces([' NIGÉRIA ']));
    }

    public function testEveryPlaceNameResolvesToACountryThePresetsAlsoKnow(): void
    {
        // Same contract as the item-set table: a country_ss value no country
        // scope filters on makes the item unreachable by browsing.
        $presetCountries = array_map(
            static fn(\IwacSearch\Search\Preset $p): string => $p->label,
            array_filter(
                \IwacSearch\Search\PresetCatalog::all(),
                static fn(\IwacSearch\Search\Preset $p): bool => isset($p->redirectQuery['f.country_ss'])
            )
        );

        foreach (array_unique(IwacInstance::COUNTRY_PLACE_NAMES) as $country) {
            self::assertContains(
                $country,
                $presetCountries,
                "place-name country '{$country}' has no matching country preset"
            );
        }
    }

    public function testUnrelatedItemSetsResolveToNothing(): void
    {
        self::assertSame([], $this->resolver()->forItemSets([999999]));
        self::assertSame([], $this->resolver()->forItemSets([]));
    }

    public function testItemSetsDedupeAcrossTheThreeSetFamilies(): void
    {
        // The Références / Documents divers / Photographies families each
        // have a Bénin set; an item in two of them is still one country.
        self::assertSame(['Bénin'], $this->resolver()->forItemSets([2193, 23452, 2192]));
    }

    public function testEveryCountryItemSetNamesACountryThePresetsAlsoKnow(): void
    {
        // If these two lists disagree, an item gets a country_ss value no
        // country scope filters on — it becomes unreachable by browsing.
        $presetCountries = array_map(
            static fn(\IwacSearch\Search\Preset $p): string => $p->label,
            array_filter(
                \IwacSearch\Search\PresetCatalog::all(),
                static fn(\IwacSearch\Search\Preset $p): bool => $p->redirectQuery !== []
                    && isset($p->redirectQuery['f.country_ss'])
            )
        );

        foreach (array_unique(IwacInstance::COUNTRY_ITEM_SETS) as $country) {
            self::assertContains(
                $country,
                $presetCountries,
                "item-set country '{$country}' has no matching country preset"
            );
        }
    }

    public function testAMissingMapFileFailsLoudlyAtConstruction(): void
    {
        // Better a failed reindex than a corpus silently indexed with no
        // country facet at all.
        $this->expectException(RuntimeException::class);
        new CountryResolver('/nonexistent/newspaper-countries.json');
    }

    public function testAMalformedMapFileFailsLoudly(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'iwac') ?: '';
        file_put_contents($path, 'not json');

        try {
            $this->expectException(RuntimeException::class);
            new CountryResolver($path);
        } finally {
            @unlink($path);
        }
    }

    public function testTheTitlesTheNovember2026AuditFoundUnmappedResolve(): void
    {
        // 1,792 articles from the first five had no country at all.
        $resolver = $this->resolver();
        foreach (['Aujourd\'hui au Faso', 'ActuBurkina', 'Actualite.bf', 'Burkimbia', 'Toute Info', 'L\'Express du Faso'] as $title) {
            self::assertSame(['Burkina Faso'], $resolver->forNewspapers([$title]), $title);
        }
        self::assertSame(['Bénin'], $resolver->forNewspapers(['Crystal News']));
    }

    public function testEveryKeyOfTheNewspaperTableStillResolvesToItsOwnCountry(): void
    {
        // Folding diacritics into the lookup key must not merge two titles
        // of different countries, nor lose any title the table lists.
        $map = json_decode((string) file_get_contents(self::MAP), true);
        self::assertIsArray($map);
        $resolver = $this->resolver();
        $checked = 0;
        foreach ($map as $newspaper => $country) {
            if (!is_string($newspaper) || str_starts_with($newspaper, '_') || !is_string($country)) {
                continue;
            }
            self::assertSame([$country], $resolver->forNewspapers([$newspaper]), $newspaper);
            ++$checked;
        }
        self::assertGreaterThan(100, $checked);
    }

    public function testATitleTypedWithoutItsAccentsStillResolves(): void
    {
        $resolver = $this->resolver();
        self::assertSame(["Côte d'Ivoire"], $resolver->forNewspapers(['Le Nouveau Reveil']));
        self::assertSame(["Côte d'Ivoire"], $resolver->forNewspapers(['FRATERNITE MATIN']));
        self::assertSame(['Bénin'], $resolver->forNewspapers(['24 heures au benin']));
        // The returned value is the facet spelling, never the folded key.
        self::assertSame(['Nigeria'], $resolver->forPlaces(['NIGERIA']));
        self::assertSame(['Bénin'], $resolver->forPlaces(['benin']));
        self::assertSame(["Côte d'Ivoire"], $resolver->forPlaces(["cote d\u{2019}ivoire"]));
    }

    public function testACurlyApostropheMatchesTheStraightOne(): void
    {
        self::assertSame(['Burkina Faso'], $this->resolver()->forNewspapers(["Aujourd\u{2019}hui au Faso"]));
    }

    public function testPressPublishersWithNoCountryAreReportedOnceThenForgotten(): void
    {
        $resolver = $this->resolver();
        self::assertSame([], $resolver->forPress(['Nouveau Journal']));
        self::assertSame([], $resolver->forPress(['Nouveau Journal']));
        self::assertSame([], $resolver->forPress(['Autre Titre']));
        self::assertSame(['Bénin'], $resolver->forPress(['La Nation']));
        // The plain lookup records nothing: audiovisual and documents have
        // other country signals, so an unknown producer there is no gap.
        self::assertSame([], $resolver->forNewspapers(['Radio Inconnue']));

        self::assertSame(['Nouveau Journal' => 2, 'Autre Titre' => 1], $resolver->unmappedPress());

        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
            public array $records = [];

            /** @param array<array-key, mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
        $resolver->reportUnmapped($logger);
        $resolver->reportUnmapped($logger);

        self::assertCount(1, $logger->records, 'reported once, then forgotten');
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertStringContainsString('newspaper-countries.json', $logger->records[0]['message']);
        self::assertSame(['Nouveau Journal' => 2, 'Autre Titre' => 1], $logger->records[0]['context']['publishers']);
        self::assertSame(3, $logger->records[0]['context']['records']);
        self::assertSame([], $resolver->unmappedPress());
    }

    public function testDocumentationKeysInTheMapAreIgnored(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'iwac') ?: '';
        file_put_contents($path, json_encode([
            '_comment' => 'Not a newspaper',
            'La Nation' => 'Bénin',
            'Bad Entry' => ['not', 'a', 'string'],
        ]));

        try {
            $resolver = new CountryResolver($path);
            self::assertSame(['Bénin'], $resolver->forNewspapers(['La Nation']));
            self::assertSame([], $resolver->forNewspapers(['_comment', 'Bad Entry']));
        } finally {
            @unlink($path);
        }
    }
}
