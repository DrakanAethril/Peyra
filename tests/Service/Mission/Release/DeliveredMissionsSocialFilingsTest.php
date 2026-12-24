<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Release;

use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Mission\Release\ReleaseMissionInstall;
use App\Service\Regulatory\RegulatorySync;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The missions made before the simulated DSN ask nothing of it (lot 13, step 13.5), the four that are about it one
 * accepted filing each and the task it ticks (step 13.6), the Auberge's September two (step 9D.C), Le Panier des Sucs' sick leave one (step 9E.D). The thirty-five others of the five
 * companies, all installed with their answer keys, expect no filing - payroll missions included, whose keys validate a
 * whole month -, hold none from their starting point, and none of their tasks waits for one. So the correction, the
 * answer key and the student's page say what they said.
 */
final class DeliveredMissionsSocialFilingsTest extends KernelTestCase
{
    private const array ABOUT_IT = [
        'demo:payroll:dsn' => [['monthly'], 'dsn_filed'],
        'demo:payroll:fixed-term-end' => [['contract_end'], 'event_reported'],
        'trois-rivieres:payroll:sick-leave' => [['sick_leave'], 'event_reported'],
        'alveole:payroll:rejected-dsn' => [['monthly'], 'dsn_filed'],
        'hautes-fourmes:payroll:seasonal' => [['sick_leave', 'contract_end'], 'event_reported'],
        'panier-des-sucs:payroll:sickness' => [['sick_leave'], 'event_reported'],
    ];

    public function testOnlyTheSixAboutItExpectAFiling(): void
    {
        self::bootKernel();
        $now = new \DateTimeImmutable('2026-12-24 10:00');
        $container = self::getContainer();
        $container->get(RegulatorySync::class)->run($now);
        $cases = $container->get(DossierCases::class);
        foreach ([$container->get(DossierSource::class), ...array_map($cases->find(...), $cases->slugs())] as $source) {
            self::assertInstanceOf(DossierSource::class, $source);
            $installer = $container->get(DemoInstaller::class)->from($source);
            $installer->installTemplate('test', $now);
            $installer->installYearTemplate('test', $now);
        }

        $said = $container->get(ReleaseMissionInstall::class)->run($now);
        self::assertSame([41, [], []], [\count($said['installed']), $said['waiting'], $said['failed']]);
        $missions = $container->get(MissionRepository::class)->findCommon();
        self::assertCount(41, $missions);
        $about = [];
        foreach ($missions as $mission) {
            $key = $container->get(MissionAnswerKeyRepository::class)->findOneByMission($mission);
            self::assertTrue($key?->isRecorded(), $mission->getTitle());
            $asked = self::ABOUT_IT[$mission->getDeliveredAs() ?? ''] ?? null;
            if (null !== $asked) {
                $about[] = $mission->getDeliveredAs();
                self::assertSame([$asked[0], []], [array_column($key->getSocialFilings() ?? [], 'nature'), $key->getSocialFilingBaseline()], $mission->getTitle());
                self::assertContains($asked[1], array_column($mission->getTasks(), 'check'), $mission->getTitle());
                continue;
            }
            self::assertSame([[], []], [$key->getSocialFilings(), $key->getSocialFilingBaseline()], $mission->getTitle());
            self::assertSame([], array_intersect([MissionTaskCheck::DsnFiled->value, MissionTaskCheck::EventReported->value], array_column($mission->getTasks(), 'check')), $mission->getTitle());
        }
        self::assertEqualsCanonicalizing(array_keys(self::ABOUT_IT), $about);
    }
}
