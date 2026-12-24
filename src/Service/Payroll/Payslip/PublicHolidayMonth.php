<?php

declare(strict_types=1);

namespace App\Service\Payroll\Payslip;

use App\Enum\Payroll\PublicHolidayEntry;
use App\Service\Payroll\Agreement\PublicHolidayRights;
use App\Service\Payroll\Engine\PayslipMonth;
use App\Service\Shared\Portal\WorkingDays;

/**
 * The public holidays of one payslip under an agreement that guarantees some (1979, step 9D.4), pure: those the contract covers in the
 * month, what each may have been for this employee (PublicHolidayRights), and the reading of what was chosen. Only what differs from the
 * usual - off with pay on a weekday, rest at the weekend - is kept.
 */
final readonly class PublicHolidayMonth
{
    /** The key of a day among what the card typed: « publicHolidays.2026-07-14 ». */
    public const string KEY = 'publicHolidays.';

    /** @param array<string, array{day: \DateTimeImmutable, name: string, choices: list<PublicHolidayEntry>, default: PublicHolidayEntry}> $days by « Y-m-d » */
    private function __construct(public PublicHolidayRights $rights, public array $days)
    {
    }

    /** Null without a guarantee of the agreement, or without a holiday in the month. */
    public static function of(?PublicHolidayRights $rights, PayslipMonth $month): ?self
    {
        if (null === $rights) {
            return null;
        }
        $names = WorkingDays::holidayNames((int) $month->first->format('Y'));
        $days = [];
        for ($day = $month->from; $day <= $month->to; $day = $day->modify('+1 day')) {
            if (isset($names[$day->format('m-d')])) {
                $days[$day->format('Y-m-d')] = ['day' => $day, 'name' => $names[$day->format('m-d')], 'choices' => $rights->choices($day), 'default' => PublicHolidayRights::defaultOf($day)];
            }
        }

        return [] === $days ? null : new self($rights, $days);
    }

    /**
     * @param array<string, string> $typed  by key; an empty value is the usual
     * @param array<string, string> $errors
     *
     * @return array<string, PublicHolidayEntry> what differs from the usual, by day
     */
    public function read(array $typed, array &$errors): array
    {
        $entries = [];
        foreach ($this->days as $date => $day) {
            $text = trim($typed[self::KEY.$date] ?? '');
            $entry = '' === $text ? $day['default'] : PublicHolidayEntry::tryFrom($text);
            if (null === $entry || !\in_array($entry, $day['choices'], true)) {
                $errors[self::KEY.$date] = null !== $entry && ($entry->paysDay() || $entry->givesRest()) && !$this->rights->isOpen($day['day'])
                    ? 'Aucune compensation n’est due ce jour-là : l’ancienneté que demande la convention n’est pas atteinte.'
                    : 'Un choix de la liste.';
                continue;
            }
            if ($entry !== $day['default']) {
                $entries[$date] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param array<string, PublicHolidayEntry> $entries
     *
     * @return array<string, string> what each day shows, by key
     */
    public function typed(array $entries): array
    {
        $typed = [];
        foreach ($this->days as $date => $day) {
            $entry = $entries[$date] ?? $day['default'];
            $typed[self::KEY.$date] = (\in_array($entry, $day['choices'], true) ? $entry : $day['default'])->value;
        }

        return $typed;
    }

    /** @return list<array{value: string, label: string}> the list of a day, for its select */
    public function options(string $date): array
    {
        return array_map(static fn (PublicHolidayEntry $entry): array => ['value' => $entry->value, 'label' => $entry->label()], $this->days[$date]['choices']);
    }
}
