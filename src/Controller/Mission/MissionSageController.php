<?php

declare(strict_types=1);

namespace App\Controller\Mission;

use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Mission\SageCodeKind;
use App\Repository\Mission\MissionRepository;
use App\Security\Voter\SageDepositVoter;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\Sage\DossierPlanJournal;
use App\Service\Mission\Sage\DossierPlanThirdParty;
use App\Service\Mission\Sage\SageCorrespondences;
use App\Service\Mission\Sage\SageDeposits;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Mission › Correspondances Sage (lot 8, step 8.5; conception § 15): the codes of Sage met in the
 * deposits of a mission played on Sage, what the rule proposes, the teacher's decision for each (F10
 * saves), and « Réimporter ». The mission's author's alone (SageDepositVoter::DECIDE and REIMPORT:
 * a 404 for anybody else); a mission played in Peyra has no such tab.
 */
#[Route('/teacher/library/missions/{id}/sage', requirements: ['id' => '\d+'])]
final class MissionSageController extends AbstractController
{
    use MissionControllerTrait;

    #[Route('', name: 'app_mission_sage_matches', methods: ['GET', 'POST'])]
    public function show(int $id, Request $request, MissionRepository $missions, SageCorrespondences $doors, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $mission = $this->sageMission($id, $missions, SageDepositVoter::DECIDE);
        $errors = [];
        $typed = null;
        $status = Response::HTTP_OK;
        if ($request->isMethod('POST')) {
            $this->refuseBadToken($mission, $request);
            $typed = [];
            foreach ($request->request->all('decision') as $kind => $codes) {
                foreach (\is_array($codes) ? $codes : [] as $code => $target) {
                    $typed[(string) $kind][(string) $code] = \is_string($target) ? $target : '';
                }
            }
            try {
                $changed = $doors->save($mission, $typed, $me, $clock->now());
                $this->addFlash('status', 0 === $changed ? 'Aucune correspondance n’a changé.' : \sprintf('%d correspondance%s enregistrée%s : elle vaut pour les dépôts suivants.', $changed, $changed > 1 ? 's' : '', $changed > 1 ? 's' : ''));

                return $this->redirectToRoute('app_mission_sage_matches', ['id' => $id], Response::HTTP_SEE_OTHER);
            } catch (MissionRefused $refused) {
                $errors = $refused->errors;
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
        }
        $plan = $doors->modelPlan($mission);

        return $this->render('mission/sage/matches.html.twig', [
            'mission' => $mission,
            'mission_tab' => 'sage',
            'reading' => $doors->reading($mission),
            'kinds' => SageCodeKind::cases(),
            'typed' => $typed,
            'errors' => $errors,
            'has_model' => null !== $plan,
            'third_parties' => array_map(static fn (DossierPlanThirdParty $thirdParty): array => ['value' => $thirdParty->code, 'label' => $thirdParty->code.' · '.$thirdParty->name], $plan->thirdParties ?? []),
            'journals' => array_map(static fn (DossierPlanJournal $journal): array => ['value' => $journal->code, 'label' => $journal->code.' · '.$journal->label], $plan->journals ?? []),
            'may_reimport' => $this->isGranted(SageDepositVoter::REIMPORT, $mission),
        ], new Response(status: $status));
    }

    #[Route('/reimport', name: 'app_mission_sage_reimport', methods: ['POST'])]
    public function reimport(int $id, Request $request, MissionRepository $missions, SageDeposits $deposits, #[CurrentUser] User $me): Response
    {
        $mission = $this->sageMission($id, $missions, SageDepositVoter::REIMPORT);
        $this->refuseBadToken($mission, $request);
        $sent = $deposits->reimport($mission, $me);
        $this->addFlash('status', 0 === $sent ? 'Aucun dépôt à réimporter.' : \sprintf('%d dépôt%s sera%s lu%s de nouveau avec les correspondances d’aujourd’hui.', $sent, $sent > 1 ? 's' : '', $sent > 1 ? 'ont' : '', $sent > 1 ? 's' : ''));

        return $this->redirectToRoute('app_mission_sage_matches', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    private function sageMission(int $id, MissionRepository $missions, string $attribute): Mission
    {
        $mission = $missions->find($id);
        if (null === $mission || !$mission->isOnSage() || !$this->isGranted($attribute, $mission)) {
            throw new NotFoundHttpException('No such mission played on Sage.');
        }

        return $mission;
    }
}
