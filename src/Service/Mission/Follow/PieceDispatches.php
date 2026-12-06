<?php

declare(strict_types=1);

namespace App\Service\Mission\Follow;

use App\Entity\Document\Document;
use App\Entity\Document\PieceDispatch;
use App\Entity\Document\PieceDispatchOutcome;
use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Audit\AuditAction;
use App\Repository\Document\DocumentRepository;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Document\Documents;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Mission\MissionRefused;
use App\Service\Shared\Storage\DossierFiles;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of « Envoyer une pièce » (step 2.10; design-ux.md § 4.10): an open pièce of the
 * distribution's template - not a doublon - sent to every dossier of the distribution the teacher
 * may work in. send() records the dispatch and the dossiers to serve; deliverNext() serves one, in one
 * transaction: the pièce copied into it by Documents::sentCopy(), arriving on that dossier's date,
 * or nothing when the dossier already holds it (same nature, number - else file name -, third party
 * and total), so that a pièce copied at the distribution is not received twice. Run in the background
 * by PieceDispatchRunner, one dossier per pass under the dispatch's lock. An exam's distribution is sent
 * nothing (lot 6, step 6.1c).
 */
final readonly class PieceDispatches
{
    public const string FAILURE = 'La pièce n’a pas pu être copiée dans ce dossier.';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Connection $connection,
        private DossierContext $context,
        private DocumentRepository $documents,
        private DossierRepository $dossiers,
        private DistributionCopyRepository $copies,
        private DossierFiles $files,
        private Documents $doors,
        private AuditTrail $trail,
        private ExamSessionRepository $exams,
        private EInvoicePlatform $platform,
    ) {
    }

    public static function lockName(int $dispatchId): string
    {
        return 'piece-dispatch-'.$dispatchId;
    }

    /** @return list<Document> the template's pièces that can be sent */
    public function offers(Distribution $distribution): array
    {
        $template = $distribution->getTemplate();

        return null === $template ? [] : $this->context->within($template, fn (): array => $this->documents->findSendable($template));
    }

    /**
     * @param callable(Dossier): bool $may whether the teacher may work in a dossier of the distribution
     *
     * @throws MissionRefused
     */
    public function send(Distribution $distribution, ?int $documentId, callable $may, User $teacher, \DateTimeImmutable $now): PieceDispatch
    {
        if (null !== $this->exams->findOneByDistribution($distribution)) {
            throw MissionRefused::of(['piece' => 'Aucune pièce n’est envoyée à une épreuve.']);
        }
        $source = null;
        foreach ($this->offers($distribution) as $offer) {
            if ($offer->getId() === $documentId) {
                $source = $offer;
            }
        }
        if (null === $source) {
            throw MissionRefused::of(['piece' => 'Choisissez une pièce à traiter du dossier modèle.']);
        }
        $targets = [];
        foreach ($this->copies->findByDistribution($distribution) as $copy) {
            $dossier = $copy->getDossier();
            if (null !== $dossier && $may($dossier)) {
                $targets[] = (int) $dossier->getId();
            }
        }
        if ([] === $targets) {
            throw MissionRefused::of(['piece' => 'Aucun dossier de la distribution ne peut la recevoir : aucun n’est prêt, ou vous n’enseignez pas dans la classe de leurs étudiants cette année.']);
        }
        $label = self::label($source);
        $dispatch = new PieceDispatch($distribution, (int) $source->getId(), $label, $teacher, $now, $targets);
        $this->entityManager->persist($dispatch);
        $this->trail->record(AuditAction::PieceDispatched, $teacher, 'distribution', (string) $distribution->getId(), \sprintf('Pièce %s envoyée à %d %s de « %s »', $label, \count($targets), \count($targets) > 1 ? 'dossiers' : 'dossier', $distribution->getTitle()), ['document' => $source->getId(), 'dossiers' => $targets]);
        $this->entityManager->flush();

        return $dispatch;
    }

    /** Serves the next dossier of the dispatch; false when none is left. Flushed here. */
    public function deliverNext(PieceDispatch $dispatch): bool
    {
        $pending = $dispatch->getPending();
        if ([] === $pending) {
            return false;
        }
        $dossierId = $pending[0];
        $target = $this->dossiers->find($dossierId);
        $template = $dispatch->getDistribution()->getTemplate();
        $source = null === $template ? null : $this->context->within($template, fn (): ?Document => $this->documents->findOneInDossier($template, $dispatch->getSourceDocumentId()));
        if (null === $target || null === $template || null === $source) {
            $dispatch->settle($dossierId, PieceDispatchOutcome::Failed, null === $target ? 'Ce dossier n’existe plus.' : 'La pièce n’est plus dans le dossier modèle.');
            $this->entityManager->flush();

            return true;
        }
        $bytes = $this->files->read((int) $template->getId(), $source->getFileKey());
        $written = null;
        try {
            $this->connection->transactional(function () use ($dispatch, $dossierId, $target, $source, $bytes, &$written): void {
                $this->context->within($target, function () use ($dispatch, $dossierId, $target, $source, $bytes, &$written): void {
                    if ($this->holds($target, $source)) {
                        $dispatch->settle($dossierId, PieceDispatchOutcome::Skipped);
                    } else {
                        $written = $this->doors->sentCopy($source, $bytes, $target, $dispatch->getSentBy())->getFileKey();
                        $dispatch->settle($dossierId, PieceDispatchOutcome::Delivered);
                    }
                    $this->entityManager->flush();
                    $this->platform->receiveDue($target, $dispatch->getSentAt()); // a Factur-X arrives through the platform (step 6.3f)
                });
            });
        } catch (\Throwable $exception) {
            if (null !== $written) {
                $this->files->deleteKeys($dossierId, [$written]);
            }
            throw $exception;
        }

        return true;
    }

    /** One dossier given up after a failure the runner caught: said on the dispatch. */
    public function fail(PieceDispatch $dispatch): void
    {
        $pending = $dispatch->getPending();
        if ([] !== $pending) {
            $dispatch->settle($pending[0], PieceDispatchOutcome::Failed, self::FAILURE);
            $this->entityManager->flush();
        }
    }

    /** « Facture d’achat FA-2604-0007 · Scierie du Haut-Forez »: how the page names a pièce. */
    public static function label(Document $document): string
    {
        $name = $document->getThirdParty()?->getName();

        return $document->getType()->label().' '.($document->getNumber() ?? $document->getFileName()).(null === $name ? '' : ' · '.$name);
    }

    /** Whether the dossier already holds that pièce, arrived or not (read in its context). */
    private function holds(Dossier $target, Document $source): bool
    {
        foreach ($this->documents->findAllInDossier($target) as $held) {
            if ($held->getType() === $source->getType()
                && (null === $source->getNumber() ? $held->getFileName() === $source->getFileName() : $held->getNumber() === $source->getNumber())
                && $held->getThirdParty()?->getCode() === $source->getThirdParty()?->getCode()
                && $held->getTotalIncludingTax()?->cents === $source->getTotalIncludingTax()?->cents) {
                return true;
            }
        }

        return false;
    }
}
