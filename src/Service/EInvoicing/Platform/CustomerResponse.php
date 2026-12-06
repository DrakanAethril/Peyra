<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;

/**
 * A customer's answer the teacher programs in a mission (lot 6, step 6.3e; set on Mission › Facture
 * électronique at step 6.3j): for one customer (by code) or for all, a buyer's status - 204 to 208, 210
 * with its motive, 211 -, written so many days after the deposit, on the first `count` invoices deposited
 * (null: all). `key` names it for good (« r3f9a01c2 »): what the platform wrote follows it.
 *
 * Part of the answer key: it lives in the mission, never on a student's screen (AnswerKeyStaysHomeTest).
 */
final readonly class CustomerResponse
{
    public const string KEY = '/^r[0-9a-f]{1,8}$/';

    public function __construct(
        public string $key,
        public ?string $customer,
        public LifecycleStatus $status,
        public int $delayDays,
        public ?int $count = null,
        public ?string $reason = null,
        public ?string $comment = null,
    ) {
        if (StatusEmitter::Buyer !== $status->emitter()) {
            throw new \LogicException('A customer answers with a buyer’s status.');
        }
        if ($delayDays < 0 || (null !== $count && $count < 1)) {
            throw new \LogicException('A delay is counted in days from the deposit, a count from one invoice.');
        }
        if (LifecycleStatus::Refused === $status && null === $reason) {
            throw new \LogicException('A refusal carries its motive.');
        }
    }

    /** @param array<array-key, mixed> $row */
    public static function fromArray(array $row): self
    {
        $int = static fn (mixed $value): ?int => \is_int($value) ? $value : null;
        $string = static fn (mixed $value): ?string => \is_string($value) && '' !== $value ? $value : null;

        return new self(
            $string($row['key'] ?? null) ?? '',
            $string($row['customer'] ?? null),
            LifecycleStatus::from($int($row['status'] ?? null) ?? 0),
            $int($row['delay'] ?? null) ?? 0,
            $int($row['count'] ?? null),
            $string($row['reason'] ?? null),
            $string($row['comment'] ?? null),
        );
    }

    /** @return array{key: string, customer: ?string, status: int, delay: int, count: ?int, reason: ?string, comment: ?string} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'customer' => $this->customer, 'status' => $this->status->value, 'delay' => $this->delayDays, 'count' => $this->count, 'reason' => $this->reason, 'comment' => $this->comment];
    }

    public function withKey(string $key): self
    {
        return new self($key, $this->customer, $this->status, $this->delayDays, $this->count, $this->reason, $this->comment);
    }
}
