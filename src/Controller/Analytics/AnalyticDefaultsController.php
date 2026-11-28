<?php

declare(strict_types=1);

namespace App\Controller\Analytics;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Analytics\AnalyticAccountSettingRepository;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Analytics\AnalyticStructure;
use App\Service\Shared\PostValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Pilotage › Analytique › Ventilations par défaut (step 5.1): the charge and product accounts of the
 * plan, each with its ventilation by default (applied to a line whose Analytique cell is left
 * empty) and its « non incorporable » mark (the reconciliation), one account changed at a time
 * through AnalyticStructure. Read with ANALYTICS_READ, changed with ANALYTICS_ENTER.
 */
#[Route('/d/{dossier}/analytics/defaults', requirements: ['dossier' => '\d+'])]
final class AnalyticDefaultsController extends AbstractController
{
    #[Route('', name: 'app_analytics_defaults', methods: ['GET'])]
    public function index(Dossier $dossier, AccountRepository $accounts, AnalyticAccountSettingRepository $settings): Response
    {
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_READ, $dossier)) {
            throw new NotFoundHttpException();
        }

        return $this->page($dossier, $accounts, $settings, null, [], []);
    }

    #[Route('/{number}', name: 'app_analytics_default_save', requirements: ['number' => '\d{6,8}'], methods: ['POST'])]
    public function save(Dossier $dossier, string $number, Request $request, AccountRepository $accounts, AnalyticAccountSettingRepository $settings, AnalyticStructure $structure, AssistanceLevels $levels, #[CurrentUser] User $me): Response
    {
        $account = $accounts->findOneByNumber($dossier, $number) ?? throw new NotFoundHttpException();
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier) || !$this->isCsrfTokenValid('analytics-default-'.$dossier->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException();
        }
        $values = ['spec' => PostValue::trimmed($request, 'spec'), 'nonIncorporable' => '1' === PostValue::trimmed($request, 'non_incorporable') ? '1' : ''];
        $saved = $structure->saveAccountSetting($account, $values['spec'], '1' === $values['nonIncorporable'], $levels->for($dossier), $me);
        if ([] !== $saved['errors']) {
            return $this->page($dossier, $accounts, $settings, $number, $saved['errors'], $values);
        }
        $this->addFlash('status', $saved['notice'] ?? \sprintf('Compte %s enregistré.', $number));

        return $this->redirect($this->generateUrl('app_analytics_defaults', ['dossier' => $dossier->getId()]).'#compte-'.$number);
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string> $values
     */
    private function page(Dossier $dossier, AccountRepository $accounts, AnalyticAccountSettingRepository $settings, ?string $refused, array $errors, array $values): Response
    {
        $byAccount = [];
        foreach ($settings->findBy(['dossier' => $dossier]) as $setting) {
            $byAccount['#'.$setting->getAccount()->getNumber()] = $setting;
        }
        $rows = [];
        foreach ($accounts->findPlan($dossier) as $account) {
            if (\in_array($account->getClassDigit(), [6, 7], true)) {
                $rows[] = ['account' => $account, 'setting' => $byAccount['#'.$account->getNumber()] ?? null];
            }
        }

        return $this->render('analytics/defaults.html.twig', [
            'dossier' => $dossier,
            'account_rows' => $rows,
            'refused' => $refused,
            'errors' => $errors,
            'values' => $values,
            'can_edit' => $this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
