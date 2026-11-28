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
    ) {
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
