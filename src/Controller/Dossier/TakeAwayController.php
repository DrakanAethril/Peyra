<?php

declare(strict_types=1);

namespace App\Controller\Dossier;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Repository\Dossier\TakeAwayRepository;
use App\Service\Dossier\TakeAway\TakeAwayAccess;
use App\Service\Dossier\TakeAway\TakeAwayContents;
use App\Service\Dossier\TakeAway\TakeAways;
use App\Service\Dossier\TakeAway\TakeAwayScope;
use App\Service\Mission\MissionModuleAccess;
use App\Service\Shared\Storage\DossierFiles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Système d'information › Emporter le dossier (lot 6, step 6.4a): what the archive holds, « Préparer l'archive », where
 * it stands, then « Télécharger ». The archive is the person's own; whoever reads the dossier takes it, but a
 * student while an exam runs (TakeAwayAccess). Preparing writes nothing in the dossier: it is let through on a
 * frozen exam (ExamGate).
 */
#[Route('/d/{dossier}/take-away', requirements: ['dossier' => '\d+'])]
final class TakeAwayController extends AbstractController
{
    public const string PREPARE = 'app_take_away_prepare';

    public function __construct(
        private readonly TakeAwayRepository $repository,
        private readonly TakeAwayAccess $access,
        private readonly ClockInterface $clock,
        private readonly MissionModuleAccess $missions,
        private readonly AuthorizationCheckerInterface $authorization,
    ) {
    }

    #[Route('', name: 'app_take_away', methods: ['GET'])]
    public function index(Dossier $dossier, #[CurrentUser] User $me): Response
    {
        return $this->page($dossier, $me);
    }

    #[Route('', name: self::PREPARE, methods: ['POST'])]
    public function prepare(Dossier $dossier, Request $request, TakeAways $takeAways, #[CurrentUser] User $me): Response
    {
        if (!$this->isCsrfTokenValid('take-away-'.$dossier->getId(), $request->request->getString('_token')) || !$this->access->mayRead($dossier)) {
            throw new NotFoundHttpException('Not yours to take away.');
        }
        $now = $this->clock->now();
        if (null !== $this->access->refusal($dossier, $me, $now)) {
            return $this->page($dossier, $me, status: Response::HTTP_CONFLICT);
        }
        $refusal = $takeAways->ask($dossier, $me, $now);
        if (null !== $refusal) {
            return $this->page($dossier, $me, $refusal, Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $this->redirectToRoute('app_take_away', ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/archive.zip', name: 'app_take_away_download', methods: ['GET'])]
    public function download(Dossier $dossier, DossierFiles $files, #[CurrentUser] User $me): Response
    {
        $takeAway = $this->access->mayRead($dossier) && null === $this->access->refusal($dossier, $me, $this->clock->now()) ? $this->repository->findOneOf($dossier, $me) : null;
        $key = $takeAway?->getFileKey();
        if (null === $takeAway || null === $key) {
            throw new NotFoundHttpException('No archive to download.');
        }
        $stream = $files->readArchive((int) $dossier->getId(), $key);
        $response = new StreamedResponse(static function () use ($stream): void {
            // A slow line takes longer than a request's thirty seconds.
            set_time_limit(0);
            while (!feof($stream)) {
                echo fread($stream, 262144);
                flush();
            }
            fclose($stream);
        });
        $name = (new AsciiSlugger('fr'))->slug('dossier '.$dossier->getName().' '.$takeAway->getDossierDate()?->format('Y-m-d'))->lower()->toString().'.zip';
        $response->headers->add([
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) $takeAway->getFileSize(),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        return $response;
    }

    private function page(Dossier $dossier, User $me, ?string $error = null, int $status = Response::HTTP_OK): Response
    {
        if (!$this->access->mayRead($dossier)) {
            throw new NotFoundHttpException('This dossier is not taken away.');
        }
        $takeAway = $this->repository->findOneOf($dossier, $me);

        return $this->render('dossier/take_away.html.twig', [
            'dossier' => $dossier,
            'take_away' => $takeAway,
            'before' => true === $takeAway?->isPending() ? $this->repository->countBefore($takeAway) : 0,
            'exam_refusal' => $this->access->refusal($dossier, $me, $this->clock->now()),
            'contents' => TakeAwayContents::of(TakeAwayScope::of($dossier, $this->missions, $this->authorization)),
            'error' => $error,
        ], new Response(status: $status));
    }
}
