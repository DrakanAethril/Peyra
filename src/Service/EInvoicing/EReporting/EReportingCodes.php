<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Enum\EInvoicing\EReportingStatus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * The e-reporting as data (lot 6, step 6.3h; `config/einvoicing/ereporting.yaml`, with its sources and
 * `verified` marks): the definitions of 300 and 301, the motives of a rejection, the categories of the B2C
 * transactions and of an international invoice. Read once and checked whole - both statuses of
 * EReportingStatus present, every motive and category a code and a label; a fault names its place and nothing
 * is served. Kept for the life of the worker.
 */
final class EReportingCodes
{
    /** @var array{statuses: array<int, array{label: string, definition: string}>, rejection: array<string, string>, b2c: array<string, string>, international: array<string, string>}|null */
    private ?array $data = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%/config/einvoicing/ereporting.yaml')]
        private readonly string $file,
    ) {
    }

    public function definition(EReportingStatus $status): string
    {
        return $this->load()['statuses'][$status->value]['definition'];
    }

    /** @return array<int, array{label: string, definition: string}> */
    public function statuses(): array
    {
        return $this->load()['statuses'];
    }

    /** @return array<string, string> the motives of a rejection (301), code => label */
    public function rejectionReasons(): array
    {
        return $this->load()['rejection'];
    }

    /** @return array<string, string> TLB1, TPS1, TNT1, TMA1 => label */
    public function b2cCategories(): array
    {
        return $this->load()['b2c'];
    }

    /** @return array<string, string> LB, PS, LBPS => label */
    public function internationalCategories(): array
    {
        return $this->load()['international'];
    }

    /** Reads and checks the whole file. */
    public function check(): void
    {
        $this->load();
    }

    /** @return array{statuses: array<int, array{label: string, definition: string}>, rejection: array<string, string>, b2c: array<string, string>, international: array<string, string>} */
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
            if (!\is_array($row) || !\is_int($row['code'] ?? null) || !\is_string($row['label'] ?? null) || !\is_string($row['definition'] ?? null) || '' === trim($row['definition'])) {
                throw new \UnexpectedValueException(\sprintf('%s : statuses.%s porte code, label et definition.', $this->file, $index));
            }
            $statuses[$row['code']] = ['label' => $row['label'], 'definition' => trim($row['definition'])];
        }
        foreach (EReportingStatus::cases() as $status) {
            if (!isset($statuses[$status->value])) {
                throw new \UnexpectedValueException(\sprintf('%s : le statut %d manque.', $this->file, $status->value));
            }
        }
        if (\count($statuses) !== \count(EReportingStatus::cases())) {
            throw new \UnexpectedValueException($this->file.' : un statut inconnu d’EReportingStatus.');
        }

        return $this->data = [
            'statuses' => $statuses,
            'rejection' => $this->codes($data['rejection_reasons'] ?? null, 'rejection_reasons'),
            'b2c' => $this->codes($data['b2c_categories'] ?? null, 'b2c_categories'),
            'international' => $this->codes($data['international_categories'] ?? null, 'international_categories'),
        ];
    }

    /** @return array<string, string> */
    private function codes(mixed $rows, string $where): array
    {
        $codes = [];
        foreach (\is_array($rows) ? $rows : [] as $index => $row) {
            if (!\is_array($row) || !\is_string($row['code'] ?? null) || 1 !== preg_match('/^[A-Z0-9_]+$/', $row['code']) || !\is_string($row['label'] ?? null) || '' === $row['label']) {
                throw new \UnexpectedValueException(\sprintf('%s : %s.%s porte un code et un libellé.', $this->file, $where, $index));
            }
            $codes[$row['code']] = $row['label'];
        }
        if ([] === $codes) {
            throw new \UnexpectedValueException(\sprintf('%s : %s est vide.', $this->file, $where));
        }

        return $codes;
    }
}
