<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Service\Document\Processing\PieceProposal;

/** The liquidation entry proposed for a return, the rounding it carries (cents; debits less credits of the VAT), or why none is proposed. */
final readonly class VatSettlementProposal
{
    public function __construct(public ?PieceProposal $entry, public int $rounding, public ?string $fault)
    {
    }
}
