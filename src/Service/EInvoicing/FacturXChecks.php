<?php

declare(strict_types=1);

namespace App\Service\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Service\EInvoicing\Cii\CiiCodes;
use App\Service\EInvoicing\Cii\CiiFault;
use App\Service\EInvoicing\Cii\CiiInvoice;
use App\Service\EInvoicing\Cii\CiiRules;
use App\Service\EInvoicing\Cii\CiiSchema;
use App\Service\Regulatory\RegulatoryReader;

/**
 * The checks the simulated platform plays on a CII XML, for a dossier (lot 6): its form against the Factur-X
 * schema (CiiSchema), and the rules of the norm (CiiRules) with the French VAT rates the dossier's date reads
 * (`fiscal.einvoicing.vat_rates`) and the categories of `config/einvoicing/cii.yaml`. The platform's deposit
 * (step 6.3d) and a Factur-X deposited by hand in the inbox (step 6.3g) ask the same questions.
 */
final readonly class FacturXChecks
{
    public function __construct(
        private CiiSchema $schema,
        private CiiCodes $codes,
        private RegulatoryReader $regulatory,
    ) {
    }

    /** @return list<string> libxml's errors, one sentence each; empty when the XML is valid */
    public function schemaErrors(string $xml): array
    {
        return $this->schema->errors($xml);
    }

    /** @return list<CiiFault> */
    public function ruleFaults(Dossier $dossier, CiiInvoice $invoice): array
    {
        return CiiRules::check($invoice, $this->vatRates($dossier), $this->codes->admittedCategories());
    }

    /** @return list<string> the French VAT rates at the dossier's date, « 20 », « 5.5 »… */
    public function vatRates(Dossier $dossier): array
    {
        $snapshot = $this->regulatory->of($dossier)->at($dossier->getDossierDate());
        $rates = [];
        $tree = $snapshot->value('fiscal.einvoicing.vat_rates')->getTree();
        foreach (array_keys(\is_array($tree) ? $tree : []) as $index) {
            $rates[] = (string) $snapshot->decimal('fiscal.einvoicing.vat_rates', $index);
        }

        return $rates;
    }
}
