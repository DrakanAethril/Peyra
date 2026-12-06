<?php

declare(strict_types=1);

namespace App\Service\Document\Generator;

use App\Entity\Document\Document;
use App\Entity\Dossier\Company;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Document\DocumentType;
use App\Enum\Document\InvoiceFault;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Document\DocumentRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Document\Documents;
use App\Service\Document\Processing\PieceProcessing;
use App\Service\EInvoicing\Cii\CiiCodes;
use App\Service\EInvoicing\Cii\CiiInvoiceFromGenerator;
use App\Service\EInvoicing\Cii\CiiInvoiceWriter;
use App\Service\Shared\Pdf\PdfRenderer;

/**
 * The teacher's generator of pièces (lot 2, step 2.1b): an invoice described in data - a supplier
 * of the dossier, lines, rates, terms - checked by InvoiceRules, computed by InvoiceCalculator,
 * printed by Gotenberg in its supplier's look (InvoiceCharter) with the faults asked for, then
 * deposited into the dossier by Documents with what it prints as its read data - twice for a
 * « doublon ». Review 2.12a: also a supplier's credit note and a till receipt (the supervision's
 * request, nothing else). Read inside the dossier's context; the caller flushes.
 *
 * Step 6.3f: in Factur-X, the supplier's invoice also becomes its CII XML (CiiInvoiceFromGenerator) and
 * its PDF a Factur-X carrying it; the pièce keeps the XML and reads it. It is refused when the
 * platform would reject it: a supplier without SIREN or outside France, or a number the supplier
 * already sent the dossier in Factur-X that year.
 */
final readonly class InvoiceGenerator
{
    /** The addressee of an invoice « au mauvais destinataire »: fictitious, like everything here. */
    public const array WRONG_RECIPIENT = [
        'name' => 'Ébénisterie du Lignon SARL',
        'lines' => ['3 chemin Fictif', '42110 Feurs'],
        'siren' => null,
        'vatNumber' => null,
    ];

    /**
     * The other company a Factur-X « d'une autre société » is addressed to (step 6.3f): fictitious, its
     * SIREN of the 999 series like every company of Peyra's dossiers.
     */
    public const array OTHER_COMPANY = [
        'name' => 'Agencements du Lignon SAS',
        'lines' => ['12 rue Fictive', '42110 Feurs'],
        'siren' => '999630418',
        'vatNumber' => 'FR78999630418',
    ];

    public function __construct(
        private ThirdPartyRepository $thirdParties,
        private PdfRenderer $renderer,
        private Documents $documents,
        private PieceProcessing $processing,
        private DocumentRepository $pieces,
        private CiiCodes $codes,
    ) {
    }

    /** @return list<ThirdParty> the dossier's suppliers, by code */
    public function suppliers(Dossier $dossier): array
    {
        return array_values(array_filter($this->thirdParties->findByDossier($dossier), static fn (ThirdParty $party): bool => ThirdPartyKind::Supplier === $party->getKind()));
    }

    /** The invoice, or null with the order's errors set. */
    public function prepare(Dossier $dossier, InvoiceOrder $order): ?PreparedInvoice
    {
        $suppliers = [];
        foreach ($this->suppliers($dossier) as $supplier) {
            $suppliers[$supplier->getCode()] = $supplier;
        }
        $operation = InvoiceRules::check($order, static fn (string $code): bool => isset($suppliers[$code]));
        if (null === $operation) {
            return null;
        }
        $supplier = $suppliers[$operation->supplier];
        if ($operation->facturX) {
            if (null === $supplier->getSiren() || 'FR' !== $supplier->getCountry()) {
                $order->errors['supplier'] = 'Une Factur-X vient d’un fournisseur établi en France, son SIREN sur sa fiche.';

                return null;
            }
            if ($this->pieces->holdsEInvoice($dossier, $supplier, $operation->number, (int) $operation->date->format('Y'))) {
                $order->errors['number'] = 'Ce fournisseur a déjà envoyé cette facture par la plateforme : elle serait rejetée comme doublon.';

                return null;
            }
        }
        $dueDate = DocumentType::Receipt === $operation->type ? null : ($operation->dueDate ?? $supplier->getPaymentTerms()->dueDate($operation->date));

        return new PreparedInvoice($operation, $supplier, InvoiceCalculator::print($operation, $dueDate), InvoiceCharter::of($supplier->getCode(), $supplier->getName()));
    }

    /**
     * The addressee the paper prints and the XML names: the dossier's company; another company's name and
     * address « au mauvais destinataire » - with the dossier's SIREN in a Factur-X, which the platform routed
     * by it -; the other company whole for « facture d'une autre société ».
     *
     * @return array{name: string, lines: list<string>, siren: ?string, vatNumber: ?string}
     */
    public static function recipient(Company $company, PreparedInvoice $invoice): array
    {
        if ($invoice->operation->has(InvoiceFault::OtherCompany)) {
            return self::OTHER_COMPANY;
        }
        if ($invoice->printed->wrongRecipient) {
            return $invoice->printed->facturX ? ['siren' => $company->getSiren()] + self::WRONG_RECIPIENT : self::WRONG_RECIPIENT;
        }

        return [
            'name' => $company->getName(),
            'lines' => array_values(array_filter([$company->getStreet(), $company->getStreet2(), $company->getPostalCode().' '.$company->getCity()], static fn (?string $line): bool => null !== $line && '' !== $line)),
            'siren' => $company->getSiren(),
            'vatNumber' => $company->getVatNumber(),
        ];
    }

    /** The CII XML of a Factur-X (step 6.3f), routed to the dossier by its SIREN. */
    public function xml(Dossier $dossier, PreparedInvoice $invoice): string
    {
        $company = $dossier->getCompany();

        return CiiInvoiceWriter::write(CiiInvoiceFromGenerator::map($invoice, self::recipient($company, $invoice), $company->getSiren(), $this->codes));
    }

    /** @param string|null $xml the Factur-X's XML, which the PDF then carries */
    public function pdf(Dossier $dossier, PreparedInvoice $invoice, ?string $xml = null): string
    {
        $recipient = self::recipient($dossier->getCompany(), $invoice);

        // A till receipt has its own narrow paper, whatever the supplier's charter (review 2.12a).
        $template = DocumentType::Receipt === $invoice->printed->type ? 'document/invoice/receipt.pdf.html.twig' : $invoice->charter->layout->template();

        $context = [
            'invoice' => $invoice->printed,
            'supplier' => $invoice->supplier,
            'charter' => $invoice->charter,
            'recipient' => $recipient,
        ];

        return null === $xml ? $this->renderer->renderTemplate($template, $context) : $this->renderer->renderFacturX($template, $context, $xml);
    }

    /** @return list<Document> the pièce, twice for a « doublon » */
    public function generate(Dossier $dossier, PreparedInvoice $invoice, User|string $actor): array
    {
        $xml = $invoice->operation->facturX ? $this->xml($dossier, $invoice) : null;
        $pdf = $this->pdf($dossier, $invoice, $xml);
        $copies = $invoice->operation->has(InvoiceFault::Duplicate) ? 2 : 1;
        $made = [];
        for ($copy = 1; $copy <= $copies; ++$copy) {
            $document = $this->documents->generated($dossier, $pdf, $invoice->fileName(), $invoice->supplier, $invoice->printed, $invoice->operation->toArray() + ['copy' => $copy], $actor, $xml);
            if ([] !== $made) {
                $document->markDuplicateOf($made[0]); // The doublon's second arrival, as « mode préparation » shows it (step 2.2b).
            }
            $this->processing->arrived($document, $actor);
            $made[] = $document;
        }

        return $made;
    }
}
