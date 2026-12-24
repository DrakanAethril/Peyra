<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Dossier\TemplateLevel;
use App\Enum\Shared\BtsProcess;
use App\Service\Assets\Disposal\DisposalDraft;
use App\Service\Payroll\Exit\ExitDraft;
use App\Service\Shared\Money;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/year.yaml` read whole (review 3.9 of lot 3): what makes the second template of the
 * demonstration, « Vasseur, exercice 2026 », out of the first quarter's - its date and its card in the
 * library, and the allocation of the result of 2025 the general meeting voted, written through the entry
 * template the file names (its typed lines by account, the third party of the dividends) - and the later terms of
 * employees this template alone carries (`terms`, step 9A.13: the minima of the collective agreement from 01/09/2026):
 * each row a registration number, a day, a base salary and, if they change, the level and the classification.
 *
 * Step 9B.6 adds what a year with arrivals, departures and investments needs, each optional and in the shapes of the
 * first quarter's files and the payroll missions': `hires` (employees.yaml's rows) with their DPAE `hiring`
 * (hiring.yaml's), `exits` (« Fin de contrat », the mission's `exit`), `fixed_assets` (fixed_assets.yaml's rows bought
 * in the year) and `disposals` (`{code, kind, on, price, vat, buyer}`: the way out of an asset already on the register).
 *
 * Step 9B.7: `inventory`, optional, is the cycles of inventory.yaml this template states otherwise, the year having
 * settled what the first quarter still estimated (an empty list: nothing left to inventory in that cycle).
 *
 * Step 9C.7: `financial_analysis`, optional, is financial_analysis.yaml's `retreatments` over the whole year, the first
 * file's being the quarter's.
 *
 * Step 9D.7: `stock`, optional, is stock.yaml's movements after the first quarter, for a company that counts its stock
 * each month: without them the stock screen would still show the end of March.
 */
final readonly class DemoYearFile
{
    /**
     * @param array{title: string, description: string, level: TemplateLevel, processes: list<BtsProcess>}                              $library
     * @param array{date: \DateTimeImmutable, template: string, document: string, result: Money, lines: array<string, Money>, thirdParty: string} $allocation
     * @param list<array{number: string, from: \DateTimeImmutable, salary: Money, level: ?string, classification: ?string}>                           $terms
     * @param list<array{number: string, draft: ExitDraft}>                                                                                          $exits
     * @param array<string, DisposalDraft>                                                                                                           $disposals by asset code
     * @param array<string, list<array<string, string>>>                                                                                             $inventory by cycle
     */
    private function __construct(
        public \DateTimeImmutable $dossierDate,
        public array $library,
        public array $allocation,
        public array $terms = [],
        public ?DemoEmployeeFile $hires = null,
        public ?DemoHiringFile $hiring = null,
        public array $exits = [],
        public ?DemoFixedAssetFile $fixedAssets = null,
        public array $disposals = [],
        public array $inventory = [],
        public ?DemoFinancialAnalysisFile $financialAnalysis = null,
        public ?DemoStockFile $stock = null,
    ) {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        if (!\is_array($data) || !\is_array($data['library'] ?? null) || !\is_array($data['allocation'] ?? null)) {
            throw new \InvalidArgumentException($origin.' : « dossier_date », « library » et « allocation » sont attendus.');
        }
        $day = static function (mixed $text, string $where) use ($origin): \DateTimeImmutable {
            $date = \is_string($text) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $text) : false;

            return false !== $date && $date->format('Y-m-d') === $text ? $date : throw new \InvalidArgumentException($origin.' : '.$where.' : une date AAAA-MM-JJ est attendue.');
        };
        $text = static fn (mixed $value, string $where): string => \is_string($value) && '' !== trim($value) ? trim($value) : throw new \InvalidArgumentException($origin.' : '.$where.' : un texte est attendu.');
        $allocation = $data['allocation'];
        $lines = [];
        foreach (\is_array($allocation['lines'] ?? null) ? $allocation['lines'] : [] as $account => $amount) {
            $lines[(string) $account] = Money::euros($text($amount, 'allocation.lines.'.$account));
        }
        $terms = [];
        foreach (\is_array($data['terms'] ?? null) ? $data['terms'] : [] as $index => $row) {
            $where = 'terms['.$index.']';
            if (!\is_array($row)) {
                throw new \InvalidArgumentException($origin.' : '.$where.' : {number, from, salary, level, classification} est attendu.');
            }
            $salary = $text($row['salary'] ?? null, $where.'.salary');
            if (1 !== preg_match('/^\d+\.\d{2}$/', $salary)) {
                throw new \InvalidArgumentException($origin.' : '.$where.'.salary : un montant entre guillemets est attendu (« 1872.00 »).');
            }
            $terms[] = [
                'number' => $text($row['number'] ?? null, $where.'.number'),
                'from' => $day($row['from'] ?? null, $where.'.from'),
                'salary' => Money::euros($salary),
                'level' => isset($row['level']) ? $text($row['level'], $where.'.level') : null,
                'classification' => isset($row['classification']) ? $text($row['classification'], $where.'.classification') : null,
            ];
        }

        $exits = [];
        foreach (\is_array($data['exits'] ?? null) ? $data['exits'] : [] as $index => $row) {
            $exit = DemoPayrollMissionFile::gesture('exit', $row, AccountingBehaviour::Post, $origin.' : exits['.$index.']');
            if ('exit' === $exit['kind']) {
                $exits[] = ['number' => $exit['number'], 'draft' => $exit['draft']];
            }
        }
        $disposals = [];
        foreach (\is_array($data['disposals'] ?? null) ? $data['disposals'] : [] as $index => $row) {
            $at = $origin.' : disposals['.$index.']';
            $disposals[$text(\is_array($row) ? ($row['code'] ?? null) : null, 'disposals['.$index.'].code')] = DemoFixedAssetFile::disposal(\is_array($row) ? $row : [], $at);
        }

        return new self(
            $day($data['dossier_date'] ?? null, 'dossier_date'),
            DemoCompanyFile::library($data['library']),
            [
                'date' => $day($allocation['date'] ?? null, 'allocation.date'),
                'template' => $text($allocation['template'] ?? null, 'allocation.template'),
                'document' => $text($allocation['document'] ?? null, 'allocation.document'),
                'result' => Money::euros($text($allocation['result'] ?? null, 'allocation.result')),
                'lines' => $lines,
                'thirdParty' => $text($allocation['third_party'] ?? null, 'allocation.third_party'),
            ],
            $terms,
            isset($data['hires']) ? DemoEmployeeFile::fromArray(['employees' => $data['hires']], $origin) : null,
            isset($data['hiring']) ? DemoHiringFile::fromArray(['declarations' => $data['hiring']], $origin) : null,
            $exits,
            isset($data['fixed_assets']) ? DemoFixedAssetFile::fromArray(['fixed_assets' => $data['fixed_assets']], $origin) : null,
            $disposals,
            isset($data['inventory']) ? DemoInventoryFile::fromArray(['exercise' => '', 'works' => $data['inventory']], $origin)->works : [],
            isset($data['financial_analysis']) ? DemoFinancialAnalysisFile::fromArray(['retreatments' => $data['financial_analysis']], $origin) : null,
            isset($data['stock']) ? DemoStockFile::fromArray(['movements' => $data['stock']], $origin) : null,
        );
    }
}
