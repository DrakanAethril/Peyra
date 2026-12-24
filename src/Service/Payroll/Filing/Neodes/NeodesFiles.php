<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing\Neodes;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\SickLeaveNature;
use App\Enum\Payroll\SocialFilingNature;
use App\Repository\Payroll\SocialFilingRepository;
use App\Service\Payroll\Filing\EventSheet;
use App\Service\Payroll\Filing\FiledContractEnd;
use App\Service\Payroll\Filing\FiledEvent;
use App\Service\Payroll\Filing\FiledExit;
use App\Service\Payroll\Filing\FiledItem;
use App\Service\Payroll\Filing\FiledReturn;
use App\Service\Payroll\Filing\FiledSickLeave;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\MonthlyFilingSheet;

/**
 * The technical file of a filing (lot 13, § 4; step 13.4): the DSN's norm P26V01, for reading, never for a deposit
 * anywhere. Built from what the filing froze and nothing else - no fiche of the day, no pay calculated again -, or, before
 * the deposit, from what it would freeze today with the rank it would take. The file downloaded and the preview are the
 * same NeodesFile. Read inside the dossier's context.
 */
final readonly class NeodesFiles
{
    public function __construct(private SocialFilingRepository $filings)
    {
    }

    public function ofFiling(SocialFiling $filing): NeodesFile
    {
        $number = $filing->getReplacesNumber();
        $replaced = null === $number ? null : $this->filings->findOneByNumber($filing->getDossier(), $number);

        return self::write($filing->getNature(), $filing->isMonthly() ? $filing->getMonthlyContent() : $filing->getEvent(), $filing->getSequence(), $filing->getFiledOn(), $replaced, 'SIMULATION-'.$filing->getNumber().'.txt');
    }

    /** The DSN of a month as it would leave today, null without a validated payslip. */
    public function ofMonth(Dossier $dossier, MonthlyFilingSheet $sheet): ?NeodesFile
    {
        return null === $sheet->content ? null : self::write(SocialFilingNature::Monthly, $sheet->content, $this->filings->countMonthlyFiledInMonthOf($dossier, $sheet->today) + 1, $sheet->today, $sheet->current(), 'SIMULATION.txt');
    }

    /** An event as it would leave today, null until its form is right. */
    public function ofEvent(Dossier $dossier, EventSheet $sheet): ?NeodesFile
    {
        return null === $sheet->content ? null : self::write($sheet->nature, $sheet->content, $this->filings->countEvents($dossier) + 1, $sheet->today, $sheet->replaces, 'SIMULATION.txt');
    }

    /** Pure: the same content, rank and day make the same file. */
    public static function write(SocialFilingNature $nature, MonthlyFilingContent|FiledEvent $content, int $sequence, \DateTimeImmutable $on, ?SocialFiling $replaced, string $name): NeodesFile
    {
        $writer = new NeodesWriter($nature);
        $month = $content instanceof MonthlyFilingContent ? $content->month : null;
        NeodesEmployer::write($writer, $content->employer, $sequence, $on, $month, null === $replaced ? null : ['on' => $replaced->getFiledOn(), 'sequence' => $replaced->getSequence()]);
        self::leaveOut($writer, array_any($content instanceof FiledContractEnd || $content instanceof MonthlyFilingContent ? $content->items : [], static fn (FiledItem $item): bool => $item->isMealProvided()));
        if ($content instanceof MonthlyFilingContent) {
            NeodesEmployer::payments($writer, $content);
            self::month($writer, $content);
        } else {
            self::event($writer, $content);
        }

        return $writer->file($name);
    }

    private static function month(NeodesWriter $writer, MonthlyFilingContent $content): void
    {
        $items = self::byCode($content->items);
        foreach ($content->individuals as $individual) {
            $writer->about($individual->number);
            NeodesEmployee::identity($writer, $individual);
            NeodesEmployee::contract($writer, $individual, $content->employer);
            if (SickLeaveNature::WorkAccident === $individual->pay->sickLeave?->nature) {
                $writer->omit('Le motif d’un accident du travail (06) et sa date : l’arrêt se dépose ici comme une maladie', ['S21.G00.60.001', 'S21.G00.60.012'], $individual->name());
            }
            foreach ($content->leaves as $leave) {
                if ($leave->employee === $individual->number) {
                    // A return after the month belongs to the next one.
                    NeodesEmployee::leave($writer, $leave->leave, null !== $leave->returnOn && $leave->returnOn <= $content->payDay ? $leave->returnOn : null);
                }
            }
            $end = array_find($content->ends, static fn ($end): bool => $end->employee === $individual->number);
            if (null !== $end) {
                NeodesEmployee::end($writer, $end->end, $individual->exit);
            } elseif (null !== $individual->exit) {
                NeodesEmployee::unreportedEnd($writer, $individual->exit, $individual->name());
            }
            NeodesEmployee::unpaidMonth($writer, $individual, $individual->pay->unpaidDays, $content->month, $content->payDay);
            NeodesEmployee::retirement($writer);
            NeodesPay::write($writer, $individual, $individual->pay, $items, $content->month, $individual->exit, null);
            $until = $individual->exit->on ?? $content->payDay;
            $served = $individual->contract->hiredOn->diff($until->modify('+1 day'));
            NeodesEmployee::seniority($writer, NeodesEmployee::contractNumber($individual), 12 * $served->y + $served->m, $served->d);
        }
    }

    private static function event(NeodesWriter $writer, FiledEvent $event): void
    {
        $person = $event->person;
        $writer->about($person->number);
        NeodesEmployee::identity($writer, $person);
        NeodesEmployee::contract($writer, $person, $event->employer);
        if ($event instanceof FiledSickLeave) {
            NeodesEmployee::leave($writer, $event->leave, null);
        } elseif ($event instanceof FiledReturn) {
            NeodesEmployee::leave($writer, $event->leave, $event->returnOn);
        } elseif ($event instanceof FiledContractEnd) {
            NeodesEmployee::end($writer, $event->end, $person->exit);
            NeodesEmployee::retirement($writer);
            $items = self::byCode($event->items);
            // The exit of the content, whatever the fiche of that day said: the days of the last month stop on it.
            $exit = new FiledExit($event->end->on, $person->exit?->reason, $person->exit?->ground, null, null, false);
            $previous = $event->previousMonth();
            if (null !== $previous && null !== $event->previousPay) {
                NeodesPay::write($writer, $person, $event->previousPay, $items, $previous, null, '02');
            } elseif (null !== $previous) {
                $writer->omit('La paie du mois précédent : le dossier n’a pas ce bulletin', ['S21.G00.50.020']);
            }
            NeodesPay::write($writer, $person, $event->lastPay, $items, $event->month(), $exit, '01');
            NeodesEmployee::seniority($writer, NeodesEmployee::contractNumber($person), 12 * $event->seniority['years'] + $event->seniority['months'], $event->seniority['days']);
            if (array_any($event->months, static fn ($pay): bool => null !== $pay->sickLeave)) {
                $writer->omit('Les arrêts de travail des mois précédents', ['S21.G00.60']);
            }
        }
    }

    /** What no file of that nature carries, whatever the company but for the meals an agreement provides (`$meals`): Peyra does not ask for it, or the norm needs more than a dossier holds. */
    private static function leaveOut(NeodesWriter $writer, bool $meals): void
    {
        $monthly = SocialFilingNature::Monthly === $writer->nature;
        if (!$monthly && SocialFilingNature::ContractEnd !== $writer->nature) {
            return;
        }
        $writer->omit('La catégorie socioprofessionnelle de chaque salarié, que Peyra ne demande pas', ['S21.G00.40.004']);
        if ($monthly) {
            $writer->omit('Le code risque accident du travail, que Peyra ne demande pas', ['S21.G00.40.040']);
            $writer->omit('L’IBAN et le BIC du compte à prélever', ['S21.G00.20.003', 'S21.G00.20.004']);
            $writer->omit('L’identifiant du taux de prélèvement à la source, donné par les impôts', ['S21.G00.50.008']);
            $writer->omit('Le bordereau Urssaf, et les cotisations de chaque salarié', ['S21.G00.22', 'S21.G00.23', 'S21.G00.79', 'S21.G00.81']);
            $writer->omit('Les contrats de prévoyance et de mutuelle, avec leurs versements', ['S21.G00.15', 'S21.G00.70', 'S21.G00.55']);
            $writer->omit('La taxe d’apprentissage et la contribution à la formation', ['S21.G00.44', 'S21.G00.82']);
        } else {
            $writer->omit('Les contrats de prévoyance et de mutuelle', ['S21.G00.15', 'S21.G00.70']);
        }
        $writer->omit('Les primes du mois, une par une : elles sont comprises dans le brut', ['S21.G00.52, types 026 à 028']);
        $writer->omit($meals ? 'Les avantages en nature autres que les repas, et les frais remboursés' : 'Les avantages en nature et les frais remboursés', ['S21.G00.54']);
        $writer->omit('Les suspensions du contrat autres que la maladie et le mois entier sans salaire', ['S21.G00.65']);
    }

    /**
     * @param list<FiledItem> $items
     *
     * @return array<string, FiledItem>
     */
    private static function byCode(array $items): array
    {
        $byCode = [];
        foreach ($items as $item) {
            $byCode['r'.$item->code] = $item;
        }

        return $byCode;
    }
}
