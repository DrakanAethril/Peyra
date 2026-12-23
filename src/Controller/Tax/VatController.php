<?php

declare(strict_types=1);

namespace App\Controller\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Tax\VatRegime;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Tax\Vat\Ca3Input;
use App\Service\Tax\Vat\VatItem;
use App\Service\Tax\Vat\VatOperation;
use App\Service\Tax\Vat\VatPeriod;
use App\Service\Tax\Vat\VatReturns;
use App\Service\Tax\Vat\VatSettlements;
use App\Service\Tax\Vat\VatWorkbench;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Fiscalité › TVA (step 3.1a; design-ux.md §§ 3.2 and 4.6, maquette 3): the returns of the exercise by
 * period, the dossier's VAT settings, then a return's steps - « Préparation » (bases and taxes read
 * from the entries, by code and rate and by account, entries set apart, drafts left) and « Cadrage et
 * CA3 » (the 3310-CA3 line by line, each line leading to what it is made of, and the cadrage with the
 * books, step 3.1b) and « Liquidation » (the liquidation entry and the payment of the VAT due, through
 * the gateway, step 3.1b). Filing is step 3.2. Reading: TAX_READ; writing: TAX_ENTER.
 */
#[Route('/d/{dossier}/tax/vat', requirements: ['dossier' => '\d+'])]
final class VatController extends AbstractController
{
    #[Route('', name: 'app_tax_vat', methods: ['GET'])]
    public function index(Dossier $dossier, VatReturns $returns): Response
    {
        $this->denyUnless(DossierRightVoter::TAX_READ, $dossier);

        return $this->render('tax/vat/index.html.twig', [
            'dossier' => $dossier,
            'settings' => $returns->settingsOf($dossier),
            'periods' => $returns->periods($dossier),
            'des_months' => \count($returns->servicesDeclaration($dossier)),
        ]);
    }

    /** The preparatory state of the DES (step 9C.4): the services to business customers of the Union, by month. Read only. */
    #[Route('/des', name: 'app_tax_vat_des', methods: ['GET'])]
    public function servicesDeclaration(Dossier $dossier, VatReturns $returns, AssistanceLevels $levels): Response
    {
        $this->denyUnless(DossierRightVoter::TAX_READ, $dossier);
        $shows = Assistance::at($levels->for($dossier))->showsVatPreparation($this->isGranted('ROLE_TEACHER'));

        return $this->render('tax/vat/des.html.twig', [
            'dossier' => $dossier,
            'shows' => $shows,
            'months' => $shows ? $returns->servicesDeclaration($dossier) : [],
        ]);
    }

    #[Route('/settings', name: 'app_tax_vat_settings', methods: ['GET', 'POST'])]
    public function settings(Dossier $dossier, Request $request, VatReturns $returns, #[CurrentUser] User $me): Response
    {
        $this->denyUnless(DossierRightVoter::TAX_READ, $dossier);
        $settings = $returns->settingsOf($dossier);
        $errors = [];
        $posted = null;
        if ($request->isMethod('POST')) {
            $this->denyUnless(DossierRightVoter::TAX_ENTER, $dossier);
            if (!$this->isCsrfTokenValid('vat-settings-'.$dossier->getId(), $request->request->getString('_token'))) {
                throw $this->createNotFoundException();
            }
            $regime = VatRegime::tryFrom($request->request->getString('regime')) ?? VatRegime::NormalMonthly;
            $posted = ['regime' => $regime->value, 'debits' => $request->request->getBoolean('debits'), 'coefficient' => $request->request->getString('coefficient')];
            $errors = $returns->saveSettings($dossier, $regime, $posted['debits'], $posted['coefficient'], $me);
            if ([] === $errors) {
                $this->addFlash('status', 'Réglages de TVA enregistrés.');

                return $this->redirectToRoute('app_tax_vat_settings', ['dossier' => $dossier->getId()]);
            }
        }

        return $this->render('tax/vat/settings.html.twig', [
            'dossier' => $dossier,
            'settings' => $settings,
            'posted' => $posted,
            'errors' => $errors,
            'regimes' => VatRegime::cases(),
            'editable' => $this->isGranted(DossierRightVoter::TAX_ENTER, $dossier),
        ], new Response(status: [] === $errors ? 200 : 422));
    }

    #[Route('/{start}', name: 'app_tax_vat_preparation', requirements: ['start' => '\d{4}-\d{2}-01'], methods: ['GET'])]
    public function preparation(Dossier $dossier, string $start, VatReturns $returns, AssistanceLevels $levels): Response
    {
        $bench = $returns->workbench($dossier, $this->period($dossier, $start, $returns));
        $assistance = Assistance::at($levels->for($dossier));

        return $this->render('tax/vat/preparation.html.twig', [
            'foreign_service' => VatOperation::ForeignServiceSupply,
            'des_months' => \count($returns->servicesDeclaration($dossier)),
            'dossier' => $dossier,
            'bench' => $bench,
            'shows' => $assistance->showsVatPreparation($this->isGranted('ROLE_TEACHER')),
            'blocks' => $assistance->blocksVatReturnOnDrafts(),
            'by_code' => self::byCode($bench),
            'by_account' => self::byAccount($bench->reading->items),
        ]);
    }

    #[Route('/{start}/ca3', name: 'app_tax_vat_ca3', requirements: ['start' => '\d{4}-\d{2}-01'], methods: ['GET', 'POST'])]
    public function ca3(Dossier $dossier, string $start, Request $request, VatReturns $returns, AssistanceLevels $levels, #[CurrentUser] User $me): Response
    {
        $period = $this->period($dossier, $start, $returns);
        $assistance = Assistance::at($levels->for($dossier));
        $teacher = $this->isGranted('ROLE_TEACHER');
        $computed = $assistance->calculatesVatReturn(false);
        $bench = $returns->workbench($dossier, $period);
        $errors = [];
        $typed = $bench->declared();
        if ($request->isMethod('POST')) {
            $this->denyUnless(DossierRightVoter::TAX_ENTER, $dossier);
            if (!$this->isCsrfTokenValid('vat-return-'.$dossier->getId().'-'.$start, $request->request->getString('_token'))) {
                throw $this->createNotFoundException();
            }
            /** @var array<string, string> $fields */
            $fields = array_filter($request->request->all(), 'is_string');
            $input = Ca3Input::read($bench->form, $fields, $computed);
            $errors = $input['errors'];
            $refund = $input['values'][$bench->form->role('refund')]->tax ?? 0;
            if ($computed) {
                $bench = $returns->workbench($dossier, $period, $refund);
                $detail = $bench->computation->values;
            } else {
                $detail = $input['values'];
            }
            $typed = $bench->form->complete($detail);
            if ([] === $errors) {
                $faults = $returns->record($dossier, $bench, $detail, 'prepare' === $request->request->getString('action'), $assistance->blocksVatReturnOnDrafts(), $me, $assistance->blocksVatReturnOnGaps());
                if ([] === $faults) {
                    $this->addFlash('status', 'prepare' === $request->request->getString('action') ? 'Déclaration préparée.' : 'Déclaration enregistrée.');

                    return $this->redirectToRoute('app_tax_vat_ca3', ['dossier' => $dossier->getId(), 'start' => $start]);
                }
                $errors = $faults;
            }
        }
        $shown = $computed ? $bench->computation->values : $bench->form->complete($typed);

        return $this->render('tax/vat/ca3.html.twig', [
            'dossier' => $dossier,
            'bench' => $bench,
            'vat_computed' => $computed,
            'teacher_view' => $teacher && !$computed,
            'figures' => $assistance->calculatesVatReturn($teacher),
            'shown' => $shown,
            'checks' => $assistance->showsVatReconciliation($teacher) ? $bench->checks($shown) : null,
            'errors' => $errors,
            'editable' => $this->isGranted(DossierRightVoter::TAX_ENTER, $dossier),
        ], new Response(status: [] === $errors ? 200 : 422));
    }

    /** « Liquidation » (step 3.1b): the liquidation entry of a prepared return, then the payment of the VAT due. */
    #[Route('/{start}/liquidation', name: 'app_tax_vat_settlement', requirements: ['start' => '\d{4}-\d{2}-01'], methods: ['GET'])]
    public function settlement(Dossier $dossier, string $start, VatReturns $returns, VatSettlements $settlements, AssistanceLevels $levels): Response
    {
        $bench = $returns->workbench($dossier, $this->period($dossier, $start, $returns));
        $liquidation = $settlements->liquidation($dossier, $bench);
        $payment = $settlements->payment($dossier, $bench);
        $written = $settlements->written($dossier, $bench->period, false);
        $paid = $settlements->written($dossier, $bench->period, true);

        return $this->render('tax/vat/settlement.html.twig', [
            'dossier' => $dossier,
            'bench' => $bench,
            'behaviour' => $settlements->behaviour($dossier),
            'document' => VatSettlements::document($bench->period),
            'liquidation' => $liquidation,
            'figures' => Assistance::at($levels->for($dossier))->calculatesVatReturn($this->isGranted('ROLE_TEACHER')),
            'entry' => $written + ['proposal' => $liquidation?->entry, 'check' => null === $liquidation?->entry ? null : $settlements->check($dossier, $liquidation->entry)],
            'payment' => $paid + ['proposal' => [] === $written['standing'] ? null : $payment, 'check' => null === $payment || [] === $written['standing'] ? null : $settlements->check($dossier, $payment)],
        ]);
    }

    #[Route('/{start}/liquidation/{what}', name: 'app_tax_vat_settlement_post', requirements: ['start' => '\d{4}-\d{2}-01', 'what' => 'entry|payment'], methods: ['POST'])]
    public function postSettlement(Dossier $dossier, string $start, string $what, Request $request, VatReturns $returns, VatSettlements $settlements, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $bench = $returns->workbench($dossier, $this->period($dossier, $start, $returns));
        $this->denyUnless(DossierRightVoter::TAX_ENTER, $dossier);
        if (!$this->isCsrfTokenValid('vat-settlement-'.$dossier->getId().'-'.$start, $request->request->getString('_token')) || AccountingBehaviour::LetEnter === $settlements->behaviour($dossier)) {
            throw $this->createNotFoundException();
        }
        $payment = 'payment' === $what;
        $proposal = $payment ? $settlements->payment($dossier, $bench) : $settlements->liquidation($dossier, $bench)?->entry;
        $blocked = [] !== $settlements->written($dossier, $bench->period, $payment)['standing'] || ($payment && [] === $settlements->written($dossier, $bench->period, false)['standing']);
        if (null === $proposal || $blocked) {
            throw $this->createNotFoundException();
        }
        $check = $settlements->record($dossier, $proposal, $me);
        if ($check->posted) {
            $entityManager->flush();
            $this->addFlash('status', $payment ? 'Paiement de la TVA passé au brouillard.' : 'Écriture de liquidation passée au brouillard.');
        } else {
            $this->addFlash('error', 'L’écriture n’est pas passée : '.implode(' ', array_unique([...array_values($check->errors), ...array_map(static fn ($control): string => $control->message, array_filter($check->controls(), static fn ($control): bool => $control->blocking))])));
        }

        return $this->redirectToRoute('app_tax_vat_settlement', ['dossier' => $dossier->getId(), 'start' => $start], Response::HTTP_SEE_OTHER);
    }

    /** « Détail d'une ligne » (F5): the entries a line of the computed CA3 is made of. */
    #[Route('/{start}/lines/{line}', name: 'app_tax_vat_line', requirements: ['start' => '\d{4}-\d{2}-01', 'line' => '[0-9A-Z]{2,3}'], methods: ['GET'])]
    public function line(Dossier $dossier, string $start, string $line, VatReturns $returns, AssistanceLevels $levels): Response
    {
        $bench = $returns->workbench($dossier, $this->period($dossier, $start, $returns));
        $formLine = $bench->form->line($line);
        if (null === $formLine || !Assistance::at($levels->for($dossier))->calculatesVatReturn($this->isGranted('ROLE_TEACHER'))) {
            throw $this->createNotFoundException();
        }

        return $this->render('tax/vat/line.html.twig', [
            'dossier' => $dossier,
            'bench' => $bench,
            'line' => $formLine,
            'value' => $bench->computation->value($line),
            'items' => $bench->computation->sourcesOf($line),
        ]);
    }

    private function period(Dossier $dossier, string $start, VatReturns $returns): VatPeriod
    {
        $this->denyUnless(DossierRightVoter::TAX_READ, $dossier);
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $start);

        return (false === $day ? null : $returns->period($dossier, $day)) ?? throw $this->createNotFoundException();
    }

    private function denyUnless(string $attribute, Dossier $dossier): void
    {
        if (!$this->isGranted($attribute, $dossier)) {
            throw $this->createNotFoundException();
        }
    }

    /**
     * The items by code and rate, in the order of the form: operation label, rate, base, tax, entries.
     *
     * @return list<array{label: string, rate: ?string, base: int, tax: int, count: int, deductible: bool}>
     */
    private static function byCode(VatWorkbench $bench): array
    {
        $rows = [];
        foreach ($bench->reading->items as $item) {
            $key = $item->operation->value.'|'.$item->rate;
            $rows[$key] ??= ['label' => $bench->form->codeLabel($item->operation), 'rate' => $item->rate, 'base' => 0, 'tax' => 0, 'count' => 0, 'deductible' => $item->operation->isDeductible()];
            $rows[$key]['base'] += $item->base;
            $rows[$key]['tax'] += $item->tax;
            ++$rows[$key]['count'];
        }

        return array_values($rows);
    }

    /**
     * The VAT accounts the items name, with the tax each brings and the number of entries.
     *
     * @param list<VatItem> $items
     *
     * @return list<array{account: string, tax: int, count: int}>
     */
    private static function byAccount(array $items): array
    {
        $rows = [];
        foreach ($items as $item) {
            foreach ($item->taxAccounts as $account) {
                $rows['a'.$account] ??= ['account' => $account, 'tax' => 0, 'count' => 0];
                $rows['a'.$account]['tax'] += $item->tax;
                ++$rows['a'.$account]['count'];
            }
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['account'], $b['account']));

        return $rows;
    }
}
