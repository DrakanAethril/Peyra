<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The administrator's guide (docs/production.md) describes only what exists (plan 7.6): every
 * `app:…` command and every `doctrine:…` command it names is a command of the console, and every
 * scheduled task of PeyraSchedule is in its table.
 */
final class ProductionGuideNamesRealCommandsTest extends KernelTestCase
{
    public function testEveryCommandTheGuideNamesExists(): void
    {
        $guide = file_get_contents(\dirname(__DIR__, 2).'/docs/production.md');
        self::assertIsString($guide);
        self::assertGreaterThan(0, preg_match_all('/\b((?:app|doctrine|messenger):[a-z][a-z:-]*[a-z])\b/', $guide, $found));

        $application = new Application(self::bootKernel());
        $missing = [];
        foreach (array_unique($found[1]) as $name) {
            if (!$application->has($name)) {
                $missing[] = $name;
            }
        }

        self::assertSame([], $missing, 'Le guide nomme une commande qui n’existe pas.');
    }

    public function testEveryScheduledTaskIsInTheGuide(): void
    {
        $guide = file_get_contents(\dirname(__DIR__, 2).'/docs/production.md');
        self::assertIsString($guide);
        $schedule = file_get_contents(\dirname(__DIR__, 2).'/src/Scheduler/PeyraSchedule.php');
        self::assertIsString($schedule);
        self::assertGreaterThan(0, preg_match_all("/RunCommandMessage\('([^']+)'\)/", $schedule, $tasks));

        foreach ($tasks[1] as $task) {
            self::assertStringContainsString('`'.$task.'`', $guide, $task.' est planifiée mais absente du guide.');
        }
    }
}
