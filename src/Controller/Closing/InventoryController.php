<?php

declare(strict_types=1);

namespace App\Controller\Closing;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Closing\InventoryWorkKind;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Closing\Inventory\InventoryBoardRow;
use App\Service\Closing\Inventory\InventoryRows;
use App\Service\Closing\Inventory\InventoryWorks;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\PostValue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Immobilisations et clôture › Travaux d'inventaire (step 3.5; design-ux.md § 3.2, gabarit T then E
 * by cycle): the dashboard of the exercise's work - every cycle, its pièce, where it stands, done and
 * left -, each line opening its assistant: the cycle's hypotheses (« Enregistrer », F10), what they
 * come to and the entry proposed through the gateway (InventoryWorks). Read with ASSETS_READ, entered
 * with ASSETS_ENTER (the general area); at « Aucun filet » a student sees neither the calculation nor
 * the proposal, and enters the entries alone under the pièce the screen names.
 *
 * @phpstan-import-type Line from InventoryRows
 */
#[Route('/d/{dossier}/closing/inventory', requirements: ['dossier' => '\d+'])]
final class InventoryController extends AbstractController
{
    private const string KINDS = 'reversals|stocks|receivables|securities|accruals|provisions|conversion|loans';

    #[Route('', name: 'app_inventory', methods: ['GET'])]
    public function index(Dossier $dossier, InventoryWorks $works, AssistanceLevels $levels): Response
    {
        if (!$this->isGranted(DossierRightVoter::ASSETS_READ, $dossier)) {
            throw new NotFoundHttpException('Not for this profile.');
        }
        $exercise = $works->exercise($dossier);
        $calculates = $this->calculates($dossier, $levels);
        $rows = null === $exercise ? [] : $works->board($dossier, $exercise, $calculates);

        return $this->render('closing/inventory/index.html.twig', [
            'dossier' => $dossier,
            'exercise' => $exercise,
            'calculates' => $calculates,
            'board_rows' => $rows,
            'done' => \count(array_filter($rows, static fn (InventoryBoardRow $row): bool => $row->state->isDone())),
            'left' => \count(array_filter($rows, static fn (InventoryBoardRow $row): bool => $row->state->isLeft())),
            'behaviour' => $works->behaviour($dossier),
        ]);
    }

    #[Route('/{kind}', name: 'app_inventory_work', requirements: ['kind' => self::KINDS], methods: ['GET'])]
    public function work(Dossier $dossier, string $kind, InventoryWorks $works, AssistanceLevels $levels): Response
    {
        if (!$this->isGranted(DossierRightVoter::ASSETS_READ, $dossier)) {
            throw new NotFoundHttpException('Not for this profile.');
        }

        return $this->show($dossier, InventoryWorkKind::from($kind), $works, $levels);
    }

    #[Route('/{kind}', name: 'app_inventory_work_save', requirements: ['kind' => self::KINDS], methods: ['POST'])]
    public function save(Dossier $dossier, string $kind, Request $request, InventoryWorks $works, AssistanceLevels $levels, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $cycle = InventoryWorkKind::from($kind);
        $exercise = $works->exercise($dossier);
        if (!$cycle->hasHypotheses() || null === $exercise || !$this->isGranted(DossierRightVoter::ASSETS_ENTER, $dossier) || !$this->isCsrfTokenValid('inventory-'.$kind.'-'.$dossier->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Not yours to change.');
        }
        $saved = $works->save($dossier, $exercise, $cycle, PostValue::rows($request, 'rows'), $me);
        if ([] !== $saved['errors']) {
            return $this->show($dossier, $cycle, $works, $levels, $saved);
        }
        $entityManager->flush();
        $this->addFlash('status', \sprintf('%s : hypothèses enregistrées.', $cycle->label()));

        return $this->redirectToRoute('app_inventory_work', ['dossier' => $dossier->getId(), 'kind' => $kind], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{kind}/post', name: 'app_inventory_work_post', requirements: ['kind' => self::KINDS], methods: ['POST'])]
    public function post(Dossier $dossier, string $kind, Request $request, InventoryWorks $works, AssistanceLevels $levels, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $cycle = InventoryWorkKind::from($kind);
        $exercise = $works->exercise($dossier);
        if (null === $exercise || !$this->isGranted(DossierRightVoter::ASSETS_ENTER, $dossier) || !$this->isCsrfTokenValid('inventory-post-'.$kind.'-'.$dossier->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Not yours to change.');
        }
        $proposal = $works->proposal($dossier, $exercise, $cycle, $works->computation($dossier, $exercise, $cycle));
        if (null === $proposal || !$this->calculates($dossier, $levels) || AccountingBehaviour::LetEnter === $works->behaviour($dossier) || [] !== $works->standing($dossier, $proposal->document)) {
            throw new NotFoundHttpException('This entry is not posted from here.');
        }
        $check = $works->post($dossier, $exercise, $cycle, $me);
        if ($check->posted) {
            $entityManager->flush();
            $this->addFlash('status', \sprintf('Écriture %s passée au brouillard.', $proposal->document));
        } else {
            $this->addFlash('error', 'L’écriture n’est pas passée : '.implode(' ', array_unique([...array_values($check->errors), ...array_map(static fn ($control): string => $control->message, array_filter($check->controls(), static fn ($control): bool => $control->blocking))])));
        }

        return $this->redirectToRoute('app_inventory_work', ['dossier' => $dossier->getId(), 'kind' => $kind], Response::HTTP_SEE_OTHER);
    }

    /** @param array{lines: list<Line>, errors: array<int, array<string, string>>}|null $refused */
    private function show(Dossier $dossier, InventoryWorkKind $kind, InventoryWorks $works, AssistanceLevels $levels, ?array $refused = null): Response
    {
        $exercise = $works->exercise($dossier);
        if (null === $exercise) {
            return $this->redirectToRoute('app_inventory', ['dossier' => $dossier->getId()]);
        }
        $calculates = $this->calculates($dossier, $levels);
        $assistant = $works->assistant($kind);
        $context = $works->context($dossier, $exercise, $kind);
        $lines = $refused['lines'] ?? $works->lines($dossier, $exercise, $kind, $context);
        $computation = null === $refused && $calculates ? $assistant->compute($context, $lines) : null;
        $proposal = null === $computation ? null : $works->proposal($dossier, $exercise, $kind, $computation);
        $document = InventoryWorks::document($exercise, $kind);

        return $this->render('closing/inventory/work.html.twig', [
            'dossier' => $dossier,
            'exercise' => $exercise,
            'kind' => $kind,
            'day' => InventoryWorks::day($exercise, $kind),
            'explanation' => $assistant->explanation(),
            'fields' => $assistant->fields($context),
            'lines' => $lines,
            'blank_lines' => $kind->hasHypotheses() ? 3 : 0,
            'errors' => $refused['errors'] ?? [],
            'calculates' => $calculates,
            'computation' => $computation,
            'behaviour' => $works->behaviour($dossier),
            'journal' => $works->journal($dossier),
            'document' => $document,
            'reached' => $dossier->getDossierDate() >= InventoryWorks::day($exercise, $kind),
            'entry' => [
                'entries' => $works->entries($dossier, $document),
                'standing' => $works->standing($dossier, $document),
                'proposal' => $proposal,
                'check' => null === $proposal ? null : $works->check($dossier, $proposal),
            ],
        ], new Response(null, null === $refused ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function calculates(Dossier $dossier, AssistanceLevels $levels): bool
    {
        return Assistance::at($levels->for($dossier))->calculatesInventory($this->isGranted('ROLE_TEACHER'));
    }
}
