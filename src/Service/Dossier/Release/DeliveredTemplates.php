<?php

declare(strict_types=1);

namespace App\Service\Dossier\Release;

use App\Entity\Audit\AuditEvent;
use App\Entity\Dossier\Dossier;
use App\Enum\Audit\AuditAction;
use App\Repository\Dossier\DossierRepository;
use App\Service\Dossier\Demo\DemoInstaller;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Which templates of the common library are surely those Peyra's installation made (step 12.4). Since that step it marks
 * them (Dossier::$deliveredAs); before, their history says it - its first line, written by the command, with the company's
 * name and the template's date - whatever their card, their fiche or their date say since: a name alone is anybody's.
 */
final readonly class DeliveredTemplates
{
    /** The command the installations sign the histories with, the release tasks' included. */
    public const string ACTOR = 'app:demo:install';

    /** What a history may say of a person without the template having changed (a mission lives beside it). */
    private const array READING = [
        AuditAction::DossierOpened, AuditAction::RestorePointPosed, AuditAction::RestorePointFailed, AuditAction::RestorePointDeleted,
        AuditAction::MissionCreated, AuditAction::MissionChanged, AuditAction::MissionAnswerKeyRecorded, AuditAction::MissionAnswerKeyReviewed,
    ];

    public function __construct(private DossierRepository $dossiers, private EntityManagerInterface $entityManager)
    {
    }

    /**
     * When each template delivered as that one of the source's was installed, by its number - those deleted since included:
     * the trail outlives its dossier.
     *
     * @return array<int, \DateTimeImmutable>
     */
    public function installed(DemoInstaller $installer, bool $year): array
    {
        $lines = $this->entityManager->getRepository(AuditEvent::class)->findBy([
            'action' => AuditAction::DossierCreated, 'actor' => null, 'actorName' => self::ACTOR,
            'summary' => DemoInstaller::firstLine($installer->company()), 'dossierDate' => $installer->dateOf($year),
        ], ['id' => 'ASC']);
        $installed = [];
        foreach ($lines as $line) {
            $installed[(int) $line->getDossierId()] = $line->getOccurredAt();
        }

        return $installed;
    }

    /**
     * The templates installed for that one of the source's before they were marked: in the common library, nobody's copy.
     *
     * @return list<Dossier>
     */
    public function unmarked(DemoInstaller $installer, bool $year): array
    {
        $installed = $this->installed($installer, $year);

        return array_values(array_filter($this->dossiers->findCommonTemplates(), static fn (Dossier $one): bool => isset($installed[(int) $one->getId()])
            && null === $one->getDeliveredAs()
            && null === $one->getSourceTemplate()
            && null === $one->getBuildState()));
    }

    /** The template the source's missions are played on: the marked one, or the one unmarked whose content nobody changed. */
    public function current(DemoInstaller $installer, bool $year): ?Dossier
    {
        $marked = $installer->findDelivered($year);
        if (null !== $marked) {
            return $marked;
        }
        $unmarked = $this->unmarked($installer, $year);

        return 1 === \count($unmarked) && !$this->isTouched($unmarked[0], AuditAction::TemplateCardChanged) ? $unmarked[0] : null;
    }

    /** Whether a person changed anything in the template or on its card, `$beside` a gesture left out of the question. */
    public function isTouched(Dossier $template, ?AuditAction $beside = null): bool
    {
        $lines = $this->entityManager->createQuery('SELECT COUNT(e.id) FROM '.AuditEvent::class.' e WHERE e.dossierId = :id AND e.actor IS NOT NULL AND e.action NOT IN (:reading)')
            ->setParameter('id', $template->getId())
            ->setParameter('reading', null === $beside ? self::READING : [...self::READING, $beside])
            ->getSingleScalarResult();

        return !is_numeric($lines) || (int) $lines > 0;
    }
}
