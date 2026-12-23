<?php

declare(strict_types=1);

namespace App\Service\Mission\Preparation;

use App\Entity\Mission\Mission;
use App\Enum\Accounting\AccountingBehaviour;
use App\Service\Dossier\Demo\DemoPayrollMissionFile;
use App\Service\Dossier\Demo\DemoYearMissionFile;
use App\Service\Shared\DateValue;

/**
 * What a mission needs done in a dossier before its student opens it (step 12.4): the dossier's date - the month its
 * statement speaks of - and the gestures of the months before, those the company's file writes as the mission's `setup`
 * (DemoPayrollMissionFile, DemoYearMissionFile). Kept on the mission as the file wrote them (Mission::$prelude), so that
 * a mission given in a year begins as its answer key did, whatever the file says since; a duplicate carries it. The days
 * the file gives to hand the mission in are proposed at the gift.
 *
 * @phpstan-import-type PayrollGesture from DemoPayrollMissionFile
 * @phpstan-import-type TypedGesture from DemoYearMissionFile
 */
final readonly class MissionPrelude
{
    /** How a fault names what is played. */
    public const string ORIGIN = 'Mise en place de la mission';

    /** @param list<mixed> $gestures as the file writes them */
    public function __construct(
        public ?\DateTimeImmutable $date,
        public array $gestures,
        public AccountingBehaviour $behaviour,
        public int $dueDays,
    ) {
    }

    /** The mission's, null when it has none. */
    public static function of(Mission $mission): ?self
    {
        $data = $mission->getPrelude();
        if (null === $data) {
            return null;
        }
        $date = $data['date'] ?? null;
        $gestures = $data['gestures'] ?? [];

        return new self(
            \is_string($date) ? DateValue::parse($date) : null,
            \is_array($gestures) ? array_values($gestures) : [],
            \is_string($data['behaviour'] ?? null) ? AccountingBehaviour::from($data['behaviour']) : $mission->getBehaviour(),
            \is_int($data['dueDays'] ?? null) ? $data['dueDays'] : 7,
        );
    }

    /** Whether a dossier has anything to wait for. */
    public function changesTheDossier(): bool
    {
        return null !== $this->date || [] !== $this->gestures;
    }

    /** @return array{date: ?string, gestures: list<mixed>, behaviour: string, dueDays: int} */
    public function toArray(): array
    {
        return ['date' => $this->date?->format('Y-m-d'), 'gestures' => $this->gestures, 'behaviour' => $this->behaviour->value, 'dueDays' => $this->dueDays];
    }

    /**
     * The gestures as AnswerGestures plays them.
     *
     * @return list<string|PayrollGesture|TypedGesture>
     */
    public function read(): array
    {
        $read = [];
        foreach ($this->gestures as $i => $gesture) {
            $where = self::ORIGIN.' : geste '.((int) $i + 1);
            $kind = \is_array($gesture) && 1 === \count($gesture) ? array_key_first($gesture) : null;
            if (\is_array($gesture) && \is_string($kind) && \in_array($kind, DemoPayrollMissionFile::GESTURES, true)) {
                $read[] = DemoPayrollMissionFile::gesture($kind, $gesture[$kind], $this->behaviour, $where.'.'.$kind);
            } else {
                array_push($read, ...DemoYearMissionFile::gestures([$gesture], $where));
            }
        }

        return $read;
    }
}
