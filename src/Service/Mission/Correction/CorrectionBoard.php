<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Mission\MissionAssignment;

/** Every copy of a mission given to a distribution, compared (step 2.11b), in name order. */
final readonly class CorrectionBoard
{
    /** @param list<CorrectionCopy> $copies */
    public function __construct(
        public MissionAssignment $assignment,
        public bool $hasAnswerKey,
        public array $copies,
    ) {
    }

    public function position(int $dossierId): ?int
    {
        foreach ($this->copies as $i => $copy) {
            if ($copy->dossier->getId() === $dossierId) {
                return $i;
            }
        }

        return null;
    }

    public function decidedCount(): int
    {
        return \count(array_filter($this->copies, static fn (CorrectionCopy $copy): bool => null !== $copy->assessment));
    }

    /** How many other copies share a gap (« Même écart chez 8 autres étudiants »). */
    public function othersWith(string $signature, int $dossierId): int
    {
        $count = 0;
        foreach ($this->copies as $copy) {
            if ($copy->dossier->getId() !== $dossierId && \in_array($signature, array_column($copy->gaps, 'signature'), true)) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * The view by error: each gap with the copies that made it, the most frequent first
     * (« 12 étudiants ont utilisé 607 au lieu de 601 »).
     *
     * @return list<array{text: string, count: int, copies: list<CorrectionCopy>}>
     */
    public function byError(): array
    {
        $errors = [];
        foreach ($this->copies as $copy) {
            $seen = [];
            foreach ($copy->gaps as $gap) {
                if (isset($seen[$gap['signature']])) {
                    continue;
                }
                $seen[$gap['signature']] = true;
                $errors[$gap['signature']] ??= ['text' => $gap['text'], 'count' => 0, 'copies' => []];
                ++$errors[$gap['signature']]['count'];
                $errors[$gap['signature']]['copies'][] = $copy;
            }
        }
        $errors = array_values($errors);
        usort($errors, static fn (array $a, array $b): int => [$b['count'], $a['text']] <=> [$a['count'], $b['text']]);

        return $errors;
    }
}
