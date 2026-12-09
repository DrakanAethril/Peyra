<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Construction;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\User;
use App\Enum\Banking\PaymentDirection;
use App\Enum\Dossier\BuildRefusalCode;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Dossier\DossierBuildState;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Tax\VatReturnState;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Banking\Payment\Payments;
use App\Service\Dossier\Build\Check\DossierBuildCheck;
use App\Service\Dossier\Build\Construction\DossierBuildChecking;
use App\Service\Dossier\Build\Construction\DossierBuildRefused;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Tax\Vat\VatReturns;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * « Prolonger » (lot 10, step 10.10b, conception § 17.5.7): a construction made from a copy of a published template,
 * whose company and opening are the template's at its date. `mini`, built and published, prolonged by March: its
 * chunks `societe` and `ouverture` refused, a scenario without the date it moves to refused, then March installed from
 * where February left the copy - the February purchase settled, the VAT of February the copy left prepared, filed and
 * paid -, and the prolonged template checked green.
 */
final class DossierBuildProlongTest extends KernelTestCase
{
    private const string AT = '2026-12-09 15:00';

    private EntityManagerInterface $entityManager;
    private User $teacher;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->teacher = new User('uid:prolongateur', 'prolongateur', 'Prolongateur', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher'], new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->persist($this->teacher);
        $this->entityManager->flush();
    }

    public function testMiniIsProlongedByMarchAndCheckedGreen(): void
    {
        $source = $this->publishedMini();

        $build = $this->builds()->continueFrom($this->teacher(), $source, 'Lumen, premier trimestre 2026', 12, new \DateTimeImmutable(self::AT));
        self::assertSame(DossierBuildState::Building, $build->getState());
        $copy = $this->template($build);
        self::assertNotSame($source->getId(), $copy->getId());
        self::assertSame('2026-02-28', $copy->getDossierDate()->format('Y-m-d'));
        self::assertSame('Lumen, premier trimestre 2026', $copy->getLibraryTitle());

        $refused = $this->refused($build, $this->json('mini', 'societe'));
        self::assertSame(BuildRefusalCode::OutOfOrder, $refused->code);
        $refused = $this->refused($build, $this->json('mini', 'ouverture'));
        self::assertSame(BuildRefusalCode::OutOfOrder, $refused->code);
        $refused = $this->refused($build, str_replace('"dossier_date": "2026-03-31",', '', $this->json('mini-mars', 'scenario')));
        self::assertSame(BuildRefusalCode::DossierDate, $refused->code);
        self::assertSame('dossier_date', $refused->path);
        $refused = $this->refused($build, str_replace('"unreconciled_from": "2026-02-16"', '"brouillard_from": "2026-03-30"', $this->json('mini-mars', 'scenario')));
        self::assertSame(BuildRefusalCode::UnbookedReconciled, $refused->code);
        $refused = $this->refused($build, $this->json('mini-mars', 'operations-2026-03'));
        self::assertSame(BuildRefusalCode::OutOfOrder, $refused->code, 'Le scénario vient d’abord.');

        $this->add($build, $this->json('mini-mars', 'scenario'));
        self::assertSame('2026-03-31', $this->template($build)->getDossierDate()->format('Y-m-d'));
        $this->add($build, $this->json('mini-mars', 'paie-2026-03'));
        $march = $this->add($build, $this->json('mini-mars', 'operations-2026-03'));
        self::assertSame(['2026-03'], $march->getAssembled());

        $states = $this->vatStates($build);
        self::assertSame(VatReturnState::Filed, $states['2026-02'] ?? null, 'La TVA de février, laissée par le modèle, est faite au premier mois ajouté.');
        self::assertSame(VatReturnState::Prepared, $states['2026-03'] ?? null);
        $dues = $this->dues($build);
        self::assertNotContains('MV-26-0019', $dues, 'La farine de février, due au modèle, est réglée en mars.');
        self::assertContains('MV-26-0031', $dues);

        $this->builds()->finish($this->teacher(), $this->build($build), 12, new \DateTimeImmutable(self::AT));
        $this->advance($build);
        self::getContainer()->get(DossierBuildChecking::class)->run((int) $build->getId(), new \DateTimeImmutable(self::AT));
        $checked = $this->build($build);
        self::assertSame(DossierBuildState::ToReview, $checked->getState(), json_encode($checked->getLastCheck(), \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT) ?: '');
        self::assertCount(9, \is_array($checked->getLastCheck()['lines'] ?? null) ? $checked->getLastCheck()['lines'] : []);
    }

    /** Vasseur, the demonstration's template at 31/03, is read as a base: its company, its payroll, its dues. */
    public function testVasseurIsProlongedByApril(): void
    {
        $vasseur = self::getContainer()->get(DemoInstaller::class)->installTemplate('test', new \DateTimeImmutable(self::AT)) ?? self::getContainer()->get(DemoInstaller::class)->findTemplate();
        self::assertNotNull($vasseur);

        $build = $this->builds()->continueFrom($this->teacher(), $vasseur, 'Vasseur, avril 2026', null, new \DateTimeImmutable(self::AT));
        $base = $build->getBase() ?? [];
        self::assertSame('2026-03-31', $base['date'] ?? null);

        $this->add($build, $this->json('vasseur-avril', 'scenario'));
        $this->add($build, $this->json('vasseur-avril', 'paie-2026-04'));
        $april = $this->add($build, $this->json('vasseur-avril', 'operations-2026-04'));
        self::assertSame(['2026-04'], $april->getAssembled());
        $dues = $this->dues($build);
        self::assertNotContains('FA-2603-0127', $dues, 'La facture de mars de la Scierie, due au modèle, est réglée en avril.');
        self::assertNotContains('FV-2026-0001', $dues, 'Les Girard ont payé.');
        self::assertContains('FA-2604-0201', $dues);
        self::assertSame(VatReturnState::Filed, $this->vatStates($build)['2026-03'] ?? null, 'La TVA de mars est déposée et payée en avril.');

        $this->builds()->finish($this->teacher(), $this->build($build), null, new \DateTimeImmutable(self::AT));
        $this->advance($build);
        self::getContainer()->get(DossierBuildChecking::class)->run((int) $build->getId(), new \DateTimeImmutable(self::AT));
        // What the check finds red is the demonstration's own (A-VERIFIER 10.10b): no statement on BQ2, an opening stock
        // that its accounts do not give; the month the prolongation added is green.
        $red = [];
        foreach (\is_array($this->build($build)->getLastCheck()['lines'] ?? null) ? $this->build($build)->getLastCheck()['lines'] : [] as $line) {
            if (\is_array($line) && false === ($line['green'] ?? null)) {
                $red[] = \is_string($line['code'] ?? null) ? $line['code'] : '';
            }
        }
        self::assertSame([DossierBuildCheck::BANK, DossierBuildCheck::ASSETS], $red);
    }

    /** `mini` built, checked and published: a template one prolongs. */
    private function publishedMini(): Dossier
    {
        $build = $this->builds()->create($this->teacher(), $this->json('mini', 'societe'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');
        $this->advance($build);
        foreach (['ouverture', 'scenario', 'paie-2026-01', 'operations-2026-01', 'operations-2026-02', 'paie-2026-02', 'missions'] as $chunk) {
            $this->add($build, $this->json('mini', $chunk));
        }
        try {
            $this->builds()->continueFrom($this->teacher(), $this->template($build), 'Trop tôt', 12, new \DateTimeImmutable(self::AT));
            self::fail('Un modèle en construction ne se prolonge pas.');
        } catch (DossierBuildRefused $refused) {
            self::assertStringContainsString('encore en construction', $refused->getMessage());
        }
        $this->builds()->finish($this->teacher(), $this->build($build), 12, new \DateTimeImmutable(self::AT));
        $this->advance($build);
        self::getContainer()->get(DossierBuildChecking::class)->run((int) $build->getId(), new \DateTimeImmutable(self::AT));
        $this->builds()->publish($this->teacher(), $this->build($build), true, true, 12, new \DateTimeImmutable(self::AT));

        return $this->template($build);
    }

    private function refused(DossierBuild $build, string $json): BuildRefusal
    {
        $refusal = $this->builds()->add($this->teacher(), $this->build($build), $json, 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(BuildRefusal::class, $refusal);

        return $refusal;
    }

    /** @return list<string> the pièces of the invoices still due, by customers and to suppliers */
    private function dues(DossierBuild $build): array
    {
        $template = $this->template($build);

        return self::getContainer()->get(DossierContext::class)->within($template, static function () use ($template): array {
            $documents = [];
            foreach ([PaymentDirection::Receipt, PaymentDirection::Disbursement] as $direction) {
                foreach (self::getContainer()->get(Payments::class)->openInvoicesOf($template, $direction) as $invoices) {
                    foreach ($invoices as $invoice) {
                        $documents[] = $invoice->entry->getDocument();
                    }
                }
            }
            sort($documents);

            return $documents;
        });
    }

    /** @return array<string, VatReturnState> each VAT period's state, by its first month */
    private function vatStates(DossierBuild $build): array
    {
        $template = $this->template($build);

        return self::getContainer()->get(DossierContext::class)->within($template, static function () use ($template): array {
            $states = [];
            foreach (self::getContainer()->get(VatReturns::class)->periods($template) as $row) {
                $states[$row['period']->start->format('Y-m')] = $row['state'];
            }

            return $states;
        });
    }

    private function teacher(): User
    {
        return $this->teacher = $this->entityManager->find(User::class, $this->teacher->getId()) ?? throw new \LogicException('The teacher is there.');
    }

    private function add(DossierBuild $build, string $json): DossierBuildChunk
    {
        $chunk = $this->builds()->add($this->teacher(), $this->build($build), $json, 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuildChunk::class, $chunk, $chunk instanceof BuildRefusal ? $chunk->path.' : '.$chunk->message : '');
        $this->advance($build);
        $installed = self::getContainer()->get(DossierBuildChunkRepository::class)->findByBuild($this->build($build))[$chunk->getRank() - 1];
        self::assertSame(DossierBuildChunkState::Installed, $installed->getState(), (string) $installed->getFailure());

        return $installed;
    }

    private function advance(DossierBuild $build): void
    {
        $runner = self::getContainer()->get(DossierBuildRunner::class);
        for ($i = 0; $i < 20 && $runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)); ++$i) {
        }
    }

    private function builds(): DossierBuilds
    {
        return self::getContainer()->get(DossierBuilds::class);
    }

    private function build(DossierBuild $build): DossierBuild
    {
        return $this->entityManager->find(DossierBuild::class, $build->getId()) ?? throw new \LogicException('The construction.');
    }

    private function template(DossierBuild $build): Dossier
    {
        return $this->entityManager->find(Dossier::class, $build->getTemplate()->getId()) ?? throw new \LogicException('The template.');
    }

    private function json(string $corpus, string $chunk): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 4).'/Fixtures/Build/'.$corpus.'/'.$chunk.'.json');
    }
}
