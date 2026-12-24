<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\Clause\NoticeClause;
use App\Service\Payroll\Exit\LegalNotice;
use App\Service\Payroll\Hiring\HiringChecklist;
use App\Service\Regulatory\RegulatorySnapshot;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The notice a collective agreement sets for an exit (clause `notice`, step 9A.10; conception § 16.3), pure, next to
 * LegalNotice (the law's). A dismissal (personal, economic, a mise à la retraite): the longest of the agreement's
 * and the law's when the clause's rule says so, the law's winning a tie; a resignation or a retirement of the
 * employee: the agreement's (a retirement has the law's too, the longest holds); nothing for a serious or gross
 * misconduct, nor for an exit with no notice. From the coefficient the clause names (1486, art. 4.2: an ETAM at 400), a
 * dismissal or a resignation has one duration whatever the seniority; a voluntary retirement keeps its own steps.
 * From the age the clause names (1486, art. 4.6: 70), a mise à la retraite has its own notice; the age is read on the last day of the
 * contract, where the conditions of a mise à la retraite are (Cass. soc., 10 October 2007, n° 06-42.781). A proposal: the last day
 * typed is the notice's end, and shortfall() says when it comes too early. A notice in days (1979: 8 or 15 days under six
 * months, or 15 days of a resignation under two years) is not in propose(), which counts months: daysOf() gives its calendar days,
 * the day of the notification the first of them, as for months (step 9D.5). A legal notice in months is longer and wins.
 *
 * @phpstan-import-type NoticeStep from NoticeClause
 */
final class AgreementNotice
{
    public const string LONGEST_WITH_LEGAL = 'longest_with_legal';

    /**
     * @return ?array{months: BigDecimal, origin: 'legal'|'agreement', agreementMonths: BigDecimal, legalMonths: ?int} null: nothing is proposed
     */
    public static function propose(NoticeClause $clause, string $category, ExitReason $reason, ?ExitGround $ground, int $seniorityMonths, ?int $legalMonths, ?int $coefficient = null, ?int $ageAtExit = null): ?array
    {
        if (true === $ground?->isMisconduct() || !isset($clause->byCategory[$category])) {
            return null;
        }
        $steps = self::steps($clause, $category, $reason);
        if (null === $steps) {
            return null;
        }
        $months = self::reached($steps, $seniorityMonths)['months'] ?? null;
        $threshold = $clause->fromCoefficient[$category] ?? null;
        if (null !== $threshold && null !== $coefficient && $coefficient >= $threshold['coefficient'] && ExitReason::Retirement !== $reason) {
            $months = $threshold['months'];
        }
        $retirement = $clause->mandatoryRetirement[$category] ?? null;
        if (ExitReason::MandatoryRetirement === $reason && null !== $retirement && null !== $ageAtExit && $ageAtExit >= $retirement['age']) {
            $months = $retirement['months'];
        }
        if (null === $months) {
            return null;
        }
        $legal = ExitReason::Resignation === $reason ? null : $legalMonths;
        $legalWins = null !== $legal && self::LONGEST_WITH_LEGAL === $clause->rule && BigDecimal::of($legal)->isGreaterThanOrEqualTo($months);

        return ['months' => $legalWins ? BigDecimal::of($legal) : $months, 'origin' => $legalWins ? 'legal' : 'agreement', 'agreementMonths' => $months, 'legalMonths' => $legal];
    }

    /** The calendar days of the notice when the text gives it in days at that seniority, null when it gives months or nothing. */
    public static function daysOf(NoticeClause $clause, string $category, ExitReason $reason, ?ExitGround $ground, int $seniorityMonths): ?int
    {
        $steps = true === $ground?->isMisconduct() ? null : self::steps($clause, $category, $reason);

        return null === $steps ? null : self::reached($steps, $seniorityMonths)['days'] ?? null;
    }

    /** @return list<NoticeStep>|null the steps of the category for that reason */
    private static function steps(NoticeClause $clause, string $category, ExitReason $reason): ?array
    {
        $byGround = $clause->byCategory[$category] ?? null;

        return null === $byGround ? null : match ($reason) {
            ExitReason::PersonalDismissal, ExitReason::EconomicDismissal, ExitReason::MandatoryRetirement => $byGround['dismissal'],
            ExitReason::Resignation => $byGround['resignation'],
            ExitReason::Retirement => $byGround['retirement'] ?? $byGround['resignation'],
            default => null,
        };
    }

    /**
     * @param list<NoticeStep> $steps
     *
     * @return NoticeStep|null the last step that seniority reaches
     */
    private static function reached(array $steps, int $seniorityMonths): ?array
    {
        $reached = null;
        foreach ($steps as $step) {
            if ($step['fromMonths'] <= $seniorityMonths) {
                $reached = $step;
            }
        }

        return $reached;
    }

    /** Whole months of seniority on the day of the notification. */
    public static function seniorityMonths(\DateTimeImmutable $hiredOn, \DateTimeImmutable $notifiedOn): int
    {
        $span = $hiredOn->setTime(0, 0)->diff($notifiedOn->setTime(0, 0));

        return $span->y * 12 + $span->m;
    }

    /**
     * The sentence the exit tab prints: the agreement's notice with its origin when the dossier has one for this
     * category, the law's otherwise (LegalNotice::proposal()).
     */
    public static function sentence(?NoticeClause $clause, ?string $category, string $idcc, ExitReason $reason, ?ExitGround $ground, \DateTimeImmutable $hiredOn, ?\DateTimeImmutable $notifiedOn, RegulatorySnapshot $regulatory, ?int $coefficient = null, ?int $ageAtExit = null): ?string
    {
        $legal = LegalNotice::proposal($reason, $ground, $hiredOn, $notifiedOn, $regulatory);
        if (null === $clause || null === $category || null === $notifiedOn) {
            return $legal;
        }
        $days = self::daysOf($clause, $category, $reason, $ground, self::seniorityMonths($hiredOn, $notifiedOn));
        if (null !== $days && null === LegalNotice::months($reason, $ground, $hiredOn, $notifiedOn, $regulatory)) {
            return \sprintf('Préavis proposé : %d jours (conventionnel, convention IDCC %s ; la loi ne fixe rien), à compter de la notification, ce jour compris ; le dernier jour du contrat est sa fin, effectué ou non.', $days, $idcc);
        }
        $proposal = self::propose($clause, $category, $reason, $ground, self::seniorityMonths($hiredOn, $notifiedOn), LegalNotice::months($reason, $ground, $hiredOn, $notifiedOn, $regulatory), $coefficient, $ageAtExit);
        if (null === $proposal) {
            return $legal;
        }
        $months = self::duration(...);
        $other = 'legal' === $proposal['origin']
            ? \sprintf('la convention prévoit %s', $months($proposal['agreementMonths']))
            : (null === $proposal['legalMonths'] ? 'la loi ne fixe rien' : \sprintf('la loi prévoit %s', $months(BigDecimal::of($proposal['legalMonths']))));

        return \sprintf(
            'Préavis proposé : %s (%s, convention IDCC %s ; %s), à compter de la notification ; le dernier jour du contrat est sa fin, effectué ou non.',
            $months($proposal['months']),
            'legal' === $proposal['origin'] ? 'légal, le plus long des deux' : 'conventionnel',
            $idcc,
            $other,
        );
    }

    /**
     * The last day typed when it comes before the end of the notice (step 12.1), null when it does not or no notice is set. The
     * notice runs from the notification: a contract notified on 2 March with three months ends on 1 June or later.
     */
    public static function shortfall(?NoticeClause $clause, ?string $category, ExitReason $reason, ?ExitGround $ground, \DateTimeImmutable $hiredOn, ?\DateTimeImmutable $notifiedOn, \DateTimeImmutable $exitOn, RegulatorySnapshot $regulatory, ?int $coefficient = null, ?int $ageAtExit = null): ?string
    {
        if (null === $notifiedOn) {
            return null;
        }
        $legal = LegalNotice::months($reason, $ground, $hiredOn, $notifiedOn, $regulatory);
        $days = null === $clause || null === $category || null !== $legal ? null : self::daysOf($clause, $category, $reason, $ground, self::seniorityMonths($hiredOn, $notifiedOn));
        if (null !== $days) {
            return self::tooEarly($days.' jours', $notifiedOn, $notifiedOn->modify(\sprintf('+%d days', $days - 1)), $exitOn);
        }
        $proposal = null === $clause || null === $category ? null : self::propose($clause, $category, $reason, $ground, self::seniorityMonths($hiredOn, $notifiedOn), $legal, $coefficient, $ageAtExit);
        $months = $proposal['months'] ?? (null === $legal ? null : BigDecimal::of($legal));
        if (null === $months) {
            return null;
        }
        $whole = $months->toScale(0, RoundingMode::Down);
        $days = $months->minus($whole)->multipliedBy(30)->toScale(0, RoundingMode::Down)->toInt();
        // From date to date: the eve of the same day, or the month's last day when it has no such day (31/08 and three months: 30/11).
        $end = HiringChecklist::addMonths($notifiedOn, $whole->toInt());
        $end = $end->modify(\sprintf('%+d days', $days - ($end->format('j') === $notifiedOn->format('j') ? 1 : 0)));

        return self::tooEarly(self::duration($months), $notifiedOn, $end, $exitOn);
    }

    private static function tooEarly(string $duration, \DateTimeImmutable $notifiedOn, \DateTimeImmutable $end, \DateTimeImmutable $exitOn): ?string
    {
        return $exitOn >= $end ? null : \sprintf(
            'Un préavis de %s notifié le %s court jusqu’au %s ; le dernier jour du contrat est le %s.',
            $duration,
            $notifiedOn->format('d/m/Y'),
            $end->format('d/m/Y'),
            $exitOn->format('d/m/Y'),
        );
    }

    private static function duration(BigDecimal $months): string
    {
        return str_replace('.', ',', (string) $months->strippedOfTrailingZeros()).' mois';
    }
}
