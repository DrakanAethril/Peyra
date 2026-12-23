<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Entity\Tax\VatReturn;
use App\Entity\Tax\VatSettings;
use App\Enum\Tax\VatReturnState;
use Brick\Math\BigDecimal;

/** Everything the screens of a VAT return read: the settings, the form of the millésime, the reading of the books, the CA3 computed, the return kept. */
final readonly class VatWorkbench
{
    public function __construct(
        public VatSettings $settings,
        public VatPeriod $period,
        public Ca3Form $form,
        public VatReading $reading,
        public Ca3Computation $computation,
        public int $previousCredit,
        public ?VatReturn $return,
        /** @var array<string, BigDecimal> rate key => fraction, the millésime's */
        public array $rates = [],
        /** @var list<VatEntryFact> the period's entries as read, brouillard included */
        public array $entries = [],
    ) {
    }

    /**
     * The cadrage of a return with the books: the one kept, or the one typed.
     *
     * @param array<string, Ca3Value> $declared line => whole euros, totals included
     *
     * @return list<VatCheck>
     */
    public function checks(array $declared): array
    {
        return VatReconciliation::reconcile($this->form, $declared, $this->computation, $this->reading, $this->entries);
    }

    /**
     * The validated entries the cadrage cannot settle, each with its doubt (step 12.2): to check, never a gap.
     *
     * @return list<array{entryId: int, document: string, sentence: string}>
     */
    public function doubts(): array
    {
        $doubts = [];
        foreach ($this->entries as $entry) {
            if (null !== $entry->doubt && $entry->validated) {
                $doubts[] = ['entryId' => $entry->entryId, 'document' => $entry->document, 'sentence' => $entry->doubt->sentence()];
            }
        }

        return $doubts;
    }

    /** A fingerprint of the validated entries of the period that declare something. */
    public function booksBasis(): string
    {
        $parts = [];
        foreach ($this->entries as $entry) {
            if (!$entry->validated || VatEntryReading::isLiquidation($entry)) {
                continue;
            }
            foreach ($entry->lines as $line) {
                $parts[] = $entry->entryId.':'.$line->account.':'.$line->debit.':'.$line->credit;
            }
        }
        sort($parts);

        return hash('sha256', implode('|', $parts));
    }

    /**
     * The entries validated since the return was prepared (step 3.1b): none until it is prepared, nor
     * while the books are those it was prepared from; else the period's validated entries dated by the
     * dossier on or after the day of the preparation - what to look at first.
     *
     * @return list<VatEntryFact>
     */
    public function validatedSincePreparation(): array
    {
        $prepared = $this->return?->getPreparedOn();
        if (null === $prepared || !$this->booksChangedSincePreparation()) {
            return [];
        }

        return array_values(array_filter($this->entries, static fn (VatEntryFact $entry): bool => $entry->validated && null !== $entry->validatedOn && $entry->validatedOn >= $prepared && !VatEntryReading::isLiquidation($entry)));
    }

    public function booksChangedSincePreparation(): bool
    {
        return VatReturnState::Prepared === $this->return?->getState() && null !== $this->return->getBooksBasis() && $this->return->getBooksBasis() !== $this->booksBasis();
    }

    public function state(): VatReturnState
    {
        return $this->return?->getState() ?? VatReturnState::ToPrepare;
    }

    /** « 20 % », « 5,5 % »; « - » for an exempt operation or a rate that does not read. */
    public function rateLabel(?string $rate): string
    {
        if (null === $rate || !isset($this->rates[$rate])) {
            return '-';
        }

        return str_replace('.', ',', (string) $this->rates[$rate]->multipliedBy(100)->strippedOfTrailingZeros())."\u{00A0}%";
    }

    /**
     * What the return holds, or nothing yet: line => amounts in euros.
     *
     * @return array<string, Ca3Value>
     */
    public function declared(): array
    {
        $values = [];
        foreach ($this->return?->getDeclared() ?? [] as $line => $amounts) {
            $values[(string) $line] = new Ca3Value($amounts['base'], $amounts['tax']);
        }

        return $values;
    }
}
