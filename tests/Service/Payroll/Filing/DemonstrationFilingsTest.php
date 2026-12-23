<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\MonthlyFilingState;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Payroll\Declaration\DsnStatements;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\MonthlyFilingControls;
use App\Service\Payroll\Filing\SocialFilings;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The delivered companies on the simulated social portal (lot 13, step 13.1): the DSN of each of their months is free of
 * anomaly the day it is due, reads back from the database as it was, and holds no database id; a dossier nobody filed
 * from says « Non déposée » however late it is. Then two tabs filing the same month: one filing.
 */
final class DemonstrationFilingsTest extends KernelTestCase
{
    /** @return iterable<string, array{?string}> the case, null for the demonstration */
    public static function companies(): iterable
    {
        yield 'Menuiserie Vasseur' => [null];
        yield 'Expertise Trois Rivières' => ['trois-rivieres'];
        yield 'Alvéole Ingénierie' => ['alveole'];
    }

    #[DataProvider('companies')]
    public function testEveryMonthWouldBeAccepted(?string $case): void
    {
        $dossier = $this->yearTemplate($case);
        self::getContainer()->get(DossierContext::class)->within($dossier, function () use ($dossier): void {
            $filings = self::getContainer()->get(SocialFilings::class);
            $months = $filings->months($dossier);
            self::assertGreaterThanOrEqual(12, \count($months));
            foreach ($months as $month) {
                $period = $month->format('Y-m');
                $sheet = $filings->sheet($dossier, $month);
                $content = $sheet->content;
                self::assertNotNull($content, $period);
                self::assertSame([], $sheet->missing, $period);
                self::assertSame([], MonthlyFilingControls::of($content, $sheet->dueOn, $sheet->dueOn), $period);
                self::assertSame(MonthlyFilingState::NotFiled, $sheet->state(), $period);
                self::assertTrue(self::getContainer()->get(DsnStatements::class)->of($dossier, $month)->holds(), $period.': the checks of the preparatory state, which a construction reads.');

                $json = json_encode($content->toArray(), \JSON_THROW_ON_ERROR);
                self::assertDoesNotMatchRegularExpression('/"[a-zA-Z]*[iI]d"\s*:/', $json, 'Matricules and numbers, never a database id.');
                $read = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
                self::assertIsArray($read);
                self::assertSame($content->toArray(), MonthlyFilingContent::fromArray($read)->toArray(), $period);
            }
        });
    }

    public function testTwoTabsMakeOneFiling(): void
    {
        $dossier = $this->yearTemplate(null);
        $month = new \DateTimeImmutable('2026-12-01');
        $other = new \App\Kernel('test', false);
        $other->boot();
        // The test container exists in the test environment only; PHPStan reads the dev one.
        $container = $other->getContainer()->get('test.service_container'); // @phpstan-ignore symfonyContainer.serviceNotFound
        \assert($container instanceof ContainerInterface);
        $theirDossier = $container->get(EntityManagerInterface::class)->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('Installed.');

        self::getContainer()->get(DossierContext::class)->within($dossier, static function () use ($container, $theirDossier, $dossier, $month): void {
            $mine = self::getContainer()->get(SocialFilings::class);
            // This tab has read the month: nothing filed yet.
            self::assertNull($mine->sheet($dossier, $month)->last());
            $theirs = $container->get(DossierContext::class)->within($theirDossier, static fn () => $container->get(SocialFilings::class)->file($theirDossier, $month, null, 'test'));
            self::assertSame('DSN-2026-000001', $theirs->filing?->getNumber());

            $second = $mine->file($dossier, $month, null, 'test');
            self::assertTrue($second->already);
            self::assertSame('DSN-2026-000001', $second->filing?->getNumber());
            self::assertCount(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(SocialFiling::class)->findBy(['dossier' => $dossier]));

            // Asked again on purpose, it replaces the first: the same civil month, the next rank.
            $third = $mine->file($dossier, $month, 'DSN-2026-000001', 'test')->filing;
            self::assertSame(['DSN-2026-000002', 'DSN-2026-000001', 2], [$third?->getNumber(), $third?->getReplacesNumber(), $third?->getSequence()]);
        });
        $other->shutdown();
    }

    private function yearTemplate(?string $case): Dossier
    {
        self::bootKernel();
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        self::getContainer()->get(RegulatorySync::class)->run($at);
        $installer = self::getContainer()->get(DemoInstaller::class);
        if (null !== $case) {
            $installer = $installer->from(self::getContainer()->get(DossierCases::class)->find($case) ?? throw new \LogicException('The case is there.'));
        }
        $installer->installYearTemplate('test', $at);

        return $installer->findYearTemplate() ?? throw new \LogicException('The year template is installed.');
    }
}
