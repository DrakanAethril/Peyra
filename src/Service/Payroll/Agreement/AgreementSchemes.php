<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\PayslipLine;
use App\Service\Payroll\Engine\PayslipContributions;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Shared\FrenchFormat;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What the employer pays of a branch's schemes, read on the lines of a payslip (step 9C.3) for its « Contrôles » card, pure:
 * at least the clause's share of the provident contributions, the executives' minimum on tranche 1 (the branch's part of the
 * employer counted in it), at least the clause's share of the health insurance - whose contribution is the dossier's own
 * contract. Nothing under an agreement without such a clause, nor for a scheme the payslip has no line of.
 */
final class AgreementSchemes
{
    /**
     * @param list<PayslipRow> $rows
     *
     * @return list<array{fault: bool, text: string}>
     */
    public static function of(AgreementTerms $terms, array $rows): array
    {
        $checks = [];
        $branch = $terms->provident()?->branch;
        if (null !== $branch) {
            $employer = $both = $executives = BigDecimal::zero();
            $minimum = $onTranche1 = false;
            foreach ($rows as $row) {
                $source = $row->explanation->source;
                $rate = $row->employerRate ?? BigDecimal::zero();
                if (PayslipContributions::EXECUTIVES_MINIMUM === $source?->key) {
                    $minimum = true;
                    $executives = $executives->plus($rate);
                } elseif ($terms->key(AgreementClauseType::Provident) === $source?->key) {
                    $weight = ($row->base ?? BigDecimal::zero())->abs();
                    $employer = $employer->plus($weight->multipliedBy($rate));
                    $both = $both->plus($weight->multipliedBy($rate->plus($row->employeeRate ?? 0)));
                    if ('rates.tranche_1' === $source->path) {
                        $onTranche1 = true;
                        $executives = $executives->plus($rate);
                    }
                }
            }
            if ($both->isPositive()) {
                $checks[] = self::share('Prévoyance de branche', $employer, $both, $branch['employerMinimum']);
            }
            if ($minimum && $onTranche1) {
                $least = $branch['executivesRate']->multipliedBy(100);
                $met = $executives->isGreaterThanOrEqualTo($least);
                $checks[] = ['fault' => !$met, 'text' => \sprintf('Prévoyance d’un cadre : l’employeur verse %s de la tranche 1, %s le minimum de %s', FrenchFormat::percent($executives), $met ? 'au moins' : 'sous', FrenchFormat::percent($least))];
            }
        }
        $health = $terms->health();
        if (null !== $health) {
            $employer = $both = BigDecimal::zero();
            foreach ($rows as $row) {
                if (PayslipLine::ComplementaryHealth === $row->line) {
                    $paid = $row->employerAmount?->toDecimal() ?? BigDecimal::zero();
                    $employer = $employer->plus($paid);
                    $both = $both->plus($paid)->plus($row->employeeAmount->toDecimal());
                }
            }
            if ($both->isPositive()) {
                $checks[] = self::share('Complémentaire santé', $employer, $both, $health->employerMinimum);
            }
        }

        return $checks;
    }

    /**
     * @param BigDecimal $minimum a fraction
     *
     * @return array{fault: bool, text: string}
     */
    private static function share(string $scheme, BigDecimal $employer, BigDecimal $both, BigDecimal $minimum): array
    {
        $met = $employer->isGreaterThanOrEqualTo($both->multipliedBy($minimum));
        $share = FrenchFormat::percent($employer->multipliedBy(100)->dividedBy($both, 2, RoundingMode::HalfUp));
        $least = FrenchFormat::percent($minimum->multipliedBy(100));

        return ['fault' => !$met, 'text' => $met
            ? \sprintf('%s : %s à la charge de l’employeur (au moins %s)', $scheme, $share, $least)
            : \sprintf('%s : %s seulement à la charge de l’employeur, au moins %s sont dus : à revoir dans le plan de paie', $scheme, $share, $least)];
    }
}
