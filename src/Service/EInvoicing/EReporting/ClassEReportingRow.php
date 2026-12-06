<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Entity\EInvoicing\EReportingFiling;
use App\Enum\EInvoicing\EReportingPeriodState;
use App\Service\Dossier\ClassDossierRow;

/**
 * One dossier of a class in Classe › Déclarations' e-reporting column (lot 6, step 6.3i): at the date of the
 * dossier, transactions and payments together, the periods due - over, with something to transmit, or
 * transmitted -, those transmitted (and how many past their deadline), those late and not transmitted, and the
 * transmissions rejected; the transmissions accepted, newest first, each to compare.
 */
final readonly class ClassEReportingRow
{
    /** @param list<EReportingFiling> $deposited */
    public function __construct(
        public ClassDossierRow $row,
        public ?\DateTimeImmutable $entry,
        public int $due,
        public int $filed,
        public int $filedLate,
        public int $late,
        public int $rejected,
        public array $deposited,
    ) {
    }

    /**
     * Counts what the calendars of a dossier say (EReportingFilings::calendar(), one per kind).
     *
     * @param list<list<array{period: EReportingPeriod, state: EReportingPeriodState, deposited: ?EReportingFiling, rejected: int}>> $calendars
     */
    public static function of(ClassDossierRow $row, ?\DateTimeImmutable $entry, array $calendars): self
    {
        $due = $filed = $filedLate = $late = $rejected = 0;
        $deposited = [];
        foreach ($calendars as $calendar) {
            foreach ($calendar as $line) {
                $rejected += $line['rejected'];
                $state = $line['state'];
                $due += \in_array($state, [EReportingPeriodState::Filed, EReportingPeriodState::Late, EReportingPeriodState::ToFile], true) ? 1 : 0;
                $filed += EReportingPeriodState::Filed === $state ? 1 : 0;
                $late += EReportingPeriodState::Late === $state ? 1 : 0;
                if (null !== $line['deposited']) {
                    $deposited[] = $line['deposited'];
                    $filedLate += $line['deposited']->isLate() ? 1 : 0;
                }
            }
        }
        usort($deposited, static fn (EReportingFiling $a, EReportingFiling $b): int => $b->getNumber() <=> $a->getNumber());

        return new self($row, $entry, $due, $filed, $filedLate, $late, $rejected, $deposited);
    }
}
