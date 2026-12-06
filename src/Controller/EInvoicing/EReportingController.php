<?php

declare(strict_types=1);

namespace App\Controller\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\EInvoicing\EReporting\EReportingCodes;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\EReporting\EReportingPeriod;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\PostValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Pièces › Factures électroniques › E-reporting (lot 6, step 6.3h, gabarit E): the calendar of the periods of
 * transactions at the dossier's date, then a period's preparation - the B2C lines by day and category, the
 * international invoices one by one, each leading to its document (G: where each line comes from and why it is
 * there), the domestic B2B invoices shown out of scope -, its draft saved (F10), its deposit in the simulated
 * platform's frame (Ctrl Entrée) and the acknowledgement. Reading: TAX_READ; writing: TAX_ENTER. Every gesture
 * goes through EReportingFilings.
 */
#[Route('/d/{dossier}/documents/einvoices/ereporting', requirements: ['dossier' => '\d+'])]
final class EReportingController extends AbstractController
{
    #[Route('', name: 'app_einvoices_ereporting', methods: ['GET'])]
    public function calendar(Dossier $dossier, EReportingFilings $filings): Response
    {
        $this->readable($dossier);
        $entry = $filings->entryDay($dossier);

        return $this->render('einvoicing/ereporting/calendar.html.twig', [
            'dossier' => $dossier,
            'entry' => $entry,
            'frequency' => null === $entry ? null : $filings->frequency($dossier),
            'periods' => $filings->calendar($dossier),
        ]);
    }

    #[Route('/{start}', name: 'app_einvoices_ereporting_period', requirements: ['start' => '\d{4}-\d{2}-\d{2}'], methods: ['GET', 'POST'])]
    public function period(Dossier $dossier, string $start, Request $request, EReportingFilings $filings, EReportingCodes $codes, AssistanceLevels $levels, #[CurrentUser] User $me): Response
    {
        $this->readable($dossier);
        $period = $this->periodOf($dossier, $start, $filings);
        $editable = $this->isGranted(DossierRightVoter::TAX_ENTER, $dossier);
        $errors = [];
        if ($request->isMethod('POST')) {
            if (!$editable || !$this->isCsrfTokenValid('ereporting-'.$period->key(), PostValue::trimmed($request, '_token'))) {
                throw new NotFoundHttpException('Not allowed by the profile.');
            }
            $errors = $filings->saveDraft($dossier, $period, PostValue::stringsByKey($request, 'category'), $me);
            if ([] === $errors) {
                $this->addFlash('status', \sprintf('Préparation de la %s enregistrée.', $period->label()));

                return $this->redirectToRoute('app_einvoices_ereporting_period', ['dossier' => $dossier->getId(), 'start' => $period->key()], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('einvoicing/ereporting/period.html.twig', [
            'dossier' => $dossier,
            'sheet' => $filings->sheet($dossier, $period),
            'editable' => $editable,
            'errors' => $errors,
            'explained' => Assistance::at($levels->for($dossier))->explainsEReportingLines(),
            'b2c_categories' => $codes->b2cCategories(),
            'international_categories' => $codes->internationalCategories(),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** The deposit, in the simulated platform's frame: what leaves, then « Déposer » (Ctrl Entrée after the confirmation bar). */
    #[Route('/{start}/filing', name: 'app_einvoices_ereporting_filing', requirements: ['start' => '\d{4}-\d{2}-\d{2}'], methods: ['GET', 'POST'])]
    public function filing(Dossier $dossier, string $start, Request $request, EReportingFilings $filings, EReportingCodes $codes, AssistanceLevels $levels, #[CurrentUser] User $me): Response
    {
        $this->readable($dossier);
        $period = $this->periodOf($dossier, $start, $filings);
        $editable = $this->isGranted(DossierRightVoter::TAX_ENTER, $dossier);
        $faults = [];
        if ($request->isMethod('POST')) {
            if (!$editable || !$this->isCsrfTokenValid('ereporting-filing-'.$period->key(), PostValue::trimmed($request, '_token'))) {
                throw new NotFoundHttpException('Not allowed by the profile.');
            }
            $outcome = $filings->file($dossier, $period, $me);
            if (null !== $outcome->refusal) {
                $this->addFlash('ereporting_refusal', $outcome->refusal);

                return $this->redirectToRoute('app_einvoices_ereporting_period', ['dossier' => $dossier->getId(), 'start' => $period->key()], Response::HTTP_SEE_OTHER);
            }
            if (null !== $outcome->filing) {
                return $this->redirectToRoute('app_einvoices_ereporting_receipt', ['dossier' => $dossier->getId(), 'number' => $outcome->filing->getNumber()], Response::HTTP_SEE_OTHER);
            }
            $faults = $outcome->faults;
        }

        return $this->render('einvoicing/ereporting/filing.html.twig', [
            'dossier' => $dossier,
            'sheet' => $filings->sheet($dossier, $period),
            'editable' => $editable,
            'faults' => $faults,
            'explained' => Assistance::at($levels->for($dossier))->explainsPortalRejections(),
            'b2c_categories' => $codes->b2cCategories(),
            'international_categories' => $codes->internationalCategories(),
        ], new Response(status: [] === $faults ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** The acknowledgement of a transmission: its number, its date, its status - a 301's motives. */
    #[Route('/filings/{number}', name: 'app_einvoices_ereporting_receipt', requirements: ['number' => '[A-Z0-9-]+'], methods: ['GET'])]
    public function receipt(Dossier $dossier, string $number, EReportingFilings $filings, EReportingCodes $codes, AssistanceLevels $levels): Response
    {
        $this->readable($dossier);
        $filing = $filings->filing($dossier, $number) ?? throw new NotFoundHttpException('No such transmission.');

        return $this->render('einvoicing/ereporting/receipt.html.twig', [
            'dossier' => $dossier,
            'filing' => $filing,
            'content' => $filing->getContent(),
            'definition' => $codes->definition($filing->getStatus()),
            'explained' => Assistance::at($levels->for($dossier))->explainsPortalRejections(),
            'b2c_categories' => $codes->b2cCategories(),
            'international_categories' => $codes->internationalCategories(),
        ]);
    }

    private function readable(Dossier $dossier): void
    {
        if (!$this->isGranted(DossierRightVoter::TAX_READ, $dossier)) {
            throw new NotFoundHttpException('Not allowed by the profile.');
        }
    }

    private function periodOf(Dossier $dossier, string $start, EReportingFilings $filings): EReportingPeriod
    {
        return $filings->period($dossier, $start) ?? throw new NotFoundHttpException('No such period.');
    }
}
