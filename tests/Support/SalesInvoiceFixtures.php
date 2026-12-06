<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Dossier\Company;
use App\Entity\Dossier\Dossier;
use App\Entity\Sales\SalesDocument;
use App\Entity\ThirdParty\PaymentTerms;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Dossier\DossierKind;
use App\Enum\Dossier\LegalForm;
use App\Enum\Dossier\ProfitTaxRegime;
use App\Enum\Dossier\VatRegime;
use App\Enum\EInvoicing\OperationCategory;
use App\Enum\Sales\SalesDocumentType;
use App\Enum\ThirdParty\PaymentMethod;
use App\Enum\ThirdParty\PaymentTermKind;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\EInvoicing\Cii\CiiCodes;
use App\Service\Sales\SalesDeposit;
use App\Service\Sales\SalesDocuments;
use App\Service\Sales\SalesLine;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * Validated sales documents of Menuiserie Vasseur built in memory, nothing saved (step 6.3b): what
 * CiiInvoiceFromSales maps. In a file of its own: ParaTest hands out files.
 */
final class SalesInvoiceFixtures
{
    /** The member states of `fiscal.vat.eu_member_states`. */
    public const array EU = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    public static function codes(): CiiCodes
    {
        return new CiiCodes(\dirname(__DIR__, 2).'/config/einvoicing/cii.yaml');
    }

    /** Menuiserie Vasseur as its fiche reads, registry and IBAN included (donnees/demo/societe.yaml). */
    public static function company(): Company
    {
        return new Company('Menuiserie Vasseur', LegalForm::Sarl, Money::cents(8_000_000), '99941273600018', 'FR36999412736', '16.23Z', 'Menuiseries bois', 'ZA des Plaines', '18 rue des Charpentiers', '42600', 'Montbrison', VatRegime::RealNormalMonthly, ProfitTaxRegime::CorporateRealNormal, 'Saint-Étienne', 'FR0016807000143021900000112');
    }

    public static function dossier(): Dossier
    {
        return new Dossier(DossierKind::Template, self::company(), new \DateTimeImmutable('2026-11-30'), null, null, new \DateTimeImmutable('2026-12-06'), null);
    }

    /** Constructions Peyrard (C0017): « fin de mois + 45 jours », by transfer. */
    public static function peyrard(Dossier $dossier): ThirdParty
    {
        $customer = new ThirdParty($dossier, 'C0017', ThirdPartyKind::Customer, 'Constructions Peyrard');
        $customer->identify('999794026', 'FR82999794026');
        $customer->locate('Zone de la Gare', null, '42330', 'Saint-Galmier', 'FR', null, null, null);
        $customer->settle(new PaymentTerms(PaymentTermKind::EndOfMonthNet, 45), PaymentMethod::Transfer, null);

        return $customer;
    }

    /** Legno Design (C0040), Turin: an intra-community supply. */
    public static function legno(Dossier $dossier): ThirdParty
    {
        $customer = new ThirdParty($dossier, 'C0040', ThirdPartyKind::Customer, 'Legno Design');
        $customer->identify(null, 'IT99999999999');
        $customer->locate('Via Fittizia 12', null, '10121', 'Torino', 'IT', null, null, null);
        $customer->settle(new PaymentTerms(PaymentTermKind::Net, 60), PaymentMethod::Transfer, null);

        return $customer;
    }

    /** Chalets Muller (C0045), Bulle: an export. */
    public static function muller(Dossier $dossier): ThirdParty
    {
        $customer = new ThirdParty($dossier, 'C0045', ThirdPartyKind::Customer, 'Chalets Muller');
        $customer->locate('Route Fictive 8', null, '1630', 'Bulle', 'CH', null, null, null);
        $customer->settle(new PaymentTerms(PaymentTermKind::Net, 30), PaymentMethod::Transfer, null);

        return $customer;
    }

    public static function line(?string $article, string $designation, string $unit, string $quantity, string $price, string $rate = '20', ?string $discount = null): SalesLine
    {
        return new SalesLine($article, $designation, $unit, BigDecimal::of($quantity), Money::euros($price), null === $discount ? null : BigDecimal::of($discount), $rate);
    }

    /**
     * A validated document, as SalesDocuments::validate() freezes it.
     *
     * @param list<SalesLine>    $lines
     * @param list<SalesDeposit> $deposits
     */
    public static function validated(SalesDocumentType $type, ThirdParty $customer, string $number, string $date, array $lines, ?string $dueDate = null, ?OperationCategory $category = OperationCategory::Goods, bool $debits = true, ?string $cashDiscount = null, array $deposits = [], ?SalesDocument $source = null): SalesDocument
    {
        $day = new \DateTimeImmutable($date);
        $document = new SalesDocument($customer->getDossier(), $type, $customer, $day, $source);
        $document->rewrite($customer, $day, null, null, $lines, $cashDiscount);
        $document->markValidated($number, SalesDocuments::print($customer), null === $dueDate ? null : new \DateTimeImmutable($dueDate), $deposits, $category, $debits);

        return $document;
    }

    /** FV-2026-0257 of 06/11/2026 to Constructions Peyrard: 10 PF006 at 640,00 and 8 PF007 at 285,00. */
    public static function fv0257(): SalesDocument
    {
        $customer = self::peyrard(self::dossier());

        return self::validated(SalesDocumentType::Invoice, $customer, 'FV-2026-0257', '2026-11-06', [
            self::line('PF006', 'Bloc-porte intérieur chêne massif 83 × 204', 'pièce', '10', '640.00'),
            self::line('PF007', 'Bloc-porte intérieur médium à peindre 73 × 204', 'pièce', '8', '285.00'),
        ], '2027-01-14');
    }
}
