<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayslipUnit;
use App\Service\Payroll\Agreement\AgreementSeniority;
use App\Service\Payroll\Agreement\AgreementSeverance;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * The indemnity of rupture of the last payslip (lot 4, steps 4.3e and 4.8a), pure: its amount and how much of it
 * the law exempts, read on the last payslip of the contract. One per exit, by its reason and what qualifies it:
 *
 * - **a dismissal** (not for a serious or gross misconduct, L1234-9): the legal indemnity (service-public F987,
 *   R1234-2, `social.severance.dismissal_legal`) - the reference salary times a quarter of a month a year up to ten
 *   years and a third beyond, the complete months of an incomplete year in proportion, rounded once to the cent.
 *   **The right needs eight months of seniority on the day the letter is sent** (the notification); **the amount
 *   counts the seniority to the end of the notice**, worked or not - the contract's last day, the day after it
 *   included;
 * - **a conventional termination** (L1237-13) and **a mise à la retraite** (L1237-7): the amount agreed, never below
 *   that legal amount;
 * - **a voluntary retirement** (L1237-9, D1237-1, `social.severance.retirement_departure`): months of the reference
 *   salary by completed years of seniority, wholly taxable and subject (service-public F13965);
 * - **the early termination of a fixed-term contract by the employer** (L1243-4,
 *   `social.end_of_contract.early_termination`): the damages, at least the salary until the term - the calendar
 *   days after the last day, each month's whole or at its daily rate (salary ÷ days, four decimals) -, wholly
 *   taxable and subject.
 *
 * The regime (`social.severance.exemption`):
 * - **income tax** (CGI art. 80 duodecies): the legal amount is exempt; above it, within the greater of twice the
 *   previous year's gross pay and half the indemnity, at most six PASS - five for a mise à la retraite. A
 *   conventional termination of an employee entitled to a pension is taxable whole (6°);
 * - **contributions** (CSS L242-1 II 7°): exempt within that limit and within two PASS - for the employee entitled
 *   to a pension too, « y compris lorsqu'elles sont imposables » -, nothing exempt above ten PASS. **The part
 *   subject joins the gross pay** (PayrollBase::SeveranceSubject), the exempt part is paid among the items not
 *   subject;
 * - **CSG and CRDS** (L136-1-1 III 5°), without abatement, on what exceeds the smaller of the legal amount and the
 *   part exempt from contributions; **the employer's specific contribution** (L137-12) of a conventional
 *   termination or a mise à la retraite on the part exempt from contributions.
 *
 * Under a collective agreement (step 9A.11, AgreementSeverance): a dismissal, a conventional termination and a mise
 * à la retraite stand on the higher of the legal indemnity and the agreement's (« le montant prévu par la convention
 * collective de branche [...] ou, à défaut, par la loi », CGI 80 duodecies, CSS L136-1-1 III 5°) - the amount paid
 * when none is agreed, the least an agreed one may be, the floor of every exemption above; a voluntary retirement
 * pays the higher of the two, the agreement's on its own salary when the clause names it (787: the last monthly
 * salary, lastMonthlySalary()). An agreement whose indemnity is by category (1486, step 9C.2) is read at the employee's; one
 * with its own reference salary multiplies that one (Severance::$conventionalReference), and the law's stays the floor in
 * euros. The explanation shows both calculations. An economic dismissal from an age on is raised by the clause (2216, step 9E.6),
 * the law's indemnity too for the categories the agreement sends back to it.
 */
final readonly class PayslipSeverance
{
    public const string LEGAL_KEY = 'social.severance.dismissal_legal';
    public const string EXEMPTION_KEY = 'social.severance.exemption';
    public const string RETIREMENT_KEY = 'social.severance.retirement_departure';
    public const string EARLY_TERMINATION_KEY = 'social.end_of_contract.early_termination';
    private const string ALONE = ' L’indemnité est saisie à la main et Peyra n’a calculé aucun montant légal : la CSG porte sur toute la somme. Un salaire de référence saisi dans les éléments du mois donne le montant légal, s’il y en a un, et la CSG ne porte plus que sur ce qui le dépasse.';
    private const string BESIDE = ' Les indemnités ajoutées à la main comptent avec celle que Peyra calcule.';

    /**
     * @param list<string> $notes
     * @param Money        $floor     the legal or conventional amount: the higher of the two under an agreement
     * @param ?string      $clauseKey the agreement's clause when its amount is the higher
     * @param ?Money       $salary    a voluntary retirement's: the monthly salary the months multiply (step 9B.10b)
     * @param ?BigDecimal  $months    the months, null when four decimals do not write them
     */
    private function __construct(
        public PayrollBase $base,
        public Money $legal,
        public Money $amount,
        public Money $taxExempt,
        public Money $socialExempt,
        public Money $csgBase,
        public string $legalText,
        public array $notes,
        public Money $floor,
        public ?string $clauseKey = null,
        public ?Money $salary = null,
        public ?BigDecimal $months = null,
        /** What the CSG's explanation adds when a line added by hand counts (together()). */
        public string $byHand = '',
        /** The part exempt from contributions that bears the employer's specific contribution, when not the whole of it (contributedPart()). */
        public ?Money $contributed = null,
    ) {
    }

    /**
     * The indemnity of the payslip, null when there is none: the contract ends this month for a reason that pays
     * one, and the month gives what it is calculated on.
     */
    public static function of(PayslipInput $input): ?self
    {
        $employee = $input->employee;
        $base = match ($employee->exitReason) {
            ExitReason::PersonalDismissal => true === $employee->exitGround?->isMisconduct() ? null : PayrollBase::Dismissal,
            ExitReason::EconomicDismissal => PayrollBase::Dismissal,
            ExitReason::ConventionalTermination => PayrollBase::ConventionalBreak,
            ExitReason::MandatoryRetirement => PayrollBase::MandatoryRetirement,
            ExitReason::Retirement => PayrollBase::RetirementDeparture,
            ExitReason::EarlyTermination => ExitGround::EmployerInitiative === $employee->exitGround ? PayrollBase::EarlyTerminationDamages : null,
            default => null,
        };
        if (null === $base || !self::endsThisMonth($input)) {
            return null;
        }
        if (PayrollBase::EarlyTerminationDamages === $base) {
            return self::damages($input);
        }
        $severance = $input->variables->severance;
        if (null === $severance) {
            return null;
        }
        if (PayrollBase::RetirementDeparture === $base) {
            return self::retirement($input, $severance);
        }

        $regulatory = $input->regulatory;
        [$legal, $legalText] = self::legal($input, $severance);
        [$floor, $legalText, $clauseKey] = self::agreementFloor($input, $base, $severance, $legal, $legalText);
        $named = null === $clauseKey ? 'légal' : 'conventionnel';
        $amount = $floor;
        $notes = [];
        if (PayrollBase::Dismissal !== $base && null !== $severance->agreed) {
            if ($severance->agreed->compareTo($floor) < 0) {
                throw new \InvalidArgumentException(\sprintf('L’indemnité %s (%s) ne peut être inférieure à l’indemnité %s de licenciement (%s).', PayrollBase::ConventionalBreak === $base ? 'de rupture conventionnelle' : 'de mise à la retraite', FrenchFormat::amountInEuros($severance->agreed), null === $clauseKey ? 'légale' : 'conventionnelle', FrenchFormat::amountInEuros($floor)));
            }
            $amount = $severance->agreed;
        }
        if ($amount->isZero()) {
            return null;
        }

        $pass = $regulatory->decimal('social.pss_annual');
        $times = static fn (string $leaf) => $regulatory->decimal(self::EXEMPTION_KEY, $leaf)->multipliedBy($pass);
        if ($amount->compareTo($floor) > 0 && null === $severance->previousYearGross) {
            throw new \InvalidArgumentException('Au-delà du montant '.$named.', l’exonération lit la rémunération brute de l’année civile précédant la rupture : saisissez-la.');
        }
        [$limit, $limitText] = self::taxLimit($input, $base, $amount, $floor, $severance->previousYearGross, $named);
        $pensioner = PayrollBase::ConventionalBreak === $base && $input->employee->pensionEntitled;
        if ($pensioner) {
            $taxExempt = Money::zero();
            $notes[] = 'Impôt sur le revenu : salarié en droit à une pension de retraite, l’indemnité de rupture conventionnelle est imposable en totalité (article 80 duodecies, 6°, du code général des impôts).';
        } else {
            $taxExempt = $limit;
            $notes[] = 'Impôt sur le revenu : '.$limitText.($amount->compareTo($floor) <= 0 ? '.' : ' exonérés.');
        }

        $fully = Money::euros($times('fully_subject_pss'));
        $social = Money::euros($times('social_pss'));
        if ($amount->compareTo($fully) > 0) {
            $socialExempt = Money::zero();
            $notes[] = \sprintf('Cotisations sociales : l’indemnité dépasse %s PASS (%s), elle y est soumise en totalité et entre dans le brut.', FrenchFormat::number($regulatory->decimal(self::EXEMPTION_KEY, 'fully_subject_pss')), FrenchFormat::amountInEuros($fully));
        } else {
            $socialExempt = $limit->compareTo($social) < 0 ? $limit : $social;
            $notes[] = \sprintf('Cotisations sociales : exonérée dans la limite %s et de %s PASS (%s) : %s exonérés%s.', $pensioner ? 'que l’exonération d’impôt aurait eue (le salarié en droit à pension compris, article L242-1 du code de la sécurité sociale)' : 'de l’exonération d’impôt', FrenchFormat::number($regulatory->decimal(self::EXEMPTION_KEY, 'social_pss')), FrenchFormat::amountInEuros($social), FrenchFormat::amountInEuros($socialExempt), $socialExempt->compareTo($amount) < 0 ? \sprintf(', %s soumis et ajoutés au brut', FrenchFormat::amountInEuros($amount->minus($socialExempt))) : '');
        }
        $kept = $floor->compareTo($socialExempt) < 0 ? $floor : $socialExempt;
        $csgBase = $amount->minus($kept);
        $notes[] = $csgBase->isZero()
            ? 'CSG et CRDS : l’indemnité ne dépasse pas le montant '.$named.', rien n’y est soumis.'
            : \sprintf('CSG et CRDS, sans abattement : sur ce qui dépasse le plus petit du montant %s et de la part exonérée de cotisations, %s − %s = %s.', $named, FrenchFormat::amountInEuros($amount), FrenchFormat::amountInEuros($kept), FrenchFormat::amountInEuros($csgBase));

        return new self($base, $legal, $amount, $taxExempt, $socialExempt, $csgBase, $legalText, $notes, $floor, $clauseKey);
    }

    /**
     * How much of an indemnity the income tax exempts (CGI art. 80 duodecies), and why: the whole of it up to the legal or
     * conventional amount; above, the greater of twice the previous year's gross pay and half the indemnity, capped, never
     * under that amount. Without the previous year's gross (a forced amount only, asPaid()), half the indemnity is what is sure.
     *
     * @return array{0: Money, 1: string}
     */
    private static function taxLimit(PayslipInput $input, PayrollBase $base, Money $amount, Money $floor, ?Money $previous, string $named): array
    {
        if ($amount->compareTo($floor) <= 0) {
            return [$amount, 'le montant '.$named.' est exonéré en totalité'];
        }
        $regulatory = $input->regulatory;
        $capLeaf = PayrollBase::MandatoryRetirement === $base ? 'mandatory_retirement_tax_pss' : 'tax_pss';
        $double = ($previous ?? Money::zero())->toDecimal()->multipliedBy($regulatory->decimal(self::EXEMPTION_KEY, 'tax_remuneration_times'));
        $half = $amount->toDecimal()->multipliedBy($regulatory->decimal(self::EXEMPTION_KEY, 'tax_indemnity_percent'))->dividedBy(100, 2, RoundingMode::HalfUp);
        $limit = Money::euros($double->isGreaterThan($half) ? $double : $half);
        $cap = Money::euros($regulatory->decimal(self::EXEMPTION_KEY, $capLeaf)->multipliedBy($regulatory->decimal('social.pss_annual')));
        $limit = $limit->compareTo($cap) > 0 ? $cap : $limit;
        $limit = $limit->compareTo($floor) < 0 ? $floor : $limit;
        $limit = $limit->compareTo($amount) < 0 ? $limit : $amount;

        return [$limit, \sprintf('au-delà du montant '.$named.', dans la limite du plus grand de %s × la rémunération brute de l’année précédente (%s) et de %s de l’indemnité (%s), au plus %s PASS (%s) : %s', FrenchFormat::number($regulatory->decimal(self::EXEMPTION_KEY, 'tax_remuneration_times')), null === $previous ? 'non saisie' : FrenchFormat::amountInEuros($previous), PayslipUnit::Percent->format($regulatory->decimal(self::EXEMPTION_KEY, 'tax_indemnity_percent')), FrenchFormat::amountInEuros(Money::euros($half)), FrenchFormat::number($regulatory->decimal(self::EXEMPTION_KEY, $capLeaf)), FrenchFormat::amountInEuros($cap), FrenchFormat::amountInEuros($limit))];
    }

    /**
     * of(), as the rows pay it: what is forced on the indemnity's lines - or a line taken off - is what the CSG, the income
     * tax and the employer's specific contribution stand on. Everything calculated, of() itself.
     *
     * - A voluntary retirement and the damages of a broken fixed-term contract are wholly subject and taxable (review 9B.R1).
     * - An indemnity partly exempt (step 12.1) is paid by two lines: the one not subject (3100, 3110, 3120) is the part kept
     *   out of the contributions, the subject one (1510) already is in the gross pay. The regime is read again on their
     *   total: income tax (CGI art. 80 duodecies) within taxLimit(), CSG and CRDS (CSS L136-1-1 III 5°) on what exceeds the
     *   smaller of the legal or conventional amount and the part exempt from contributions; the specific contribution
     *   (L137-12) follows that exempt part.
     *
     * A line of indemnity added by hand, beside the one calculated or alone (step 15.1, review 15.R): together().
     *
     * @param list<PayrollItemSpec> $plan
     * @param list<PayslipRow>      $rows the gross rows and, for an indemnity partly exempt, those not subject
     */
    public static function asPaid(PayslipInput $input, array $plan, array $rows): ?self
    {
        $severance = self::of($input);
        $paidOn = static function (PayrollBase $base) use ($plan, $rows): Money {
            $codes = array_map(static fn (PayrollItemSpec $spec): string => $spec->code, array_filter($plan, static fn (PayrollItemSpec $spec): bool => $base === $spec->base));

            return Money::sum(array_map(static fn (PayslipRow $row): Money => $row->employeeAmount, array_values(array_filter($rows, static fn (PayslipRow $row): bool => \in_array($row->code, $codes, true)))));
        };
        $own = match (true) {
            null === $severance => [],
            $severance->base->isSeveranceExempt() => [$severance->base, PayrollBase::SeveranceSubject],
            default => [$severance->base],
        };
        if (array_any(PayrollBase::cases(), static fn (PayrollBase $base): bool => ($base->isSeveranceExempt() || $base->isSeveranceGross()) && !\in_array($base, $own, true) && $paidOn($base)->isPositive())) {
            return self::together($input, $severance, $paidOn);
        }
        if (null === $severance) {
            return null;
        }
        if (\in_array($severance->base, [PayrollBase::RetirementDeparture, PayrollBase::EarlyTerminationDamages], true)) {
            $paid = $paidOn($severance->base);

            return $paid->equals($severance->amount) ? $severance : clone($severance, ['amount' => $paid, 'csgBase' => $paid]);
        }
        $byHand = array_filter($plan, static fn (PayrollItemSpec $spec): bool => \in_array($spec->base, [$severance->base, PayrollBase::SeveranceSubject], true) && (null !== $input->adjustments->forcing($spec->code) || $input->adjustments->removes($spec->code)));
        if ([] === $byHand) {
            return $severance;
        }
        $exempt = $paidOn($severance->base);
        $amount = $exempt->plus($paidOn(PayrollBase::SeveranceSubject));
        if ($exempt->equals($severance->socialExempt) && $amount->equals($severance->amount)) {
            return $severance;
        }
        $pensioner = PayrollBase::ConventionalBreak === $severance->base && $input->employee->pensionEntitled;
        $kept = $severance->floor->compareTo($exempt) < 0 ? $severance->floor : $exempt;

        return clone($severance, [
            'amount' => $amount,
            'taxExempt' => $pensioner ? Money::zero() : self::taxLimit($input, $severance->base, $amount, $severance->floor, $input->variables->severance?->previousYearGross, null === $severance->clauseKey ? 'légal' : 'conventionnel')[0],
            'socialExempt' => $exempt,
            'csgBase' => $amount->minus($kept),
        ]);
    }

    /**
     * The indemnities of the payslip when a line was added by hand (step 15.1, review 15.R): all of them read as one, as the law does
     * for a contract that ends. 1520 and 1530, and 1510 when nothing beside it is exempt, are wholly subject and taxable. What 3100, 3110
     * and 3120 pay, with 1510, follows asPaid() on the legal or conventional amount calculated - zero when none is: no reference salary
     * typed, nothing due, no exit on the fiche. The CSG then stands on the whole, the income tax exempts what taxLimit() gives.
     *
     * @param ?self                        $severance what is calculated, null for nothing
     * @param \Closure(PayrollBase): Money $paidOn    what the payslip pays on the lines of a base
     */
    private static function together(PayslipInput $input, ?self $severance, \Closure $paidOn): self
    {
        $zero = Money::zero();
        $whole = $paidOn(PayrollBase::RetirementDeparture)->plus($paidOn(PayrollBase::EarlyTerminationDamages));
        $partly = true === $severance?->base->isSeveranceExempt() ? $severance : null;
        $exempt = $contributed = $zero;
        $base = $partly?->base;
        foreach ([PayrollBase::Dismissal, PayrollBase::ConventionalBreak, PayrollBase::MandatoryRetirement] as $kind) {
            $paid = $paidOn($kind);
            if ($paid->isPositive()) {
                $base ??= $kind;
                $exempt = $exempt->plus($paid);
                $contributed = PayrollBase::Dismissal === $kind ? $contributed : $contributed->plus($paid);
            }
        }
        $subject = $paidOn(PayrollBase::SeveranceSubject);
        if (null === $base) {
            $whole = $whole->plus($subject);

            return new self($severance->base ?? PayrollBase::RetirementDeparture, $severance->legal ?? $zero, $whole, $zero, $zero, $whole, '', [], $whole, byHand: null === $severance ? '' : self::BESIDE);
        }
        $floor = $partly->floor ?? $zero;
        $indemnity = $exempt->plus($subject);
        $pensioner = PayrollBase::ConventionalBreak === $base && $input->employee->pensionEntitled;
        $amount = $indemnity->plus($whole);

        return new self(
            $base,
            $partly->legal ?? $zero,
            $amount,
            $pensioner ? $zero : self::taxLimit($input, $base, $indemnity, $floor, $input->variables->severance?->previousYearGross, null === $partly?->clauseKey ? 'légal' : 'conventionnel')[0],
            $exempt,
            $amount->minus($floor->compareTo($exempt) < 0 ? $floor : $exempt),
            '',
            [],
            $floor,
            byHand: null === $severance ? self::ALONE : self::BESIDE,
            contributed: $contributed,
        );
    }

    /** The part the employer's specific contribution stands on (L137-12): what a conventional termination or a mise à la retraite pays out of the contributions. */
    public function contributedPart(): Money
    {
        return $this->contributed ?? (\in_array($this->base, [PayrollBase::ConventionalBreak, PayrollBase::MandatoryRetirement], true) ? $this->socialExempt : Money::zero());
    }

    /** The source an explanation cites: the agreement's clause when its amount is the higher, the law's otherwise. */
    public function sourceIn(PayslipInput $input): PayslipSource
    {
        return null === $this->clauseKey ? self::source($input, $this->base) : PayslipSource::of($input->regulatory, $this->clauseKey, null);
    }

    /** The part subject to contributions, paid in the gross pay. */
    public function subjectPart(): Money
    {
        return $this->amount->minus($this->socialExempt);
    }

    /** The part subject to income tax. */
    public function taxablePart(): Money
    {
        return $this->amount->minus($this->taxExempt);
    }

    /** The source of what the explanation reads. */
    public static function source(PayslipInput $input, PayrollBase $base): PayslipSource
    {
        return match ($base) {
            PayrollBase::RetirementDeparture => PayslipSource::of($input->regulatory, self::RETIREMENT_KEY, null),
            PayrollBase::EarlyTerminationDamages => PayslipSource::of($input->regulatory, self::EARLY_TERMINATION_KEY, null),
            default => PayslipSource::of($input->regulatory, self::EXEMPTION_KEY, null),
        };
    }

    /** The contract's last day falls in the payslip's month. */
    public static function endsThisMonth(PayslipInput $input): bool
    {
        $leaves = $input->employee->leavesOn?->setTime(0, 0);
        $month = PayslipMonth::of($input);

        return null !== $leaves && $leaves >= $month->first && $leaves <= $month->last;
    }

    /** A voluntary retirement: the legal months of salary, wholly subject and taxable. */
    private static function retirement(PayslipInput $input, Severance $severance): ?self
    {
        $regulatory = $input->regulatory;
        $employee = $input->employee;
        $hired = $employee->hiredOn ?? throw new \LogicException('A retirement indemnity needs the day of hire.');
        $last = $employee->leavesOn ?? throw new \LogicException('A retirement indemnity needs the last day of the contract.');
        $years = $hired->setTime(0, 0)->diff($last->setTime(0, 0)->modify('+1 day'))->y;
        $months = BigDecimal::zero();
        $from = null;
        $steps = $regulatory->value(self::RETIREMENT_KEY)->getTree();
        foreach (\is_array($steps) ? array_keys($steps) : [] as $index) {
            $threshold = $regulatory->integer(self::RETIREMENT_KEY, $index, 'from_years');
            if ($years >= $threshold) {
                $months = $regulatory->decimal(self::RETIREMENT_KEY, $index, 'months');
                $from = $threshold;
            }
        }
        $legal = Money::euros($severance->referenceSalary->toDecimal()->multipliedBy($months)->toScale(2, RoundingMode::HalfUp));
        $text = null === $from
            ? \sprintf('Indemnité légale de départ à la retraite : ancienneté du %s au lendemain du %s de %d ans, aucune.', FrenchFormat::date($hired), FrenchFormat::date($last), $years)
            : \sprintf('Indemnité légale de départ à la retraite : %s × %s mois = %s (ancienneté du %s au lendemain du %s : %d ans ; %s mois de salaire à partir de %d ans).', FrenchFormat::amountInEuros($severance->referenceSalary), FrenchFormat::number($months), FrenchFormat::amountInEuros($legal), FrenchFormat::date($hired), FrenchFormat::date($last), $years, FrenchFormat::number($months), $from);
        $amount = $legal;
        $clauseKey = null;
        $salary = $severance->referenceSalary;
        $clause = $input->agreement?->retirementIndemnity();
        if (null !== $input->agreement && null !== $clause && !$clause->appliesTo($input->agreementCategory)) {
            $text .= null === $input->agreementCategory ? \sprintf(' La convention collective (IDCC %s) a une indemnité propre à certaines catégories : sans niveau sur la fiche du salarié, seule la légale est calculée.', $input->agreement->idcc) : '';
            $clause = null;
        }
        if (null !== $input->agreement && null !== $clause && [] !== $clause->departureByCategory && null === $input->agreementCategory) {
            $text .= \sprintf(' La convention collective (IDCC %s) a une allocation par catégorie : sans niveau sur la fiche du salarié, seule la légale est calculée.', $input->agreement->idcc);
            $clause = null;
        }
        [$reference, $base] = match (true) {
            true === $clause?->isOnLastSalary() => self::lastMonthlySalary($input),
            null !== $clause?->departureReference => AgreementSeverance::reference($clause->departureReference, $severance->referenceSalary, $severance->conventionalReference),
            default => [$severance->referenceSalary, ''],
        };
        $agreement = null === $input->agreement || null === $clause ? null : AgreementSeverance::departure($clause, $input->agreement->idcc, $years, $reference, $base, $input->agreementCategory);
        if (null !== $input->agreement && null !== $clause && null !== $agreement) {
            $wins = AgreementSeverance::agreementWins($clause->rule, $legal, $agreement['amount']);
            $text .= ' '.$agreement['text'].' '.AgreementSeverance::choice($wins, $legal, $agreement['amount']);
            if ($wins) {
                $amount = $agreement['amount'];
                $salary = $reference;
                $months = self::written($agreement['months']);
                $clauseKey = $input->agreement->key(AgreementClauseType::RetirementIndemnity);
            }
        }
        if ($amount->isZero()) {
            return null;
        }

        return new self(PayrollBase::RetirementDeparture, $legal, $amount, Money::zero(), Money::zero(), $amount, $text, [
            'Impôt sur le revenu : imposable en totalité (départ volontaire hors plan de sauvegarde de l’emploi).',
            'Cotisations sociales : soumise en totalité, elle entre dans le brut.',
            \sprintf('CSG et CRDS, sans abattement : sur l’indemnité entière, %s.', FrenchFormat::amountInEuros($amount)),
        ], $amount, $clauseKey, $salary, $months);
    }

    /** A number of months as a payslip line's rate writes it, null when it takes more than four decimals (a third). */
    private static function written(BigRational $months): ?BigDecimal
    {
        $written = $months->toScale(4, RoundingMode::Down)->strippedOfTrailingZeros();

        return $months->isEqualTo($written) ? $written : null;
    }

    /**
     * The last monthly gross salary of the contract (787, art. 6.2.4.1, step 9B.3): the contract's salary and the
     * seniority bonuses of a whole month, never the compensatory leave. Peyra knows no bonus paid by the year, the half-year
     * or the quarter, whose monthly share the text adds: the explanation says so.
     *
     * @return array{0: Money, 1: string}
     */
    private static function lastMonthlySalary(PayslipInput $input): array
    {
        $employee = $input->employee;
        $salary = $employee->baseSalary;
        $parts = ['salaire de base '.FrenchFormat::amountInEuros($salary)];
        if ($employee->structuralPay->isPositive()) {
            $parts[] = 'heures supplémentaires structurelles '.FrenchFormat::amountInEuros($employee->structuralPay);
        }
        if ($employee->breakPay->isPositive()) {
            $parts[] = 'temps de pause '.FrenchFormat::amountInEuros($employee->breakPay);
        }
        $company = $input->variables->rate(AgreementSeniority::COMPANY_BONUS);
        $companyBonus = null === $company ? Money::zero() : Money::euros(PayslipUnit::Percent->times($salary->toDecimal(), $company));
        if ($companyBonus->isPositive()) {
            $parts[] = 'prime d’ancienneté de l’entreprise '.FrenchFormat::amountInEuros($companyBonus);
        }
        $conventional = AgreementSeniorityBonus::wholeMonth($input, $companyBonus)->due ?? Money::zero();
        if ($conventional->isPositive()) {
            $parts[] = 'prime d’ancienneté conventionnelle '.FrenchFormat::amountInEuros($conventional);
        }

        return [
            $employee->monthlySalary()->plus($companyBonus)->plus($conventional),
            \sprintf('dernier salaire mensuel brut : %s, sans l’indemnité compensatrice de congés payés ; une prime annuelle, semestrielle ou trimestrielle s’y ajouterait pour sa part mensuelle : forcez alors le montant', implode(' + ', $parts)),
        ];
    }

    /**
     * Under an agreement, what a dismissal, a conventional termination or a mise à la retraite stands on: the higher
     * of the legal dismissal indemnity and the agreement's (the dismissal clause, at the employee's category when it has one
     * for each; a mise à la retraite by its retirement clause's form, `legal_dismissal` the law's itself,
     * `conventional_dismissal` the dismissal clause too), the law's on a tie - with both calculations
     * added to the explanation, and the clause's key when the agreement's is the higher. Without one: the law's.
     *
     * @return array{0: Money, 1: string, 2: ?string}
     */
    private static function agreementFloor(PayslipInput $input, PayrollBase $base, Severance $severance, Money $legal, string $legalText): array
    {
        $agreement = $input->agreement;
        if (null === $agreement) {
            return [$legal, $legalText, null];
        }
        if (PayrollBase::MandatoryRetirement === $base) {
            $retirement = $agreement->retirementIndemnity();
            if (false === $retirement?->appliesTo($input->agreementCategory)) {
                return [$legal, $legalText, null];
            }
            if (AgreementSeverance::LEGAL_DISMISSAL === $retirement?->mandatoryForm) {
                return [$legal, $legalText.\sprintf(' Indemnité conventionnelle de mise à la retraite (IDCC %s) : l’indemnité légale de licenciement, %s.', $agreement->idcc, FrenchFormat::amountInEuros($legal)), null];
            }
            if (AgreementSeverance::CONVENTIONAL_DISMISSAL !== $retirement?->mandatoryForm) {
                return [$legal, $legalText, null];
            }
            $legalText .= \sprintf(' Mise à la retraite (IDCC %s) : au moins l’indemnité conventionnelle de licenciement.', $agreement->idcc);
        }
        $clause = $agreement->dismissalIndemnity();
        if (null === $clause) {
            return [$legal, $legalText, null];
        }
        $terms = $clause->of($input->agreementCategory);
        if (null === $terms) {
            return [$legal, $legalText.\sprintf(' La convention collective (IDCC %s) a une indemnité par catégorie : sans niveau sur la fiche du salarié, seule la légale est calculée.', $agreement->idcc), null];
        }
        $employee = $input->employee;
        $extra = AgreementSeverance::economicExtra($terms, $employee->exitReason, $employee->bornOn, $employee->notifiedOn ?? $employee->leavesOn);
        $raise = static fn (Money $amount): array => null === $extra || null === $employee->bornOn ? ['amount' => $amount, 'text' => ''] : AgreementSeverance::raised($amount, $extra, $employee->bornOn->diff($employee->notifiedOn ?? $employee->leavesOn ?? $employee->bornOn)->y);
        if ($terms->legal) {
            $raised = $raise($legal);
            $text = $legalText.\sprintf(' La convention collective (IDCC %s) renvoie à l’indemnité légale.', $agreement->idcc);

            return $raised['amount']->compareTo($legal) > 0 ? [$raised['amount'], $text.' '.$raised['text'], $agreement->key(AgreementClauseType::DismissalIndemnity)] : [$legal, $text, null];
        }
        $hired = $employee->hiredOn ?? throw new \LogicException('A severance indemnity needs the day of hire.');
        $last = $employee->leavesOn ?? throw new \LogicException('A severance indemnity needs the last day of the contract.');
        $atNotice = $hired->setTime(0, 0)->diff(($employee->notifiedOn ?? $last)->setTime(0, 0));
        $atEnd = $hired->setTime(0, 0)->diff($last->setTime(0, 0)->modify('+1 day'));
        [$reference, $of] = AgreementSeverance::reference($terms->reference, $severance->referenceSalary, $severance->conventionalReference);
        $conventional = AgreementSeverance::dismissal($terms, $agreement->idcc, $atNotice->y * 12 + $atNotice->m, $atEnd->y * 12 + $atEnd->m, $reference, $of);
        $raised = $raise($conventional['amount']);
        $conventional = ['amount' => $raised['amount'], 'text' => trim($conventional['text'].' '.$raised['text'])];
        $wins = AgreementSeverance::agreementWins($clause->rule, $legal, $conventional['amount']);
        $text = $legalText.' '.$conventional['text'].' '.AgreementSeverance::choice($wins, $legal, $conventional['amount']);

        return $wins ? [$conventional['amount'], $text, $agreement->key(AgreementClauseType::DismissalIndemnity)] : [$legal, $text, null];
    }

    /**
     * The damages of a fixed-term contract broken early by the employer: the salary from the day after the last
     * day to the term, each month whole or at its calendar days.
     */
    private static function damages(PayslipInput $input): ?self
    {
        $employee = $input->employee;
        $last = $employee->leavesOn?->setTime(0, 0) ?? throw new \LogicException('Damages need the last day of the contract.');
        $term = $employee->contractEndsOn?->setTime(0, 0);
        if (null === $term || $term <= $last) {
            return null;
        }
        $salary = $employee->monthlySalary();
        $total = Money::zero();
        $parts = [];
        $day = $last->modify('+1 day');
        while ($day <= $term) {
            $first = $day->modify('first day of this month');
            $end = $day->modify('last day of this month');
            $to = $term < $end ? $term : $end;
            $days = (int) $day->diff($to)->days + 1;
            $inMonth = (int) $end->format('j');
            if ($days === $inMonth) {
                $part = $salary;
                $parts[] = \sprintf('%s : mois entier, %s', $first->format('m/Y'), FrenchFormat::amountInEuros($salary));
            } else {
                $daily = $salary->toDecimal()->dividedBy($inMonth, 4, RoundingMode::HalfUp);
                $part = Money::euros(PayslipUnit::EurosPerUnit->times(BigDecimal::of($days), $daily));
                $parts[] = \sprintf('%s : %d jours × %s = %s', $first->format('m/Y'), $days, PayslipUnit::EurosPerUnit->format($daily), FrenchFormat::amountInEuros($part));
            }
            $total = $total->plus($part);
            $day = $end->modify('+1 day');
        }
        $text = \sprintf('Dommages-intérêts au moins égaux aux rémunérations jusqu’au terme du %s, du %s : %s ; total %s (salaire du contrat %s, jours calendaires).', FrenchFormat::date($term), FrenchFormat::date($last->modify('+1 day')), implode(' ; ', $parts), FrenchFormat::amountInEuros($total), FrenchFormat::amountInEuros($salary));

        return new self(PayrollBase::EarlyTerminationDamages, $total, $total, Money::zero(), Money::zero(), $total, $text, [
            'Impôt sur le revenu : imposables (ils ne figurent pas à l’article 80 duodecies du code général des impôts).',
            'Cotisations sociales : soumis en totalité, ils entrent dans le brut.',
            \sprintf('CSG et CRDS, sans abattement : sur les dommages-intérêts entiers, %s.', FrenchFormat::amountInEuros($total)),
            'L’indemnité de fin de contrat reste due, en plus.',
        ], $total);
    }

    /**
     * The legal dismissal indemnity and how it was found: the right on the seniority at the notification, the
     * amount on the seniority at the end of the notice (the contract's last day).
     *
     * @return array{0: Money, 1: string}
     */
    private static function legal(PayslipInput $input, Severance $severance): array
    {
        $regulatory = $input->regulatory;
        $employee = $input->employee;
        $hired = $employee->hiredOn ?? throw new \LogicException('A severance indemnity needs the day of hire.');
        $last = $employee->leavesOn ?? throw new \LogicException('A severance indemnity needs the last day of the contract.');
        $notified = $employee->notifiedOn ?? $last;
        $minimum = $regulatory->integer(self::LEGAL_KEY, 'min_seniority_months');
        $atNotice = $hired->setTime(0, 0)->diff($notified->setTime(0, 0));
        if ($atNotice->y * 12 + $atNotice->m < $minimum) {
            return [Money::zero(), \sprintf('Ancienneté du %s à la notification du %s : %s, moins de %d mois : pas d’indemnité légale.', FrenchFormat::date($hired), FrenchFormat::date($notified), self::seniority($atNotice), $minimum)];
        }
        $span = $hired->setTime(0, 0)->diff($last->setTime(0, 0)->modify('+1 day'));
        $months = $span->y * 12 + $span->m;
        $reference = $severance->referenceSalary;
        $threshold = $regulatory->integer(self::LEGAL_KEY, 'threshold_years') * 12;
        $first = BigRational::ofFraction($regulatory->integer(self::LEGAL_KEY, 'first_numerator'), $regulatory->integer(self::LEGAL_KEY, 'first_denominator'));
        $beyond = BigRational::ofFraction($regulatory->integer(self::LEGAL_KEY, 'beyond_numerator'), $regulatory->integer(self::LEGAL_KEY, 'beyond_denominator'));
        $within = min($months, $threshold);
        $above = max(0, $months - $threshold);
        $total = $reference->toDecimal()->toBigRational()->multipliedBy($first->multipliedBy($within)->plus($beyond->multipliedBy($above))->dividedBy(12));
        $legal = Money::euros($total->toScale(2, RoundingMode::HalfUp));
        $fraction = static fn (BigRational $f): string => $f->getNumerator().'/'.$f->getDenominator();
        $text = \sprintf('%s × %s × %s ÷ 12', FrenchFormat::amountInEuros($reference), $fraction($first), FrenchFormat::number($within).' mois');
        if ($above > 0) {
            $text .= \sprintf(' + %s × %s × %s ÷ 12', FrenchFormat::amountInEuros($reference), $fraction($beyond), FrenchFormat::number($above).' mois');
        }

        return [$legal, \sprintf('Indemnité légale de licenciement : %s = %s (droit ouvert : %s d’ancienneté à la notification du %s, au moins %d mois ; montant sur l’ancienneté à la fin du préavis, du %s au lendemain du %s : %s ; %s de mois de salaire par année jusqu’à %d ans, %s au-delà, les mois complets au prorata).', $text, FrenchFormat::amountInEuros($legal), self::seniority($atNotice), FrenchFormat::date($notified), $minimum, FrenchFormat::date($hired), FrenchFormat::date($last), self::seniority($span), $fraction($first), $threshold / 12, $fraction($beyond))];
    }

    private static function seniority(\DateInterval $span): string
    {
        return \sprintf('%d an%s %d mois', $span->y, $span->y > 1 ? 's' : '', $span->m);
    }
}
