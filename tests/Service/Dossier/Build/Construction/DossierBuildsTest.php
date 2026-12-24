<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Construction;

use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\User;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\JournalType;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Dossier\DossierBuildState;
use App\Enum\Dossier\RestorePointOrigin;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Dossier\RestorePointRepository;
use App\Repository\Inventory\ArticleRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Dossier\Build\Construction\DossierBuildQueue;
use App\Service\Dossier\Build\Construction\DossierBuildRefused;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\DossierContext;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A construction « Avec Claude » made from its chunk `societe` (lot 10, step 10.6a): the corpus `mini` and Vasseur's
 * January open their template - VAT number computed, read only while built - and install their company through the
 * doors, after a step point outside the limit; a refused chunk writes nothing; three constructions at once; a failure
 * in the middle of a pass, and a pass that died, take the template back to the step point.
 */
final class DossierBuildsTest extends KernelTestCase
{
    private const string AT = '2026-12-09 10:00';

    private EntityManagerInterface $entityManager;
    private User $teacher;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->teacher = new User('uid:batisseur', 'batisseur', 'Bâtisseur', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher'], new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->persist($this->teacher);
        $this->entityManager->flush();
    }

    public function testTheMiniCorpusInstallsItsCompany(): void
    {
        $build = $this->created('mini');
        $template = $build->getTemplate();

        self::assertSame(DossierBuildState::Building, $template->getBuildState());
        self::assertTrue($template->isBuildReadOnly());
        self::assertNull($template->getRegulatoryAsOf(), 'Un dossier construit lit toutes les valeurs réglementaires (étape 9D.5b).');
        self::assertSame('FR54999300125', $template->getCompany()->getVatNumber(), 'Peyra calcule la clé du numéro de TVA.');

        $this->advance($build);
        $template = $this->template($build);
        $chunk = $this->chunks($build)[0];
        self::assertSame(DossierBuildChunkState::Installed, $chunk->getState());
        self::assertSame('Lumen, janvier et février 2026', $template->getLibraryTitle());
        self::assertSame(['2025', '2026'], $this->exerciseCodes($template));
        self::assertSame('Banque Lumen (fictive)', $this->account($template, '512110'));
        self::assertSame('Achats de farines', $this->account($template, '601100'));
        self::assertSame(['AN', 'ACH', 'BQ1', 'CA', 'OD', 'VTE'], $this->sorted($this->journalCodes($template), ['AN', 'ACH', 'BQ1', 'CA', 'OD', 'VTE']));
        self::assertSame(['C0001', 'F0001'], $this->thirdPartyCodes($template));
        self::assertSame(['FARINE', 'PAIN'], $this->articleCodes($template));
        self::assertSame(DossierBuildState::Building, $template->getBuildState(), 'La construction attend l’ouverture.');
        self::assertIsArray($this->entityManager->find(DossierBuild::class, $build->getId())?->getLastReport());

        $point = $chunk->getStepPoint();
        self::assertNotNull($point);
        self::assertSame(RestorePointOrigin::BuildStep, $point->getOrigin());
        self::assertSame('Avant le morceau n° 1 (Société)', $point->getName());
        self::assertTrue($point->isReady());
        self::assertSame(0, self::getContainer()->get(RestorePointRepository::class)->countAgainstLimit($template), 'Un point d’étape est hors de la limite de dix.');
    }

    public function testVasseursJanuaryInstallsItsCompany(): void
    {
        $build = $this->created('vasseur-janvier');
        self::assertSame('FR36999412736', $build->getTemplate()->getCompany()->getVatNumber(), 'Le numéro de company.yaml.');

        $this->advance($build);
        $template = $this->template($build);
        self::assertSame(DossierBuildChunkState::Installed, $this->chunks($build)[0]->getState());
        self::assertSame('Vasseur, janvier 2026', $template->getLibraryTitle());
        self::assertSame(['2025', '2026'], $this->exerciseCodes($template));
        self::assertCount(46, $this->thirdPartyCodes($template));
        self::assertCount(58, $this->articleCodes($template));
        self::assertSame('Emprunt Banque Populaire 2023 (fourgon, plaqueuse)', $this->account($template, '164100'));
        self::assertContains('BQ2', $this->journalCodes($template));
    }

    public function testAnAnalyticStructureIsInstalledThroughItsDoor(): void
    {
        $document = $this->document('mini');
        $document['analytics'] = ['axes' => [['code' => 'RAYON', 'label' => 'Rayons', 'sections' => [['code' => 'PAIN', 'label' => 'Pains'], ['code' => 'VIEN', 'label' => 'Viennoiseries']]]]];
        $build = $this->builds()->create($this->teacher, $document, null, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build);

        $this->advance($build);
        self::assertSame([DossierBuildChunkState::Installed, null], [$this->chunks($build)[0]->getState(), $this->chunks($build)[0]->getFailure()]);
        $sections = self::getContainer()->get(DossierContext::class)->within($this->template($build), fn (): array => $this->entityManager->getConnection()->fetchFirstColumn('SELECT s.code FROM analytic_section s JOIN analytic_axis a ON a.id = s.axis_id WHERE a.dossier_id = ? ORDER BY s.code', [$build->getTemplate()->getId()]));
        self::assertSame(['PAIN', 'VIEN'], $sections);
    }

    public function testARefusedChunkWritesNothing(): void
    {
        $document = $this->document('mini');
        $company = $document['company'];
        \assert(\is_array($company));
        $company['siren'] = '123456789';
        $document['company'] = $company;
        $before = $this->entityManager->getRepository(Dossier::class)->count([]);

        $refusal = $this->builds()->create($this->teacher, $document, null, new \DateTimeImmutable(self::AT));

        self::assertInstanceOf(BuildRefusal::class, $refusal);
        self::assertSame($before, $this->entityManager->getRepository(Dossier::class)->count([]));
        self::assertSame([], self::getContainer()->get(DossierBuildQueue::class)->take());
    }

    public function testThreeConstructionsAtOnce(): void
    {
        for ($i = 0; $i < DossierBuilds::BUILDING_LIMIT; ++$i) {
            self::assertInstanceOf(DossierBuild::class, $this->builds()->create($this->teacher, $this->json('mini'), 7, new \DateTimeImmutable(self::AT)));
        }

        $this->expectException(DossierBuildRefused::class);
        $this->builds()->create($this->teacher, $this->json('mini'), 7, new \DateTimeImmutable(self::AT));
    }

    public function testAFailureInTheMiddleOfAPassReturnsToTheStepPoint(): void
    {
        $build = $this->created('mini');
        $runner = self::getContainer()->get(DossierBuildRunner::class);
        self::assertTrue($runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)), 'La première passe pose le point d’étape.');
        // After the point, a third party takes the code C0001: the chunk's chart and journals go in, then its first
        // third party is refused by the sheet - a failure in the middle of the pass.
        $template = $this->template($build);
        self::getContainer()->get(DossierContext::class)->within($template, function () use ($template): void {
            $this->entityManager->persist(new ThirdParty($template, 'C0001', ThirdPartyKind::Customer, 'Intrus'));
            $this->entityManager->flush();
        });

        self::assertFalse($runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)));

        $template = $this->template($build);
        $chunk = $this->chunks($build)[0];
        self::assertSame(DossierBuildChunkState::Failed, $chunk->getState());
        self::assertStringStartsWith('Le tiers C0001 n’a pas pu être installé', (string) $chunk->getFailure());
        self::assertStringEndsWith('Le modèle est revenu à son point d’étape.', (string) $chunk->getFailure());
        self::assertNull($this->account($template, '512110'), 'Le compte ajouté avant l’échec est reparti avec le retour.');
        self::assertNotContains('BQ1', $this->journalCodes($template));
        self::assertSame([], $this->thirdPartyCodes($template), 'L’intrus aussi : il était après le point.');
        self::assertSame(['2026'], $this->exerciseCodes($template));
        self::assertFalse($runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)), 'Un morceau en échec ne se réinstalle pas seul.');
    }

    public function testAPassThatDiedIsTakenBackToThePointAndRunAgain(): void
    {
        $build = $this->created('mini');
        $runner = self::getContainer()->get(DossierBuildRunner::class);
        $runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT));
        // A pass began, wrote a journal, and its worker was killed.
        $chunk = $this->chunks($build)[0];
        $chunk->startInstalling(new \DateTimeImmutable(self::AT));
        $this->entityManager->flush();
        $template = $this->template($build);
        self::getContainer()->get(DossierContext::class)->within($template, function () use ($template): void {
            $this->entityManager->persist(new Journal($template, 'BQ1', 'Écrit à moitié', JournalType::Bank, null));
            $this->entityManager->flush();
        });

        self::assertFalse($runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT), afterAnswer: true), 'Après une réponse, la reprise est laissée à la commande planifiée.');
        self::assertContains('BQ1', $this->journalCodes($this->template($build)));
        self::assertTrue($runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)), 'Retour au point, puis une nouvelle passe.');
        self::assertNotContains('BQ1', $this->journalCodes($this->template($build)));
        $this->advance($build);

        self::assertSame(DossierBuildChunkState::Installed, $this->chunks($build)[0]->getState());
        self::assertSame(['AN', 'ACH', 'BQ1', 'CA', 'OD', 'VTE'], $this->sorted($this->journalCodes($this->template($build)), ['AN', 'ACH', 'BQ1', 'CA', 'OD', 'VTE']));
    }

    public function testTheScheduledCommandInstallsWhatARequestLeft(): void
    {
        $build = $this->created('mini');
        self::getContainer()->get(DossierBuildQueue::class)->take();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:dossier-build:advance'));
        self::assertSame(0, $tester->execute([]));

        self::assertStringContainsString('1 construction(s) traitée(s), 0 corrigé(s) de mission joué(s), 0 contrôle(s) fait(s).', $tester->getDisplay());
        self::assertSame(DossierBuildChunkState::Installed, $this->chunks($build)[0]->getState());
    }

    private function created(string $corpus): DossierBuild
    {
        $build = $this->builds()->create($this->teacher, $this->json($corpus), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');

        return $build;
    }

    private function advance(DossierBuild $build): void
    {
        $runner = self::getContainer()->get(DossierBuildRunner::class);
        for ($i = 0; $i < 10 && $runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)); ++$i) {
        }
    }

    private function builds(): DossierBuilds
    {
        return self::getContainer()->get(DossierBuilds::class);
    }

    private function template(DossierBuild $build): Dossier
    {
        return $this->entityManager->find(Dossier::class, $build->getTemplate()->getId()) ?? throw new \LogicException('The template.');
    }

    /** @return list<DossierBuildChunk> */
    private function chunks(DossierBuild $build): array
    {
        $build = $this->entityManager->find(DossierBuild::class, $build->getId()) ?? throw new \LogicException('The construction.');

        return self::getContainer()->get(DossierBuildChunkRepository::class)->findByBuild($build);
    }

    private function json(string $corpus): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 4).'/Fixtures/Build/'.$corpus.'/societe.json');
    }

    /** @return array<string, mixed> */
    private function document(string $corpus): array
    {
        $data = json_decode($this->json($corpus), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($data));

        /* @var array<string, mixed> */
        return $data;
    }

    /** @return list<string> */
    private function exerciseCodes(Dossier $template): array
    {
        $codes = self::getContainer()->get(DossierContext::class)->within($template, static fn (): array => array_map(static fn ($exercise): string => $exercise->getCode(), self::getContainer()->get(ExerciseRepository::class)->findByDossier($template)));
        sort($codes);

        return $codes;
    }

    private function account(Dossier $template, string $number): ?string
    {
        return self::getContainer()->get(DossierContext::class)->within($template, static fn (): ?string => self::getContainer()->get(AccountRepository::class)->findOneByNumber($template, $number)?->getLabel());
    }

    /** @return list<string> */
    private function journalCodes(Dossier $template): array
    {
        return self::getContainer()->get(DossierContext::class)->within($template, static fn (): array => array_map(static fn ($journal): string => $journal->getCode(), self::getContainer()->get(JournalRepository::class)->findByDossier($template)));
    }

    /** @return list<string> */
    private function thirdPartyCodes(Dossier $template): array
    {
        $codes = self::getContainer()->get(DossierContext::class)->within($template, static fn (): array => array_map(static fn ($thirdParty): string => $thirdParty->getCode(), self::getContainer()->get(ThirdPartyRepository::class)->findByDossier($template)));
        sort($codes);

        return $codes;
    }

    /** @return list<string> */
    private function articleCodes(Dossier $template): array
    {
        $codes = self::getContainer()->get(DossierContext::class)->within($template, static fn (): array => array_map(static fn ($article): string => $article->getCode(), self::getContainer()->get(ArticleRepository::class)->findByDossier($template)));
        sort($codes);

        return $codes;
    }

    /**
     * @param list<string> $codes
     * @param list<string> $order
     *
     * @return list<string>
     */
    private function sorted(array $codes, array $order): array
    {
        usort($codes, static fn (string $a, string $b): int => array_search($a, $order, true) <=> array_search($b, $order, true));

        return $codes;
    }
}
