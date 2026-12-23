<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamCandidate;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;

/**
 * What « Nouvelle épreuve » will prepare (lot 6, step 6.1a), a pure function of the class's students,
 * the mission chosen, the teacher, the choices and the real day: the subject's faults (none chosen, not
 * the teacher's, without a template, played on Sage), the settings and theirs, the candidates - every
 * student ticked on the first display, an exam being individual - and their extra time, proposed from
 * their aménagements, and the récapitulatif's sentence.
 */
final readonly class ExamPlan
{
    public const string ON_SAGE = 'Une épreuve se passe dans Peyra : une mission réalisée sur Sage ne peut pas en être le sujet.';

    /**
     * @param list<ExamCandidateLine> $lines
     * @param array<string, string>   $faults by field: mission, kind, title, duration, date, time, level,
     *                                        behaviour, documents, students, extra
     */
    private function __construct(
        public SchoolClass $schoolClass,
        public ?Mission $mission,
        public ?ExamSettings $settings,
        public array $lines,
        public array $faults,
        public ExamChoices $choices,
        public \DateTimeImmutable $now,
    ) {
    }

    /** @param list<User> $students the class's, in its order */
    public static function of(SchoolClass $class, array $students, ?Mission $mission, User $teacher, ExamChoices $choices, \DateTimeImmutable $now): self
    {
        $faults = [];
        if (null === $mission) {
            $faults['mission'] = 'Choisissez la mission qui sert de sujet.';
        } elseif (!$mission->isCommon() && $mission->getAuthor() !== $teacher) {
            $faults['mission'] = 'Le sujet est une de vos missions, ou une mission de la bibliothèque commune.';
        } elseif (null === $mission->getTemplate()) {
            $faults['mission'] = 'Cette mission n’a plus de dossier modèle : elle ne peut pas servir de sujet.';
        } elseif ($mission->isOnSage()) {
            $faults['mission'] = self::ON_SAGE;
        }
        $title = '' === $choices->title && null !== $mission ? $mission->getTitle() : $choices->title;
        [$settings, $settingFaults] = ExamSettings::read($choices->kind, $title, $choices->duration, $choices->date, $choices->time, $choices->level, $choices->behaviour, $choices->documents, $choices->productions, $now);
        if (null === $mission && '' === trim($title)) {
            unset($settingFaults['title']); // the title is the mission's: the subject's fault says it
        }
        $faults += $settingFaults;

        $lines = [];
        foreach ($students as $student) {
            $id = $student->getId() ?? 0;
            $typed = $choices->extra[$id] ?? (string) ($student->getExtraTimePercent() ?? 0);
            $trimmed = '' === trim($typed) ? '0' : trim($typed);
            $extra = 1 === preg_match('/^\d{1,3}$/', $trimmed) && (int) $trimmed <= ExamCandidate::MAX_EXTRA_TIME ? (int) $trimmed : null;
            $ticked = null === $choices->picked || \in_array($id, $choices->picked, true);
            $lines[] = new ExamCandidateLine($student, $ticked, $typed, $extra);
            if ($ticked && null === $extra) {
                $faults['extra'] ??= \sprintf('Le temps majoré est un pourcentage entier de 0 à %d (33 pour un tiers-temps).', ExamCandidate::MAX_EXTRA_TIME);
            }
        }
        if ([] === $students) {
            $faults['students'] = 'Cette classe n’a aucun étudiant : une épreuve demande au moins un candidat.';
        } elseif ([] === array_filter($lines, static fn (ExamCandidateLine $line): bool => $line->ticked)) {
            $faults['students'] = 'Cochez au moins un candidat.';
        }

        return new self($class, $mission, $settings, $lines, $faults, $choices, $now);
    }

    public function isValid(): bool
    {
        return [] === $this->faults && null !== $this->settings && null !== $this->mission;
    }

    public function fault(string $field): ?string
    {
        return $this->faults[$field] ?? null;
    }

    /** Whether one of these fields stops the plan: a step's faults. */
    public function faultsAmong(string ...$fields): bool
    {
        return [] !== array_intersect_key($this->faults, array_flip($fields));
    }

    /** @return list<ExamCandidateLine> */
    public function ticked(): array
    {
        return array_values(array_filter($this->lines, static fn (ExamCandidateLine $line): bool => $line->ticked));
    }

    /** The ticked candidates with extra time. */
    public function withExtraTime(): int
    {
        return \count(array_filter($this->ticked(), static fn (ExamCandidateLine $line): bool => ($line->extraTime ?? 0) > 0));
    }

    /**
     * The récapitulatif's sentence: « 24 candidats, dont 2 à temps majoré ; 24 copies neuves du modèle
     * « Vasseur, à-nouveaux 2026 » seront faites maintenant. ».
     */
    public function sentence(): string
    {
        $count = \count($this->ticked());
        $extra = $this->withExtraTime();
        $template = $this->mission?->getTemplate()?->getLibraryTitle() ?? '';

        return \sprintf(
            '%d %s%s ; %d %s du modèle « %s » %s maintenant.',
            $count,
            $count > 1 ? 'candidats' : 'candidat',
            0 === $extra ? '' : \sprintf(', dont %d à temps majoré', $extra),
            $count,
            $count > 1 ? 'copies neuves' : 'copie neuve',
            $template,
            $count > 1 ? 'seront faites' : 'sera faite',
        );
    }
}
