<?php

declare(strict_types=1);

namespace App\Tests\Controller\EInvoicing;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\Identity\User;
use App\Enum\Document\AnomalyNature;
use App\Enum\Document\DocumentState;
use App\Enum\Document\DocumentType;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Document\DocumentRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Document\Documents;
use App\Service\Document\Processing\PieceProcessing;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Shared\Pdf\PdfRenderer;
use App\Service\Shared\Storage\DossierFiles;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The buyer's side of a received Factur-X (step 6.3g), in Inès' dossier at level G: « Reçues » lists what the
 * platform made available, « Facture reçue » answers 204 to 211 in the order the life cycle allows - 207 and 208
 * with their comment, 210 with its motive, setting the pièce aside, never on a pièce already posted, 211 once
 * paid -, the supplier completes a suspension the next day of the dossier, once; another company's invoice is
 * said by its pièce's controls; a Factur-X deposited by hand is read from its XML and never goes through the
 * platform.
 */
final class EInvoiceReceptionAnswersTest extends WebTestCase
{
    use EInvoicingScenario;

    private const string FIXTURE = '/Fixtures/EInvoicing/FA-2611-0457.xml';
    private const string HTML = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><link rel="stylesheet" href="doc-fonts.css"><link rel="stylesheet" href="doc.css"><link rel="stylesheet" href="doc-print.css"></head><body class="px-docbody"><p>Facture FA-2611-0457 · Scierie du Haut-Forez</p></body></html>';

    public function testTheBuyersStatusesFollowTheLifeCycle(): void
    {
        [$client, $dossier] = $this->school();
        $this->scierie($client, $dossier);
        $document = $this->arrive($client, $dossier, $this->xml());
        $platform = $client->getContainer()->get(EInvoicePlatform::class);
        $base = '/d/'.$dossier->getId().'/documents';

        // « Reçues »: the invoice, unanswered.
        $client->request('GET', $base.'/einvoices/received');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'FA-2611-0457');
        self::assertSelectorTextContains('main', 'Sans réponse');
        self::assertFalse($this->detected($client, $dossier, MissionTaskCheck::EInvoiceAnswered));
        $client->request('GET', $base.'/einvoices/received?todo=1');
        self::assertSelectorTextContains('main', 'FA-2611-0457');

        // « Facture reçue »: its statuses, the buyer's answers the cycle allows (211 not yet).
        $page = $base.'/platform/received/'.$document;
        $crawler = $client->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', '203');
        $options = $crawler->filter('#answer-status option')->each(static fn ($option): string => (string) $option->attr('value'));
        self::assertSame(['', '204', '205', '206', '207', '208', '210'], $options);
        $token = (string) $crawler->filter('form[action$="/status"] input[name="_token"]')->attr('value');

        // 204 through the screen.
        $client->request('POST', $page.'/status', ['_token' => $token, 'status' => '204']);
        self::assertResponseRedirects($page, 303);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Statut 204 Prise en charge envoyé au fournisseur');
        // 211 without a 205 first: refused by the cycle, said on the page.
        $client->request('POST', $page.'/status', ['_token' => $token, 'status' => '211']);
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'REJ_INC');

        $this->within($client, $dossier, function (EInvoice $einvoice) use ($platform, $client): void {
            $ines = $this->ines($client);
            $processing = $client->getContainer()->get(PieceProcessing::class);
            $document = $einvoice->getDocument() ?? throw new \LogicException('Its pièce.');
            self::assertFalse($processing->isReserved($document));
            // 207 says what is disputed; then the pièce's controls no longer stop its posting.
            self::assertSame('REJ_INEX', $platform->answer($einvoice, LifecycleStatus::Disputed, null, ' ', $ines)?->code);
            self::assertNull($platform->answer($einvoice, LifecycleStatus::Disputed, null, 'Port facturé 85,00 € au lieu de 65,00 €', $ines));
            self::assertTrue($platform->isDisputed($einvoice));
            self::assertTrue($processing->isReserved($document));
            foreach ($processing->controls($document) as $control) {
                self::assertFalse($control->blocking, $control->message);
            }
            // 208 asks for documents; the supplier completes it the next day.
            self::assertSame('REJ_INEX', $platform->answer($einvoice, LifecycleStatus::Suspended, null, null, $ines)?->code);
            self::assertNull($platform->answer($einvoice, LifecycleStatus::Suspended, null, 'Bon de livraison signé', $ines));
            self::assertSame(0, $platform->deliverSupplierAnswers($einvoice->getDossier()), 'Not before the next day.');
        });

        $dates = $client->getContainer()->get(DossierDates::class);
        $dates->move($this->fresh($client, $dossier), new \DateTimeImmutable('2026-03-16'), $this->ines($client), new \DateTimeImmutable('2026-12-06 10:00'));
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
        $dates->move($this->fresh($client, $dossier), new \DateTimeImmutable('2026-03-18'), $this->ines($client), new \DateTimeImmutable('2026-12-06 10:01'));
        $client->getContainer()->get(EntityManagerInterface::class)->flush();

        $this->within($client, $dossier, function (EInvoice $einvoice) use ($platform, $client, $dossier): void {
            $ines = $this->ines($client);
            $statuses = $platform->statusesOf($einvoice);
            self::assertSame([200, 201, 202, 203, 204, 207, 208, 209], array_map(static fn (EInvoiceStatus $status): int => $status->getCode()->value, $statuses), 'The 209 once.');
            $completed = $statuses[7];
            self::assertSame('2026-03-16', $completed->getPostedOn()->format('Y-m-d'));
            self::assertSame(StatusEmitter::Supplier, $completed->getEmitter());

            // Posted, the pièce is no longer refused; 211 waits for a payment.
            $document = $einvoice->getDocument() ?? throw new \LogicException('Its pièce.');
            $entry = $this->entry($this->fresh($client, $dossier), 'ACH', '2026-03-12', 'FA-2611-0457', ['607000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40'], true);
            $document->posted($entry);
            $client->getContainer()->get(EntityManagerInterface::class)->flush();
            self::assertSame('REJ_RG', $platform->answer($einvoice, LifecycleStatus::Refused, 'DOUBLON', null, $ines)?->code);
            self::assertNull($platform->answer($einvoice, LifecycleStatus::Approved, null, null, $ines));
            self::assertSame('REJ_RG', $platform->answer($einvoice, LifecycleStatus::PaymentSent, null, null, $ines)?->code);
            foreach ($entry->getLines() as $line) {
                if ('401000' === $line->getAccount()->getNumber()) {
                    $line->letteringSet('A', new \DateTimeImmutable('2026-03-18'));
                }
            }
            $client->getContainer()->get(EntityManagerInterface::class)->flush();
            self::assertNull($platform->answer($einvoice, LifecycleStatus::PaymentSent, null, null, $ines));
            self::assertSame(LifecycleStatus::PaymentSent, $platform->latestOf($einvoice)?->getCode());
        });
        self::assertTrue($this->detected($client, $dossier, MissionTaskCheck::EInvoiceAnswered), 'disputed: the task « répondre aux factures reçues » ticks');
    }

    public function testARefusalCarriesItsMotiveAndSetsThePieceAside(): void
    {
        [$client, $dossier] = $this->school();
        $this->scierie($client, $dossier);
        // Another company's invoice: its buyer is not the dossier.
        $this->arrive($client, $dossier, str_replace(['999412736', 'FA-2611-0457'], ['512904331', 'FA-2611-0458'], $this->xml()));
        $platform = $client->getContainer()->get(EInvoicePlatform::class);

        $this->within($client, $dossier, function (EInvoice $einvoice) use ($platform, $client): void {
            $ines = $this->ines($client);
            $processing = $client->getContainer()->get(PieceProcessing::class);
            $document = $einvoice->getDocument() ?? throw new \LogicException('Its pièce.');
            $messages = array_map(static fn ($control): string => $control->message, array_filter($processing->controls($document), static fn ($control): bool => $control->blocking));
            self::assertContains('Facture d’une autre société : l’acheteur porte le SIREN 512904331, le dossier le SIREN 999412736. À refuser, motif DEST_ERR.', $messages);
            self::assertNotEmpty(array_filter($messages, static fn (string $message): bool => str_contains($message, 'CF-0098')), 'Its order, unknown to the dossier, is said too.');
            $check = $processing->post($document, PieceProposal::fromArray($document->getProposal() ?? []), $ines);
            self::assertFalse($check->posted);
            self::assertSame('Un contrôle de la facture électronique n’est pas satisfait : posez sur la plateforme le statut 207 En litige pour la comptabiliser malgré tout, ou 210 Refusée.', $check->errors['controls'] ?? null);

            self::assertSame('REJ_INEX', $platform->answer($einvoice, LifecycleStatus::Refused, null, null, $ines)?->code, 'No motive.');
            self::assertSame('REJ_INEX', $platform->answer($einvoice, LifecycleStatus::Refused, 'NOT_A_MOTIVE', null, $ines)?->code);
            self::assertNull($platform->answer($einvoice, LifecycleStatus::Refused, 'DEST_ERR', 'Nous ne sommes pas la société facturée', $ines));
            self::assertSame(DocumentState::Discarded, $document->getState());
            $anomaly = $document->getAnomalies()[0];
            self::assertSame(AnomalyNature::Other, $anomaly->nature);
            self::assertStringContainsString('motif DEST_ERR : Erreur de destinataire : Nous ne sommes pas la société facturée', $anomaly->comment);
            // Final: nothing follows a refusal.
            self::assertSame('REJ_INC', $platform->answer($einvoice, LifecycleStatus::Approved, null, null, $ines)?->code);
        });
        $client->request('GET', '/d/'.$dossier->getId().'/documents/einvoices/received');
        self::assertSelectorTextContains('main', '210');
    }

    public function testAFacturXDepositedByHandIsReadFromItsXmlAndNeverReceived(): void
    {
        [$client, $dossier] = $this->school();
        $this->scierie($client, $dossier);
        $renderer = $client->getContainer()->get(PdfRenderer::class);
        $url = '/d/'.$dossier->getId().'/documents/new';
        $crawler = $client->request('GET', $url);
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');

        // A Factur-X whose XML is not one: refused whole.
        $client->request('POST', $url, ['_token' => $token, 'type' => 'purchase_invoice'], ['file' => $this->file($renderer->facturXFromHtml(self::HTML, '<?xml version="1.0"?><x/>'), 'faux.pdf')]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Ce PDF porte une Factur-X dont le XML n’est pas conforme');

        // A plain PDF: an ordinary pièce.
        $client->request('POST', $url, ['_token' => $token, 'type' => 'purchase_invoice'], ['file' => $this->file($renderer->render(self::HTML), 'scan.pdf')]);
        self::assertResponseStatusCodeSame(303);

        // The Factur-X the generator makes: its data read from its XML, the type left to it.
        $client->request('POST', $url, ['_token' => $token, 'type' => 'letter'], ['file' => $this->file($renderer->facturXFromHtml(self::HTML, $this->xml()), 'FA-2611-0457.pdf')]);
        self::assertResponseStatusCodeSame(303);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Factur-X FA-2611-0457.pdf déposée');
        self::assertSelectorTextContains('main', 'Déposée à la main');

        $platform = $client->getContainer()->get(EInvoicePlatform::class);
        $client->getContainer()->get(DossierContext::class)->within($dossier, function () use ($client, $dossier, $platform): void {
            $pieces = $client->getContainer()->get(DocumentRepository::class)->findByDossier($dossier);
            self::assertCount(2, $pieces);
            $facturX = array_values(array_filter($pieces, static fn (Document $piece): bool => $piece->isEInvoice()))[0];
            self::assertSame(DocumentType::PurchaseInvoice, $facturX->getType(), 'Its type is its XML’s.');
            self::assertSame('FA-2611-0457', $facturX->getNumber());
            self::assertSame('F0001', $facturX->getThirdParty()?->getCode());
            self::assertSame(324840, $facturX->getTotalIncludingTax()?->cents);
            self::assertFalse($facturX->isGenerated());
            self::assertNull($platform->ofDocument($facturX));
            $controls = array_map(static fn ($control): string => $control->message, $client->getContainer()->get(PieceProcessing::class)->controls($facturX));
            self::assertContains('Acheteur : le SIREN du dossier (999412736)', $controls);
        });
        self::assertSame(0, $platform->receiveDue($dossier, new \DateTimeImmutable('2026-12-06 10:00')), 'Never through the platform.');
        $client->getContainer()->get(DossierDates::class)->move($this->fresh($client, $dossier), new \DateTimeImmutable('2026-03-20'), $this->ines($client), new \DateTimeImmutable('2026-12-06 10:05'));
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame(0, $this->rows($client, $dossier, EInvoice::class));
    }

    /** The reference Factur-X of the Scierie to the dossier (FA-2611-0457, CF-0098). */
    private function xml(): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2).self::FIXTURE);
    }

    /** F0001 identified by its SIREN and VAT number, as the generator needs it. */
    private function scierie(KernelBrowser $client, Dossier $dossier): void
    {
        $container = $client->getContainer();
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): void {
            $scierie = $container->get(ThirdPartyRepository::class)->findOneByCode($dossier, 'F0001') ?? throw new \LogicException('F0001');
            $scierie->identify('512904337', 'FR41512904337');
            $container->get(EntityManagerInterface::class)->flush();
        });
    }

    /** A Factur-X the generator made, arrived on 12/03 and received by the platform (203); the pièce's id. */
    private function arrive(KernelBrowser $client, Dossier $dossier, string $xml): int
    {
        $container = $client->getContainer();
        $id = $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier, $xml): int {
            $entityManager = $container->get(EntityManagerInterface::class);
            $key = $container->get(DossierFiles::class)->storeContents((int) $dossier->getId(), Documents::CATEGORY, 'pdf', '%PDF-1.7 test');
            $document = new Document($dossier, DocumentType::PurchaseInvoice, $key, 'FA-2611-0457.pdf', 'application/pdf', new \DateTimeImmutable('2026-03-12'), null);
            $document->carryEInvoice($xml);
            $container->get(Documents::class)->readEInvoice($document);
            $document->generatedFrom(['format' => 'facturx']);
            $entityManager->persist($document);
            $entityManager->flush();
            $container->get(PieceProcessing::class)->arrived($document, 'test');
            $entityManager->flush();

            return (int) $document->getId();
        });
        self::assertSame(1, $container->get(EInvoicePlatform::class)->receiveDue($dossier, new \DateTimeImmutable('2026-12-06 09:00')));

        return $id;
    }

    /** @param callable(EInvoice): void $work the dossier's only received invoice, read again */
    private function within(KernelBrowser $client, Dossier $dossier, callable $work): void
    {
        $container = $client->getContainer();
        $container->get(EntityManagerInterface::class)->clear();
        $dossier = $this->fresh($client, $dossier);
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier, $work): void {
            $einvoices = $container->get(\App\Repository\EInvoicing\EInvoiceRepository::class)->findReceivedOf($dossier);
            self::assertCount(1, $einvoices);
            $work($einvoices[0]);
        });
    }

    private function fresh(KernelBrowser $client, Dossier $dossier): Dossier
    {
        return $client->getContainer()->get(EntityManagerInterface::class)->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('The dossier.');
    }

    private function ines(KernelBrowser $client): User
    {
        $ines = $this->account($client, 'ines.morel');
        \assert($ines instanceof User);

        return $ines;
    }

    private function file(string $bytes, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'piece');
        \assert(\is_string($path));
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }
}
