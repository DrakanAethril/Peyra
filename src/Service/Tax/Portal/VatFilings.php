<?php

declare(strict_types=1);

namespace App\Service\Tax\Portal;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Tax\VatFiling;
use App\Entity\Tax\VatReturn;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Audit\AuditAction;
use App\Enum\Tax\FiscalDeadlineState;
use App\Enum\Tax\VatReturnState;
use App\Repository\Tax\VatFilingRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Tax\Vat\Ca3Form;
use App\Service\Tax\Vat\Ca3Value;
use App\Service\Tax\Vat\VatPeriod;
use App\Service\Tax\Vat\VatReturns;
use App\Service\Tax\Vat\VatSettlements;
use App\Service\Tax\Vat\VatWorkbench;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the simulated tax portal (step 3.2; design-ux.md § 4.6 steps 4 and 5): a prepared
 * return filed - checked by VatFilingControls, rejected with its motives and nothing kept, or accepted
 * with its acknowledgement, the return then « Déposée » for good -, the télépaiement of its VAT due,
 * which takes up the payment entry of the liquidation (VatSettlements::payment()) rather than write
 * another, and the fiscal calendar at the dossier's date. Runs inside the dossier's context; the
 * caller flushes. Nothing leaves Peyra.
 */
final readonly class VatFilings
{
    public function __construct(
        private VatFilingRepository $filings,
        private VatReturns $returns,
        private VatSettlements $settlements,
        private RegulatoryReader $regulatory,
        private AuditTrail $audit,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function filingOf(?VatReturn $return): ?VatFiling
    {
        return null === $return ? null : $this->filings->findOfReturn($return);
    }

    /** @return list<VatFiling> the dossier's filings, every exercise, the latest period first */
    public function history(Dossier $dossier): array
    {
        return $this->filings->findOfDossier($dossier);
    }

    public function dueOn(Dossier $dossier, VatPeriod $period): \DateTimeImmutable
    {
        return FiscalCalendar::dueOn($period, $this->regulatory->of($dossier)->at($period->end)->integer('fiscal.vat.ca3_due_day'));
    }

    /**
     * The fiscal calendar of the exercise of the dossier's date: every VAT return with its deadline
     * and its state at the dossier's date (none under the franchise).
     *
     * @return list<array{period: VatPeriod, return: ?VatReturn, filing: ?VatFiling, due_on: \DateTimeImmutable, state: FiscalDeadlineState}>
     */
    public function calendar(Dossier $dossier): array
    {
        $byReturn = [];
        foreach ($this->filings->findOfDossier($dossier) as $filing) {
            $byReturn[(int) $filing->getVatReturn()->getId()] = $filing;
        }
        $rows = [];
        foreach ($this->returns->periods($dossier) as $row) {
            $filing = null === $row['return'] ? null : ($byReturn[(int) $row['return']->getId()] ?? null);
            $dueOn = $this->dueOn($dossier, $row['period']);
            $rows[] = [
                'period' => $row['period'],
                'return' => $row['return'],
                'filing' => $filing,
                'due_on' => $dueOn,
                'state' => FiscalCalendar::state($row['period'], $dueOn, $filing?->getFiledOn(), $filing?->getAmountDue() ?? 0, $filing?->getPaidOn(), $dossier->getDossierDate()),
            ];
        }

        return $rows;
    }

    /**
     * The credit to carry (line 27) of the return filed on the portal for the period before; null when
     * that return was not filed here.
     */
    public function previousCarried(Dossier $dossier, VatPeriod $period, Ca3Form $form): ?int
    {
        $end = $period->start->modify('-1 day');
        foreach ($this->filings->findOfDossier($dossier) as $filing) {
            if ($filing->getVatReturn()->getPeriodEnd() == $end) {
                return $filing->getDeclared()[$form->role('credit_to_carry')]['tax'] ?? 0;
            }
        }

        return null;
    }

    /**
     * « Déposer la déclaration »: the prepared return checked by the portal on the dossier's date. `$figures`:
     * whether a motive may write the amount the tool expects.
     *
     * @return VatFiling|list<PortalFault> the acknowledgement, or the motives of the rejection (nothing written)
     */
    public function file(Dossier $dossier, VatWorkbench $bench, User|string $by, bool $figures = true): VatFiling|array
    {
        $return = $bench->return;
        if (null === $return || VatReturnState::Prepared !== $return->getState()) {
            throw new \LogicException('Only a prepared return is filed.');
        }
        $declared = $bench->declared();
        $on = $dossier->getDossierDate();
        $faults = VatFilingControls::check($bench->form, $declared, $bench->period, $on, $this->previousCarried($dossier, $bench->period, $bench->form), $figures);
        if ([] !== $faults) {
            return $faults;
        }
        $number = \sprintf('CA3-%s-%06d', $on->format('Y'), $this->filings->countOfDossier($dossier) + 1);
        $filing = new VatFiling($return, $number, $on, $this->dueOn($dossier, $bench->period), array_map(static fn (Ca3Value $value): array => $value->toArray(), $declared), $declared[$bench->form->role('net_vat_due')]->tax ?? 0);
        $return->file();
        $this->entityManager->persist($filing);
        $this->audit->inDossier($dossier, AuditAction::VatReturnFiled, $by, \sprintf('Déclaration de TVA %s déposée sur le portail fiscal (accusé %s%s)', mb_strtolower($bench->period->label()), $number, $filing->isLate() ? ', hors délai' : ''), ['period' => $bench->period->key(), 'receipt' => $number, 'net_vat_due' => $filing->getAmountDue()]);

        return $filing;
    }

    /**
     * « Payer » (télépaiement simulé): the order on the dossier's date, then the payment entry of the
     * liquidation step (VatSettlements::payment()) through the gateway, once and only when the
     * dossier's behaviour posts or proposes it and the liquidation entry stands. Answers the sentence
     * to show.
     */
    public function pay(Dossier $dossier, VatFiling $filing, VatWorkbench $bench, User|string $by): string
    {
        $on = $dossier->getDossierDate();
        $filing->pay($on);
        $this->audit->inDossier($dossier, AuditAction::VatReturnPaid, $by, \sprintf('TVA %s télépayée : %s € (accusé %s)', mb_strtolower($bench->period->label()), FrenchFormat::wholeEuros($filing->getAmountDue()), $filing->getNumber()), ['period' => $bench->period->key(), 'receipt' => $filing->getNumber(), 'amount' => $filing->getAmountDue()]);
        $sentence = \sprintf('Télépaiement de %s € ordonné le %s.', FrenchFormat::wholeEuros($filing->getAmountDue()), FrenchFormat::date($on));
        $document = VatSettlements::document($bench->period);
        if ([] !== $this->settlements->written($dossier, $bench->period, true)['standing']) {
            return $sentence.\sprintf(' Le paiement est déjà en comptabilité (pièce %s).', $document);
        }
        if (AccountingBehaviour::LetEnter === $this->settlements->behaviour($dossier)) {
            return $sentence.\sprintf(' Saisissez l’écriture de paiement, pièce %s, au journal de banque.', $document);
        }
        if ([] === $this->settlements->written($dossier, $bench->period, false)['standing']) {
            return $sentence.' L’écriture de paiement se propose à l’étape « Liquidation », une fois l’écriture de liquidation passée.';
        }
        $proposal = $this->settlements->payment($dossier, $bench);
        if (null === $proposal) {
            return $sentence.' Aucun journal de banque ne peut recevoir l’écriture de paiement.';
        }
        $check = $this->settlements->record($dossier, $proposal, $by);

        return $check->posted
            ? $sentence.\sprintf(' L’écriture de paiement est passée (pièce %s).', $document)
            : $sentence.' L’écriture de paiement n’est pas passée : '.implode(' ', array_unique(array_values($check->errors)));
    }
}
