<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\Employee;
use App\Enum\Payroll\ContractBreaker;
use App\Enum\Payroll\ContractEndCode;
use App\Enum\Payroll\SocialFilingNature;

/**
 * What makes the form of an event (lot 13, § 6.6), pure and the same at every assistance level: the dates it needs, dates
 * that exist, nothing reported before it happened (cahier technique, 4.4.13), the last day worked within the contract. What
 * the portal finds in it afterwards is EventFilingControls'. No sentence gives the date expected.
 */
final class EventDraftRules
{
    /** Fills the draft's errors, by field. */
    public static function check(EventDraft $draft, Employee $employee, \DateTimeImmutable $today): void
    {
        match ($draft->nature) {
            SocialFilingNature::SickLeave => self::sickLeave($draft, $employee, $today),
            SocialFilingNature::EarlyReturn => self::earlyReturn($draft, $today),
            SocialFilingNature::ContractEnd => self::contractEnd($draft, $employee),
            SocialFilingNature::Monthly => throw new \LogicException('The DSN of a month is not an event.'),
        };
    }

    private static function sickLeave(EventDraft $draft, Employee $employee, \DateTimeImmutable $today): void
    {
        $firstDay = self::date($draft, 'firstDay', 'Indiquez le premier jour de l’arrêt.');
        self::date($draft, 'lastWorkedOn', 'Indiquez le dernier jour travaillé.');
        self::date($draft, 'expectedEnd', 'Indiquez la fin prévue de l’arrêt.');
        $noticedOn = self::date($draft, 'noticedOn', 'Indiquez le jour où l’avis d’arrêt est arrivé.');
        if (null !== $firstDay && null !== $employee->getExitOn() && $firstDay > $employee->getExitOn()) {
            $draft->errors['firstDay'] = 'Le contrat du salarié a pris fin avant ce jour.';
        }
        if (null !== $noticedOn && $noticedOn > $today) {
            $draft->errors['noticedOn'] = 'L’avis n’est pas encore arrivé à la date du dossier.';
        }
    }

    private static function earlyReturn(EventDraft $draft, \DateTimeImmutable $today): void
    {
        $returnOn = self::date($draft, 'returnOn', 'Indiquez le jour de la reprise.');
        if (null !== $returnOn && $returnOn > $today) {
            $draft->errors['returnOn'] = 'La reprise n’a pas encore eu lieu à la date du dossier.';
        }
    }

    private static function contractEnd(EventDraft $draft, Employee $employee): void
    {
        $lastWorkedOn = self::date($draft, 'lastWorkedOn', 'Indiquez le dernier jour travaillé et payé.');
        if (null !== $lastWorkedOn) {
            $draft->errors += array_filter(['lastWorkedOn' => match (true) {
                $lastWorkedOn < $employee->getHiredOn() => 'Ce jour précède le début du contrat.',
                $lastWorkedOn > $employee->getExitOn() => 'Ce jour suit la fin du contrat.',
                null !== $employee->getExitNoticeWaivedFrom() && $lastWorkedOn >= $employee->getExitNoticeWaivedFrom() => 'Ce jour tombe dans le préavis non effectué.',
                default => null,
            }]);
        }
        if ('' !== $draft->value('interviewOn')) {
            self::date($draft, 'interviewOn', '');
        }
        $reason = $employee->getExitReason();
        $breakers = null === $reason ? [] : ContractEndCode::breakersToAsk($reason, $employee->getExitGround());
        if ([] !== $breakers && !\in_array(ContractBreaker::tryFrom($draft->value('endedBy')), $breakers, true)) {
            $draft->errors['endedBy'] = 'Indiquez qui rompt le contrat.';
        }
    }

    private static function date(EventDraft $draft, string $field, string $missing): ?\DateTimeImmutable
    {
        $date = $draft->date($field);
        if (null === $date) {
            $draft->errors[$field] = '' === $draft->value($field) ? $missing : 'Cette date n’existe pas.';
        }

        return $date;
    }
}
