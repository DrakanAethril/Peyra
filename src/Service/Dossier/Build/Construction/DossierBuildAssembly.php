<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\EntryLine;
use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Accounting\AccountingModule;
use App\Enum\Accounting\JournalType;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Tax\VatReturnState;
use App\Enum\ThirdParty\PaymentMethod;
use App\Repository\Accounting\EntryLineRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Banking\BankStatementRepository;
use App\Repository\Banking\PaymentRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Service\Accounting\Entry\GridLine;
use App\Service\Accounting\Gateway\AccountingGateway;
use App\Service\Accounting\Gateway\EntryProposal;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Accounting\Lettering\Lettering;
use App\Service\Accounting\Lettering\LetteringRefused;
use App\Service\Accounting\Subscription\SubscriptionRun;
use App\Service\Banking\BankingRefused;
use App\Service\Banking\Payment\Payments;
use App\Service\Banking\Reconciliation\Pointings;
use App\Service\Banking\Statement\BankStatements;
use App\Service\Banking\Statement\StatementCsv;
use App\Service\Banking\Statement\StatementGenerator;
use App\Service\Closing\Inventory\Assistant\LoansAssistant;
use App\Service\Closing\Inventory\LoanDates;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Format\Chunk\PayrollChunk;
use App\Service\Dossier\Build\Format\Chunk\ScenarioChunk;
use App\Service\Dossier\Build\Validation\BuildBase;
use App\Service\Finance\Investment\LoanMode;
use App\Service\Finance\Investment\LoanSchedule;
use App\Service\Payroll\Declaration\SocialSchedule;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Statement\PayrollEntries;
use App\Service\Payroll\Statement\PayrollPosting;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Corporate\CorporateTaxRules;
use App\Service\Tax\Corporate\CorporateTaxSchedule;
use App\Service\Tax\Portal\VatFilings;
use App\Service\Tax\Vat\VatPeriod;
use App\Service\Tax\Vat\VatReturns;
use App\Service\Tax\Vat\VatSettlement;
use App\Service\Tax\Vat\VatSettlements;
use Brick\Math\BigRational;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The assembly of a construction, month by month (conception § 17.5.3, step 10.8a): a month assembles once it has its
 * chunk `operations` and, when the dossier has employees, its chunk `paie` - whichever comes second assembles it, and
 * the months after it already complete. Peyra plays the month's calendar as DemoInstaller plays Vasseur's, through the
 * doors of the screens, directed by the scenario's `settings` (the bank and the day of each payment; the bank's first
 * journal and the legal day when a setting is absent) and its `end_state`:
 *
 * 1. the subscriptions generated to the month's end (SubscriptionRun);
 * 2. the loans' installments falling in the month (LoanSchedule, LoanDates), ECH-{code}-{rank} in the loan's bank; the
 *    cheques received remitted (Payments::deposit()) on their `cleared_on`, else after `clearing_days`;
 * 3. the month's net salaries on the salaries' day, the previous month's contributions and withholding on theirs
 *    (PayrollPosting::payments(), PayrollEntries::payment());
 * 4. the previous period's VAT, prepared at its end, paid on the VAT's day (VatSettlement::payment()), filed and paid
 *    on the simulated portal (VatFilings) - the opening's 445510 for the exercise's first month;
 * 5. the corporate tax (step 10.8b): N's instalments on their legal days (CorporateTaxReturns' slips, on the reference
 *    tax the opening typed), and N-1's balance - the opening's 444000 - on its own, in the bank of `settings.corporate_tax`;
 * 6. the brouillard validated to the month's end by date, journal by journal (Ledger::validate()), but what
 *    `end_state.brouillard_from` leaves;
 * 7. the month's VAT, when a period ends with it and `end_state.vat_left` does not name it: prepared, its liquidation
 *    passed and validated;
 * 8. each bank's statement of the month (step 10.8b), made from the books (BankStatements::import()): every entry on the
 *    bank on the day the bank passes it - a settlement's `cleared_on`, else its day plus `clearing_days`, any other
 *    entry on its own day; a movement passed after the month waits for the next statement, one passed after the
 *    dossier's date is left aside - and the `bank` lines `booked: false`; pointed under one letter before
 *    `end_state.unreconciled_from` and validated when it ends before it (Pointings);
 * 9. the settled invoices lettered (Lettering::letter()): per third party, the lines a payment allocates, a pièce shares
 *    (an imputation, an escompte, a bad debt name the invoice) or an opening invoice is named by (« {number} du … »),
 *    each group that balances; then whatever is left of the third party, when it balances.
 *
 * The dossier's date follows the days played (the doors date their gestures with it), and is put back. Nothing here
 * computes an amount: each comes from a door or from a fact of the chunks. Runs inside the template's context.
 *
 * A prolongation (step 10.10b) assembles the months after its copy's date only: the copy's loans and N-1's corporate
 * tax still owed are its base's (BuildBase); its first month first finishes what the copy left at its date - the
 * brouillard validated, the VAT returns of its periods prepared, unless the scenario leaves them (`vat_left`), then filed
 * and paid with those of the month before -; a statement the copy leaves to reconcile stays so (BuildOrderRules).
 */
final readonly class DossierBuildAssembly
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SubscriptionRun $subscriptions,
        private JournalRepository $journals,
        private EntryRepository $entries,
        private EntryLineRepository $lines,
        private PaymentRepository $payments,
        private ExerciseRepository $exercises,
        private AccountingGateway $gateway,
        private Ledger $ledger,
        private Lettering $lettering,
        private PayrollStatementsReader $statements,
        private PayrollPosting $posting,
        private SocialSchedule $socialSchedule,
        private VatReturns $vatReturns,
        private VatSettlements $vatSettlements,
        private VatFilings $vatFilings,
        private Payments $bankPayments,
        private LedgerReader $ledgerReader,
        private BankStatements $bankStatements,
        private BankStatementRepository $statementRepository,
        private Pointings $pointings,
        private CorporateTaxReturns $corporateTax,
        private RegulatoryReader $regulatory,
    ) {
    }

    /**
     * The months the chunks now complete, assembled in order after those already assembled.
     *
     * @param list<BuildDocument> $documents the installed chunks and the one just installed, in rank order
     * @param list<string>        $assembled the months already assembled (« 2026-01 »)
     * @param ?BuildBase          $base      the copy a prolongation starts from, whose months are done
     *
     * @return list<string> the months assembled now
     */
    public function assemble(Dossier $template, array $documents, array $assembled, User $by, \DateTimeImmutable $now, ?BuildBase $base = null): array
    {
        $opening = null;
        $scenario = null;
        $operationsTo = null;
        $payrollTo = null;
        $loans = [];
        foreach ($base->loans ?? [] as $loan) {
            $loans[] = [$loan, $loan->date('released_on')];
        }
        $clearedOn = [];
        $unbooked = [];
        foreach ($documents as $document) {
            $chunk = $document->chunk;
            if ($chunk instanceof OpeningChunk) {
                $opening = $chunk;
                foreach ($chunk->loans as $loan) {
                    $loans[] = [$loan, $loan->date('released_on')];
                }
            } elseif ($chunk instanceof ScenarioChunk) {
                $scenario = $chunk;
            } elseif ($chunk instanceof OperationsChunk) {
                $operationsTo = max($operationsTo, $chunk->to);
                foreach ($chunk->operations as $operation) {
                    if (BuildOperationKind::Loan === $operation->kind) {
                        $loans[] = [$operation->facts, $operation->date];
                    }
                    $cleared = $operation->facts->optionalDate('cleared_on');
                    if (BuildOperationKind::Settlement === $operation->kind && null !== $cleared) {
                        $clearedOn[$operation->facts->text('third_party').'|'.DossierBuildOperations::paymentReference(PaymentMethod::from($operation->facts->text('method')), $operation->facts->texts('invoices')[0])] = $cleared;
                    }
                    if (BuildOperationKind::Bank === $operation->kind && $operation->facts->has('booked') && !$operation->facts->bool('booked')) {
                        $unbooked[] = [$operation->date, $operation->facts->text('bank'), $operation->facts->text('label'), $operation->facts->money('amount')];
                    }
                }
            } elseif ($chunk instanceof PayrollChunk) {
                $payrollTo = max($payrollTo, $chunk->to);
            }
        }
        $date = $template->getDossierDate();
        $exercise = $this->exercises->findAt($template, $date);
        if ((null === $opening && null === $base) || null === $scenario || null === $operationsTo || null === $exercise) {
            return [];
        }
        $hasPayroll = null === $base ? null !== $opening->payroll : $base->hasPayroll();
        // What the opening leaves to pay: the VAT due (445510) and N-1's corporate tax (444000); a copy's tax owed.
        $openingVat = Money::zero();
        $taxOwed = $base->corporateTaxOwed ?? Money::zero();
        foreach (null === $opening ? [] : $opening->opening->records('lines') as $line) {
            $amount = ($line->optionalMoney('credit') ?? Money::zero())->minus($line->optionalMoney('debit') ?? Money::zero());
            if (VatSettlement::DUE === $line->text('account')) {
                $openingVat = $openingVat->plus($amount);
            } elseif (CorporateTaxReturns::STATE_ACCOUNT === $line->text('account')) {
                $taxOwed = $taxOwed->plus($amount);
            }
        }
        // The payroll a month waits for: up to the dossier's date when it ends a month, else to the month before.
        $payrollEnd = $date == $date->modify('last day of this month') ? $date : $date->modify('last day of previous month');

        $done = [];
        try {
            for ($month = $exercise->getStartsOn()->modify('first day of this month'); $month <= $date; $month = $month->modify('first day of next month')) {
                if (\in_array($month->format('Y-m'), $assembled, true) || (null !== $base && $month <= $base->date)) {
                    continue;
                }
                $monthEnd = $month->modify('last day of this month');
                $end = min($monthEnd, $date);
                $paid = !$hasPayroll || $monthEnd > $payrollEnd || (null !== $payrollTo && $payrollTo >= $monthEnd);
                if ($operationsTo < $end || !$paid) {
                    break;
                }
                $catchUp = null !== $base && $month->modify('-1 day') == $base->date;
                $this->month($template, $month, $end, $exercise->getStartsOn(), $openingVat, $taxOwed, $catchUp, $scenario, $loans, $clearedOn, $unbooked, $by, $now);
                $done[] = $month->format('Y-m');
            }
        } finally {
            if ($template->getDossierDate() != $date) {
                $template->moveDate($date, $now);
                $this->entityManager->flush();
            }
        }

        return $done;
    }

    /**
     * @param list<array{0: BuildRecord, 1: \DateTimeImmutable}>                   $loans     each loan and the day it was released
     * @param array<string, \DateTimeImmutable>                                    $clearedOn the day a settlement passes the bank (a cheque received: is remitted), by « {third party}|{reference} »
     * @param list<array{0: \DateTimeImmutable, 1: string, 2: string, 3: Money}> $unbooked  the bank lines left to the statement: day, bank, label, amount
     * @param bool                                                                 $catchUp   the first month of a prolongation, which first finishes what its copy left
     */
    private function month(Dossier $template, \DateTimeImmutable $month, \DateTimeImmutable $end, \DateTimeImmutable $start, Money $openingVat, Money $taxOwed, bool $catchUp, ScenarioChunk $scenario, array $loans, array $clearedOn, array $unbooked, User $by, \DateTimeImmutable $now): void
    {
        $what = 'L’assemblage de '.FrenchFormat::ofPeriod($month);
        $settings = $scenario->settings();
        $endState = $scenario->endState();
        $brouillardFrom = $endState?->optionalDate('brouillard_from');
        $vatLeft = $endState?->raw()['vat_left'] ?? [];
        $vatLeft = array_values(array_filter(\is_array($vatLeft) ? $vatLeft : [], 'is_string'));
        $this->moveTo($template, $end, $now);
        if ($catchUp) {
            // What the copy left at its date: its brouillard, then the VAT returns of its periods the scenario does not leave.
            $before = $month->modify('-1 day');
            $this->validate($template, $before, $brouillardFrom, $what, $by);
            $this->vat($template, $before, $by, $vatLeft);
            $this->validate($template, $before, $brouillardFrom, $what, $by);
        }

        $outcome = $this->subscriptions->generate($template, $end, $by, $now);
        if ([] !== $outcome->faults) {
            throw DossierBuildInstallFailed::door($what.' (abonnements)', $outcome->faults);
        }
        foreach ($loans as [$loan, $released]) {
            $this->installments($template, $loan, $released, $month, $end, $by);
        }
        $this->deposits($template, $end, $clearedOn, $settings->optionalInt('clearing_days') ?? 0, $what, $by);
        $this->payroll($template, $month, $end, $settings, $by);
        $this->previousVat($template, $month, $end, $start, $openingVat, $catchUp, $settings, $by, $now);
        $taxBank = $settings->optionalRecord('corporate_tax')?->text('bank');
        $this->previousTax($template, $month, $end, $start, $taxOwed, $taxBank, $by);
        $this->instalments($template, $month, $end, $taxBank, $by, $now);

        $this->validate($template, $end, $brouillardFrom, $what, $by);
        if ($end == $month->modify('last day of this month') && !\in_array($month->format('Y-m'), $vatLeft, true)) {
            $this->vat($template, $end, $by);
            $this->validate($template, $end, $brouillardFrom, $what, $by);
        }
        $this->statements($template, $month, $end, $start, $clearedOn, $settings->optionalInt('clearing_days') ?? 0, $unbooked, $endState?->optionalDate('unreconciled_from'), $what, $by);
        $this->letter($template, $what, $by);
    }

    /** N-1's corporate tax still owed at the opening (444000), paid on its legal day: N-1's balance, IS-{N-1}-SOLDE. */
    private function previousTax(Dossier $template, \DateTimeImmutable $month, \DateTimeImmutable $end, \DateTimeImmutable $start, Money $owed, ?string $bank, User $by): void
    {
        $closed = $start->modify('-1 day');
        if (!$owed->isPositive()) {
            return;
        }
        $day = CorporateTaxSchedule::balanceDueOn(CorporateTaxRules::of($this->regulatory->of($template)->at($closed)), $closed);
        $previous = $this->exercises->findAt($template, $closed);
        $code = $previous?->getCode() ?? $closed->format('Y');
        $document = null === $previous ? 'IS-'.$code.'-SOLDE' : CorporateTaxReturns::balanceDocument($previous);
        if ($day < $month || $day > $end || [] !== $this->entries->findByDocumentReference($template, $document)) {
            return;
        }
        $label = 'Solde de l’IS de l’exercice '.$code.' (2572)';
        $journal = $this->bankJournal($template, $bank, 'Le solde de l’IS '.$code);
        $this->write($template, AccountingModule::Tax, new EntryDraft($journal->getCode(), $day, $document, $label, [
            EntryLineDraft::debit(CorporateTaxReturns::STATE_ACCOUNT, $owed, $label),
            EntryLineDraft::credit(self::bankAccount($journal), $owed, $label),
        ]), 'Le solde de l’IS '.$code, $by);
    }

    /** N's instalments falling in the month, each on its legal day for the amount its slip gives (CorporateTaxReturns). */
    private function instalments(Dossier $template, \DateTimeImmutable $month, \DateTimeImmutable $end, ?string $bank, User $by, \DateTimeImmutable $now): void
    {
        // The exercise of the month (CorporateTaxReturns::exercise() is the one to close, N-1 until its balance is due).
        $exercise = $this->exercises->findAt($template, $end);
        $bench = null === $exercise ? null : $this->corporateTax->workbench($template, $exercise, true);
        if (null === $bench) {
            return;
        }
        foreach ($this->corporateTax->slips($template, $bench, true) as $slip) {
            if (null === $slip->rank || $slip->dueOn < $month || $slip->dueOn > $end || [] !== $slip->written['standing'] || null === $slip->amount || $slip->amount <= 0) {
                continue;
            }
            $what = 'L’acompte d’IS '.$slip->document;
            $this->moveTo($template, $slip->dueOn, $now);
            $journal = $this->bankJournal($template, $bank, $what);
            $cents = $slip->amount * 100;
            $check = $this->corporateTax->check($template, new PieceProposal($journal->getCode(), $slip->dueOn->format('Y-m-d'), $slip->document, $slip->label().' ('.$slip->form().')', [
                new GridLine(CorporateTaxReturns::STATE_ACCOUNT, '', '', $cents),
                new GridLine(self::bankAccount($journal), '', '', 0, $cents),
            ]));
            if (!$check->isWritable() || null === $check->grid) {
                throw DossierBuildInstallFailed::door($what, $check->errors);
            }
            $this->write($template, AccountingModule::Tax, $check->grid->draft, $what, $by);
            $this->moveTo($template, $end, $now);
        }
    }

    /**
     * Each bank's statement of the month, from its first day to `end`, made from the books: imported, pointed before
     * `unreconciled_from` under one letter, validated when it ends before it.
     *
     * @param array<string, \DateTimeImmutable>                                    $clearedOn
     * @param list<array{0: \DateTimeImmutable, 1: string, 2: string, 3: Money}> $unbooked
     */
    private function statements(Dossier $template, \DateTimeImmutable $month, \DateTimeImmutable $end, \DateTimeImmutable $start, array $clearedOn, int $clearingDays, array $unbooked, ?\DateTimeImmutable $unreconciledFrom, string $what, User $by): void
    {
        foreach ($this->journals->findByType($template, JournalType::Bank) as $journal) {
            $account = $journal->getCounterpartAccount();
            $last = $this->statementRepository->findLast($journal);
            if (null === $account || (null !== $last && $last->getEndsOn() >= $month)) {
                continue;
            }
            // The day a settlement passes the bank; any other entry passes on its own day.
            $passes = [];
            foreach ($this->payments->findBy(['journal' => $journal]) as $payment) {
                $entry = $payment->getEntry();
                if (null !== $entry) {
                    $passes[(int) $entry->getId()] = $clearedOn[$payment->getThirdParty()->getCode().'|'.$payment->getReference()] ?? $payment->getPaidOn()->modify('+'.$clearingDays.' days');
                }
            }
            $entries = [];
            $amounts = [];
            foreach ($this->ledgerReader->movements($account, $start, $end, EntryScope::WithDrafts) as $movement) {
                $entry = $movement->line->getEntry();
                if (self::isOpening($entry)) {
                    continue;
                }
                $id = (int) $entry->getId();
                $entries[$id] = $entry;
                $amounts[$id] = ($amounts[$id] ?? Money::zero())->plus($movement->line->getDebit())->minus($movement->line->getCredit());
            }
            /** @var list<array{0: array{date: \DateTimeImmutable, label: string, amount: Money}, 1: ?int}> $rows */
            $rows = [];
            foreach ($entries as $id => $entry) {
                $day = $passes[$id] ?? $entry->getEntryDate();
                if ($day >= $month && $day <= $end && !$amounts[$id]->isZero()) {
                    $rows[] = [['date' => $day, 'label' => StatementGenerator::bankWording($entry->getLabel()), 'amount' => $amounts[$id]], $id];
                }
            }
            foreach ($unbooked as [$day, $bank, $label, $amount]) {
                if ($bank === $account->getNumber() && $day >= $month && $day <= $end) {
                    $rows[] = [['date' => $day, 'label' => StatementGenerator::bankWording($label), 'amount' => $amount], null];
                }
            }
            if ([] === $rows) {
                continue;
            }
            usort($rows, static fn (array $one, array $other): int => $one[0]['date'] <=> $other[0]['date']);
            $where = $what.' (relevé '.$journal->getCode().')';
            try {
                $statement = $this->bankStatements->import($journal, null === $last ? 1 : $last->getNumber() + 1, $month, $end, $last?->getClosingBalance() ?? $this->bankStatements->booksBefore($journal, $month), StatementCsv::write(array_map(static fn (array $row): array => $row[0], $rows)), \sprintf('releve-%s-%s.csv', mb_strtolower($journal->getCode()), $month->format('Y-m')), $by);
                $lineIds = [];
                $entryIds = [];
                foreach ($statement->getLines() as $position => $line) {
                    [$row, $id] = $rows[$position];
                    if (null !== $id && (null === $unreconciledFrom || $row['date'] < $unreconciledFrom)) {
                        $lineIds[] = (int) $line->getId();
                        $entryIds[] = $id;
                    }
                }
                if ([] !== $lineIds) {
                    $this->pointings->point($statement, $lineIds, $entryIds, $by);
                }
                if (null === $unreconciledFrom || $end < $unreconciledFrom) {
                    $signal = $this->pointings->validate($statement, $by);
                    if (null !== $signal) {
                        throw DossierBuildInstallFailed::door($where, [$signal]);
                    }
                }
            } catch (BankingRefused $refused) {
                throw DossierBuildInstallFailed::door($where, [] === $refused->errors ? [$refused->getMessage()] : array_values($refused->errors));
            }
            $this->entityManager->flush();
        }
    }

    /** A loan's table, one row a month (its rate a year's): what its installments and a `{{emprunt:…}}` marker read. */
    public static function schedule(BuildRecord $loan): LoanSchedule
    {
        return new LoanSchedule(LoanMode::tryFrom($loan->optionalText('mode') ?? '') ?? LoanMode::Annuity, $loan->money('capital'), BigRational::of($loan->decimal('rate'))->dividedBy(12), $loan->int('months'));
    }

    /** The installments of a loan falling in the month: capital and interest (and insurance) against the loan's bank. */
    private function installments(Dossier $template, BuildRecord $loan, \DateTimeImmutable $released, \DateTimeImmutable $month, \DateTimeImmutable $end, User $by): void
    {
        $code = $loan->text('code');
        $what = 'L’échéance de l’emprunt '.$code;
        $months = $loan->int('months');
        $schedule = self::schedule($loan);
        $first = $loan->date('first_due_on');
        $insurance = $loan->optionalMoney('insurance');
        foreach ($schedule->rows as $row) {
            $due = LoanDates::after($first, $row->period - 1);
            if ($due > $end) {
                break;
            }
            if ($due < $month || $due <= $released) {
                continue;
            }
            $document = mb_substr('ECH-'.$code.'-'.$row->period, 0, 40);
            if ([] !== $this->entries->findByDocumentReference($template, $document)) {
                continue;
            }
            $label = mb_substr(\sprintf('Échéance %d/%d de l’emprunt %s', $row->period, $months, $loan->text('label')), 0, 200);
            $bank = $loan->text('bank');
            $lines = [
                EntryLineDraft::debit($loan->optionalText('account') ?? '164000', $row->amortization, $label),
                EntryLineDraft::debit(LoansAssistant::INTEREST, $row->interest, $label),
            ];
            $total = $row->payment;
            if (null !== $insurance && $insurance->isPositive()) {
                $lines[] = EntryLineDraft::debit('616000', $insurance, $label);
                $total = $total->plus($insurance);
            }
            $lines[] = EntryLineDraft::credit($bank, $total, $label);
            $lines = array_values(array_filter($lines, static fn (EntryLineDraft $line): bool => !$line->debit->isZero() || !$line->credit->isZero()));
            $this->write($template, AccountingModule::Banking, new EntryDraft($this->bankJournal($template, $bank, $what)->getCode(), $due, $document, $label, $lines), $what, $by);
        }
    }

    /**
     * The cheques received remitted to their bank, one slip a day and a journal (Payments::deposit()): on the day the
     * settlement says they cleared, else after the scenario's clearing days.
     *
     * @param array<string, \DateTimeImmutable> $clearedOn
     */
    private function deposits(Dossier $template, \DateTimeImmutable $end, array $clearedOn, int $clearingDays, string $what, User $by): void
    {
        foreach ($this->journals->findByType($template, JournalType::Bank) as $journal) {
            $slips = [];
            foreach ($this->payments->findChequesToDeposit($journal) as $cheque) {
                $day = $clearedOn[$cheque->getThirdParty()->getCode().'|'.$cheque->getReference()] ?? $cheque->getPaidOn()->modify('+'.$clearingDays.' days');
                if ($day <= $end) {
                    $slips[$day->format('Y-m-d')][] = (int) $cheque->getId();
                }
            }
            ksort($slips);
            foreach ($slips as $day => $ids) {
                try {
                    $this->bankPayments->deposit($journal, $ids, new \DateTimeImmutable($day), $by);
                } catch (BankingRefused $refused) {
                    throw DossierBuildInstallFailed::door($what.' (remise de chèques)', [$refused->getMessage()]);
                }
                $this->entityManager->flush();
            }
        }
    }

    /** The month's net salaries, then the previous month's contributions and withholding, each on its day. */
    private function payroll(Dossier $template, \DateTimeImmutable $month, \DateTimeImmutable $end, BuildRecord $settings, User $by): void
    {
        $salaries = $settings->optionalRecord('salaries');
        $day = null === $salaries ? PayslipBook::payDay($month) : self::day($month, $salaries->int('day'));
        $statements = $this->statements->of($template, $month);
        if ($day <= $end && !$statements->isEmpty()) {
            foreach ($this->posting->payments($statements) as $payment) {
                if ('salaries' === $payment['key']) {
                    $this->pay($template, $payment, $salaries?->text('bank'), $day, $by);
                }
            }
        }

        $previous = $month->modify('first day of previous month');
        $statements = $this->statements->of($template, $previous);
        if ($statements->isEmpty()) {
            return;
        }
        $contributions = $settings->optionalRecord('contributions');
        $day = null === $contributions ? $this->socialSchedule->dueOn($template, $previous) : self::day($month, $contributions->int('day'));
        if ($day > $end) {
            return;
        }
        foreach ($this->posting->payments($statements) as $payment) {
            if ('salaries' !== $payment['key']) {
                $this->pay($template, $payment, $contributions?->text('bank'), $day, $by);
            }
        }
    }

    /** @param array{key: string, label: string, account: string, amount: Money, document: string} $payment */
    private function pay(Dossier $template, array $payment, ?string $bank, \DateTimeImmutable $day, User $by): void
    {
        $what = 'Le paiement '.$payment['document'];
        if ([] !== $this->posting->standing($template, $payment['document'])) {
            return;
        }
        $journal = $this->bankJournal($template, $bank, $what);
        $proposal = PayrollEntries::payment($payment['account'], $payment['amount'], $journal->getCode(), self::bankAccount($journal), $day, $payment['document'], $payment['label']);
        $check = $this->posting->check($template, $proposal);
        if (!$check->isWritable() || null === $check->grid) {
            throw DossierBuildInstallFailed::door($what, $check->errors);
        }
        $this->write($template, AccountingModule::Payroll, $check->grid->draft, $what, $by);
    }

    /**
     * The VAT of the period ending the month before, paid on the VAT's day of this month, then filed and paid on the
     * portal; for the exercise's first month, the opening's VAT due (445510), which the previous exercise declared. The
     * first month of a prolongation (`catchUp`) also files and pays the periods its copy left before, on that day or on
     * the month's first when theirs has passed.
     */
    private function previousVat(Dossier $template, \DateTimeImmutable $month, \DateTimeImmutable $end, \DateTimeImmutable $start, Money $due, bool $catchUp, BuildRecord $settings, User $by, \DateTimeImmutable $now): void
    {
        $vat = $settings->optionalRecord('vat');
        $bank = $vat?->text('bank');
        $before = $month->modify('-1 day');
        if ($month == $start->modify('first day of this month')) {
            $period = new VatPeriod($before->modify('first day of this month'), $before);
            $day = null === $vat ? $this->vatFilings->dueOn($template, $period) : self::day($month, $vat->int('day'));
            $document = VatSettlements::document($period);
            if (!$due->isPositive() || $day > $end || [] !== $this->entries->findByDocumentReference($template, $document)) {
                return;
            }
            $what = 'Le paiement de la TVA '.mb_strtolower($period->label());
            $journal = $this->bankJournal($template, $bank, $what);
            $label = 'Paiement de la TVA '.mb_strtolower($period->label());
            $this->write($template, AccountingModule::Tax, new EntryDraft($journal->getCode(), $day, $document, $label, [
                EntryLineDraft::debit(VatSettlement::DUE, $due, $label),
                EntryLineDraft::credit(self::bankAccount($journal), $due, $label),
            ]), $what, $by);

            return;
        }

        foreach ($this->vatReturns->periods($template) as $row) {
            $period = $row['period'];
            if (($catchUp ? $period->end > $before : $period->end != $before) || VatReturnState::Prepared !== $row['state']) {
                continue;
            }
            $day = null === $vat ? $this->vatFilings->dueOn($template, $period) : self::day($month, $vat->int('day'));
            $day = max($day, $month);
            if ($day > $end) {
                continue;
            }
            $what = 'La TVA '.mb_strtolower($period->label());
            $this->moveTo($template, $day, $now);
            $bench = $this->vatReturns->workbench($template, $period);
            if ([] === $this->vatSettlements->written($template, $period, true)['standing']) {
                $journal = $this->bankJournal($template, $bank, $what);
                $proposal = VatSettlement::payment($bench->form, $bench->declared(), $journal->getCode(), self::bankAccount($journal), $day, VatSettlements::document($period), 'Paiement de la TVA '.mb_strtolower($period->label()));
                if (null !== $proposal) {
                    $check = $this->vatSettlements->record($template, $proposal, $by);
                    if (!$check->posted) {
                        throw DossierBuildInstallFailed::door($what.' (paiement)', $check->errors);
                    }
                    $this->entityManager->flush();
                }
            }
            $filing = $this->vatFilings->file($template, $bench, $by);
            if (\is_array($filing)) {
                throw DossierBuildInstallFailed::door($what.' (dépôt)', array_map(static fn (PortalFault $fault): string => $fault->motive, $filing));
            }
            if ($filing->getAmountDue() > 0) {
                $this->vatFilings->pay($template, $filing, $bench, $by);
            }
            $this->entityManager->flush();
            $this->moveTo($template, $end, $now);
        }
    }

    /**
     * The return of the period ending with the month prepared as the books give it, its liquidation into the brouillard;
     * with `$left` (a prolongation's first month), every period ending by then but those the scenario leaves.
     *
     * @param ?list<string> $left the months of `vat_left`
     */
    private function vat(Dossier $template, \DateTimeImmutable $end, User $by, ?array $left = null): void
    {
        foreach ($this->vatReturns->periods($template) as $row) {
            $period = $row['period'];
            $out = null === $left ? $period->end != $end : ($period->end > $end || \in_array($period->start->format('Y-m'), $left, true));
            if ($out || VatReturnState::ToPrepare !== $row['state']) {
                continue;
            }
            $what = 'La TVA '.mb_strtolower($period->label());
            $bench = $this->vatReturns->workbench($template, $period);
            $faults = $this->vatReturns->record($template, $bench, $bench->computation->values, true, false, $by);
            if ([] !== $faults) {
                throw DossierBuildInstallFailed::door($what, $faults);
            }
            $bench = $this->vatReturns->workbench($template, $period);
            $liquidation = $this->vatSettlements->liquidation($template, $bench);
            // A return that moves no tax account (a credit carried as it came) has nothing to liquidate: no entry, no gap.
            if (null !== $liquidation?->fault && !(null === $liquidation->entry && 0 === $liquidation->rounding)) {
                throw DossierBuildInstallFailed::door($what.' (liquidation)', [$liquidation->fault]);
            }
            if (null !== $liquidation?->entry) {
                $check = $this->vatSettlements->record($template, $liquidation->entry, $by);
                if (!$check->posted) {
                    throw DossierBuildInstallFailed::door($what.' (liquidation)', $check->errors);
                }
            }
            $this->entityManager->flush();
        }
    }

    /** The brouillard to that day validated, each journal numbered in the order of its days, but what the end state leaves. */
    private function validate(Dossier $template, \DateTimeImmutable $end, ?\DateTimeImmutable $brouillardFrom, string $what, User $by): void
    {
        $drafts = array_values(array_filter(
            $this->entries->findDrafts(),
            static fn (Entry $entry): bool => $entry->getEntryDate() <= $end && (null === $brouillardFrom || $entry->getEntryDate() < $brouillardFrom),
        ));
        try {
            $this->ledger->validate($drafts, $by);
        } catch (EntryRefused $refused) {
            throw DossierBuildInstallFailed::door($what.' (validation du brouillard)', $refused->errors);
        }
        $this->entityManager->flush();
    }

    /** The settled invoices lettered, third party by third party, on the validated lines left unlettered. */
    private function letter(Dossier $template, string $what, User $by): void
    {
        $byKey = [];
        foreach ($this->lines->findValidatedOnLettrableAccounts() as $line) {
            $party = $line->getThirdParty();
            if (null !== $line->getLetter() || null === $party || !$line->getAccount()->isCollective()) {
                continue;
            }
            $byKey[$line->getAccount()->getId().'|'.$party->getId()][] = $line;
        }
        $entryIds = [];
        foreach ($byKey as $lines) {
            foreach ($lines as $line) {
                $entryIds[(int) $line->getEntry()->getId()] = true;
            }
        }
        /** @var array<int, list<array{0: int, 1: Money}>> $allocations by payment entry: the invoice entries and the amount */
        $allocations = [];
        foreach ($this->payments->allocationsOf(array_keys($entryIds)) as $allocation) {
            $paid = $allocation->getPayment()->getEntry();
            if (null !== $paid) {
                $allocations[(int) $paid->getId()][] = [(int) $allocation->getInvoice()->getId(), $allocation->getAmount()];
            }
        }
        try {
            foreach ($byKey as $lines) {
                $this->letterKey($template, $lines, $allocations, $by);
            }
        } catch (LetteringRefused $refused) {
            throw DossierBuildInstallFailed::door($what.' (lettrage)', [$refused->getMessage()]);
        }
    }

    /**
     * @param list<EntryLine>                          $lines       the unlettered validated lines of one third party on one account
     * @param array<int, list<array{0: int, 1: Money}>> $allocations
     */
    private function letterKey(Dossier $template, array $lines, array $allocations, User $by): void
    {
        $parent = [];
        $find = static function (int $id) use (&$parent): int {
            while ($parent[$id] !== $id) {
                $id = $parent[$id] = $parent[$parent[$id]];
            }

            return $id;
        };
        $union = static function (int $a, int $b) use (&$parent, $find): void {
            $parent[$find($a)] = $find($b);
        };
        $byEntry = [];
        $byDocument = [];
        foreach ($lines as $line) {
            $id = (int) $line->getId();
            $parent[$id] = $id;
            $entry = $line->getEntry();
            $byEntry[(int) $entry->getId()][] = $line;
            $document = self::documentOf($line);
            if ('' !== $document) {
                $byDocument[$document][] = $id;
            }
        }
        foreach ($byEntry as $entryLines) {
            if (!self::isOpening($entryLines[0]->getEntry())) {
                foreach ($entryLines as $line) {
                    $union((int) $line->getId(), (int) $entryLines[0]->getId());
                }
            }
        }
        foreach ($byDocument as $ids) {
            foreach ($ids as $id) {
                $union($id, $ids[0]);
            }
        }
        foreach ($byEntry as $entryId => $entryLines) {
            $payment = (int) $entryLines[0]->getId();
            foreach ($allocations[$entryId] ?? [] as [$invoiceId, $amount]) {
                $invoiceLines = $byEntry[$invoiceId] ?? [];
                if ([] === $invoiceLines) {
                    continue;
                }
                $linked = self::isOpening($invoiceLines[0]->getEntry())
                    ? self::openingLines($invoiceLines, $amount, $entryLines[0]->getEntry()->getDocument())
                    : [$invoiceLines[0]];
                foreach ($linked as $line) {
                    $union((int) $line->getId(), $payment);
                }
            }
        }

        $groups = [];
        foreach ($lines as $line) {
            $groups[$find((int) $line->getId())][] = $line;
        }
        $left = [];
        foreach ($groups as $group) {
            if (\count($group) > 1 && self::balances($group)) {
                $this->lettering->letter($template, array_map(static fn (EntryLine $line): int => (int) $line->getId(), $group), $by);
            } else {
                $left = [...$left, ...$group];
            }
        }
        if (\count($left) > 1 && self::balances($left)) {
            $this->lettering->letter($template, array_map(static fn (EntryLine $line): int => (int) $line->getId(), $left), $by);
        }
    }

    /**
     * The lines of the à-nouveaux a payment settles: those whose amounts make what it allocates to the entry, when one
     * combination alone does; else the invoice its pièce names (« VIR-{number} »).
     *
     * @param list<EntryLine> $lines
     *
     * @return list<EntryLine>
     */
    private static function openingLines(array $lines, Money $amount, string $paymentDocument): array
    {
        $found = [];
        $count = \count($lines);
        if ($count <= 12) {
            for ($mask = 1; $mask < 1 << $count && \count($found) < 2; ++$mask) {
                $sum = Money::zero();
                $subset = [];
                for ($i = 0; $i < $count; ++$i) {
                    if (0 !== ($mask & 1 << $i)) {
                        $sum = $sum->plus($lines[$i]->getDebit()->minus($lines[$i]->getCredit())->abs());
                        $subset[] = $lines[$i];
                    }
                }
                if ($sum->equals($amount)) {
                    $found[] = $subset;
                }
            }
        }
        if (1 === \count($found)) {
            return $found[0];
        }

        return array_values(array_filter($lines, static fn (EntryLine $line): bool => '' !== self::documentOf($line) && str_ends_with($paymentDocument, '-'.self::documentOf($line))));
    }

    /** The invoice a line speaks for: a line of the à-nouveaux by its label (« {number} du {date} »), any other by its pièce, an escompte or a bad debt by the invoice it names. */
    private static function documentOf(EntryLine $line): string
    {
        if (self::isOpening($line->getEntry())) {
            $at = mb_strpos($line->getLabel(), ' du ');

            return false === $at ? '' : mb_substr($line->getLabel(), 0, $at);
        }

        return (string) preg_replace('/^(ESC|IRR)-/', '', $line->getEntry()->getDocument());
    }

    private static function isOpening(Entry $entry): bool
    {
        return JournalType::Opening === $entry->getJournal()->getType();
    }

    /** @param list<EntryLine> $lines */
    private static function balances(array $lines): bool
    {
        $debit = Money::sum(array_map(static fn (EntryLine $line): Money => $line->getDebit(), $lines));
        $credit = Money::sum(array_map(static fn (EntryLine $line): Money => $line->getCredit(), $lines));

        return $debit->isPositive() && $debit->equals($credit);
    }

    private function write(Dossier $template, AccountingModule $module, EntryDraft $draft, string $what, User $by): void
    {
        try {
            $this->gateway->record($template, new EntryProposal($module, $draft, $draft->document), $by);
        } catch (EntryRefused $refused) {
            throw DossierBuildInstallFailed::door($what, $refused->errors);
        }
        $this->entityManager->flush();
    }

    /** The bank journal of that account; the dossier's first bank journal when the scenario names none. */
    private function bankJournal(Dossier $template, ?string $account, string $what): Journal
    {
        foreach ($this->journals->findByType($template, JournalType::Bank) as $journal) {
            if (null === $account || $journal->getCounterpartAccount()?->getNumber() === $account) {
                return $journal;
            }
        }

        throw DossierBuildInstallFailed::door($what, [null === $account ? 'le modèle n’a pas de journal de banque.' : \sprintf('aucun journal de banque ne tient le compte %s.', $account)]);
    }

    private static function bankAccount(Journal $journal): string
    {
        return $journal->getCounterpartAccount()?->getNumber() ?? throw new \LogicException('A bank journal has its account.');
    }

    /** That day of the month, the month's last when it is shorter. */
    private static function day(\DateTimeImmutable $month, int $day): \DateTimeImmutable
    {
        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), min($day, (int) $month->format('t')));
    }

    private function moveTo(Dossier $template, \DateTimeImmutable $day, \DateTimeImmutable $now): void
    {
        if ($template->getDossierDate() != $day) {
            $template->moveDate($day, $now);
            $this->entityManager->flush();
        }
    }
}
