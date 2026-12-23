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
 * them (Dossier::$deliveredAs); before, their history says it - its first line, written by the command at the
 * template's date - whatever their cards say since: a name alone is anybody's.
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
     * The templates installed for that one of the source's before they were marked: of its company, nobody's copy.
     *
     * @return list<Dossier>
     */
    public function unmarked(DemoInstaller $installer, bool $year): array
    {
        $company = $installer->company();
        $created = ['action' => AuditAction::DossierCreated, 'actor' => null, 'actorName' => self::ACTOR, 'dossierDate' => $installer->dateOf($year)];

        return array_values(array_filter($this->dossiers->findCommonTemplates(), fn (Dossier $one): bool => null === $one->getDeliveredAs()
            && null === $one->getSourceTemplate()
            && null === $one->getBuildState()
            && $one->getCompany()->getDenomination() === $company->getDenomination()
            && $one->getCompany()->getSiren() === $company->getSiren()
            && 1 === $this->entityManager->getRepository(AuditEvent::class)->count(['dossierId' => $one->getId(), ...$created])));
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
