<?php

declare(strict_types=1);

namespace App\Controller\Analytics;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Analytics\AnalyticMovementKind;
use App\Repository\Analytics\AnalyticMovementRepository;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Security\Voter\DossierRightVoter;
use App\Service\Analytics\AnalyticMovements;
use App\Service\Shared\DateValue;
use App\Service\Shared\PostValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Pilotage › Analytique › Opérations analytiques (step 5.1): the reventilations, charges supplétives
 * and differences of incorporation of the dossier, in date order, and the form of a new one
 * (AnalyticMovements). Read with ANALYTICS_READ, changed with ANALYTICS_ENTER.
 */
#[Route('/d/{dossier}/analytics/movements', requirements: ['dossier' => '\d+'])]
final class AnalyticMovementsController extends AbstractController
{
    public const int ROWS = 6;

    #[Route('', name: 'app_analytics_movements', methods: ['GET'])]
    public function index(Dossier $dossier, AnalyticMovementRepository $movements, AnalyticSectionRepository $sections): Response
    {
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_READ, $dossier)) {
            throw new NotFoundHttpException();
        }

        return $this->page($dossier, $movements, $sections, [], ['kind' => AnalyticMovementKind::Reallocation->value, 'date' => $dossier->getDossierDate()->format('Y-m-d')], []);
    }

    #[Route('', name: 'app_analytics_movement_new', methods: ['POST'])]
    public function create(Dossier $dossier, Request $request, AnalyticMovements $writer, AnalyticMovementRepository $movements, AnalyticSectionRepository $sections, #[CurrentUser] User $me): Response
    {
        $this->allowed($dossier, $request, 'analytics-movement-'.$dossier->getId());
        $kind = AnalyticMovementKind::tryFrom(PostValue::trimmed($request, 'kind')) ?? AnalyticMovementKind::Reallocation;
        $values = ['kind' => $kind->value, 'date' => PostValue::trimmed($request, 'date'), 'label' => PostValue::trimmed($request, 'label'), 'account' => PostValue::trimmed($request, 'account')];
        $rows = PostValue::rows($request, 'lines');
        $errors = $writer->record($dossier, $kind, $values['date'], $values['label'], $values['account'], $rows, $me);
        if ([] !== $errors) {
            return $this->page($dossier, $movements, $sections, $errors, $values, $rows);
        }
        $this->addFlash('status', \sprintf('%s enregistrée.', $kind->label()));

        return $this->redirectToRoute('app_analytics_movements', ['dossier' => $dossier->getId()]);
    }

    #[Route('/{id}/delete', name: 'app_analytics_movement_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Dossier $dossier, int $id, Request $request, AnalyticMovements $writer, AnalyticMovementRepository $movements, #[CurrentUser] User $me): Response
    {
        $movement = $movements->findOneBy(['dossier' => $dossier, 'id' => $id]) ?? throw new NotFoundHttpException();
        $this->allowed($dossier, $request, 'analytics-movement-delete-'.$id);
        $writer->delete($movement, $me);
        $this->addFlash('status', 'Opération analytique supprimée.');

        return $this->redirectToRoute('app_analytics_movements', ['dossier' => $dossier->getId()]);
    }

    /**
     * @param array<string, string>       $errors
     * @param array<string, string>       $values
     * @param list<array<string, string>> $rows
     */
    private function page(Dossier $dossier, AnalyticMovementRepository $movements, AnalyticSectionRepository $sections, array $errors, array $values, array $rows): Response
    {
        return $this->render('analytics/movements.html.twig', [
            'dossier' => $dossier,
            'movement_list' => $movements->findBy(['dossier' => $dossier], ['movementDate' => 'ASC', 'id' => 'ASC']),
            'section_list' => $sections->findBy(['dossier' => $dossier], ['code' => 'ASC']),
            'kinds' => AnalyticMovementKind::cases(),
            'errors' => $errors,
            'values' => $values,
            'date_value' => DateValue::parse($values['date'] ?? ''),
            'line_rows' => array_pad($rows, self::ROWS, []),
            'can_edit' => $this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function allowed(Dossier $dossier, Request $request, string $token): void
    {
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier) || !$this->isCsrfTokenValid($token, $request->request->getString('_token'))) {
            throw new NotFoundHttpException();
        }
    }
}
