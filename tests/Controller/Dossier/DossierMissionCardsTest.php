<?php

declare(strict_types=1);

namespace App\Tests\Controller\Dossier;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\ClassLevel;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\DossierMissionCards;
use App\Service\Mission\Play\StudentMissions;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The mission on the cards of « Mes dossiers » (design-ux.md § 3.2, « mission en cours »). Inès holds four
 * dossiers: one no distribution made (no mission line), one whose distribution was given two missions
 * (« Mission 2 », the latest, still to hand in), one whose mission is past its due date (« en retard »),
 * one handed in whose correction prof.durand published (« Rendue », « Ma correction »). The ranks the
 * list counts are rankOf()'s.
 */
final class DossierMissionCardsTest extends WebTestCase
{
    use SavesDossiers;
    use SignsIn;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $durand;
    private User $ines;
    private SchoolClass $schoolClass;

    public function testEachCardNamesTheMissionItsDossierPlays(): void
    {
        $now = new \DateTimeImmutable();
        $this->school();
        $this->savedDossier(DossierKind::Student, $this->ines, null, 'Cartes Sans Mission');

        $chained = $this->distributed('Cartes Deux Missions');
        $this->give($chained, 'Mars, les achats', $now->modify('-3 days'), $now->modify('-2 days'));
        $this->give($chained, 'Avril, les ventes', $now->modify('-1 day'), $now->modify('+1 week'));

        $late = $this->distributed('Cartes En Retard');
        $this->give($late, 'Février, la banque', $now->modify('-1 week'), $now->modify('-1 day'));

        $copy = $this->distributed('Cartes Rendue');
        $handedIn = $this->give($copy, 'Janvier, la TVA', $now->modify('-1 week'), $now->modify('+1 day'));
        $this->client->getContainer()->get(StudentMissions::class)->submit($copy[1], $this->ines, $now->modify('-1 hour'));
        $handedIn->publishCorrection($this->durand, $now);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/dossiers');
        self::assertResponseIsSuccessful();

        $none = $this->card($crawler, 'Cartes Sans Mission');
        self::assertStringNotContainsString('Mission en cours', $none->text());
        self::assertCount(1, $none->filter('.px-card__foot a.px-btn'), 'Ouvrir, et rien d’autre.');

        $second = $this->card($crawler, 'Cartes Deux Missions');
        self::assertSame('Mission 2 · Avril, les ventes', $this->fact($second, 'Mission en cours'));
        self::assertStringStartsWith('le '.$now->modify('+1 week')->format('d/m/Y').' à ', $this->fact($second, 'À rendre'));
        self::assertStringNotContainsString('en retard', $second->text());
        self::assertStringNotContainsString('Mars, les achats', $second->text(), 'Only the latest mission given.');

        $overdue = $this->card($crawler, 'Cartes En Retard');
        self::assertSame('Mission 1 · Février, la banque', $this->fact($overdue, 'Mission en cours'));
        self::assertSame('en retard', trim($overdue->filter('.px-badge')->text()));

        $done = $this->card($crawler, 'Cartes Rendue');
        self::assertSame('Mission 1 · Janvier, la TVA', $this->fact($done, 'Mission en cours'));
        self::assertStringStartsWith('le '.$now->modify('-1 hour')->format('d/m/Y').' à ', $this->fact($done, 'Rendue'));
        self::assertStringNotContainsString('À rendre', $done->text());
        $correction = $done->filter('.px-card__foot a.px-btn')->last();
        self::assertSame('Ma correction', trim($correction->text()));
        $this->client->request('GET', (string) $correction->attr('href'));
        self::assertResponseIsSuccessful();

        $cards = $this->client->getContainer()->get(DossierMissionCards::class)->of([$chained[1], $late[1], $copy[1]], $now);
        $ranks = $this->client->getContainer()->get(MissionAssignmentRepository::class);
        foreach ($cards as $card) {
            self::assertSame($ranks->rankOf($card->assignment), $card->rank, 'The list counts as the banner does.');
        }
    }

    private function school(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->submitLogin($this->client, 'prof.durand');
        $durand = $this->account($this->client, 'prof.durand');
        $this->signOut($this->client);
        $this->submitLogin($this->client, 'ines.morel');
        $ines = $this->account($this->client, 'ines.morel');
        $this->entityManager = $this->client->getContainer()->get(EntityManagerInterface::class);
        $durand = $this->entityManager->find(User::class, $durand?->getId());
        \assert($durand instanceof User && $ines instanceof User);
        [$this->durand, $this->ines] = [$durand, $ines];

        $at = new \DateTimeImmutable('2026-11-28 10:00');
        $year = new SchoolYear(new \DateTimeImmutable('2036-09-01'), new \DateTimeImmutable('2037-08-31'), $at);
        $this->schoolClass = new SchoolClass($year, 'BTS CG 1 cartes', ClassLevel::First, $at);
        $this->entityManager->persist($year);
        $this->entityManager->persist($this->schoolClass);
        $this->entityManager->flush();
    }

    /** @return array{0: Distribution, 1: Dossier} a distribution of a template of prof.durand and Inès's copy */
    private function distributed(string $denomination): array
    {
        $at = new \DateTimeImmutable('2026-11-28 10:00');
        $template = $this->savedDossier(DossierKind::Template, $this->durand, null, $denomination);
        $copy = $this->savedDossier(DossierKind::Student, $this->ines, null, $denomination);
        $distribution = new Distribution($template, $this->durand, $this->schoolClass, DistributionMode::Individual, new \DateTimeImmutable('2026-03-15'), $at);
        $line = DistributionCopy::forStudent($distribution, $this->ines);
        $line->markReady($copy, $at);
        $this->entityManager->persist($distribution);
        $this->entityManager->persist($line);
        $this->entityManager->flush();

        return [$distribution, $copy];
    }

    /** @param array{0: Distribution, 1: Dossier} $distributed */
    private function give(array $distributed, string $title, \DateTimeImmutable $givenAt, \DateTimeImmutable $dueAt): MissionAssignment
    {
        $template = $distributed[0]->getTemplate();
        \assert($template instanceof Dossier);
        $mission = $this->client->getContainer()->get(MissionSheet::class)->create($template, $title, $this->durand, $givenAt);

        return $this->client->getContainer()->get(MissionAssignments::class)->give($mission, $distributed[0], $dueAt, $this->durand, $givenAt);
    }

    /** The text of the card's fact named by its term (`<dt>`). */
    private function fact(Crawler $card, string $term): string
    {
        $terms = $card->filter('.px-facts dt')->each(static fn (Crawler $dt): string => trim($dt->text()));
        $index = array_search($term, $terms, true);
        self::assertIsInt($index, $term);

        return trim($card->filter('.px-facts dd')->eq($index)->text());
    }

    private function card(Crawler $crawler, string $denomination): Crawler
    {
        $card = $crawler->filter('.px-dossiers .px-card')->reduce(static fn (Crawler $card): bool => str_contains($card->filter('.px-card__head')->text(), $denomination));
        self::assertCount(1, $card, $denomination);

        return $card;
    }
}
