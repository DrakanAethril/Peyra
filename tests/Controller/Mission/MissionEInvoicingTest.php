<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mission;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\Identity\ClassLevel;
use App\Enum\Mission\MissionTaskCheck;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\Platform\CustomerResponse;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\MissionDetections;
use App\Tests\Controller\EInvoicing\EInvoicingScenario;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Mission › Facture électronique (step 6.3j1): prof.martin programs the customers' answers - a status cleared
 * takes one away, the empty card adds one, a refusal needs its motive and a dispute its comment, the keys stay so
 * what the platform wrote follows them -, and reads what the platform did with them in Inès' dossier: written,
 * set aside and why. Nobody else opens the tab. The e-invoicing tasks tick from what the dossier holds.
 */
final class MissionEInvoicingTest extends WebTestCase
{
    use EInvoicingScenario;

    public function testTheAuthorProgramsTheAnswersAndReadsWhatThePlatformDid(): void
    {
        [$client, $dossier, $ines] = $this->school();
        $martin = $this->account($client, 'prof.martin') ?? throw new \LogicException('prof.martin.');
        $id = $this->mission($client, $dossier, $martin, [
            new CustomerResponse('r1', null, LifecycleStatus::Approved, 0),
            new CustomerResponse('r2', null, LifecycleStatus::TakenOver, 5), // no longer allowed once approved
        ]);
        $this->deposit($client, $this->validatedInvoice($client, $dossier));
        $this->moveTo($client, $dossier, $ines, '2026-03-25');

        $checks = [MissionTaskCheck::EInvoiceDeposited, MissionTaskCheck::EInvoiceCancelled, MissionTaskCheck::EInvoiceCollected, MissionTaskCheck::EInvoiceAnswered, MissionTaskCheck::EReportingFiled];
        $detected = $client->getContainer()->get(DossierContext::class)->within($dossier, static fn (): array => static::getContainer()->get(MissionDetections::class)->of($dossier, $checks));
        self::assertSame(['einvoice_deposited' => true, 'einvoice_cancelled' => false, 'einvoice_collected' => false, 'einvoice_answered' => false, 'ereporting_filed' => false], array_intersect_key($detected, array_flip(['einvoice_deposited', 'einvoice_cancelled', 'einvoice_collected', 'einvoice_answered', 'ereporting_filed'])));

        $url = '/teacher/library/missions/'.$id.'/einvoicing';
        $client->request('GET', $url);
        self::assertResponseStatusCodeSame(404, 'a student never reads the programmed answers');
        $this->signOut($client);
        $this->submitLogin($client, 'prof.durand');
        $client->request('GET', $url);
        self::assertResponseStatusCodeSame(404, 'another teacher neither');
        $this->signOut($client);

        $this->submitLogin($client, 'prof.martin');
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'écrite 1 fois.');
        self::assertSelectorTextContains('main', 'écrite 0 fois, écartée 1 fois.');
        self::assertSelectorTextContains('main', 'FV-2026-0001');
        self::assertSelectorTextContains('main', 'Morel');
        self::assertCount(3, $crawler->filter('select[name$="[status]"]'), 'two answers and the empty card');
        self::assertSame('205', $crawler->filter('select[name="responses[0][status]"] option[selected]')->attr('value'));
        self::assertSame('5', $crawler->filter('input[name="responses[1][delay]"]')->attr('value'));

        $form = $crawler->filter('#mission-form')->form();
        $values = $form->getPhpValues();
        $values['responses'][0]['status'] = '210';
        $values['responses'][1]['status'] = '';
        $values['responses'][2] = ['key' => '', 'customer' => 'C9999', 'status' => '207', 'reason' => '', 'comment' => '', 'delay' => '2', 'count' => '1'];
        $client->request('POST', $form->getUri(), $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Un refus porte son motif');
        self::assertSelectorTextContains('main', 'Dites en commentaire ce que le client conteste.');
        self::assertSelectorTextContains('main', 'Ce client n’est pas dans le dossier modèle.');
        self::assertSame('C9999', $client->getCrawler()->filter('select[name="responses[1][customer]"] option[selected]')->attr('value'), 'kept as written, never turned into « Tous les clients »');
        self::assertCount(2, $this->responses($client, $id), 'nothing saved');

        $values['responses'][0]['reason'] = 'TX_TVA_ERR';
        $values['responses'][2]['comment'] = 'Le taux de TVA.';
        $values['responses'][2]['customer'] = '';
        $client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects($url);
        $saved = $this->responses($client, $id);
        self::assertCount(2, $saved);
        self::assertSame(['r1', LifecycleStatus::Refused, 'TX_TVA_ERR', null], [$saved[0]->key, $saved[0]->status, $saved[0]->reason, $saved[0]->customer], 'r1 keeps its key');
        self::assertNotSame('', $saved[1]->key);
        self::assertSame([null, LifecycleStatus::Disputed, 'Le taux de TVA.', 2, 1], [$saved[1]->customer, $saved[1]->status, $saved[1]->comment, $saved[1]->delayDays, $saved[1]->count]);
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'écrite 1 fois.');
    }

    /** @return list<CustomerResponse> */
    private function responses(KernelBrowser $client, int $id): array
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return ($entityManager->find(Mission::class, $id) ?? throw new \LogicException('The mission.'))->getCustomerResponses();
    }

    /**
     * prof.martin's mission on a template of his, given to a class whose copy for Inès is her dossier.
     *
     * @param list<CustomerResponse> $responses
     */
    private function mission(KernelBrowser $client, Dossier $dossier, User $martin, array $responses): int
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $martin = $entityManager->find(User::class, $martin->getId()) ?? throw new \LogicException('prof.martin.');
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
        $sheet->describe($mission, 'Factures électroniques', '', ['documents', 'sales', 'accounting'], $martin);
        $mission->respondAsCustomers($responses);
        $entityManager->flush();
        $container->get(MissionAssignments::class)->give($mission, $distribution, new \DateTimeImmutable('+1 week'), $martin, $at);
        $container->get(DossierContext::class)->leave();

        return (int) $mission->getId();
    }
}
