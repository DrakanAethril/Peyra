<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Entity\Finance\FinancialAnalysis;
use App\Service\Shared\Money;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/financial_analysis.yaml` (step 5.4a): the retreatments of the demonstration's financial
 * analysis, amounts in euros with two decimals, read whole; FinancialAnalyses checks them again.
 */
final readonly class DemoFinancialAnalysisFile
{
    /** @param array<string, string> $retreatments in cents, by FinancialAnalysis::FIELDS */
    private function __construct(public array $retreatments)
    {
    }

    public static function read(string $path): self
    {
        $data = Yaml::parseFile($path);
        $typed = \is_array($data) && \is_array($data['retreatments'] ?? null) ? $data['retreatments'] : throw new \InvalidArgumentException($path.' : « retreatments » est attendu.');
        $retreatments = [];
        foreach ($typed as $field => $euros) {
            if (!\in_array($field, FinancialAnalysis::FIELDS, true) || !\is_string($euros) || 1 !== preg_match('/^\d{1,13}\.\d{2}$/', $euros)) {
                throw new \InvalidArgumentException(\sprintf('%s : retreatments.%s : un montant en euros, « 875.00 », est attendu.', $path, \is_string($field) ? $field : '?'));
            }
            $retreatments[$field] = (string) Money::euros($euros)->jsonSerialize();
        }

        return new self($retreatments);
    }
}
