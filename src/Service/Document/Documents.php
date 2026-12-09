<?php

declare(strict_types=1);

namespace App\Service\Document;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Audit\AuditAction;
use App\Enum\Document\DocumentType;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Document\Generator\PrintedInvoice;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\Cii\CiiReadRefused;
use App\Service\EInvoicing\FacturXChecks;
use App\Service\EInvoicing\FacturXReader;
use App\Service\Shared\Storage\DossierFiles;
use App\Service\Shared\Storage\UploadPolicy;
use App\Service\Shared\Storage\UploadRefusal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The one door of a dossier's pièces (lot 2, step 2.1): a deposit (a PDF or a picture, stored by
 * DossierFiles, arriving « à traiter » on the dossier's date), a pièce the generator made (step
 * 2.1b: its PDF, its read data = what it prints) and the read data typed by hand, checked by
 * DocumentReadRules. Every gesture goes to the dossier's trail; the caller flushes. A pièce that is a
 * Factur-X (step 6.3f) carries its XML, and its read data are the XML's (EInvoiceReading): never typed.
 * Read inside the dossier's context.
 */
final readonly class Documents
{
    /** Where a pièce's file lives under its dossier's prefix. */
    public const string CATEGORY = 'pieces';

    public function __construct(
        private DossierFiles $files,
        private ThirdPartyRepository $thirdParties,
        private AuditTrail $trail,
        private EntityManagerInterface $entityManager,
        private FacturXReader $facturX,
        private FacturXChecks $checks,
    ) {
    }

    /** What a pièce may be: a PDF or a picture. */
    public static function policy(): UploadPolicy
    {
        return UploadPolicy::platform()->restrictTo('pdf', 'jpg', 'jpeg', 'png', 'webp');
    }

    /**
     * A PDF that is a Factur-X (step 6.3g: an invoice of another dossier, or found elsewhere) is read: its XML must
     * pass the Factur-X schema and be read by CiiInvoiceReader, or the deposit is refused with the reason; its read
     * data are then the XML's, its nature too. It did not go through the platform: it never receives a status
     * (DocumentRepository::findEInvoicesToReceive() leaves out what the generator did not make), and the rules of the
     * norm it fails are among its controls (PieceProcessing).
     *
     * @throws UploadRefusal
     */
    public function deposit(Dossier $dossier, UploadedFile $file, DocumentType $type, User $actor): Document
    {
        self::policy()->check($file);
        $mediaType = (string) $file->getMimeType();
        $xml = 'application/pdf' === $mediaType ? $this->facturXOf((string) file_get_contents($file->getPathname())) : null;
        $key = $this->files->storeUpload((int) $dossier->getId(), self::CATEGORY, $file, self::policy());
        $name = mb_substr(trim($file->getClientOriginalName()), 0, 255);
        $document = new Document($dossier, $type, $key, $name, $mediaType, $dossier->getDossierDate(), $actor);
        if (null !== $xml) {
            $document->carryEInvoice($xml);
            $type = $this->readEInvoice($document)->type;
        }
        $this->entityManager->persist($document);
        $this->trail->inDossier($dossier, AuditAction::DocumentDeposited, $actor, \sprintf('%s déposée%s : %s.', $type->label(), null === $xml ? '' : ' (Factur-X)', $name), ['type' => $type->value, 'file' => $name]);

        return $document;
    }

    /**
     * The XML of a PDF that is a Factur-X, checked; null for a PDF that is not one.
     *
     * @throws UploadRefusal when it is one the platform could not read
     */
    private function facturXOf(string $pdf): ?string
    {
        try {
            $xml = $this->facturX->extract($pdf);
        } catch (CiiReadRefused) {
            return null;
        }
        $errors = $this->checks->schemaErrors($xml);
        if ([] !== $errors) {
            throw new UploadRefusal(\sprintf('Ce PDF porte une Factur-X dont le XML n’est pas conforme au format Factur-X EN 16931 : %s', $errors[0]));
        }
        try {
            CiiInvoiceReader::read($xml);
        } catch (CiiReadRefused $refused) {
            throw new UploadRefusal('Ce PDF porte une Factur-X que Peyra ne lit pas : '.$refused->getMessage());
        }

        return $xml;
    }

    /**
     * A pièce the generator printed (InvoiceGenerator: a purchase invoice, a supplier's credit note
     * or a till receipt), arriving « à traiter » on the
     * dossier's date with what it prints as its read data, and the operation it was made from.
     *
     * A Factur-X (step 6.3f) carries its XML, and reads it.
     *
     * @param array<string, mixed> $generation
     */
    public function generated(Dossier $dossier, string $pdf, string $fileName, ThirdParty $supplier, PrintedInvoice $printed, array $generation, User|string $actor, ?string $xml = null): Document
    {
        $key = $this->files->storeContents((int) $dossier->getId(), self::CATEGORY, 'pdf', $pdf);
        $document = new Document($dossier, $printed->type, $key, mb_substr($fileName, 0, 255), 'application/pdf', $dossier->getDossierDate(), $actor instanceof User ? $actor : null);
        if (null === $xml) {
            $document->read($printed->type, $supplier, $printed->number, $printed->date, $printed->dueDate, $printed->orderReference, $printed->vatLines, $printed->totalExcludingTax, $printed->totalVat, $printed->totalIncludingTax);
        } else {
            $document->carryEInvoice($xml);
            $this->readEInvoice($document);
        }
        $document->generatedFrom($generation);
        $this->entityManager->persist($document);
        $this->trail->inDossier($dossier, AuditAction::DocumentGenerated, $actor, \sprintf('Pièce générée (%s) : %s, %s.', mb_lcfirst($printed->type->label()), $supplier->getName(), $fileName), ['file' => $fileName, 'supplier' => $supplier->getCode()]);

        return $document;
    }

    /**
     * A Factur-X's read data from its XML (step 6.3f): its nature, number, dates, order, VAT lines and totals,
     * and its supplier - the dossier's third party of the seller's SIREN, else of its VAT number, else none
     * (the pièce then says who the seller is).
     */
    public function readEInvoice(Document $document): EInvoiceReading
    {
        $xml = $document->getEinvoiceXml();
        if (null === $xml) {
            throw new \LogicException('Only a Factur-X pièce reads its XML.');
        }
        $reading = EInvoiceReading::of($xml);
        $invoice = $reading->invoice;
        $document->read(
            $reading->type,
            $this->sellerOf($document->getDossier(), $invoice->seller->siren, $invoice->seller->vatNumber),
            '' === $invoice->number ? null : $invoice->number,
            $invoice->issueDate,
            $invoice->dueDate,
            $invoice->buyerOrderReference,
            $reading->vatLines,
            $invoice->totals->taxBasisTotal,
            $invoice->totals->taxTotal,
            $invoice->totals->grandTotal,
        );

        return $reading;
    }

    /** The dossier's third party of a seller: by SIREN, then by VAT number. */
    public function sellerOf(Dossier $dossier, ?string $siren, ?string $vatNumber): ?ThirdParty
    {
        $byVat = null;
        foreach ($this->thirdParties->findByDossier($dossier) as $party) {
            if (null !== $siren && '' !== $siren && $party->getSiren() === $siren) {
                return $party;
            }
            if (null === $byVat && null !== $vatNumber && '' !== $vatNumber && $party->getVatNumber() === $vatNumber) {
                $byVat = $party;
            }
        }

        return $byVat;
    }

    /**
     * A bank statement the teacher generated, on its bank's paper (review 2.12a): a pièce
     * « Relevé bancaire » arriving « à traiter » on the dossier's date, without read data - the
     * statement itself is imported apart. The caller flushes.
     */
    public function statement(Dossier $dossier, string $pdf, string $fileName, ?User $actor): Document
    {
        $key = $this->files->storeContents((int) $dossier->getId(), self::CATEGORY, 'pdf', $pdf);
        $document = new Document($dossier, DocumentType::BankStatement, $key, mb_substr($fileName, 0, 255), 'application/pdf', $dossier->getDossierDate(), $actor);
        $this->entityManager->persist($document);
        $this->trail->inDossier($dossier, AuditAction::DocumentGenerated, $actor ?? 'Peyra', \sprintf('Pièce générée (relevé bancaire) : %s.', $fileName), ['file' => $fileName]);

        return $document;
    }

    /**
     * The same pièce arriving a second time (a « doublon » the teacher slips in, step 2.2b): a copy
     * of its file under a key of its own, its nature and name, the day it arrived, what the
     * generator made it from; its read data are left to the caller. The caller flushes.
     */
    public function secondArrival(Document $first, User $actor): Document
    {
        $dossier = $first->getDossier();
        $extension = pathinfo($first->getFileKey(), \PATHINFO_EXTENSION);
        $key = $this->files->storeContents((int) $dossier->getId(), self::CATEGORY, '' === $extension ? 'pdf' : $extension, $this->files->read((int) $dossier->getId(), $first->getFileKey()));
        $second = new Document($dossier, $first->getType(), $key, $first->getFileName(), $first->getMediaType(), $first->getReceivedOn(), $actor);
        $generation = $first->getGeneration();
        if (null !== $generation) {
            $second->generatedFrom(['copy' => 2] + $generation);
        }
        $second->markDuplicateOf($first);
        $this->entityManager->persist($second);

        return $second;
    }

    /**
     * A template's pièce sent to a student's dossier during a mission (step 2.10, PieceDispatches):
     * its file (`$bytes`, read from the template) under a key of the target, arriving « à traiter » on
     * the target's date, with its read data - the third party found again by its code, none when the
     * target lacks it -, its proposal, what the generator made it from and what the teacher slipped in
     * (the answer key names third parties by code). Read inside the target's context; the caller
     * flushes.
     */
    public function sentCopy(Document $source, string $bytes, Dossier $target, User $actor): Document
    {
        $extension = pathinfo($source->getFileKey(), \PATHINFO_EXTENSION);
        $key = $this->files->storeContents((int) $target->getId(), self::CATEGORY, '' === $extension ? 'pdf' : $extension, $bytes);
        $copy = new Document($target, $source->getType(), $key, $source->getFileName(), $source->getMediaType(), $target->getDossierDate(), $actor);
        $code = $source->getThirdParty()?->getCode();
        $copy->read(
            $source->getType(),
            null === $code ? null : $this->thirdParties->findOneByCode($target, $code),
            $source->getNumber(),
            $source->getDocumentDate(),
            $source->getDueDate(),
            $source->getOrderReference(),
            $source->getVatLines(),
            $source->getTotalExcludingTax(),
            $source->getTotalVat(),
            $source->getTotalIncludingTax(),
        );
        $generation = $source->getGeneration();
        if (null !== $generation) {
            $copy->generatedFrom($generation);
        }
        $proposal = $source->getProposal();
        if (null !== $proposal) {
            $copy->propose($proposal);
        }
        $copy->keepAnswerKey($source->getAnswerKey());
        $xml = $source->getEinvoiceXml();
        if (null !== $xml) {
            $copy->carryEInvoice($xml);
        }
        $this->entityManager->persist($copy);
        $this->trail->inDossier($target, AuditAction::DocumentSent, $actor, \sprintf('Pièce reçue de l’enseignant : %s.', $source->getNumber() ?? $source->getFileName()), ['file' => $source->getFileName()]);

        return $copy;
    }

    /**
     * A pièce the generator made in a template for a mission Claude wrote, taken back when `mission_update` replaces that
     * mission before it was ever given (BuiltMissions, step 10.16b): only a generated pièce nobody processed. Its
     * e-invoice goes with it (cascade); its file is the caller's to delete once the removal is written - the key is
     * answered. The caller flushes.
     */
    public function withdrawGenerated(Document $piece, User $actor, string $why): string
    {
        if (null === $piece->getGeneration() || !$piece->getState()->isOpen()) {
            throw new \LogicException(\sprintf('Pièce n° %d : seule une pièce générée et encore à traiter se retire.', $piece->getId() ?? 0));
        }
        $this->entityManager->remove($piece);
        $this->trail->inDossier($piece->getDossier(), AuditAction::DocumentWithdrawn, $actor, \sprintf('Pièce %s retirée : %s', $piece->getNumber() ?? $piece->getFileName(), $why), ['document' => $piece->getId()]);

        return $piece->getFileKey();
    }

    /**
     * Checks the read data and writes them; false (the reading's errors set) when refused.
     */
    public function saveReading(Document $document, DocumentReading $reading, User $actor): bool
    {
        if (!$document->getState()->isOpen()) {
            throw new \LogicException('A posted or discarded pièce keeps its read data.');
        }
        if ($document->isEInvoice()) {
            throw new \LogicException('A Factur-X keeps the read data of its XML.');
        }
        $dossier = $document->getDossier();
        $known = [];
        foreach ($this->thirdParties->findByDossier($dossier) as $thirdParty) {
            $known[(int) $thirdParty->getId()] = $thirdParty;
        }
        $facts = DocumentReadRules::check($reading, static fn (int $id): bool => isset($known[$id]));
        if (null === $facts) {
            return false;
        }
        $document->read(
            $facts->type,
            null === $facts->thirdPartyId ? null : $known[$facts->thirdPartyId],
            $facts->number,
            $facts->date,
            $facts->dueDate,
            $facts->orderReference,
            $facts->vatLines,
            $facts->totalExcludingTax,
            $facts->totalVat,
            $facts->totalIncludingTax,
        );
        $this->trail->inDossier($dossier, AuditAction::DocumentReadingChanged, $actor, \sprintf('Données lues de la pièce %s enregistrées.', $facts->number ?? $document->getFileName()), ['document' => $document->getId()]);

        return true;
    }

    /**
     * The dossier's date a template's open pièce arrives on (a mission's « Pièces », step 2.9a): a
     * student's copy shows it once its date has come (DocumentRepository). The caller flushes.
     */
    public function scheduleArrival(Document $document, \DateTimeImmutable $on, User|string $actor): void
    {
        $dossier = $document->getDossier();
        if (!$dossier->isTemplate() || !$document->getState()->isOpen()) {
            throw new \LogicException('Only an open pièce of a template is given its arrival.');
        }
        $document->arriveOn($on);
        $this->trail->inDossier($dossier, AuditAction::DocumentArrivalScheduled, $actor, \sprintf('La pièce %s arrive le %s.', $document->getNumber() ?? $document->getFileName(), $on->format('d/m/Y')), ['document' => $document->getId(), 'on' => $on->format('Y-m-d')]);
    }
}
