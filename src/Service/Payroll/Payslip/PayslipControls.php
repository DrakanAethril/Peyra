<?php

declare(strict_types=1);

namespace App\Service\Payroll\Payslip;

use App\Service\Payroll\Agreement\AgreementAnnualMinimum;
use App\Service\Payroll\Agreement\AgreementMinimum;
use App\Service\Payroll\Engine\GeneralReduction;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The « Contrôles » card of a calculated payslip (maquette 4; design-ux.md § 4.7, point 3; review 4.7),
 * pure: the salary against its legal minimum - the SMIC, or for an apprentice the share of the SMIC (from 21,
 * of the higher of the SMIC and the conventional minimum of the job aimed at) their age and year of contract
 * give -, against the conventional minimum of the employee's level when the dossier applies a collective
 * agreement (step 9A.4, « le SMIC s'applique » when that minimum is the lower) and, on the last payslip of the
 * year or of the contract, against an annual one (787, step 9B.2), the gross against the
 * month's ceiling, the general reduction the tool calculated, and the values forced by hand that differ
 * from the tool's calculation. A salary under a minimum and a forced value are faults: they stop the
 * validation at level B (Assistance::blocksPayslipControls()) and are signalled elsewhere; the general
 * reduction is to check (the maquette's « à justifier »), the ceiling informs.
 */
final readonly class PayslipControls
{
    public const string PASSED = 'passed';
    /** Right, but for the student to check: the general reduction the tool calculated. */
    public const string TO_CHECK = 'check';
    public const string FAULT = 'fault';

    /** @param list<array{tone: string, text: string}> $items in the card's order */
    private function __construct(public array $items, /** The conventional minimum of the employee's level could not be checked: said beside « aucun défaut ». */ public bool $minimumUnchecked = false)
    {
    }

    /**
     * @param ?Money $apprenticeMinimum the monthly minimum of an apprentice (apprenticeMinimum()), null for anybody else
     * @param int    $gaps              the cells forced by hand that differ from the tool's calculation (PayslipEntryCheck::gaps())
     * @param ?AgreementMinimum $agreementMinimum the conventional minimum of the employee's level, null without an agreement, a level or for an apprentice
     * @param ?AgreementAnnualMinimum $annualMinimum the year's check of an annual conventional minimum, null but on the last payslip of the year or of the contract
     * @param array{fault: bool, text: string}|null $overtime the check of the month's overtime against the convention's bands (AgreementOvertime::control(), step 9B.5b), null without
     * @param list<array{fault: bool, text: string}> $modality the conditions of the terms' modality of the working time (AgreementModalityCheck, step 9C.1)
     * @param array{fault: bool, text: string}|null $apprentice an apprentice's salary against the agreement's own share (AgreementApprenticePay, step 9C.5), beside the law's, which stays the floor
     * @param list<array{fault: bool, text: string}> $schemes the employer's shares of the branch's schemes (AgreementSchemes, step 9C.3)
     * @param ?string $uncheckedMinimum why the conventional minimum could not be checked (AgreementReclassification, step 12.1): to check, never a fault; null when it was, or without an agreement
     * @param ?string $newContractYear what an apprentice's salary lacks from the anniversary of the contract inside the month (step 12.1): to check, never a fault; null when it lacks nothing
     * @param list<string> $severance what the fiche cannot say of an indemnity (step 9E.6): the exceptions to the raise of an economic dismissal, the status of executive lost not long ago; to check, never a fault
     * @param ?string $bonusAbsences the year's absences the annual bonus lacks (AnnualBonusProposal::control()): to check, never a fault; null when it lacks none
     * @param array{found: bool, text: string}|null $meals the meals the agreement owes (MealProposal::control(), step 9D.3): to check when the payslip has none; null when it owes none
     */
    public static function of(
        BigDecimal $hourlyRate,
        Money $baseSalary,
        BigDecimal $smicHourly,
        ?Money $apprenticeMinimum,
        Money $gross,
        BigDecimal $ceiling,
        ?GeneralReduction $reduction,
        int $gaps,
        ?AgreementMinimum $agreementMinimum = null,
        ?AgreementAnnualMinimum $annualMinimum = null,
        ?array $overtime = null,
        array $modality = [],
        array $schemes = [],
        ?array $apprentice = null,
        ?string $uncheckedMinimum = null,
        ?string $newContractYear = null,
        ?array $meals = null,
        array $severance = [],
        ?string $bonusAbsences = null,
    ): self {
        $items = array_map(static fn (string $text): array => ['tone' => self::TO_CHECK, 'text' => $text], $severance);
        if (null !== $apprenticeMinimum) {
            $legal = self::apprenticeLegal($baseSalary, $apprenticeMinimum);
            $items[] = ['tone' => $legal['fault'] ? self::FAULT : self::PASSED, 'text' => $legal['text']];
        } else {
            // The SMIC is published to the cent, its monthly amount for 151 2/3 hours: 1 823,03 € ÷ 151,67 h gives
            // 12,0197 €, which is the SMIC of 12,02 € and not under it. The rate is compared once rounded to the cent.
            $items[] = $hourlyRate->toScale(2, RoundingMode::HalfUp)->compareTo($smicHourly) >= 0
                ? ['tone' => self::PASSED, 'text' => \sprintf('Salaire horaire de %s € au moins égal au SMIC (%s €)', FrenchFormat::unitAmount($hourlyRate), FrenchFormat::unitAmount($smicHourly))]
                : ['tone' => self::FAULT, 'text' => \sprintf('Salaire horaire de %s € sous le SMIC (%s €) : à revoir dans la fiche du salarié', FrenchFormat::unitAmount($hourlyRate), FrenchFormat::unitAmount($smicHourly))];
        }
        if (null !== $agreementMinimum) {
            // What the base salary is compared with: the structural overtime at its rate (1979), or the paid break (2216).
            [$passedWith, $faultWith] = match (true) {
                null !== $agreementMinimum->structuralHours => [', heures structurelles comptées au taux de base,', 'avec les heures structurelles au taux de base'],
                null !== $agreementMinimum->break => [' et temps de pause', 'avec le temps de pause'],
                default => ['', ''],
            };
            $items[] = match (true) {
                null !== $agreementMinimum->forfaitDays => $agreementMinimum->isMetBy($baseSalary)
                    ? ['tone' => self::PASSED, 'text' => \sprintf('Salaire de base au moins égal au douzième du minimum annuel d’un forfait de %d jours au niveau %s (%s)', $agreementMinimum->forfaitDays, $agreementMinimum->level, $agreementMinimum->amountText())]
                    : ['tone' => self::TO_CHECK, 'text' => \sprintf('Salaire de base de %s sous le douzième du minimum annuel d’un forfait de %d jours au niveau %s (%s) : ce minimum compte tous les éléments de salaire, il est contrôlé au dernier bulletin de l’année', FrenchFormat::amountInEuros($baseSalary), $agreementMinimum->forfaitDays, $agreementMinimum->level, $agreementMinimum->amountText())],
                $agreementMinimum->smicApplies => ['tone' => self::PASSED, 'text' => \sprintf('Minimum conventionnel du niveau %s (%s) sous le SMIC : le SMIC s’applique', $agreementMinimum->levelText(), $agreementMinimum->amountText())],
                $agreementMinimum->isMetBy($baseSalary) => ['tone' => self::PASSED, 'text' => \sprintf('Salaire de base%s au moins égal au minimum conventionnel du niveau %s (%s)', $passedWith, $agreementMinimum->levelText(), $agreementMinimum->amountText())],
                default => ['tone' => self::FAULT, 'text' => \sprintf('Salaire de base de %s%s sous le minimum conventionnel du niveau %s (%s) : à revoir dans la fiche du salarié', FrenchFormat::amountInEuros($baseSalary), '' === $faultWith ? '' : \sprintf(', soit %s %s,', FrenchFormat::amountInEuros($agreementMinimum->counted($baseSalary)), $faultWith), $agreementMinimum->levelText(), $agreementMinimum->amountText())],
            };
        }
        if (null !== $uncheckedMinimum) {
            $items[] = ['tone' => self::TO_CHECK, 'text' => $uncheckedMinimum];
        }
        foreach ([...(null === $apprentice ? [] : [$apprentice]), ...$modality] as $check) {
            $items[] = ['tone' => $check['fault'] ? self::FAULT : self::PASSED, 'text' => $check['text']];
        }
        if (null !== $newContractYear) {
            $items[] = ['tone' => self::TO_CHECK, 'text' => $newContractYear];
        }
        if (null !== $annualMinimum) {
            $period = \sprintf('du %s au %s', FrenchFormat::date($annualMinimum->from), FrenchFormat::date($annualMinimum->to));
            $short = FrenchFormat::amountInEuros($annualMinimum->minimum->minus($annualMinimum->pay()));
            $forfait = \sprintf('un forfait de %d jours au niveau %s (%s)', $annualMinimum->forfaitDays, $annualMinimum->level, FrenchFormat::amountInEuros($annualMinimum->minimum));
            $items[] = null !== $annualMinimum->forfaitDays ? match (true) {
                $annualMinimum->isMet() => ['tone' => self::PASSED, 'text' => \sprintf('Salaire %s, primes comprises (%s), au moins égal au minimum annuel d’%s', $period, FrenchFormat::amountInEuros($annualMinimum->pay()), $forfait)],
                null === $annualMinimum->otherPay => ['tone' => self::TO_CHECK, 'text' => \sprintf('Salaire de base %s de %s sous le minimum annuel d’%s : les primes de l’année doivent apporter %s', $period, FrenchFormat::amountInEuros($annualMinimum->pay()), $forfait, $short)],
                default => ['tone' => self::FAULT, 'text' => \sprintf('Salaire %s, primes comprises, de %s sous le minimum annuel d’%s : il manque %s', $period, FrenchFormat::amountInEuros($annualMinimum->pay()), $forfait, $short)],
            } : ($annualMinimum->isMet()
                ? ['tone' => self::PASSED, 'text' => \sprintf('Salaire de base %s (%s) au moins égal au minimum conventionnel annuel du niveau %s (%s)', $period, FrenchFormat::amountInEuros($annualMinimum->baseSalary), $annualMinimum->level, FrenchFormat::amountInEuros($annualMinimum->minimum))]
                : ['tone' => self::FAULT, 'text' => \sprintf('Salaire de base %s de %s sous le minimum conventionnel annuel du niveau %s (%s) : il manque %s', $period, FrenchFormat::amountInEuros($annualMinimum->baseSalary), $annualMinimum->level, FrenchFormat::amountInEuros($annualMinimum->minimum), $short)]);
        }
        if (null !== $overtime) {
            $items[] = ['tone' => $overtime['fault'] ? self::FAULT : self::PASSED, 'text' => $overtime['text']];
        }
        if (null !== $bonusAbsences) {
            $items[] = ['tone' => self::TO_CHECK, 'text' => $bonusAbsences];
        }
        if (null !== $meals) {
            $items[] = ['tone' => $meals['found'] ? self::PASSED : self::TO_CHECK, 'text' => $meals['text']];
        }
        foreach ($schemes as $check) {
            $items[] = ['tone' => $check['fault'] ? self::FAULT : self::PASSED, 'text' => $check['text']];
        }
        $over = $gross->toDecimal()->minus($ceiling);
        $items[] = $over->isPositive()
            ? ['tone' => self::PASSED, 'text' => \sprintf('Brut au-dessus du plafond du mois (%s) : %s en tranche 2', FrenchFormat::amountInEuros(Money::euros($ceiling, RoundingMode::HalfUp)), FrenchFormat::amountInEuros(Money::euros($over, RoundingMode::HalfUp)))]
            : ['tone' => self::PASSED, 'text' => \sprintf('Brut sous le plafond du mois (%s) : tout en tranche 1', FrenchFormat::amountInEuros(Money::euros($ceiling, RoundingMode::HalfUp)))];
        $items[] = null === $reduction || $reduction->amount->isZero()
            ? ['tone' => self::PASSED, 'text' => 'Aucune réduction générale de cotisations ce mois-ci']
            : ['tone' => self::TO_CHECK, 'text' => \sprintf('Réduction générale calculée par l’outil : %s (coefficient %s), détail en F5 sur sa ligne', FrenchFormat::amountInEuros($reduction->amount->abs()), FrenchFormat::number($reduction->coefficient))];
        if ($gaps > 0) {
            $items[] = ['tone' => self::FAULT, 'text' => 1 === $gaps ? 'Une valeur saisie dans le bulletin diffère du calcul de l’outil' : \sprintf('%d valeurs saisies dans le bulletin diffèrent du calcul de l’outil', $gaps)];
        }

        return new self($items, null !== $uncheckedMinimum);
    }

    /** @return array{fault: bool, text: string} an apprentice's salary against the law's minimum */
    public static function apprenticeLegal(Money $baseSalary, Money $minimum): array
    {
        return $baseSalary->compareTo($minimum) >= 0
            ? ['fault' => false, 'text' => \sprintf('Salaire d’apprenti au moins égal au minimum légal (%s)', FrenchFormat::amountInEuros($minimum))]
            : ['fault' => true, 'text' => \sprintf('Salaire d’apprenti de %s sous le minimum légal de %s : à revoir dans la fiche du salarié', FrenchFormat::amountInEuros($baseSalary), FrenchFormat::amountInEuros($minimum))];
    }

    /**
     * The monthly minimum of an apprentice for the month of that day (social.apprentice.minimum_pay, F2918):
     * the share of the month's SMIC their year of contract and their age give, rounded to the cent. The
     * year counts from the day of hire, read on the month's first day (the third and later read the third), or with
     * `$yearReached` on that day itself: the year an anniversary inside the month opens;
     * an age reached changes the share from the first day of the month after the birthday (D6222-34), so
     * the age is read on the month's eve. From 21, the share is of the higher of the month's SMIC and the
     * conventional minimum of the job aimed at (D6222-26), its full-time amount on that day (`$agreementMinimum`,
     * AgreementMinimum::$fullTime), when the dossier applies a collective agreement.
     */
    public static function apprenticeMinimum(RegulatorySnapshot $regulatory, \DateTimeImmutable $birthDate, \DateTimeImmutable $hiredOn, \DateTimeImmutable $day, ?Money $agreementMinimum = null, bool $yearReached = false): Money
    {
        ['year' => $year, 'age' => $age] = self::apprenticeStanding($birthDate, $hiredOn, $day, $yearReached);
        $band = match (true) {
            $age < 18 => 'age_16_17',
            $age < 21 => 'age_18_20',
            $age < 26 => 'age_21_25',
            default => 'age_26_plus',
        };
        $share = $regulatory->decimal('social.apprentice.minimum_pay', 'year_'.$year, $band);
        $base = $regulatory->decimal('social.smic_monthly');
        if (null !== $agreementMinimum && $age >= 21 && $agreementMinimum->toDecimal()->isGreaterThan($base)) {
            $base = $agreementMinimum->toDecimal();
        }

        return Money::euros($base->multipliedBy($share)->dividedBy(100, 2, RoundingMode::HalfUp));
    }

    /**
     * The year of contract (3 at most) and the age an apprentice's pay is read at for the month of that day: the year on
     * the month's first day, or with `$yearReached` on the day itself.
     *
     * @return array{year: int, age: int}
     */
    public static function apprenticeStanding(\DateTimeImmutable $birthDate, \DateTimeImmutable $hiredOn, \DateTimeImmutable $day, bool $yearReached = false): array
    {
        $first = $day->setTime(0, 0)->modify('first day of this month');

        $read = $yearReached ? $day->setTime(0, 0) : $first;

        return ['year' => $hiredOn > $read ? 1 : min(3, $hiredOn->diff($read)->y + 1), 'age' => $birthDate->diff($first->modify('-1 day'))->y];
    }

    public function faults(): int
    {
        return \count(array_filter($this->items, static fn (array $item): bool => self::FAULT === $item['tone']));
    }

    /** Why the payslip may not be validated at level B, in French, or null. */
    public function refusal(): ?string
    {
        $faults = $this->faults();

        return 0 === $faults ? null : (1 === $faults ? 'Un contrôle du bulletin est en défaut : revoyez-le avant de valider.' : \sprintf('%d contrôles du bulletin sont en défaut : revoyez-les avant de valider.', $faults));
    }
}
