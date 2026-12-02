<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Identity\User;
use App\Entity\Mission\MissionAnswerKey;
use Doctrine\ORM\EntityManagerInterface;

/** Whether a teacher has recorded a corrigé (a yes or a no, never its content): read by the « Premiers pas » path. */
final readonly class RecordedAnswerKeys
{
    public function __construct(private EntityManagerInterface $entities)
    {
    }

    public function hasRecordedAny(User $teacher): bool
    {
        return [] !== $this->entities->createQuery('SELECT k.id FROM '.MissionAnswerKey::class.' k WHERE k.recordedAt IS NOT NULL AND k.recordedBy = :me')
            ->setParameter('me', $teacher)
            ->setMaxResults(1)
            ->getResult();
    }
}
