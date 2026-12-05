<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Enum\Accounting\JournalType;

/**
 * What a Sage deposit needs to know of the student's copy, as primitives (lot 8, step 8.2): its
 * accounts, third parties, journals, exercises and their periods. The correspondences, the start
 * and the plan of a deposit are pure functions over it; the reader that builds it from the database
 * is the deposit's (step 8.3).
 */
final readonly class DossierPlan
{
    /** @var array<string, DossierPlanAccount> by « #number » */
    private array $accountsByNumber;

    /**
     * @param list<DossierPlanAccount>    $accounts
     * @param list<DossierPlanThirdParty> $thirdParties
     * @param list<DossierPlanJournal>    $journals
     * @param list<DossierPlanExercise>   $exercises    in their order
     */
    public function __construct(
        public array $accounts,
        public array $thirdParties,
        public array $journals,
        public array $exercises,
    ) {
        $byNumber = [];
        foreach ($accounts as $account) {
            $byNumber['#'.$account->number] = $account;
        }
        $this->accountsByNumber = $byNumber;
    }

    public function account(string $number): ?DossierPlanAccount
    {
        return $this->accountsByNumber['#'.$number] ?? null;
    }

    public function thirdParty(string $code): ?DossierPlanThirdParty
    {
        foreach ($this->thirdParties as $thirdParty) {
            if ($thirdParty->code === $code) {
                return $thirdParty;
            }
        }

        return null;
    }

    public function journal(string $code): ?DossierPlanJournal
    {
        foreach ($this->journals as $journal) {
            if ($journal->code === $code) {
                return $journal;
            }
        }

        return null;
    }

    /** @return list<string> the codes of the à-nouveaux journals */
    public function openingJournals(): array
    {
        return array_values(array_map(
            static fn (DossierPlanJournal $journal): string => $journal->code,
            array_filter($this->journals, static fn (DossierPlanJournal $journal): bool => JournalType::Opening === $journal->type),
        ));
    }

    /** @return list<string> the first day of each exercise, « Y-m-d » */
    public function exerciseStarts(): array
    {
        return array_map(static fn (DossierPlanExercise $exercise): string => $exercise->startsOn->format('Y-m-d'), $this->exercises);
    }

    public function exerciseAt(\DateTimeImmutable $day): ?DossierPlanExercise
    {
        foreach ($this->exercises as $exercise) {
            if ($exercise->contains($day)) {
                return $exercise;
            }
        }

        return null;
    }

    /** @return list<DossierPlanExercise> the exercises still open, or every one when all are closed */
    public function openExercises(): array
    {
        $open = array_values(array_filter($this->exercises, static fn (DossierPlanExercise $exercise): bool => !$exercise->closed));

        return [] === $open ? $this->exercises : $open;
    }
}
