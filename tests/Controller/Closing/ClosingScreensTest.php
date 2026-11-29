<?php

declare(strict_types=1);

namespace App\Tests\Controller\Closing;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Dossier\RestorePoint;
use App\Entity\Identity\User;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Accounting\EntryState;
use App\Enum\Dossier\RestorePointOrigin;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Dossier\PeriodRepository;
use App\Repository\Identity\UserRepository;
use App\Service\Accounting\Closing\ClosingRefused;
use App\Service\Accounting\Closing\Closings;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Accounting\Lettering\Lettering;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\Restorations;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Assistance\Assistance;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Immobilisations et clôture › Clôture (step 3.8) on a small template of the common library: the
 * opening (512000 10 000,00, the Scierie's 2 400,00, capital 7 600,00), the Scierie's invoice of
 * 4 158,12 (607000 3 465,10, VAT 693,02), its payment of 2 400,00 lettered with the opening's debt, and
 * an OD of 50,00 left in the brouillard on 01/02. Every amount below is worked out by hand.
 */
final class ClosingScreensTest extends WebTestCase
{
    use BuildsLedger;
    use SignsIn;

    public function testPeriodsCloseInOrderValidateTheirBrouillardAndReopenFromTheLast(): void
    {
        [$client, $dossier] = $this->dossier('2026-03-15');
        $id = $dossier->getId();

        $crawler = $client->request('GET', '/d/'.$id.'/closing/periods');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Périodes de l’exercice 2026');
        self::assertSelectorTextContains('main', 'Clore janvier 2026');
        $token = (string) $crawler->filter('form[action$="/closing/periods/2026-01/close"] input[name=_token]')->attr('value');

        $this->post($client, '/d/'.$id.'/closing/periods/2026-02/close', $token);
        self::assertSelectorTextContains('.px-alert', 'Les périodes se closent dans l’ordre : closez d’abord janvier 2026.');

        $this->post($client, '/d/'.$id.'/closing/periods/2026-01/close', $token);
        self::assertSelectorTextContains('.px-statusbar', 'Période janvier 2026 close.');
        self::assertTrue($this->period($dossier, '2026-01-01')->isClosed());
        $this->within($dossier, function () use ($dossier): void {
            try {
                $this->entry($dossier, 'OD', '2026-01-31', 'OD-02', ['625100 D 10.00', '512000 C 10.00']);
                self::fail('Une période close refuse toute écriture.');
            } catch (EntryRefused $refused) {
                self::assertSame('La période janvier 2026 est close : elle ne prend plus d’écriture.', $refused->errors['date']);
            }
        });

        // February: its OD of the brouillard validated definitively.
        $this->post($client, '/d/'.$id.'/closing/periods/2026-02/close', $token);
        self::assertSelectorTextContains('.px-statusbar', 'Période février 2026 close : 1 écriture du brouillard validée.');
        self::assertSame([], $this->within($dossier, fn (): array => static::getContainer()->get(EntryRepository::class)->findDrafts()));

        // March ends after the dossier's date.
        $this->post($client, '/d/'.$id.'/closing/periods/2026-03/close', $token);
        self::assertSelectorTextContains('.px-alert', 'La période se termine le 31/03/2026 : la date du dossier (15/03/2026) ne l’a pas atteint.');

        // The teacher reopens, the last closed first.
        $crawler = $client->request('GET', '/d/'.$id.'/closing/periods');
        $reopen = (string) $crawler->filter('form[action$="/closing/periods/2026-02/reopen"] input[name=_token]')->attr('value');
        self::assertCount(0, $crawler->filter('form[action$="/closing/periods/2026-01/reopen"]'), 'Seule la dernière période close se rouvre.');
        $this->post($client, '/d/'.$id.'/closing/periods/2026-01/reopen', $reopen);
        self::assertSelectorTextContains('.px-alert', 'Les périodes se rouvrent de la dernière à la première : rouvrez d’abord février 2026.');
        $this->post($client, '/d/'.$id.'/closing/periods/2026-02/reopen', $reopen);
        self::assertSelectorTextContains('.px-statusbar', 'Période février 2026 rouverte.');
        self::assertFalse($this->period($dossier, '2026-02-01')->isClosed());
    }

    public function testControlsBlockAtGuidedAndWarnAtWarnings(): void
    {
        [, $dossier] = $this->dossier('2026-03-15');
        $me = $this->me();
        $closings = static::getContainer()->get(Closings::class);

        $this->within($dossier, function () use ($closings, $dossier, $me): void {
            $january = $this->period($dossier, '2026-01-01');
            try {
                $closings->closePeriod($dossier, $january, $me, Assistance::at(AssistanceLevel::Guided));
                self::fail('En guidé, les contrôles bloquent.');
            } catch (ClosingRefused $refused) {
                // The BQ journal moved without any statement; January's VAT return is to prepare.
                self::assertSame(['BQ : aucun relevé rapproché.', 'Janvier 2026 : déclaration à préparer.'], $refused->reasons);
            }
            self::assertSame(0, $closings->closePeriod($dossier, $this->period($dossier, '2026-01-01'), $me, Assistance::at(AssistanceLevel::Warnings)));
        });
    }

    public function testClosingTheExerciseGeneratesTheOpeningOfTheNext(): void
    {
        [$client, $dossier] = $this->dossier('2026-03-15');
        $id = $dossier->getId();

        // Before its last day, the exercise does not close.
        $crawler = $client->request('GET', '/d/'.$id.'/closing/exercise');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'L’exercice se termine le 31/12/2026 : la date du dossier (15/03/2026) ne l’a pas atteint.');
        self::assertSelectorNotExists('form#closing-exercise');

        $this->moveDate($dossier, '2026-12-31');
        $crawler = $client->request('GET', '/d/'.$id.'/closing/exercise');
        self::assertSelectorTextContains('h1', 'Clôture de l’exercice 2026');
        self::assertSelectorTextContains('main', 'Avant clôture de l’exercice 2026');
        self::assertStringContainsString('perte de 3 515,10 en 129000', str_replace(["\u{202F}", "\u{00A0}"], ' ', $crawler->filter('main')->text()));
        $form = $crawler->filter('form#closing-exercise');
        $client->request('POST', (string) $form->attr('action'), ['_token' => (string) $form->filter('input[name=_token]')->attr('value'), 'exercise' => '2026']);
        self::assertResponseRedirects('/d/'.$id.'/closing/exercise');
        $client->followRedirect();
        self::assertSelectorTextContains('.px-statusbar', 'Exercice 2026 clos, 1 écriture du brouillard validée, à-nouveaux AN-2027-00001 de l’exercice 2027 générés.');

        $this->within($dossier, function () use ($dossier): void {
            $exercises = static::getContainer()->get(ExerciseRepository::class);
            $closed = $exercises->findAt($dossier, new \DateTimeImmutable('2026-06-30')) ?? throw new \LogicException('2026');
            self::assertTrue($closed->isClosed());
            self::assertSame([], array_filter(static::getContainer()->get(PeriodRepository::class)->findByExercise($closed), static fn ($period): bool => !$period->isClosed()));
            $next = $exercises->findAt($dossier, new \DateTimeImmutable('2027-01-01')) ?? throw new \LogicException('2027 is opened.');
            self::assertSame(['2027', '2027-01-01', '2027-12-31', false], [$next->getCode(), $next->getStartsOn()->format('Y-m-d'), $next->getEndsOn()->format('Y-m-d'), $next->isClosed()]);

            $opening = static::getContainer()->get(EntryRepository::class)->findByDocumentReference($dossier, 'AN-2027');
            self::assertCount(1, $opening);
            self::assertSame([EntryState::Validated, 'AN-2027-00001', '2027-01-01'], [$opening[0]->getState(), $opening[0]->getNumberLabel(), $opening[0]->getEntryDate()->format('Y-m-d')]);
            // 512000: 10 000,00 - 2 400,00 - 50,00; the Scierie's invoice carried alone, its opening debt
            // settled by the payment; a loss of 3 465,10 + 50,00.
            self::assertSame([
                ['101300', '', 0, 760_000],
                ['401000', 'F0001', 0, 415_812, 'FA-2601-0012 · Facture Scierie'],
                ['445660', '', 69_302, 0],
                ['512000', '', 755_000, 0],
                ['129000', '', 351_510, 0],
            ], array_map(static fn ($line): array => '401000' === $line->getAccount()->getNumber()
                ? [$line->getAccount()->getNumber(), (string) $line->getThirdParty()?->getCode(), $line->getDebit()->cents, $line->getCredit()->cents, $line->getLabel()]
                : [$line->getAccount()->getNumber(), (string) $line->getThirdParty()?->getCode(), $line->getDebit()->cents, $line->getCredit()->cents], $opening[0]->getLines()));

            // A closed exercise refuses every entry.
            try {
                $this->entry($dossier, 'OD', '2026-12-31', 'OD-03', ['625100 D 10.00', '512000 C 10.00']);
                self::fail('Un exercice clos refuse toute écriture.');
            } catch (EntryRefused $refused) {
                self::assertSame('L’exercice 2026 est clos : il ne prend plus d’écriture.', $refused->errors['date']);
            }
            // The lettering reads the open item of 2027, never the lines of 2026.
            $board = static::getContainer()->get(\App\Repository\Accounting\EntryLineRepository::class);
            $scierie = $board->findOnAccount($opening[0]->getLines()[1]->getAccount(), $opening[0]->getLines()[1]->getThirdParty(), true);
            self::assertSame(['AN-2027'], array_values(array_unique(array_map(static fn ($line): string => $line->getEntry()->getDocument(), $scierie))));
        });

        // The periods' screen says so; the next closing is 2027's, which has not ended.
        $client->request('GET', '/d/'.$id.'/closing/periods?exercise=2026');
        self::assertSelectorTextContains('main', 'L’exercice est clos : seul le retour à un point de restauration posé avant sa clôture le rouvre.');
        $client->request('GET', '/d/'.$id.'/closing/exercise');
        self::assertSelectorTextContains('h1', 'Clôture de l’exercice 2027');

        // Only going back to the point posed before reopens it.
        $point = static::getContainer()->get(EntityManagerInterface::class)->getRepository(RestorePoint::class)->findOneBy(['dossier' => $id, 'origin' => RestorePointOrigin::BeforeClosing]) ?? throw new \LogicException('The point is posed.');
        self::assertSame(['Avant clôture de l’exercice 2026', true], [$point->getName(), $point->isReady()]);
        $return = static::getContainer()->get(Restorations::class)->returnTo($point, false, $this->me(), new \DateTimeImmutable('2026-11-29 10:00'));
        self::assertTrue(static::getContainer()->get(RestoreRunner::class)->restore((int) $return->getId(), new \DateTimeImmutable('2026-11-29 10:01')));
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $dossier = static::getContainer()->get(EntityManagerInterface::class)->find(Dossier::class, $id) ?? throw new \LogicException('The dossier.');
        $this->within($dossier, function () use ($dossier): void {
            $exercises = static::getContainer()->get(ExerciseRepository::class)->findByDossier($dossier);
            self::assertSame([['2026', false]], array_map(static fn (Exercise $exercise): array => [$exercise->getCode(), $exercise->isClosed()], $exercises));
            self::assertCount(1, static::getContainer()->get(EntryRepository::class)->findDrafts(), 'L’OD du brouillard est revenue.');
        });
    }

    public function testAClosingRefusedLeavesNothingWritten(): void
    {
        [, $dossier] = $this->dossier('2026-12-31');
        $me = $this->me();

        $this->within($dossier, function () use ($dossier, $me): void {
            $exercise = static::getContainer()->get(ExerciseRepository::class)->findAt($dossier, new \DateTimeImmutable('2026-12-31')) ?? throw new \LogicException('2026');
            try {
                static::getContainer()->get(Closings::class)->closeExercise($dossier, $exercise, $me, Assistance::at(AssistanceLevel::Blocking), new \DateTimeImmutable('2026-11-29 10:00'));
                self::fail('En contrôles bloquants, le brouillard, la banque et la TVA bloquent.');
            } catch (ClosingRefused $refused) {
                self::assertContains('1 écriture au brouillard : validez-les ou supprimez-les avant de clore.', $refused->reasons);
                self::assertContains('L’impôt sur les sociétés de l’exercice n’est pas comptabilisé.', $refused->reasons);
            }
        });
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $dossier = static::getContainer()->get(EntityManagerInterface::class)->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('The dossier.');
        $this->within($dossier, function () use ($dossier): void {
            self::assertCount(1, static::getContainer()->get(ExerciseRepository::class)->findByDossier($dossier));
            self::assertSame(0, static::getContainer()->get(EntityManagerInterface::class)->getRepository(RestorePoint::class)->count(['dossier' => $dossier->getId()]), 'Aucun point n’est posé pour une clôture refusée d’avance.');
        });
    }

    /** @return array{KernelBrowser, Dossier} */
    private function dossier(string $date): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        // The VAT controls read the CA3 of the millésime.
        static::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-29 08:00'));
        $dossier = $this->ledgerDossier();
        $opening = $this->entry($dossier, 'AN', '2026-01-01', 'AN-2026', ['512000 D 10000.00', '401000/F0001 C 2400.00', '101300 C 7600.00'], true, 'Ouverture');
        $this->entry($dossier, 'ACH', '2026-01-08', 'FA-2601-0012', ['607000 D 3465.10', '445660 D 693.02', '401000/F0001 C 4158.12'], true, 'Facture Scierie');
        $payment = $this->entry($dossier, 'BQ', '2026-01-20', 'VIR-SCIE', ['401000/F0001 D 2400.00', '512000 C 2400.00'], true, 'Règlement Scierie');
        $this->entry($dossier, 'OD', '2026-02-01', 'OD-01', ['625100 D 50.00', '512000 C 50.00'], false, 'Déplacement');
        static::getContainer()->get(Lettering::class)->letter($dossier, [(int) $opening->getLines()[1]->getId(), (int) $payment->getLines()[0]->getId()], 'test');
        static::getContainer()->get(DossierContext::class)->leave();
        $this->moveDate($dossier, $date);

        return [$client, $dossier];
    }

    private function moveDate(Dossier $dossier, string $date): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $managed = $entityManager->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('The dossier.');
        $managed->moveDate(new \DateTimeImmutable($date), new \DateTimeImmutable('2026-11-29 09:00'));
        $entityManager->flush();
    }

    private function post(KernelBrowser $client, string $path, string $token): void
    {
        $client->request('POST', $path, ['_token' => $token]);
        self::assertResponseStatusCodeSame(303);
        $client->followRedirect();
    }

    private function period(Dossier $dossier, string $day): \App\Entity\Dossier\Period
    {
        return $this->within($dossier, fn () => static::getContainer()->get(PeriodRepository::class)->findAt($dossier, new \DateTimeImmutable($day))) ?? throw new \LogicException($day);
    }

    private function me(): User
    {
        return static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'prof.martin']) ?? throw new \LogicException('prof.martin signed in.');
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function within(Dossier $dossier, callable $work): mixed
    {
        return static::getContainer()->get(DossierContext::class)->within($dossier, $work);
    }
}
