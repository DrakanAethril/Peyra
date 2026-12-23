<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Enum\Payroll\SocialAnomalyCode;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What the simulated social portal finds in the DSN of a month (lot 13, § 3), pure: the blocking anomalies (R), then those
 * the report says of an accepted filing (A). A list apart from DsnPreparation's checks, which every dossier's build reads:
 * one more there would turn right dossiers red.
 *
 * A sentence names the employee and the datum, never the amount or the date expected - but the due date, which is public.
 * R04 reads the payslip alone: its tax against its own net taxable and its own rate, both frozen with it - the fiche's rate
 * carries no date and may have changed since. A neutral rate comes from a grid, not from the tax office: not compared.
 */
final class MonthlyFilingControls
{
    private const int TOLERANCE_IN_CENTS = 100;

    /** @return list<SocialAnomaly> */
    public static function of(MonthlyFilingContent $content, \DateTimeImmutable $filedOn, \DateTimeImmutable $dueOn): array
    {
        $blocking = [];
        $told = [];
        $byNir = [];
        foreach ($content->individuals as $individual) {
            if (null === $individual->nir || '' === $individual->nir) {
                $blocking[] = SocialAnomaly::of(SocialAnomalyCode::NirMissing, \sprintf('Numéro de sécurité sociale absent : %s.', $individual->name()), [$individual->number]);
            } else {
                $byNir['n'.$individual->nir][$individual->number] = $individual->name();
            }
            foreach ([$individual->street, $individual->postalCode, $individual->city] as $part) {
                if (null === $part || '' === trim($part)) {
                    $told[] = SocialAnomaly::of(SocialAnomalyCode::AddressIncomplete, \sprintf('Adresse incomplète : %s.', $individual->name()), [$individual->number]);
                    break;
                }
            }
        }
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
                $blocking[] = SocialAnomaly::of(SocialAnomalyCode::WithholdingMismatch, \sprintf('Le prélèvement à la source de %s ne correspond pas au taux déclaré.', $individual->name()), [$individual->number]);
            }
        }
        if (self::isTooLate($filedOn, $dueOn)) {
            $blocking[] = SocialAnomaly::of(SocialAnomalyCode::TooLate, 'Le délai de dépôt de ce mois est dépassé de plus de trois mois.');
        } elseif ($filedOn > $dueOn) {
            array_unshift($told, SocialAnomaly::of(SocialAnomalyCode::Late, \sprintf('Dépôt en retard : l’échéance était le %s.', FrenchFormat::date($dueOn))));
        }

        return [...$blocking, ...$told];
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
