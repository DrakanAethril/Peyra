<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Dossier\BuildOperationKind;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Accounting\Closing\ClosingRefused;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Validation\BuildBase;
use App\Service\Mission\AnswerKey\MissionBuilder;
use App\Service\Mission\AnswerKey\MissionMarkerFacts;
use App\Service\Mission\MissionEraser;
use App\Service\Mission\MissionRefused;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The chunk `missions` (conception § 17.5.4, step 10.9): each mission installed on the template by MissionBuilder, in its
 * author's name - its pièces, the mission, its answer key replayed and recorded -, given to nobody. Its markers read the
 * construction beside the template (MissionMarkerFacts): the sales' numbers the chunks gave their `ref`, the purchases
 * printed on no pièce (their totals from the validator's previews, the generator's own), the loans' tables.
 *
 * A mission is kept on the chunk as soon as it exists: it lives outside the template, so a return to the chunk's step
 * point does not take it away - undo() deletes them, with their answer key's copy (MissionEraser), after that return.
 */
final readonly class DossierBuildMissions
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionBuilder $builder,
        private DossierBuildHistory $history,
        private DossierBuildChunkRepository $chunks,
        private MissionEraser $eraser,
    ) {
    }

    /** @throws DossierBuildInstallFailed */
    public function install(Dossier $template, MissionsChunk $chunk, User $by, DossierBuildChunk $received, \DateTimeImmutable $now): void
    {
        $facts = $this->facts($received);
        foreach ($chunk->missions as $i => $mission) {
            $key = $mission->sheet->text('key');
            $what = \sprintf('La mission « %s »', $key);
            try {
                $this->builder->install($template, $mission, $facts, $by, $now, 'missions['.$i.']', function (Mission $created) use ($received, $key): void {
                    $received->recordMission($key, (int) $created->getId());
                    $this->entityManager->flush();
                });
            } catch (\InvalidArgumentException $refused) {
                throw DossierBuildInstallFailed::door($what, [$refused->getMessage()]);
            } catch (MissionRefused $refused) {
                throw DossierBuildInstallFailed::door($what, [] === $refused->errors ? [$refused->getMessage()] : array_values($refused->errors));
            } catch (ClosingRefused $refused) {
                throw DossierBuildInstallFailed::door($what, $refused->reasons);
            }
        }
    }

    /** The missions a chunk created, deleted with their answer key's copy once the template went back before it. */
    public function undo(int $chunkId): void
    {
        $chunk = $this->chunks->find($chunkId);
        foreach ($chunk?->getMissions() ?? [] as $missionId) {
            $mission = $this->entityManager->find(Mission::class, $missionId);
            if (null !== $mission) {
                $this->eraser->delete($mission); // clears the unit of work
            }
        }
        $chunk = $this->chunks->find($chunkId);
        if (null !== $chunk && [] !== $chunk->getMissions()) {
            $chunk->forgetMissions();
            $this->entityManager->flush();
        }
    }

    private function facts(DossierBuildChunk $received): MissionMarkerFacts
    {
        $refs = [];
        foreach ($this->chunks->findInstalled($received->getBuild()) as $installed) {
            $refs += $installed->getRefs();
        }
        $purchases = [];
        $loans = [];
        $base = $received->getBuild()->getBase();
        // A prolongation's copy keeps the loans of the constructions it comes from.
        foreach (null === $base ? [] : BuildBase::fromArray($base)->loans as $loan) {
            $loans[$loan->text('code')] = ['schedule' => DossierBuildAssembly::schedule($loan), 'first' => $loan->date('first_due_on'), 'released' => $loan->date('released_on')];
        }
        foreach ($this->history->pairs($received->getBuild()) as [$document, $preview]) {
            foreach ($preview->pieces as $piece) {
                if (\in_array($piece['kind'], [BuildOperationKind::Purchase->value, BuildOperationKind::PurchaseCredit->value, BuildOperationKind::Asset->value], true)) {
                    $purchases[$piece['thirdParty'].'|'.$piece['number']] = ['ht' => $piece['excludingTax'], 'tva' => $piece['vat'], 'ttc' => $piece['includingTax']];
                }
            }
            $chunk = $document->chunk;
            if ($chunk instanceof OpeningChunk) {
                foreach ($chunk->loans as $loan) {
                    $loans[$loan->text('code')] = ['schedule' => DossierBuildAssembly::schedule($loan), 'first' => $loan->date('first_due_on'), 'released' => $loan->date('released_on')];
                }
            } elseif ($chunk instanceof OperationsChunk) {
                foreach ($chunk->operations as $operation) {
                    if (BuildOperationKind::Loan === $operation->kind) {
                        $loans[$operation->facts->text('code')] = ['schedule' => DossierBuildAssembly::schedule($operation->facts), 'first' => $operation->facts->date('first_due_on'), 'released' => $operation->date];
                    }
                }
            }
        }

        return new MissionMarkerFacts($refs, $purchases, $loans);
    }
}
