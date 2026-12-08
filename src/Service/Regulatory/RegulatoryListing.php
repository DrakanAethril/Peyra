<?php

declare(strict_types=1);

namespace App\Service\Regulatory;

use App\Entity\Payroll\CollectiveAgreement;
use App\Enum\Regulatory\RegulatoryDomain;

/**
 * The list of Paramètres réglementaires for one millésime (design-ux.md § 3.3: « filtre par
 * millésime et domaine »): every version that applies on at least one day of the year - the SMIC of
 * January and the SMIC of June are two lines -, by key. Pure.
 */
final readonly class RegulatoryListing
{
    /** @param list<RegulatoryVersion> $rows */
    private function __construct(public array $rows, public int $total, public int $unverified)
    {
    }

    /**
     * @param array<string, RegulatoryHistory> $histories by key, in key order
     * @param string                           $search    part of a key or of a label, any case
     * @param string|null                      $idcc      one convention's clauses only (« 3222 »), within the domain `agreement`
     */
    public static function of(array $histories, int $year, ?RegulatoryDomain $domain, string $search, ?string $idcc = null): self
    {
        $needle = mb_strtolower(trim($search));
        $rows = [];
        foreach ($histories as $key => $history) {
            if (null !== $domain && RegulatoryDomain::ofKey($key) !== $domain) {
                continue;
            }
            if (null !== $idcc && !str_starts_with($key, CollectiveAgreement::keyPrefix($idcc))) {
                continue;
            }
            foreach ($history->during($year) as $version) {
                if ('' !== $needle && !str_contains(mb_strtolower($key.' '.$version->value->getLabel()), $needle)) {
                    continue;
                }
                $rows[] = $version;
            }
        }
        $unverified = \count(array_filter($rows, static fn (RegulatoryVersion $v): bool => !$v->value->isVerified()));

        return new self($rows, \count($rows), $unverified);
    }

    /**
     * The millésimes the list offers, newest first: from the oldest file installed to the latest
     * year a value takes effect in (a change already known for next year has its millésime). A
     * rule stable since 2019 does not open 2019: it is read in each year it still applies. A
     * convention's clause is no millésime's: it opens no older year (a clause of 2017 is read in the
     * millésimes it still applies in).
     *
     * @param array<string, RegulatoryHistory> $histories
     *
     * @return list<int>
     */
    public static function years(array $histories): array
    {
        $first = null;
        $last = null;
        $agreementLast = null;
        foreach ($histories as $history) {
            foreach ($history->versions as $version) {
                $millesime = $version->value->getMillesime();
                $effective = (int) $version->value->getEffectiveFrom()->format('Y');
                if (RegulatoryDomain::Agreement === $version->value->getDomain()) {
                    $agreementLast = max($agreementLast ?? $effective, $effective);
                    continue;
                }
                $first = null === $first ? $millesime : min($first, $millesime);
                $last = max($last ?? $millesime, $millesime, $effective);
            }
        }

        if (null === $first || null === $last) {
            return [];
        }

        return range(max($last, $agreementLast ?? $last), $first);
    }

    /**
     * How many lines each domain chip would show for that year and search.
     *
     * @param array<string, RegulatoryHistory> $histories
     *
     * @return array<string, int> '' (all) and each domain's value
     */
    public static function counts(array $histories, int $year, string $search): array
    {
        $counts = ['' => self::of($histories, $year, null, $search)->total];
        foreach (RegulatoryDomain::cases() as $domain) {
            $counts[$domain->value] = self::of($histories, $year, $domain, $search)->total;
        }

        return $counts;
    }

    /**
     * How many lines each convention chip would show for that year and search.
     *
     * @param array<string, RegulatoryHistory> $histories
     * @param list<string>                     $idccs
     *
     * @return array<string, int> by IDCC
     */
    public static function agreementCounts(array $histories, int $year, string $search, array $idccs): array
    {
        $counts = [];
        foreach ($idccs as $idcc) {
            $counts[$idcc] = self::of($histories, $year, RegulatoryDomain::Agreement, $search, $idcc)->total;
        }

        return $counts;
    }
}
