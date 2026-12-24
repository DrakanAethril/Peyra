<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing\Neodes;

use App\Enum\Payroll\ContractEndCode;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\Sex;
use App\Enum\Payroll\WorkingTime;
use App\Service\Payroll\Agreement\Clause\WorkingTimeModality;
use App\Service\Payroll\Filing\FiledContract;
use App\Service\Payroll\Filing\FiledEmployer;
use App\Service\Payroll\Filing\FiledEnd;
use App\Service\Payroll\Filing\FiledExit;
use App\Service\Payroll\Filing\FiledLeave;
use App\Service\Payroll\Filing\FiledPerson;
use Brick\Math\BigDecimal;

/**
 * An employee's blocks of a technical file (lot 13, § 4.1): who they are, their contract, the sick leave or the end
 * reported, their seniority. What the dossier does not hold is said, never guessed: a birthplace, the conventional status
 * when its category names several, the monthly days of a contract counted in days.
 */
final class NeodesEmployee
{
    /** The families a conventional category names; one that names two of them gives no code. */
    private const array STATUSES = [
        '07' => ['/ouvrier/iu', 'Ouvrier'],
        '06' => ['/employé/iu', 'Employé'],
        '05' => ['/technicien|agents? de maîtrise|profession intermédiaire/iu', 'Profession intermédiaire'],
    ];
    private const array SITUATIONS = [
        '/^\s*remplacement/iu' => ['01', 'Remplacement d’un salarié'],
        '/^\s*accroissement/iu' => ['02', 'Accroissement temporaire de l’activité'],
        '/^\s*(emploi )?saisonnier/iu' => ['03', 'Emploi saisonnier'],
    ];

    public static function identity(NeodesWriter $writer, FiledPerson $person): void
    {
        $name = $person->name();
        $whole = NeodesRubrics::allows('S21.G00.30.013', $writer->nature);
        $nir = null === $person->nir ? null : substr($person->nir, 0, 13);
        $department = null === $nir ? '' : substr($nir, 5, 2);
        $writer->open('S21.G00.30');
        $writer->put('001', $nir);
        $writer->put('002', NeodesText::name($person->lastName, 80), $person->lastName);
        $writer->put('004', NeodesText::name($person->firstName, 80), $person->firstName);
        // The norm asks for the sex when the NIR is missing or says another one.
        if ($whole && $person->sex->nirDigit() !== substr((string) $nir, 0, 1)) {
            $writer->put('005', Sex::Male === $person->sex ? '01' : '02', Sex::Male === $person->sex ? 'Masculin' : 'Féminin');
        }
        $writer->date('006', $person->birthDate);
        if ($whole) {
            // « Feurs (42) »: the town alone, the department has its own rubrique.
            $town = preg_replace('/\s*\([^)]*\)\s*$/u', '', (string) $person->birthPlace) ?? '';
            $writer->put('007', NeodesText::address($town, 30), $town);
            $writer->put('008', NeodesText::address((string) $person->street, 50), $person->street);
            $writer->put('009', NeodesText::reference((string) $person->postalCode, 5));
            $writer->put('010', NeodesText::town((string) $person->city, 50), $person->city);
            $french = 1 === preg_match('/^fran[cç]aise?$/iu', trim($person->nationality));
            $writer->put('013', $french ? '01' : null, 'France');
            $writer->put('014', $department, '99' === $department ? 'Naissance à l’étranger' : 'Département '.$department);
            // A department overseas has its own country code, which the dossier does not hold.
            $mainland = 1 === preg_match('/^(0[1-9]|[1-8]\d|9[0-6]|2[AB])$/', $department);
            $writer->put('015', $mainland ? 'FR' : null, 'France');
            if ('' === $town && '99' !== $department) {
                $writer->omit('Le lieu de naissance, absent de la fiche', ['S21.G00.30.007'], $name);
            }
            if (!$french) {
                $writer->omit('L’origine du salarié : la fiche écrit la nationalité en toutes lettres, sans code', ['S21.G00.30.013'], $name);
            }
            if ('' !== $department && !$mainland) {
                $writer->omit('Le code du pays de naissance, absent de la fiche', ['S21.G00.30.015'], $name);
            }
            if ('' === trim((string) $person->street) || '' === trim((string) $person->postalCode) || '' === trim((string) $person->city)) {
                $writer->omit('L’adresse complète, absente de la fiche', ['S21.G00.30.008', 'S21.G00.30.009', 'S21.G00.30.010'], $name);
            }
        }
        $writer->put('019', NeodesText::free($person->number, 30));
        if (null === $nir) {
            $writer->omit('Le numéro de sécurité sociale, absent de la fiche', $whole ? ['S21.G00.30.001', 'S21.G00.30.014', 'S21.G00.30.015'] : ['S21.G00.30.001'], $name);
        }
    }

    /** « S011-20260401 »: the matricule and the first day, the same in every filing about the contract. */
    public static function contractNumber(FiledPerson $person): string
    {
        return NeodesText::reference($person->number, 11).'-'.$person->contract->hiredOn->format('Ymd');
    }

    public static function contract(NeodesWriter $writer, FiledPerson $person, FiledEmployer $employer): void
    {
        $contract = $person->contract;
        $monthly = NeodesRubrics::allows('S21.G00.40.039', $writer->nature);
        $writer->open('S21.G00.40');
        $writer->date('001', $contract->hiredOn);
        if (!NeodesRubrics::allows('S21.G00.40.002', $writer->nature)) {
            $writer->put('009', self::contractNumber($person));

            return;
        }
        $name = $person->name();
        $status = self::status($contract);
        $writer->put('002', ...$status ?? [null]);
        $writer->put('003', $contract->executive ? '01' : '04', $contract->executive ? 'Cadre' : 'Non cadre');
        $writer->put('006', NeodesText::free($contract->jobTitle, 120), $contract->jobTitle);
        $writer->put('007', ContractType::Permanent === $contract->type ? '01' : '02', ContractType::Permanent === $contract->type ? 'Contrat à durée indéterminée' : 'Contrat à durée déterminée');
        $apprentice = ContractType::Apprenticeship === $contract->type;
        $writer->put('008', ...match (true) {
            !$apprentice => ['99', 'Aucun dispositif'],
            null === $employer->headcount => [null],
            BigDecimal::of($employer->headcount)->isLessThan(11) => ['64', 'Apprentissage, entreprise de moins de 11 salariés'],
            default => ['65', 'Apprentissage, entreprise d’au moins 11 salariés'],
        });
        $writer->put('009', self::contractNumber($person));
        $writer->date('010', $contract->endsOn);
        self::workingTime($writer, $contract, $employer, $name);
        $writer->put('016', '99', 'Aucun régime local');
        $writer->put('017', $contract->agreementCode, NeodesEmployer::agreement($contract->agreementCode));
        $writer->put('018', '200', 'Régime général');
        $writer->put('019', $employer->siret, 'L’établissement');
        $writer->put('020', '200', 'Régime général');
        $recourse = match (true) {
            $apprentice => ['11', 'Apprentissage'],
            $contract->seasonal => ['03', 'Emploi saisonnier'],
            ContractType::FixedTerm === $contract->type => array_find(self::SITUATIONS, static fn (array $code, string $pattern): bool => 1 === preg_match($pattern, (string) $contract->fixedTermReason)),
            default => null,
        };
        $writer->put('021', ...$recourse ?? [null]);
        $writer->put('024', '99', 'Non concerné');
        $writer->put('026', '99', 'Non concerné, secteur privé');
        $writer->put('036', '01', 'Un seul emploi dans l’entreprise');
        $writer->put('037', '03', 'Autres employeurs non connus de Peyra');
        if ($monthly) {
            $writer->put('039', '200', 'Régime général');
            $writer->put('041', null === $contract->positioning ? null : NeodesText::free($contract->positioning, 100), $contract->positioning);
            if (null === $employer->workAccidentRate) {
                $writer->omit('Le taux d’accident du travail, absent de l’établissement', ['S21.G00.40.043']);
            } else {
                $writer->quantity('043', $employer->workAccidentRate, '%s %%');
            }
        }
        if (null === $status) {
            $writer->omit('Le statut conventionnel (ouvrier, employé, technicien) : la fiche ne dit que « non-cadre », ou la convention réunit plusieurs statuts', ['S21.G00.40.002'], $name);
        }
        if ($apprentice && null === $employer->headcount) {
            $writer->omit('Le dispositif d’apprentissage : il dépend de l’effectif, absent de l’établissement', ['S21.G00.40.008']);
        }
        if (ContractType::FixedTerm === $contract->type && null === $recourse) {
            $writer->omit('Le motif de recours au CDD : la fiche l’écrit en toutes lettres, sans code', ['S21.G00.40.021'], $name);
        }
        if ($apprentice && $monthly) {
            $writer->omit('Le niveau du diplôme préparé par l’apprenti', ['S21.G00.30.025'], $name);
        }
    }

    /** A sick leave, with the return reported since when `$returnOn` says it. */
    public static function leave(NeodesWriter $writer, FiledLeave $leave, ?\DateTimeImmutable $returnOn): void
    {
        $writer->open('S21.G00.60');
        $writer->put('001', '01', 'Maladie');
        $writer->date('002', $leave->lastWorkedOn);
        $writer->date('003', $leave->expectedEnd);
        if (NeodesRubrics::allows('S21.G00.60.004', $writer->nature)) {
            $writer->put('004', '02', 'Non, les indemnités journalières vont au salarié');
        }
        if (null !== $returnOn) {
            $writer->date('010', $returnOn);
            $writer->put('011', '01', 'Reprise normale');
        }
    }

    /**
     * A month of the contract without a single day paid: the norm has a block for it, whose reason 501 is the only one the payslip
     * can say. The days of a shorter absence are a number on the payslip, without their dates: said, not written.
     */
    public static function unpaidMonth(NeodesWriter $writer, FiledPerson $person, int $unpaidDays, \DateTimeImmutable $month, \DateTimeImmutable $payDay): void
    {
        $from = max($person->contract->hiredOn, $month);
        $to = min($person->exit->on ?? $payDay, $payDay);
        if ($unpaidDays < 1) {
            return;
        }
        if ($unpaidDays <= (int) $from->diff($to)->days) {
            $writer->omit('Les dates des jours d’absence sans aucun versement : le bulletin n’en donne que le nombre', ['S21.G00.65'], $person->name());

            return;
        }
        $writer->open('S21.G00.65');
        $writer->put('001', '501', 'Congé divers non rémunéré');
        $writer->date('002', $from);
        $writer->date('003', $to);
    }

    /** The end of the contract as it was reported, or as a DSN of the month repeats it. */
    public static function end(NeodesWriter $writer, FiledEnd $end, ?FiledExit $exit): void
    {
        $writer->open('S21.G00.62');
        $writer->date('001', $end->on);
        $writer->put('002', $end->code->value, $end->code->label());
        if (NeodesRubrics::allows('S21.G00.62.003', $writer->nature)) {
            $agreed = ContractEndCode::ConventionalTermination === $end->code;
            $writer->date('003', $agreed ? null : $exit?->notifiedOn);
            $writer->date('004', $agreed ? $exit?->notifiedOn : null);
            $writer->date('005', $end->interviewOn);
        }
        $writer->date('006', $end->lastWorkedOn);
        if (NeodesRubrics::allows('S21.G00.62.008', $writer->nature)) {
            $writer->put('008', '02', 'Non');
            $writer->month('020', $end->on->modify('first day of this month'));
            foreach ($end->notice as $period) {
                $writer->open('S21.G00.63');
                $writer->put('001', $period->kind->value, $period->kind->label());
                $writer->date('002', $period->from);
                $writer->date('003', $period->to);
            }
        }
    }

    /** An exit of the month nobody reported: its day and its reason, when the fiche is enough to code it. */
    public static function unreportedEnd(NeodesWriter $writer, FiledExit $exit, string $name): void
    {
        $code = null === $exit->reason ? null : ContractEndCode::of($exit->reason, $exit->ground, null);
        if (null === $code) {
            $writer->omit('La fin du contrat : la fiche ne dit pas qui l’a rompu', ['S21.G00.62'], $name);

            return;
        }
        $writer->open('S21.G00.62');
        $writer->date('001', $exit->on);
        $writer->put('002', $code->value, $code->label());
    }

    public static function retirement(NeodesWriter $writer): void
    {
        $writer->open('S21.G00.71');
        $writer->put('002', 'RUAA', 'Agirc-Arrco');
    }

    /** Whole months, days below one month: never zero. */
    public static function seniority(NeodesWriter $writer, string $contractNumber, int $months, int $days): void
    {
        $writer->open('S21.G00.86');
        $writer->put('001', '07', 'Ancienneté dans l’entreprise');
        $writer->put('002', $months > 0 ? '02' : '01', $months > 0 ? 'Mois' : 'Jours');
        $writer->put('003', (string) ($months > 0 ? $months : max(1, $days)));
        $writer->put('005', $contractNumber);
    }

    /** Whether the working time is counted in days of the year, which gives the month no quantity. */
    public static function countsDays(FiledContract $contract): bool
    {
        return WorkingTimeModality::saysDays($contract->forfait);
    }

    /** @return array{string, string}|null */
    private static function status(FiledContract $contract): ?array
    {
        if ($contract->executive) {
            return ['04', 'Cadre au sens de la convention'];
        }
        $found = [];
        foreach (self::STATUSES as $code => [$pattern, $label]) {
            if (1 === preg_match($pattern, (string) $contract->conventionalStatus)) {
                $found[] = [(string) $code, $label];
            }
        }

        return 1 === \count($found) ? $found[0] : null;
    }

    private static function workingTime(NeodesWriter $writer, FiledContract $contract, FiledEmployer $employer, string $name): void
    {
        $partTime = WorkingTime::PartTime === $contract->workingTime;
        if (self::countsDays($contract)) {
            $writer->omit('La durée du travail et l’activité d’un forfait en jours : Peyra ne tient pas les jours travaillés du mois', ['S21.G00.40.011', 'S21.G00.40.012', 'S21.G00.40.013', 'S21.G00.53'], $name);
        } else {
            // The reference leaves structural overtime out: the contract alone has it (net-entreprises, fiches 2391 and 1975; step 9D.2).
            $forfait = str_starts_with((string) $contract->forfait, 'Forfait heures');
            $writer->put('011', $forfait ? '21' : '10', $forfait ? 'Forfait en heures' : 'Heures');
            $reference = $forfait || (null === $employer->monthlyHours && !$partTime) ? $contract->monthlyHours : ($employer->legalHours ?? $employer->monthlyHours);
            if (null === $reference) {
                $writer->omit('La durée du travail de l’entreprise, absente de l’établissement', ['S21.G00.40.012']);
            } else {
                $writer->quantity('012', $reference, '%s heures par mois');
            }
            $writer->quantity('013', $contract->monthlyHours, '%s heures par mois');
        }
        $writer->put('014', $partTime ? '20' : '10', $contract->workingTime->label());
    }
}
