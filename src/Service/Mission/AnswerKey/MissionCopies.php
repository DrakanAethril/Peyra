<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\MissionSheet;
use Doctrine\DBAL\Connection;

/**
 * « Dupliquer » a mission (steps 2.9a and 12.4): the teacher's own copy (MissionSheet::duplicate()), and, of a mission of
 * the common library, its answer key with it - nobody but Peyra ever played it, and it could not be read otherwise.
 */
final readonly class MissionCopies
{
    public function __construct(private MissionSheet $sheet, private AnswerKeys $answerKeys, private Connection $connection)
    {
    }

    /** @throws MissionRefused */
    public function duplicate(Mission $source, User $teacher, \DateTimeImmutable $now): Mission
    {
        // Not wrapInTransaction(): it closes the entity manager on a refusal.
        $this->connection->beginTransaction();
        try {
            $copy = $this->sheet->duplicate($source, $teacher, $now);
            if ($source->isCommon()) {
                $this->answerKeys->carry($source, $copy, $teacher, $now);
            }
            $this->connection->commit();

            return $copy;
        } catch (\Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }
    }
}
