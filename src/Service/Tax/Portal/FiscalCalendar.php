<?php

declare(strict_types=1);

namespace App\Service\Tax\Portal;

use App\Enum\Tax\FiscalDeadlineState;
use App\Service\Tax\Vat\VatPeriod;

/**
 * The fiscal calendar's rules (step 3.2; design-ux.md § 3.2 « Échéancier fiscal »: deadlines at the
 * dossier's date, late ones in red), pure: a CA3 is filed and paid by a day of the month after its
 * period (fiscal.vat.ca3_due_day), and an obligation's state is read at the dossier's date.
 */
final class FiscalCalendar
{
    /** Days before a deadline from which an obligation still to file is « Échéance proche ». */
    public const int NEAR_DAYS = 7;

    public static function dueOn(VatPeriod $period, int $dueDay): \DateTimeImmutable
    {
        $next = $period->end->modify('first day of next month');

        return $next->setDate((int) $next->format('Y'), (int) $next->format('n'), min($dueDay, (int) $next->format('t')));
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
}
