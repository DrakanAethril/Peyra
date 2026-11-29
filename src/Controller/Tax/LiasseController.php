<?php

declare(strict_types=1);

namespace App\Controller\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Identity\User;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\PostValue;
use App\Service\Tax\Liasse\LiasseForms;
use App\Service\Tax\Liasse\Liasses;
use App\Service\Tax\Liasse\LiasseWorkbench;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Fiscalité › Liasse fiscale (step 3.7b; design-ux.md § 3.2, « Liasse fiscale », gabarit E): the tax return
 * of the corporate tax's exercise - the 2065, the 2050 and 2051 (balance sheet), the 2052 and 2053 (income
 * statement), the annexed tables 2054 to 2057 and 2059-A (step 3.7c), the 2058-A, B and C taken up from
 * Impôt sur les sociétés, and the coherence controls between the tables. At G, B and A each case is fed from the books and may be changed with a justification; at
 * « Aucun filet » every case is typed. « Enregistrer » (F10) keeps what a view sends; « Télédéclarer » is
 * on the simulated portal (LiassePortalController). Reading: TAX_READ; writing: TAX_ENTER.
 */
#[Route('/d/{dossier}/tax/liasse', requirements: ['dossier' => '\d+'])]
final class LiasseController extends AbstractController
{
    public const array VIEWS = ['2065' => '2065 · Déclaration de résultat', '2050' => '2050 · Bilan actif', '2051' => '2051 · Bilan passif', '2052' => '2052 · Compte de résultat', '2053' => '2053 · Compte de résultat (suite)', '2054' => '2054 · Immobilisations', '2055' => '2055 · Amortissements', '2056' => '2056 · Provisions', '2057' => '2057 · Échéances des créances et des dettes', '2059' => '2059-A · Plus et moins-values', '2058' => '2058-A, B, C · Résultat fiscal', 'controls' => 'Contrôles de cohérence'];

    #[Route('', name: 'app_tax_liasse', methods: ['GET'])]
    public function declaration(Dossier $dossier, Liasses $liasses, AssistanceLevels $levels): Response
    {
        return $this->view('2065', $dossier, $liasses, $levels);
    }

    #[Route('/{view}', name: 'app_tax_liasse_view', requirements: ['view' => '2050|2051|2052|2053|2054|2055|2056|2057|2059|2058|controls'], methods: ['GET'])]
    public function form(Dossier $dossier, string $view, Liasses $liasses, AssistanceLevels $levels): Response
    {
        return $this->view($view, $dossier, $liasses, $levels);
    }

    /** « Enregistrer » (F10) of a view: what it sends, read whole; the view again with its faults (422), or back to it. */
    #[Route('/save', name: 'app_tax_liasse_save', methods: ['POST'])]
    public function save(Dossier $dossier, Request $request, Liasses $liasses, AssistanceLevels $levels, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $view = PostValue::trimmed($request, 'view');
        [$exercise, $bench] = $this->bench($dossier, $liasses, $levels);
        if (!isset(self::VIEWS[$view]) || null === $bench || $bench->isFiled() || !$this->isGranted(DossierRightVoter::TAX_ENTER, $dossier) || !$this->isCsrfTokenValid('liasse-'.$dossier->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Not yours to change.');
        }
        $amounts = PostValue::stringsByKey($request, 'amount');
        $notes = PostValue::stringsByKey($request, 'note');
        $errors = $liasses->save($dossier, $bench, $amounts, $notes, $me);
        if ([] !== $errors) {
            return $this->view($view, $dossier, $liasses, $levels, $errors, ['amount' => $amounts, 'note' => $notes]);
        }
        $entityManager->flush();
        $this->addFlash('status', \sprintf('Liasse fiscale de l’exercice %s enregistrée.', $exercise?->getCode()));

        return $this->redirect(self::path($this, $dossier, $view), Response::HTTP_SEE_OTHER);
    }

    public static function path(AbstractController $controller, Dossier $dossier, string $view): string
    {
        return '2065' === $view
            ? $controller->generateUrl('app_tax_liasse', ['dossier' => $dossier->getId()])
            : $controller->generateUrl('app_tax_liasse_view', ['dossier' => $dossier->getId(), 'view' => $view]);
    }

    /**
     * @param array<string, string>                                               $errors
     * @param array{amount?: array<string, string>, note?: array<string, string>} $posted
     */
    private function view(string $view, Dossier $dossier, Liasses $liasses, AssistanceLevels $levels, array $errors = [], array $posted = []): Response
    {
        [$exercise, $bench] = $this->bench($dossier, $liasses, $levels);
        $assistance = Assistance::at($levels->for($dossier));
        $checks = $assistance->showsLiasseChecks($this->isGranted('ROLE_TEACHER'));

        return $this->render('2065' === $view || '2058' === $view || 'controls' === $view ? 'tax/liasse/'.$view.'.html.twig' : 'tax/liasse/form.html.twig', [
            'dossier' => $dossier,
            'liasse_view' => $view,
            'views' => self::VIEWS,
            'exercise' => $exercise,
            'built' => $liasses->isBuiltFor($dossier),
            'bench' => $bench,
            'liasse_form' => null === $bench ? null : $bench->forms->form('2059' === $view ? LiasseForms::DISPOSALS : $view),
            'checks' => $checks,
            'blocking' => $assistance->blocksLiasseOnIncoherence(),
            'gaps' => null === $bench ? [] : $bench->gaps(),
            'errors' => $errors,
            'posted' => $posted,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** @return array{0: ?Exercise, 1: ?LiasseWorkbench} */
    private function bench(Dossier $dossier, Liasses $liasses, AssistanceLevels $levels): array
    {
        if (!$this->isGranted(DossierRightVoter::TAX_READ, $dossier)) {
            throw new NotFoundHttpException('Taxes closed to this profile.');
        }
        $exercise = $liasses->exercise($dossier);
        if (null === $exercise || !$liasses->isBuiltFor($dossier)) {
            return [$exercise, null];
        }
        $assistance = Assistance::at($levels->for($dossier));

        return [$exercise, $liasses->workbench($dossier, $exercise, $assistance->feedsLiasse(), $assistance->prefillsTaxResult())];
    }
}
