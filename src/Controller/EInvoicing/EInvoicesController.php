<?php

declare(strict_types=1);

namespace App\Controller\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Repository\EInvoicing\EInvoiceStatusRepository;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\EInvoicing\Platform\IssuedEInvoiceRow;
use App\Service\EInvoicing\Platform\IssuedEInvoices;
use App\Service\EInvoicing\Platform\ReceivedEInvoiceRow;
use App\Service\EInvoicing\Platform\ReceivedEInvoices;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\QueryValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pièces › Factures électroniques › Reçues (step 6.3g), › Émises and › Statuts du cycle de vie (lot 6, step 6.3e): the invoices the
 * dossier deposited on the simulated platform, each with its latest status, filtered by status or « à traiter »
 * (refused or rejected and not cancelled yet; payments left to declare by 212 Encaissée, listed from level A);
 * every status of the dossier's invoices by date, each leading to its invoice. Reading: SALES_READ.
 */
#[Route('/d/{dossier}/documents/einvoices', requirements: ['dossier' => '\d+'])]
final class EInvoicesController extends AbstractController
{
    #[Route('/issued', name: 'app_einvoices_issued', methods: ['GET'])]
    public function issued(Dossier $dossier, Request $request, IssuedEInvoices $issued, AssistanceLevels $levels): Response
    {
        $this->readable($dossier);
        $declares = Assistance::at($levels->for($dossier))->listsPaymentsToDeclare();
        $rows = $issued->rows($dossier);
        if (!$declares) {
            $rows = array_map(static fn (IssuedEInvoiceRow $row): IssuedEInvoiceRow => new IssuedEInvoiceRow($row->einvoice, $row->customer, $row->total, $row->latest, $row->awaitsCancellation, null), $rows);
        }
        $status = LifecycleStatus::tryFrom(QueryValue::nullableInt($request, 'status') ?? 0);
        $todo = QueryValue::bool($request, 'todo');
        $counts = ['all' => \count($rows), 'todo' => \count(array_filter($rows, static fn (IssuedEInvoiceRow $row): bool => $row->isToHandle()))];
        $present = [];
        foreach ($rows as $row) {
            $code = $row->latestCode();
            if (null !== $code) {
                $present[$code->value] = ($present[$code->value] ?? 0) + 1;
            }
        }
        ksort($present);
        $shown = array_values(array_filter($rows, static fn (IssuedEInvoiceRow $row): bool => (!$todo || $row->isToHandle()) && (null === $status || $status === $row->latestCode())));

        return $this->render('einvoicing/issued.html.twig', [
            'dossier' => $dossier,
            'einvoice_rows' => $shown,
            'counts' => $counts,
            'present' => array_map(static fn (int $value, int $count): array => ['status' => LifecycleStatus::from($value), 'count' => $count], array_keys($present), $present),
            'status' => $status,
            'todo' => $todo,
            'declares' => $declares,
        ]);
    }

    /**
     * › Reçues (step 6.3g): the invoices the platform made available to the dossier, filtered by latest status or
     * « à traiter » (made available with no answer, disputed, suspended, completed by the supplier). Reading:
     * PURCHASES_READ.
     */
    #[Route('/received', name: 'app_einvoices_received', methods: ['GET'])]
    public function received(Dossier $dossier, Request $request, ReceivedEInvoices $received): Response
    {
        if (!$this->isGranted(DossierRightVoter::PURCHASES_READ, $dossier)) {
            throw new NotFoundHttpException('Not allowed by the profile.');
        }
        $rows = $received->rows($dossier);
        $status = LifecycleStatus::tryFrom(QueryValue::nullableInt($request, 'status') ?? 0);
        $todo = QueryValue::bool($request, 'todo');
        $present = [];
        foreach ($rows as $row) {
            $code = $row->latestCode();
            if (null !== $code) {
                $present[$code->value] = ($present[$code->value] ?? 0) + 1;
            }
        }
        ksort($present);

        return $this->render('einvoicing/received.html.twig', [
            'dossier' => $dossier,
            'einvoice_rows' => array_values(array_filter($rows, static fn (ReceivedEInvoiceRow $row): bool => (!$todo || $row->isToHandle()) && (null === $status || $status === $row->latestCode()))),
            'counts' => ['all' => \count($rows), 'todo' => \count(array_filter($rows, static fn (ReceivedEInvoiceRow $row): bool => $row->isToHandle()))],
            'present' => array_map(static fn (int $value, int $count): array => ['status' => LifecycleStatus::from($value), 'count' => $count], array_keys($present), $present),
            'status' => $status,
            'todo' => $todo,
        ]);
    }

    #[Route('/statuses', name: 'app_einvoices_statuses', methods: ['GET'])]
    public function statuses(Dossier $dossier, Request $request, EInvoiceStatusRepository $repository): Response
    {
        $this->readable($dossier);
        $mandatory = QueryValue::bool($request, 'mandatory');
        $statuses = $repository->findOfDossier($dossier);
        $all = \count($statuses);
        if ($mandatory) {
            $statuses = array_values(array_filter($statuses, static fn (EInvoiceStatus $status): bool => $status->getCode()->isMandatory()));
        }
        usort($statuses, static fn (EInvoiceStatus $a, EInvoiceStatus $b): int => [$b->getPostedOn(), $b->getId()] <=> [$a->getPostedOn(), $a->getId()]);

        return $this->render('einvoicing/statuses.html.twig', [
            'dossier' => $dossier,
            'statuses' => $statuses,
            'mandatory' => $mandatory,
            'all' => $all,
        ]);
    }

    private function readable(Dossier $dossier): void
    {
        if (!$this->isGranted(DossierRightVoter::SALES_READ, $dossier)) {
            throw new NotFoundHttpException('Not allowed by the profile.');
        }
    }
}
