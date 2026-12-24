<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Payroll\Employee;
use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Hiring\HiringChecklist;

/**
 * The level an agreement gives after some months in the one held (2216, « période d'accueil », step 9E.2): « niveau 2 A » becomes
 * « niveau 2 B » six months after the day it was given, three after a promotion from 1 B. The employee's fiche proposes it, nothing
 * writes it. Null when the level leads nowhere, when later terms already change it, for an employee gone before that day or
 * for an apprentice, paid on the year of the contract. Pure.
 */
final readonly class AgreementLevelStep
{
    private function __construct(
        public AgreementLevel $from,
        public AgreementLevel $to,
        /** The day the level held was given: the months count from it. */
        public \DateTimeImmutable $givenOn,
        public int $months,
        /** The day the next level applies from. */
        public \DateTimeImmutable $on,
    ) {
    }

    public static function of(?CollectiveAgreement $agreement, Employee $employee, \DateTimeImmutable $day): ?self
    {
        $current = $employee->termsAt($day);
        $held = $current->getAgreementLevel();
        $level = null === $agreement || null === $held ? null : $agreement->getLevel($held);
        $next = null === $level?->becomes ? null : $agreement?->getLevel($level->becomes['level']);
        if (null === $level || null === $level->becomes || null === $next || ContractType::Apprenticeship === $employee->getContractType()) {
            return null;
        }
        [$givenOn, $before] = [$current->getEffectiveFrom(), null];
        foreach (array_reverse($employee->getTerms()) as $terms) {
            if ($terms->getEffectiveFrom() > $current->getEffectiveFrom()) {
                if ($terms->getAgreementLevel() !== $held) {
                    return null;
                }
                continue;
            }
            if ($terms->getAgreementLevel() !== $held) {
                $before = $terms->getAgreementLevel();
                break;
            }
            $givenOn = $terms->getEffectiveFrom();
        }
        $promotion = $level->becomes['after_promotion'] ?? null;
        $months = null !== $promotion && $promotion['from'] === $before ? $promotion['after_months'] : $level->becomes['after_months'];
        $on = HiringChecklist::addMonths($givenOn, $months);

        return null !== $employee->getExitOn() && $employee->getExitOn() < $on ? null : new self($level, $next, $givenOn, $months, $on);
    }

    /** « Le niveau 2 A (période d'accueil) ». */
    public function held(): string
    {
        return 'Le '.mb_lcfirst($this->from->label);
    }

    /** « Passer au niveau 2 B ». */
    public function title(): string
    {
        return 'Passer au '.mb_lcfirst($this->to->label);
    }
}
