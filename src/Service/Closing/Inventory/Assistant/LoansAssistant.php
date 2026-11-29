<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory\Assistant;

use App\Enum\Closing\InventoryWorkKind;
use App\Service\Closing\Inventory\EntryLines;
use App\Service\Closing\Inventory\InventoryComputation;
use App\Service\Closing\Inventory\InventoryContext;
use App\Service\Closing\Inventory\InventoryField;
use App\Service\Closing\Inventory\InventoryFieldType;
use App\Service\Closing\Inventory\InventoryRows;
use App\Service\Closing\Inventory\InventoryTable;
use App\Service\Closing\Inventory\LineValue;
use App\Service\Closing\Inventory\LoanDates;
use App\Service\Closing\Inventory\LoanPosition;
use App\Service\Finance\Investment\LoanMode;
use App\Service\Finance\Investment\LoanSchedule;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigRational;

/**
 * Emprunts (step 3.5), pure: one line per loan - its account (16), capital, annual rate, release day,
 * periodicity, number of instalments and mode. Its amortisation table is LoanSchedule's, the one of the
 * financing study (lot 5), at the period's rate (annual × months ÷ 12, exactly); where it stands at the
 * last day is LoanPosition's: the accrued interest is the entry (6611 / 1688, reversed at the next
 * opening), the capital owed within a year and beyond goes to the annexe's maturities (step 3.6), where
 * no entry moves it.
 *
 * @phpstan-import-type Line from InventoryRows
 */
final class LoansAssistant implements InventoryAssistant
{
    public const string INTEREST = '661160';
    public const string ACCRUED = '168800';

    public function kind(): InventoryWorkKind
    {
        return InventoryWorkKind::Loans;
    }

    public function explanation(): string
    {
        return 'Une ligne par emprunt : son compte, le capital, le taux annuel, le jour du déblocage, la périodicité et le nombre d’échéances, le mode de remboursement. Les échéances tombent à date fixe après le déblocage (le dernier jour du mois pour un emprunt débloqué un dernier jour). Les intérêts courus de l’échéance en cours sont calculés sur une année de 360 jours ; la part du capital à moins d’un an alimente l’annexe des états financiers. Les emprunts se reportent d’un inventaire au suivant.';
    }

    public function fields(InventoryContext $context): array
    {
        return [
            new InventoryField('label', 'Emprunt', InventoryFieldType::Text, true),
            new InventoryField('account', 'Compte', InventoryFieldType::Account, true),
            new InventoryField('capital', 'Capital', InventoryFieldType::Amount, true),
            new InventoryField('rate', 'Taux annuel (%)', InventoryFieldType::Hundredths, true),
            new InventoryField('start', 'Déblocage', InventoryFieldType::Date, true),
            new InventoryField('months', 'Périodicité', InventoryFieldType::Choice, false, [['value' => '1', 'label' => 'Mensuelle'], ['value' => '3', 'label' => 'Trimestrielle'], ['value' => '6', 'label' => 'Semestrielle'], ['value' => '12', 'label' => 'Annuelle']]),
            new InventoryField('periods', 'Échéances', InventoryFieldType::Count, true),
            new InventoryField('mode', 'Mode', InventoryFieldType::Choice, false, array_map(static fn (LoanMode $mode): array => ['value' => $mode->value, 'label' => $mode->label()], LoanMode::cases())),
        ];
    }

    public function check(InventoryContext $context, array $lines): array
    {
        $errors = [];
        foreach ($lines as $index => $line) {
            $account = LineValue::text($line, 'account');
            if ('' !== $account && !str_starts_with($account, '16')) {
                $errors[$index]['account'] = 'Un compte d’emprunt (16) est attendu.';
            }
            if (LineValue::int($line, 'capital') < 0 || LineValue::int($line, 'rate') < 0) {
                $errors[$index]['capital'] = 'Le capital et le taux sont positifs.';
            }
            if (LineValue::int($line, 'periods') > 600) {
                $errors[$index]['periods'] = 'Six cents échéances au plus.';
            }
        }

        return $errors;
    }

    public function compute(InventoryContext $context, array $lines): InventoryComputation
    {
        $entry = new EntryLines();
        $rows = [];
        $tables = [];
        $totals = ['owed' => Money::zero(), 'within' => Money::zero(), 'beyond' => Money::zero(), 'accrued' => Money::zero()];
        foreach (self::positions($lines, $context->end) as [$line, $schedule, $position]) {
            $label = LineValue::text($line, 'label');
            $rows[] = [
                $label,
                LineValue::text($line, 'account'),
                $position->owed,
                $position->withinYear,
                $position->beyondYear(),
                null === $position->nextDue ? null : FrenchFormat::date($position->nextDue),
                null === $position->nextDue ? null : $position->periodInterest,
                null === $position->nextDue ? null : $position->elapsedDays.' / '.$position->periodDays.' j',
                $position->accrued,
            ];
            foreach (['owed' => $position->owed, 'within' => $position->withinYear, 'beyond' => $position->beyondYear(), 'accrued' => $position->accrued] as $key => $amount) {
                $totals[$key] = $totals[$key]->plus($amount);
            }
            $start = LineValue::date($line, 'start') ?? $context->end;
            $months = self::months($line);
            $tables[] = new InventoryTable('Tableau d’amortissement : '.$label.' ('.$schedule->mode->label().')', [
                ['label' => 'Échéance', 'numeric' => false],
                ['label' => 'Date', 'numeric' => false],
                ['label' => 'Capital dû', 'numeric' => true],
                ['label' => 'Intérêts', 'numeric' => true],
                ['label' => 'Amortissement', 'numeric' => true],
                ['label' => 'Échéance', 'numeric' => true],
                ['label' => 'Capital restant dû', 'numeric' => true],
            ], array_map(static fn ($row): array => [(string) $row->period, FrenchFormat::date(LoanDates::after($start, $row->period * $months)), $row->opening, $row->interest, $row->amortization, $row->payment, $row->closing], $schedule->rows), ['Total', null, null, $schedule->totalInterest(), $schedule->totalAmortization(), $schedule->totalPayments(), null], true);
        }
        $entry->debit($context->account(self::INTEREST), $totals['accrued'])->credit($context->account(self::ACCRUED), $totals['accrued']);

        return new InventoryComputation([
            new InventoryTable('Emprunts au '.FrenchFormat::date($context->end), [
                ['label' => 'Emprunt', 'numeric' => false],
                ['label' => 'Compte', 'numeric' => false],
                ['label' => 'Capital restant dû', 'numeric' => true],
                ['label' => 'dont à moins d’un an', 'numeric' => true],
                ['label' => 'à plus d’un an', 'numeric' => true],
                ['label' => 'Échéance en cours', 'numeric' => true],
                ['label' => 'Intérêts de l’échéance', 'numeric' => true],
                ['label' => 'Jours courus', 'numeric' => true],
                ['label' => 'Intérêts courus', 'numeric' => true],
            ], $rows, [] === $rows ? null : ['Total', null, $totals['owed'], $totals['within'], $totals['beyond'], null, null, null, $totals['accrued']]),
            ...$tables,
        ], $entry->all());
    }

    /**
     * Each loan's table and where it stands on `day` - what the annexe reads too.
     *
     * @param list<Line> $lines
     *
     * @return list<array{0: Line, 1: LoanSchedule, 2: LoanPosition}>
     */
    public static function positions(array $lines, \DateTimeImmutable $day): array
    {
        $positions = [];
        foreach ($lines as $line) {
            $start = LineValue::date($line, 'start');
            $periods = LineValue::int($line, 'periods');
            $capital = LineValue::money($line, 'capital');
            $rate = LineValue::int($line, 'rate');
            if (null === $start || $periods < 1 || $capital->isNegative() || $rate < 0) {
                continue;
            }
            $months = self::months($line);
            $schedule = new LoanSchedule(LoanMode::tryFrom(LineValue::text($line, 'mode')) ?? LoanMode::Annuity, $capital, BigRational::ofFraction($rate * $months, 1200), $periods);
            $positions[] = [$line, $schedule, LoanPosition::at($schedule, $start, $months, $day)];
        }

        return $positions;
    }

    /** @param Line $line */
    private static function months(array $line): int
    {
        $months = (int) LineValue::text($line, 'months');

        return \in_array($months, [1, 3, 6, 12], true) ? $months : 1;
    }
}
