<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Enum\Payroll\SocialAnomalyCode;
use App\Service\Shared\FrenchFormat;

/**
 * What the simulated social portal finds in an event reported (lot 13, § 3), pure: the blocking anomalies (R), then those
 * the report says of an accepted filing (A). The common ones - NIR, activity code, address - are the DSN of a month's.
 * A sentence names the employee and the datum, never the date expected - but the due date, which is public.
 */
final class EventFilingControls
{
    /** @return list<SocialAnomaly> */
    public static function of(FiledEvent $event, \DateTimeImmutable $filedOn, \DateTimeImmutable $dueOn): array
    {
        $number = [$event->person->number];
        $found = MonthlyFilingControls::ofPerson($event->person);
        if (null === $event->employer->nafCode || '' === $event->employer->nafCode) {
            $found[] = SocialAnomaly::of(SocialAnomalyCode::ActivityCodeMissing, 'Code APE absent.');
        }
        $found = [...$found, ...match (true) {
            $event instanceof FiledSickLeave => self::ofLeave($event, $filedOn),
            $event instanceof FiledReturn => $event->returnOn > $event->leave->lastWorkedOn ? [] : [SocialAnomaly::of(SocialAnomalyCode::ReturnBeforeLeave, 'La reprise précède l’arrêt.', $number)],
            $event instanceof FiledContractEnd => self::ofEnd($event),
            default => [],
        }];
        if ($filedOn > $dueOn) {
            $found[] = SocialAnomaly::of(SocialAnomalyCode::EventLate, \sprintf('Signalement en retard : il était attendu le %s au plus tard.', FrenchFormat::date($dueOn)));
        }
        usort($found, static fn (SocialAnomaly $one, SocialAnomaly $other): int => $other->code->isBlocking() <=> $one->code->isBlocking());

        return $found;
    }

    /** @return list<SocialAnomaly> */
    private static function ofLeave(FiledSickLeave $event, \DateTimeImmutable $filedOn): array
    {
        $leave = $event->leave;
        $found = [];
        $add = static function (SocialAnomalyCode $code, string $motive) use (&$found, $event): void {
            $found[] = SocialAnomaly::of($code, $motive, [$event->person->number]);
        };
        if ($leave->lastWorkedOn > $filedOn) {
            $add(SocialAnomalyCode::LastWorkedAfterDeposit, 'Le dernier jour travaillé est postérieur au dépôt.');
        }
        if ($leave->lastWorkedOn < $event->person->contract->hiredOn) {
            $add(SocialAnomalyCode::LastWorkedBeforeContract, 'Le dernier jour travaillé précède le début du contrat.');
        }
        if ($leave->expectedEnd < $leave->lastWorkedOn) {
            $add(SocialAnomalyCode::LeaveEndsBeforeItStarts, 'La fin prévue précède le dernier jour travaillé.');
        } elseif ($leave->expectedEnd < $leave->firstDay) {
            $add(SocialAnomalyCode::LeaveEndsBeforeItStarts, 'La fin prévue précède le premier jour de l’arrêt.');
        }
        if ($leave->lastWorkedOn != ($leave->workedOnFirstDay ? $leave->firstDay : $leave->firstDay->modify('-1 day'))) {
            $add(SocialAnomalyCode::LastWorkedIncoherent, 'Le dernier jour travaillé ne correspond pas au début de l’arrêt.');
        }

        return $found;
    }

    /** @return list<SocialAnomaly> */
    private static function ofEnd(FiledContractEnd $event): array
    {
        $end = $event->end;
        $found = [];
        if ($end->code->needsInterview() && (null === $end->interviewOn || $end->interviewOn > $end->on)) {
            $found[] = SocialAnomaly::of(SocialAnomalyCode::InterviewUndated, 'La date de l’entretien préalable manque, ou suit la fin du contrat.', [$event->person->number]);
        }
        $previous = $event->previousMonth();
        if (null !== $previous && null === $event->previousPay) {
            $found[] = SocialAnomaly::of(SocialAnomalyCode::PreviousPayMissing, \sprintf('Le salaire %s n’est pas déclaré : il n’est pas dans Peyra.', FrenchFormat::ofPeriod($previous)));
        }

        return $found;
    }
}
