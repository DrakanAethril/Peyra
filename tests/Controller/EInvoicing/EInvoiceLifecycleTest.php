<?php

declare(strict_types=1);

namespace App\Tests\Controller\EInvoicing;

use App\Entity\Audit\AuditEvent;
use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceResponseDelivery;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\Identity\Enrolment;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Entity\Sales\SalesDocument;
use App\Enum\Audit\AuditAction;
use App\Enum\Banking\PaymentDirection;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\Identity\ClassLevel;
use App\Enum\Mission\MissionTaskCheck;
use App\Enum\ThirdParty\PaymentMethod;
use App\Service\Banking\Payment\PaymentRequest;
use App\Service\Banking\Payment\Payments;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\EInvoicing\Platform\CustomerResponse;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\EInvoicing\Platform\LifecycleCodes;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The life cycle of an invoice issued (step 6.3e): the customers' answers the mission programs are written as
 * the dossier's date reaches them - at the deposit for a delay of zero, at each move of the date after -, once,
 * an answer the cycle no longer allows set aside in the platform's journal, never in the audit trail; a refused
 * invoice is cancelled by an internal credit note, posted and never deposited; 212 Encaissée is proposed from the
 * payment allocated on an invoice whose VAT is due on receipt and refused (REJ_RG) on the debits; 209 answers a
 * 208 the teacher set by hand, signed with their name; Émises and Statuts du cycle de vie read it all.
 */
final class EInvoiceLifecycleTest extends WebTestCase
{
    use EInvoicingScenario;

    public function testTheProgrammedAnswersComeAsTheDossiersDateReachesThem(): void
    {
        [$client, $dossier] = $this->school();
        $martin = $this->teacher($client);
        $this->mission($client, $dossier, $martin, [
            new CustomerResponse('r1', null, LifecycleStatus::Approved, 0),
            new CustomerResponse('r2', null, LifecycleStatus::TakenOver, 5), // no longer allowed once approved
            new CustomerResponse('r3', null, LifecycleStatus::PaymentSent, 10),
        ]);
        $fiche = $this->validatedInvoice($client, $dossier);
        $this->deposit($client, $fiche);

        self::assertSame(5, $this->rows($client, $dossier, EInvoiceStatus::class), '200 to 203, then 205 the same day');
        $client->request('GET', '/d/'.$dossier->getId().'/documents/platform/issued/FV-2026-0001');
        $statuses = $client->getCrawler()->filter('table')->first()->filter('tbody tr');
        self::assertStringContainsString('205', $statuses->eq(0)->text());
        self::assertStringContainsString('Acheteur', $statuses->eq(0)->text());

        $this->moveTo($client, $dossier, $martin, '2026-03-20');
        self::assertSame(5, $this->rows($client, $dossier, EInvoiceStatus::class), '204 after 205 is set aside');
        $this->moveTo($client, $dossier, $martin, '2026-03-25');
        $this->moveTo($client, $dossier, $martin, '2026-03-31');
        self::assertSame(6, $this->rows($client, $dossier, EInvoiceStatus::class), '211 once, dated its day');
        self::assertSame(3, $this->rows($client, $dossier, EInvoiceResponseDelivery::class));

        $context = $client->getContainer()->get(DossierContext::class);
        $context->enter($dossier);
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $skipped = $entityManager->getRepository(EInvoiceResponseDelivery::class)->findOneBy(['responseKey' => 'r2']);
        self::assertInstanceOf(EInvoiceResponseDelivery::class, $skipped);
        self::assertNull($skipped->getStatus());
        self::assertNotNull($skipped->getSkippedBecause());
        $paid = $entityManager->getRepository(EInvoiceStatus::class)->findOneBy(['code' => LifecycleStatus::PaymentSent]);
        self::assertSame('2026-03-25', $paid?->getPostedOn()->format('Y-m-d'));
        $context->leave();
        self::assertSame(2, $this->audited($client, $dossier), 'the answers written, never the one set aside');

        $client->request('GET', '/d/'.$dossier->getId().'/documents/einvoices/statuses');
        self::assertResponseIsSuccessful();
        self::assertCount(6, $client->getCrawler()->filter('table tbody tr'));
        self::assertStringContainsString('211', $client->getCrawler()->filter('table tbody tr')->first()->text());
        $client->request('GET', '/d/'.$dossier->getId().'/documents/einvoices/statuses?mandatory=1');
        self::assertCount(1, $client->getCrawler()->filter('table tbody tr'), '200 Déposée alone is mandatory here');
    }

    public function testARefusedInvoiceIsCancelledByAnInternalCreditNoteNeverDeposited(): void
    {
        [$client, $dossier, $ines] = $this->school();
        $this->teacher($client);
        $fiche = $this->validatedInvoice($client, $dossier);
        $this->deposit($client, $fiche);
        $page = '/d/'.$dossier->getId().'/documents/platform/issued/FV-2026-0001';
        $client->request('GET', $page);
        self::assertSelectorTextNotContains('body', 'Répondre au nom du client'); // the student does not answer for the customer

        $reason = array_key_first($client->getContainer()->get(LifecycleCodes::class)->refusalReasons());
        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');
        $crawler = $client->request('GET', $page);
        $form = $crawler->filter('form[action$="/buyer-status"]')->form();
        $client->request('POST', $form->getUri(), ['_token' => $form->get('_token')->getValue(), 'status' => '210', 'reason' => $reason, 'comment' => 'Taux de 10 % attendu']);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Statut 210 Refusée posé au nom du client.');
        $refused = $client->getCrawler()->filter('table')->first()->filter('tbody tr')->first()->text();
        self::assertStringContainsString('Enseignant', $refused);
        self::assertStringContainsString('Taux de 10 % attendu', $refused);
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');

        $client->request('GET', '/d/'.$dossier->getId().'/documents/einvoices/issued?todo=1');
        self::assertCount(1, $client->getCrawler()->filter('table tbody tr'));
        self::assertSelectorTextContains('table', 'À annuler par un avoir');
        $client->request('GET', $fiche);
        self::assertSelectorTextContains('body', 'À annuler par un avoir');
        self::assertFalse($this->detected($client, $dossier, MissionTaskCheck::EInvoiceCancelled));
        $client->submit($client->getCrawler()->filter('form[action$="/cancel"]')->form());
        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Avoir d’annulation de la facture FV-2026-0001 établi en brouillon');
        self::assertSelectorTextContains('h1', 'Avoir');
        $client->submit($client->getCrawler()->filter('form.px-confirmbar[action$="/validate"]')->form());
        $client->followRedirect();
        $this->postEntry($client);
        self::assertSelectorTextContains('body', 'Avoir d’annulation : non transmis');
        self::assertSelectorNotExists('form[action$="/deposit"]');

        $context = $client->getContainer()->get(DossierContext::class);
        $context->enter($dossier);
        $credit = $client->getContainer()->get(EntityManagerInterface::class)->getRepository(SalesDocument::class)->findOneBy(['internalCancellation' => true]);
        self::assertInstanceOf(SalesDocument::class, $credit);
        self::assertNotNull($credit->getEntry(), 'posted like any credit note');
        $outcome = $client->getContainer()->get(EInvoicePlatform::class)->deposit($credit, $ines, new \DateTimeImmutable());
        self::assertFalse($outcome->isDeposited());
        self::assertStringContainsString('Un avoir d’annulation ne part pas sur la plateforme', (string) $outcome->refusal);
        $context->leave();
        self::assertSame(1, $this->rows($client, $dossier, EInvoice::class));

        $client->request('GET', '/d/'.$dossier->getId().'/documents/einvoices/issued?todo=1');
        self::assertSelectorTextContains('body', 'Aucune facture à ce filtre');
        $client->request('GET', $page);
        self::assertSelectorTextContains('body', 'Annulée dans les comptes par l’avoir d’annulation');
        self::assertTrue($this->detected($client, $dossier, MissionTaskCheck::EInvoiceCancelled), 'the task « annuler la facture refusée » ticks');
    }

    public function testACollectionIsProposedOnReceiptsAndRefusedOnTheDebits(): void
    {
        [$client, $dossier, $ines] = $this->school();
        $receipts = $this->validatedInvoice($client, $dossier, onReceipts: true);
        $this->postEntry($client);
        $this->deposit($client, $receipts);
        $debits = $this->validatedInvoice($client, $dossier, number: 'FV-2026-0002');
        $this->deposit($client, $debits);
        $context = $client->getContainer()->get(DossierContext::class);
        $context->enter($dossier);
        $invoice = $client->getContainer()->get(EntityManagerInterface::class)->getRepository(SalesDocument::class)->findOneBy(['number' => 'FV-2026-0001']);
        $entry = $invoice?->getEntry()?->getId() ?? throw new \LogicException('The invoice’s entry.');
        $fresh = $client->getContainer()->get(EntityManagerInterface::class)->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('The dossier.');
        $client->getContainer()->get(Payments::class)->record($fresh, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Cheque, 'C0019', 'BQ', new \DateTimeImmutable('2026-03-12'), '1234567', Money::cents(50_000), null, [$entry]), 'test');
        $context->leave();

        $client->request('GET', '/d/'.$dossier->getId().'/documents/einvoices/issued?todo=1');
        self::assertCount(1, $client->getCrawler()->filter('table tbody tr'));
        self::assertSelectorTextContains('table', 'Encaissement à déclarer');
        self::assertMatchesRegularExpression('/Encaissement à déclarer : 500,00\s€/u', $client->getCrawler()->filter('table')->text());
        $crawler = $client->request('GET', '/d/'.$dossier->getId().'/documents/platform/issued/FV-2026-0001');
        $form = $crawler->filter('form[action$="/collect"]')->form();
        self::assertSame('2026-03-12', $form->get('paidOn')->getValue(), 'proposed at G from the payment allocated');
        self::assertSame('50000', $form->get('collected-0')->getValue());
        self::assertFalse($this->detected($client, $dossier, MissionTaskCheck::EInvoiceCollected));
        $client->submit($form);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Statut 212 Encaissée transmis');
        self::assertMatchesRegularExpression('/Encaissé le 12\/03\/2026 : 500,00\s€ à 20 %\./u', $client->getCrawler()->filter('table')->first()->text());
        self::assertSelectorNotExists('form[action$="/collect"] input[name="collected-0"][value="50000"]');
        $client->request('GET', '/d/'.$dossier->getId().'/documents/einvoices/issued?todo=1');
        self::assertSelectorTextContains('body', 'Aucune facture à ce filtre');
        self::assertTrue($this->detected($client, $dossier, MissionTaskCheck::EInvoiceCollected), 'the task « déclarer l’encaissement » ticks');

        $crawler = $client->request('GET', '/d/'.$dossier->getId().'/documents/platform/issued/FV-2026-0002');
        $form = $crawler->filter('form[action$="/collect"]')->form();
        self::assertSame('', $form->get('collected-0')->getValue(), 'nothing proposed on the debits');
        $client->request('POST', $form->getUri(), ['_token' => $form->get('_token')->getValue(), 'paidOn' => '2026-03-14', 'collected-0' => '12000']);
        $client->followRedirect();
        self::assertAnySelectorTextContains('.px-alert', 'REJ_RG');
        self::assertAnySelectorTextContains('.px-alert', 'exigible sur les débits');
        self::assertSame(9, $this->rows($client, $dossier, EInvoiceStatus::class), 'four each, and the one 212');
        unset($ines);
    }

    public function testTheSupplierCompletesWhatTheCustomerSuspended(): void
    {
        [$client, $dossier] = $this->school();
        $this->teacher($client);
        $fiche = $this->validatedInvoice($client, $dossier);
        $this->deposit($client, $fiche);
        $page = '/d/'.$dossier->getId().'/documents/platform/issued/FV-2026-0001';
        $client->request('GET', $page);
        self::assertSelectorNotExists('form[action$="/complete"]'); // 209 answers a 208 only

        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');
        $crawler = $client->request('GET', $page);
        $form = $crawler->filter('form[action$="/buyer-status"]')->form();
        $client->request('POST', $form->getUri(), ['_token' => $form->get('_token')->getValue(), 'status' => '208', 'reason' => '', 'comment' => 'Bon de commande manquant']);
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');

        $crawler = $client->request('GET', $page);
        $form = $crawler->filter('form[action$="/complete"]')->form();
        $client->request('POST', $form->getUri(), ['_token' => $form->get('_token')->getValue(), 'comment' => '']);
        $client->followRedirect();
        self::assertAnySelectorTextContains('.px-alert', 'REJ_INEX');
        $client->request('POST', $form->getUri(), ['_token' => $form->get('_token')->getValue(), 'comment' => 'Bon de commande BC-0412 joint']);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Statut 209 Complétée transmis au client.');
        $latest = $client->getCrawler()->filter('table')->first()->filter('tbody tr')->first()->text();
        self::assertStringContainsString('209', $latest);
        self::assertStringContainsString('Bon de commande BC-0412 joint', $latest);
        self::assertStringContainsString('Morel', $latest);

        $client->request('POST', $form->getUri(), ['_token' => $form->get('_token')->getValue(), 'comment' => 'Encore']);
        $client->followRedirect();
        self::assertAnySelectorTextContains('.px-alert', 'Statut refusé par la plateforme'); // 209 after 209
    }

    /** prof.martin, teaching the classes the student is enrolled in: he enters her dossier and moves its date. */
    private function teacher(KernelBrowser $client): User
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $martin = $entityManager->getRepository(User::class)->find($this->account($client, 'prof.martin')?->getId()) ?? throw new \LogicException('prof.martin.');
        $ines = $entityManager->getRepository(User::class)->find($this->account($client, 'ines.morel')?->getId()) ?? throw new \LogicException('ines.morel.');
        $enrolments = $entityManager->getRepository(Enrolment::class)->findBy(['student' => $ines]);
        self::assertNotEmpty($enrolments);
        foreach ($enrolments as $enrolment) {
            $entityManager->persist(new TeacherClass($martin, $enrolment->getSchoolClass(), new \DateTimeImmutable('2026-11-27 10:00'), null));
        }
        $entityManager->flush();

        return $martin;
    }

    /** « Passer l'écriture au brouillard » on the fiche shown, when the validation left it to the student. */
    private function postEntry(KernelBrowser $client): void
    {
        $form = $client->getCrawler()->filter('form[action$="/post"]');
        if (0 < $form->count()) {
            $client->submit($form->form());
            $client->followRedirect();
        }
    }

    /**
     * A mission given to a distribution of which the student's dossier is the copy, programming these answers.
     *
     * @param list<CustomerResponse> $responses
     */
    private function mission(KernelBrowser $client, Dossier $dossier, User $martin, array $responses): void
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $ines = $dossier->getOwner() ?? throw new \LogicException('The student.');
        $at = new \DateTimeImmutable('-1 hour');
        $year = new SchoolYear(new \DateTimeImmutable('2032-09-01'), new \DateTimeImmutable('2033-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 ter', ClassLevel::First, $at);
        $entityManager->persist($year);
        $entityManager->persist($class);
        $template = $this->savedDossier(DossierKind::Template, $martin);
        $distribution = new Distribution($template, $martin, $class, DistributionMode::Individual, new \DateTimeImmutable('2026-03-15'), $at);
        $line = DistributionCopy::forStudent($distribution, $ines);
        $line->markReady($dossier, $at);
        $entityManager->persist($distribution);
        $entityManager->persist($line);
        $entityManager->flush();
        $sheet = $container->get(MissionSheet::class);
        $mission = $sheet->create($template, 'Factures électroniques', $martin, $at);
        $sheet->describe($mission, 'Factures électroniques', '', ['documents', 'sales', 'accounting', 'bank'], $martin);
        $mission->respondAsCustomers($responses);
        $entityManager->flush();
        $container->get(MissionAssignments::class)->give($mission, $distribution, new \DateTimeImmutable('+1 week'), $martin, $at);
        $container->get(DossierContext::class)->leave();
    }

    private function moveTo(KernelBrowser $client, Dossier $dossier, User $martin, string $date): void
    {
        $container = $client->getContainer();
        $context = $container->get(DossierContext::class);
        $entityManager = $container->get(EntityManagerInterface::class);
        $context->enter($dossier);
        $fresh = $entityManager->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('The dossier.');
        $teacher = $entityManager->find(User::class, $martin->getId()) ?? throw new \LogicException('prof.martin.');
        $container->get(DossierDates::class)->move($fresh, new \DateTimeImmutable($date), $teacher, new \DateTimeImmutable());
        $entityManager->flush();
        $context->leave();
    }

    private function audited(KernelBrowser $client, Dossier $dossier): int
    {
        return (int) $client->getContainer()->get(EntityManagerInterface::class)->createQueryBuilder()
            ->select('COUNT(e.id)')->from(AuditEvent::class, 'e')
            ->where('e.dossierId = :dossier AND e.action = :action')
            ->setParameter('dossier', $dossier->getId())->setParameter('action', AuditAction::EInvoiceStatusPosted)
            ->getQuery()->getSingleScalarResult();
    }
}
