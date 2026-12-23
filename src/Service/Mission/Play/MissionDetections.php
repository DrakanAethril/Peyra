<?php

declare(strict_types=1);

namespace App\Service\Mission\Play;

use App\Entity\Accounting\Entry;
use App\Entity\Banking\BankStatement;
use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\SqlLab\SqlQuery;
use App\Enum\Accounting\EntryState;
use App\Enum\Document\DocumentState;
use App\Enum\Dossier\DossierKind;
use App\Enum\Mission\MissionTaskCheck;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What the dossier itself says of the tasks it can tick (step 2.9b, MissionTaskCheck): every pièce
 * that has arrived is posted or discarded (and one has arrived), no entry left in the brouillard,
 * every bank statement reconciled (and one imported), a query of the Requêteur SQL joined to the
 * task (step 5.6: by task, `query:<key>`), the e-invoicing gestures (step 6.3j1, EInvoicingDetections), a filing on the social portal (step 13.5, SocialFilingDetections). One grouped count each, asked only for the
 * checks the mission uses - for one dossier (of(), in its context) or for a class's dossiers at
 * once (forDossiers(), step 2.10, in a context across them).
 */
final readonly class MissionDetections
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EInvoicingDetections $einvoicing,
        private SocialFilingDetections $social,
    ) {
    }

    /**
     * @param list<MissionTaskCheck> $checks
     *
     * @return array<string, bool> by MissionTaskCheck value
     */
    public function of(Dossier $dossier, array $checks): array
    {
        return $this->forDossiers([$dossier], $checks)[(int) $dossier->getId()] ?? [];
    }

    /**
     * @param list<Dossier>          $dossiers
     * @param list<MissionTaskCheck> $checks
     *
     * @return array<int, array<string, bool>> by dossier id, then by MissionTaskCheck value (and `query:<task key>`)
     */
    public function forDossiers(array $dossiers, array $checks): array
    {
        $ids = array_values(array_filter(array_map(static fn (Dossier $dossier): ?int => $dossier->getId(), $dossiers)));
        if ([] === $ids) {
            return [];
        }
        $wanted = array_values(array_unique(array_map(static fn (MissionTaskCheck $check): string => $check->value, $checks)));
        $pieces = \in_array(MissionTaskCheck::Pieces->value, $wanted, true) ? $this->pieces($ids) : [];
        $drafts = \in_array(MissionTaskCheck::Drafts->value, $wanted, true) ? $this->drafts($ids) : [];
        $statements = \in_array(MissionTaskCheck::Statements->value, $wanted, true) ? $this->statements($ids) : [];
        $joined = \in_array(MissionTaskCheck::Query->value, $wanted, true) ? $this->joinedQueries($ids) : [];
        $einvoicing = array_values(array_filter(array_map(MissionTaskCheck::from(...), $wanted), static fn (MissionTaskCheck $check): bool => \in_array($check, EInvoicingDetections::CHECKS, true)));
        $byId = [];
        foreach ($dossiers as $dossier) {
            $byId[(int) $dossier->getId()] = $dossier;
        }
        $einvoicingDetected = [] === $einvoicing ? [] : $this->einvoicing->of($byId, $einvoicing);
        $filed = \in_array(MissionTaskCheck::DsnFiled->value, $wanted, true) || \in_array(MissionTaskCheck::EventReported->value, $wanted, true) ? $this->social->of($dossiers) : [];
        $detected = [];
        foreach ($ids as $id) {
            foreach ($joined[$id] ?? [] as $key) {
                $detected[$id]['query:'.$key] = true;
            }
            foreach ($wanted as $value) {
                $detected[$id][$value] = match (MissionTaskCheck::from($value)) {
                    MissionTaskCheck::Declared => false,
                    MissionTaskCheck::Pieces => ($pieces[$id] ?? [0, 0])[0] > 0 && 0 === ($pieces[$id] ?? [0, 0])[1],
                    MissionTaskCheck::Drafts => 0 === ($drafts[$id] ?? 0),
                    MissionTaskCheck::Statements => ($statements[$id] ?? [0, 0])[0] > 0 && 0 === ($statements[$id] ?? [0, 0])[1],
                    MissionTaskCheck::Query => [] !== ($joined[$id] ?? []),
                    MissionTaskCheck::DsnFiled, MissionTaskCheck::EventReported => $filed[$id][$value] ?? false,
                    default => $einvoicingDetected[$id][$value] ?? false,
                };
            }
        }

        return $detected;
    }

    /**
     * The pièces arrived - a template's all, a copy's once its date has come (DocumentRepository) -
     * and those still open among them.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{int, int}>
     */
    private function pieces(array $ids): array
    {
        /** @var list<array{dossier: int|string, total: int|string, open: int|string|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(d.dossier) AS dossier', 'COUNT(d.id) AS total', 'SUM(CASE WHEN d.state IN (:open) THEN 1 ELSE 0 END) AS open')
            ->from(Document::class, 'd')
            ->join('d.dossier', 'x')
            ->andWhere('d.dossier IN (:ids)')
            ->andWhere('x.kind = :template OR d.receivedOn <= x.dossierDate')
            ->setParameter('ids', $ids)
            ->setParameter('open', [DocumentState::ToProcess, DocumentState::InProgress])
            ->setParameter('template', DossierKind::Template)
            ->groupBy('d.dossier')
            ->getQuery()->getScalarResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['dossier']] = [(int) $row['total'], (int) $row['open']];
        }

        return $counts;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, int>
     */
    private function drafts(array $ids): array
    {
        /** @var list<array{dossier: int|string, total: int|string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(e.dossier) AS dossier', 'COUNT(e.id) AS total')
            ->from(Entry::class, 'e')
            ->andWhere('e.dossier IN (:ids)')
            ->andWhere('e.state = :draft')
            ->setParameter('ids', $ids)
            ->setParameter('draft', EntryState::Draft)
            ->groupBy('e.dossier')
            ->getQuery()->getScalarResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['dossier']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array{int, int}>
     */
    private function statements(array $ids): array
    {
        /** @var list<array{dossier: int|string, total: int|string, open: int|string|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(s.dossier) AS dossier', 'COUNT(s.id) AS total', 'SUM(CASE WHEN s.reconciledOn IS NULL THEN 1 ELSE 0 END) AS open')
            ->from(BankStatement::class, 's')
            ->andWhere('s.dossier IN (:ids)')
            ->setParameter('ids', $ids)
            ->groupBy('s.dossier')
            ->getQuery()->getScalarResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['dossier']] = [(int) $row['total'], (int) $row['open']];
        }

        return $counts;
    }

    /**
     * The task keys each dossier joined a query to.
     *
     * @param list<int> $ids
     *
     * @return array<int, list<string>>
     */
    private function joinedQueries(array $ids): array
    {
        /** @var list<array{dossier: int|string, taskKey: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(q.dossier) AS dossier', 'q.taskKey')
            ->from(SqlQuery::class, 'q')
            ->andWhere('q.dossier IN (:ids)')
            ->andWhere('q.taskKey IS NOT NULL')
            ->setParameter('ids', $ids)
            ->groupBy('q.dossier, q.taskKey')
            ->getQuery()->getScalarResult();
        $keys = [];
        foreach ($rows as $row) {
            $keys[(int) $row['dossier']][] = $row['taskKey'];
        }

        return $keys;
    }
}
