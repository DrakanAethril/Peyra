<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Service\Shared\Money;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/investments.yaml` (step 5.5): the demonstration's investment studies, amounts in euros
 * with two decimals turned into the cents the forms post; InvestmentStudies checks them again.
 */
final readonly class DemoInvestmentFile
{
    /** @param list<array{label: string, project: array{amount: string, years: string, residual: string, workingCapital: string, discountRate: string, taxRate: string}, revenues: list<string>, charges: list<string>, financing: array{loanCapital: string, loanRate: string, loanYears: string, loanMode: string, rent: string, leaseYears: string, option: string, contribution: string, openingCash: string}}> $studies */
    private function __construct(public array $studies)
    {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        $rows = \is_array($data) && \is_array($data['studies'] ?? null) ? $data['studies'] : throw new \InvalidArgumentException($origin.' : « studies » est attendu.');
        $studies = [];
        foreach ($rows as $index => $row) {
            $at = $origin.' : studies['.$index.']';
            if (!\is_array($row) || !\is_string($row['label'] ?? null) || !\is_array($row['project'] ?? null) || !\is_array($row['financing'] ?? null)) {
                throw new \InvalidArgumentException($at.' : label, project et financing sont attendus.');
            }
            $project = $row['project'];
            $financing = $row['financing'];
            $studies[] = [
                'label' => $row['label'],
                'project' => [
                    'amount' => self::cents($project['amount'] ?? null, $at),
                    'years' => self::text($project['years'] ?? null, $at),
                    'residual' => self::cents($project['residual'] ?? null, $at),
                    'workingCapital' => self::cents($project['working_capital'] ?? null, $at),
                    'discountRate' => self::text($project['discount_rate'] ?? null, $at),
                    'taxRate' => self::text($project['tax_rate'] ?? null, $at),
                ],
                'revenues' => self::amounts($project['revenues'] ?? null, $at),
                'charges' => self::amounts($project['charges'] ?? null, $at),
                'financing' => [
                    'loanCapital' => self::cents($financing['loan_capital'] ?? null, $at),
                    'loanRate' => self::text($financing['loan_rate'] ?? null, $at),
                    'loanYears' => self::text($financing['loan_years'] ?? null, $at),
                    'loanMode' => self::text($financing['loan_mode'] ?? null, $at),
                    'rent' => self::cents($financing['rent'] ?? null, $at),
                    'leaseYears' => self::text($financing['lease_years'] ?? null, $at),
                    'option' => self::cents($financing['option'] ?? null, $at),
                    'contribution' => self::cents($financing['contribution'] ?? null, $at),
                    'openingCash' => self::cents($financing['opening_cash'] ?? null, $at),
                ],
            ];
        }

        return new self($studies);
    }

    private static function text(mixed $value, string $at): string
    {
        return \is_string($value) ? $value : throw new \InvalidArgumentException($at.' : un texte est attendu.');
    }

    private static function cents(mixed $euros, string $at): string
    {
        if (!\is_string($euros) || 1 !== preg_match('/^\d{1,13}\.\d{2}$/', $euros)) {
            throw new \InvalidArgumentException($at.' : un montant en euros, « 875.00 », est attendu.');
        }

        return (string) Money::euros($euros)->cents;
    }

    /** @return list<string> */
    private static function amounts(mixed $values, string $at): array
    {
        if (!\is_array($values)) {
            throw new \InvalidArgumentException($at.' : une liste de montants est attendue.');
        }

        return array_values(array_map(static fn (mixed $euros): string => self::cents($euros, $at), $values));
    }
}
