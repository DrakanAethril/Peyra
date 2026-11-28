<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Entity\Tax\VatReturn;
use App\Entity\Tax\VatSettings;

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
    ) {
    }

    /** What the return holds, or nothing yet: line => amounts in euros. */
    public function declared(): array
    {
        $values = [];
        foreach ($this->return?->getDeclared() ?? [] as $line => $amounts) {
            $values[(string) $line] = new Ca3Value($amounts['base'], $amounts['tax']);
        }

        /** @var array<string, Ca3Value> $values */
        return $values;
    }
}
