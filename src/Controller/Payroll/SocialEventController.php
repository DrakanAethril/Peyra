<?php

declare(strict_types=1);

namespace App\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Payroll\ContractBreaker;
use App\Enum\Payroll\ContractEndCode;
use App\Enum\Payroll\SocialFilingNature;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Payroll\Filing\EventDraft;
use App\Service\Payroll\Filing\MonthlyFilingControls;
use App\Service\Payroll\Filing\Neodes\NeodesFiles;
use App\Service\Payroll\Filing\SocialCorrections;
use App\Service\Payroll\Filing\SocialEventReader;
use App\Service\Payroll\Filing\SocialFilings;
use App\Service\Payroll\Filing\UnreportedEvents;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\PostValue;
use App\Service\Shared\QueryValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The events reported on the simulated social portal (lot 13, §§ 6.5 and 6.6; step 13.2): their list, read with
 * PAYROLL_READ, then the three forms - sick leave, early return, end of contract - for whoever has PAYROLL_ENTER. A form
 * is read again on a second page (`?review=1`: what leaves, its due date, what the portal would find at G and B), and only
 * the confirmation there files it: nothing is kept before. From there, at G and B, `&file=1` shows the technical file the
 * event would make (step 13.4). SocialFilings writes; SocialFilingController shows what became of a filing.
 */
#[Route('/d/{dossier}/payroll', requirements: ['dossier' => '\d+'])]
final class SocialEventController extends AbstractController
{
    public function __construct(
        private readonly SocialFilings $filings,
        private readonly SocialEventReader $reader,
        private readonly SocialCorrections $corrections,
        private readonly AssistanceLevels $levels,
        private readonly NeodesFiles $files,
    ) {
    }

    #[Route('/declarations/events', name: 'app_payroll_declarations_events', methods: ['GET'])]
    public function index(Dossier $dossier, UnreportedEvents $unreported): Response
    {
        if (!$this->isGranted(DossierRightVoter::PAYROLL_READ, $dossier)) {
            throw new NotFoundHttpException('The payroll is closed to this profile.');
        }
        $events = $this->filings->events($dossier);

        return $this->render('payroll/filing/events.html.twig', [
            'dossier' => $dossier,
            'declaration_current' => 'events',
            'events' => $events,
            'unreported' => Assistance::at($this->levels->for($dossier))->previewsSocialAnomalies() ? $unreported->of($dossier, $events) : [],
        ]);
    }

    #[Route('/social-portal/sick-leave', name: 'app_social_portal_sick_leave', methods: ['GET', 'POST'])]
    public function sickLeave(Dossier $dossier, Request $request, #[CurrentUser] User $me): Response
    {
        return $this->event($dossier, $request, SocialFilingNature::SickLeave, $me);
    }

    #[Route('/social-portal/return/{leave}', name: 'app_social_portal_return', requirements: ['leave' => SocialFilingController::NUMBER], methods: ['GET', 'POST'])]
    public function earlyReturn(Dossier $dossier, string $leave, Request $request, #[CurrentUser] User $me): Response
    {
        return $this->event($dossier, $request, SocialFilingNature::EarlyReturn, $me, $leave);
    }

    #[Route('/social-portal/contract-end', name: 'app_social_portal_contract_end', methods: ['GET', 'POST'])]
    public function contractEnd(Dossier $dossier, Request $request, #[CurrentUser] User $me): Response
    {
        return $this->event($dossier, $request, SocialFilingNature::ContractEnd, $me);
    }

    /** The form, its review (`review`), or the deposit (POST) of an event; `$leave`, the number of the leave a return ends. */
    private function event(Dossier $dossier, Request $request, SocialFilingNature $nature, User $me, string $leave = ''): Response
    {
        if (!$this->isGranted(DossierRightVoter::PAYROLL_READ, $dossier) || !$this->isGranted(DossierRightVoter::PAYROLL_ENTER, $dossier)) {
            throw new NotFoundHttpException('Not yours to change.');
        }
        $posted = $request->isMethod('POST');
        $draft = EventDraft::typed($nature, $posted ? static fn (string $field): string => PostValue::trimmed($request, $field) : static fn (string $field): string => QueryValue::trimmed($request, $field), $leave);
        $reviewed = $posted || QueryValue::bool($request, 'review');
        if (SocialFilingNature::EarlyReturn === $nature) {
            $named = $this->filings->filing($dossier, $leave);
            if (SocialFilingNature::SickLeave !== $named?->getNature()) {
                throw new NotFoundHttpException('No such leave.');
            }
            $draft->employee = (string) $named->getEmployeeNumber();
        }
        if (!$reviewed && [] === array_filter($draft->values)) {
            // A filing taken up again shows what the person had typed in it.
            $again = '' === $draft->filing ? null : $this->filings->filing($dossier, $draft->filing);
            $draft = $nature === $again?->getNature() ? EventDraft::again($again) : $draft;
        }

        [$refusal, $stopped, $status] = [null, false, Response::HTTP_OK];
        if ($posted) {
            if (!$this->isCsrfTokenValid('social-event-'.$dossier->getId(), $request->request->getString('_token'))) {
                throw new NotFoundHttpException('Not yours to change.');
            }
            $outcome = $this->filings->report($dossier, $draft, $request->request->getString('latest') ?: null, $me);
            if (null !== $outcome->filing) {
                if ($outcome->already) {
                    $this->addFlash('status', 'Un signalement de cette nature était déjà déposé pour ce salarié : le voici.');
                }

                return $this->redirectToRoute('app_social_portal_filing', ['dossier' => $dossier->getId(), 'number' => $outcome->filing->getNumber()], Response::HTTP_SEE_OTHER);
            }
            [$refusal, $stopped, $status] = [$outcome->refusal, [] !== $outcome->anomalies, Response::HTTP_UNPROCESSABLE_ENTITY];
        }
        [$sheet, $missing] = [null, null];
        try {
            $sheet = $this->filings->eventSheet($dossier, $draft, $reviewed);
        } catch (MissingRegulatoryValue $missingValue) {
            $missing = $missingValue->getMessage();
        }

        $form = ['route' => SocialCorrections::reportRoute($nature), 'params' => ['dossier' => $dossier->getId(), ...(SocialFilingNature::EarlyReturn === $nature ? ['leave' => $leave] : [])]];
        $context = [
            'dossier' => $dossier,
            'nature' => $nature,
            'draft' => $draft,
            'sheet' => $sheet,
            'missing' => $missing,
            'refusal' => $refusal,
            'form' => $form,
        ];
        if ($reviewed && null !== $sheet?->content && [] === $draft->errors) {
            $assistance = Assistance::at($this->levels->for($dossier));
            $previews = $assistance->previewsSocialAnomalies();
            $file = $assistance->previewsSocialFile() && $sheet->isReady() ? $this->files->ofEvent($dossier, $sheet) : null;
            $review = [...$form['params'], ...$draft->carried(), 'review' => 1];
            if (null !== $file && !$posted && QueryValue::bool($request, 'file')) {
                return $this->render('payroll/filing/file.html.twig', [
                    'dossier' => $dossier,
                    'nature' => $nature,
                    'filing' => null,
                    'file' => $file,
                    'people' => [$sheet->content->person],
                    'asked' => '',
                    'period' => $sheet->content->happenedOn(),
                    'explains' => $assistance->explainsSocialFile(),
                    'back' => ['label' => 'Revenir au dépôt', 'route' => $form['route'], 'params' => $review],
                ]);
            }

            return $this->render('payroll/filing/event_review.html.twig', [
                ...$context,
                'file_params' => null === $file ? null : [...$review, 'file' => 1],
                'stopped' => $stopped,
                'rejects' => $previews && MonthlyFilingControls::rejects($sheet->anomalies),
                'anomalies' => $previews ? $this->corrections->of($dossier, $sheet->content->happenedOn(), $sheet->anomalies, ['route' => $form['route'], 'params' => [...$form['params'], ...$draft->carried()]]) : [],
            ], new Response(status: $status));
        }

        $reason = $sheet?->employee?->getExitReason();

        return $this->render('payroll/filing/event_form.html.twig', [
            ...$context,
            'employees' => $this->reader->employees($dossier),
            'code' => null === $reason ? null : ContractEndCode::of($reason, $sheet->employee->getExitGround(), null),
            'breakers' => array_map(static fn (ContractBreaker $who): array => ['value' => $who->value, 'label' => $who->label()], null === $reason ? [] : ContractEndCode::breakersToAsk($reason, $sheet->employee->getExitGround())),
        ], new Response(status: $status));
    }
}
