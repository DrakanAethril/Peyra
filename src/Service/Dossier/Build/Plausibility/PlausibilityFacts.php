<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Plausibility;

use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Validation\BuildPreview;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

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
 * Step 10.Q (the user's decisions of 2026-12-12, recette 10.17): the scenario's `result_target` is the exercise's,
 * brought back to the months the provisional result covers (`resultTargetToDate()`); the gross margin and the
 * provisional result take the variation of stock into account (`costOfGoodsSold()`, `resultToDate()`), and are not
 * measured when the dossier holds a stock whose closing value nothing makes known (`stockUnknown()`).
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
     * @param list<string>                        $countedMonths the months a `stock_count` of the operations is dated in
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
        public array $countedMonths = [],
        public ?PlausibilityStock $stock = null,
        public ?int $resultMonths = null,
        public ?int $exerciseMonths = null,
    ) {
    }

    /**
     * The same facts with the figures the ledger gives once the months are assembled (10.8): the month-end balances of
     * the banks, which then replace the preview's provisional ones, and the provisional result of the exercise.
     *
     * @param array<string, array<array-key, Money>> $cash
     */
    public function withLedger(array $cash, ?Money $result, ?PlausibilityStock $stock = null, ?int $resultMonths = null, ?int $exerciseMonths = null): self
    {
        $with = get_object_vars($this);
        $with['cash'] = $cash;
        $with['cashIsFinal'] = true;
        $with['provisionalResult'] = $result;
        $with['stock'] = $stock;
        $with['resultMonths'] = $resultMonths;
        $with['exerciseMonths'] = $exerciseMonths;

        return new self(...$with);
    }

    /**
     * The scenario's `result_target` brought back to the months the provisional result covers: target x months built /
     * months of the exercise (an exercise need not have twelve), rounded half up to the cent; the target itself while
     * the ledger is not read.
     */
    public function resultTargetToDate(): ?Money
    {
        if (null === $this->resultTarget || null === $this->resultMonths || null === $this->exerciseMonths || $this->exerciseMonths <= 0 || $this->resultMonths >= $this->exerciseMonths) {
            return $this->resultTarget;
        }

        return Money::cents(BigDecimal::of($this->resultTarget->cents)->multipliedBy($this->resultMonths)->dividedBy($this->exerciseMonths, 0, RoundingMode::HalfUp)->toInt());
    }

    /** True when the dossier holds a stock, so that purchases alone are not the cost of the goods sold. */
    public function holdsStock(): bool
    {
        if (null !== $this->stock) {
            return $this->stock->held;
        }

        return true === $this->openingStock?->isPositive() || [] !== array_intersect($this->trackedArticles, $this->movedArticles);
    }

    /**
     * Why the variation of stock is unknown, in French, or null when it is known (or there is no stock): before the
     * ledger is read, and when no inventory of the last month gives the closing stock.
     */
    public function stockUnknown(): ?string
    {
        if (!$this->holdsStock()) {
            return null;
        }
        $last = [] === $this->coveredMonths ? null : $this->coveredMonths[\count($this->coveredMonths) - 1];
        if (null === $this->stock || (null !== $last && $last !== $this->stock->closingMonth)) {
            return 'le dossier porte un stock, dont la variation ne se lit qu’une fois le mois assemblé';
        }
        if (null === $this->stock->closing) {
            return \sprintf('le dossier porte un stock, et aucun inventaire (`stock_count`) n’est déclaré en %s pour en donner le stock final : ajoute-en un à la fin du mois pour que Peyra tienne compte de la variation de stock', FrenchFormat::period(new \DateTimeImmutable($this->stock->closingMonth.'-01')));
        }

        return null;
    }

    /**
     * The cost of the goods sold over the months the operations cover: the purchases, plus the stock before them, less
     * the stock at their end; the purchases alone without stock; null when the stock makes it unknowable (stockUnknown()).
     */
    public function costOfGoodsSold(Money $purchases): ?Money
    {
        if (!$this->holdsStock()) {
            return $purchases;
        }
        $last = [] === $this->coveredMonths ? null : $this->coveredMonths[\count($this->coveredMonths) - 1];
        if (null === $this->stock || null === $this->stock->closing || $last !== $this->stock->closingMonth) {
            return null;
        }

        return $purchases->plus($this->stock->windowOpening)->minus($this->stock->closing);
    }

    /**
     * The provisional result corrected by the variation of stock (closing - opening of the exercise), unless the ledger
     * already books it; null when the stock makes it unknowable, or before the ledger is read.
     */
    public function resultToDate(): ?Money
    {
        if (null === $this->provisionalResult || !$this->holdsStock()) {
            return $this->provisionalResult;
        }
        if (null === $this->stock) {
            return null;
        }
        if ($this->stock->booked) {
            return $this->provisionalResult;
        }
        if (null === $this->stock->closing) {
            return null;
        }

        return $this->provisionalResult->plus($this->stock->closing)->minus($this->stock->exerciseOpening);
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
