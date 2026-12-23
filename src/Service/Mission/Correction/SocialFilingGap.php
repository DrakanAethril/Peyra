<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

/**
 * One gap of a student's social filings against the answer key (lot 13, § 5.4): the filing it is on (« DSN d’août 2026 »,
 * « Signalement d’arrêt de travail · T07 Patrick Desgranges »), what is wrong - not filed (`missing`), the filing of the
 * starting point not replaced (`kept`), filed after its due date (`late`), or one of the days typed (DATES) -, what was
 * expected and what was found, already in words (null: no date). `unit` is the rank of the expected filing it counts against.
 */
final readonly class SocialFilingGap
{
    public const array DATES = [
        'firstDay' => 'Premier jour d’arrêt',
        'lastWorkedOn' => 'Dernier jour travaillé',
        'expectedEnd' => 'Fin prévue',
        'noticedOn' => 'Avis reçu',
        'returnOn' => 'Reprise',
        'interviewOn' => 'Entretien préalable',
    ];

    public function __construct(
        public int $unit,
        public bool $event,
        public string $subject,
        public string $point,
        public ?string $expected,
        public ?string $found,
    ) {
    }

    public function label(): string
    {
        return match ($this->point) {
            'missing' => $this->event ? 'Non fait' : 'Non déposée',
            'kept' => 'Non remplacé',
            'late' => 'Hors délai',
            default => self::DATES[$this->point] ?? $this->point,
        };
    }

    /** What makes two students' gaps the same error (« Même écart chez 3 autres »). */
    public function signature(): string
    {
        return implode('|', ['social', $this->point, $this->subject, $this->expected ?? '', $this->found ?? '']);
    }

    /** The gap in words, for « Lecture de l'écart ». */
    public function sentence(): string
    {
        return $this->subject.' : '.match ($this->point) {
            'missing' => \sprintf('%s (%s).', $this->event ? 'non fait' : 'non déposée', $this->expected),
            'kept' => \sprintf('le dépôt %s du dossier de départ n’a pas été remplacé.', $this->found),
            'late' => \sprintf('%s %s, hors délai (%s).', $this->event ? 'fait' : 'déposée', $this->found, $this->expected),
            default => mb_strtolower($this->label()).match (true) {
                null === $this->found => \sprintf(', aucune date saisie, %s attendu.', $this->expected),
                null === $this->expected => \sprintf(' le %s, aucune date attendue.', $this->found),
                default => \sprintf(' le %s au lieu du %s.', $this->found, $this->expected),
            },
        };
    }
}
