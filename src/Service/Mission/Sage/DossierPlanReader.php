<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Entity\Dossier\Dossier;
use App\Enum\Accounting\EntryState;
use App\Enum\Accounting\JournalType;
use App\Enum\Dossier\PeriodState;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\Correction\EntryRows;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads a student's copy as a Sage deposit needs it (lot 8, step 8.3): its DossierPlan - accounts,
 * third parties, journals, exercises and their periods - and its validated entries, the dossier of
 * departure SageStartMatch pairs the export with. A fixed handful of queries whatever the copy's
 * size, no entity hydrated (a test counts them for two sizes).
 *
 * @phpstan-import-type CopyEntry from SageStartMatch
 */
final readonly class DossierPlanReader
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DossierContext $context,
        private EntryRows $entryRows,
    ) {
    }

    /** @return array{DossierPlan, array<int, CopyEntry>} the plan, and the validated entries by id in their order */
    public function read(Dossier $copy): array
    {
        return $this->context->within($copy, fn (): array => [$this->plan(), $this->entries($copy)]);
    }

    private function plan(): DossierPlan
    {
        /** @var list<array{number: string, label: string, collective: bool, lettrable: bool}> $accountRows */
        $accountRows = $this->entityManager->createQuery('SELECT a.number, a.label, a.collective, a.lettrable FROM App\Entity\Accounting\Account a ORDER BY a.number')->getArrayResult();
        $accounts = array_map(static fn (array $row): DossierPlanAccount => new DossierPlanAccount($row['number'], $row['label'], (bool) $row['collective'], (bool) $row['lettrable']), $accountRows);

        /** @var list<array{code: string, auxiliaryCode: ?string, name: string, kind: ThirdPartyKind|string, account: ?string}> $thirdPartyRows */
        $thirdPartyRows = $this->entityManager->createQuery('SELECT t.code, t.auxiliaryCode, t.name, t.kind, a.number AS account FROM App\Entity\ThirdParty\ThirdParty t LEFT JOIN t.account a ORDER BY t.code')->getArrayResult();
        $thirdParties = array_map(static fn (array $row): DossierPlanThirdParty => new DossierPlanThirdParty(
            $row['code'],
            $row['auxiliaryCode'],
            $row['name'],
            $row['kind'] instanceof ThirdPartyKind ? $row['kind'] : ThirdPartyKind::from($row['kind']),
            $row['account'],
        ), $thirdPartyRows);

        /** @var list<array{code: string, label: string, type: JournalType|string, counterpart: ?string}> $journalRows */
        $journalRows = $this->entityManager->createQuery('SELECT j.code, j.label, j.type, c.number AS counterpart FROM App\Entity\Accounting\Journal j LEFT JOIN j.counterpartAccount c ORDER BY j.code')->getArrayResult();
        $journals = array_map(static fn (array $row): DossierPlanJournal => new DossierPlanJournal(
            $row['code'],
            $row['label'],
            $row['type'] instanceof JournalType ? $row['type'] : JournalType::from($row['type']),
            $row['counterpart'],
        ), $journalRows);

        /** @var list<array{exercise: int|string, startsOn: \DateTimeImmutable, endsOn: \DateTimeImmutable, state: PeriodState|string}> $periodRows */
        $periodRows = $this->entityManager->createQuery('SELECT IDENTITY(p.exercise) AS exercise, p.startsOn, p.endsOn, p.state FROM App\Entity\Dossier\Period p ORDER BY p.startsOn')->getArrayResult();
        $periods = [];
        foreach ($periodRows as $row) {
            $state = $row['state'] instanceof PeriodState ? $row['state'] : PeriodState::from($row['state']);
            $periods[(int) $row['exercise']][] = ['start' => $row['startsOn'], 'end' => $row['endsOn'], 'closed' => PeriodState::Closed === $state];
        }

        /** @var list<array{id: int|string, code: string, startsOn: \DateTimeImmutable, endsOn: \DateTimeImmutable, closed: bool}> $exerciseRows */
        $exerciseRows = $this->entityManager->createQuery('SELECT e.id, e.code, e.startsOn, e.endsOn, e.closed FROM App\Entity\Dossier\Exercise e ORDER BY e.startsOn')->getArrayResult();
        $exercises = array_map(static fn (array $row): DossierPlanExercise => new DossierPlanExercise($row['code'], $row['startsOn'], $row['endsOn'], (bool) $row['closed'], $periods[(int) $row['id']] ?? []), $exerciseRows);

        return new DossierPlan($accounts, $thirdParties, $journals, $exercises);
    }

    /** @return array<int, CopyEntry> */
    private function entries(Dossier $copy): array
    {
        $entries = [];
        foreach ($this->entryRows->byId($copy) as $id => $row) {
            if (EntryState::Validated->value !== $row['state']) {
                continue;
            }
            $entries[$id] = [
                'journal' => $row['journal'],
                'date' => $row['date'],
                'document' => $row['document'],
                'lines' => array_map(static fn (array $line): array => ['account' => $line['account'], 'thirdParty' => $line['thirdParty'], 'debit' => $line['debit'], 'credit' => $line['credit']], $row['lines']),
            ];
        }

        return $entries;
    }
}
