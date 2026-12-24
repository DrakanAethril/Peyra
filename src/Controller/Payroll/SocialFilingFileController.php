<?php

declare(strict_types=1);

namespace App\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\SocialFilingNature;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\Neodes\NeodesFiles;
use App\Service\Payroll\Filing\SocialFilings;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\QueryValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The technical file of a filing on the simulated social portal (lot 13, §§ 4 and 6.4; step 13.4): its lines beside what
 * they say, one employee at a time, what it leaves out, and its download - a rejected filing's included. Every level reads
 * it once the filing left; before that, the DSN of a month shows its own at G and B, without a download (an event's is a
 * page of SocialEventController's form). Read with PAYROLL_READ.
 */
#[Route('/d/{dossier}/payroll/social-portal', requirements: ['dossier' => '\d+'])]
final class SocialFilingFileController extends AbstractController
{
    public function __construct(private readonly SocialFilings $filings, private readonly NeodesFiles $files)
    {
    }

    #[Route('/filings/{number}/file', name: 'app_social_portal_filing_file', requirements: ['number' => SocialFilingController::NUMBER], methods: ['GET'])]
    public function filing(Dossier $dossier, string $number, Request $request, AssistanceLevels $levels): Response
    {
        $filing = $this->read($dossier, $number);
        $content = $filing->isMonthly() ? $filing->getMonthlyContent() : $filing->getEvent();

        return $this->render('payroll/filing/file.html.twig', [
            'dossier' => $dossier,
            'nature' => $filing->getNature(),
            'filing' => $filing,
            'file' => $this->files->ofFiling($filing),
            'people' => $content instanceof MonthlyFilingContent ? $content->individuals : [$content->person],
            'asked' => QueryValue::trimmed($request, 'employee'),
            'period' => $filing->getPeriodStart(),
            'explains' => Assistance::at($levels->for($dossier))->explainsSocialFile(),
            'back' => ['label' => $filing->isAccepted() ? 'Revenir à l’accusé' : 'Revenir au rejet', 'route' => 'app_social_portal_filing', 'params' => ['dossier' => $dossier->getId(), 'number' => $number]],
        ]);
    }

    #[Route('/filings/{number}/file.txt', name: 'app_social_portal_filing_download', requirements: ['number' => SocialFilingController::NUMBER], methods: ['GET'])]
    public function download(Dossier $dossier, string $number): Response
    {
        $file = $this->files->ofFiling($this->read($dossier, $number));

        return new Response($file->bytes(), headers: [
            'Content-Type' => 'text/plain; charset=ISO-8859-1',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $file->name),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The file the DSN of a month would make today: only where the portal says beforehand what it would find, and while something may still be filed. */
    #[Route('/monthly/{month}/file', name: 'app_social_portal_monthly_file', requirements: ['month' => '\d{4}-(?:0[1-9]|1[0-2])'], methods: ['GET'])]
    public function month(Dossier $dossier, string $month, Request $request, AssistanceLevels $levels): Response
    {
        $this->denyUnlessReads($dossier);
        $assistance = Assistance::at($levels->for($dossier));
        $day = new \DateTimeImmutable($month.'-01');
        try {
            $sheet = $assistance->previewsSocialFile() ? $this->filings->sheet($dossier, $day) : null;
        } catch (MissingRegulatoryValue) {
            $sheet = null;
        }
        $file = null === $sheet || null !== $sheet->impediment() ? null : $this->files->ofMonth($dossier, $sheet);
        if (null === $file || null === $sheet->content) {
            throw new NotFoundHttpException('Nothing to show before the deposit.');
        }

        return $this->render('payroll/filing/file.html.twig', [
            'dossier' => $dossier,
            'nature' => SocialFilingNature::Monthly,
            'filing' => null,
            'file' => $file,
            'people' => $sheet->content->individuals,
            'asked' => QueryValue::trimmed($request, 'employee'),
            'period' => $day,
            'explains' => $assistance->explainsSocialFile(),
            'back' => ['label' => 'Revenir au dépôt', 'route' => 'app_social_portal_monthly', 'params' => ['dossier' => $dossier->getId(), 'month' => $month]],
        ]);
    }

    private function read(Dossier $dossier, string $number): SocialFiling
    {
        $this->denyUnlessReads($dossier);

        return $this->filings->filing($dossier, $number) ?? throw new NotFoundHttpException('No such filing.');
    }

    private function denyUnlessReads(Dossier $dossier): void
    {
        if (!$this->isGranted(DossierRightVoter::PAYROLL_READ, $dossier)) {
            throw new NotFoundHttpException('The payroll is closed to this profile.');
        }
    }
}
