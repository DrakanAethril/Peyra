<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Identity\User;
use App\Entity\Tax\CorporateTaxReturn;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AccountingModule;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Accounting\JournalType;
use App\Enum\Audit\AuditAction;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Tax\CorporateTaxReturnRepository;
use App\Service\Accounting\Entry\GridLine;
use App\Service\Accounting\Gateway\AccountingGateway;
use App\Service\Accounting\Gateway\EntryProposal;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Audit\AuditTrail;
use App\Service\Closing\Inventory\InventoryExercise;
use App\Service\Document\Processing\PieceCheck;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Document\Processing\ProposedEntryCheck;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Tax\Portal\FiscalCalendar;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The one door of the corporate tax (step 3.7a; design-ux.md § 3.2, « Résultat fiscal et IS »): it keeps
 * what the person states (CorporateTaxReturn, a line of the dossier's trail at each save), works the
 * 2058-A, B and C, the tax and its payments out again at each reading (CorporateTaxWorkbench, the pure
 * calculators over the millésime of the exercise's last day and the books), and hands the entries to
 * AccountingGateway - never writes them -, module « TVA et impôts »:
 *
 * - the tax of the exercise, `IS-<exercice>` in the general journal on its last day (695000 / 444000),
 *   proposed once the dossier's date reaches that day;
 * - each instalment, `IS-<exercice>-AC<n>`, and the balance, `IS-<exercice>-SOLDE`, in the first bank
 *   journal on the dossier's date (444000 / the bank), from the first day of the instalment's month or
 *   the day after the closing - the simulated portal's « Télédéclarer et payer ».
 *
 * What was passed or paid is read from the books by the pièce, whoever wrote it. The exercise is the
 * inventory's (InventoryExercise: the oldest open one ended at the dossier's date, else the date's);
 * the previous exercise's return, when the dossier holds one, gives the deficits carried and the tax of
 * reference. Runs inside the dossier's context; the caller flushes.
 */
final class CorporateTaxReturns implements ResetInterface
{
    public const string TAX_ACCOUNT = '695000';
    public const string STATE_ACCOUNT = '444000';

    /** @var array<string, CorporateTaxWorkbench|null> per dossier, exercise and filling, for one request */
    private array $benches = [];

    public function __construct(
        private readonly ExerciseRepository $exercises,
        private readonly CorporateTaxReturnRepository $returns,
        private readonly CorporateTaxBooks $books,
        private readonly RegulatoryReader $regulatory,
        private readonly JournalRepository $journals,
        private readonly EntryRepository $entries,
        private readonly AccountingGateway $gateway,
        private readonly ProposedEntryCheck $entryCheck,
        private readonly AuditTrail $auditTrail,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function reset(): void
    {
        $this->benches = [];
    }

    public function exercise(Dossier $dossier): ?Exercise
    {
        return InventoryExercise::of($this->exercises->findByDossier($dossier), $dossier->getDossierDate());
    }

    public function previous(Dossier $dossier, Exercise $exercise): ?Exercise
    {
        return $this->exercises->findAt($dossier, $exercise->getStartsOn()->modify('-1 day'));
    }

    public function behaviour(Dossier $dossier): AccountingBehaviour
    {
        return $this->gateway->behaviourFor($dossier, AccountingModule::Tax);
    }

    /**
     * The exercise's corporate tax at the dossier's date; null when the dossier's chart has no financial
     * statements (the PCG before 2025). `$prefill`: the lines Peyra reads are filled from the books (G).
     */
    public function workbench(Dossier $dossier, Exercise $exercise, bool $prefill): ?CorporateTaxWorkbench
    {
        $key = $dossier->getId().'-'.$exercise->getId().'-'.($prefill ? 1 : 0).'-'.$dossier->getDossierDate()->format('Ymd');
        if (!\array_key_exists($key, $this->benches)) {
            $this->benches[$key] = $this->build($dossier, $exercise, $prefill);
        }

        return $this->benches[$key];
    }

    /**
     * « Enregistrer » (F10): what the form sent, read whole - each typed line's amount (whole euros, empty
     * for none) and justification, and the fields of the view that sent them -; nothing is kept while one
     * is wrong. A line read in the books at this level, the deficits and the taxes of reference a previous
     * return gives are not taken from the form.
     *
     * @param array<string, string> $amounts code => text typed
     * @param array<string, string> $notes   code => justification
     * @param array<string, string> $fields  carried_forward, reference_tax, reference_tax_before, sme_capital (« 1 » / « 0 »), when sent
     *
     * @return array<string, string> the faults by field; empty when saved
     */
    public function save(Dossier $dossier, CorporateTaxWorkbench $bench, array $amounts, array $notes, array $fields, User|string $actor): array
    {
        $errors = [];
        $lines = [];
        foreach ([...$bench->forms->resultLines(), ...$bench->forms->allocationLines()] as $line) {
            if (!\array_key_exists($line->code, $amounts) || !$bench->isTyped($line)) {
                continue;
            }
            $amount = self::euros($amounts[$line->code]);
            $note = trim($notes[$line->code] ?? '');
            if (false === $amount) {
                $errors['amount_'.$line->code] = 'Un montant en euros entiers, positif ou nul.';
            } elseif (mb_strlen($note) > 255) {
                $errors['note_'.$line->code] = 'La justification tient en 255 caractères.';
            } else {
                $lines[$line->code] = ['amount' => $amount ?? 0, 'note' => $note];
            }
        }
        $read = [];
        foreach (['carried_forward', 'reference_tax', 'reference_tax_before'] as $field) {
            if (\array_key_exists($field, $fields)) {
                $value = self::euros($fields[$field]);
                if (false === $value) {
                    $errors[$field] = 'Un montant en euros entiers, positif ou nul.';
                } else {
                    $read[$field] = $value;
                }
            }
        }
        if ([] !== $errors) {
            return $errors;
        }

        $return = $bench->return ?? $this->returns->findOne($dossier, $bench->exercise);
        if (null === $return) {
            $return = new CorporateTaxReturn($dossier, $bench->exercise);
            $this->entityManager->persist($return);
        }
        $return->recordLines($lines);
        if (\array_key_exists('carried_forward', $read) && !$bench->carriedFromPrevious) {
            $return->setCarriedForward($read['carried_forward']);
        }
        if (!$bench->referenceFromPrevious && (\array_key_exists('reference_tax', $read) || \array_key_exists('reference_tax_before', $read))) {
            $return->setReferences($read['reference_tax'] ?? $return->getReferenceTax(), $read['reference_tax_before'] ?? $return->getReferenceTaxBefore());
        }
        if (\array_key_exists('sme_capital', $fields)) {
            $return->setSmeCapital('1' === $fields['sme_capital']);
        }
        $this->benches = [];
        $this->auditTrail->inDossier($dossier, AuditAction::CorporateTaxChanged, $actor, \sprintf('Impôt sur les sociétés de l’exercice %s enregistré.', $bench->exercise->getCode()), ['dossier' => $dossier->getId(), 'exercise' => $bench->exercise->getCode(), 'lines' => array_keys($lines)]);

        return [];
    }

    public static function taxDocument(Exercise $exercise): string
    {
        return 'IS-'.$exercise->getCode();
    }

    public static function instalmentDocument(Exercise $exercise, int $rank): string
    {
        return 'IS-'.$exercise->getCode().'-AC'.$rank;
    }

    public static function balanceDocument(Exercise $exercise): string
    {
        return 'IS-'.$exercise->getCode().'-SOLDE';
    }

    /**
     * The entries of a pièce, and those still standing - neither a reversal nor reversed.
     *
     * @return array{entries: list<Entry>, standing: list<Entry>}
     */
    public function written(Dossier $dossier, string $document): array
    {
        $entries = $this->entries->findByDocumentReference($dossier, $document);

        return [
            'entries' => $entries,
            'standing' => array_values(array_filter($entries, fn (Entry $entry): bool => EntryOrigin::Reversal !== $entry->getOrigin() && null === $this->entries->findReversalOf($entry))),
        ];
    }

    /**
     * The payments of the exercise the portal receives: its instalments, its balance, and the previous
     * exercise's balance when the dossier holds its return. `$calculates`: amounts shown (not at « Aucun
     * filet »).
     *
     * @return list<CorporateTaxSlip>
     */
    public function slips(Dossier $dossier, CorporateTaxWorkbench $bench, bool $calculates): array
    {
        $today = $dossier->getDossierDate();
        $slips = [];
        foreach ($bench->instalments as $instalment) {
            $written = $this->written($dossier, self::instalmentDocument($bench->exercise, $instalment->rank));
            $opensOn = $instalment->dueOn->modify('first day of this month');
            $slips[] = new CorporateTaxSlip($bench->exercise, $instalment->rank, $opensOn, $instalment->dueOn, $calculates ? $instalment->amount : null, self::instalmentDocument($bench->exercise, $instalment->rank), $written, self::paid($written['standing']), self::paidOn($written['standing']), FiscalCalendar::paymentState($opensOn, $instalment->dueOn, [] !== $written['standing'], $today), $instalment->basis);
        }
        $slips[] = $this->balanceSlip($dossier, $bench, $calculates);
        $previous = $this->previous($dossier, $bench->exercise);
        if (null !== $previous && null !== $this->returns->findOne($dossier, $previous)) {
            $earlier = $this->workbench($dossier, $previous, $bench->prefilled);
            if (null !== $earlier) {
                array_unshift($slips, $this->balanceSlip($dossier, $earlier, $calculates));
            }
        }

        return $slips;
    }

    /**
     * The payments of the exercise at the dossier's date, for the fiscal calendar and the portal: none
     * without an exercise or statements for the chart.
     *
     * @return list<CorporateTaxSlip>
     */
    public function slipsAt(Dossier $dossier, bool $prefill, bool $calculates): array
    {
        $exercise = $this->exercise($dossier);
        $bench = null === $exercise ? null : $this->workbench($dossier, $exercise, $prefill);

        return null === $bench ? [] : $this->slips($dossier, $bench, $calculates);
    }

    public function slip(Dossier $dossier, CorporateTaxWorkbench $bench, bool $calculates, string $exerciseCode, string $key): ?CorporateTaxSlip
    {
        foreach ($this->slips($dossier, $bench, $calculates) as $slip) {
            if ($slip->exercise->getCode() === $exerciseCode && $slip->key() === $key) {
                return $slip;
            }
        }

        return null;
    }

    /** The instalments of the exercise paid, in cents: the 444 debits of their standing entries. */
    public function instalmentsPaid(Dossier $dossier, Exercise $exercise): int
    {
        $paid = 0;
        for ($rank = 1; $rank <= 4; ++$rank) {
            $paid += self::paid($this->written($dossier, self::instalmentDocument($exercise, $rank))['standing']);
        }

        return $paid;
    }

    /** The tax of the exercise's entry, once the dossier's date reaches its last day and there is a tax. */
    public function taxProposal(Dossier $dossier, CorporateTaxWorkbench $bench): ?PieceProposal
    {
        $end = $bench->exercise->getEndsOn();
        $journal = $this->journals->findByType($dossier, JournalType::General)[0] ?? null;
        $cents = $bench->tax->tax * 100;
        if (null === $journal || $cents <= 0 || $dossier->getDossierDate() < $end) {
            return null;
        }

        return new PieceProposal($journal->getCode(), $end->format('Y-m-d'), self::taxDocument($bench->exercise), 'Impôt sur les sociétés de l’exercice '.$bench->exercise->getCode(), [
            new GridLine(self::TAX_ACCOUNT, '', '', $cents),
            new GridLine(self::STATE_ACCOUNT, '', '', 0, $cents),
        ]);
    }

    /** A payment's entry, on the dossier's date in the first bank journal, once its slip opened and while something is due. */
    public function paymentProposal(Dossier $dossier, CorporateTaxSlip $slip): ?PieceProposal
    {
        $journal = $this->journals->findByType($dossier, JournalType::Bank)[0] ?? null;
        $bank = $journal?->getCounterpartAccount();
        $cents = null === $slip->amount ? 0 : $slip->amount * 100;
        if (null === $journal || null === $bank || $cents <= 0 || $dossier->getDossierDate() < $slip->opensOn) {
            return null;
        }

        return new PieceProposal($journal->getCode(), $dossier->getDossierDate()->format('Y-m-d'), $slip->document, $slip->label().' ('.$slip->form().')', [
            new GridLine(self::STATE_ACCOUNT, '', '', $cents),
            new GridLine($bank->getNumber(), '', '', 0, $cents),
        ]);
    }

    public function check(Dossier $dossier, PieceProposal $proposal): PieceCheck
    {
        return $this->entryCheck->check($dossier, $proposal);
    }

    /** « Passer l'écriture au brouillard » / « Télédéclarer et payer »: the proposal through the gateway, unless its check refuses it. */
    public function post(Dossier $dossier, PieceProposal $proposal, User|string $actor): PieceCheck
    {
        if (AccountingBehaviour::LetEnter === $this->behaviour($dossier) || [] !== $this->written($dossier, $proposal->document)['standing']) {
            throw new \LogicException('This corporate tax entry is not posted from here.');
        }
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

    private function balanceSlip(Dossier $dossier, CorporateTaxWorkbench $bench, bool $calculates): CorporateTaxSlip
    {
        $end = $bench->exercise->getEndsOn();
        $opensOn = $end->modify('+1 day');
        $dueOn = CorporateTaxSchedule::balanceDueOn($bench->rules, $end);
        $document = self::balanceDocument($bench->exercise);
        $written = $this->written($dossier, $document);
        $amount = CorporateTaxRounding::euros($bench->tax->tax * 100 - $this->instalmentsPaid($dossier, $bench->exercise));
        $paid = [] !== $written['standing'] || ($calculates && $amount <= 0 && $dossier->getDossierDate() >= $opensOn);

        return new CorporateTaxSlip($bench->exercise, null, $opensOn, $dueOn, $calculates ? $amount : null, $document, $written, self::paid($written['standing']), self::paidOn($written['standing']), FiscalCalendar::paymentState($opensOn, $dueOn, $paid, $dossier->getDossierDate()));
    }

    private function build(Dossier $dossier, Exercise $exercise, bool $prefill): ?CorporateTaxWorkbench
    {
        $snapshot = $this->regulatory->of($dossier)->at($exercise->getEndsOn());
        $forms = CorporateTaxForms::of($snapshot);
        $rules = CorporateTaxRules::of($snapshot);
        $read = $this->books->read($dossier, $exercise, $forms);
        if (null === $read) {
            return null;
        }
        $return = $this->returns->findOne($dossier, $exercise);
        $typed = $return?->getLines() ?? [];
        $declared = [];
        $notes = [];
        foreach ([...$forms->resultLines(), ...$forms->allocationLines()] as $line) {
            if ($line->isSubtotal()) {
                continue;
            }
            $book = $read['lines'][$line->code] ?? null;
            $declared[$line->code] = $prefill && null !== $book ? $book->euros() : ($typed[$line->code]['amount'] ?? 0);
            $notes[$line->code] = $typed[$line->code]['note'] ?? '';
        }
        $previousExercise = $this->previous($dossier, $exercise);
        $previous = null !== $previousExercise && null !== $this->returns->findOne($dossier, $previousExercise) ? $this->workbench($dossier, $previousExercise, $prefill) : null;
        $carried = null !== $previous ? $previous->result->loss('total') : ($return?->getCarriedForward() ?? 0);
        $result = TaxResultCalculator::compute($forms, $rules, $declared, $carried);
        $turnover = CorporateTaxRounding::euros($read['turnover']->cents);
        $smeCapital = $return?->hasSmeCapital() ?? true;
        $tax = CorporateTaxCalculator::compute($rules, $result->taxableProfit(), CorporateTaxCalculator::months($exercise->getStartsOn(), $exercise->getEndsOn()), $turnover, $smeCapital);
        $reference = null !== $previous ? $previous->tax->tax : $return?->getReferenceTax();
        $referenceBefore = null !== $previous ? $previous->reference : $return?->getReferenceTaxBefore();

        return new CorporateTaxWorkbench(
            $exercise,
            $forms,
            $rules,
            $return,
            $prefill,
            $read['lines'],
            $declared,
            $notes,
            $carried,
            null !== $previous,
            $smeCapital,
            $turnover,
            $result,
            $tax,
            $reference,
            $referenceBefore,
            null !== $previous,
            CorporateTaxSchedule::instalments($rules, $exercise->getStartsOn(), $exercise->getEndsOn(), $reference, $referenceBefore),
        );
    }

    /** @param list<Entry> $standing */
    private static function paid(array $standing): int
    {
        $cents = 0;
        foreach ($standing as $entry) {
            foreach ($entry->getLines() as $line) {
                if (str_starts_with($line->getAccount()->getNumber(), '444')) {
                    $cents += $line->getDebit()->cents - $line->getCredit()->cents;
                }
            }
        }

        return $cents;
    }

    /** @param list<Entry> $standing */
    private static function paidOn(array $standing): ?\DateTimeImmutable
    {
        return [] === $standing ? null : $standing[0]->getEntryDate();
    }

    /** Whole euros typed (spaces and the narrow no-break space allowed): null when empty, false when not a whole positive amount. */
    private static function euros(string $text): int|false|null
    {
        $text = trim(str_replace([' ', "\u{202F}", "\u{00A0}"], '', $text));
        if ('' === $text) {
            return null;
        }

        return 1 === preg_match('/^\d{1,12}$/', $text) ? (int) $text : false;
    }
}
