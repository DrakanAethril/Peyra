<?php

declare(strict_types=1);

namespace App\Service\Tax\Portal;

use App\Enum\Tax\FiscalDeadlineState;
use App\Service\Shared\Portal\WorkingDays;
use App\Service\Tax\Vat\VatPeriod;

/**
 * The fiscal calendar's rules (step 3.2; design-ux.md § 3.2 « Échéancier fiscal »: deadlines at the
 * dossier's date, late ones in red), pure: a CA3 is filed and paid by a day of the month after its
 * period (fiscal.vat.ca3_due_day), and an obligation's state is read at the dossier's date; the
 * corporate tax's payments (step 3.7a) have their own state, `paymentState()`.
 */
final class FiscalCalendar
{
    /** Days before a deadline from which an obligation still to file is « Échéance proche ». */
    public const int NEAR_DAYS = 7;

    public static function dueOn(VatPeriod $period, int $dueDay): \DateTimeImmutable
    {
        $next = $period->end->modify('first day of next month');

        // A deadline on a day off is carried to the next working day (review 3.9).
        return WorkingDays::carried($next->setDate((int) $next->format('Y'), (int) $next->format('n'), min($dueDay, (int) $next->format('t'))));
    }

    /**
     * @param ?\DateTimeImmutable $filedOn   null: not filed
     * @param int                 $amountDue the VAT due of the filed return, in euros (0 when not filed)
     */
    public static function state(VatPeriod $period, \DateTimeImmutable $dueOn, ?\DateTimeImmutable $filedOn, int $amountDue, ?\DateTimeImmutable $paidOn, \DateTimeImmutable $today): FiscalDeadlineState
    {
        if (null !== $filedOn) {
            if ($amountDue <= 0 || null !== $paidOn) {
                return FiscalDeadlineState::Done;
            }

            return $today > $dueOn ? FiscalDeadlineState::PaymentLate : FiscalDeadlineState::ToPay;
        }
        if ($today <= $period->end) {
            return FiscalDeadlineState::Upcoming;
        }
        if ($today > $dueOn) {
            return FiscalDeadlineState::Late;
        }

        return $today >= $dueOn->modify(\sprintf('-%d days', self::NEAR_DAYS)) ? FiscalDeadlineState::Near : FiscalDeadlineState::ToFile;
    }

    /**
     * A payment the portal receives with no return to prepare first - the corporate tax's relevés 2571 and
     * 2572 (step 3.7a): done once paid; before it opens, upcoming; then to file, near within NEAR_DAYS of
     * its deadline, late past it.
     */
    public static function paymentState(\DateTimeImmutable $opensOn, \DateTimeImmutable $dueOn, bool $paid, \DateTimeImmutable $today): FiscalDeadlineState
    {
        return match (true) {
            $paid => FiscalDeadlineState::Done,
            $today < $opensOn => FiscalDeadlineState::Upcoming,
            $today > $dueOn => FiscalDeadlineState::Late,
            $today >= $dueOn->modify(\sprintf('-%d days', self::NEAR_DAYS)) => FiscalDeadlineState::Near,
            default => FiscalDeadlineState::ToFile,
        };
    }
}
