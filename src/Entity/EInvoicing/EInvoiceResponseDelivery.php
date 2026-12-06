<?php

declare(strict_types=1);

namespace App\Entity\EInvoicing;

use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Entity\Shared\AppendOnly;
use App\Repository\EInvoicing\EInvoiceResponseDeliveryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The simulated platform's journal of the customers' answers a mission programs (lot 6, step 6.3e): for
 * an invoice and a response (by its key), the dossier's day it fell due and the day the platform handled
 * it, then the status it wrote - or, when the life cycle no longer allowed it, why it was set aside.
 * Once per invoice and response (UNIQUE): what makes the delivery idempotent. Append-only; written by
 * EInvoicePlatform alone. Part of the answer key: no student screen reads it.
 */
#[ORM\Entity(repositoryClass: EInvoiceResponseDeliveryRepository::class)]
#[ORM\Table(name: 'einvoice_response_delivery')]
#[ORM\UniqueConstraint(name: 'uniq_einvoice_response_delivery', columns: ['einvoice_id', 'response_key'])]
class EInvoiceResponseDelivery implements DossierOwned, AppendOnly
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private EInvoice $einvoice;

    /** The response's key in its mission (« r3f9a01c2 »). */
    #[ORM\Column(length: 12)]
    private string $responseKey;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $dueOn;

    /** The dossier's date the platform handled it. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $handledOn;

    /** The status written; null when it was set aside. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?EInvoiceStatus $status;

    /** Why the life cycle refused it (the motive of LifecycleRules); null when written. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $skippedBecause;

    private function __construct(EInvoice $einvoice, string $responseKey, \DateTimeImmutable $dueOn, \DateTimeImmutable $handledOn, ?EInvoiceStatus $status, ?string $skippedBecause)
    {
        $this->dossier = $einvoice->getDossier();
        $this->einvoice = $einvoice;
        $this->responseKey = $responseKey;
        $this->dueOn = $dueOn;
        $this->handledOn = $handledOn;
        $this->status = $status;
        $this->skippedBecause = $skippedBecause;
    }

    public static function written(EInvoiceStatus $status, string $responseKey, \DateTimeImmutable $dueOn, \DateTimeImmutable $handledOn): self
    {
        return new self($status->getEinvoice(), $responseKey, $dueOn, $handledOn, $status, null);
    }

    public static function skipped(EInvoice $einvoice, string $responseKey, \DateTimeImmutable $dueOn, \DateTimeImmutable $handledOn, string $because): self
    {
        return new self($einvoice, $responseKey, $dueOn, $handledOn, null, $because);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEinvoice(): EInvoice
    {
        return $this->einvoice;
    }

    public function getResponseKey(): string
    {
        return $this->responseKey;
    }

    public function getDueOn(): \DateTimeImmutable
    {
        return $this->dueOn;
    }

    public function getHandledOn(): \DateTimeImmutable
    {
        return $this->handledOn;
    }

    public function getStatus(): ?EInvoiceStatus
    {
        return $this->status;
    }

    public function getSkippedBecause(): ?string
    {
        return $this->skippedBecause;
    }
}
