<?php

declare(strict_types=1);

namespace App\Service\Regulatory;

use App\Entity\Dossier\Dossier;
use App\Entity\Regulatory\RegulatoryValue;
use App\Service\Payroll\Engine\ShortContractAllowance;

/**
 * The regulatory values as one dossier reads them (RegulatoryReader::of()). A dossier may carry the day its values were noted
 * down (Dossier::getRegulatoryAsOf(), step 9D.5b): for the days after it, up to the end of that calendar year, a value of the
 * files that takes effect after it is not read, so that a company whose missions and answer keys are written keeps its amounts in
 * every copy. An administrator's value is always read, and so is everything from the 1st of January that follows.
 *
 * A rule Peyra learnt after that day (LEARNT, step 14.1) is not read either, up to the end of the same year, whatever the day its
 * amount takes effect and whoever typed it: it would change payslips worked out without it.
 */
final readonly class DossierRegulatory
{
    /** The day Peyra learnt a rule whose amounts take effect before that day, by key. */
    private const array LEARNT = [ShortContractAllowance::KEY => '2026-12-25'];

    public function __construct(private RegulatoryReader $reader, private Dossier $dossier)
    {
    }

    /** @param ?list<RegulatoryValue> $rows the rows already read (RegulatoryReader::onTheDatesOf() alone); null to read them */
    public function at(\DateTimeImmutable $day, ?array $rows = null): RegulatorySnapshot
    {
        $noted = $this->dossier->getRegulatoryAsOf();

        return $this->reader->read(
            $day,
            $this->dossier->keepsNotedRegulatoryValuesOn($day) ? $noted : null,
            null === $noted || $day->format('Y') > $noted->format('Y') ? [] : array_keys(array_filter(self::LEARNT, static fn (string $learnt): bool => $learnt > $noted->format('Y-m-d'))),
            $rows,
        );
    }
}
