<?php

declare(strict_types=1);

namespace App\Entity\Sales;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\Sales\TillReportRepository;
use App\Service\Document\VatLine;
use App\Service\Shared\Money;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A day's closing of the till (« ticket Z », step 9D.B): its sales by category of operation and by rate, as the
 * certified till prints them, and what it took on behalf of others (a tourist tax: no revenue, no VAT). The books may
 * record a whole week in one entry; the e-reporting asks for each day, and reads it here (EReportingSources). A fact of
 * the till, never changed: a till that reports nothing to the e-reporting has no such row.
 */
#[ORM\Entity(repositoryClass: TillReportRepository::class)]
#[ORM\Table(name: 'till_report')]
#[ORM\UniqueConstraint(name: 'uniq_till_report_number', columns: ['dossier_id', 'number'])]
#[ORM\Index(name: 'idx_till_report_day', columns: ['dossier_id', 'day'])]
class TillReport implements DossierOwned
{
    use DossierOwnedTrait;

    /** An article sold: a supply of goods (« B »), or a service (« S »: whatever is eaten or drunk on the spot is one). */
    public const array CATEGORIES = ['B', 'S'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 40)]
    private string $number;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $day;

    /** The sales entry that records it, alone or with the week's others. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Entry $entry;

    /** @var list<array{category: string, rate: string, base: int, vat: int}> one per category and rate, in cents */
    #[ORM\Column(type: Types::JSON)]
    private array $sales;

    #[ORM\Column(type: 'money')]
    private Money $collectedForOthers;

    /** @param array<string, list<VatLine>> $sales by category of CATEGORIES */
    public function __construct(Dossier $dossier, string $number, \DateTimeImmutable $day, array $sales, Money $collectedForOthers, ?Entry $entry)
    {
        $this->dossier = $dossier;
        $this->number = $number;
        $this->day = $day;
        $this->entry = $entry;
        $this->collectedForOthers = $collectedForOthers;
        $this->sales = [];
        foreach ($sales as $category => $lines) {
            if (!\in_array($category, self::CATEGORIES, true)) {
                throw new \InvalidArgumentException(\sprintf('A till sells goods (B) or services (S), not « %s ».', $category));
            }
            foreach ($lines as $line) {
                $this->sales[] = ['category' => $category, ...$line->toArray()];
            }
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    public function getEntry(): ?Entry
    {
        return $this->entry;
    }

    /** @return list<array{category: string, rate: string, base: int, vat: int}> */
    public function getSales(): array
    {
        return $this->sales;
    }

    /** What the till took for somebody else: neither turnover nor VAT, out of the e-reporting. */
    public function getCollectedForOthers(): Money
    {
        return $this->collectedForOthers;
    }

    /** @return list<VatLine> its bases and VAT by rate, categories together */
    public function vatLines(): array
    {
        $byRate = [];
        foreach ($this->sales as $sale) {
            $line = $byRate[$sale['rate']] ?? new VatLine($sale['rate'], Money::zero(), Money::zero());
            $byRate[$sale['rate']] = new VatLine($line->rate, $line->base->plus(Money::cents($sale['base'])), $line->vat->plus(Money::cents($sale['vat'])));
        }

        return array_values($byRate);
    }
}
