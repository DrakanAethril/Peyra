<?php

declare(strict_types=1);

namespace App\Controller\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Identity\User;
use App\Enum\Accounting\AccountingBehaviour;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\PostValue;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Corporate\CorporateTaxWorkbench;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Fiscalité › Impôt sur les sociétés (step 3.7a; design-ux.md § 3.2, « Résultat fiscal et IS », gabarit
 * E): the exercise's 2058-A (réintégrations, déductions, résultat fiscal), 2058-B (deficits), 2058-C
 * (allocation of the previous result), the tax at the reduced and normal rates with its entry, the
 * instalments and the balance - each paid on the simulated portal. Every line shows where its amount
 * comes from; at G the lines Peyra reads in the books are filled from them, at B, A and 0 typed, the
 * books beside them but at 0. « Enregistrer » (F10) keeps what the view sends. Reading: TAX_READ;
 * writing: TAX_ENTER.
 */
#[Route('/d/{dossier}/tax/corporate', requirements: ['dossier' => '\d+'])]
final class CorporateTaxController extends AbstractController
{
    private const array VIEWS = ['result' => '2058-A · Résultat fiscal', 'losses' => '2058-B · Déficits', 'allocation' => '2058-C · Affectation du résultat', 'tax' => 'Calcul de l’IS', 'payments' => 'Acomptes et solde'];

    #[Route('', name: 'app_tax_corporate', methods: ['GET'])]
    public function result(Dossier $dossier, CorporateTaxReturns $returns, AssistanceLevels $levels): Response
    {
        return $this->view('result', $dossier, $returns, $levels);
    }

    #[Route('/losses', name: 'app_tax_corporate_losses', methods: ['GET'])]
    public function losses(Dossier $dossier, CorporateTaxReturns $returns, AssistanceLevels $levels): Response
    {
        return $this->view('losses', $dossier, $returns, $levels);
    }

    #[Route('/allocation', name: 'app_tax_corporate_allocation', methods: ['GET'])]
    public function allocation(Dossier $dossier, CorporateTaxReturns $returns, AssistanceLevels $levels): Response
    {
        return $this->view('allocation', $dossier, $returns, $levels);
    }

    #[Route('/tax', name: 'app_tax_corporate_tax', methods: ['GET'])]
    public function tax(Dossier $dossier, CorporateTaxReturns $returns, AssistanceLevels $levels): Response
    {
        return $this->view('tax', $dossier, $returns, $levels);
    }

    #[Route('/payments', name: 'app_tax_corporate_payments', methods: ['GET'])]
    public function payments(Dossier $dossier, CorporateTaxReturns $returns, AssistanceLevels $levels): Response
    {
        return $this->view('payments', $dossier, $returns, $levels);
    }

    /** « Enregistrer » (F10) of a view: what it sends, read whole; the view again with its faults (422), or back to it. */
    #[Route('/save', name: 'app_tax_corporate_save', methods: ['POST'])]
    public function save(Dossier $dossier, Request $request, CorporateTaxReturns $returns, AssistanceLevels $levels, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $view = PostValue::trimmed($request, 'view');
        [$exercise, $bench] = $this->bench($dossier, $returns, $levels);
        if (!isset(self::VIEWS[$view]) || null === $bench || !$this->isGranted(DossierRightVoter::TAX_ENTER, $dossier) || !$this->isCsrfTokenValid('corporate-tax-'.$dossier->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Not yours to change.');
        }
        $fields = [];
        foreach (['carried_forward', 'reference_tax', 'reference_tax_before'] as $field) {
            if ($request->request->has($field)) {
                $fields[$field] = PostValue::trimmed($request, $field);
            }
        }
        if ($request->request->has('sme_capital_sent')) {
            $fields['sme_capital'] = '1' === PostValue::trimmed($request, 'sme_capital') ? '1' : '0';
        }
        $errors = $returns->save($dossier, $bench, PostValue::stringsByKey($request, 'amount'), PostValue::stringsByKey($request, 'note'), $fields, $me);
        if ([] !== $errors) {
            return $this->view($view, $dossier, $returns, $levels, $errors, ['amount' => PostValue::stringsByKey($request, 'amount'), 'note' => PostValue::stringsByKey($request, 'note')] + $fields);
        }
        $entityManager->flush();
        $this->addFlash('status', \sprintf('Impôt sur les sociétés de l’exercice %s enregistré.', $exercise?->getCode()));

        return $this->redirectToRoute('app_tax_corporate'.('result' === $view ? '' : '_'.$view), ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER);
    }

    /** « Passer l'écriture au brouillard »: the tax of the exercise, through the gateway. */
    #[Route('/tax/post', name: 'app_tax_corporate_tax_post', methods: ['POST'])]
    public function post(Dossier $dossier, Request $request, CorporateTaxReturns $returns, AssistanceLevels $levels, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        [, $bench] = $this->bench($dossier, $returns, $levels);
        if (null === $bench || !$this->isGranted(DossierRightVoter::TAX_ENTER, $dossier) || !$this->isCsrfTokenValid('corporate-tax-post-'.$dossier->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Not yours to change.');
        }
        $proposal = $this->blocked($dossier, $bench, $levels) ? null : $returns->taxProposal($dossier, $bench);
        if (null === $proposal || !$this->assistance($dossier, $levels)->calculatesCorporateTax($this->isGranted('ROLE_TEACHER')) || AccountingBehaviour::LetEnter === $returns->behaviour($dossier) || [] !== $returns->written($dossier, $proposal->document)['standing']) {
            throw new NotFoundHttpException('This entry is not posted from here.');
        }
        $check = $returns->post($dossier, $proposal, $me);
        if ($check->posted) {
            $entityManager->flush();
            $this->addFlash('status', \sprintf('Écriture %s passée au brouillard.', $proposal->document));
        } else {
            $this->addFlash('error', 'L’écriture n’est pas passée : '.implode(' ', array_unique([...array_values($check->errors), ...array_map(static fn ($control): string => $control->message, array_filter($check->controls(), static fn ($control): bool => $control->blocking))])));
        }

        return $this->redirectToRoute('app_tax_corporate_tax', ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array<string, string>                                               $errors
     * @param array{amount?: array<string, string>, note?: array<string, string>} $posted
     */
    private function view(string $view, Dossier $dossier, CorporateTaxReturns $returns, AssistanceLevels $levels, array $errors = [], array $posted = []): Response
    {
        [$exercise, $bench] = $this->bench($dossier, $returns, $levels);
        $teacher = $this->isGranted('ROLE_TEACHER');
        $assistance = $this->assistance($dossier, $levels);
        $calculates = $assistance->calculatesCorporateTax($teacher);
        $blocked = null !== $bench && $this->blocked($dossier, $bench, $levels);
        $proposal = null !== $bench && 'tax' === $view && $calculates && !$blocked ? $returns->taxProposal($dossier, $bench) : null;
        $document = null === $exercise ? '' : CorporateTaxReturns::taxDocument($exercise);

        return $this->render('tax/corporate/'.$view.'.html.twig', [
            'dossier' => $dossier,
            'corporate_view' => $view,
            'views' => self::VIEWS,
            'exercise' => $exercise,
            'bench' => $bench,
            'checks' => $assistance->showsTaxResultChecks($teacher),
            'calculates' => $calculates,
            'blocking' => $assistance->blocksTaxResultOnGaps(),
            'blocked' => $blocked,
            'gaps' => null === $bench ? [] : $bench->gaps(),
            'errors' => $errors,
            'posted' => $posted,
            'behaviour' => $returns->behaviour($dossier),
            'slips' => null !== $bench && 'payments' === $view ? $returns->slips($dossier, $bench, $calculates) : [],
            'document' => $document,
            'entry' => null === $bench || 'tax' !== $view ? null : $returns->written($dossier, $document) + [
                'proposal' => $proposal,
                'check' => null === $proposal ? null : $returns->check($dossier, $proposal),
            ],
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** @return array{0: ?Exercise, 1: ?CorporateTaxWorkbench} */
    private function bench(Dossier $dossier, CorporateTaxReturns $returns, AssistanceLevels $levels): array
    {
        if (!$this->isGranted(DossierRightVoter::TAX_READ, $dossier)) {
            throw new NotFoundHttpException('Taxes closed to this profile.');
        }
        $exercise = $returns->exercise($dossier);

        return [$exercise, null === $exercise ? null : $returns->workbench($dossier, $exercise, $this->assistance($dossier, $levels)->prefillsTaxResult())];
    }

    /** A gap with the books stops the tax's entry and its balance where the level blocks (G and B). */
    private function blocked(Dossier $dossier, CorporateTaxWorkbench $bench, AssistanceLevels $levels): bool
    {
        return $this->assistance($dossier, $levels)->blocksTaxResultOnGaps() && [] !== $bench->gaps();
    }

    private function assistance(Dossier $dossier, AssistanceLevels $levels): Assistance
    {
        return Assistance::at($levels->for($dossier));
    }
}
