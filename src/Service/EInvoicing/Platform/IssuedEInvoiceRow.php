<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Service\Shared\Money;

/**
 * One line of Pièces › Factures électroniques › Émises (lot 6, step 6.3e): the invoice deposited, its customer,
 * its total including tax read back from the XML, its latest status, whether it awaits its cancellation credit
 * note and what is left to declare by 212 Encaissée (null: nothing).
 */
final readonly class IssuedEInvoiceRow
{
    public function __construct(
        public EInvoice $einvoice,
        public string $customer,
        public Money $total,
        public ?EInvoiceStatus $latest,
        public bool $awaitsCancellation,
        public ?Money $toDeclare,
    ) {
    }

    /** « À traiter »: refused or rejected and not cancelled yet, or payments left to declare. */
    public function isToHandle(): bool
    {
        return $this->awaitsCancellation || null !== $this->toDeclare;
    }

    public function latestCode(): ?LifecycleStatus
    {
        return $this->latest?->getCode();
    }
}
