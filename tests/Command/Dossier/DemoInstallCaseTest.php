<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Command\Dossier\DemoInstallCommand;
use App\Entity\Accounting\Entry;
use App\Entity\Accounting\EntryLine;
use App\Entity\Dossier\Dossier;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DossierKind;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Service\Dossier\Copy\CopyPlan;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\CanonicalDossierExport;
use App\Tests\Support\DossierFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:demo:install --case` installs another company by its folder (step 9B.1): the trial case
 * `tests/Fixtures/Cases/mini/`, two employees under IDCC 3222, one month, most of its parts empty.
 */
final class DemoInstallCaseTest extends KernelTestCase
{
    private const string TITLE = 'Mésange, à-nouveaux 2026';

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-22 10:00'));
    }

    public function testInstallsACaseOnceBesideTheDemonstration(): void
    {
        $before = \count($this->titles());
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--case' => 'mini']));
        self::assertStringContainsString('Atelier Mésange SARL (Mésange, à-nouveaux 2026) installé', self::display($tester));
        self::assertCount($before + 1, $this->titles(), 'Un seul modèle : year.yaml est vide.');

        self::assertSame(Command::SUCCESS, $tester->execute(['--case' => 'mini']));
        self::assertStringContainsString('Le cas mini est déjà installé', self::display($tester));
        self::assertCount($before + 1, $this->titles());
    }

    public function testAllInstallsTheDemonstrationThenEveryCase(): void
    {
        self::getContainer()->get(DemoInstaller::class)->installTemplate('test', new \DateTimeImmutable('2026-12-22 10:00'));
        self::getContainer()->get(DemoInstaller::class)->installYearTemplate('test', new \DateTimeImmutable('2026-12-22 10:00'));
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--case' => 'all']));

        self::assertMatchesRegularExpression('/Le dossier de démonstration est déjà installé.*exercice 2026, est déjà installé.*Atelier Mésange SARL .* installé/u', self::display($tester));
        self::assertContains(self::TITLE, $this->titles());
    }

    public function testAnUnknownCaseIsRefusedAndNamesThoseThere(): void
    {
        $before = $this->titles();
        foreach (['fournil', '../mini', ''] as $slug) {
            $tester = $this->tester();
            self::assertSame(Command::INVALID, $tester->execute(['--case' => $slug]));
            self::assertStringContainsString('Cas présents : mini.', self::display($tester));
        }
        self::assertSame($before, $this->titles());
    }

    public function testItsBooksAndItsPayrollAreItsFiles(): void
    {
        $dossier = $this->install();
        self::assertSame(['2026-01-31', DossierKind::Template], [$dossier->getDossierDate()->format('Y-m-d'), $dossier->getKind()]);

        self::getContainer()->get(DossierContext::class)->within($dossier, function () use ($dossier): void {
            self::assertSame('3222', self::getContainer()->get(PayrollEstablishmentRepository::class)->findOneBy(['dossier' => $dossier])?->getAgreement()?->getIdcc());
            $entries = [];
            foreach (self::getContainer()->get(EntryRepository::class)->findBy([], ['id' => 'ASC']) as $entry) {
                self::assertSame($entry->totalDebit()->cents, $entry->totalCredit()->cents, $entry->getDocument());
                $entries[$entry->getDocument()] = $entry;
            }
            // Its four entries, the payroll's of January and the transfer of the salaries.
            self::assertCount(6, $entries);
            // 2 000,00 for Marc Copeau and 1 300,00 for Léa Rabot, neither with three years of service: 3 300,00.
            self::assertSame(330_000, self::debit($entries['PAIE-2026-01'], '641100'));
            // Paid from the bank payroll.yaml names, « BMF ».
            $transfers = array_values(array_filter($entries, static fn (Entry $entry): bool => 'BMF' === $entry->getJournal()->getCode() && 'VIR-0001' !== $entry->getDocument()));
            self::assertCount(1, $transfers);
            self::assertSame('2026-01-30', $transfers[0]->getEntryDate()->format('Y-m-d'));
            self::assertFalse($entries['FV-2026-0001']->isValidated(), 'La vente de janvier reste au brouillard.');
        });
    }

    public function testItIsCopiedWhole(): void
    {
        $source = $this->install();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $copy = new Dossier(DossierKind::Snapshot, DossierFixtures::company('Autre société'), new \DateTimeImmutable('2026-01-31'), null, null, new \DateTimeImmutable('2026-12-22 10:30'), null);
        $entityManager->persist($copy);
        $entityManager->flush();

        self::getContainer()->get(DossierCopier::class)->copy($source, $copy, CopyKind::Snapshot);

        $export = new CanonicalDossierExport(self::getContainer()->get(Connection::class), self::getContainer()->get(CopyPlan::class), self::getContainer()->get(DossierCopier::class));
        self::assertSame($export->of($source), $export->of($copy));
    }

    private function install(): Dossier
    {
        self::assertSame(Command::SUCCESS, $this->tester()->execute(['--case' => 'mini']));
        foreach (self::getContainer()->get(DossierRepository::class)->findCommonTemplates() as $template) {
            if (self::TITLE === $template->getLibraryTitle()) {
                return $template;
            }
        }

        throw new \LogicException('The case is installed.');
    }

    /** The command on the test's cases, those of fixtures/cases/ left apart. */
    private function tester(): CommandTester
    {
        return new CommandTester(new DemoInstallCommand(self::getContainer()->get(DemoInstaller::class), new MockClock('2026-12-22 10:00'), new DossierCases(\dirname(__DIR__, 2).'/Fixtures/Cases')));
    }

    /** @return list<string> the common library's titles */
    private function titles(): array
    {
        return array_map(static fn (Dossier $template): string => (string) $template->getLibraryTitle(), self::getContainer()->get(DossierRepository::class)->findCommonTemplates());
    }

    /** The console wraps its messages at its width. */
    private static function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private static function debit(Entry $entry, string $account): int
    {
        return array_sum(array_map(static fn (EntryLine $line): int => $account === $line->getAccount()->getNumber() ? $line->getDebit()->cents : 0, $entry->getLines()));
    }
}
