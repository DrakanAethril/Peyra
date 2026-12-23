<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Audit\AuditAction;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Service\Accounting\Fec\Deposit\FecDepositRefused;
use App\Service\Accounting\Fec\Deposit\FecDepositWriter;
use App\Service\Audit\AuditTrail;
use App\Service\Mission\AnswerKey\AnswerKeyReading;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionRefused;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « Importer le corrigé depuis Sage » (lot 8, step 8.8; conception § 15): the teacher's Sage export
 * read and planned by the same rules as a student's deposit (SageDeposits::plan(): SageFecReading,
 * the mission's correspondences, SageDepositPlan), with the answer key's own dossier as the plan and
 * as the dossier of departure - and written **in that dossier**, validated, by the deposit writer
 * (FecDepositWriter), accounts, third parties and journals created the same way. No deposit dossier.
 * Refused whole, writing nothing, when the file is refused or when the dossier already holds entries
 * its starting state (its baseline) did not hold: the key is played from the template again first.
 * « Enregistrer comme corrigé » stays a gesture of its own.
 */
final readonly class SageAnswerKeyImport
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionAnswerKeyRepository $answerKeys,
        private SageDeposits $deposits,
        private AnswerKeys $doors,
        private FecDepositWriter $writer,
        private AuditTrail $auditTrail,
    ) {
    }

    /**
     * @return array{written: int, present: int, setAside: int}
     *
     * @throws MissionRefused
     */
    public function import(Mission $mission, string $bytes, string $fileName, User|string $teacher): array
    {
        if (!$mission->isOnSage()) {
            throw new \LogicException('An answer key is imported from Sage for a mission played on Sage.');
        }
        $answerKey = $this->answerKeys->findOneByMission($mission);
        $copy = $answerKey?->getDossier();
        if (null === $answerKey || null === $copy) {
            throw MissionRefused::of(['sage' => 'Jouez d’abord la mission dans le dossier du corrigé : l’export de Sage s’y ajoute.']);
        }
        $rows = array_values($this->doors->entryRowsById($copy));
        if ([] !== AnswerKeyReading::expected($rows, $answerKey->getBaseline(), [])) {
            throw MissionRefused::of(['sage' => 'Le dossier du corrigé contient déjà des écritures : supprimez-le et rejouez-le depuis le modèle avant d’importer.']);
        }
        $plan = $this->deposits->plan($mission, $copy, $bytes, $fileName);
        if ($plan instanceof SageFecRefusal) {
            throw MissionRefused::of(['sage' => $plan->message]);
        }
        [, $written] = $plan;

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $count = $this->writer->write($copy, $written->accounts, $written->journals, $written->thirdParties, $written->entries, $teacher);
            $this->auditTrail->record(AuditAction::MissionChanged, $teacher, 'mission', (string) $mission->getId(), \sprintf(
                'Mission « %s » : corrigé importé depuis l’export Sage « %s » (%d écriture%s, %d écartée%s)',
                $mission->getTitle(),
                mb_substr($fileName, 0, 120),
                $count,
                $count > 1 ? 's' : '',
                \count($written->setAside),
                \count($written->setAside) > 1 ? 's' : '',
            ));
            $this->entityManager->flush();
            $connection->commit();
        } catch (FecDepositRefused $refused) {
            $connection->rollBack();
            $this->entityManager->clear();

            throw MissionRefused::of(['sage' => $refused->getMessage()]);
        } catch (\Throwable $failure) {
            $connection->rollBack();
            $this->entityManager->clear();

            throw $failure;
        }

        return ['written' => $count, 'present' => \count($written->present), 'setAside' => \count($written->setAside)];
    }
}
