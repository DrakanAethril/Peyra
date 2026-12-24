<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\MonthlyFilingState;
use App\Service\Shared\FrenchFormat;

/**
 * The DSN of a month on a given day (lot 13, §§ 2.1 and 6.1), pure: what it would declare, what the portal would answer,
 * what was filed already, and what may be done - file it, replace the filing in force, or neither and why.
 *
 * - Nobody files what Peyra cannot build: a month to come, a month without a validated payslip, an employee of the month
 *   without theirs. This holds at every assistance level: it is not an anomaly of the portal.
 * - A filing in force - the last one accepted - is replaced until the day before the due date, whole, as often as needed;
 *   from that day on, an error is corrected on the next month's pay.
 * - A rejected filing counts for nothing: neither in force, nor replacing.
 */
final readonly class MonthlyFilingSheet
{
    /**
     * @param ?MonthlyFilingContent $content   null for a month without a validated payslip
     * @param list<string>          $missing   the employees of the month without a validated payslip, by name
     * @param list<SocialAnomaly>   $anomalies what the portal would find today
     * @param list<SocialFiling>    $filings   the month's, oldest first
     */
    public function __construct(
        public \DateTimeImmutable $month,
        public \DateTimeImmutable $today,
        public \DateTimeImmutable $dueOn,
        public ?MonthlyFilingContent $content,
        public array $missing,
        public array $anomalies,
        public array $filings,
        public bool $closed,
    ) {
    }

    /** The filing in force: the last one accepted. */
    public function current(): ?SocialFiling
    {
        foreach (array_reverse($this->filings) as $filing) {
            if ($filing->isAccepted()) {
                return $filing;
            }
        }

        return null;
    }

    public function last(): ?SocialFiling
    {
        return $this->filings[array_key_last($this->filings) ?? 0] ?? null;
    }

    /** The accepted filing that took the place of that one, null while it is in force or when it was rejected. */
    public function replacementOf(SocialFiling $filing): ?SocialFiling
    {
        foreach ($this->filings as $other) {
            if ($other->isAccepted() && $other->getReplacesNumber() === $filing->getNumber()) {
                return $other;
            }
        }

        return null;
    }

    /** Where the month stands; a replacement that came back rejected leaves the filing in force. */
    public function state(): MonthlyFilingState
    {
        $current = $this->current();

        return match (true) {
            null !== $current => $current->isLate() ? MonthlyFilingState::FiledLate : MonthlyFilingState::Filed,
            [] !== $this->filings => MonthlyFilingState::Rejected,
            default => MonthlyFilingState::NotFiled,
        };
    }

    /** The last day a filing in force is still replaced: the day before the due date. */
    public function replaceableUntil(): \DateTimeImmutable
    {
        return $this->dueOn->modify('-1 day');
    }

    /** Whether the portal would refuse any deposit of this month by now, whatever it says: nothing to correct any more. */
    public function isTooLate(): bool
    {
        return MonthlyFilingControls::isTooLate($this->today, $this->dueOn);
    }

    /** The due date come or gone, from which day a filing is no longer replaced. */
    public function reached(): string
    {
        return $this->today > $this->dueOn ? \sprintf('L’échéance du %s est passée', FrenchFormat::date($this->dueOn)) : 'L’échéance est aujourd’hui';
    }

    /** Why nothing is filed for this month today, null when something may be. */
    public function impediment(): ?string
    {
        if ($this->month > $this->today) {
            return \sprintf('La DSN %s se dépose une fois le mois commencé et ses bulletins validés.', FrenchFormat::ofPeriod($this->month));
        }
        if (null !== $this->current() && $this->today >= $this->dueOn) {
            $next = $this->month->modify('first day of next month');

            return \sprintf('%s : une erreur se corrige sur la paie %s, et la DSN de ce mois-là la portera.', $this->reached(), FrenchFormat::ofPeriod($next));
        }
        if (null === $this->content) {
            return \sprintf('Aucun bulletin validé en %s.', FrenchFormat::period($this->month));
        }
        if ([] !== $this->missing) {
            return \sprintf('Validez d’abord les bulletins de : %s.', implode(', ', $this->missing));
        }

        return null;
    }

    /** @return list<string> what changed in the dossier since the filing in force, a sentence each */
    public function changes(): array
    {
        $current = $this->current();

        return null === $current || null === $this->content ? [] : MonthlyFilingChanges::between($current->getMonthlyContent(), $this->content);
    }
}
