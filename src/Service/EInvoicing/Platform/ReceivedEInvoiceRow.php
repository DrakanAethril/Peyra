<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Service\Shared\Money;

/**
 * One line of Pièces › Factures électroniques › Reçues (lot 6, step 6.3g): the invoice the platform made available,
 * its supplier (the dossier's third party, else the seller the XML names), its total including tax read from the
 * XML and its latest status.
 */
final readonly class ReceivedEInvoiceRow
{
    /** What leaves the next move to the buyer: made available with no answer, disputed, suspended, or completed by the supplier. */
    public const array TO_HANDLE = [LifecycleStatus::MadeAvailable, LifecycleStatus::Disputed, LifecycleStatus::Suspended, LifecycleStatus::Completed];

    public function __construct(
        public EInvoice $einvoice,
        public string $supplier,
        public Money $total,
        public ?EInvoiceStatus $latest,
    ) {
    }

    /** « À traiter »: its latest status leaves the next move to the buyer (TO_HANDLE). */
    public function isToHandle(): bool
    {
        return \in_array($this->latestCode(), self::TO_HANDLE, true);
    }

    public function latestCode(): ?LifecycleStatus
    {
        return $this->latest?->getCode();
    }
}
