<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Plausibility;

use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Validation\BuildPreview;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The figures the plausibility report reads, in primitives (conception § 17.4.4): the totals Peyra computed (the
 * previews of the chunks accepted, never recomputed here), the scenario's targets and ranges, the days of the
 * operations and the delays between an invoice and its settlement, the articles, the opening's balancing account and
 * the words of the missions. `from()` reads them off the chunks of a construction, each with the preview its validation
 * answered; a test writes them by hand.
 *
 * Cash is the preview's provisional one (the treasury lines of the operations, before what Peyra writes itself on
 * the scenario's days) until `withLedger()` hands the figures read from the ledger once the months are assembled.
 *
 * @phpstan-type Target array{revenue: Money, purchases: Money, payroll: ?Money, cash: array<array-key, Money>}
 * @phpstan-type Ratio array{ratio: string, min: BigDecimal, max: BigDecimal}
 * @phpstan-type Delay array{days: int, terms: int}
 * @phpstan-type Dated array{chunk: string, path: string, kind: string, date: \DateTimeImmutable}
 * @phpstan-type Name array{kind: string, value: string, path: string}
 */
final readonly class PlausibilityFacts
{
    /**
     * @param array<string, Money>                $revenue       excluding tax, credit notes deducted, by month « 2026-01 », over the months the operations cover
     * @param array<string, Money>                $purchases     the same for the purchases (fixed assets left out)
     * @param array<string, Money>                $payroll       the gross pay of the payslips computed, by month
     * @param list<string>                        $coveredMonths the months a chunk `operations` covers
     * @param array<string, Target>               $targets       the scenario's, by month
     * @param array<string, array<array-key, Money>> $cash          the month-end balance by month and bank (or till)
     * @param array<array-key, Money>               $overdrafts    the overdraft each bank allows, positive
     * @param list<Ratio>                         $expectedRatios
     * @param list<Delay>                         $customerDelays
     * @param list<Delay>                         $supplierDelays
     * @param list<Dated>                         $operations    the operations a calendar check reads (a till's takings are not among them)
     * @param array<string, int>                  $printed       the pièces printed (`paper`) by covered month
     * @param list<string>                        $trackedArticles
     * @param list<string>                        $movedArticles
     * @param ?array{account: string, debit: Money, credit: Money} $balancing
     * @param list<string>                        $processes     the library's
     * @param ?list<string>                       $missionProcesses null when no chunk `missions` was accepted
     * @param list<array{path: string, text: string}> $statements the texts a mission shows the student
     * @param list<Name>                          $names
     */
    public function __construct(
        public array $revenue = [],
        public array $purchases = [],
        public array $payroll = [],
        public array $coveredMonths = [],
        public array $targets = [],
        public array $cash = [],
        public bool $cashIsFinal = false,
        public array $overdrafts = [],
        public ?Money $resultTarget = null,
        public ?Money $provisionalResult = null,
        public array $expectedRatios = [],
        public array $customerDelays = [],
        public array $supplierDelays = [],
        public array $operations = [],
        public array $printed = [],
        public bool $missionsProcessPieces = false,
        public bool $complete = false,
        public array $trackedArticles = [],
        public array $movedArticles = [],
        public ?Money $openingStock = null,
        public int $coveredDays = 0,
        public ?array $balancing = null,
        public ?Money $openingTotal = null,
        public array $processes = [],
        public ?array $missionProcesses = null,
        public array $statements = [],
        public array $names = [],
    ) {
    }

    /**
     * The same facts with the figures the ledger gives once the months are assembled (10.8): the month-end balances of
     * the banks, which then replace the preview's provisional ones, and the provisional result of the exercise.
     *
     * @param array<string, array<array-key, Money>> $cash
     */
    public function withLedger(array $cash, ?Money $result): self
    {
        $with = get_object_vars($this);
        $with['cash'] = $cash;
        $with['cashIsFinal'] = true;
        $with['provisionalResult'] = $result;

        return new self(...$with);
    }

    /**
     * Reads the figures off the chunks accepted, in their order, each with the preview its validation answered.
     *
     * @param list<array{0: BuildDocument, 1: BuildPreview}> $steps
     */
    public static function from(array $steps): self
    {
        return PlausibilityReading::facts($steps);
    }
}
