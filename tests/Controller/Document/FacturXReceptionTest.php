<?php

declare(strict_types=1);

namespace App\Tests\Controller\Document;

use App\Entity\Audit\AuditEvent;
use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\Identity\User;
use App\Entity\ThirdParty\PaymentTerms;
use App\Enum\Audit\AuditAction;
use App\Enum\Document\SlipPlace;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DossierKind;
use App\Enum\EInvoicing\EInvoiceDirection;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;
use App\Enum\ThirdParty\PaymentMethod;
use App\Enum\ThirdParty\PaymentTermKind;
use App\Repository\Document\DocumentRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Document\Documents;
use App\Service\Document\Preparation\PiecePreparation;
use App\Service\Document\Preparation\SlippedErrors;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The reception of a supplier's Factur-X (step 6.3f), on prof.durand's template: the generator makes
 * the pièce in Factur-X - its XML carried, its read data the XML's, its carriage proposed on a line of
 * its own -, the sheet shows « Données de la facture électronique » and keeps them whatever is typed,
 * the preparation slips errors into the proposal only and refuses a doublon; then in a student's copy
 * the platform makes it available on its day of arrival with 200 to 203, once, and never in the
 * template.
 */
final class FacturXReceptionTest extends WebTestCase
{
    use BuildsLedger;
    use SignsIn;

    public function testAFacturXIsGeneratedReadFromItsXmlAndReceivedOnItsDayOfArrival(): void
    {
        [$client, $template, $durand] = $this->template();
        $container = $client->getContainer();
        $url = '/teacher/documents/generator/'.$template->getId();

        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#format option[value="facturx"]');
        self::assertSelectorExists('#line_unit_0 option[value="m³"]');

        // The preview shows its XML beside its PDF.
        $crawler = $client->request('GET', $url.'?'.http_build_query($this->fa0457()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.px-viewer__bar .px-badge', 'Factur-X');
        self::assertStringContainsString('<ram:ID>FA-2603-0457</ram:ID>', $crawler->filter('.px-viewer__xml')->text());
        // What the platform would reject is not offered.
        $client->request('GET', $url.'?'.http_build_query($this->fa0457() + ['faults' => ['duplicate']]));
        self::assertResponseStatusCodeSame(422);

        $token = (string) $crawler->filter('button[name="_token"]')->attr('value');
        $client->request('POST', $url, ['_token' => $token] + $this->fa0457());
        self::assertResponseStatusCodeSame(303);
        $document = $this->piece($client, $template);
        self::assertTrue($document->isEInvoice());
        self::assertSame('FA-2603-0457', CiiInvoiceReader::read((string) $document->getEinvoiceXml())->number);
        self::assertSame('F0001', $document->getThirdParty()?->getCode(), 'Found by its SIREN.');
        self::assertSame('CF-0098', $document->getOrderReference());
        self::assertSame('2026-04-11', $document->getDueDate()?->format('Y-m-d'));
        self::assertSame([['rate' => '20', 'base' => 270700, 'vat' => 54140]], array_map(static fn ($line): array => $line->toArray(), $document->getVatLines()));
        self::assertSame(324840, $document->getTotalIncludingTax()?->cents);
        $proposal = PieceProposal::fromArray($document->getProposal() ?? []);
        self::assertSame([[262200, 0], [8500, 0], [54140, 0], [0, 324840]], array_map(static fn ($line): array => [$line->debit, $line->credit], $proposal->lines), 'The carriage on a line of its own.');
        self::assertSame('', $proposal->lines[1]->account, 'Its account left to the student.');
        $platform = $container->get(EInvoicePlatform::class);
        self::assertNull($platform->ofDocument($document), 'A template only prepares it: nothing arrives there.');
        self::assertSame(0, $platform->receiveDue($template, new \DateTimeImmutable('2026-12-06 10:00')));

        // The sheet: the electronic invoice's data, its XML beside its PDF; what is typed is not read.
        $sheet = '/d/'.$template->getId().'/documents/'.$document->getId();
        $crawler = $client->request('GET', $sheet);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.px-card', 'Données de la facture électronique');
        self::assertSelectorExists('.px-viewer__tab');
        self::assertSelectorNotExists('#totalIncludingTax');
        self::assertStringContainsString('Port', $crawler->filter('.px-card')->first()->text());
        $client->request('POST', $sheet, ['_token' => $this->token($crawler), 'number' => 'FORGED', 'totalIncludingTax' => '100']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('FA-2603-0457', $this->piece($client, $template)->getNumber());

        // The preparation: errors in the proposal only, no doublon.
        $client->request('GET', $sheet.'/prepare');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.px-alert', 'Factur-X');
        self::assertSelectorNotExists('button[value="duplicate"]');
        $container->get(DossierContext::class)->within($template, function () use ($client, $template): void {
            $preparation = $client->getContainer()->get(PiecePreparation::class);
            $piece = $this->piece($client, $template);
            $durand = $this->durand($client);
            self::assertSame(PiecePreparation::EINVOICE_REFUSAL, $preparation->slip($piece, SlippedErrors::TOTAL_INCLUDING_TAX, SlipPlace::Reading, '328440', $durand));
            self::assertNotNull($preparation->duplicate($piece, $durand));
            self::assertNull($preparation->slip($piece, SlippedErrors::TOTAL_INCLUDING_TAX, SlipPlace::Proposal, '328440', $durand));
            $client->getContainer()->get(EntityManagerInterface::class)->flush();
        });

        // In a student's copy, it arrives on its day with 200 to 203 - once.
        $container->get(DossierContext::class)->within($template, function () use ($client, $template): void {
            $client->getContainer()->get(Documents::class)->scheduleArrival($this->piece($client, $template), new \DateTimeImmutable('2026-03-20'), $this->durand($client));
            $client->getContainer()->get(EntityManagerInterface::class)->flush();
        });
        $entityManager = $container->get(EntityManagerInterface::class);
        $durand = $this->durand($client);
        $template = $entityManager->find(Dossier::class, $template->getId()) ?? throw new \LogicException('The template.');
        $student = new Dossier(DossierKind::Student, $template->getCompany(), new \DateTimeImmutable('2026-03-15'), $this->account($client, 'ines.morel'), null, new \DateTimeImmutable('2026-12-06 10:00'), $durand);
        $entityManager->persist($student);
        $entityManager->flush();
        $container->get(DossierCopier::class)->copy($template, $student, CopyKind::Template);
        self::assertSame(0, $platform->receiveDue($student, new \DateTimeImmutable('2026-12-06 10:00')), 'Not arrived yet.');
        $container->get(DossierDates::class)->move($student, new \DateTimeImmutable('2026-03-20'), $durand, new \DateTimeImmutable('2026-12-06 10:05'));
        $entityManager->flush();
        self::assertSame(0, $platform->receiveDue($student, new \DateTimeImmutable('2026-12-06 10:06')), 'Once.');

        $container->get(DossierContext::class)->within($student, function () use ($client, $student, $platform): void {
            $piece = $this->piece($client, $student);
            $einvoice = $platform->ofDocument($piece);
            self::assertInstanceOf(EInvoice::class, $einvoice);
            self::assertSame(EInvoiceDirection::Received, $einvoice->getDirection());
            self::assertSame('FA-2603-0457', $einvoice->getNumber());
            self::assertSame('FX-2026-000001', $einvoice->getFlowNumber());
            self::assertSame($piece->getFileKey(), $einvoice->getPdfKey(), 'Its Factur-X is the pièce’s file.');
            self::assertSame($piece->getEinvoiceXml(), $einvoice->getXml());
            $statuses = $platform->statusesOf($einvoice);
            self::assertSame([LifecycleStatus::Deposited, LifecycleStatus::Issued, LifecycleStatus::Received, LifecycleStatus::MadeAvailable], array_map(static fn ($status): LifecycleStatus => $status->getCode(), $statuses));
            foreach ($statuses as $status) {
                self::assertSame('2026-03-20', $status->getPostedOn()->format('Y-m-d'));
                self::assertSame(StatusEmitter::Platform, $status->getEmitter());
            }
            self::assertSame('F0001', $piece->getThirdParty()?->getCode(), 'Its supplier found again in the copy.');
        });
        self::assertSame(1, $entityManager->getRepository(AuditEvent::class)->count(['action' => AuditAction::EInvoiceReceived, 'subjectId' => (string) $student->getId()]));
    }

    public function testAnUnknownSupplierIsSaidAndAVatNumberFindsOne(): void
    {
        [$client, $template] = $this->template();
        $container = $client->getContainer();
        $xml = (string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/EInvoicing/FA-2611-0457.xml');

        $container->get(DossierContext::class)->within($template, function () use ($container, $template, $xml): void {
            $documents = $container->get(Documents::class);
            self::assertSame('F0001', $documents->sellerOf($template, '512904337', null)?->getCode());
            self::assertSame('F0001', $documents->sellerOf($template, '000000000', 'FR41512904337')?->getCode(), 'Then by its VAT number.');
            self::assertNull($documents->sellerOf($template, '000000000', 'FR00000000000'));
            $reading = \App\Service\Document\EInvoiceReading::of(str_replace('512904337', '512904338', $xml));
            self::assertSame(8500, $reading->charges[0]->amount->cents);
            self::assertSame(['20' => 8500], array_map(static fn ($money): int => $money->cents, $reading->chargesByRate()));
        });
    }

    /** @return array<string, string> FA-2603-0457 of the Scierie in Factur-X: the reference invoice, in March */
    private function fa0457(): array
    {
        return [
            'format' => 'facturx',
            'supplier' => 'F0001',
            'number' => 'FA-2603-0457',
            'date' => '2026-03-12',
            'orderReference' => 'CF-0098',
            'deliveryDate' => '2026-03-10',
            'shipping' => '8500',
            'line_designation_0' => 'Chêne avivé 27 mm, qualité menuiserie',
            'line_unit_0' => 'm³',
            'line_quantity_0' => '2,40',
            'line_price_0' => '115000',
            'line_discount_0' => '5',
            'line_rate_0' => '20',
        ];
    }

    /** @return array{KernelBrowser, Dossier, User} prof.durand signed in, his template with the Scierie identified (SIREN, VAT number, France, cheque) */
    private function template(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'ines.morel');
        $this->signOut($client);
        $this->submitLogin($client, 'prof.durand');
        $durand = $this->account($client, 'prof.durand');
        \assert($durand instanceof User);
        $template = $this->savedDossier(DossierKind::Template, $durand);
        $this->installPlan($template);
        $this->prepareLedger($template);
        $scierie = $client->getContainer()->get(ThirdPartyRepository::class)->findOneByCode($template, 'F0001') ?? throw new \LogicException('F0001');
        $scierie->identify('512904337', 'FR41512904337');
        $scierie->locate('ZA des Granges', null, '42600', 'Montbrison', 'FR', null, null, null);
        $scierie->settle(new PaymentTerms(PaymentTermKind::Net, 30), PaymentMethod::Cheque, null);
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
        $client->getContainer()->get(DossierContext::class)->leave();

        return [$client, $template, $durand];
    }

    private function piece(KernelBrowser $client, Dossier $dossier): Document
    {
        $client->getContainer()->get(EntityManagerInterface::class)->clear();
        $documents = $client->getContainer()->get(DossierContext::class)->within($dossier, static fn (): array => $client->getContainer()->get(DocumentRepository::class)->findByDossier($dossier));
        self::assertCount(1, $documents);

        return $documents[0];
    }

    private function durand(KernelBrowser $client): User
    {
        $durand = $this->account($client, 'prof.durand');
        \assert($durand instanceof User);

        return $durand;
    }

    private function token(\Symfony\Component\DomCrawler\Crawler $crawler): string
    {
        return (string) $crawler->filter('#document-reading input[name="_token"]')->attr('value');
    }
}
