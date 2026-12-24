<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Enum\Payroll\SickLeaveNature;
use App\Service\Payroll\Engine\Severance;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\SickLeave;
use App\Service\Shared\DateValue;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/payslips.yaml` read whole (review 4.7a of lot 4): the months of pay the demonstration
 * validates and closes, in order, each with the elements entered on its payslips by registration number
 * and the rubriques removed from them by hand, whether its entry is posted, and the days its salaries and its contributions are paid. DemoPayroll
 * writes them through the payroll's own doors. A fault of shape names its month.
 *
 * The paid leave taken (`paid_leave`, step 9A.13) gives its hours, the days taken and acquired, and the gross pay of the
 * reference period's months the dossier holds no payslip of (`gross_before`): DemoPayroll adds the validated payslips'.
 * `since`, optional (step 9C.6), says the days are those of the period still running (acquired already, taken before the
 * 1st of June: art. L. 3141-12): the validated payslips counted are then those from that day to the month before.
 *
 * Step 9B.6 adds what a year with departures and an illness needs: `sick_leave` {from, to}, `compensatory_leave` (the
 * leave acquired and not taken, in the shape of `paid_leave`, `days_taken` being the days left and `since` the first day
 * of the payslips its gross pay counts) and `severance`
 * {reference_salary} by registration number; `propose` (the employees whose sick pay hours « Proposer le maintien » fills)
 * and `withholding` (the rates of withholding tax the fiche receives before the month is calculated) by month.
 *
 * `unpaid_days`, by registration number (step 9E.R1a), is the card's « Jours entiers d’absence sans aucun versement »: the ceiling leaves them out.
 *
 * `absence_method`, beside `months`, names the hourly rate every payslip of the file values an absence at (step 9B.6b,
 * AbsenceMethod); left out, the one every payslip used before the choice existed.
 *
 * @phpstan-type LeaveSpec array{hours: string, daysTaken: string, daysAcquired: string, grossBefore: Money, since: ?\DateTimeImmutable}
 * @phpstan-type LeftLeaveSpec array{hours: string, daysTaken: string, daysAcquired: string, grossBefore: Money, since: \DateTimeImmutable}
 */
final readonly class DemoPayslipFile
{
    /**
     * @param list<array{month: \DateTimeImmutable, elements: array<string, PayslipElements>, removed: array<string, list<string>>, leave: array<string, LeaveSpec>, sickLeaves: array<string, SickLeave>, leftLeaves: array<string, LeftLeaveSpec>, severances: array<string, Severance>, propose: list<string>, withholding: array<string, string>, post: bool, salariesPaidOn: ?\DateTimeImmutable, contributionsPaidOn: ?\DateTimeImmutable, contributionsOnly: bool}> $months
     */
    private function __construct(public array $months, public AbsenceMethod $absenceMethod)
    {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        $list = \is_array($data) ? ($data['months'] ?? null) : null;
        if (!\is_array($list) || !array_is_list($list)) {
            throw new \InvalidArgumentException($origin.' : une liste « months » est attendue.');
        }
        $method = $data['absence_method'] ?? AbsenceMethod::BEFORE_THE_CHOICE->value;
        $method = (\is_string($method) ? AbsenceMethod::tryFrom($method) : null) ?? throw new \InvalidArgumentException($origin.' : absence_method : « real_hours » ou « average_hours » est attendu.');
        $months = [];
        foreach ($list as $index => $entry) {
            $where = \sprintf('%s : months[%d]', $origin, $index);
            $month = \is_array($entry) && \is_string($entry['month'] ?? null) ? DateValue::parse($entry['month'].'-01') : null;
            if (!\is_array($entry) || null === $month) {
                throw new \InvalidArgumentException($where.' : un mois « month » (« 2026-01 ») est attendu.');
            }
            $elements = [];
            $removed = [];
            $leave = [];
            $sickLeaves = [];
            $leftLeaves = [];
            $severances = [];
            $byEmployee = $entry['elements'] ?? [];
            if (!\is_array($byEmployee)) {
                throw new \InvalidArgumentException($where.' : « elements » est une table par matricule.');
            }
            foreach ($byEmployee as $number => $fields) {
                $elements[(string) $number] = self::elements(\is_array($fields) ? $fields : [], $where.' : '.$number);
                $codes = \is_array($fields) ? ($fields['removed'] ?? []) : [];
                if (!\is_array($codes) || !array_is_list($codes) || [] !== array_filter($codes, static fn (mixed $code): bool => !\is_string($code))) {
                    throw new \InvalidArgumentException($where.' : '.$number.' : « removed » est une liste de codes de rubrique.');
                }
                if ([] !== $codes) {
                    $removed[(string) $number] = array_values(array_filter($codes, 'is_string'));
                }
                $taken = \is_array($fields) ? ($fields['paid_leave'] ?? null) : null;
                if (null !== $taken) {
                    $leave[(string) $number] = self::leave($taken, $where.' : '.$number.' : paid_leave');
                }
                // The end of a contract and a sick leave (step 9B.6), as the card takes them.
                $left = \is_array($fields) ? ($fields['compensatory_leave'] ?? null) : null;
                if (null !== $left) {
                    $since = \is_array($left) ? self::day($left['since'] ?? null, $where) : null;
                    $leftLeaves[(string) $number] = ['since' => $since ?? throw new \InvalidArgumentException($where.' : '.$number.' : compensatory_leave : since est attendu.')] + self::leave($left, $where.' : '.$number.' : compensatory_leave');
                }
                $sick = \is_array($fields) ? ($fields['sick_leave'] ?? null) : null;
                if (null !== $sick) {
                    $from = \is_array($sick) ? self::day($sick['from'] ?? null, $where) : null;
                    $to = \is_array($sick) ? self::day($sick['to'] ?? null, $where) : null;
                    $nature = \is_array($sick) ? $sick['nature'] ?? SickLeaveNature::Illness->value : null;
                    $nature = \is_string($nature) ? SickLeaveNature::tryFrom($nature) : null;
                    if (null === $from || null === $to || $to < $from || null === $nature) {
                        throw new \InvalidArgumentException($where.' : '.$number.' : sick_leave : {from, to} est attendu, et sa nature (illness, hospitalisation ou work_accident) si ce n’est pas une maladie.');
                    }
                    $sickLeaves[(string) $number] = new SickLeave($from, $to, $nature);
                }
                $severance = \is_array($fields) ? ($fields['severance'] ?? null) : null;
                if (null !== $severance) {
                    $reference = \is_array($severance) ? ($severance['reference_salary'] ?? null) : null;
                    if (!\is_string($reference) || 1 !== preg_match('/^\d+\.\d{2}$/', $reference)) {
                        throw new \InvalidArgumentException($where.' : '.$number.' : severance : {reference_salary} est attendu.');
                    }
                    $severances[(string) $number] = new Severance(Money::euros($reference), null, null);
                }
            }
            $propose = $entry['propose'] ?? [];
            if (!\is_array($propose) || !array_is_list($propose) || [] !== array_filter($propose, static fn (mixed $number): bool => !\is_string($number))) {
                throw new \InvalidArgumentException($where.' : « propose » est une liste de matricules.');
            }
            $withholding = [];
            foreach (\is_array($entry['withholding'] ?? null) ? $entry['withholding'] : [] as $number => $rate) {
                if (!\is_string($rate) || !is_numeric($rate)) {
                    throw new \InvalidArgumentException($where.' : withholding : un taux écrit en texte est attendu.');
                }
                $withholding[(string) $number] = $rate;
            }
            $months[] = [
                'month' => $month,
                'elements' => $elements,
                'removed' => $removed,
                'leave' => $leave,
                'sickLeaves' => $sickLeaves,
                'leftLeaves' => $leftLeaves,
                'severances' => $severances,
                'propose' => array_values(array_filter($propose, 'is_string')),
                // Rates of withholding tax the fiche receives before the month is calculated.
                'withholding' => $withholding,
                'post' => true === ($entry['post'] ?? false),
                'salariesPaidOn' => self::day($entry['salaries_paid_on'] ?? null, $where),
                'contributionsPaidOn' => self::day($entry['contributions_paid_on'] ?? null, $where),
                // A month another file installed, whose contributions only are paid here (review 3.9).
                'contributionsOnly' => true === ($entry['contributions_only'] ?? false),
            ];
        }

        return new self($months, $method);
    }

    /** @param array<array-key, mixed> $fields */
    private static function elements(array $fields, string $where): PayslipElements
    {
        $read = static function (string $kind) use ($fields, $where): array {
            $values = $fields[$kind] ?? [];
            if (!\is_array($values)) {
                throw new \InvalidArgumentException($where.' : « '.$kind.' » est une table par rubrique.');
            }
            $out = [];
            foreach ($values as $code => $value) {
                try {
                    $out[(string) $code] = BigDecimal::of(\is_string($value) ? $value : '');
                } catch (MathException) {
                    throw new \InvalidArgumentException(\sprintf('%s : %s %s : un nombre écrit en texte est attendu.', $where, $kind, $code));
                }
            }

            return $out;
        };

        $holidays = [];
        foreach (\is_array($fields['public_holidays'] ?? null) ? $fields['public_holidays'] : [] as $day => $choice) {
            $entry = \is_string($choice) ? PublicHolidayEntry::tryFrom($choice) : null;
            if (null === $entry || null === DateValue::parse((string) $day)) {
                throw new \InvalidArgumentException(\sprintf('%s : public_holidays %s : un jour et un choix de la carte sont attendus.', $where, $day));
            }
            $holidays[(string) $day] = $entry;
        }

        $unpaid = $fields['unpaid_days'] ?? '0';
        if (!\is_string($unpaid) || 1 !== preg_match('/^\d{1,2}$/', $unpaid)) {
            throw new \InvalidArgumentException($where.' : unpaid_days : un nombre de jours écrit en texte est attendu.');
        }

        return new PayslipElements($read('quantities'), array_map(static fn (BigDecimal $amount): Money => Money::euros($amount), $read('amounts')), $read('rates'), unpaidDays: (int) $unpaid, publicHolidays: $holidays);
    }

    /** @return LeaveSpec */
    private static function leave(mixed $fields, string $where): array
    {
        $spec = [];
        foreach (['hours' => 'hours', 'days_taken' => 'daysTaken', 'days_acquired' => 'daysAcquired', 'gross_before' => 'grossBefore'] as $key => $name) {
            $value = \is_array($fields) ? ($fields[$key] ?? null) : null;
            if (!\is_string($value) || !is_numeric($value)) {
                throw new \InvalidArgumentException(\sprintf('%s : %s : un nombre écrit en texte est attendu.', $where, $key));
            }
            $spec[$name] = $value;
        }

        return ['hours' => $spec['hours'], 'daysTaken' => $spec['daysTaken'], 'daysAcquired' => $spec['daysAcquired'], 'grossBefore' => Money::euros($spec['grossBefore']), 'since' => self::day($fields['since'] ?? null, $where)];
    }

    private static function day(mixed $value, string $where): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }

        return (\is_string($value) ? DateValue::parse($value) : null) ?? throw new \InvalidArgumentException($where.' : une date « 2026-01-30 » est attendue.');
    }
}
