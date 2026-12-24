<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\AnswerKey;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The sick leaves the delivered missions report in their right answers: the last day worked is the eve of the first day,
 * a Sunday or a holiday included, as the DSN means it. Any other day would make the simulated portal say A06 to the
 * student who hands in the right answer, and count wrong the one who reads the report and corrects it.
 */
final class DeliveredSickLeaveReportsTest extends TestCase
{
    /** @return iterable<string, array{array<array-key, mixed>}> */
    public static function reports(): iterable
    {
        foreach (glob(\dirname(__DIR__, 4).'/fixtures/{demo,cases/*}/payroll_missions.yaml', \GLOB_BRACE) ?: [] as $file) {
            $data = Yaml::parseFile($file);
            foreach (\is_array($data) && \is_array($data['missions'] ?? null) ? $data['missions'] : [] as $mission) {
                foreach (\is_array($mission) && \is_array($mission['answer'] ?? null) ? $mission['answer'] : [] as $gesture) {
                    $event = \is_array($gesture) ? $gesture['event'] ?? null : null;
                    if (\is_array($event) && 'sick_leave' === ($event['nature'] ?? null) && \is_string($event['number'] ?? null)) {
                        yield basename(\dirname($file)).' '.$event['number'] => [$event];
                    }
                }
            }
        }
    }

    /** @param array<array-key, mixed> $event */
    #[DataProvider('reports')]
    public function testTheLastDayWorkedIsTheEveOfTheLeave(array $event): void
    {
        $first = $event['first_day'] ?? null;
        self::assertIsString($first);
        $expected = true === ($event['worked_on_first_day'] ?? false) ? $first : new \DateTimeImmutable($first)->modify('-1 day')->format('Y-m-d');
        self::assertSame($expected, $event['last_worked_on'] ?? null);
    }

    public function testEveryCaseThatReportsASickLeaveIsRead(): void
    {
        self::assertSame(['hautes-fourmes H06', 'panier-des-sucs P06', 'trois-rivieres T07'], array_keys(iterator_to_array(self::reports())));
    }
}
