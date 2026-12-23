<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Vat;

use App\Entity\Regulatory\RegulatoryValue;
use App\Service\Regulatory\RegulatoryFile;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Tax\Vat\VatEntryFact;
use App\Service\Tax\Vat\VatLineFact;
use Brick\Math\BigDecimal;

/** What the VAT tests read from the repository, with no database: the millésimes, the rates, entries written by hand. */
trait VatFixture
{
    private static function regulatoryOn(string $day): RegulatorySnapshot
    {
        $root = __DIR__.'/../../../..';
        $date = new \DateTimeImmutable($day);
        $rows = [];
        foreach ([2025, 2026] as $millesime) {
            foreach (RegulatoryFile::parse((string) file_get_contents($root.'/config/regulatory/'.$millesime.'.yaml'), $millesime.'.yaml', $millesime) as $entry) {
                $rows[] = RegulatoryValue::fromFile($entry, $millesime, new \DateTimeImmutable('2026-11-28 10:00'));
            }
        }
        usort($rows, static fn (RegulatoryValue $a, RegulatoryValue $b): int => $a->getEffectiveFrom() <=> $b->getEffectiveFrom());
        $inForce = [];
        foreach ($rows as $row) {
            if ($row->getEffectiveFrom() <= $date) {
                $inForce[$row->getKey()] = $row;
            }
        }

        return new RegulatorySnapshot($date, $inForce);
    }

    /** @return array<string, BigDecimal> */
    private static function rates(): array
    {
        return ['normal' => BigDecimal::of('0.2'), 'intermediate' => BigDecimal::of('0.1'), 'reduced' => BigDecimal::of('0.055'), 'super_reduced' => BigDecimal::of('0.021')];
    }

    /** @return list<string> */
    private static function eu(): array
    {
        return ['BE', 'DE', 'ES', 'FR', 'IT'];
    }

    /**
     * An entry from lines written `[account, debit, credit, country?]` in euros as text.
     *
     * @param list<array{0: string, 1: string, 2: string, 3?: string}> $lines
     * @param list<string>                                              $transferRates
     * @param array{int, int}                                           $leftWaiting   base and tax, in cents, a receipt left on 445800
     */
    private static function entry(int $id, string $document, array $lines, bool $validated = true, array $transferRates = [], array $leftWaiting = [0, 0]): VatEntryFact
    {
        $facts = [];
        foreach ($lines as $line) {
            $facts[] = new VatLineFact($line[0], self::cents($line[1]), self::cents($line[2]), $line[3] ?? null);
        }

        return new VatEntryFact($id, 'VTE', new \DateTimeImmutable('2026-11-15'), $document, $document, $facts, $validated, $transferRates, null, $leftWaiting[0], $leftWaiting[1]);
    }

    private static function cents(string $euros): int
    {
        return '' === $euros ? 0 : BigDecimal::of($euros)->multipliedBy(100)->toInt();
    }
}
