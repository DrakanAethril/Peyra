<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Shared\Money;
use Brick\Math\RoundingMode;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/employees.yaml` read whole (step 4.2a): each employee as the drafts a person would
 * have typed in the fiche - the first at the hire, then one per later terms, from its own day; a terms row may name
 * the level of the dossier's collective agreement (`level`, step 9A.13).
 * DemoInstaller passes each through EmployeeSheet, the form's own door. A fault of shape names its
 * entry and installs nothing.
 */
final readonly class DemoEmployeeFile
{
    private const array TEXTS = [
        'number' => 'registrationNumber', 'last_name' => 'lastName', 'first_name' => 'firstName', 'sex' => 'sex',
        'birth_date' => 'birthDate', 'birth_place' => 'birthPlace', 'nationality' => 'nationality', 'nir' => 'nir',
        'street' => 'street', 'postal_code' => 'postalCode', 'city' => 'city', 'withholding_rate' => 'withholdingRate',
    ];

    private const array CONTRACT = [
        'type' => 'contractType', 'hired_on' => 'hiredOn', 'hire_time' => 'hireTime', 'trial' => 'trialPeriod', 'ends_on' => 'contractEndsOn', 'initial_term' => 'contractInitialTerm', 'reason' => 'fixedTermReason',
        'seasonal' => 'seasonal', 'season_months_before' => 'seasonMonthsBefore', 'diploma' => 'diploma', 'training_centre' => 'trainingCentre',
    ];

    private const array TERMS = [
        'from' => 'termsFrom', 'job' => 'jobTitle', 'classification' => 'classification', 'status' => 'status',
        'time' => 'workingTime', 'hours' => 'monthlyHours', 'level' => 'agreementLevel', 'modality' => 'workingTimeModality', 'forfait_days' => 'forfaitDays',
    ];

    /** @param list<list<EmployeeDraft>> $employees each employee's drafts, the hire first */
    private function __construct(public array $employees)
    {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        $list = \is_array($data) ? ($data['employees'] ?? null) : null;
        if (!\is_array($list) || !array_is_list($list)) {
            throw new \InvalidArgumentException($origin.' : une liste « employees » est attendue.');
        }
        $employees = [];
        foreach ($list as $index => $entry) {
            $employees[] = self::drafts($entry, 'employees['.$index.']');
        }

        return new self($employees);
    }

    /**
     * One employee as employees.yaml writes them (also a payroll mission's `hire`, step 9A.14): the drafts a person
     * would have typed, the hire first, then one per later terms. A fault of shape names `$where`.
     *
     * @return list<EmployeeDraft>
     */
    public static function drafts(mixed $entry, string $where): array
    {
        if (!\is_array($entry) || !\is_array($entry['contract'] ?? null) || !\is_array($entry['terms'] ?? null) || [] === $entry['terms'] || !array_is_list($entry['terms'])) {
            throw new \InvalidArgumentException($where.' : un salarié avec « contract » et une liste « terms » est attendu.');
        }
        $base = new EmployeeDraft();
        foreach ($entry as $key => $value) {
            if ('contract' === $key || 'terms' === $key) {
                continue;
            }
            if (!\is_string($key) || !isset(self::TEXTS[$key]) || !\is_string($value)) {
                throw new \InvalidArgumentException(\sprintf('%s.%s : clé inconnue ou valeur qui n’est pas un texte.', $where, \is_string($key) ? $key : (string) json_encode($key)));
            }
            $base->{self::TEXTS[$key]} = $value;
        }
        self::fill($base, $entry['contract'], self::CONTRACT, $where.'.contract');
        $drafts = [];
        foreach ($entry['terms'] as $rank => $terms) {
            if (!\is_array($terms)) {
                throw new \InvalidArgumentException(\sprintf('%s.terms[%d] : un dictionnaire est attendu.', $where, $rank));
            }
            $draft = clone $base;
            $salary = $terms['salary'] ?? null;
            unset($terms['salary']);
            self::fill($draft, $terms, self::TERMS, \sprintf('%s.terms[%d]', $where, $rank));
            if (!\is_string($salary) || 1 !== preg_match('/^\d+\.\d{2}$/', $salary)) {
                throw new \InvalidArgumentException(\sprintf('%s.terms[%d].salary : un montant entre guillemets est attendu (« 2400.00 »).', $where, $rank));
            }
            $draft->baseSalary = Money::euros($salary, RoundingMode::Unnecessary)->cents;
            $drafts[] = $draft;
        }

        return $drafts;
    }

    /**
     * @param array<mixed>          $values
     * @param array<string, string> $map    YAML key → draft property
     */
    private static function fill(EmployeeDraft $draft, array $values, array $map, string $where): void
    {
        foreach ($values as $key => $value) {
            // A seasonal contract is said true or false, the one fact of a fiche that is neither a text nor a figure (step 9D.4).
            if ('seasonal' === $key && \is_bool($value)) {
                $value = $value ? 'yes' : '';
            }
            if (!\is_string($key) || !isset($map[$key]) || !\is_string($value)) {
                throw new \InvalidArgumentException(\sprintf('%s.%s : clé inconnue ou valeur qui n’est pas un texte.', $where, \is_string($key) ? $key : (string) json_encode($key)));
            }
            $draft->{$map[$key]} = $value;
        }
    }
}
