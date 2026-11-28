<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AccountingModule;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Accounting\JournalType;
use App\Enum\Tax\VatReturnState;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\JournalRepository;
use App\Service\Accounting\Gateway\AccountingGateway;
use App\Service\Accounting\Gateway\EntryProposal;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Document\Processing\PieceCheck;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Document\Processing\ProposedEntryCheck;

/**
 * How a prepared VAT return reaches the books (step 3.1b; design-ux.md § 4.6, step 6): its liquidation
 * entry (VatSettlement) on the period's last day in the general journal, then the payment of the VAT
 * due on the dossier's date in the first bank journal, both under the pièce TVA-AAAA-MM (the demo's
 * convention) and both through AccountingGateway - the dossier's behaviour for the « TVA et impôts »
 * module decides. Neither is proposed while an entry of that pièce stands in its journal kind. Runs
 * inside the dossier's context; the caller flushes.
 */
final readonly class VatSettlements
{
    public function __construct(
        private AccountingGateway $gateway,
        private JournalRepository $journals,
        private EntryRepository $entries,
        private ProposedEntryCheck $entryCheck,
    ) {
    }

    public function behaviour(Dossier $dossier): AccountingBehaviour
    {
        return $this->gateway->behaviourFor($dossier, AccountingModule::Tax);
    }

    public static function document(VatPeriod $period): string
    {
        return 'TVA-'.$period->end->format('Y-m');
    }

    public function liquidation(Dossier $dossier, VatWorkbench $bench): ?VatSettlementProposal
    {
        $journal = $this->journals->findByType($dossier, JournalType::General)[0] ?? null;
        if (null === $journal || VatReturnState::Prepared !== $bench->state()) {
            return null;
        }

        return VatSettlement::propose($bench->form, $bench->declared(), $bench->reading, $journal->getCode(), $bench->period->end, self::document($bench->period), 'Liquidation de la TVA '.mb_strtolower($bench->period->label()));
    }

    public function payment(Dossier $dossier, VatWorkbench $bench): ?PieceProposal
    {
        $journal = $this->bankJournal($dossier);
        $bank = $journal?->getCounterpartAccount();
        if (null === $journal || null === $bank || VatReturnState::Prepared !== $bench->state()) {
            return null;
        }
        $day = max($dossier->getDossierDate(), $bench->period->end);

        return VatSettlement::payment($bench->form, $bench->declared(), $journal->getCode(), $bank->getNumber(), $day, self::document($bench->period), 'Paiement de la TVA '.mb_strtolower($bench->period->label()));
    }

    /**
     * The entries of the return's pièce, liquidation (outside the bank journals) or payment (in them),
     * and those still standing - neither a reversal nor reversed.
     *
     * @return array{entries: list<Entry>, standing: list<Entry>}
     */
    public function written(Dossier $dossier, VatPeriod $period, bool $payment): array
    {
        $entries = array_values(array_filter(
            $this->entries->findByDocumentReference($dossier, self::document($period)),
            static fn (Entry $entry): bool => (JournalType::Bank === $entry->getJournal()->getType()) === $payment,
        ));

        return [
            'entries' => $entries,
            'standing' => array_values(array_filter($entries, fn (Entry $entry): bool => EntryOrigin::Reversal !== $entry->getOrigin() && null === $this->entries->findReversalOf($entry))),
        ];
    }

    public function check(Dossier $dossier, PieceProposal $proposal): PieceCheck
    {
        return $this->entryCheck->check($dossier, $proposal);
    }

    /** « Passer l'écriture au brouillard »: the proposal through the gateway, unless its check refuses it. */
    public function record(Dossier $dossier, PieceProposal $proposal, User|string $actor): PieceCheck
    {
        $check = $this->check($dossier, $proposal);
        if (!$check->isWritable() || null === $check->grid) {
            return $check;
        }
        try {
            $this->gateway->record($dossier, new EntryProposal(AccountingModule::Tax, $check->grid->draft, $proposal->document), $actor);
        } catch (EntryRefused $refused) {
            $check->errors = [...$check->errors, ...$refused->errors];

            return $check;
        }
        $check->posted = true;

        return $check;
    }

    private function bankJournal(Dossier $dossier): ?Journal
    {
        return $this->journals->findByType($dossier, JournalType::Bank)[0] ?? null;
    }
}
