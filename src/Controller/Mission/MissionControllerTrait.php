<?php

declare(strict_types=1);

namespace App\Controller\Mission;

use App\Entity\Mission\Mission;
use App\Repository\Mission\MissionRepository;
use App\Security\Voter\MissionVoter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The mission of the address and its form's token: what the caller asks to do with it is MissionVoter's (a 404
 * otherwise), changing it unless it says less - a page read asks VIEW, a mission of the common library being read by
 * every teacher and changed by nobody (step 12.4).
 */
trait MissionControllerTrait
{
    private function mission(int $id, MissionRepository $missions, string $right = MissionVoter::EDIT): Mission
    {
        $mission = $missions->find($id);
        if (null === $mission || !$this->isGranted($right, $mission)) {
            throw new NotFoundHttpException('No such mission.');
        }

        return $mission;
    }

    /** A tab: read, or posted. */
    private function tabMission(int $id, MissionRepository $missions, Request $request): Mission
    {
        return $this->mission($id, $missions, $request->isMethodSafe() ? MissionVoter::VIEW : MissionVoter::EDIT);
    }

    private function refuseBadToken(Mission $mission, Request $request): void
    {
        if (!$this->isCsrfTokenValid('mission-'.$mission->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Bad token.');
        }
    }
}
