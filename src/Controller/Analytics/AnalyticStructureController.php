<?php

declare(strict_types=1);

namespace App\Controller\Analytics;

use App\Entity\Analytics\AnalyticAxis;
use App\Entity\Analytics\AnalyticKey;
use App\Entity\Analytics\AnalyticSection;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Repository\Analytics\AnalyticAxisRepository;
use App\Repository\Analytics\AnalyticKeyRepository;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Analytics\AnalyticStructure;
use App\Service\Shared\PostValue;
use App\Service\Shared\QueryValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Pilotage › Analytique › Axes et sections (step 5.1; design-ux.md § 3.2, gabarit L puis F): the
 * axes, their sections and the keys of distribution, created and deleted through
 * AnalyticStructure. A refused form comes back with its faults (422). Read with ANALYTICS_READ,
 * changed with ANALYTICS_ENTER.
 */
#[Route('/d/{dossier}/analytics/structure', requirements: ['dossier' => '\d+'])]
final class AnalyticStructureController extends AbstractController
{
    #[Route('', name: 'app_analytics_structure', methods: ['GET'])]
    public function index(Dossier $dossier, Request $request, AnalyticAxisRepository $axes, AnalyticSectionRepository $sections, AnalyticKeyRepository $keys): Response
    {
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_READ, $dossier)) {
            throw new NotFoundHttpException();
        }
        $editing = $keys->findOneBy(['dossier' => $dossier, 'code' => mb_strtoupper(QueryValue::trimmed($request, 'key'))]);

        return $this->page($dossier, $axes, $sections, $keys, null, [], $editing, null === $editing ? [] : ['code' => $editing->getCode(), 'label' => $editing->getLabel(), 'spec' => $editing->getSpec()]);
    }

    #[Route('/axes', name: 'app_analytics_axis_new', methods: ['POST'])]
    public function newAxis(Dossier $dossier, Request $request, AnalyticStructure $structure, AnalyticAxisRepository $axes, AnalyticSectionRepository $sections, AnalyticKeyRepository $keys, #[CurrentUser] User $me): Response
    {
        $this->allowed($dossier, $request, 'analytics-axis-'.$dossier->getId());
        $values = ['code' => PostValue::trimmed($request, 'code'), 'label' => PostValue::trimmed($request, 'label')];
        $errors = $structure->createAxis($dossier, $values['code'], $values['label'], $me);

        return [] === $errors ? $this->done($dossier, \sprintf('Axe %s créé.', mb_strtoupper($values['code']))) : $this->page($dossier, $axes, $sections, $keys, 'axis', $errors, null, $values);
    }

    #[Route('/axes/{code}/sections', name: 'app_analytics_section_new', methods: ['POST'])]
    public function newSection(Dossier $dossier, string $code, Request $request, AnalyticStructure $structure, AnalyticAxisRepository $axes, AnalyticSectionRepository $sections, AnalyticKeyRepository $keys, #[CurrentUser] User $me): Response
    {
        $axis = $axes->findOneBy(['dossier' => $dossier, 'code' => $code]) ?? throw new NotFoundHttpException();
        $this->allowed($dossier, $request, 'analytics-section-'.$axis->getId());
        $values = ['code' => PostValue::trimmed($request, 'code'), 'label' => PostValue::trimmed($request, 'label'), 'axis' => $axis->getCode()];
        $errors = $structure->createSection($axis, $values['code'], $values['label'], $me);

        return [] === $errors ? $this->done($dossier, \sprintf('Section %s créée.', mb_strtoupper($values['code']))) : $this->page($dossier, $axes, $sections, $keys, 'section-'.$axis->getCode(), $errors, null, $values);
    }

    #[Route('/keys', name: 'app_analytics_key_save', methods: ['POST'])]
    public function saveKey(Dossier $dossier, Request $request, AnalyticStructure $structure, AssistanceLevels $levels, AnalyticAxisRepository $axes, AnalyticSectionRepository $sections, AnalyticKeyRepository $keys, #[CurrentUser] User $me): Response
    {
        $this->allowed($dossier, $request, 'analytics-key-'.$dossier->getId());
        $editing = $keys->findOneBy(['dossier' => $dossier, 'code' => PostValue::trimmed($request, 'editing')]);
        $values = ['code' => PostValue::trimmed($request, 'code'), 'label' => PostValue::trimmed($request, 'label'), 'spec' => PostValue::trimmed($request, 'spec')];
        $saved = $structure->saveKey($dossier, $editing, $values['code'], $values['label'], $values['spec'], $levels->for($dossier), $me);
        if ([] !== $saved['errors']) {
            return $this->page($dossier, $axes, $sections, $keys, 'key', $saved['errors'], $editing, $values);
        }

        return $this->done($dossier, $saved['notice'] ?? \sprintf('Clé %s enregistrée.', $editing?->getCode() ?? mb_strtoupper($values['code'])));
    }

    #[Route('/{kind}/{code}/delete', name: 'app_analytics_structure_delete', requirements: ['kind' => 'axis|section|key'], methods: ['POST'])]
    public function delete(Dossier $dossier, string $kind, string $code, Request $request, AnalyticStructure $structure, AnalyticAxisRepository $axes, AnalyticSectionRepository $sections, AnalyticKeyRepository $keys, #[CurrentUser] User $me): Response
    {
        $subject = match ($kind) {
            'axis' => $axes->findOneBy(['dossier' => $dossier, 'code' => $code]),
            'section' => $sections->findOneBy(['dossier' => $dossier, 'code' => $code]),
            default => $keys->findOneBy(['dossier' => $dossier, 'code' => $code]),
        } ?? throw new NotFoundHttpException();
        $this->allowed($dossier, $request, 'analytics-delete-'.$kind.'-'.$code);
        $refusal = $structure->delete($subject, $me);

        return $this->done($dossier, $refusal ?? \sprintf('%s %s supprimé%s.', match (true) {
            $subject instanceof AnalyticAxis => 'Axe',
            $subject instanceof AnalyticSection => 'Section',
            default => 'Clé',
        }, $code, $subject instanceof AnalyticAxis ? '' : 'e'));
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string> $values
     */
    private function page(Dossier $dossier, AnalyticAxisRepository $axes, AnalyticSectionRepository $sections, AnalyticKeyRepository $keys, ?string $form, array $errors, ?AnalyticKey $editing, array $values): Response
    {
        $axisList = $axes->findBy(['dossier' => $dossier], ['code' => 'ASC']);
        $byAxis = [];
        foreach ($sections->findBy(['dossier' => $dossier], ['code' => 'ASC']) as $section) {
            $byAxis[$section->getAxis()->getCode()][] = $section;
        }

        return $this->render('analytics/structure.html.twig', [
            'dossier' => $dossier,
            'axis_list' => $axisList,
            'sections_by_axis' => $byAxis,
            'key_list' => $keys->findBy(['dossier' => $dossier], ['code' => 'ASC']),
            'form' => $form,
            'errors' => $errors,
            'values' => $values,
            'editing' => $editing,
            'can_edit' => $this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function allowed(Dossier $dossier, Request $request, string $token): void
    {
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier) || !$this->isCsrfTokenValid($token, $request->request->getString('_token'))) {
            throw new NotFoundHttpException();
        }
    }

    private function done(Dossier $dossier, string $message): Response
    {
        $this->addFlash('status', $message);

        return $this->redirectToRoute('app_analytics_structure', ['dossier' => $dossier->getId()]);
    }
}
