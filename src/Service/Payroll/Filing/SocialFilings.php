<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Audit\AuditAction;
use App\Enum\Payroll\SocialFilingNature;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\SocialFilingRepository;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Audit\AuditTrail;
use App\Service\Payroll\Declaration\DsnPreparation;
use App\Service\Payroll\Declaration\DsnStatements;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\FrenchFormat;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the filings on the simulated social portal (lot 13), each on the audit trail: the DSN of a month (step
 * 13.1), and the events reported about an employee (step 13.2). Nothing leaves Peyra, and a filing passes no entry: the contributions are paid from Écritures de paie.
 *
 * At G and B a blocking anomaly stops the deposit and nothing is kept; at A and 0 it leaves, comes back rejected, and the
 * rejection is kept. Everything is read again under the dossier's lock, so that two clicks or two tabs make one filing.
 *
 * Numbers « DSN-2026-000001 » follow the dossier's year, across every nature. The rank (S20.G00.05.004) starts again at
 * 1 with each civil month of deposit for the DSNs of a month, rejected ones counted: the cahier technique wants it unique
 * with the day, and rising. The events' never starts again. Read inside the dossier's context.
 */
final readonly class SocialFilings
{
    public function __construct(
        private DsnStatements $statements,
        private MonthlyFilingReader $reader,
        private SocialEventReader $eventReader,
        private MonthlyPayslipRepository $payslips,
        private PayslipBook $book,
        private SocialFilingRepository $filings,
        private AssistanceLevels $levels,
        private AuditTrail $audit,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<\DateTimeImmutable> the months with a validated payslip or a filing, the latest first */
    public function months(Dossier $dossier): array
    {
        $months = [];
        foreach ([...$this->payslips->findValidatedMonthsOf($dossier), ...$this->filings->findMonths($dossier)] as $month) {
            $months[$month->format('Y-m')] = $month;
        }
        krsort($months, \SORT_STRING);

        return array_values($months);
    }

    /**
     * The DSN of a month at the dossier's date; `$preparation`, when the caller has read it already.
     *
     * @throws MissingRegulatoryValue
     */
    public function sheet(Dossier $dossier, \DateTimeImmutable $month, ?DsnPreparation $preparation = null): MonthlyFilingSheet
    {
        $today = $dossier->getDossierDate();
        $dueOn = $this->statements->dueOn($dossier, $month);
        $validated = [];
        foreach ($this->payslips->findValidatedOfMonth($dossier, $month) as $payslip) {
            $validated[(int) $payslip->getEmployee()->getId()] = true;
        }
        $content = [] === $validated ? null : (null === $preparation ? $this->reader->of($dossier, $month) : $this->reader->from($dossier, $preparation));
        $missing = array_filter($this->book->employeesOf($dossier, $month), static fn (Employee $employee): bool => !isset($validated[(int) $employee->getId()]));
        $last = $this->book->lastClosed($dossier);

        return new MonthlyFilingSheet(
            $month,
            $today,
            $dueOn,
            $content,
            array_values(array_map(static fn (Employee $employee): string => $employee->getSortName(), $missing)),
            null === $content ? [] : MonthlyFilingControls::of($content, $today, $dueOn, $this->eventReader->dueDays($dossier)),
            $this->filings->findOfMonth($dossier, $month),
            null !== $last && $month <= $last->getMonth(),
        );
    }

    /**
     * Files the DSN of a month, or replaces the one in force.
     *
     * @param ?string $seen the number of the month's last filing on the page that asks, null when it showed none: another
     *                      one made since is answered instead of a second filing
     */
    public function file(Dossier $dossier, \DateTimeImmutable $month, ?string $seen, User|string $by): SocialFilingOutcome
    {
        return $this->locked($dossier, 'La DSN', fn (): SocialFilingOutcome => $this->filed($dossier, $month, $seen, $by));
    }

    /** The events reported by the dossier. */
    public function events(Dossier $dossier): SocialEvents
    {
        return $this->eventReader->events($dossier);
    }

    /**
     * An event as typed, at the dossier's date; `$typed`, whether its form was filled (SocialEventReader::sheet()).
     *
     * @throws MissingRegulatoryValue
     */
    public function eventSheet(Dossier $dossier, EventDraft $draft, bool $typed = true): EventSheet
    {
        return $this->eventReader->sheet($dossier, $draft, $typed);
    }

    /**
     * Files an event, or replaces the filing in force it corrects, whole and without a time limit.
     *
     * @param ?string $seen the number of the last filing of that nature about that employee on the page that asks, null when there was none
     */
    public function report(Dossier $dossier, EventDraft $draft, ?string $seen, User|string $by): SocialFilingOutcome
    {
        return $this->locked($dossier, 'Le signalement', fn (): SocialFilingOutcome => $this->reported($dossier, $draft, $seen, $by));
    }

    /** A filing by its number, whatever its nature. */
    public function filing(Dossier $dossier, string $number): ?SocialFiling
    {
        return $this->filings->findOneByNumber($dossier, $number);
    }

    /**
     * One deposit at a time for a dossier: `$deposit` reads everything again under its lock.
     *
     * @param \Closure(): SocialFilingOutcome $deposit
     */
    private function locked(Dossier $dossier, string $what, \Closure $deposit): SocialFilingOutcome
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($dossier, LockMode::PESSIMISTIC_WRITE);
            $outcome = $deposit();
            $this->entityManager->flush();
            $connection->commit();
        } catch (MissingRegulatoryValue $missing) {
            $connection->rollBack();

            return SocialFilingOutcome::refused(\sprintf('%s ne s’établit pas : une valeur réglementaire manque (%s).', $what, $missing->getMessage()));
        } catch (\Throwable $failure) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $failure;
        }

        return $outcome;
    }

    /** @throws MissingRegulatoryValue */
    private function reported(Dossier $dossier, EventDraft $draft, ?string $seen, User|string $by): SocialFilingOutcome
    {
        $sheet = $this->eventReader->sheet($dossier, $draft);
        if (null !== $sheet->last && $sheet->last->getNumber() !== $seen) {
            return SocialFilingOutcome::already($sheet->last);
        }
        if (null !== $sheet->impediment || null === $sheet->content || null === $sheet->dueOn) {
            return SocialFilingOutcome::refused($sheet->impediment ?? 'Le formulaire est à corriger.');
        }
        if (MonthlyFilingControls::rejects($sheet->anomalies) && Assistance::at($this->levels->for($dossier))->previewsSocialAnomalies()) {
            return SocialFilingOutcome::stopped($sheet->anomalies);
        }

        return SocialFilingOutcome::kept($this->keep(
            $dossier, $draft->nature, $sheet->content->happenedOn()->modify('first day of this month'), $sheet->content->person->number,
            $this->filings->countEvents($dossier) + 1, $sheet->replaces?->getNumber(), $sheet->content->toArray(), $sheet->dueOn, $sheet->anomalies,
            \sprintf('Signalement %s, %s,', FrenchFormat::ofName($draft->nature->inSentence()), $sheet->content->person->name()), $by,
        ));
    }

    /** @throws MissingRegulatoryValue */
    private function filed(Dossier $dossier, \DateTimeImmutable $month, ?string $seen, User|string $by): SocialFilingOutcome
    {
        $sheet = $this->sheet($dossier, $month);
        $last = $sheet->last();
        if (null !== $last && $last->getNumber() !== $seen) {
            return SocialFilingOutcome::already($last);
        }
        $impediment = $sheet->impediment();
        if (null !== $impediment || null === $sheet->content) {
            return SocialFilingOutcome::refused($impediment ?? 'Rien à déposer.');
        }
        $rejected = MonthlyFilingControls::rejects($sheet->anomalies);
        if ($rejected && Assistance::at($this->levels->for($dossier))->previewsSocialAnomalies()) {
            return SocialFilingOutcome::stopped($sheet->anomalies);
        }

        return SocialFilingOutcome::kept($this->keep(
            $dossier, SocialFilingNature::Monthly, $month, null,
            $this->filings->countMonthlyFiledInMonthOf($dossier, $sheet->today) + 1, $sheet->current()?->getNumber(), $sheet->content->toArray(), $sheet->dueOn, $sheet->anomalies,
            'DSN '.FrenchFormat::ofPeriod($month), $by,
        ));
    }

    /**
     * Writes a filing, accepted or rejected, and its line on the audit trail (`$what`, who reads « déposé » next).
     *
     * @param array<string, mixed> $content
     * @param list<SocialAnomaly>  $anomalies
     */
    private function keep(Dossier $dossier, SocialFilingNature $nature, \DateTimeImmutable $period, ?string $employee, int $sequence, ?string $replaces, array $content, \DateTimeImmutable $dueOn, array $anomalies, string $what, User|string $by): SocialFiling
    {
        $on = $dossier->getDossierDate();
        $year = (int) $on->format('Y');
        $number = \sprintf('DSN-%d-%06d', $year, $this->filings->countInYear($dossier, $year) + 1);
        $filing = new SocialFiling($dossier, $nature, $period, $employee, $number, $sequence, $replaces, $content, $on, $dueOn, $anomalies, $by instanceof User ? $by : null);
        $this->entityManager->persist($filing);
        $codes = implode(', ', array_map(static fn (SocialAnomaly $anomaly): string => $anomaly->code->value, $anomalies));
        $feminine = SocialFilingNature::Monthly === $nature ? 'e' : '';
        $this->audit->inDossier(
            $dossier,
            $filing->isAccepted() ? AuditAction::SocialFilingAccepted : AuditAction::SocialFilingRejected,
            $by,
            \sprintf('%s %s%s (n° %s%s%s)', $what, $filing->isAccepted() ? 'déposé' : 'rejeté', $feminine.($filing->isAccepted() ? '' : ' par le portail social'), $number, null === $replaces ? '' : ', annule et remplace '.$replaces, '' === $codes ? '' : ', '.$codes),
            ['nature' => $nature->value, 'period' => $period->format('Y-m'), 'number' => $number] + (null === $employee ? [] : ['employee' => $employee]),
        );

        return $filing;
    }
}
