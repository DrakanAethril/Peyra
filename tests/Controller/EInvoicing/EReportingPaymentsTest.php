<?php

declare(strict_types=1);

namespace App\Tests\Controller\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Entity\Sales\SalesDocument;
use App\Enum\Banking\PaymentDirection;
use App\Enum\Dossier\DossierKind;
use App\Enum\Tax\VatRegime;
use App\Enum\ThirdParty\PaymentMethod;
use App\Service\Banking\Payment\PaymentRequest;
use App\Service\Banking\Payment\Payments;
use App\Service\Dossier\ClassDossiers;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\EReporting\ClassEReporting;
use App\Service\EInvoicing\EReporting\ClassEReportingRow;
use App\Service\Identity\SchoolClasses;
use App\Service\Shared\Money;
use App\Service\Tax\Vat\VatReturns;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The e-reporting of payments and the class's view of it (step 6.3i): a private customer's invoice whose VAT is due
 * on receipt (1 000,00 HT at 20 %, 1 200,00 TTC) paid 500,00 on 15/03 - March's payments, due on 10/04 -, stopped
 * before the month's end, filed 300 after it; the class's column and the teacher's comparison with the documents
 * once a second payment of March is recorded; the student never reaches either; a dossier that opted for the
 * debits transmits no payment.
 */
final class EReportingPaymentsTest extends WebTestCase
{
    use EInvoicingScenario;

    public function testPaymentsFiledThenComparedByTheTeacher(): void
    {
        [$client, $dossier, $ines] = $this->school();
        $this->customer($client, $dossier, null, individual: true);
        $this->enterEReporting($client, $dossier);
        $this->validatedInvoice($client, $dossier, onReceipts: true);
        $this->postEntry($client);
        $this->pay($client, $dossier, '2026-03-15', 50_000);
        $base = '/d/'.$dossier->getId().'/documents/einvoices/ereporting';

        $client->request('GET', $base);
        self::assertResponseIsSuccessful();
        $payments = $client->getCrawler()->filter('table')->eq(1);
        self::assertStringContainsString('mars 2026', $payments->text());
        self::assertStringContainsString('10/04/2026', $payments->text());
        self::assertStringContainsString('En cours', $payments->text());

        $client->click($client->getCrawler()->filter('table')->eq(1)->selectLink('mars 2026')->link());
        self::assertResponseIsSuccessful();
        self::assertSame($base.'/payments/2026-03-01', $client->getRequest()->getPathInfo());
        $table = self::flat($client->getCrawler()->filter('table')->eq(0)->text());
        self::assertStringContainsString('15/03/2026', $table);
        self::assertStringContainsString('500,00', $table);
        self::assertStringContainsString('FV-2026-0001', $table);
        self::assertSelectorTextContains('body', 'TVA sur les encaissements d’un client particulier'); // level G
        self::assertSelectorNotExists('#ereporting-draft');

        // Before the month's end: G stops, nothing kept.
        $client->click($client->getCrawler()->selectLink('Déposer sur la plateforme')->link());
        self::assertSelectorTextContains('.px-portal', 'Données de paiement');
        $client->submit($client->getCrawler()->filter('form.px-confirmbar')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.px-portal__faults', 'REJ_PER');
        self::assertSame(0, $this->rows($client, $dossier, EReportingFiling::class));

        // On 02/04: 300, on time; the payments never reach a transmission of transactions.
        $this->moveTo($client, $dossier, $ines, '2026-04-02');
        $client->request('GET', $base.'/payments/2026-03-01/filing');
        $client->submit($client->getCrawler()->filter('form.px-confirmbar')->form());
        self::assertResponseRedirects($base.'/filings/ER-2026-000001');
        $client->followRedirect();
        self::assertSelectorTextContains('.px-alert', '300 Déposée : données de paiement du 01/03/2026 au 31/03/2026');
        self::assertSelectorNotExists('a:contains("Comparer aux documents")');
        $client->request('GET', $base.'/transactions/2026-03-11');
        self::assertStringNotContainsString('500,00', self::flat($client->getCrawler()->filter('main')->text()));

        // A second payment of March, recorded after the transmission.
        $this->pay($client, $dossier, '2026-03-20', 20_000);
        $client->request('GET', $base.'/filings/ER-2026-000001/comparison');
        self::assertResponseStatusCodeSame(404, 'The comparison is the teacher’s.');
        $class = $this->teach($client);
        $client->request('GET', '/teacher/classes/'.$class.'/tax-filings');
        self::assertResponseStatusCodeSame(404);

        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');
        $client->request('GET', '/teacher/classes/'.$class.'/tax-filings');
        self::assertResponseIsSuccessful();
        $row = self::flat($client->getCrawler()->filter('table')->last()->filter('tbody tr')->text());
        self::assertStringContainsString('Morel Inès', $row);
        self::assertStringContainsString('1 déposée', $row);
        self::assertStringContainsString('ER-2026-000001', $row);
        self::assertStringContainsString('en retard', $row, 'The 3rd decade of March, due on 10/04, is not; the 2nd, due on 30/03, is.');
        $client->click($client->getCrawler()->selectLink('ER-2026-000001')->link());
        self::assertResponseIsSuccessful();
        $rows = $client->getCrawler()->filter('table tbody tr');
        self::assertCount(2, $rows);
        self::assertStringContainsString('Encaissé le 15/03/2026 · 20 %', $rows->eq(0)->text());
        self::assertStringNotContainsString('Non déposée', $rows->eq(0)->text());
        self::assertStringContainsString('Encaissé le 20/03/2026 · 20 %', $rows->eq(1)->text());
        self::assertStringContainsString('Non déposée', $rows->eq(1)->text());
        self::assertSelectorTextContains('main', '1 ligne diffère');

        // Step 15.2: as many queries for one dossier as for three, and the same figures.
        $container = $client->getContainer();
        $ids = [$dossier->getId()];
        foreach (['Menuiserie Lucas', 'Menuiserie Manon'] as $name) {
            $other = $this->savedDossier(DossierKind::Template, null, null, $name);
            $this->enterEReporting($client, $other);
            $ids[] = $other->getId();
        }
        /** @var DebugDataHolder $holder */
        $holder = $container->get('doctrine.debug_data_holder');
        $counts = $figures = [];
        foreach ([1, 3] as $many) {
            $entityManager = $container->get(EntityManagerInterface::class);
            $entityManager->clear();
            $some = $container->get(ClassDossiers::class)->rowsOf(array_map(static fn (?int $id): Dossier => $entityManager->find(Dossier::class, $id) ?? throw new \LogicException('Saved.'), \array_slice($ids, 0, $many)));
            $holder->reset();
            $read = $container->get(ClassEReporting::class)->of($some);
            $counts[] = \count($holder->getData()['default'] ?? []);
            self::assertCount($many, $read);
            $own = array_find($read, static fn (ClassEReportingRow $row): bool => $dossier->getId() === $row->row->dossier->getId()) ?? throw new \LogicException('Read.');
            $figures[] = [$own->due, $own->filed, $own->late, $own->rejected];
        }
        self::assertSame($counts[0], $counts[1]);
        self::assertLessThanOrEqual(10, $counts[0]);
        self::assertSame($figures[0], $figures[1]);
        self::assertSame(1, $figures[0][1]);
    }

    public function testADossierOnTheDebitsTransmitsNoPayment(): void
    {
        [$client, $dossier, $ines] = $this->school();
        $this->customer($client, $dossier, null, individual: true);
        $this->enterEReporting($client, $dossier);
        $this->validatedInvoice($client, $dossier, onReceipts: true);
        $this->postEntry($client);
        $this->pay($client, $dossier, '2026-03-15', 50_000);
        $container = $client->getContainer();
        $container->get(DossierContext::class)->enter($dossier);
        $fresh = $container->get(EntityManagerInterface::class)->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('The dossier.');
        $student = $container->get(EntityManagerInterface::class)->find(User::class, $ines->getId()) ?? throw new \LogicException('The student.');
        self::assertSame([], $container->get(VatReturns::class)->saveSettings($fresh, VatRegime::NormalMonthly, true, '100', $student));
        $container->get(EntityManagerInterface::class)->flush();
        $container->get(DossierContext::class)->leave();
        $this->moveTo($client, $dossier, $ines, '2026-04-02');
        $base = '/d/'.$dossier->getId().'/documents/einvoices/ereporting';

        $client->request('GET', $base);
        self::assertSelectorTextContains('main', 'opté pour la TVA d’après les débits');
        self::assertStringContainsString('Rien à transmettre', $client->getCrawler()->filter('table')->eq(1)->text());
        $client->request('GET', $base.'/payments/2026-03-01');
        self::assertSelectorTextContains('main', 'le dossier a opté pour la TVA d’après les débits');
        self::assertSelectorNotExists('a:contains("Déposer sur la plateforme")');
    }

    /** Spaces as typed: the amounts' thin spaces read as plain ones. */
    private static function flat(string $text): string
    {
        return str_replace(["\u{202F}", "\u{A0}"], ' ', $text);
    }

    /** At level G the invoice's entry is proposed: « Comptabiliser ». */
    private function postEntry(KernelBrowser $client): void
    {
        $form = $client->getCrawler()->filter('form[action$="/post"]');
        if (0 < $form->count()) {
            $client->submit($form->form());
            $client->followRedirect();
        }
    }

    /** A cheque from C0019 allocated to FV-2026-0001. */
    private function pay(KernelBrowser $client, Dossier $dossier, string $day, int $cents): void
    {
        $container = $client->getContainer();
        $context = $container->get(DossierContext::class);
        $context->enter($dossier);
        $entityManager = $container->get(EntityManagerInterface::class);
        $invoice = $entityManager->getRepository(SalesDocument::class)->findOneBy(['number' => 'FV-2026-0001']);
        $entry = $invoice?->getEntry()?->getId() ?? throw new \LogicException('The invoice’s entry.');
        $fresh = $entityManager->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('The dossier.');
        $container->get(Payments::class)->record($fresh, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Cheque, 'C0019', 'BQ', new \DateTimeImmutable($day), 'CHQ'.$cents, Money::cents($cents), null, [$entry]), 'test');
        $context->leave();
    }

    /** prof.martin teaches BTS CG 1, Inès' class; its id. */
    private function teach(KernelBrowser $client): int
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $class = $entityManager->getRepository(SchoolClass::class)->findOneBy(['name' => 'BTS CG 1']) ?? throw new \LogicException('BTS CG 1.');
        $martin = $entityManager->getRepository(User::class)->findOneBy(['login' => 'prof.martin']) ?? throw new \LogicException('prof.martin.');
        $container->get(SchoolClasses::class)->addTeacher($class, $martin, $martin, new \DateTimeImmutable('2026-11-27 10:00'));
        $entityManager->flush();

        return (int) $class->getId();
    }
}
