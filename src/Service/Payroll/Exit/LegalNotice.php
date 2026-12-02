<?php

declare(strict_types=1);

namespace App\Service\Payroll\Exit;

use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Service\Regulatory\RegulatorySnapshot;

/**
 * The notice the law sets for an exit (step 4.8a), pure: what the Fin de contrat tab proposes. A dismissal not for
 * a serious or gross misconduct, a retirement or a mise à la retraite give one month from six months of seniority
 * on the day of the notification and two months from two years (L1234-1, L1237-6, L1237-10,
 * `social.notice.legal_duration`); under six months, and for a resignation, the convention or the custom decides,
 * nothing is proposed. A proposal only: the last day typed is the notice's end.
 */
final class LegalNotice
{
    public const string KEY = 'social.notice.legal_duration';

    /** The months of notice, null when the law sets none for this exit. */
    public static function months(ExitReason $reason, ?ExitGround $ground, \DateTimeImmutable $hiredOn, \DateTimeImmutable $notifiedOn, RegulatorySnapshot $regulatory): ?int
    {
        if (!$reason->hasLegalNotice() || true === $ground?->isMisconduct()) {
            return null;
        }
        $span = $hiredOn->setTime(0, 0)->diff($notifiedOn->setTime(0, 0));
        $months = $span->y * 12 + $span->m;
        if ($months >= $regulatory->integer(self::KEY, 'long_seniority_months')) {
            return $regulatory->integer(self::KEY, 'long_notice_months');
        }
        if ($months >= $regulatory->integer(self::KEY, 'short_seniority_months')) {
            return $regulatory->integer(self::KEY, 'short_notice_months');
        }

        return null;
    }

    /** The sentence the tab prints, null when there is nothing to say. */
    public static function proposal(ExitReason $reason, ?ExitGround $ground, \DateTimeImmutable $hiredOn, ?\DateTimeImmutable $notifiedOn, RegulatorySnapshot $regulatory): ?string
    {
        if (true === $ground?->isMisconduct() && ExitReason::PersonalDismissal === $reason) {
            return \sprintf('%s : ni préavis ni indemnité légale de licenciement ; l’indemnité compensatrice de congés payés reste due.', $ground->label());
        }
        if (null === $notifiedOn || !$reason->hasLegalNotice()) {
            return null;
        }
        $span = $hiredOn->setTime(0, 0)->diff($notifiedOn->setTime(0, 0));
        $seniority = \sprintf('%d an%s %d mois', $span->y, $span->y > 1 ? 's' : '', $span->m);
        $months = self::months($reason, $ground, $hiredOn, $notifiedOn, $regulatory);

        return null === $months
            ? \sprintf('Ancienneté à la notification : %s. Moins de six mois : la loi ne fixe pas le préavis (convention ou usage).', $seniority)
            : \sprintf('Préavis légal proposé : %d mois (ancienneté de %s à la notification, article L1234-1 du code du travail), à compter de la notification ; le dernier jour du contrat est sa fin, effectué ou non.', $months, $seniority);
    }
}
