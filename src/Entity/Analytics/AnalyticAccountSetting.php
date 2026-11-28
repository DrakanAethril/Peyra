<?php

declare(strict_types=1);

namespace App\Entity\Analytics;

use App\Entity\Accounting\Account;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\Analytics\AnalyticAccountSettingRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * What the analytic accounting knows of a charge or product account: its ventilation by default
 * (applied to a line whose Analytique cell is left empty, written as AnalyticSpec reads it), and
 * whether it is « non incorporable » - left out of the costs (the reconciliation with the general
 * accounting, AnalyticReconciliation), never ventilated.
 */
#[ORM\Entity(repositoryClass: AnalyticAccountSettingRepository::class)]
#[ORM\Table(name: 'analytic_account_setting')]
#[ORM\UniqueConstraint(name: 'uniq_analytic_account_setting_account', columns: ['account_id'])]
class AnalyticAccountSetting implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Account $account;

    /** Empty: no ventilation by default. */
    #[ORM\Column(length: 255)]
    private string $spec;

    #[ORM\Column]
    private bool $nonIncorporable;

    public function __construct(Account $account, string $spec, bool $nonIncorporable)
    {
        $this->dossier = $account->getDossier();
        $this->account = $account;
        $this->spec = $spec;
        $this->nonIncorporable = $nonIncorporable;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAccount(): Account
    {
        return $this->account;
    }

    public function getSpec(): string
    {
        return $this->spec;
    }

    public function isNonIncorporable(): bool
    {
        return $this->nonIncorporable;
    }

    public function describe(string $spec, bool $nonIncorporable): void
    {
        $this->spec = $spec;
        $this->nonIncorporable = $nonIncorporable;
    }
}
