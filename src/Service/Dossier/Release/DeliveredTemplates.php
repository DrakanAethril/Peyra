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
 * Since step 14.3 the mark and that first line carry the version (DeliveredVersions).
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
     * When each template delivered as that one of the source's was installed, by its number, and under which key (null
     * before step 14.3) - those deleted since included: the trail outlives its dossier.
     *
     * @return array<int, array{at: \DateTimeImmutable, delivered: ?string}>
     */
    public function installed(DemoInstaller $installer, bool $year): array
    {
        $lines = $this->entityManager->getRepository(AuditEvent::class)->findBy([
            'action' => AuditAction::DossierCreated, 'actor' => null, 'actorName' => self::ACTOR,
            'summary' => DemoInstaller::firstLine($installer->company()), 'dossierDate' => $installer->dateOf($year),
        ], ['id' => 'ASC']);
        $installed = [];
        foreach ($lines as $line) {
            $delivered = $line->getDetails()['delivered'] ?? null;
            $installed[(int) $line->getDossierId()] = ['at' => $line->getOccurredAt(), 'delivered' => \is_string($delivered) ? $delivered : null];
        }

        return $installed;
    }

    /**
     * The former versions of that one of the source's: in the common library, nobody's copy, bearing an earlier version's key,
     * or none when they were installed before they were marked.
     *
     * @return list<Dossier>
     */
    public function former(DemoInstaller $installer, bool $year): array
    {
        $installed = $this->installed($installer, $year);

        return array_values(array_filter($this->dossiers->findCommonTemplates(), static fn (Dossier $one): bool => (null === $one->getDeliveredAs() ? isset($installed[(int) $one->getId()]) : $installer->isFormerKey($one->getDeliveredAs(), $year))
            && null === $one->getSourceTemplate()
            && null === $one->getBuildState()));
    }

    /** The template the source's missions are played on: the marked one, or the one unmarked whose content nobody changed - unless this release replaces it. */
    public function current(DemoInstaller $installer, bool $year): ?Dossier
    {
        $marked = $installer->findDelivered($year);
        if (null !== $marked || $installer->version() > 1) {
            return $marked;
        }
        $unmarked = $this->former($installer, $year);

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
