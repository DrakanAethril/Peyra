<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * The nature of an operation the VAT return declares - a « code de TVA » of Peyra. The CA3 lines each
 * one feeds are a regulatory value (`fiscal.vat.codes`, keyed by this value), never written here.
 */
enum VatOperation: string
{
    case DomesticSale = 'domestic_sale';
    case IntraAcquisition = 'intra_acquisition';
    case ForeignServices = 'foreign_services';
    case DomesticReverseCharge = 'domestic_reverse_charge';
    case Import = 'import';
    case IntraSupply = 'intra_supply';
    case Export = 'export';
    /** Services to a business established outside France (art. 259-1 of the CGI): no French VAT, line E2, the EU ones on the DES. */
    case ForeignServiceSupply = 'foreign_service_supply';
    case DeductibleAssets = 'deductible_assets';
    case DeductibleOther = 'deductible_other';
    case DeductibleImport = 'deductible_import';

    public function isDeductible(): bool
    {
        return \in_array($this, [self::DeductibleAssets, self::DeductibleOther, self::DeductibleImport], true);
    }

    /** The VAT is due by the buyer (autoliquidation): its deduction comes with it. */
    public function isReverseCharge(): bool
    {
        return \in_array($this, [self::IntraAcquisition, self::ForeignServices, self::DomesticReverseCharge, self::Import], true);
    }
}
