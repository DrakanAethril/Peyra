<?php

declare(strict_types=1);

namespace App\Tests\Service\SqlLab;

use App\Service\SqlLab\SqlQueryFailed;
use App\Service\SqlLab\SqlResult;
use App\Service\SqlLab\SqlResultComparator;
use App\Service\SqlLab\SqlText;
use App\Service\SqlLab\SqlVerdict;
use PHPUnit\Framework\TestCase;

/**
 * A mission's query corrected by its result (step 5.6): the cases written by hand - an alias that
 * differs, a sum the browser printed with a float's tail, rows in another order, a missing row, a
 * column too many - and the reading of ORDER BY in the answer key's text.
 */
final class SqlResultComparatorTest extends TestCase
{
    private static function rows(array $columns, array $rows): SqlResult
    {
        return new SqlResult($columns, $rows);
    }

    private static function expected(): SqlResult
    {
        return self::rows(['code', 'raison_sociale', 'encours_echu'], [
            ['C0042', 'Agencements Rivoire SAS', '18432.6'],
            ['C0017', 'Constructions Peyrard', '9870'],
            ['C0063', 'Mairie de Saint-Just', '7214.4'],
        ]);
    }

    public function testTheSameRowsUnderOtherNamesAndWithAFloatsTailAreTheSameResult(): void
    {
        $submitted = self::rows(['c', 'nom', 'total'], [
            ['C0042', 'Agencements Rivoire SAS', '18432.600000000002'],
            ['C0017', 'Constructions Peyrard', '9870.00'],
            ['C0063', 'Mairie de Saint-Just', '7214.4'],
        ]);

        $comparison = SqlResultComparator::compare(self::expected(), $submitted, true);

        self::assertSame(SqlVerdict::Same, $comparison->verdict);
        self::assertTrue($comparison->verdict->isRight());
        self::assertSame('Même résultat que la requête du corrigé.', $comparison->sentence());
    }

    public function testRowsInAnotherOrderAreRightUnlessTheAnswerKeySorts(): void
    {
        $submitted = self::rows(['code', 'raison_sociale', 'encours_echu'], [
            ['C0063', 'Mairie de Saint-Just', '7214.40'],
            ['C0042', 'Agencements Rivoire SAS', '18432.60'],
            ['C0017', 'Constructions Peyrard', '9870'],
        ]);

        self::assertSame(SqlVerdict::Same, SqlResultComparator::compare(self::expected(), $submitted, false)->verdict);
        $ordered = SqlResultComparator::compare(self::expected(), $submitted, true);
        self::assertSame(SqlVerdict::Order, $ordered->verdict);
        self::assertSame('Les bonnes lignes, dans un autre ordre que celui demandé.', $ordered->sentence());
    }

    public function testAMissingRowAndAColumnTooManyAreNamed(): void
    {
        $short = self::rows(['code', 'raison_sociale', 'encours_echu'], [
            ['C0042', 'Agencements Rivoire SAS', '18432.60'],
            ['C0017', 'Constructions Peyrard', '9870.00'],
        ]);
        $comparison = SqlResultComparator::compare(self::expected(), $short, false);
        self::assertSame(SqlVerdict::RowCount, $comparison->verdict);
        self::assertSame([3, 2, 1, 0], [$comparison->expectedRows, $comparison->submittedRows, $comparison->missingRows, $comparison->extraRows]);
        self::assertSame('2 lignes au lieu de 3.', $comparison->sentence());

        $wide = self::rows(['code', 'raison_sociale', 'encours_echu', 'ville'], [
            ['C0042', 'Agencements Rivoire SAS', '18432.60', 'Lyon'],
        ]);
        $columns = SqlResultComparator::compare(self::expected(), $wide, false);
        self::assertSame(SqlVerdict::Columns, $columns->verdict);
        self::assertSame('4 colonnes au lieu de 3.', $columns->sentence());
    }

    public function testAWrongAmountIsAMissingRowAmongAsMany(): void
    {
        // 7 214,40 written 7 214,04: one expected row missing, one in excess.
        $submitted = self::rows(['code', 'raison_sociale', 'encours_echu'], [
            ['C0042', 'Agencements Rivoire SAS', '18432.60'],
            ['C0017', 'Constructions Peyrard', '9870'],
            ['C0063', 'Mairie de Saint-Just', '7214.04'],
        ]);

        $comparison = SqlResultComparator::compare(self::expected(), $submitted, false);

        self::assertSame(SqlVerdict::Rows, $comparison->verdict);
        self::assertSame([1, 1], [$comparison->missingRows, $comparison->extraRows]);
        self::assertSame('Autant de lignes, mais 1 ligne attendue manque.', $comparison->sentence());
    }

    public function testValuesAreComparedToTheCentNullApartTextsAsWritten(): void
    {
        self::assertSame('40833.00', SqlResultComparator::normalise('40833.00000000001'));
        self::assertSame('0.30', SqlResultComparator::normalise('0.30000000000000004'));
        self::assertSame('-12.35', SqlResultComparator::normalise('-12.345'));
        self::assertSame('1000000000000000000000.00', SqlResultComparator::normalise('1e+21'));
        self::assertNull(SqlResultComparator::normalise(null));
        self::assertSame('Mairie', SqlResultComparator::normalise('Mairie'));
        self::assertSame('2026-03-31', SqlResultComparator::normalise('2026-03-31'));

        $empty = self::rows(['n'], [[null]]);
        self::assertSame(SqlVerdict::Rows, SqlResultComparator::compare($empty, self::rows(['n'], [['']]), false)->verdict);
    }

    public function testTheAnswerKeySortsWithATopLevelOrderByOnly(): void
    {
        self::assertTrue(SqlText::ordersRows('SELECT code FROM tiers ORDER BY code'));
        self::assertTrue(SqlText::ordersRows("select * from (select code from tiers order by code) t\norder\n by 1"));
        self::assertFalse(SqlText::ordersRows('SELECT * FROM (SELECT code FROM tiers ORDER BY code) t'));
        self::assertFalse(SqlText::ordersRows("SELECT 'order by' AS x FROM tiers -- order by x"));
        self::assertFalse(SqlText::ordersRows('SELECT "order by" FROM tiers /* ORDER BY */'));
    }

    public function testAResultReadFromJsonIsBounded(): void
    {
        $read = SqlResult::fromArray(['columns' => ['a', 'b'], 'rows' => [['1', null]]]);
        self::assertSame(['columns' => ['a', 'b'], 'rows' => [['1', null]]], $read->toArray());

        foreach ([
            ['columns' => [], 'rows' => []],
            ['columns' => ['a'], 'rows' => [['1', '2']]],
            ['columns' => ['a'], 'rows' => [[1]]],
            ['columns' => ['a'], 'rows' => array_fill(0, SqlResult::MAX_ROWS + 1, ['x'])],
            ['rows' => []],
        ] as $data) {
            try {
                SqlResult::fromArray($data);
                self::fail('Refused: '.json_encode($data, \JSON_THROW_ON_ERROR));
            } catch (SqlQueryFailed) {
                self::addToAssertionCount(1);
            }
        }
    }
}
