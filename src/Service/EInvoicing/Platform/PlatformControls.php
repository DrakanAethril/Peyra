<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Service\EInvoicing\Cii\CiiFault;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Portal\PortalFault;

/**
 * What the simulated platform checks of an invoice deposited (lot 6, step 6.3d, pure), in this order:
 *
 * - an internal cancellation credit note (step 6.3e) never leaves: refused at every level;
 * - its scope: an invoice to a private customer or to a customer established abroad is not an
 *   electronic invoice, it is e-reported - refused, nothing deposited, at every level;
 * - the dossier's day of entry into the issuing (EInvoicingSettings): before it, refused likewise;
 * - then the motives of a rejection (`rejection_reasons` of `config/einvoicing/lifecycle.yaml`): the
 *   same seller, number and year already deposited (DOUBLON), the XML against the Factur-X schema
 *   (NON_CONFORME), the rules of the norm (CiiRules: the sums are CALCUL_ERR, the rates TX_TVA_ERR,
 *   the buyer's SIREN absent or malformed SIRET_ERR, any other missing datum NON_CONFORME), the buyer
 *   in the directory (DEST_INC, once its SIREN is well formed).
 *
 * What a rejection does depends on the level, decided by the caller (Assistance::previewsPlatformRejections()).
 */
final class PlatformControls
{
    public const string DUPLICATE = 'DOUBLON';

    private const array EXPLANATIONS = [
        'DOUBLON' => 'La plateforme refuse une facture dont le vendeur, le numéro et l’année sont ceux d’une facture déjà déposée : une facture ne se dépose qu’une fois.',
        'NON_CONFORME' => 'Une facture électronique porte toutes les données obligatoires de la norme EN 16931, dans le format Factur-X : la plateforme rejette celle à qui il en manque une.',
        'CALCUL_ERR' => 'La plateforme refait les sommes de la facture - lignes, remises et frais, bases et TVA par taux, total TTC, net à payer - et rejette un écart de plus d’un centime.',
        'TX_TVA_ERR' => 'Seuls les taux de TVA en vigueur en France sont admis (20 %, 10 %, 5,5 %, 2,1 %, et ceux de la Corse et des départements d’outre-mer).',
        'SIRET_ERR' => 'Le SIREN du client, neuf chiffres, est obligatoire sur la facture d’un client professionnel établi en France : il se lit sur sa fiche au moment de la validation.',
        'DEST_INC' => 'La plateforme cherche le destinataire dans l’annuaire par son SIREN : un professionnel établi en France dont la fiche porte ce SIREN.',
    ];

    /**
     * @param bool               $individual     the customer is a private person
     * @param ?string            $country        the customer's country (ISO 3166); null reads as France
     * @param ?\DateTimeImmutable $issuingFrom   the day the dossier enters the issuing; null when unknown
     * @param bool               $duplicate      an invoice of the same seller, number and year is already on the platform
     * @param list<string>       $schemaErrors   CiiSchema's sentences
     * @param list<CiiFault>     $ruleFaults     CiiRules' faults
     * @param bool               $buyerConnected the buyer's SIREN is in the directory (PlatformDirectory)
     * @param ?string            $buyerSiren     the buyer's SIREN as the XML carries it
     * @param array<string, string> $reasons     the motives of a rejection, code => label
     * @param bool               $internalCancellation an internal credit note cancelling a refused or rejected invoice (step 6.3e): never deposited
     */
    public static function check(
        bool $individual,
        ?string $country,
        ?\DateTimeImmutable $issuingFrom,
        \DateTimeImmutable $on,
        bool $duplicate,
        array $schemaErrors,
        array $ruleFaults,
        bool $buyerConnected,
        ?string $buyerSiren,
        array $reasons,
        bool $internalCancellation = false,
    ): PlatformCheck {
        if ($internalCancellation) {
            return new PlatformCheck('Un avoir d’annulation ne part pas sur la plateforme : il annule dans les comptes une facture refusée ou rejetée, sans flux vers l’administration.', []);
        }
        if ($individual || !\in_array($country, [null, '', 'FR'], true)) {
            return new PlatformCheck(\sprintf('Ce n’est pas une facture électronique : elle relève de l’e-reporting (%s).', $individual ? 'client particulier' : 'client établi hors de France'), []);
        }
        if (null === $issuingFrom || $on < $issuingFrom) {
            return new PlatformCheck('Le dossier n’émet pas encore de factures électroniques'.(null === $issuingFrom ? '.' : \sprintf(' : il y entre le %s (Pièces › Factures électroniques › Réglages).', FrenchFormat::date($issuingFrom))), []);
        }
        $faults = [];
        if ($duplicate) {
            $faults[] = self::fault('DOUBLON', 'une facture de ce vendeur porte déjà ce numéro cette année.', $reasons);
        }
        if ([] !== $schemaErrors) {
            $faults[] = self::fault('NON_CONFORME', \sprintf('le fichier n’est pas conforme au format Factur-X EN 16931 (%s).', $schemaErrors[0]), $reasons);
        }
        foreach ($ruleFaults as $fault) {
            $faults[] = self::fault(self::reasonOf($fault), $fault->message, $reasons);
        }
        if (!$buyerConnected && PlatformDirectory::isWellFormed($buyerSiren)) {
            $faults[] = self::fault('DEST_INC', \sprintf('aucun professionnel établi en France ne porte le SIREN %s dans l’annuaire.', $buyerSiren), $reasons);
        }

        return new PlatformCheck(null, $faults);
    }

    /** The motive of a rejection a rule of the norm gives. */
    public static function reasonOf(CiiFault $fault): string
    {
        return match (true) {
            str_starts_with($fault->code, 'BR-CO-'), 'G1.53' === $fault->code => 'CALCUL_ERR',
            'G1.24' === $fault->code => 'TX_TVA_ERR',
            'BT-47' === $fault->code, 'G1.63' === $fault->code && str_contains($fault->message, 'acheteur') => 'SIRET_ERR',
            default => 'NON_CONFORME',
        };
    }

    /** @param array<string, string> $reasons */
    private static function fault(string $code, string $detail, array $reasons): PortalFault
    {
        $label = $reasons[$code] ?? throw new \LogicException(\sprintf('The motive %s is not in config/einvoicing/lifecycle.yaml.', $code));

        return new PortalFault($code, \sprintf('%s : %s', $label, self::lower($detail)), self::EXPLANATIONS[$code]);
    }

    private static function lower(string $sentence): string
    {
        $second = mb_substr($sentence, 1, 1);

        return $second === mb_strtolower($second) ? mb_strtolower(mb_substr($sentence, 0, 1)).mb_substr($sentence, 1) : $sentence;
    }
}
