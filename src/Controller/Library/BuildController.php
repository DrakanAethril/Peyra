<?php

declare(strict_types=1);

namespace App\Controller\Library;

use App\Entity\Dossier\DossierBuild;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierBuildState;
use App\Security\Voter\DossierBuildVoter;
use App\Service\Dossier\Build\Construction\BuildProgress;
use App\Service\Dossier\Build\Construction\DossierBuildQueue;
use App\Service\Dossier\Build\Construction\DossierBuildRefused;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Shared\PostValue;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The page of a construction « Avec Claude » (conception § 17.6, step 10.14): where it stands, the chunks Claude sent and
 * the refusals Peyra noted, what Peyra computed month by month, the plausibility report and the automatic check, and the
 * gestures the connector does not make for the teacher - « Ouvrir le dossier », « Terminer et contrôler », « Relancer le
 * contrôle », « Publier » (the attestations), « Abandonner » (the title typed), « Revenir avant ce morceau »,
 * « Réessayer l'impression » (the screen's alone, step 15.2). Every gesture is DossierBuilds' own door, the one the
 * connector calls; the construction is its author's alone (DossierBuildVoter, a 404 for anybody else, administrators
 * included). The page asks again every two seconds while something installs, prints or is checked; each asking runs a few
 * passes after its answer (DossierBuildWorkListener).
 */
#[Route('/teacher/library/builds/{id}', requirements: ['id' => '\d+'])]
final class BuildController extends AbstractController
{
    #[Route('', name: 'app_library_build', methods: ['GET'])]
    public function show(#[MapEntity] DossierBuild $build, BuildProgress $progress, DossierBuilds $builds, DossierBuildQueue $queue): Response
    {
        $this->guard($build, DossierBuildVoter::VIEW);

        return $this->page($build, $progress, $builds, $queue);
    }

    #[Route('/finish', name: 'app_library_build_finish', methods: ['POST'])]
    public function finish(#[MapEntity] DossierBuild $build, Request $request, DossierBuilds $builds, ClockInterface $clock, BuildProgress $progress, DossierBuildQueue $queue, #[CurrentUser] User $me): Response
    {
        $this->guard($build, DossierBuildVoter::CHANGE);
        $this->token($build, $request);
        try {
            $builds->finish($me, $build, null, $clock->now());
        } catch (DossierBuildRefused $refused) {
            return $this->page($build, $progress, $builds, $queue, $refused->getMessage());
        }
        $this->addFlash('status', 'Contrôle automatique demandé : Peyra le joue à la prochaine minute.');

        return $this->back($build);
    }

    #[Route('/recheck', name: 'app_library_build_recheck', methods: ['POST'])]
    public function recheck(#[MapEntity] DossierBuild $build, Request $request, DossierBuilds $builds, BuildProgress $progress, DossierBuildQueue $queue, #[CurrentUser] User $me): Response
    {
        $this->guard($build, DossierBuildVoter::CHANGE);
        $this->token($build, $request);
        try {
            $builds->recheck($me, $build, null);
        } catch (DossierBuildRefused $refused) {
            return $this->page($build, $progress, $builds, $queue, $refused->getMessage());
        }
        $this->addFlash('status', 'Contrôle automatique relancé : Peyra le joue à la prochaine minute.');

        return $this->back($build);
    }

    #[Route('/print', name: 'app_library_build_print', methods: ['POST'])]
    public function print(#[MapEntity] DossierBuild $build, Request $request, DossierBuilds $builds, ClockInterface $clock, BuildProgress $progress, DossierBuildQueue $queue, #[CurrentUser] User $me): Response
    {
        $this->guard($build, DossierBuildVoter::CHANGE);
        $this->token($build, $request);
        try {
            $builds->retryPrint($me, $build, $clock->now());
        } catch (DossierBuildRefused $refused) {
            return $this->page($build, $progress, $builds, $queue, $refused->getMessage());
        }
        $this->addFlash('status', 'Impression relancée : Peyra réessaie les pièces manquantes.');

        return $this->back($build);
    }

    #[Route('/rewind/{rank}', name: 'app_library_build_rewind', requirements: ['rank' => '\d+'], methods: ['POST'])]
    public function rewind(#[MapEntity] DossierBuild $build, int $rank, Request $request, DossierBuilds $builds, ClockInterface $clock, BuildProgress $progress, DossierBuildQueue $queue, #[CurrentUser] User $me): Response
    {
        $this->guard($build, DossierBuildVoter::CHANGE);
        $this->token($build, $request);
        try {
            $back = $builds->rewind($me, $build, $rank, null, $clock->now());
        } catch (DossierBuildRefused $refused) {
            return $this->page($build, $progress, $builds, $queue, $refused->getMessage());
        }
        $this->addFlash('status', \sprintf('Retour avant le morceau n° %d : %d %s. Leurs documents restent dans l’historique de la construction.', $rank, $back, $back > 1 ? 'morceaux revenus' : 'morceau revenu'));

        return $this->back($build);
    }

    #[Route('/publish', name: 'app_library_build_publish', methods: ['POST'])]
    public function publish(#[MapEntity] DossierBuild $build, Request $request, DossierBuilds $builds, BuildProgress $progress, DossierBuildQueue $queue, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($build, DossierBuildVoter::CHANGE);
        $this->token($build, $request);
        $attested = array_map(\strval(...), $request->request->all('attest'));
        try {
            $builds->publish($me, $build, \in_array('reviewed', $attested, true), \in_array('noRealData', $attested, true), null, $clock->now(), \in_array('withoutPieces', $attested, true));
        } catch (DossierBuildRefused $refused) {
            return $this->page($build, $progress, $builds, $queue, $refused->getMessage());
        }
        $this->addFlash('status', 'Modèle publié : il se distribue, se partage et se duplique comme tout modèle.');

        return $this->back($build);
    }

    #[Route('/abandon', name: 'app_library_build_abandon', methods: ['POST'])]
    public function abandon(#[MapEntity] DossierBuild $build, Request $request, DossierBuilds $builds, BuildProgress $progress, DossierBuildQueue $queue, #[CurrentUser] User $me): Response
    {
        $this->guard($build, DossierBuildVoter::CHANGE);
        $this->token($build, $request);
        $title = $build->getTemplate()->getLibraryTitle();
        $refusal = $builds->abandon($me, $build, PostValue::trimmed($request, 'title'));
        if (null !== $refusal) {
            return $this->page($build, $progress, $builds, $queue, $refusal);
        }
        $this->addFlash('status', \sprintf('Construction « %s » abandonnée : le modèle est supprimé.', $title));

        return $this->redirectToRoute('app_library', status: Response::HTTP_SEE_OTHER);
    }

    private function page(DossierBuild $build, BuildProgress $progress, DossierBuilds $builds, DossierBuildQueue $queue, ?string $error = null): Response
    {
        $view = $progress->of($build);
        // While a chunk installs or its pièces print, each asking runs a few more passes once its answer is sent.
        if ($view['pending'] && DossierBuildState::Checking !== $build->getState()) {
            $queue->add($build);
        }

        return $this->render('library/build.html.twig', [
            'build' => $build,
            'template' => $build->getTemplate(),
            'view' => $view,
            'publication' => DossierBuildState::ToReview === $build->getState() ? $builds->publication($build) : null,
            'report' => $build->getLastReport(),
            'check' => $build->getLastCheck(),
            'refusals' => array_slice(array_reverse($build->getRefusals()), 0, 10),
            'refusalCount' => \count($build->getRefusals()),
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function back(DossierBuild $build): Response
    {
        return $this->redirectToRoute('app_library_build', ['id' => $build->getId()], Response::HTTP_SEE_OTHER);
    }

    private function guard(DossierBuild $build, string $attribute): void
    {
        if (!$this->isGranted($attribute, $build)) {
            throw new NotFoundHttpException('Not a construction of yours.');
        }
    }

    private function token(DossierBuild $build, Request $request): void
    {
        if (!$this->isCsrfTokenValid('library-build-'.$build->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('A stale form.');
        }
    }
}
