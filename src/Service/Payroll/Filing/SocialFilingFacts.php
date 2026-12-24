<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Enum\Payroll\SocialFilingNature;
use App\Repository\Payroll\SocialFilingRepository;
use App\Service\Shared\FrenchFormat;

/**
 * What a dossier filed on the simulated social portal, as a mission's correction reads it (lot 13, § 5.4, step 13.5): a
 * fact per filing in force - the DSN of a month, or an event with the employee and the days typed - and per rejected
 * one. Never an amount: the payroll's entries already say them. Read alike in a mission's answer-key copy - which the
 * answer key records - and in a student's copy - which the correction compares -, inside the dossier's context, in two
 * queries.
 *
 * `replaces`: the filings that one took the place of, each number with the day it was filed, so that a replacement
 * counts once and a report made in time stays in time when it is corrected later. `outside()` is pure: what the copy
 * held when it was made is left out on both sides, and `start` names the filing of that state a later one replaced.
 *
 * @phpstan-type SocialFact array{number: string, nature: string, month: string, employee: ?string, name: ?string, accepted: bool, filedOn: string, dueOn: string, replaces: array<string, string>, start: ?string, dates: array<string, ?string>}
 */
final readonly class SocialFilingFacts
{
    public function __construct(private SocialFilingRepository $filings)
    {
    }

    /** @return list<SocialFact> oldest first */
    public function of(Dossier $dossier): array
    {
        $heads = $this->filings->findHeads([$dossier])[(int) $dossier->getId()] ?? null;
        if (null === $heads) {
            return [];
        }
        $events = [];
        foreach ($this->filings->findEvents($dossier) as $filing) {
            $events[$filing->getNumber()] = $filing->getEvent();
        }
        $inForce = array_column($heads->inForce(), 'number', 'number');
        $facts = [];
        foreach ($heads->filings as $head) {
            if ($head->accepted && !isset($inForce[$head->number])) {
                continue;
            }
            $event = $events[$head->number] ?? null;
            $replaces = [];
            foreach ($head->accepted ? $heads->replacedBy($head) : [] as $replaced) {
                $replaces[$replaced->number] = $replaced->filedOn->format('Y-m-d');
            }
            $facts[] = [
                'number' => $head->number,
                'nature' => $head->nature->value,
                'month' => $head->periodStart->format('Y-m'),
                'employee' => $head->employeeNumber,
                'name' => null === $event ? null : $event->person->firstName.' '.$event->person->lastName,
                'accepted' => $head->accepted,
                'filedOn' => $head->filedOn->format('Y-m-d'),
                'dueOn' => $head->dueOn->format('Y-m-d'),
                'replaces' => $replaces,
                'start' => null,
                'dates' => null === $event ? [] : self::dates($event),
            ];
        }

        return $facts;
    }

    /**
     * The facts the baseline did not hold. A filing that replaced one of the baseline's is work done since: it stays, and
     * names it.
     *
     * @param list<SocialFact> $facts
     * @param list<SocialFact> $baseline
     *
     * @return list<SocialFact>
     */
    public static function outside(array $facts, array $baseline): array
    {
        $held = $numbers = [];
        foreach ($baseline as $fact) {
            $held[self::key($fact)] = true;
            $numbers += [$fact['number'] => true] + array_fill_keys(array_keys($fact['replaces']), true);
        }
        $outside = [];
        foreach ($facts as $fact) {
            if (isset($held[self::key($fact)])) {
                continue;
            }
            foreach (array_keys($fact['replaces']) as $number) {
                if (isset($numbers[$number])) {
                    $fact['start'] = $number;
                    unset($fact['replaces'][$number]);
                }
            }
            $outside[] = $fact;
        }

        return $outside;
    }

    /**
     * What a fact is about, in words: « DSN d’août 2026 », « Signalement d’arrêt de travail · T07 Patrick Desgranges ».
     *
     * @param SocialFact $fact
     */
    public static function subject(array $fact): string
    {
        $nature = SocialFilingNature::from($fact['nature']);
        if (SocialFilingNature::Monthly === $nature) {
            return 'DSN '.FrenchFormat::ofPeriod(new \DateTimeImmutable($fact['month'].'-01'));
        }

        return \sprintf('Signalement %s · %s', FrenchFormat::ofName($nature->inSentence()), trim($fact['employee'].' '.$fact['name']));
    }

    /** @param SocialFact $fact */
    private static function key(array $fact): string
    {
        return implode('|', [$fact['number'], $fact['nature'], $fact['month'], $fact['employee'] ?? '']);
    }

    /** @return array<string, ?string> the days typed on the form, by field, Y-m-d */
    private static function dates(FiledEvent $event): array
    {
        $dates = match (true) {
            $event instanceof FiledSickLeave => ['firstDay' => $event->leave->firstDay, 'lastWorkedOn' => $event->leave->lastWorkedOn, 'expectedEnd' => $event->leave->expectedEnd, 'noticedOn' => $event->leave->noticedOn],
            $event instanceof FiledReturn => ['returnOn' => $event->returnOn],
            $event instanceof FiledContractEnd => ['lastWorkedOn' => $event->end->lastWorkedOn, 'interviewOn' => $event->end->interviewOn],
            default => [],
        };

        return array_map(static fn (?\DateTimeImmutable $day): ?string => $day?->format('Y-m-d'), $dates);
    }
}
