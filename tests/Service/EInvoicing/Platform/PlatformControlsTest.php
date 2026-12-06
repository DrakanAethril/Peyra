<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\Platform;

use App\Service\EInvoicing\Cii\CiiFault;
use App\Service\EInvoicing\Platform\LifecycleCodes;
use App\Service\EInvoicing\Platform\PlatformCheck;
use App\Service\EInvoicing\Platform\PlatformControls;
use App\Service\Shared\Portal\PortalFault;
use PHPUnit\Framework\TestCase;

/**
 * The platform's controls on a deposit (step 6.3d): out of scope and before the issuing date nothing
 * is an electronic invoice; otherwise each failure is a motive of lifecycle.yaml - DOUBLON, the
 * schema, each rule of the norm mapped to its motive, the directory -, with its explanation.
 */
final class PlatformControlsTest extends TestCase
{
    public function testAnInvoiceThatPassesEverythingIsAccepted(): void
    {
        $check = self::check();

        self::assertTrue($check->accepts());
        self::assertSame([], $check->faults);
    }

    public function testAnIndividualOrAForeignCustomerIsEReporting(): void
    {
        self::assertSame('Ce n’est pas une facture électronique : elle relève de l’e-reporting (client particulier).', self::check(individual: true)->refusal);
        self::assertSame('Ce n’est pas une facture électronique : elle relève de l’e-reporting (client établi hors de France).', self::check(country: 'DE')->refusal);
        self::assertFalse(self::check(country: 'DE', duplicate: true)->accepts(), 'Nothing else is looked at.');
        self::assertSame([], self::check(country: 'DE', duplicate: true)->faults);
    }

    public function testAnInternalCancellationNeverLeaves(): void
    {
        $check = self::check(duplicate: true, internalCancellation: true);
        self::assertSame('Un avoir d’annulation ne part pas sur la plateforme : il annule dans les comptes une facture refusée ou rejetée, sans flux vers l’administration.', $check->refusal);
        self::assertSame([], $check->faults, 'Nothing else is looked at.');
    }

    public function testNothingIsIssuedBeforeTheDossierEntersTheReform(): void
    {
        self::assertSame('Le dossier n’émet pas encore de factures électroniques : il y entre le 01/09/2027 (Pièces › Factures électroniques › Réglages).', self::check(issuingFrom: new \DateTimeImmutable('2027-09-01'))->refusal);
        self::assertNull(self::check(issuingFrom: new \DateTimeImmutable('2026-11-30'))->refusal, 'From the day itself.');
    }

    public function testEachFailureIsItsMotive(): void
    {
        self::assertSame(['DOUBLON'], self::codes(self::check(duplicate: true)));
        self::assertTrue(self::check(duplicate: true)->isDuplicate());
        self::assertSame(['NON_CONFORME'], self::codes(self::check(schemaErrors: ['Element X: missing.', 'Element Y: missing.'])));
        self::assertStringContainsString('(Element X: missing.)', self::check(schemaErrors: ['Element X: missing.'])->faults[0]->motive);
        self::assertSame(['CALCUL_ERR', 'CALCUL_ERR'], self::codes(self::check(ruleFaults: [new CiiFault('BR-CO-10', 'Les lignes font 3 €.'), new CiiFault('G1.53', 'La base fait 2 €.')])));
        self::assertSame(['TX_TVA_ERR'], self::codes(self::check(ruleFaults: [new CiiFault('G1.24', 'Le taux 33 % n’existe pas.')])));
        self::assertSame(['SIRET_ERR'], self::codes(self::check(ruleFaults: [new CiiFault('BT-47', 'Le SIREN de l’acheteur manque.')])));
        self::assertSame(['SIRET_ERR'], self::codes(self::check(ruleFaults: [new CiiFault('G1.63', 'Le SIREN de l’acheteur, « 12 », compte neuf chiffres (G1.63).')])));
        self::assertSame(['NON_CONFORME'], self::codes(self::check(ruleFaults: [new CiiFault('G1.63', 'Le SIREN du vendeur, « 12 », compte neuf chiffres (G1.63).')])));
        self::assertSame(['NON_CONFORME'], self::codes(self::check(ruleFaults: [new CiiFault('BT-31', 'Le numéro de TVA du vendeur manque.')])));
        self::assertSame(['DEST_INC'], self::codes(self::check(buyerConnected: false)));
        self::assertSame([], self::codes(self::check(buyerConnected: false, buyerSiren: null)), 'No SIREN is SIRET_ERR, read by the rules, not DEST_INC.');
    }

    public function testAMotiveSaysItsLabelAndItsDetail(): void
    {
        $faults = self::check(duplicate: true, ruleFaults: [new CiiFault('BR-CO-16', 'Le montant à payer vaut 3 248,00.')], buyerConnected: false)->faults;

        self::assertSame(['DOUBLON', 'CALCUL_ERR', 'DEST_INC'], array_map(static fn (PortalFault $fault): string => $fault->code, $faults));
        self::assertSame('Facture en doublon (déjà émise / reçue) : une facture de ce vendeur porte déjà ce numéro cette année.', $faults[0]->motive);
        self::assertSame('Erreur de calcul de la facture : le montant à payer vaut 3 248,00.', $faults[1]->motive);
        self::assertSame('Destinataire inconnu : aucun professionnel établi en France ne porte le SIREN 512904331 dans l’annuaire.', $faults[2]->motive);
        foreach ($faults as $fault) {
            self::assertNotSame('', $fault->explanation);
        }
    }

    /**
     * @param list<string>   $schemaErrors
     * @param list<CiiFault> $ruleFaults
     */
    private static function check(
        bool $individual = false,
        ?string $country = 'FR',
        ?\DateTimeImmutable $issuingFrom = new \DateTimeImmutable('2026-09-01'),
        bool $duplicate = false,
        array $schemaErrors = [],
        array $ruleFaults = [],
        bool $buyerConnected = true,
        ?string $buyerSiren = '512904331',
        bool $internalCancellation = false,
    ): PlatformCheck {
        $reasons = new LifecycleCodes(__DIR__.'/../../../../config/einvoicing/lifecycle.yaml')->rejectionReasons();

        return PlatformControls::check($individual, $country, $issuingFrom, new \DateTimeImmutable('2026-11-30'), $duplicate, $schemaErrors, $ruleFaults, $buyerConnected, $buyerSiren, $reasons, $internalCancellation);
    }

    /** @return list<string> */
    private static function codes(PlatformCheck $check): array
    {
        return array_map(static fn (PortalFault $fault): string => $fault->code, $check->faults);
    }
}
