<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Entity\EInvoicing\EInvoice;
use App\Service\Shared\Portal\PortalFault;

/**
 * What « Déposer sur la plateforme » came to (lot 6, step 6.3d): the electronic invoice kept - 200
 * Déposée, or 213 Rejetée with its motives at levels A and 0 -, or nothing kept: a refusal (not an
 * electronic invoice, a dossier that does not issue yet, an invoice already deposited) or the motives
 * the platform found before sending (G and B).
 */
final readonly class DepositOutcome
{
    /** @param list<PortalFault> $faults */
    private function __construct(
        public ?EInvoice $einvoice,
        public ?string $refusal,
        public array $faults,
    ) {
    }

    /** @param list<PortalFault> $faults */
    public static function kept(EInvoice $einvoice, array $faults): self
    {
        return new self($einvoice, null, $faults);
    }

    public static function refused(string $refusal): self
    {
        return new self(null, $refusal, []);
    }

    /** @param list<PortalFault> $faults */
    public static function stopped(array $faults): self
    {
        return new self(null, null, $faults);
    }

    public function isDeposited(): bool
    {
        return null !== $this->einvoice && [] === $this->faults;
    }

    public function isRejected(): bool
    {
        return null !== $this->einvoice && [] !== $this->faults;
    }
}
