<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Entity\Audit\AuditEvent;
use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Enum\Audit\AuditAction;
use App\Enum\Mission\MissionModule;
use App\Repository\Audit\AuditEventRepository;
use App\Service\Audit\DossierTrailCriteria;
use App\Service\Audit\DossierTrailExport;
use App\Service\Shared\Export\ExportTable;

/**
 * The piste d'audit of an archive: the screen's export, less the lines that would tell what the archive must not
 * (step 6.4, rule 2) - for whoever takes it, since an archive is handed on: the errors slipped into the pièces, the
 * pièces to come, what the mission's teacher prepares and marks -, and less those of the modules the scope leaves out.
 */
final readonly class TakeAwayTrail
{
    private const array WITHHELD = [
        AuditAction::DocumentArrivalScheduled, AuditAction::DocumentErrorSlipped, AuditAction::DocumentErrorRemoved,
        AuditAction::DocumentProposalFixed, AuditAction::DocumentDuplicateAdded, AuditAction::DocumentDuplicateWithdrawn, AuditAction::DocumentWithdrawn,
        AuditAction::MissionCreated, AuditAction::MissionChanged, AuditAction::MissionAnswerKeyRecorded,
        AuditAction::MissionAnswerKeyReviewed, AuditAction::MissionAssessed,
    ];

    /** The modules an action's family belongs to, by the prefix of its value: one open is enough. Other families belong to none. */
    private const array FAMILIES = [
        'accounting' => [MissionModule::Accounting],
        'document' => [MissionModule::Documents],
        'banking' => [MissionModule::Bank, MissionModule::Sales, MissionModule::Purchases],
        'sales' => [MissionModule::Sales, MissionModule::Purchases],
        'inventory' => [MissionModule::Purchases],
        'einvoicing' => [MissionModule::Sales, MissionModule::Purchases],
        'payroll' => [MissionModule::Payroll],
        'assets' => [MissionModule::Closing],
        'closing' => [MissionModule::Closing],
        'tax' => [MissionModule::Tax],
        'analytics' => [MissionModule::Steering],
        'finance' => [MissionModule::Steering],
    ];

    public function __construct(private AuditEventRepository $events)
    {
    }

    /** @param list<Document> $pieces every pièce of the dossier, arrived or not */
    public function table(Dossier $dossier, TakeAwayScope $scope, array $pieces): ExportTable
    {
        [$arrived, $toCome] = [[], []];
        foreach ($pieces as $piece) {
            if ($piece->getReceivedOn() > $dossier->getDossierDate()) {
                $toCome[] = $piece;
            } else {
                $arrived[] = $piece->getFileName();
            }
        }
        $ids = array_map(static fn (Document $piece): ?int => $piece->getId(), $toCome);
        $files = array_diff(array_map(static fn (Document $piece): string => $piece->getFileName(), $toCome), $arrived);

        return DossierTrailExport::table(array_values(array_filter(
            $this->events->findDossierAll((int) $dossier->getId(), DossierTrailCriteria::read([])),
            static fn (AuditEvent $event): bool => self::keeps($event->getAction(), $scope)
                // A line of a template about a pièce to come names it by its id, or by its file when it was deposited or generated.
                && !\in_array($event->getDetails()['document'] ?? 0, $ids, true) && !\in_array($event->getDetails()['file'] ?? null, $files, true),
        )));
    }

    public static function keeps(AuditAction $action, TakeAwayScope $scope): bool
    {
        $modules = self::FAMILIES[explode('.', $action->value)[0]] ?? [];

        return !\in_array($action, self::WITHHELD, true) && ([] === $modules || $scope->opens(...$modules));
    }
}
