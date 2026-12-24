<?php

declare(strict_types=1);

namespace App\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\SocialFilingNature;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Payroll\Filing\FiledContractEnd;
use App\Service\Payroll\Filing\FranceTravailAttestation;
use App\Service\Payroll\Filing\MonthlyFilingControls;
use App\Service\Payroll\Filing\SocialCorrections;
use App\Service\Payroll\Filing\SocialEventReader;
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
 * printed as a PDF, or its rejection, an event's included (step 13.2; its form is SocialEventController's). Read with
 * PAYROLL_READ. SocialFilings writes; the technical file is SocialFilingFileController's.
 */
#[Route('/d/{dossier}/payroll/social-portal', requirements: ['dossier' => '\d+'])]
final class SocialFilingController extends AbstractController
{
    use PayrollPdfTrait;

    public const string NUMBER = 'DSN-\d{4}-\d{6}';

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
        $assistance = Assistance::at($levels->for($dossier));
        $previews = $assistance->previewsSocialAnomalies();

        return $this->render('payroll/filing/monthly.html.twig', [
            'dossier' => $dossier,
            'month' => $day,
            'sheet' => $sheet,
            'missing' => $missing,
            'refusal' => $refusal,
            'stopped' => $stopped,
            'previews' => $previews,
            'shows_file' => $assistance->previewsSocialFile() && null !== $sheet?->content && null === $sheet->impediment(),
            'rejects' => $previews && null !== $sheet && MonthlyFilingControls::rejects($sheet->anomalies),
            'anomalies' => $previews && null !== $sheet ? $corrections->of($dossier, $day, $sheet->anomalies) : [],
        ], new Response(status: $status));
    }

    #[Route('/filings/{number}', name: 'app_social_portal_filing', requirements: ['number' => self::NUMBER], methods: ['GET'])]
    public function filing(Dossier $dossier, string $number, SocialFilings $filings, SocialCorrections $corrections, SocialEventReader $reader): Response
    {
        $filing = $this->read($dossier, $number, $filings);
        $month = $filing->getPeriodStart();
        if (!$filing->isMonthly()) {
            $events = $filings->events($dossier);
            $content = $filing->getEvent();
            $again = SocialCorrections::again($dossier, $filing);
            $inForce = $events->isInForce($filing);

            return $this->render('payroll/filing/event_filing.html.twig', [
                'dossier' => $dossier,
                'filing' => $filing,
                'content' => $content,
                'replacement' => $events->replacementOf($filing),
                'in_force' => $inForce,
                'return' => SocialFilingNature::SickLeave === $filing->getNature() && $inForce ? $events->returnFrom($filing) : null,
                'changes' => $inForce && $content instanceof FiledContractEnd ? $reader->changesSince($dossier, $content) : [],
                'again' => $again,
                'anomalies' => $corrections->of($dossier, $month, $filing->getAnomalies(), $inForce || !$filing->isAccepted() ? $again : null),
            ]);
        }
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

        [$template, $content] = $filing->isMonthly() ? ['payroll/filing/receipt.pdf.html.twig', $filing->getMonthlyContent()] : ['payroll/filing/event_receipt.pdf.html.twig', $filing->getEvent()];

        return self::pdf($renderer, $template, ['pdf' => true, 'filing' => $filing, 'content' => $content], 'accuse '.$number, $dossier);
    }

    /** The France Travail attestation of an accepted end of contract, read from that filing alone; a replaced one keeps its own, marked. */
    #[Route('/filings/{number}/attestation.pdf', name: 'app_social_portal_filing_attestation', requirements: ['number' => self::NUMBER], methods: ['GET'])]
    public function attestation(Dossier $dossier, string $number, SocialFilings $filings, PdfRenderer $renderer): Response
    {
        $filing = $this->read($dossier, $number, $filings);
        $content = $filing->isAccepted() && SocialFilingNature::ContractEnd === $filing->getNature() ? $filing->getEvent() : null;
        if (!$content instanceof FiledContractEnd) {
            throw new NotFoundHttpException('The attestation comes from an accepted end of contract.');
        }

        return self::pdf($renderer, 'payroll/filing/attestation.pdf.html.twig', [
            'pdf' => true,
            'filing' => $filing,
            'replacement' => $filings->events($dossier)->replacementOf($filing),
            'attestation' => FranceTravailAttestation::of($content),
        ], 'attestation france travail '.$content->person->number, $dossier);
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
