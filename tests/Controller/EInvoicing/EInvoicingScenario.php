<?php

declare(strict_types=1);

namespace App\Tests\Controller\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
use App\Enum\EInvoicing\CompanySize;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\Mission\Play\MissionDetections;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The scene of the electronic invoices' functional tests (steps 6.3d, 6.3e): Inès' dossier, its plan and
 * ledger, C0019 as a professional with a SIREN, the dossier issuing since 01/03/2026, level G; a validated
 * invoice, its deposit, the student's level, a count of rows, whether a mission's task ticks (step 6.3j1).
 */
trait EInvoicingScenario
{
    use BuildsLedger;
    use BuildsSchool;
    use SignsIn;

    /** @return array{KernelBrowser, Dossier, User} */
    private function school(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $ines = $this->account($client, 'ines.morel');
        $year = $client->getContainer()->get(SchoolYearRepository::class)->findCurrent();
        \assert($ines instanceof User && $year instanceof SchoolYear);
        $dossier = $this->savedDossier(DossierKind::Student, $ines, $year);
        $client->getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $this->installPlan($dossier);
        $this->prepareLedger($dossier);
        $client->getContainer()->get(DossierContext::class)->leave();
        $this->customer($client, $dossier, '512904331');
        $this->settings($client, $dossier, '2026-03-01');
        $this->level($client, $ines, AssistanceLevel::Guided);

        return [$client, $dossier, $ines];
    }

    /** C0019 as a professional established in France, with that SIREN. */
    private function customer(KernelBrowser $client, Dossier $dossier, ?string $siren, bool $individual = false): void
    {
        $container = $client->getContainer();
        $container->get(DossierContext::class)->enter($dossier);
        $customer = $container->get(ThirdPartyRepository::class)->findOneByCode($dossier, 'C0019') ?? throw new \LogicException('C0019.');
        $customer->describe('C0019', $customer->getKind(), $individual ? 'Girard, Jean et Anne' : 'Charpentes Girard SAS', $individual);
        $customer->identify($siren, null === $siren || $individual ? null : 'FR'.str_pad((string) ((12 + 3 * ((int) $siren % 97)) % 97), 2, '0', \STR_PAD_LEFT).$siren);
        $customer->locate('12 rue des Tilleuls', null, '42000', 'Saint-Étienne', 'FR', null, null, null);
        $container->get(EntityManagerInterface::class)->flush();
        $container->get(DossierContext::class)->leave();
    }

    private function settings(KernelBrowser $client, Dossier $dossier, string $issuingFrom): void
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $container->get(DossierContext::class)->enter($dossier);
        $settings = $entityManager->getRepository(EInvoicingSettings::class)->findOneBy(['dossier' => $dossier]) ?? new EInvoicingSettings($dossier);
        $settings->describe(CompanySize::Small, new \DateTimeImmutable($issuingFrom), null, 'Plateforme agréée simulée', '0238');
        $entityManager->persist($settings);
        $entityManager->flush();
        $container->get(DossierContext::class)->leave();
    }

    /** A validated invoice of 1 000,00 HT to C0019 (VAT due on receipt when asked), numbered `$number`; the fiche's address. */
    private function validatedInvoice(KernelBrowser $client, Dossier $dossier, bool $onReceipts = false, string $number = 'FV-2026-0001'): string
    {
        $crawler = $client->request('GET', '/d/'.$dossier->getId().'/sales/invoice/new');
        $form = $crawler->filter('#sales-form')->form();
        $values = $form->getPhpValues();
        $values['customer'] = 'C0019';
        $values['operationCategory'] = 'services';
        if ($onReceipts) {
            $values['vatOnReceipts'] = '1';
        }
        $values['lines'] = [['article' => '', 'designation' => 'Pose', 'unit' => 'heure', 'quantity' => '10', 'unitPrice' => '100,00', 'discount' => '', 'rate' => '20']];
        $client->request('POST', $form->getUri(), $values);
        $client->followRedirect();
        $fiche = $client->getRequest()->getPathInfo();
        $client->submit($client->getCrawler()->filter('form.px-confirmbar')->form());
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Facture '.$number);

        return $fiche;
    }

    /** « Déposer sur la plateforme », confirmed; the token it was sent with. */
    private function deposit(KernelBrowser $client, string $fiche): string
    {
        $form = $client->getCrawler()->filter('form.px-confirmbar[action$="/deposit"]')->form();
        $client->submit($form);
        self::assertResponseRedirects($fiche);
        $client->followRedirect();

        return (string) $form->get('_token')->getValue();
    }

    private function level(KernelBrowser $client, User $user, AssistanceLevel $level): void
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        ($entityManager->find(User::class, $user->getId()) ?? throw new \LogicException('The student.'))->setAssistanceLevel($level);
        $entityManager->flush();
    }

    /** @param class-string $class */
    private function rows(KernelBrowser $client, Dossier $dossier, string $class): int
    {
        $context = $client->getContainer()->get(DossierContext::class);
        $context->enter($dossier);
        $count = (int) $client->getContainer()->get(EntityManagerInterface::class)->createQueryBuilder()->select('COUNT(e.id)')->from($class, 'e')->getQuery()->getSingleScalarResult();
        $context->leave();

        return $count;
    }

    /** Whether a mission's task with that check ticks on the dossier (step 6.3j1). */
    private function detected(KernelBrowser $client, Dossier $dossier, MissionTaskCheck $check): bool
    {
        $container = $client->getContainer();

        return $container->get(DossierContext::class)->within($dossier, static fn (): bool => $container->get(MissionDetections::class)->of($dossier, [$check])[$check->value] ?? false);
    }

    /** The dossier enters the e-reporting on 01/03/2026 (Réglages), issuing from the same day. */
    private function enterEReporting(KernelBrowser $client, Dossier $dossier): void
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $container->get(DossierContext::class)->enter($dossier);
        $settings = $entityManager->getRepository(EInvoicingSettings::class)->findOneBy(['dossier' => $dossier]) ?? new EInvoicingSettings($dossier);
        $settings->describe(CompanySize::Small, new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-01'), 'Plateforme agréée simulée', '0238');
        $entityManager->persist($settings);
        $entityManager->flush();
        $container->get(DossierContext::class)->leave();
    }

    /** Moves the dossier's date, as the student would. */
    private function moveTo(KernelBrowser $client, Dossier $dossier, User $by, string $day): void
    {
        $container = $client->getContainer();
        $container->get(DossierContext::class)->enter($dossier);
        $entityManager = $container->get(EntityManagerInterface::class);
        $saved = $entityManager->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('The dossier.');
        $user = $entityManager->find(User::class, $by->getId()) ?? throw new \LogicException('The student.');
        $container->get(DossierDates::class)->move($saved, new \DateTimeImmutable($day), $user, new \DateTimeImmutable('2026-11-28 10:00'));
        $entityManager->flush();
        $container->get(DossierContext::class)->leave();
    }
}
