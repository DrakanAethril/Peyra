<?php

declare(strict_types=1);

namespace App\Entity\Analytics;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\Analytics\CostStudyRepository;
use App\Service\Shared\Money;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A full-cost study (Pilotage › Coûts complets, lot 5, step 5.2): the centres of one analytic axis
 * over a period, and the hypotheses its tables are calculated from - nothing calculated is stored:
 * FullCosts reads the analytic balance and the stocks again at each display.
 *
 * - `directAccounts`: the prefixes of the charge accounts that go straight to the costs (materials,
 *   direct labour), left out of the primary distribution;
 * - `centres`: by section of the axis, `{section, role, key, unit, quantity}` - the role
 *   (CostCentreRole), an auxiliary's key as typed (« ATELIER:60 POSE:40 », a key's code), a
 *   principal's unit of work and their number (a decimal as text);
 * - `products`: `{article, produced, sold, price (cents), hours, materials, units}` - quantities as
 *   decimal texts, `materials` « MP004:12,4 MP014:1,18 » per unit produced, `units` « ATELIER:9 »;
 * - `partial` (step 5.2b): the partial-cost hypotheses - by principal centre, the variable share of
 *   its charges in percent and its normal activity (decimal texts, empty when not given); by
 *   product, its specific fixed charges in cents;
 * - `answers`: at « Aucun filet », the figures the student typed, by cell (FullCostResult::cells,
 *   PartialCostResult::cells), in cents;
 * - `comment`: what the student writes about the tables.
 */
#[ORM\Entity(repositoryClass: CostStudyRepository::class)]
#[ORM\Table(name: 'cost_study')]
class CostStudy implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80)]
    private string $label;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private AnalyticAxis $axis;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $periodStart;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $periodEnd;

    #[ORM\Column(length: 255)]
    private string $directAccounts = '';

    #[ORM\Column(type: 'money')]
    private Money $labourRate;

    /** @var list<array{section: string, role: string, key: string, unit: string, quantity: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $centres = [];

    /** @var list<array{article: string, produced: string, sold: string, price: int, hours: string, materials: string, units: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $products = [];

    /** @var array{centres: array<string, array{variable: string, normal: string}>, products: array<string, array{specific: int}>} */
    #[ORM\Column(type: Types::JSON)]
    private array $partial = ['centres' => [], 'products' => []];

    /** @var array<string, int> */
    #[ORM\Column(type: Types::JSON)]
    private array $answers = [];

    #[ORM\Column(type: Types::TEXT)]
    private string $comment = '';

    public function __construct(Dossier $dossier, string $label, AnalyticAxis $axis, \DateTimeImmutable $periodStart, \DateTimeImmutable $periodEnd)
    {
        $this->dossier = $dossier;
        $this->label = $label;
        $this->axis = $axis;
        $this->periodStart = $periodStart;
        $this->periodEnd = $periodEnd;
        $this->labourRate = Money::zero();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getAxis(): AnalyticAxis
    {
        return $this->axis;
    }

    public function getPeriodStart(): \DateTimeImmutable
    {
        return $this->periodStart;
    }

    public function getPeriodEnd(): \DateTimeImmutable
    {
        return $this->periodEnd;
    }

    public function getDirectAccounts(): string
    {
        return $this->directAccounts;
    }

    public function getLabourRate(): Money
    {
        return $this->labourRate;
    }

    /** @return list<array{section: string, role: string, key: string, unit: string, quantity: string}> */
    public function getCentres(): array
    {
        return $this->centres;
    }

    /** @return list<array{article: string, produced: string, sold: string, price: int, hours: string, materials: string, units: string}> */
    public function getProducts(): array
    {
        return $this->products;
    }

    /** @return array{centres: array<string, array{variable: string, normal: string}>, products: array<string, array{specific: int}>} */
    public function getPartial(): array
    {
        return $this->partial;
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

    public function describe(string $label, \DateTimeImmutable $periodStart, \DateTimeImmutable $periodEnd, string $directAccounts, Money $labourRate, string $comment): void
    {
        $this->label = $label;
        $this->periodStart = $periodStart;
        $this->periodEnd = $periodEnd;
        $this->directAccounts = $directAccounts;
        $this->labourRate = $labourRate;
        $this->comment = $comment;
    }

    /** @param list<array{section: string, role: string, key: string, unit: string, quantity: string}> $centres */
    public function setCentres(array $centres): void
    {
        $this->centres = $centres;
    }

    /** @param list<array{article: string, produced: string, sold: string, price: int, hours: string, materials: string, units: string}> $products */
    public function setProducts(array $products): void
    {
        $this->products = $products;
    }

    /** @param array{centres: array<string, array{variable: string, normal: string}>, products: array<string, array{specific: int}>} $partial */
    public function setPartial(array $partial): void
    {
        $this->partial = $partial;
    }

    /** @param array<string, int> $answers */
    public function setAnswers(array $answers): void
    {
        $this->answers = $answers;
    }
}
