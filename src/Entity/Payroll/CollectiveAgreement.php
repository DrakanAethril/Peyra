<?php

declare(strict_types=1);

namespace App\Entity\Payroll;

use App\Enum\Payroll\AgreementClauseType;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Service\Payroll\Agreement\AgreementCategory;
use App\Service\Payroll\Agreement\AgreementDefinition;
use App\Service\Payroll\Agreement\AgreementLevel;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A collective agreement of the delivered catalogue (conception § 16.1): its header, its categories,
 * its grid, and which clause type each of its keys carries. **Global**: common to the institution like
 * the regulatory values, never a dossier's content.
 *
 * Written only by app:regulatory:sync from config/regulatory/conventions/idcc-<idcc>.yaml, which it
 * follows word for word: nobody edits a convention in the application. Its clauses are dated
 * RegulatoryValue rows of the domain `agreement` (`agreement.idcc_<idcc>.<name>`), read on the pay
 * day through App\Service\Payroll\Agreement\AgreementTerms.
 *
 * @phpstan-type CategoryRow array{code: string, label: string, executive: bool}
 * @phpstan-type LevelRow array{code: string, category: string, label: string, coefficient: int|null, becomes?: NextLevel}
 *
 * @phpstan-import-type NextLevel from AgreementLevel
 */
#[ORM\Entity(repositoryClass: CollectiveAgreementRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_collective_agreement_idcc', columns: ['idcc'])]
class CollectiveAgreement
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** « 3222 »: four digits, the identifier the DSN carries. */
    #[ORM\Column(length: 4)]
    private string $idcc;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(length: 160)]
    private string $shortTitle;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $signedOn;

    #[ORM\Column(length: 500)]
    private string $legifrance;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $consultedOn;

    #[ORM\Column(type: Types::TEXT)]
    private string $scope;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $scopeSource;

    #[ORM\Column]
    private bool $scopeVerified;

    /** @var list<CategoryRow> in the file's order */
    #[ORM\Column(type: Types::JSON)]
    private array $categories;

    /** @var list<LevelRow> the grid, in the file's order */
    #[ORM\Column(type: Types::JSON)]
    private array $levels;

    /** @var array<string, string> key of a clause => its AgreementClauseType value */
    #[ORM\Column(type: Types::JSON)]
    private array $clauses;

    /** Real time of the last installation that changed it: the history's, never a business date. */
    #[ORM\Column]
    private \DateTimeImmutable $syncedAt;

    private function __construct(string $idcc)
    {
        $this->idcc = $idcc;
    }

    public static function fromDefinition(AgreementDefinition $definition, \DateTimeImmutable $now): self
    {
        $agreement = new self($definition->idcc);
        $agreement->follow($definition, $now);

        return $agreement;
    }

    /**
     * Takes the file's header, categories, grid and clause types; returns whether anything changed
     * (the sync then reports it). The IDCC is the agreement's identity and never moves.
     */
    public function follow(AgreementDefinition $definition, \DateTimeImmutable $now): bool
    {
        if ($definition->idcc !== $this->idcc) {
            throw new \LogicException(\sprintf('The file of IDCC %s cannot update the agreement %s.', $definition->idcc, $this->idcc));
        }
        $categories = array_map(static fn (AgreementCategory $c): array => ['code' => $c->code, 'label' => $c->label, 'executive' => $c->executive], $definition->categories);
        $levels = array_map(static fn (AgreementLevel $l): array => ['code' => $l->code, 'category' => $l->category, 'label' => $l->label, 'coefficient' => $l->coefficient] + (null === $l->becomes ? [] : ['becomes' => $l->becomes]), $definition->levels);
        $clauses = self::clauseTypes($definition);
        if (isset($this->syncedAt)
            && [$definition->title, $definition->shortTitle, $definition->signedOn?->format('Y-m-d'), $definition->legifrance, $definition->consultedOn->format('Y-m-d'), $definition->scope, $definition->scopeSource, $definition->scopeVerified, $categories, $levels, $clauses]
                === [$this->title, $this->shortTitle, $this->signedOn?->format('Y-m-d'), $this->legifrance, $this->consultedOn->format('Y-m-d'), $this->scope, $this->scopeSource, $this->scopeVerified, $this->categories, $this->levels, $this->clauses]) {
            return false;
        }
        $this->title = $definition->title;
        $this->shortTitle = $definition->shortTitle;
        $this->signedOn = $definition->signedOn;
        $this->legifrance = $definition->legifrance;
        $this->consultedOn = $definition->consultedOn;
        $this->scope = $definition->scope;
        $this->scopeSource = $definition->scopeSource;
        $this->scopeVerified = $definition->scopeVerified;
        $this->categories = $categories;
        $this->levels = $levels;
        $this->clauses = $clauses;
        $this->syncedAt = $now;

        return true;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIdcc(): string
    {
        return $this->idcc;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getShortTitle(): string
    {
        return $this->shortTitle;
    }

    public function getSignedOn(): ?\DateTimeImmutable
    {
        return $this->signedOn;
    }

    public function getLegifrance(): string
    {
        return $this->legifrance;
    }

    public function getConsultedOn(): \DateTimeImmutable
    {
        return $this->consultedOn;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function getScopeSource(): ?string
    {
        return $this->scopeSource;
    }

    public function isScopeVerified(): bool
    {
        return $this->scopeVerified;
    }

    /** @return list<AgreementCategory> */
    public function getCategories(): array
    {
        return array_map(static fn (array $row): AgreementCategory => new AgreementCategory($row['code'], $row['label'], $row['executive']), $this->categories);
    }

    /** @return list<string> */
    public function getCategoryCodes(): array
    {
        return array_column($this->categories, 'code');
    }

    /** @return list<AgreementLevel> the grid, in the file's order */
    public function getLevels(): array
    {
        return array_map(static fn (array $row): AgreementLevel => new AgreementLevel($row['code'], $row['category'], $row['label'], $row['coefficient'], $row['becomes'] ?? null), $this->levels);
    }

    /** @return list<string> */
    public function getLevelCodes(): array
    {
        return array_column($this->levels, 'code');
    }

    /** @return list<string> the levels of the grid that have no coefficient (787's indice 40) */
    public function getLevelCodesWithoutCoefficient(): array
    {
        return array_values(array_map(static fn (array $row): string => $row['code'], array_filter($this->levels, static fn (array $row): bool => null === $row['coefficient'])));
    }

    public function getLevel(string $code): ?AgreementLevel
    {
        foreach ($this->getLevels() as $level) {
            if ($level->code === $code) {
                return $level;
            }
        }

        return null;
    }

    /** @return array<string, AgreementClauseType> key => type, in the file's order */
    public function getClauses(): array
    {
        return array_map(static fn (string $type): AgreementClauseType => AgreementClauseType::from($type), $this->clauses);
    }

    /** The type of one of its keys, or null when the key is not one of its clauses. */
    public function clauseOf(string $key): ?AgreementClauseType
    {
        return isset($this->clauses[$key]) ? AgreementClauseType::from($this->clauses[$key]) : null;
    }

    public function getSyncedAt(): \DateTimeImmutable
    {
        return $this->syncedAt;
    }

    /** The prefix of its clauses' keys: « agreement.idcc_3222. ». */
    public static function keyPrefix(string $idcc): string
    {
        return 'agreement.idcc_'.$idcc.'.';
    }

    /** @return array<string, string> */
    private static function clauseTypes(AgreementDefinition $definition): array
    {
        $types = [];
        foreach ($definition->entries as $entry) {
            $types[$entry->entry->key] = $entry->clause->value;
        }

        return $types;
    }
}
