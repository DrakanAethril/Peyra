<?php

declare(strict_types=1);

namespace App\Entity\EInvoicing;

use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Entity\Identity\User;
use App\Entity\Shared\AppendOnly;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;
use App\Repository\EInvoicing\EInvoiceStatusRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One status of an electronic invoice's life cycle (lot 6, step 6.3d): its code, the dossier's date it
 * was set on, who set it, its motive (a rejection's, a refusal's: code and text), the amounts collected
 * by VAT rate for a 212 Encaissée, and whether it was transmitted to the administration - the four
 * mandatory ones. Append-only: never changed nor deleted, the life of an invoice is the order of its
 * rows. EInvoicePlatform is the only writer.
 */
#[ORM\Entity(repositoryClass: EInvoiceStatusRepository::class)]
#[ORM\Table(name: 'einvoice_status')]
class EInvoiceStatus implements DossierOwned, AppendOnly
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private EInvoice $einvoice;

    #[ORM\Column(type: Types::SMALLINT, enumType: LifecycleStatus::class)]
    private LifecycleStatus $code;

    /** The dossier's date it was set on. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $postedOn;

    #[ORM\Column(length: 8, enumType: StatusEmitter::class)]
    private StatusEmitter $emitter;

    /** The motive's code (DOUBLON, TX_TVA_ERR…), for a rejection or a refusal. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $reasonCode;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $reasonText;

    /** @var array<string, int>|null a 212's amounts collected, VAT rate (« 20 ») => cents */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $collected;

    /** Transmitted to the administration: the mandatory statuses. */
    #[ORM\Column]
    private bool $transmitted;

    /** Who posted it (step 6.3e): the student for a supplier's status, the teacher for a buyer's set by hand; null for the platform and a programmed answer. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $postedBy;

    /** A 212 Encaissée's day of payment (step 6.3e). */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $paidOn;

    /** @param array<string, int>|null $collected */
    public function __construct(EInvoice $einvoice, LifecycleStatus $code, \DateTimeImmutable $postedOn, StatusEmitter $emitter, ?string $reasonCode = null, ?string $reasonText = null, ?array $collected = null, ?User $postedBy = null, ?\DateTimeImmutable $paidOn = null)
    {
        $this->dossier = $einvoice->getDossier();
        $this->einvoice = $einvoice;
        $this->code = $code;
        $this->postedOn = $postedOn;
        $this->emitter = $emitter;
        $this->reasonCode = $reasonCode;
        $this->reasonText = $reasonText;
        $this->collected = $collected;
        $this->transmitted = $code->isMandatory();
        $this->postedBy = $postedBy;
        $this->paidOn = $paidOn;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEinvoice(): EInvoice
    {
        return $this->einvoice;
    }

    public function getCode(): LifecycleStatus
    {
        return $this->code;
    }

    public function getPostedOn(): \DateTimeImmutable
    {
        return $this->postedOn;
    }

    public function getEmitter(): StatusEmitter
    {
        return $this->emitter;
    }

    public function getReasonCode(): ?string
    {
        return $this->reasonCode;
    }

    public function getReasonText(): ?string
    {
        return $this->reasonText;
    }

    /** @return array<string, int>|null */
    public function getCollected(): ?array
    {
        return $this->collected;
    }

    public function isTransmitted(): bool
    {
        return $this->transmitted;
    }

    public function getPostedBy(): ?User
    {
        return $this->postedBy;
    }

    public function getPaidOn(): ?\DateTimeImmutable
    {
        return $this->paidOn;
    }
}
