<?php

declare(strict_types=1);

namespace App\Controller\Exam;

use App\Entity\Exam\ExamSession;
use App\Enum\Exam\ExamEventKind;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamEventRepository;
use App\Security\Voter\ExamSessionVoter;
use App\Service\Exam\ExamJournalReading;
use App\Service\Shared\Export\ExportFormat;
use App\Service\Shared\Export\TableExport;
use App\Service\Shared\Pdf\PdfRenderer;
use App\Service\Shared\QueryValue;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * The journal of an exam (lot 6, step 6.1f), its author's alone (a 404 for anybody else): every line the
 * exam's doors wrote, oldest first, in real time - openings, starts, sightings and returns, extensions with
 * their reasons, suspensions, hand-ins, closing, lifted freezes -, narrowed to one candidate and one event,
 * exported as CSV, spreadsheet and PDF with the same narrowing. Read only.
 */
#[Route('/teacher/exams/{id}/journal', requirements: ['id' => '\d+'])]
final class ExamJournalController extends AbstractController
{
    #[Route('', name: 'app_exam_journal', methods: ['GET'])]
    public function index(#[MapEntity] ExamSession $session, Request $request, ExamEventRepository $events, ExamCandidateRepository $candidates): Response
    {
        $this->guard($session);
        [$candidateId, $kind] = $this->filters($request);
        $all = $events->findBySession($session);

        return $this->render('exam/journal.html.twig', [
            'session' => $session,
            'class' => $session->getSchoolClass(),
            'lines' => ExamJournalReading::filter($all, $candidateId, $kind),
            'total' => \count($all),
            'candidates' => $candidates->findBySession($session),
            'kinds' => array_values(array_filter(ExamEventKind::cases(), static fn (ExamEventKind $case): bool => [] !== array_filter($all, static fn ($event): bool => $event->getKind() === $case))),
            'candidate_id' => $candidateId,
            'kind' => $kind,
            'filters' => $this->query($candidateId, $kind),
        ]);
    }

    #[Route('/export.{format}', name: 'app_exam_journal_export', requirements: ['format' => 'csv|xlsx'], methods: ['GET'])]
    public function export(#[MapEntity] ExamSession $session, Request $request, string $format, ExamEventRepository $events): Response
    {
        $this->guard($session);
        [$candidateId, $kind] = $this->filters($request);
        $table = ExamJournalReading::table(ExamJournalReading::filter($events->findBySession($session), $candidateId, $kind));

        return TableExport::response($table, ExportFormat::from($format), 'journal-'.$session->getTitle());
    }

    #[Route('.pdf', name: 'app_exam_journal_pdf', methods: ['GET'])]
    public function pdf(#[MapEntity] ExamSession $session, Request $request, ExamEventRepository $events, PdfRenderer $renderer, ClockInterface $clock): Response
    {
        $this->guard($session);
        [$candidateId, $kind] = $this->filters($request);
        $lines = ExamJournalReading::filter($events->findBySession($session), $candidateId, $kind);
        $pdf = $renderer->renderTemplate('exam/journal_pdf.html.twig', ['session' => $session, 'lines' => $lines, 'produced_at' => $clock->now()]);
        $name = 'journal-'.(new AsciiSlugger('fr'))->slug($session->getTitle())->lower()->toString().'.pdf';

        return new Response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $name),
        ]);
    }

    /** @return array{?int, ?ExamEventKind} */
    private function filters(Request $request): array
    {
        $candidate = QueryValue::nullableInt($request, 'candidate');
        $kind = ExamEventKind::tryFrom(QueryValue::trimmed($request, 'event'));

        return [$candidate, $kind];
    }

    /** @return array<string, string|int> */
    private function query(?int $candidateId, ?ExamEventKind $kind): array
    {
        return array_filter(['candidate' => $candidateId, 'event' => $kind?->value], static fn (int|string|null $value): bool => null !== $value);
    }

    private function guard(ExamSession $session): void
    {
        if (!$this->isGranted(ExamSessionVoter::MANAGE, $session)) {
            throw new NotFoundHttpException('Not an exam of yours.');
        }
    }
}
