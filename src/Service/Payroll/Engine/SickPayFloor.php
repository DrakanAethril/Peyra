<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What the law pays on the month's days a guarantee of the net pays (step 9B.4): the floor of that guarantee, the law's
 * complement being a minimum. The days come from the arrest's dates (SickPayProposals::legalFloor()): the calendar days
 * guaranteed, and among them, per period of the law, the hours it keeps and the calendar days it pays - none on its own
 * waiting days. The daily allowances entered are those of the guaranteed days: each period takes its share by calendar days.
 */
final readonly class SickPayFloor
{
    /**
     * @param int                                                      $guaranteedDays calendar days of the month the guarantee pays
     * @param list<array{rate: BigDecimal, hours: BigDecimal, days: int}> $periods        the law's, `rate` a fraction
     */
    public function __construct(public int $guaranteedDays, public array $periods)
    {
        if ($guaranteedDays < 1) {
            throw new \InvalidArgumentException('A floor stands on at least one guaranteed day.');
        }
    }

    /**
     * The law's complement for those days, as its own rubriques calculate it - hours at the rate of the absence times the
     * period's rate, less the allowances, never below zero -, on no more hours than the payslip carries.
     *
     * @return array{amount: Money, formula: string}
     */
    public function pays(BigDecimal $hourly, BigDecimal $hoursEntered, Money $allowances): array
    {
        $amount = Money::zero();
        $formulas = [];
        foreach ($this->periods as $period) {
            $hours = BigDecimal::min($period['hours'], $hoursEntered);
            $hoursEntered = $hoursEntered->minus($hours);
            $rate = $hourly->multipliedBy($period['rate'])->toScale(4, RoundingMode::HalfUp);
            $share = $allowances->times(BigDecimal::of($period['days'])->dividedBy($this->guaranteedDays, 12, RoundingMode::HalfUp), RoundingMode::HalfUp);
            $kept = Money::euros($hours->multipliedBy($rate), RoundingMode::HalfUp)->minus($share);
            $amount = $amount->plus($kept->isNegative() ? Money::zero() : $kept);
            $formulas[] = \sprintf('%s × %s − %s d’indemnités journalières (%d jours)', FrenchFormat::number($hours).' h', FrenchFormat::number($rate).' €', FrenchFormat::amountInEuros($share), $period['days']);
        }

        return ['amount' => $amount, 'formula' => implode(' ; ', $formulas)];
    }
}
