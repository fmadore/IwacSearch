<?php

declare(strict_types=1);

namespace IwacSearch\Tests\Indexer;

use IwacSearch\Indexer\OmekaSourceReader;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Which title names a resource that has several (#140). The indexed title of
 * an authority is both its entity card and the facet value every item linking
 * to it carries, and the French label tables match on it, so a bilingual
 * authority must not change name because a cataloguer re-saved its French
 * title. The rows come from the reader's own SQL, run on SQLite: the
 * candidate set (public titles only, in value-id order) is half the rule.
 */
#[CoversClass(OmekaSourceReader::class)]
#[RequiresPhpExtension('pdo_sqlite')]
final class PreferredTitleTest extends TestCase
{
    private const TITLE = 1;
    private const DESCRIPTION = 4;

    /**
     * @param  list<array{0:int, 1:int, 2:int, 3:string, 4:?string, 5?:int}> $values
     *   [value id, resource id, property id, value, lang, is_public = 1]
     * @param  list<int> $ids
     * @return array<int, string>
     */
    private static function titles(array $values, array $ids): array
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(
            'CREATE TABLE `value` (id INTEGER PRIMARY KEY, resource_id INTEGER, property_id INTEGER,'
            . ' value TEXT, lang TEXT, is_public INTEGER)'
        );
        $insert = $pdo->prepare('INSERT INTO `value` VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($values as $v) {
            $insert->execute([$v[0], $v[1], $v[2], $v[3], $v[4], $v[5] ?? 1]);
        }

        // DBAL expands the array parameter; PDO cannot, so inline the ints.
        $sql = str_replace('(:ids)', '(' . implode(',', array_map('intval', $ids)) . ')', OmekaSourceReader::TITLE_SQL);
        $statement = $pdo->prepare($sql);
        $statement->execute(['title_id' => self::TITLE]);

        return OmekaSourceReader::preferredTitles($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testAMonolingualRecordKeepsItsLowestIdTitle(): void
    {
        self::assertSame(
            [10 => 'Bamako', 11 => 'Ouagadougou', 12 => 'Kano'],
            self::titles([
                [5, 10, self::TITLE, 'Bamako', null],
                [9, 10, self::TITLE, 'Bamako (ville)', null],
                [3, 11, self::TITLE, 'Ouagadougou', 'fr'],
                [4, 11, self::TITLE, 'Ouaga', 'fr'],
                [7, 12, self::TITLE, 'Kano', 'en'],
                [8, 12, self::TITLE, 'Kano City', 'en'],
            ], [10, 11, 12])
        );
    }

    public function testFrenchWinsOverALowerIdEnglishTitle(): void
    {
        // The French title was re-saved, so it now has the higher id.
        self::assertSame(
            [20 => 'Union islamique'],
            self::titles([
                [1, 20, self::TITLE, 'Islamic Union', 'en'],
                [2, 20, self::TITLE, 'Union islamique', 'fr'],
            ], [20])
        );
    }

    public function testARegionalFrenchTagCountsAsFrench(): void
    {
        self::assertSame(
            [21 => 'Côte d\'Ivoire'],
            self::titles([
                [1, 21, self::TITLE, 'Ivory Coast', 'en'],
                [2, 21, self::TITLE, 'Côte d\'Ivoire', 'fr-FR'],
            ], [21])
        );
    }

    public function testUntaggedWinsOverAnotherLanguageButNotOverFrench(): void
    {
        self::assertSame(
            [30 => 'Tidjaniyya', 31 => 'Hamallisme'],
            self::titles([
                [1, 30, self::TITLE, 'Tijaniyya', 'en'],
                [2, 30, self::TITLE, 'Tidjaniyya', null],
                [3, 31, self::TITLE, 'Hamawiyya', ''],
                [4, 31, self::TITLE, 'Hamallisme', 'FR'],
            ], [30, 31])
        );
    }

    public function testPrivateBlankAndOtherPropertyValuesNeverWin(): void
    {
        self::assertSame(
            [40 => 'Mosquée de Dioulassoba'],
            self::titles([
                [1, 40, self::TITLE, 'Titre privé', 'fr', 0],
                [2, 40, self::TITLE, '   ', 'fr'],
                [3, 40, self::DESCRIPTION, 'Une description', 'fr'],
                [4, 40, self::TITLE, 'Mosquée de Dioulassoba', null],
                // Not asked for.
                [5, 41, self::TITLE, 'Autre', 'fr'],
            ], [40])
        );
    }

    public function testAResourceWithNoPublicTitleIsAbsent(): void
    {
        self::assertSame([], self::titles([[1, 50, self::TITLE, 'Privé', 'fr', 0]], [50]));
        self::assertSame([], OmekaSourceReader::preferredTitles([]));
    }
}
