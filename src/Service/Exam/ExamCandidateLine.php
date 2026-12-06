<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Identity\User;

/**
 * A student of the class in « Nouvelle épreuve »: ticked or not, their extra time as typed (proposed from
 * their aménagements) and what it reads as (empty is none; null: not a whole number from 0 to 100).
 */
final readonly class ExamCandidateLine
{
    public function __construct(
        public User $student,
        public bool $ticked,
        public string $extraTyped,
        public ?int $extraTime,
    ) {
    }
}
