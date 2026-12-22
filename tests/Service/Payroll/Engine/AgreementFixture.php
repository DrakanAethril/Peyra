<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Regulatory\RegulatoryValue;
use App\Service\Payroll\Agreement\AgreementDefinition;
use App\Service\Payroll\Agreement\AgreementFile;
use App\Service\Regulatory\RegulatorySnapshot;

/**
 * What the payslip engine's tests of a collective agreement read from the repository, with no database: a
 * convention's file (3222's by default) as app:regulatory:sync installs it (the global agreement, and its clauses in force on a day beside the
 * millésimes' values). Used with StandardPlanFixture.
 */
trait AgreementFixture
{
    private static function agreement(string $idcc = '3222'): CollectiveAgreement
    {
        return CollectiveAgreement::fromDefinition(self::agreementFile($idcc), new \DateTimeImmutable('2026-12-06 10:00'));
    }

    /** The millésimes' values in force on that day and the agreement's clauses, as app:regulatory:sync installs them. */
    private static function withAgreement(string $day, string $idcc = '3222'): RegulatorySnapshot
    {
        $date = new \DateTimeImmutable($day);
        $millesimes = self::regulatoryOn($day);
        $values = [];
        foreach ($millesimes->keys() as $key) {
            $values[$key] = $millesimes->value($key);
        }
        foreach (self::agreementFile($idcc)->entries as $entry) {
            $value = $entry->entry;
            if ($value->effectiveFrom <= $date && (!isset($values[$value->key]) || $values[$value->key]->getEffectiveFrom() < $value->effectiveFrom)) {
                $values[$value->key] = RegulatoryValue::fromFile($value, (int) $value->effectiveFrom->format('Y'), new \DateTimeImmutable('2026-12-06 10:00'));
            }
        }

        return new RegulatorySnapshot($date, $values);
    }

    private static function agreementFile(string $idcc = '3222'): AgreementDefinition
    {
        return AgreementFile::parse((string) file_get_contents(\dirname(__DIR__, 4).'/config/regulatory/conventions/idcc-'.$idcc.'.yaml'), 'idcc-'.$idcc.'.yaml');
    }
}
