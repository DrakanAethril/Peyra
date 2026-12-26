<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\SocialAnomalyCode;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Payslip\SickLeave;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Shared\Portal\WorkingDays;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What the simulated social portal finds in the DSN of a month (lot 13, § 3), pure: the blocking anomalies (R), then those
 * the report says of an accepted filing (A). A list apart from DsnPreparation's checks, which every dossier's build reads:
 * one more there would turn right dossiers red.
 *
 * A sentence names the employee and the datum, never the amount or the date expected - but the due date, which is public.
 * R04 reads the payslip alone: its tax against its own net taxable and its own rate, both frozen with it - the fiche's rate
 * carries no date and may have changed since. A neutral rate comes from a grid, not from the tax office: not compared. The tax is
 * always its line's base × its rate, so what R04 finds is a base typed by hand that is not the net taxable: wanted, for a student who
 * takes the wrong one (review 15.R), though the norm compares the tax with the base declared beside it (S21.G00.50.013).
 */
final class MonthlyFilingControls
{
    private const int TOLERANCE_IN_CENTS = 100;

    /**
     * @param ?int $eventDueDays the working days an event is reported within; null when the value is missing: an exit is then never said unreported
     *
     * @return list<SocialAnomaly>
     */
    public static function of(MonthlyFilingContent $content, \DateTimeImmutable $filedOn, \DateTimeImmutable $dueOn, ?int $eventDueDays = null): array
    {
        $blocking = [];
        $told = [];
        $byNir = [];
        foreach ($content->individuals as $individual) {
            foreach (self::ofPerson($individual) as $anomaly) {
                if ($anomaly->code->isBlocking()) {
                    $blocking[] = $anomaly;
                } else {
                    $told[] = $anomaly;
                }
            }
            if (null !== $individual->nir && '' !== $individual->nir) {
                $byNir['n'.$individual->nir][$individual->number] = $individual->name();
            }
        }
        $told = [...$told, ...self::ofEvents($content, $filedOn, $eventDueDays)];
        foreach ($byNir as $names) {
            if (\count($names) > 1) {
                $listed = array_values($names);
                $last = array_pop($listed);
                $blocking[] = SocialAnomaly::of(
                    SocialAnomalyCode::NirShared,
                    \sprintf('Le même numéro de sécurité sociale est déclaré pour %s salariés : %s et %s.', 2 === \count($names) ? 'deux' : (string) \count($names), implode(', ', $listed), $last),
                    array_map(strval(...), array_keys($names)),
                );
            }
        }
        if (null === $content->employer->nafCode || '' === $content->employer->nafCode) {
            $blocking[] = SocialAnomaly::of(SocialAnomalyCode::ActivityCodeMissing, 'Code APE absent.');
        }
        foreach ($content->individuals as $individual) {
            if (self::withholdingDiffers($individual)) {
                $blocking[] = SocialAnomaly::of(SocialAnomalyCode::WithholdingMismatch, \sprintf('Le prélèvement à la source de %s ne correspond pas au net imposable et au taux déclarés.', $individual->name()), [$individual->number]);
            }
        }
        if (self::isTooLate($filedOn, $dueOn)) {
            $blocking[] = SocialAnomaly::of(SocialAnomalyCode::TooLate, 'Le délai de dépôt de ce mois est dépassé de plus de trois mois.');
        } elseif ($filedOn > $dueOn) {
            array_unshift($told, SocialAnomaly::of(SocialAnomalyCode::Late, \sprintf('Dépôt en retard : l’échéance était le %s.', FrenchFormat::date($dueOn))));
        }

        return [...$blocking, ...$told];
    }

    /** @return list<SocialAnomaly> what any filing finds in the civil status and the address of an employee it declares */
    public static function ofPerson(FiledPerson $person): array
    {
        $found = [];
        if (null === $person->nir || '' === $person->nir) {
            $found[] = SocialAnomaly::of(SocialAnomalyCode::NirMissing, \sprintf('Numéro de sécurité sociale absent : %s.', $person->name()), [$person->number]);
        }
        foreach ([$person->street, $person->postalCode, $person->city] as $part) {
            if (null === $part || '' === trim($part)) {
                $found[] = SocialAnomaly::of(SocialAnomalyCode::AddressIncomplete, \sprintf('Adresse incomplète : %s.', $person->name()), [$person->number]);
                break;
            }
        }

        return $found;
    }

    /** @param list<SocialAnomaly> $anomalies */
    public static function rejects(array $anomalies): bool
    {
        foreach ($anomalies as $anomaly) {
            if ($anomaly->code->isBlocking()) {
                return true;
            }
        }

        return false;
    }

    /** More than three months after the due date, the portal refuses the DSN of a month (cahier technique, B1-207-04). */
    public static function isTooLate(\DateTimeImmutable $filedOn, \DateTimeImmutable $dueOn): bool
    {
        return $filedOn > $dueOn->modify('+3 months');
    }

    /**
     * The month against the events reported (A02 to A04). A sick leave is known by the days typed on the payslip or by a
     * salary kept: hours of absence alone do not say why. Its end is compared within the month, where the payslip was
     * made; its first day may be the one worked. An exit is said unreported once the delay is gone.
     *
     * @return list<SocialAnomaly>
     */
    private static function ofEvents(MonthlyFilingContent $content, \DateTimeImmutable $filedOn, ?int $eventDueDays): array
    {
        $sickPay = [];
        foreach ($content->items as $item) {
            if (PayrollBase::SickPay === $item->base) {
                $sickPay[] = $item->code;
            }
        }
        $found = [];
        foreach ($content->individuals as $individual) {
            $typed = $individual->pay->sickLeave;
            $isSick = null !== $typed || array_any($individual->pay->payslip()->rows, static fn (PayslipRow $row): bool => \in_array($row->code, $sickPay, true) && !$row->employeeAmount->isZero());
            $reported = array_values(array_filter($content->leaves, static fn (ReportedLeave $leave): bool => $leave->employee === $individual->number));
            if ($isSick && [] === $reported) {
                $found[] = SocialAnomaly::of(SocialAnomalyCode::SickLeaveUnreported, \sprintf('Une absence maladie est déclarée pour %s sans signalement d’arrêt.', $individual->name()), [$individual->number]);
            } elseif ([] !== $reported && (!$isSick || (null !== $typed && !array_any($reported, static fn (ReportedLeave $leave): bool => self::saysTheSame($typed, $leave, $content->payDay))))) {
                $found[] = SocialAnomaly::of(SocialAnomalyCode::SickLeaveDatesDiffer, \sprintf('Les dates d’absence de %s diffèrent entre le bulletin et le signalement.', $individual->name()), [$individual->number]);
            }
            if (null !== $individual->exit && null !== $eventDueDays && $filedOn > WorkingDays::after($individual->exit->on, $eventDueDays)
                && !array_any($content->ends, static fn (ReportedEnd $end): bool => $end->employee === $individual->number)) {
                $found[] = SocialAnomaly::of(SocialAnomalyCode::ExitUnreported, \sprintf('%s est sorti dans le mois sans signalement de fin de contrat.', $individual->name()), [$individual->number]);
            }
        }

        return $found;
    }

    private static function saysTheSame(SickLeave $typed, ReportedLeave $leave, \DateTimeImmutable $payDay): bool
    {
        return ($typed->from == $leave->leave->firstDay || $typed->from == $leave->absentFrom()) && min($typed->to, $payDay) == min($leave->lastDay(), $payDay);
    }

    private static function withholdingDiffers(FiledIndividual $individual): bool
    {
        $totals = $individual->pay->payslip()->totals;
        if ($totals->neutralRate) {
            return false;
        }
        $base = $totals->netTaxable->isPositive() ? $totals->netTaxable : Money::zero();
        $due = BigDecimal::of($base->cents)->multipliedBy($totals->withholdingRate)->dividedBy(100, 0, RoundingMode::HalfUp)->toInt();

        return abs($totals->withholdingTax->cents - $due) > self::TOLERANCE_IN_CENTS;
    }
}
