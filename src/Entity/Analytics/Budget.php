<?php

declare(strict_types=1);

namespace App\Entity\Analytics;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\Analytics\BudgetRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A budget (Pilotage › Budgets, lot 5, step 5.3): its months and the hypotheses its tables are
 * calculated from - nothing calculated is stored: SalesForecast and BudgetPlan work them out again
 * at each display.
 *
 * - `forecast`: the observed sales in order (decimal texts), the year of the first, the seasons a
 *   year (1, 2, 4, 12), what the coefficients are worked out against (ForecastBasis), the periods
 *   to forecast;
 * - `products`: `{article, price (cents), initial, materials, sales, finals}` - the stock when the
 *   budget opens, the nomenclature « MP004:12,4 MP014:1,18 » per unit produced, and by month the
 *   quantity sold and the stock wanted at the month's end (decimal texts, one per month);
 * - `materials`: `{article, price (cents), initial, safety, delay (days), orderCost (cents), rate
 *   (% a year), quantity}` - the quantity ordered each time, empty for the Wilson model's;
 * - `answers`: at « Aucun filet », the figures the student typed, by cell (ForecastResult::cells,
 *   BudgetResult::cells), in cents or hundredths;
 * - `comment`: what the student writes about the tables;
 * - `finance` (step 5.3b): the VAT rate, the terms of collection and payment (percents the same
 *   month, a month and two months later), the opening balance sheet (cents by OpeningBalance
 *   field), the monthly lines (cents by BudgetCashLine), the investments (`{label, date, amount,
 *   years}`), each product's unit cost (`{article, cost}`) and the income tax rate;
 * - `variances` (step 5.3b): the months analysed, what each product actually sold (`{article,
 *   quantity, revenue}`), the actual production of the product whose costs are analysed and the
 *   elements of its standard cost with what they actually cost;
 * - `tracking` (step 5.3b): the analytic section each product's actual sales are read on
 *   (`{article, section}`).
 *
 * @phpstan-type Finance array{vatRate: string, collection: list<string>, payment: list<string>, opening: array<string, int>, lines: array<string, list<int>>, investments: list<array{label: string, date: string, amount: int, years: int}>, unitCosts: list<array{article: string, cost: int}>, taxRate: string}
 * @phpstan-type Variances array{months: int, actuals: list<array{article: string, quantity: string, revenue: int}>, article: string, production: string, elements: list<array{label: string, kind: string, stdQuantity: string, stdPrice: int, actualQuantity: string, actualCost: int, fixed: int, normal: string}>}
 */
#[ORM\Entity(repositoryClass: BudgetRepository::class)]
#[ORM\Table(name: 'budget')]
class Budget implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80)]
    private string $label;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $firstMonth;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $months;

    /** @var array{firstYear: int, seasons: int, basis: string, observations: list<string>, horizon: int} */
    #[ORM\Column(type: Types::JSON)]
    private array $forecast;

    /** @var list<array{article: string, price: int, initial: string, materials: string, sales: list<string>, finals: list<string>}> */
    #[ORM\Column(type: Types::JSON)]
    private array $products = [];

    /** @var list<array{article: string, price: int, initial: string, safety: string, delay: int, orderCost: int, rate: string, quantity: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $materials = [];

    /** @var array<string, int> */
    #[ORM\Column(type: Types::JSON)]
    private array $answers = [];

    #[ORM\Column(type: Types::TEXT)]
    private string $comment = '';

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $finance = [];

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $variances = [];

    /** @var list<array{article: string, section: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $tracking = [];

    public function __construct(Dossier $dossier, string $label, \DateTimeImmutable $firstMonth, int $months)
    {
        $this->dossier = $dossier;
        $this->label = $label;
        $this->firstMonth = $firstMonth;
        $this->months = $months;
        $this->forecast = ['firstYear' => (int) $firstMonth->format('Y') - 3, 'seasons' => 4, 'basis' => 'trend', 'observations' => [], 'horizon' => 4];
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getFirstMonth(): \DateTimeImmutable
    {
        return $this->firstMonth;
    }

    public function getMonths(): int
    {
        return $this->months;
    }

    /** The last day of the budget's last month. */
    public function getLastDay(): \DateTimeImmutable
    {
        return $this->firstMonth->modify('+'.$this->months.' month')->modify('-1 day');
    }

    /** @return array{firstYear: int, seasons: int, basis: string, observations: list<string>, horizon: int} */
    public function getForecast(): array
    {
        return $this->forecast;
    }

    /** @return list<array{article: string, price: int, initial: string, materials: string, sales: list<string>, finals: list<string>}> */
    public function getProducts(): array
    {
        return $this->products;
    }

    /** @return list<array{article: string, price: int, initial: string, safety: string, delay: int, orderCost: int, rate: string, quantity: string}> */
    public function getMaterials(): array
    {
        return $this->materials;
    }

    /** @return array<string, int> */
    public function getAnswers(): array
    {
        return $this->answers;
    }

    public function getComment(): string
    {
        return $this->comment;
    }

    public function describe(string $label, \DateTimeImmutable $firstMonth, int $months, string $comment): void
    {
        $this->label = $label;
        $this->firstMonth = $firstMonth;
        $this->months = $months;
        $this->comment = $comment;
    }

    /** @param array{firstYear: int, seasons: int, basis: string, observations: list<string>, horizon: int} $forecast */
    public function setForecast(array $forecast): void
    {
        $this->forecast = $forecast;
    }

    /** @param list<array{article: string, price: int, initial: string, materials: string, sales: list<string>, finals: list<string>}> $products */
    public function setProducts(array $products): void
    {
        $this->products = $products;
    }

    /** @param list<array{article: string, price: int, initial: string, safety: string, delay: int, orderCost: int, rate: string, quantity: string}> $materials */
    public function setMaterials(array $materials): void
    {
        $this->materials = $materials;
    }

    /** @param array<string, int> $answers */
    public function setAnswers(array $answers): void
    {
        $this->answers = $answers;
    }

    /** @return Finance */
    public function getFinance(): array
    {
        /** @var Finance */
        return [...['vatRate' => '', 'collection' => [], 'payment' => [], 'opening' => [], 'lines' => [], 'investments' => [], 'unitCosts' => [], 'taxRate' => ''], ...$this->finance];
    }

    /** @param Finance $finance */
    public function setFinance(array $finance): void
    {
        $this->finance = $finance;
    }

    /** @return Variances */
    public function getVariances(): array
    {
        /** @var Variances */
        return [...['months' => 0, 'actuals' => [], 'article' => '', 'production' => '', 'elements' => []], ...$this->variances];
    }

    /** @param Variances $variances */
    public function setVariances(array $variances): void
    {
        $this->variances = $variances;
    }

    /** @return list<array{article: string, section: string}> */
    public function getTracking(): array
    {
        return $this->tracking;
    }

    /** @param list<array{article: string, section: string}> $tracking */
    public function setTracking(array $tracking): void
    {
        $this->tracking = $tracking;
    }
}
