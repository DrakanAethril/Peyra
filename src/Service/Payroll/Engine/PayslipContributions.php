<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Entity\Payroll\PayrollRate;
use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollCeiling;
use App\Enum\Payroll\PayrollItemKind;
use App\Enum\Payroll\PayrollRateSource;
use App\Enum\Payroll\PayslipLine;
use App\Enum\Payroll\PayslipSection;
use App\Enum\Payroll\PayslipUnit;
use App\Enum\Payroll\SalaryCondition;
use App\Service\Payroll\Agreement\Clause\ProvidentClause;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Regulatory\RegulatoryTree;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The contributions of a payslip (lot 4, step 4.3b), read from the rubriques of the plan de paie:
 * their base cut into the brackets of the month's ceiling (prorated in a month the contract does not
 * cover whole or with whole days paid nothing, PayslipMonth, step 4.3d), their employee's and employer's rates,
 * their conditions (status, headcount, salary above the ceiling) - plus what the rubriques do not
 * say and the law does:
 *
 * - **the reduced rates of 2025** (maladie 7 % up to 2,25 SMIC, allocations familiales 3,45 % up to
 *   3,3 SMIC): a regulatory rate whose value carries « <rate>_reduced » and
 *   « reduced_rate_threshold_smic » beside it is reduced when the gross pay does not exceed that
 *   many SMIC of reference (the general reduction's);
 * - **the CSG and CRDS base**: the gross pay less the abatement for professional expenses within
 *   the ceilings it applies to, plus the employer's provident and health contributions, which it
 *   never abates;
 * - **the overtime**: the employee reduction at the effective rate of the old-age contributions,
 *   within the rate the rubrique reads; the employer's flat deduction on overtime hours only;
 * - **the general reduction** of the millésime (GeneralReductionFormula);
 * - **the progressive regularisation** (step 4.3c): with the year so far (PayslipYearToDate), a bracket
 *   is the year's bracket - the year's gross pay between multiples of the year's ceilings - less the
 *   year's before this payslip, so a month may carry a ceiling left unused or give a tranche 2 back
 *   (a negative base); the contribution due above the ceiling looks at the year; the general reduction
 *   is the year's less what was made; a contribution due above the ceiling (the CET) stands on the whole pay of
 *   the year once it exceeds the year's ceilings, less what it was charged on already (step 9B.10b): the month the
 *   total passes them takes the earlier months too, the month it falls back gives them back;
 *
 * - **an apprentice** (step 4.3e, PayslipApprentice): the part of the salary the law exempts comes off the
 *   employee's base of every rubrique whose employee rate the law sets and whose bracket starts at the first
 *   euro, the employer's base unchanged; the CSG and CRDS stand on the gross pay above that part (a contract
 *   started before 1 March 2025 pays none);
 * - **a severance indemnity** (step 4.3e, PayslipSeverance): its part subject to the CSG and the CRDS, and the
 *   part of a conventional termination's exempt from contributions, which the employer's specific
 *   contribution stands on - a mise à la retraite's too (step 4.8a). The items of gross pay an indemnity of
 *   rupture pays (its part subject to contributions, a voluntary retirement's, the damages of a fixed-term
 *   contract) are contributions' gross pay but not the CSG's abated base: their CSG has its own rubriques,
 *   without abatement.
 *
 * - **the branch's provident scheme** (step 9C.3): a rubrique reads the clause's rate of its tranche on the payslip's day,
 *   each side its share of it - nothing without such a scheme. For an executive, the employer's 1,50 % of tranche 1 is a
 *   minimum the branch's contribution counts towards (IDCC 1486, agreement of 27 March 1997, annex I): the rubrique of that
 *   minimum bears only what the employer's branch share of tranche 1 leaves of it.
 *
 * Every share is its base times its rate, rounded half up to the cent on its own (DECISIONS 4.3b).
 * What was changed by hand (step 4.4b) applies as each line is made, so that a base read from another
 * line reads the value forced on it.
 * A rubrique whose base is nil, or whose sides have nothing to apply, makes no line.
 */
final class PayslipContributions
{
    /** The regulatory keys whose premium makes an hour paid overtime, or complementary hours. */
    private const string OVERTIME_PREMIUM = 'social.overtime.premium';
    private const string COMPLEMENTARY_PREMIUM = 'social.overtime.complementary_premium';
    /** The employer's minimum for the executives' provident scheme, on tranche 1. */
    public const string EXECUTIVES_MINIMUM = 'social.executive_death_insurance_minimum';

    private readonly BigDecimal $gross;
    private readonly BigDecimal $ceiling;
    private readonly string $ceilingText;
    /** @var array{due: BigDecimal, full: BigDecimal, text: string}|null */
    private readonly ?array $presence;
    private readonly BigDecimal $overtimeHours;
    private readonly BigDecimal $premiumHours;
    private readonly BigDecimal $premiumPay;
    /** How the structural overtime of a month with an absence was counted (step 9D.2), empty without. */
    private readonly string $structuralText;
    /** @var list<string> */
    private readonly array $premiumCodes;
    private ?GeneralReductionFormula $formula = null;
    private ?Money $smic = null;
    /** @var array<string, PayslipRow> */
    private array $done = [];
    private ?GeneralReduction $reduction = null;
    private readonly ?PayslipApprentice $apprentice;
    /** The gross pay an indemnity of rupture pays: out of the CSG's abated base. */
    private readonly BigDecimal $severanceGross;

    /**
     * @param list<PayslipRow> $grossRows
     * @param list<PayslipRow> $notSubject
     */
    private function __construct(private readonly PayslipInput $input, private readonly array $grossRows, Money $gross, private readonly array $notSubject = [])
    {
        $this->gross = $gross->toDecimal();
        $month = PayslipMonth::of($input);
        $monthly = $input->regulatory->decimal('social.pmss');
        $this->ceiling = $month->ceiling($monthly);
        $this->ceilingText = $month->ceilingExplanation($monthly);
        $this->presence = PayslipPresence::ratio($input->plan, $grossRows);
        $this->apprentice = PayslipApprentice::of($input);
        $severanceCodes = [];
        foreach ($input->plan as $spec) {
            if (PayrollItemKind::Gross === $spec->kind && $spec->base->isSeveranceGross()) {
                $severanceCodes[$spec->code] = true;
            }
        }
        $severanceGross = BigDecimal::zero();
        foreach ($grossRows as $row) {
            if (isset($severanceCodes[$row->code])) {
                $severanceGross = $severanceGross->plus($row->employeeAmount->toDecimal());
            }
        }
        $this->severanceGross = $severanceGross;
        $overtime = BigDecimal::zero();
        $premium = BigDecimal::zero();
        $pay = BigDecimal::zero();
        $codes = [];
        $kinds = [];
        $structural = [];
        $structuralText = '';
        foreach ($input->plan as $spec) {
            if (PayrollItemKind::Gross === $spec->kind && PayrollRateSource::HourlyRateWithPremium === $spec->employeeRate->getSource()) {
                $kinds[$spec->code] = $spec->employeeRate->getReferenceKey();
            } elseif (PayrollItemKind::Gross === $spec->kind && PayrollRateSource::Agreement === $spec->employeeRate->getSource() && AgreementClauseType::OvertimeBands->value === $spec->employeeRate->getReferenceKey()) {
                // A band of the convention's own (step 9B.5b): overtime like the law's, at another premium.
                $kinds[$spec->code] = self::OVERTIME_PREMIUM;
                $structural[$spec->code] = PayrollBase::StructuralHours === $spec->base;
            }
        }
        foreach ($grossRows as $row) {
            $key = $kinds[$row->code] ?? null;
            if ((self::OVERTIME_PREMIUM !== $key && self::COMPLEMENTARY_PREMIUM !== $key) || null === $row->base) {
                continue;
            }
            $hours = $row->base;
            $paid = $row->employeeAmount->toDecimal();
            if (null !== $this->presence && ($structural[$row->code] ?? false)) {
                // Structural overtime of a month whose salary is not all due: held to be done in the ratio of the pay due (step 9D.2).
                $hours = PayslipPresence::prorated($row->base, $this->presence);
                $paid = PayslipPresence::prorated($paid, $this->presence);
                $structuralText = \sprintf(' Heures structurelles (%s) comptées au %s : %s et %s au lieu de %s et %s.', $row->code, $this->presence['text'], PayslipUnit::Hours->format($hours), PayslipUnit::Euros->format($paid), PayslipUnit::Hours->format($row->base), PayslipUnit::Euros->format($row->employeeAmount->toDecimal()));
            }
            $premium = $premium->plus($hours);
            $pay = $pay->plus($paid);
            $codes[] = $row->code;
            if (self::OVERTIME_PREMIUM === $key) {
                $overtime = $overtime->plus($hours);
            }
        }
        $this->overtimeHours = $overtime;
        $this->premiumHours = $premium;
        $this->premiumPay = $pay;
        $this->premiumCodes = $codes;
        $this->structuralText = $structuralText;
    }

    /**
     * @param list<PayrollItemSpec> $ordered the plan in its order
     * @param list<PayslipRow>      $grossRows
     * @param list<PayslipRow>      $notSubject the items not subject, among them the part of an indemnity of rupture exempt from contributions
     *
     * @return array{rows: list<PayslipRow>, reduction: ?GeneralReduction, smic: Money, overtimePay: BigDecimal, ceiling: Money}
     */
    public static function calculate(PayslipInput $input, array $ordered, array $grossRows, Money $gross, array $notSubject = []): array
    {
        $self = new self($input, $grossRows, $gross, $notSubject);
        $applicable = array_values(array_filter($ordered, $self->applies(...)));
        // What a base reads must be calculated first: the provident shares before the CSG base and
        // the forfait social (and the branch's before the executives' minimum), the old-age contributions before the overtime reduction, all before
        // the general reduction (which reads the gross pay alone, but closes the list).
        for ($phase = 0; $phase <= 4; ++$phase) {
            foreach ($applicable as $spec) {
                if (self::phase($spec) === $phase) {
                    $row = $input->adjustments->apply($spec, $self->row($spec));
                    if (null !== $row) {
                        $self->done[$spec->code] = $row;
                    }
                }
            }
        }
        $rows = [];
        foreach ($applicable as $spec) {
            if (isset($self->done[$spec->code])) {
                $rows[] = $self->done[$spec->code];
            }
        }

        return ['rows' => $rows, 'reduction' => $self->reduction, 'smic' => $self->smic(), 'overtimePay' => $self->premiumPay, 'ceiling' => Money::euros($self->ceiling)];
    }

    private function applies(PayrollItemSpec $spec): bool
    {
        $adjustments = $this->input->adjustments;
        if (PayrollItemKind::Contribution !== $spec->kind || $adjustments->removes($spec->code)) {
            return false;
        }

        return $adjustments->adds($spec->code) || (
            $spec->status->holds($this->input->employee->executive)
            && $spec->headcount->holds($this->input->establishment->headcount)
            && (SalaryCondition::Always === $spec->salary || $this->aboveCeiling() || $this->givesBack($spec))
        );
    }

    /** The salary exceeds the ceiling: the month's alone, or the year's against the year's ceilings. */
    private function aboveCeiling(): bool
    {
        $before = $this->input->yearToDate;
        if ($before->isEmpty()) {
            return $this->gross->isGreaterThan($this->ceiling);
        }

        return $before->gross->toDecimal()->plus($this->gross)->isGreaterThan($before->ceiling->toDecimal()->plus($this->ceiling));
    }

    /**
     * A contribution due above the ceilings, charged earlier in the year, whose year fell under them: it is given
     * back (step 9B.10b). Nothing is given back when what was charged is not known.
     */
    private function givesBack(PayrollItemSpec $spec): bool
    {
        return PayrollBase::Gross === $spec->base && !($this->input->yearToDate->chargedOn($spec->code)?->isZero() ?? true);
    }

    private static function phase(PayrollItemSpec $spec): int
    {
        return match (true) {
            PayrollRateSource::GeneralReduction === $spec->employerRate->getSource() => 4,
            PayrollBase::OvertimePay === $spec->base => 3,
            PayrollBase::CsgBase === $spec->base, PayrollBase::ProvidentEmployer === $spec->base => 2,
            self::EXECUTIVES_MINIMUM === $spec->employerRate->getReferenceKey() => 1,
            default => 0,
        };
    }

    private function row(PayrollItemSpec $spec): ?PayslipRow
    {
        if (PayrollRateSource::GeneralReduction === $spec->employerRate->getSource()) {
            return $this->generalReductionRow($spec);
        }
        $base = $this->base($spec);
        if (null !== $base && $base['value']->isZero()) {
            return null;
        }
        $employeeBase = $this->apprenticeBase($spec, $base);
        $employee = $this->side($spec, $spec->employeeRate, $employeeBase ?? $base);
        $employer = $this->side($spec, $spec->employerRate, $base);
        if (null === $employee && null === $employer) {
            return null;
        }

        $formulas = [];
        $rates = [];
        $notes = [];
        if (null !== $employeeBase && null !== $employee) {
            $notes[] = $employeeBase['origin'];
        }
        foreach (['salarié' => [$employee, $employeeBase ?? $base], 'employeur' => [$employer, $base]] as $who => [$side, $sideBase]) {
            if (null === $side) {
                continue;
            }
            $formulas[] = (null === $sideBase || null === $side['rate'] || null === $side['unit']
                ? 'Montant '.$who.' : '.FrenchFormat::amountInEuros($side['amount']->abs())
                : \sprintf('Part %s : %s × %s = %s', $who, $sideBase['unit']->format($sideBase['value']), $side['unit']->format($side['rate']), FrenchFormat::amountInEuros($side['amount']->abs()))).($spec->subtracts ? ', en déduction' : '');
            $rates[] = ucfirst($who).' : '.$side['origin'];
            array_push($notes, ...$side['notes']);
        }

        return new PayslipRow(
            $spec->code,
            $spec->label,
            $spec->kind,
            $base['value'] ?? null,
            $base['unit'] ?? null,
            $employee['rate'] ?? null,
            $employee['unit'] ?? null,
            $employee['amount'] ?? Money::zero(),
            new PayslipExplanation(implode(' ; ', $formulas).'.', $base['origin'] ?? 'Sans base : la rubrique est un forfait.', implode(' ', $rates), $employee['source'] ?? $employer['source'] ?? null, $notes),
            $employer['rate'] ?? null,
            $employer['unit'] ?? null,
            $employer['amount'] ?? null,
            $spec->line,
            null === $employee ? null : ($employeeBase['value'] ?? null),
        );
    }

    /**
     * An apprentice's employee base: the base less the part of the salary the law exempts, for a rubrique
     * on the gross pay whose employee rate the law sets and whose bracket starts at the first euro (the part
     * exempt is the bottom of the salary). Null otherwise: the employee's base is the line's.
     *
     * @param array{value: BigDecimal, unit: PayslipUnit, origin: string}|null $base
     *
     * @return array{value: BigDecimal, unit: PayslipUnit, origin: string}|null
     */
    private function apprenticeBase(PayrollItemSpec $spec, ?array $base): ?array
    {
        if (null === $this->apprentice || null === $base || PayrollBase::Gross !== $spec->base || PayrollRateSource::Regulatory !== $spec->employeeRate->getSource()) {
            return null;
        }
        if (PayrollCeiling::None !== $spec->ceiling && !$this->input->regulatory->decimal('social.ceiling_brackets', $spec->ceiling->value, 'from')->isZero()) {
            return null;
        }
        $exempt = $this->apprentice->exempt->toDecimal();
        $value = BigDecimal::max(BigDecimal::zero(), $base['value']->minus($exempt));

        return ['value' => $value, 'unit' => $base['unit'], 'origin' => \sprintf('%s Base salariale : %s − %s = %s.', $this->apprentice->explanation, PayslipUnit::Euros->format($base['value']), PayslipUnit::Euros->format($exempt), PayslipUnit::Euros->format($value))];
    }

    /**
     * The base of a rubrique, null for a flat one.
     *
     * @return array{value: BigDecimal, unit: PayslipUnit, origin: string}|null
     */
    private function base(PayrollItemSpec $spec): ?array
    {
        $euros = PayslipUnit::Euros;

        return match ($spec->base) {
            PayrollBase::Gross => $this->regularisesWholeYear($spec) ? $this->wholeYear($spec) : $this->bracket($spec->ceiling),
            PayrollBase::MonthlyCeiling => ['value' => $this->ceiling, 'unit' => $euros, 'origin' => 'Plafond de la sécurité sociale du mois : '.$this->ceilingText.'.'],
            PayrollBase::Flat => null,
            PayrollBase::CsgBase => $this->csgBase(),
            PayrollBase::ProvidentEmployer => (function () use ($euros): array {
                $shares = $this->providentShares();

                return ['value' => $shares, 'unit' => $euros, 'origin' => 'Part patronale des cotisations de prévoyance et de complémentaire santé du bulletin : '.$euros->format($shares).'.'];
            })(),
            PayrollBase::OvertimePay => ['value' => $this->premiumPay, 'unit' => $euros, 'origin' => \sprintf('Rémunération des heures supplémentaires et complémentaires du mois, majorations comprises (rubriques %s) : %s.', implode(', ', $this->premiumCodes), $euros->format($this->premiumPay)).$this->structuralText],
            PayrollBase::SeveranceCsg => (function () use ($euros): array {
                $severance = PayslipSeverance::asPaid($this->input, $this->input->plan, [...$this->grossRows, ...$this->notSubject]);
                $value = null === $severance ? BigDecimal::zero() : $severance->csgBase->toDecimal();

                return ['value' => $value, 'unit' => $euros, 'origin' => 'Part de l’indemnité de rupture soumise à la CSG et à la CRDS, sans abattement : '.$euros->format($value).'.'
                    .(true === $severance?->typed && $severance->socialExempt->isPositive() ? ' L’indemnité est saisie à la main et Peyra n’a calculé aucun montant légal : la CSG porte sur toute la somme. Un salaire de référence saisi dans les éléments du mois donne le montant légal, s’il y en a un, et la CSG ne porte plus que sur ce qui le dépasse.' : '')];
            })(),
            PayrollBase::ConventionalExempt => (function () use ($euros): array {
                $severance = PayslipSeverance::asPaid($this->input, $this->input->plan, [...$this->grossRows, ...$this->notSubject]);
                $value = null === $severance || !\in_array($severance->base, [PayrollBase::ConventionalBreak, PayrollBase::MandatoryRetirement], true) ? BigDecimal::zero() : $severance->socialExempt->toDecimal();

                return ['value' => $value, 'unit' => $euros, 'origin' => 'Part de l’indemnité de rupture conventionnelle ou de mise à la retraite exclue de l’assiette des cotisations sociales : '.$euros->format($value).'.'];
            })(),
            PayrollBase::FixedTermGross => (function () use ($euros): array {
                if ($this->input->employee->isSeasonal()) {
                    return ['value' => BigDecimal::zero(), 'unit' => $euros, 'origin' => 'Contrat saisonnier : la contribution n’est pas due (article L6331-6 du code du travail).'];
                }
                $value = ContractType::FixedTerm === $this->input->employee->contractType ? $this->gross : BigDecimal::zero();

                return ['value' => $value, 'unit' => $euros, 'origin' => 'Salaire brut du mois d’un titulaire de contrat à durée déterminée : '.$euros->format($value).'. À retirer du bulletin d’un salarié que la loi en dispense : contrat saisonnier, contrat aidé (contrat d’accompagnement dans l’emploi), contrat de professionnalisation.'];
            })(),
            PayrollBase::OvertimeHours => ['value' => $this->overtimeHours, 'unit' => PayslipUnit::Hours, 'origin' => 'Heures supplémentaires du mois (les heures complémentaires n’y ouvrent pas droit) : '.PayslipUnit::Hours->format($this->overtimeHours).'.'.$this->structuralText],
            default => throw new \LogicException(\sprintf('Rubrique %s : une cotisation ne repose pas sur « %s ».', $spec->code, $spec->base->label())),
        };
    }

    /**
     * The part of the gross pay between two multiples of the monthly ceiling (social.ceiling_brackets);
     * with the year so far, the year's part less the part before this payslip.
     *
     * @return array{value: BigDecimal, unit: PayslipUnit, origin: string}
     */
    private function bracket(PayrollCeiling $ceiling): array
    {
        $euros = PayslipUnit::Euros;
        if (PayrollCeiling::None === $ceiling) {
            return ['value' => $this->gross, 'unit' => $euros, 'origin' => 'Salaire brut du mois : '.$euros->format($this->gross).'.'];
        }
        $from = $this->input->regulatory->decimal('social.ceiling_brackets', $ceiling->value, 'from');
        $to = $this->input->regulatory->decimal('social.ceiling_brackets', $ceiling->value, 'to');
        $before = $this->input->yearToDate;
        if ($before->isEmpty()) {
            $low = $from->multipliedBy($this->ceiling);
            $high = $to->multipliedBy($this->ceiling);

            return ['value' => self::part($this->gross, $this->ceiling, $from, $to), 'unit' => $euros, 'origin' => \sprintf(
                '%s. Part du brut (%s) entre %s et %s plafond%s mensuel%s (%s et %s ; %s).',
                $ceiling->label(),
                $euros->format($this->gross),
                FrenchFormat::number($from),
                FrenchFormat::number($to),
                $to->isGreaterThan(1) ? 's' : '',
                $to->isGreaterThan(1) ? 's' : '',
                $euros->format($low),
                $euros->format($high),
                $this->ceilingText,
            )];
        }
        $grossBefore = $before->gross->toDecimal();
        $ceilingBefore = $before->ceiling->toDecimal();
        $yearGross = $grossBefore->plus($this->gross);
        $yearCeiling = $ceilingBefore->plus($this->ceiling);
        $partBefore = self::part($grossBefore, $ceilingBefore, $from, $to);
        $yearPart = self::part($yearGross, $yearCeiling, $from, $to);

        return ['value' => $yearPart->minus($partBefore), 'unit' => $euros, 'origin' => \sprintf(
            '%s, régularisée sur l’année : part du brut de l’année (%s) entre %s et %s fois les plafonds de l’année (%s) = %s, moins la part des mois précédents (brut %s, plafonds %s) = %s ; %s pour ce mois (%s).',
            $ceiling->label(),
            $euros->format($yearGross),
            FrenchFormat::number($from),
            FrenchFormat::number($to),
            $euros->format($yearCeiling),
            $euros->format($yearPart),
            $euros->format($grossBefore),
            $euros->format($ceilingBefore),
            $euros->format($partBefore),
            $euros->format($yearPart->minus($partBefore)),
            $this->ceilingText,
        )];
    }

    /**
     * A contribution on the gross pay due only when the salary exceeds the ceiling (the CET), once there is a year
     * so far. Added by hand on a payslip it does not apply to, it keeps the month's base.
     */
    private function regularisesWholeYear(PayrollItemSpec $spec): bool
    {
        return SalaryCondition::AboveCeiling === $spec->salary && !$this->input->yearToDate->isEmpty() && ($this->aboveCeiling() || $this->givesBack($spec));
    }

    /**
     * Its base (step 9B.10b): what is due on the year's pay from the first euro - the bracket of the whole year while the
     * year's pay exceeds the year's ceilings, nothing otherwise -, less the base it was charged on by the earlier
     * payslips. The month the total passes the ceilings takes the earlier months too; the month it falls back under
     * them gives everything back. When the caller does not know what was charged: what was due before this month.
     *
     * @return array{value: BigDecimal, unit: PayslipUnit, origin: string}
     */
    private function wholeYear(PayrollItemSpec $spec): array
    {
        $euros = PayslipUnit::Euros;
        [$from, $to] = PayrollCeiling::None === $spec->ceiling ? [BigDecimal::zero(), null] : [
            $this->input->regulatory->decimal('social.ceiling_brackets', $spec->ceiling->value, 'from'),
            $this->input->regulatory->decimal('social.ceiling_brackets', $spec->ceiling->value, 'to'),
        ];
        $due = static fn (BigDecimal $gross, BigDecimal $ceiling): BigDecimal => match (true) {
            !$gross->isGreaterThan($ceiling) => BigDecimal::zero(),
            null === $to => $gross,
            default => self::part($gross, $ceiling, $from, $to),
        };
        $before = $this->input->yearToDate;
        $grossBefore = $before->gross->toDecimal();
        $ceilingBefore = $before->ceiling->toDecimal();
        $yearGross = $grossBefore->plus($this->gross);
        $yearCeiling = $ceilingBefore->plus($this->ceiling);
        $yearDue = $due($yearGross, $yearCeiling);
        $charged = $before->chargedOn($spec->code) ?? $due($grossBefore, $ceilingBefore);
        $value = $yearDue->minus($charged);

        return ['value' => $value, 'unit' => $euros, 'origin' => \sprintf(
            'Due sur toute la rémunération de l’année quand elle dépasse les plafonds de l’année, régularisée chaque mois : le brut de l’année (%s) %s les plafonds de l’année (%s), %s dus sur l’année, moins %s déjà retenus les mois précédents = %s (%s).',
            $euros->format($yearGross),
            $this->aboveCeiling() ? 'dépasse' : 'ne dépasse plus',
            $euros->format($yearCeiling),
            $euros->format($yearDue),
            $euros->format($charged),
            $euros->format($value),
            $this->ceilingText,
        )];
    }

    /** The part of a gross pay between from and to times a ceiling. */
    private static function part(BigDecimal $gross, BigDecimal $ceiling, BigDecimal $from, BigDecimal $to): BigDecimal
    {
        $low = $from->multipliedBy($ceiling);

        return $gross->isLessThan($low) ? BigDecimal::zero() : BigDecimal::min($gross, $to->multipliedBy($ceiling))->minus($low);
    }

    /**
     * The CSG and CRDS base: the gross pay less the abatement within that many ceilings, the rest
     * whole, rounded to the cent; plus the employer's provident and health shares, never abated.
     *
     * @return array{value: BigDecimal, unit: PayslipUnit, origin: string}
     */
    private function csgBase(): array
    {
        $euros = PayslipUnit::Euros;
        $percent = PayslipUnit::Percent;
        $apprentice = $this->apprentice;
        if (null !== $apprentice && !$apprentice->newRegime) {
            return ['value' => BigDecimal::zero(), 'unit' => $euros, 'origin' => $apprentice->explanation.' Contrat commencé avant le nouveau régime : ni CSG ni CRDS.'];
        }
        $salary = $this->gross->minus($this->severanceGross);
        $subject = null === $apprentice ? $salary : BigDecimal::max(BigDecimal::zero(), $salary->minus($apprentice->exempt->toDecimal()));
        $abatement = $this->input->regulatory->decimal('social.csg_abatement', 'rate');
        $limit = $this->input->regulatory->decimal('social.csg_abatement', 'limit_pss')->multipliedBy($this->ceiling);
        $kept = BigDecimal::of(100)->minus($abatement);
        $abated = BigDecimal::min($subject, $limit);
        $whole = $subject->minus($abated);
        $value = $percent->times($abated, $kept)->plus($whole);
        $shares = $this->providentShares();
        $text = $this->severanceGross->isZero() ? '' : \sprintf('Brut hors indemnité de rupture (sa CSG est à part, sans abattement) : %s − %s = %s ; ', $euros->format($this->gross), $euros->format($this->severanceGross), $euros->format($salary));
        $text .= null === $apprentice ? '' : \sprintf('%s Brut au-delà de la part exonérée : %s − %s = %s ; ', $apprentice->explanation, $euros->format($salary), $euros->format($apprentice->exempt->toDecimal()), $euros->format($subject));
        $text .= \sprintf('%s du brut (%s × %s, abattement de %s pour frais professionnels', $percent->format($kept), $euros->format($abated), $percent->format($kept), $percent->format($abatement));
        $text .= $whole->isPositive() ? \sprintf(' dans la limite de %s ; au-delà, %s entiers)', $euros->format($limit), $euros->format($whole)) : ')';

        return ['value' => $value->plus($shares), 'unit' => $euros, 'origin' => \sprintf('%s = %s, plus la part patronale de prévoyance et de complémentaire santé, sans abattement (%s) : %s.', $text, $euros->format($value), $euros->format($shares), $euros->format($value->plus($shares)))];
    }

    /** The employer's shares of the rubriques on the « complémentaire santé » and « prévoyance » lines. */
    private function providentShares(): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($this->done as $row) {
            if (PayslipLine::ComplementaryHealth === $row->line || PayslipLine::ComplementaryProvident === $row->line) {
                $total = $total->plus(($row->employerAmount ?? Money::zero())->toDecimal());
            }
        }

        return $total;
    }

    /**
     * One side of a contribution: its rate, the amount on the base (negative for a reduction), and
     * where the rate comes from. Null when the side has nothing to apply.
     *
     * @param array{value: BigDecimal, unit: PayslipUnit, origin: string}|null $base
     *
     * @return array{rate: ?BigDecimal, unit: ?PayslipUnit, amount: Money, origin: string, source: ?PayslipSource, notes: list<string>}|null
     */
    private function side(PayrollItemSpec $spec, PayrollRate $rate, ?array $base): ?array
    {
        $establishment = $this->input->establishment;
        $percent = PayslipUnit::Percent;
        $notes = [];
        $source = null;
        switch ($rate->getSource()) {
            case PayrollRateSource::None:
                return null;
            case PayrollRateSource::Amount:
                $amount = $rate->getAmount() ?? throw new \LogicException(\sprintf('Rubrique %s : un forfait sans montant.', $spec->code));

                return ['rate' => null, 'unit' => null, 'amount' => $spec->subtracts ? $amount->negated() : $amount, 'origin' => 'Forfait du dossier : '.FrenchFormat::amountInEuros($amount).'.', 'source' => null, 'notes' => []];
            case PayrollRateSource::Fixed:
                $value = BigDecimal::of((string) $rate->getPercent());
                $origin = 'Taux du dossier : '.$percent->format($value).'.';
                break;
            case PayrollRateSource::WorkAccident:
                $value = $establishment->workAccidentRate;
                $origin = 'Taux d’accident du travail notifié à l’établissement : '.$percent->format($value).'.';
                break;
            case PayrollRateSource::Mobility:
                if (null === $establishment->mobilityRate) {
                    return null;
                }
                $value = $establishment->mobilityRate;
                $origin = 'Taux de versement mobilité du territoire de l’établissement : '.$percent->format($value).'.';
                break;
            case PayrollRateSource::Agreement:
                $agreement = $this->input->agreement;
                $tranche = (string) $rate->getReferencePath();
                $scheme = $agreement?->provident();
                $whole = $scheme?->percentOf($tranche);
                $employee = $this->input->employee;
                if (null === $agreement || null === $scheme || null === $whole || !$scheme->isDueFor($employee->executive, $employee->hiredOn, $this->input->regulatory->day, $employee->leavesOn)) {
                    return null;
                }
                $key = $agreement->key(AgreementClauseType::Provident);
                $share = (string) $rate->getPercent();
                $written = $scheme->writtenPercent($rate === $spec->employerRate);
                $value = $written ?? $whole->multipliedBy($share)->dividedByExact(100)->strippedOfTrailingZeros();
                $source = PayslipSource::of($this->input->regulatory, $key, null === $written ? 'rates.'.$tranche : 'non_executives.rate');
                $of = \sprintf('%s : %s de la %s depuis le %s', $this->input->regulatory->value($key)->getLabel(), $percent->format($whole), ProvidentClause::TRANCHES[$tranche], FrenchFormat::date($source->effectiveFrom));
                $origin = $of.(null !== $written
                    ? \sprintf(', dont %s à la charge %s, selon la convention.', $percent->format($written), $rate === $spec->employerRate ? 'de l’employeur' : 'du salarié')
                    : \sprintf(', dont %s dans ce dossier = %s.', $percent->format(BigDecimal::of($share)), $percent->format($value)));
                break;
            case PayrollRateSource::Regulatory:
                $key = (string) $rate->getReferenceKey();
                $value = $this->input->regulatory->decimal($key, ...$rate->pathSegments());
                $source = PayslipSource::of($this->input->regulatory, $key, $rate->getReferencePath());
                $origin = $this->regulatoryOrigin($key, $rate->getReferencePath(), $value, null !== $base && PayslipUnit::Hours === $base['unit']);
                $reduced = $this->reducedRate($key, $rate->pathSegments());
                if (null !== $reduced) {
                    $notes[] = $reduced['note'];
                    if (null !== $reduced['rate']) {
                        $value = $reduced['rate'];
                        $origin = $reduced['origin'];
                    }
                }
                $branch = self::EXECUTIVES_MINIMUM === $key ? $this->employerBranchRate() : BigDecimal::zero();
                if ($branch->isPositive()) {
                    $left = $value->minus($branch)->strippedOfTrailingZeros();
                    if (!$left->isPositive()) {
                        return null;
                    }
                    $origin .= \sprintf(' La part de l’employeur dans la prévoyance de branche de la tranche 1 (%s) compte dans ce minimum : reste %s.', $percent->format($branch), $percent->format($left));
                    $value = $left;
                }
                if (PayrollBase::OvertimePay === $spec->base) {
                    $effective = $this->oldAgeEffectiveRate();
                    $notes[] = $effective['note'];
                    if ($effective['rate']->isLessThan($value)) {
                        $origin .= ' Taux appliqué : le taux effectif des cotisations salariales de vieillesse, '.$percent->format($effective['rate']).', inférieur.';
                        $value = $effective['rate'];
                    }
                }
                break;
            default:
                throw new \LogicException(\sprintf('Rubrique %s : « %s » ne donne pas le taux d’une cotisation.', $spec->code, $rate->getSource()->label()));
        }
        if (null === $base) {
            throw new \LogicException(\sprintf('Rubrique %s : un forfait n’a qu’un montant.', $spec->code));
        }
        $unit = PayslipUnit::Hours === $base['unit'] ? PayslipUnit::EurosPerHour : $percent;
        $amount = Money::euros($unit->times($base['value'], $value));

        return ['rate' => $value, 'unit' => $unit, 'amount' => $spec->subtracts ? $amount->negated() : $amount, 'origin' => $origin, 'source' => $source, 'notes' => $notes];
    }

    /** What the employer pays of the branch's provident scheme on tranche 1, in percent, as the payslip's lines say it. */
    private function employerBranchRate(): BigDecimal
    {
        $rate = BigDecimal::zero();
        foreach ($this->input->plan as $spec) {
            $side = $spec->employerRate;
            if (PayrollRate::readsShare($side->getSource(), $side->getReferenceKey()) && PayrollCeiling::Tranche1->value === $side->getReferencePath()) {
                $rate = $rate->plus(($this->done[$spec->code] ?? null)->employerRate ?? 0);
            }
        }

        return $rate;
    }

    private function regulatoryOrigin(string $key, ?string $path, BigDecimal $value, bool $perHour): string
    {
        $read = $this->input->regulatory->value($key);
        $shown = $perHour ? PayslipUnit::EurosPerHour->format($value).' par heure' : PayslipUnit::Percent->format($value);

        return \sprintf('%s : %s au %s (%s%s).', $read->getLabel(), $shown, FrenchFormat::date($this->input->regulatory->day), $key, null === $path ? '' : ' › '.str_replace('.', ' › ', $path));
    }

    /**
     * The reduced rate a regulatory value carries beside the rate read (2025's maladie and allocations
     * familiales): null when it carries none; otherwise the note saying which applies, and the
     * reduced rate when the gross pay does not exceed the threshold.
     *
     * @param list<int|string> $path
     *
     * @return array{rate: ?BigDecimal, origin: string, note: string}|null
     */
    private function reducedRate(string $key, array $path): ?array
    {
        if ([] === $path) {
            return null;
        }
        $leaf = (string) array_pop($path);
        $tree = $this->input->regulatory->value($key)->getTree();
        $reduced = RegulatoryTree::at($tree, [...$path, $leaf.'_reduced']);
        $threshold = RegulatoryTree::at($tree, [...$path, 'reduced_rate_threshold_smic']);
        if (\is_array($reduced) || \is_array($threshold) || !RegulatoryTree::isNumber($reduced) || !RegulatoryTree::isNumber($threshold)) {
            return null;
        }
        $rate = BigDecimal::of((string) $reduced);
        $times = BigDecimal::of((string) $threshold);
        $smic = $this->smic();
        $limit = $times->multipliedBy($smic->toDecimal());
        $euros = PayslipUnit::Euros;
        $percent = PayslipUnit::Percent;
        $applies = $this->gross->isLessThanOrEqualTo($limit);
        $note = \sprintf('Taux réduit de %s jusqu’à %s SMIC : %s × %s = %s ; brut %s, %s.', $percent->format($rate), FrenchFormat::number($times), FrenchFormat::number($times), FrenchFormat::amountInEuros($smic), $euros->format($limit->toScale(2, RoundingMode::HalfUp)), $euros->format($this->gross), $applies ? 'taux réduit' : 'taux plein');

        return ['rate' => $applies ? $rate : null, 'origin' => \sprintf('Taux réduit (%s › %s_reduced) : %s, le brut ne dépassant pas %s SMIC de référence.', $key, $leaf, $percent->format($rate), FrenchFormat::number($times)), 'note' => $note];
    }

    /**
     * The effective rate of the employee's old-age contributions (the retirement lines of the
     * payslip): their rates weighted by their bases over the gross pay - their sum when everything is
     * under the ceiling -, at four decimals.
     *
     * @return array{rate: BigDecimal, note: string}
     */
    private function oldAgeEffectiveRate(): array
    {
        $weighted = BigDecimal::zero();
        $codes = [];
        foreach ($this->done as $row) {
            $base = $row->employeeBaseOrBase();
            if (PayslipSection::Retirement !== $row->line?->section() || null === $row->employeeRate || null === $base) {
                continue;
            }
            $weighted = $weighted->plus($row->employeeRate->multipliedBy($base));
            $codes[] = $row->code;
        }
        $rate = $this->gross->isZero() ? BigDecimal::zero() : $weighted->dividedBy($this->gross, 4, RoundingMode::HalfUp)->strippedOfTrailingZeros();

        return ['rate' => $rate, 'note' => \sprintf('Taux effectif des cotisations salariales de vieillesse (rubriques %s) : Σ taux × base ÷ brut = %s.', implode(', ', $codes), PayslipUnit::Percent->format($rate))];
    }

    private function formula(): GeneralReductionFormula
    {
        return $this->formula ??= GeneralReductionFormula::for($this->input->regulatory);
    }

    private function smic(): Money
    {
        return $this->smic ??= $this->formula()->smic($this->input->employee->baseHours(), $this->fullTimeHours(), $this->premiumHours, $this->presence, $this->input->employee->forfaitDays);
    }

    /**
     * The month of a full time the SMIC of reference is measured against (D241-7 IV): the establishment's, or the legal one under
     * a collective time above it (step 9D.2) - what a contract has beyond it is overtime, counted apart.
     */
    private function fullTimeHours(): BigDecimal
    {
        return $this->input->agreement?->overtimeBands()?->legalMonthlyHours() ?? $this->input->establishment->monthlyHours;
    }

    private function generalReductionRow(PayrollItemSpec $spec): ?PayslipRow
    {
        $reduction = $this->formula()->regularised(Money::euros($this->gross), $this->smic(), $this->input->yearToDate, $this->input->establishment->headcount);
        if (null === $reduction || $reduction->amount->isZero()) {
            $this->reduction = $reduction;

            return null;
        }
        $this->reduction = $reduction;
        $coefficient = PayslipUnit::Coefficient;
        $regularised = !$this->input->yearToDate->isEmpty() || !$this->input->yearToDate->generalReduction->isZero();
        $formula = $regularised
            ? \sprintf('Part employeur : %s × %s = %s pour l’année, moins %s déjà faite = %s%s.', PayslipUnit::Euros->format($reduction->yearRemuneration->toDecimal()), $coefficient->format($reduction->coefficient), FrenchFormat::amountInEuros($reduction->yearAmount), FrenchFormat::amountInEuros($this->input->yearToDate->generalReduction), FrenchFormat::amountInEuros($reduction->amount->abs()), $reduction->amount->isNegative() ? ', réintégrée' : ', en déduction')
            : \sprintf('Part employeur : %s × %s = %s, en déduction.', PayslipUnit::Euros->format($this->gross), $coefficient->format($reduction->coefficient), FrenchFormat::amountInEuros($reduction->amount));

        return new PayslipRow(
            $spec->code,
            $spec->label,
            $spec->kind,
            $this->gross,
            PayslipUnit::Euros,
            null,
            null,
            Money::zero(),
            new PayslipExplanation(
                $formula,
                \sprintf('Rémunération brute du mois : %s. %s', PayslipUnit::Euros->format($this->gross), $this->formula()->smicExplanation($this->input->employee->baseHours(), $this->fullTimeHours(), $this->premiumHours, $this->presence, $reduction->smic, $this->input->employee->forfaitDays)),
                'Coefficient de la réduction générale du millésime : '.$coefficient->format($reduction->coefficient).($regularised ? ', calculé sur l’année.' : '.'),
                $reduction->source,
                $reduction->steps,
            ),
            $reduction->coefficient,
            $coefficient,
            $reduction->amount->negated(),
            $spec->line,
        );
    }
}
