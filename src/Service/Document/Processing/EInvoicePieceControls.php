<?php

declare(strict_types=1);

namespace App\Service\Document\Processing;

use App\Enum\Accounting\AssistanceLevel;
use App\Service\EInvoicing\Cii\CiiFault;
use App\Service\Shared\Assistance\Assistance;

/**
 * The controls a pièce that is a Factur-X adds to those of its read data (lot 6, step 6.3g; a pure function):
 * the buyer's SIREN against the dossier's - another company's invoice is to be refused, motive DEST_ERR -, the
 * same invoice already among the dossier's pièces (same supplier, same number: a doublon), and, for a Factur-X
 * deposited by hand, the rules of the norm the platform did not play (CiiRules). At level 0 none runs; at A they
 * warn; at G and B a failed one stops the posting unless `$reserved` - for an invoice the platform made
 * available, a 207 En litige posted on it (210 Refusée sets the pièce aside).
 */
final class EInvoicePieceControls
{
    /**
     * @param list<string>   $sameInvoice the dossier's other pièces of the same supplier and number, not set aside (their names)
     * @param list<CiiFault> $ruleFaults  CiiRules' faults - only for a Factur-X deposited by hand
     *
     * @return list<PieceControl>
     */
    public static function check(?string $buyerSiren, ?string $dossierSiren, array $sameInvoice, array $ruleFaults, AssistanceLevel $level, bool $reserved): array
    {
        $assistance = Assistance::at($level);
        if (!$assistance->runsControls()) {
            return [];
        }
        $blocking = $assistance->blocks() && !$reserved;
        $controls = [];

        $buyer = self::siren($buyerSiren);
        $own = self::siren($dossierSiren);
        if (null !== $own) {
            $controls[] = match (true) {
                null === $buyer => new PieceControl('La facture ne porte pas le SIREN de l’acheteur : rien ne dit qu’elle est adressée au dossier. À refuser, motif DEST_ERR.', false, $blocking),
                $buyer !== $own => new PieceControl(\sprintf('Facture d’une autre société : l’acheteur porte le SIREN %s, le dossier le SIREN %s. À refuser, motif DEST_ERR.', $buyer, $own), false, $blocking),
                default => new PieceControl(\sprintf('Acheteur : le SIREN du dossier (%s)', $own), true),
            };
        }

        if ([] !== $sameInvoice) {
            $controls[] = new PieceControl(\sprintf('Même fournisseur et même numéro que la pièce %s : un doublon ne se comptabilise pas deux fois.', implode(', ', $sameInvoice)), false, $blocking);
        }

        foreach ($ruleFaults as $fault) {
            $controls[] = new PieceControl(\sprintf('Règle %s : %s', $fault->code, $fault->message), false, $blocking);
        }

        return $controls;
    }

    /** Nine digits, spaces left out; null for none. */
    private static function siren(?string $siren): ?string
    {
        $digits = preg_replace('/\s+/', '', $siren ?? '') ?? '';

        return '' === $digits ? null : $digits;
    }
}
