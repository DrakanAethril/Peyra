<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Entity\Mission\Mission;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\EInvoicing\EInvoiceResponseDeliveryRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Service\Dossier\DossierContext;

/**
 * The platform's journal of a mission's programmed answers, read by its author (lot 6, step 6.3j1, Mission ›
 * Facture électronique): in the dossiers of every distribution the mission was given to, for each response,
 * how many statuses it wrote and every one the life cycle set aside - the student, the invoice, the day it
 * fell due and why. Part of the answer key: no student screen reads it (AnswerKeyStaysHomeTest).
 *
 * @phpstan-type SetAside array{name: string, dossier: int, invoice: string, dueOn: \DateTimeImmutable, because: string}
 */
final readonly class CustomerResponseJournal
{
    public function __construct(
        private MissionAssignmentRepository $assignments,
        private DistributionCopyRepository $copies,
        private EInvoiceResponseDeliveryRepository $deliveries,
        private DossierContext $context,
    ) {
    }

    /** @return array<string, array{written: int, setAside: list<SetAside>}> by response key, every response of the mission */
    public function of(Mission $mission): array
    {
        $journal = [];
        foreach ($mission->getCustomerResponses() as $response) {
            $journal[$response->key] = ['written' => 0, 'setAside' => []];
        }
        $dossiers = [];
        $names = [];
        foreach ($this->assignments->findByMission($mission) as $assignment) {
            foreach ($this->copies->findByDistribution($assignment->getDistribution()) as $copy) {
                $dossier = $copy->getDossier();
                if (null !== $dossier) {
                    $dossiers[(int) $dossier->getId()] = $dossier;
                    $names[(int) $dossier->getId()] = $copy->getStudent()?->getSortName() ?? (string) $copy->getGroupName();
                }
            }
        }
        if ([] === $journal || [] === $dossiers) {
            return $journal;
        }
        $deliveries = $this->context->across(array_values($dossiers), fn (): array => $this->deliveries->findOfDossiers(array_values($dossiers), array_keys($journal)));
        foreach ($deliveries as $delivery) {
            $key = $delivery->getResponseKey();
            $because = $delivery->getSkippedBecause();
            if (null === $because) {
                ++$journal[$key]['written'];
                continue;
            }
            $dossier = (int) $delivery->getDossier()->getId();
            $journal[$key]['setAside'][] = ['name' => $names[$dossier] ?? '', 'dossier' => $dossier, 'invoice' => $delivery->getEinvoice()->getNumber(), 'dueOn' => $delivery->getDueOn(), 'because' => $because];
        }

        return $journal;
    }
}
