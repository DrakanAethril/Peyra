<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Dossier\Dossier;
use App\Entity\Exam\ExamCandidate;
use App\Enum\Exam\ExamProduction;
use App\Service\Dossier\DossierContext;
use App\Service\Shared\Pdf\PdfRenderer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * A candidate's hand-in, on request (lot 6, step 6.1e): a dated cover (the exam, the time granted with
 * every extension and suspension, the start and the end), then the PDFs of the productions the session
 * expects, merged by PdfRenderer, then the saved SQL queries with their kept result. Each production
 * is the PDF the dossier's own screen makes - asked of that screen, as a sub-request in the author's
 * session and inside the candidate's dossier context -, so nothing is computed afresh. A production that is
 * too long (the screen sends the person to month-by-month printing), empty, or that Gotenberg does not
 * render is replaced by a page that says so: the hand-in comes out all the same.
 */
final readonly class ExamHandIn
{
    public function __construct(
        private ExamProductions $productions,
        private PdfRenderer $pdf,
        private HttpKernelInterface $kernel,
        private UrlGeneratorInterface $urls,
        private DossierContext $context,
    ) {
    }

    /** The file's name: `rendu-<épreuve>-<nom-du-candidat>.pdf`. */
    public static function fileName(ExamCandidate $candidate): string
    {
        $slug = new AsciiSlugger('fr');

        return 'rendu-'.$slug->slug($candidate->getSession()->getTitle())->lower()->toString().'-'.$slug->slug($candidate->getStudent()->getDisplayName())->lower()->toString().'.pdf';
    }

    /** @throws \LogicException for a candidate who never started: they have no hand-in */
    public function build(ExamCandidate $candidate, Request $request, \DateTimeImmutable $now): string
    {
        $dossier = $candidate->getDossier() ?? throw new \LogicException('A candidate without a dossier has no hand-in.');
        if (!$candidate->hasStarted()) {
            throw new \LogicException('A candidate who never started has no hand-in.');
        }
        $session = $candidate->getSession();
        $time = ExamLocks::timeOf($candidate, $now);
        $groups = $this->productions->of($session, $dossier);
        $student = $candidate->getStudent()->getDisplayName();

        $parts = [$this->pdf->renderTemplate('exam/handin_cover.html.twig', [
            'session' => $session,
            'candidate' => $candidate,
            'time' => $time,
            'granted' => ExamTimeText::granted($session->getDurationMinutes(), $candidate->getExtraTimePercent(), $candidate->getExtensionMinutes()),
            'dossier_date' => $dossier->getDossierDate(),
            'productions' => array_map(static fn (ExamProductionGroup $group): string => $group->production->label(), $groups),
            'produced_at' => $now,
        ])];
        foreach ($groups as $group) {
            foreach ($group->links as $link) {
                $parts[] = $this->fetch($link, $group->production, $dossier, $request, $student);
            }
            if (ExamProduction::SqlQueries === $group->production) {
                $parts[] = $this->pdf->renderTemplate('exam/handin_sql.html.twig', ['student' => $student, 'queries' => $group->queries]);
            }
            if ([] === $group->links && ExamProduction::SqlQueries !== $group->production) {
                $parts[] = $this->notice($group->production->label(), 'Rien à imprimer pour cette production dans le dossier.', $student);
            }
        }

        return $this->pdf->merge(...$parts);
    }

    private function fetch(ExamProductionLink $link, ExamProduction $production, Dossier $dossier, Request $request, string $student): string
    {
        $sub = Request::create($request->getSchemeAndHttpHost().$this->urls->generate($link->route, $link->parameters), 'GET', server: ['HTTP_ACCEPT' => 'application/pdf']);
        if ($request->hasSession()) {
            $sub->setSession($request->getSession());
        }
        try {
            /** @var Response $response */
            $response = $this->context->within($dossier, fn (): Response => $this->kernel->handle($sub, HttpKernelInterface::SUB_REQUEST));
        } catch (\Throwable) {
            return $this->notice($link->label, $link->label.' : non produit, à imprimer depuis le dossier.', $student);
        }
        $body = (string) $response->getContent();
        if (Response::HTTP_OK === $response->getStatusCode() && str_starts_with($body, '%PDF-')) {
            return $body;
        }
        if ($response->isRedirection() && \in_array($production, [ExamProduction::Journals, ExamProduction::GeneralLedger], true)) {
            return $this->notice($link->label, $link->label.' : trop long pour le rendu, à imprimer mois par mois depuis le dossier.', $student);
        }
        if (Response::HTTP_NOT_FOUND === $response->getStatusCode()) {
            return $this->notice($link->label, $link->label.' : rien à imprimer dans le dossier.', $student);
        }

        return $this->notice($link->label, $link->label.' : non produit, à imprimer depuis le dossier.', $student);
    }

    private function notice(string $title, string $sentence, string $student): string
    {
        return $this->pdf->renderTemplate('exam/handin_notice.html.twig', ['title' => $title, 'sentence' => $sentence, 'student' => $student]);
    }
}
