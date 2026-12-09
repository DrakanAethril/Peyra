<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Dossier\DistributionCopyState;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Service\Accounting\Closing\ClosingRefused;
use App\Service\Dossier\Build\Format\BuildDocumentReader;
use App\Service\Dossier\Build\Format\Chunk\BuildMission;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\Mission\MissionRefused;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What the gift of a built mission plays in the dossiers it is given to (lot 10, step 10.16a, A-VERIFIER 10.9 and
 * 10.10a): the answer key of a mission written in `peyra-dossier/1` starts from the template carried to the mission's
 * date, its `setup` played (MissionBuilder) - so a student's dossier must start from the same state. At the gift, the
 * distribution's ready dossiers are carried to the mission's date by « Avancer la date des dossiers »
 * (Distributions::moveDate(), the screen's door, its history written), then the setup is played in each through the
 * doors of the screens (AnswerGestures::playBuilt()), as the demonstration's payroll missions do. The automatic check
 * of a construction rehearses the same on the template (rehearse()).
 *
 * A mission written at the screen has no document: nothing is played. Beside AnswerKeys because it plays a mission's
 * gestures (AnswerKeyStaysHomeTest).
 */
final readonly class MissionSetups
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DistributionCopyRepository $copies,
        private Distributions $distributions,
        private DossierDates $dates,
        private DossierContext $context,
        private AnswerGestures $gestures,
    ) {
    }

    /** The mission as its document wrote it, null for one written at the screen. */
    public function written(Mission $mission): ?BuildMission
    {
        $built = $mission->getBuilt();

        return null === $built ? null : BuildDocumentReader::mission($built['document']);
    }

    /** Why the mission cannot be given to the distribution now, null when it can. */
    public function refusal(Mission $mission, Distribution $distribution): ?string
    {
        if (null === $mission->getBuilt()) {
            return null;
        }
        foreach ($this->copies->findByDistribution($distribution) as $copy) {
            if (\in_array($copy->getState(), [DistributionCopyState::Waiting, DistributionCopyState::Copying], true)) {
                return 'Des dossiers de cette distribution sont encore en copie : la mission se donne quand ils sont prêts, pour que chacun parte du même état.';
            }
        }

        return null;
    }

    /**
     * The distribution's ready dossiers carried to the mission's date and its setup played in each; a door that refuses
     * in one dossier is thrown as MissionRefused naming it. The caller holds the transaction.
     *
     * @throws MissionRefused
     */
    public function play(Mission $mission, Distribution $distribution, User $actor, \DateTimeImmutable $now): void
    {
        $written = $this->written($mission);
        if (null === $written) {
            return;
        }
        $this->distributions->moveDate($distribution, $written->sheet->date('date'), $actor, $now, static fn (): bool => true);
        if ([] === $written->setup) {
            return;
        }
        $taskKeys = $mission->getBuilt()['taskKeys'] ?? [];
        foreach ($this->copies->findByDistribution($distribution) as $copy) {
            $dossier = $copy->getDossier();
            if (null === $dossier || DistributionCopyState::Ready !== $copy->getState()) {
                continue;
            }
            try {
                $this->context->within($dossier, fn () => $this->gestures->playBuilt($dossier, $mission, $written->setup, $taskKeys, $actor, $now, 'setup'));
            } catch (\InvalidArgumentException|MissionRefused|ClosingRefused $refused) {
                // No dossier's name: the connector's answers name no student (conception § 17.13).
                throw MissionRefused::of(['distribution' => 'La mise en place de la mission n’a pas pu être jouée dans un dossier de la distribution : '.$refused->getMessage()]);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * The template as the gift would leave a dossier copied from it: carried to the mission's date, its setup played. For
     * the automatic check, inside its rehearsal, in the template's context.
     *
     * @throws \InvalidArgumentException|MissionRefused|ClosingRefused
     */
    public function rehearse(Dossier $template, Mission $mission, User $actor, \DateTimeImmutable $now): void
    {
        $written = $this->written($mission);
        if (null === $written) {
            return;
        }
        $this->dates->move($template, $written->sheet->date('date'), $actor, $now);
        $this->entityManager->flush();
        $this->gestures->playBuilt($template, $mission, $written->setup, $mission->getBuilt()['taskKeys'] ?? [], $actor, $now, 'setup');
        $this->entityManager->flush();
    }
}
