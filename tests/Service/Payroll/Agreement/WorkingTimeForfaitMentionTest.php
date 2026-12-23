<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\Clause\WorkingTimeModality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The mention of a forfait on a payslip (R3243-1 of the code du travail: its nature and volume), read on the clause
 * `working_time_forfaits` of IDCC 1486 (accord du 22 juin 1999, art. 2 à 4).
 */
final class WorkingTimeForfaitMentionTest extends TestCase
{
    /** @param array<string, mixed> $modality */
    #[DataProvider('modalities')]
    public function testMention(array $modality, ?string $mention): void
    {
        self::assertSame($mention, WorkingTimeModality::read($modality + ['code' => 'm', 'label' => 'M', 'eligibility' => ['categories' => ['executives']]])->forfaitMention());
    }

    /** @return iterable<string, array{array<string, mixed>, ?string}> */
    public static function modalities(): iterable
    {
        yield 'modality 1, the standard week: no forfait' => [['weekly_hours' => '35'], null];
        yield 'modality 2, hours a week with their variations' => [['weekly_hours' => '35', 'included_variation_percent' => '10', 'max_days' => '219'], "Forfait heures : 38\u{00A0}h\u{00A0}30 par semaine, 219 jours par an au plus"];
        yield 'modality 3, days a year' => [['max_days' => '218'], 'Forfait annuel en jours : 218 jours par an'];
    }
}
