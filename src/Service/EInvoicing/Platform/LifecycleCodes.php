<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Enum\EInvoicing\LifecycleStatus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * The life cycle of an electronic invoice as data (lot 6, step 6.3d; `config/einvoicing/lifecycle.yaml`,
 * with its sources and `verified` marks): each status's definition, the transitions the simulated
 * platform admits, the motives of a rejection by the platform (213), of a refusal by the buyer (210)
 * and of a status refused.
 *
 * Read once and checked whole - every status of LifecycleStatus present, every transition naming known
 * statuses, every motive a code and a label; a fault names its place and nothing is served. The file
 * never changes while the application runs, so it is kept for the life of the worker.
 *
 * @phpstan-type StatusRow array{code: int, label: string, mandatory: bool, emitted_by: string, definition: string}
 */
final class LifecycleCodes
{
    /** @var array{statuses: array<int, StatusRow>, table: LifecycleTable, rejection: array<string, string>, refusal: array<string, string>, status_rejection: array<string, string>}|null */
    private ?array $data = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%/config/einvoicing/lifecycle.yaml')]
        private readonly string $file,
    ) {
    }

    public function definition(LifecycleStatus $status): string
    {
        return $this->load()['statuses'][$status->value]['definition'];
    }

    /** @return array<int, StatusRow> the statuses as the file writes them, by code */
    public function statuses(): array
    {
        return $this->load()['statuses'];
    }

    public function table(): LifecycleTable
    {
        return $this->load()['table'];
    }

    /** @return array<string, string> the motives of a rejection by the platform (213), code => label */
    public function rejectionReasons(): array
    {
        return $this->load()['rejection'];
    }

    /** @return array<string, string> the motives a buyer chooses to refuse (210), code => label */
    public function refusalReasons(): array
    {
        return $this->load()['refusal'];
    }

    /** @return array<string, string> the motives of a status the platform refuses, code => label */
    public function statusRejectionReasons(): array
    {
        return $this->load()['status_rejection'];
    }

    /** Reads and checks the whole file. */
    public function check(): void
    {
        $this->load();
    }

    /** @return array{statuses: array<int, StatusRow>, table: LifecycleTable, rejection: array<string, string>, refusal: array<string, string>, status_rejection: array<string, string>} */
    private function load(): array
    {
        if (null !== $this->data) {
            return $this->data;
        }
        $data = Yaml::parseFile($this->file);
        if (!\is_array($data)) {
            throw new \UnexpectedValueException($this->file.' : un dictionnaire est attendu.');
        }
        $statuses = [];
        foreach (\is_array($data['statuses'] ?? null) ? $data['statuses'] : [] as $index => $row) {
            if (!\is_array($row) || !\is_int($row['code'] ?? null) || !\is_string($row['label'] ?? null) || !\is_bool($row['mandatory'] ?? null) || !\is_string($row['emitted_by'] ?? null) || !\is_string($row['definition'] ?? null) || '' === trim($row['definition'])) {
                throw new \UnexpectedValueException(\sprintf('%s : statuses.%s porte code, label, mandatory, emitted_by et definition.', $this->file, $index));
            }
            $statuses[$row['code']] = ['code' => $row['code'], 'label' => $row['label'], 'mandatory' => $row['mandatory'], 'emitted_by' => $row['emitted_by'], 'definition' => trim($row['definition'])];
        }
        foreach (LifecycleStatus::cases() as $status) {
            if (!isset($statuses[$status->value])) {
                throw new \UnexpectedValueException(\sprintf('%s : le statut %d manque.', $this->file, $status->value));
            }
        }
        if (\count($statuses) !== \count(LifecycleStatus::cases())) {
            throw new \UnexpectedValueException($this->file.' : un statut inconnu de LifecycleStatus.');
        }
        $transitions = $data['transitions'] ?? null;
        if (!\is_array($transitions)) {
            throw new \UnexpectedValueException($this->file.' : transitions est un dictionnaire.');
        }
        $allowed = [];
        foreach (\is_array($transitions['allowed'] ?? null) ? $transitions['allowed'] : [] as $code => $rule) {
            $allowed[self::status($code, $this->file.' : transitions.allowed')->value] = $this->list(\is_array($rule) ? ($rule['from'] ?? null) : null, 'transitions.allowed.'.$code.'.from');
        }
        if ([] === $allowed) {
            throw new \UnexpectedValueException($this->file.' : transitions.allowed est vide.');
        }

        return $this->data = [
            'statuses' => $statuses,
            'table' => new LifecycleTable(
                $this->list($transitions['initial'] ?? null, 'transitions.initial'),
                $this->list($transitions['automatic_after_200'] ?? null, 'transitions.automatic_after_200'),
                $allowed,
                $this->list($transitions['terminal'] ?? null, 'transitions.terminal'),
            ),
            'rejection' => $this->reasons($data['rejection_reasons'] ?? null, 'rejection_reasons'),
            'refusal' => $this->reasons($data['refusal_reasons'] ?? null, 'refusal_reasons'),
            'status_rejection' => $this->reasons($data['status_rejection_reasons'] ?? null, 'status_rejection_reasons'),
        ];
    }

    /** @return list<LifecycleStatus> */
    private function list(mixed $codes, string $where): array
    {
        if (!\is_array($codes) || [] === $codes) {
            throw new \UnexpectedValueException(\sprintf('%s : %s est une liste de statuts.', $this->file, $where));
        }

        return array_values(array_map(fn (mixed $code): LifecycleStatus => self::status($code, $this->file.' : '.$where), $codes));
    }

    private static function status(mixed $code, string $where): LifecycleStatus
    {
        return (\is_int($code) ? LifecycleStatus::tryFrom($code) : null) ?? throw new \UnexpectedValueException(\sprintf('%s : « %s » n’est pas un statut.', $where, \is_scalar($code) ? (string) $code : get_debug_type($code)));
    }

    /** @return array<string, string> */
    private function reasons(mixed $rows, string $where): array
    {
        $reasons = [];
        foreach (\is_array($rows) ? $rows : [] as $index => $row) {
            if (!\is_array($row) || !\is_string($row['code'] ?? null) || 1 !== preg_match('/^[A-Z_]+$/', $row['code']) || !\is_string($row['label'] ?? null) || '' === $row['label']) {
                throw new \UnexpectedValueException(\sprintf('%s : %s.%s porte un code et un libellé.', $this->file, $where, $index));
            }
            $reasons[$row['code']] = $row['label'];
        }
        if ([] === $reasons) {
            throw new \UnexpectedValueException(\sprintf('%s : %s est vide.', $this->file, $where));
        }

        return $reasons;
    }
}
