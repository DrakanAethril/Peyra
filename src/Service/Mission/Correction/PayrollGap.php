<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

/**
 * One gap of a student's payroll against the answer key (lot 9, step 9A.12; conception § 16.4): the employee it is on
 * (« S012 Élodie Masson »), the point compared - `employee` (absent from the copy), `level`, `modality`, `trialPeriod`, `notice`,
 * `indemnity` -, what was expected and what was found, already in words (null: nothing there).
 */
final readonly class PayrollGap
{
    public const array POINTS = [
        'employee' => 'Salarié',
        'level' => 'Niveau',
        'modality' => 'Modalité',
        'trialPeriod' => 'Période d’essai',
        'notice' => 'Préavis',
        'indemnity' => 'Indemnité de rupture',
    ];

    public function __construct(
        public string $employee,
        public string $point,
        public ?string $expected,
        public ?string $found,
    ) {
    }

    public function label(): string
    {
        return self::POINTS[$this->point] ?? $this->point;
    }

    /** What makes two students' gaps the same error (« Même écart chez 3 autres »). */
    public function signature(): string
    {
        return implode('|', ['payroll', $this->point, $this->employee, $this->expected ?? '', $this->found ?? '']);
    }

    /** The gap in words, for « Lecture de l'écart ». */
    public function sentence(): string
    {
        if ('employee' === $this->point) {
            return \sprintf('Paie · %s : salarié introuvable dans le dossier.', $this->employee);
        }

        return \sprintf('Paie · %s · %s : %s attendu, %s.', $this->employee, mb_strtolower($this->label()), $this->expected ?? '—', null === $this->found ? 'rien de saisi' : $this->found.' saisi');
    }
}
