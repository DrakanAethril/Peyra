<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Service\Payroll\Payslip\PayslipElements;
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
 *
 * @phpstan-type LeaveSpec array{hours: string, daysTaken: string, daysAcquired: string, grossBefore: Money}
 */
final readonly class DemoPayslipFile
{
    /**
     * @param list<array{month: \DateTimeImmutable, elements: array<string, PayslipElements>, removed: array<string, list<string>>, leave: array<string, LeaveSpec>, post: bool, salariesPaidOn: ?\DateTimeImmutable, contributionsPaidOn: ?\DateTimeImmutable, contributionsOnly: bool}> $months
     */
    private function __construct(public array $months)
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
            }
            $months[] = [
                'month' => $month,
                'elements' => $elements,
                'removed' => $removed,
                'leave' => $leave,
                'post' => true === ($entry['post'] ?? false),
                'salariesPaidOn' => self::day($entry['salaries_paid_on'] ?? null, $where),
                'contributionsPaidOn' => self::day($entry['contributions_paid_on'] ?? null, $where),
                // A month another file installed, whose contributions only are paid here (review 3.9).
                'contributionsOnly' => true === ($entry['contributions_only'] ?? false),
            ];
        }

        return new self($months);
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

        return new PayslipElements($read('quantities'), array_map(static fn (BigDecimal $amount): Money => Money::euros($amount), $read('amounts')), $read('rates'));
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

        return ['hours' => $spec['hours'], 'daysTaken' => $spec['daysTaken'], 'daysAcquired' => $spec['daysAcquired'], 'grossBefore' => Money::euros($spec['grossBefore'])];
    }

    private static function day(mixed $value, string $where): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }

        return (\is_string($value) ? DateValue::parse($value) : null) ?? throw new \InvalidArgumentException($where.' : une date « 2026-01-30 » est attendue.');
    }
}
