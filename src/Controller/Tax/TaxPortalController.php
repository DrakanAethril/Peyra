<?php

declare(strict_types=1);

namespace App\Controller\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Tax\VatFiling;
use App\Enum\Tax\FiscalDeadlineState;
use App\Enum\Tax\VatReturnState;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Corporate\CorporateTaxSlip;
use App\Service\Tax\Liasse\Liasses;
use App\Service\Tax\Portal\VatFilings;
use App\Service\Tax\Vat\VatPeriod;
use App\Service\Tax\Vat\VatReturns;
use App\Service\Tax\Vat\VatWorkbench;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Fiscalité › Échéancier fiscal and Portail fiscal (simulé) (step 3.2; design-ux.md §§ 3.2 and 4.6,
 * A13): the deadlines of the exercise at the dossier's date, the corporate tax's relevés among them (3.7a); the simulated « espace professionnel »
 * - identification, alerts, returns to file, history -; a return's télédéclaration (« Déposer la
 * déclaration », Ctrl Entrée after the confirmation bar, TAX_ENTER), rejected with its motives
 * (explained at level G) and nothing kept, or accepted with its acknowledgement; the télépaiement of
 * the VAT due; the tax return (3.7b) to file and filed; and, for a teacher, the filed return compared line by line with the CA3 the books give.
 * Reading: TAX_READ. Nothing leaves Peyra.
 */
#[Route('/d/{dossier}/tax', requirements: ['dossier' => '\d+'])]
final class TaxPortalController extends AbstractController
{
    #[Route('/calendar', name: 'app_tax_calendar', methods: ['GET'])]
    public function calendar(Dossier $dossier, VatReturns $returns, VatFilings $filings, CorporateTaxReturns $corporate, AssistanceLevels $levels): Response
    {
        $this->denyUnless(DossierRightVoter::TAX_READ, $dossier);

        return $this->render('tax/portal/calendar.html.twig', [
            'dossier' => $dossier,
            'settings' => $returns->settingsOf($dossier),
            'deadlines' => $filings->calendar($dossier),
            'corporate_slips' => $this->corporateSlips($dossier, $corporate, $levels),
        ]);
    }

    #[Route('/portal', name: 'app_tax_portal', methods: ['GET'])]
    public function portal(Dossier $dossier, VatReturns $returns, VatFilings $filings, CorporateTaxReturns $corporate, Liasses $liasses, AssistanceLevels $levels): Response
    {
        $this->denyUnless(DossierRightVoter::TAX_READ, $dossier);
        $deadlines = $filings->calendar($dossier);
        $slips = $this->corporateSlips($dossier, $corporate, $levels);

        return $this->render('tax/portal/portal.html.twig', [
            'dossier' => $dossier,
            'settings' => $returns->settingsOf($dossier),
            'alerts' => array_values(array_filter($deadlines, static fn (array $row): bool => $row['state']->isAlert())),
            'to_file' => array_values(array_filter($deadlines, static fn (array $row): bool => VatReturnState::Prepared === $row['return']?->getState())),
            'history' => $filings->history($dossier),
            'corporate_slips' => array_values(array_filter($slips, static fn (CorporateTaxSlip $slip): bool => FiscalDeadlineState::Upcoming !== $slip->state)),
            'liasse_exercise' => $liasses->isBuiltFor($dossier) ? $liasses->exercise($dossier) : null,
            'liasse_filings' => $liasses->history($dossier),
        ]);
    }

    /** « Télédéclaration »: the prepared return as the portal receives it, then « Déposer la déclaration ». */
    #[Route('/portal/vat/{start}', name: 'app_tax_portal_vat', requirements: ['start' => '\d{4}-\d{2}-01'], methods: ['GET', 'POST'])]
    public function telefile(Dossier $dossier, string $start, Request $request, VatReturns $returns, VatFilings $filings, AssistanceLevels $levels, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $bench = $returns->workbench($dossier, $this->period($dossier, $start, $returns));
        if (null !== $filings->filingOf($bench->return)) {
            return $this->redirectToRoute('app_tax_portal_vat_receipt', ['dossier' => $dossier->getId(), 'start' => $start], Response::HTTP_SEE_OTHER);
        }
        $assistance = Assistance::at($levels->for($dossier));
        $faults = [];
        $status = Response::HTTP_OK;
        if ($request->isMethod('POST')) {
            if (!$this->isGranted(DossierRightVoter::TAX_ENTER, $dossier) || VatReturnState::Prepared !== $bench->state() || !$this->isCsrfTokenValid('vat-filing-'.$dossier->getId().'-'.$start, $request->request->getString('_token'))) {
                throw new NotFoundHttpException('Not yours to file.');
            }
            $outcome = $filings->file($dossier, $bench, $me, $assistance->calculatesVatReturn($this->isGranted('ROLE_TEACHER')));
            if ($outcome instanceof VatFiling) {
                $entityManager->flush();

                return $this->redirectToRoute('app_tax_portal_vat_receipt', ['dossier' => $dossier->getId(), 'start' => $start], Response::HTTP_SEE_OTHER);
            }
            $faults = $outcome;
            $status = Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        return $this->render('tax/portal/file.html.twig', [
            'dossier' => $dossier,
            'bench' => $bench,
            'declared' => $bench->declared(),
            'due_on' => $filings->dueOn($dossier, $bench->period),
            'faults' => $faults,
            'explained' => $assistance->explainsPortalRejections(),
        ], new Response(status: $status));
    }

    #[Route('/portal/vat/{start}/receipt', name: 'app_tax_portal_vat_receipt', requirements: ['start' => '\d{4}-\d{2}-01'], methods: ['GET'])]
    public function receipt(Dossier $dossier, string $start, VatReturns $returns, VatFilings $filings): Response
    {
        [$bench, $filing] = $this->filed($dossier, $start, $returns, $filings);

        return $this->render('tax/portal/receipt.html.twig', [
            'dossier' => $dossier,
            'bench' => $bench,
            'filing' => $filing,
            'declared' => $bench->declared(),
        ]);
    }

    /** « Payer » (télépaiement simulé): the order, and the payment entry of the liquidation taken up, never a second one. */
    #[Route('/portal/vat/{start}/payment', name: 'app_tax_portal_vat_payment', requirements: ['start' => '\d{4}-\d{2}-01'], methods: ['POST'])]
    public function pay(Dossier $dossier, string $start, Request $request, VatReturns $returns, VatFilings $filings, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        [$bench, $filing] = $this->filed($dossier, $start, $returns, $filings);
        if (!$this->isGranted(DossierRightVoter::TAX_ENTER, $dossier) || $filing->isPaid() || $filing->getAmountDue() <= 0 || !$this->isCsrfTokenValid('vat-payment-'.$dossier->getId().'-'.$start, $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Nothing to pay here.');
        }
        $this->addFlash('status', $filings->pay($dossier, $filing, $bench, $me));
        $entityManager->flush();

        return $this->redirectToRoute('app_tax_portal_vat_receipt', ['dossier' => $dossier->getId(), 'start' => $start], Response::HTTP_SEE_OTHER);
    }

    /** The teacher's correction by comparison: the filed return line by line against the CA3 the books give, and the cadrage. */
    #[Route('/portal/vat/{start}/comparison', name: 'app_tax_portal_vat_comparison', requirements: ['start' => '\d{4}-\d{2}-01'], methods: ['GET'])]
    public function comparison(Dossier $dossier, string $start, VatReturns $returns, VatFilings $filings): Response
    {
        if (!$this->isGranted('ROLE_TEACHER')) {
            throw new NotFoundHttpException('The comparison is the teacher’s.');
        }
        [$bench, $filing] = $this->filed($dossier, $start, $returns, $filings);
        $declared = $bench->declared();

        return $this->render('tax/portal/comparison.html.twig', [
            'dossier' => $dossier,
            'bench' => $bench,
            'filing' => $filing,
            'declared' => $declared,
            'books_ca3' => $bench->computation->values,
            'checks' => $bench->checks($declared),
        ]);
    }

    /** @return array{0: VatWorkbench, 1: VatFiling} */
    private function filed(Dossier $dossier, string $start, VatReturns $returns, VatFilings $filings): array
    {
        $bench = $returns->workbench($dossier, $this->period($dossier, $start, $returns));

        return [$bench, $filings->filingOf($bench->return) ?? throw new NotFoundHttpException('Not filed.')];
    }

    private function period(Dossier $dossier, string $start, VatReturns $returns): VatPeriod
    {
        $this->denyUnless(DossierRightVoter::TAX_READ, $dossier);
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $start);

        return (false === $day ? null : $returns->period($dossier, $day)) ?? throw new NotFoundHttpException('No such period.');
    }

    /** @return list<CorporateTaxSlip> the corporate tax's relevés at the dossier's date (step 3.7a) */
    private function corporateSlips(Dossier $dossier, CorporateTaxReturns $corporate, AssistanceLevels $levels): array
    {
        $assistance = Assistance::at($levels->for($dossier));

        return $corporate->slipsAt($dossier, $assistance->prefillsTaxResult(), $assistance->calculatesCorporateTax($this->isGranted('ROLE_TEACHER')));
    }

    private function denyUnless(string $attribute, Dossier $dossier): void
    {
        if (!$this->isGranted($attribute, $dossier)) {
            throw new NotFoundHttpException('Taxes closed to this profile.');
        }
    }
}
