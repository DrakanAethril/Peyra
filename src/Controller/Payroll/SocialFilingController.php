<?php

declare(strict_types=1);

namespace App\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\SocialFiling;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Payroll\Filing\MonthlyFilingControls;
use App\Service\Payroll\Filing\SocialCorrections;
use App\Service\Payroll\Filing\SocialFilings;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Pdf\PdfRenderer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The filings on the simulated social portal (lot 13, §§ 6.2 and 6.3; step 13.1): the DSN of a month - what leaves, then
 * « Déposer la DSN » after the confirmation bar (PAYROLL_ENTER) -, and what became of each filing: its acknowledgement,
 * printed as a PDF, or its rejection. Read with PAYROLL_READ. SocialFilings writes.
 */
#[Route('/d/{dossier}/payroll/social-portal', requirements: ['dossier' => '\d+'])]
final class SocialFilingController extends AbstractController
{
    use PayrollPdfTrait;

    private const string NUMBER = 'DSN-\d{4}-\d{6}';

    #[Route('/monthly/{month}', name: 'app_social_portal_monthly', requirements: ['month' => '\d{4}-(?:0[1-9]|1[0-2])'], methods: ['GET', 'POST'])]
    public function monthly(Dossier $dossier, string $month, Request $request, SocialFilings $filings, SocialCorrections $corrections, AssistanceLevels $levels, #[CurrentUser] User $me): Response
    {
        $this->denyUnlessReads($dossier);
        $day = new \DateTimeImmutable($month.'-01');
        [$refusal, $stopped, $status] = [null, false, Response::HTTP_OK];
        if ($request->isMethod('POST')) {
            if (!$this->isGranted(DossierRightVoter::PAYROLL_ENTER, $dossier) || !$this->isCsrfTokenValid('social-filing-'.$dossier->getId().'-'.$month, $request->request->getString('_token'))) {
                throw new NotFoundHttpException('Not yours to change.');
            }
            $outcome = $filings->file($dossier, $day, $request->request->getString('latest') ?: null, $me);
            if (null !== $outcome->filing) {
                if ($outcome->already) {
                    $this->addFlash('status', 'Cette DSN était déjà déposée : voici son dépôt.');
                }

                return $this->redirectToRoute('app_social_portal_filing', ['dossier' => $dossier->getId(), 'number' => $outcome->filing->getNumber()], Response::HTTP_SEE_OTHER);
            }
            [$refusal, $stopped, $status] = [$outcome->refusal, [] !== $outcome->anomalies, Response::HTTP_UNPROCESSABLE_ENTITY];
        }
        [$sheet, $missing] = [null, null];
        try {
            $sheet = $filings->sheet($dossier, $day);
        } catch (MissingRegulatoryValue $missingValue) {
            $missing = $missingValue->getMessage();
        }
        $previews = Assistance::at($levels->for($dossier))->previewsSocialAnomalies();

        return $this->render('payroll/filing/monthly.html.twig', [
            'dossier' => $dossier,
            'month' => $day,
            'sheet' => $sheet,
            'missing' => $missing,
            'refusal' => $refusal,
            'stopped' => $stopped,
            'previews' => $previews,
            'rejects' => $previews && null !== $sheet && MonthlyFilingControls::rejects($sheet->anomalies),
            'anomalies' => $previews && null !== $sheet ? $corrections->of($dossier, $day, $sheet->anomalies) : [],
        ], new Response(status: $status));
    }

    #[Route('/filings/{number}', name: 'app_social_portal_filing', requirements: ['number' => self::NUMBER], methods: ['GET'])]
    public function filing(Dossier $dossier, string $number, SocialFilings $filings, SocialCorrections $corrections): Response
    {
        $filing = $this->read($dossier, $number, $filings);
        $month = $filing->getPeriodStart();
        $sheet = null;
        try {
            $sheet = $filings->sheet($dossier, $month);
        } catch (MissingRegulatoryValue) {
            // The filing says all it needs itself; only what may be done next stays unsaid.
        }

        return $this->render('payroll/filing/filing.html.twig', [
            'dossier' => $dossier,
            'filing' => $filing,
            'content' => $filing->getMonthlyContent(),
            'month' => $month,
            'sheet' => $sheet,
            'replacement' => $sheet?->replacementOf($filing),
            'anomalies' => $corrections->of($dossier, $month, $filing->getAnomalies()),
        ]);
    }

    /** The acknowledgement: a rejected filing has none. */
    #[Route('/filings/{number}/receipt.pdf', name: 'app_social_portal_filing_pdf', requirements: ['number' => self::NUMBER], methods: ['GET'])]
    public function receipt(Dossier $dossier, string $number, SocialFilings $filings, PdfRenderer $renderer): Response
    {
        $filing = $this->read($dossier, $number, $filings);
        if (!$filing->isAccepted()) {
            throw new NotFoundHttpException('A rejected filing has no acknowledgement.');
        }

        return self::pdf($renderer, 'payroll/filing/receipt.pdf.html.twig', ['pdf' => true, 'filing' => $filing, 'content' => $filing->getMonthlyContent()], 'accuse '.$number, $dossier);
    }

    private function read(Dossier $dossier, string $number, SocialFilings $filings): SocialFiling
    {
        $this->denyUnlessReads($dossier);

        return $filings->filing($dossier, $number) ?? throw new NotFoundHttpException('No such filing.');
    }

    private function denyUnlessReads(Dossier $dossier): void
    {
        if (!$this->isGranted(DossierRightVoter::PAYROLL_READ, $dossier)) {
            throw new NotFoundHttpException('The payroll is closed to this profile.');
        }
    }
}
