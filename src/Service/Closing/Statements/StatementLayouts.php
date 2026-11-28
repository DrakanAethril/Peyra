<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * The layouts of the financial statements Peyra ships (`fixtures/accounting/financial-statements/`,
 * step 3.6), one per chart of accounts: the PCG 2025 and 2026. The earlier PCG has none (plan README
 * § 9 bis): for() answers null and the screens say « non disponible pour ce plan comptable ».
 * Each file is checked whole when first read - a fault names the file and the entry -, then kept for
 * the life of the worker: the files never change while the application runs.
 */
final class StatementLayouts
{
    /** @var array<string, StatementLayout|null> by chart code */
    private array $read = [];

    public function __construct(
        #[Autowire('%kernel.project_dir%/fixtures/accounting/financial-statements')]
        private readonly string $directory,
    ) {
    }

    public function for(?string $chart): ?StatementLayout
    {
        if (null === $chart || 1 !== preg_match('/^[a-z0-9-]+$/', $chart)) {
            return null;
        }
        if (!\array_key_exists($chart, $this->read)) {
            $file = $this->directory.'/'.$chart.'.yaml';
            $this->read[$chart] = is_file($file) ? self::parse($file) : null;
        }

        return $this->read[$chart];
    }

    /** @return list<string> the charts that have statements */
    public function charts(): array
    {
        $charts = array_map(static fn (string $file): string => basename($file, '.yaml'), glob($this->directory.'/*.yaml') ?: []);
        sort($charts);

        return $charts;
    }

    public static function parse(string $file): StatementLayout
    {
        $fault = static fn (string $what): \LogicException => new \LogicException(basename($file).': '.$what);
        $data = Yaml::parseFile($file);
        if (!\is_array($data)) {
            throw $fault('not a map');
        }
        $rules = [];
        $codes = [];
        $sides = [];
        foreach ([StatementSide::Assets, StatementSide::Liabilities, StatementSide::Income] as $side) {
            $section = self::map($data, $side->value, $fault);
            $rubrics = [];
            foreach (self::list($section, 'rubrics', $fault) as $i => $rubric) {
                $rubric = self::asMap($rubric, $side->value.'.rubrics.'.$i, $fault);
                $rubrics[] = new StatementRubric(self::string($rubric, 'code', $fault), self::optional($rubric, 'label', $fault), self::optional($rubric, 'total', $fault));
            }
            $rubricCodes = array_map(static fn (StatementRubric $rubric): string => $rubric->code, $rubrics);
            $posts = [];
            foreach (self::list($section, StatementSide::Income === $side ? 'lines' : 'posts', $fault) as $i => $post) {
                $post = self::asMap($post, $side->value.'.'.$i, $fault);
                $code = self::string($post, 'code', $fault);
                $rubric = self::string($post, 'rubric', $fault);
                if (isset($codes[$code]) || !\in_array($rubric, $rubricCodes, true)) {
                    throw $fault(\sprintf('post %s: code already used, or unknown rubric %s', $code, $rubric));
                }
                $codes[$code] = $side;
                $posts[] = new StatementPost($code, $side, $rubric, self::string($post, 'label', $fault), self::optional($post, 'heading', $fault), true === ($post['result'] ?? false), false !== ($post['verified'] ?? true));
                $columns = match ($side) {
                    StatementSide::Assets => ['gross' => [false, null], 'gross_if_debit' => [false, 'debit'], 'depreciation' => [true, null]],
                    StatementSide::Liabilities => ['accounts' => [false, null], 'if_credit' => [false, 'credit']],
                    StatementSide::Income => ['accounts' => [false, null]],
                };
                foreach ($columns as $key => [$depreciation, $onlyWhen]) {
                    foreach (self::numbers($post, $key, $fault) as $prefix) {
                        $rules[] = new PlacementRule($prefix, $side, $code, $depreciation, $onlyWhen);
                    }
                }
            }
            $sides[$side->value] = [$rubrics, $posts, $section];
        }
        self::checkRules($rules, $fault);

        $income = $sides['income'][2];
        $turnover = self::map($income, 'turnover', $fault);
        $turnover = ['label' => self::string($turnover, 'label', $fault), 'lines' => self::names($turnover, 'lines', $fault), 'after' => self::string($turnover, 'after', $fault)];
        $incomeRubrics = array_map(static fn (StatementRubric $rubric): string => $rubric->code, $sides['income'][0]);
        $results = [];
        foreach (self::list($income, 'results', $fault) as $i => $result) {
            $result = self::asMap($result, 'income.results.'.$i, $fault);
            $sum = self::names($result, 'sum', $fault);
            $after = self::string($result, 'after', $fault);
            foreach ([$after, ...$sum] as $rubric) {
                if (!\in_array(ltrim($rubric, '-'), $incomeRubrics, true)) {
                    throw $fault('income.results.'.$i.': unknown rubric '.$rubric);
                }
            }
            $results[] = new StatementResult(self::string($result, 'code', $fault), $after, self::string($result, 'label', $fault), $sum, true === ($result['net'] ?? false));
        }
        if (1 !== \count(array_filter($results, static fn (StatementResult $result): bool => $result->net))) {
            throw $fault('income.results: exactly one net result');
        }

        $intermediate = self::map($data, 'intermediate', $fault);
        $balances = [];
        foreach (self::list($intermediate, 'balances', $fault) as $i => $balance) {
            $balance = self::asMap($balance, 'intermediate.'.$i, $fault);
            $terms = [];
            foreach (self::list($balance, 'terms', $fault) as $j => $term) {
                $term = self::asMap($term, 'intermediate.'.$i.'.terms.'.$j, $fault);
                $lines = self::names($term, 'lines', $fault);
                $earlier = self::optional($term, 'balance', $fault);
                foreach ($lines as $line) {
                    if (StatementSide::Income !== ($codes[$line] ?? null)) {
                        throw $fault('intermediate.'.$i.': unknown line '.$line);
                    }
                }
                if (null !== $earlier && [] === array_filter($balances, static fn (IntermediateBalance $one): bool => $one->code === $earlier)) {
                    throw $fault('intermediate.'.$i.': '.$earlier.' is not an earlier balance');
                }
                $terms[] = new IntermediateTerm(self::string($term, 'label', $fault), '-' === ($term['sign'] ?? '+') ? -1 : 1, $lines, self::numbers($term, 'accounts', $fault), self::numbers($term, 'except', $fault), $earlier);
            }
            $balances[] = new IntermediateBalance(self::string($balance, 'code', $fault), self::string($balance, 'label', $fault), $terms, true === ($balance['memo'] ?? false));
        }

        $annex = self::map($data, 'annex', $fault);
        $provisions = [];
        foreach (self::list($annex, 'provisions', $fault) as $i => $provision) {
            $provision = self::asMap($provision, 'annex.provisions.'.$i, $fault);
            $provisions[] = ['label' => self::string($provision, 'label', $fault), 'accounts' => self::numbers($provision, 'accounts', $fault)];
        }
        $maturities = self::map($annex, 'maturities', $fault);
        foreach ([...self::names($maturities, 'receivables', $fault), ...self::names($maturities, 'debts', $fault)] as $post) {
            if (!isset($codes[$post]) || StatementSide::Income === $codes[$post]) {
                throw $fault('annex.maturities: unknown post '.$post);
            }
        }

        return new StatementLayout(
            self::string($data, 'chart', $fault),
            self::string($data, 'model', $fault),
            self::string($data, 'source', $fault),
            $sides['assets'][0],
            self::string($sides['assets'][2], 'total', $fault),
            $sides['assets'][1],
            $sides['liabilities'][0],
            self::string($sides['liabilities'][2], 'total', $fault),
            $sides['liabilities'][1],
            $sides['income'][0],
            $sides['income'][1],
            $turnover,
            $results,
            self::string($intermediate, 'note', $fault),
            $balances,
            self::names($annex, 'methods', $fault),
            $provisions,
            self::numbers($maturities, 'long_term', $fault),
            self::names($maturities, 'receivables', $fault),
            self::names($maturities, 'debts', $fault),
            $rules,
            self::numbers($data, 'outside', $fault),
        );
    }

    /**
     * Two rules of one number must not both take the same balance: one a debit, the other a credit.
     *
     * @param list<PlacementRule>                 $rules
     * @param \Closure(string): \LogicException $fault
     */
    private static function checkRules(array $rules, \Closure $fault): void
    {
        $seen = [];
        foreach ($rules as $rule) {
            foreach ($seen[$rule->prefix] ?? [] as $other) {
                if (null === $rule->onlyWhen || null === $other->onlyWhen || $rule->onlyWhen === $other->onlyWhen) {
                    throw $fault(\sprintf('account %s named by %s and %s', $rule->prefix, $other->post, $rule->post));
                }
            }
            $seen[$rule->prefix][] = $rule;
        }
    }

    /**
     * @param array<mixed>                       $data
     * @param \Closure(string): \LogicException $fault
     *
     * @return array<mixed>
     */
    private static function map(array $data, string $key, \Closure $fault): array
    {
        return self::asMap($data[$key] ?? null, $key, $fault);
    }

    /**
     * @param \Closure(string): \LogicException $fault
     *
     * @return array<mixed>
     */
    private static function asMap(mixed $value, string $where, \Closure $fault): array
    {
        if (!\is_array($value)) {
            throw $fault($where.': a map is expected');
        }

        return $value;
    }

    /**
     * @param array<mixed>                       $data
     * @param \Closure(string): \LogicException $fault
     *
     * @return list<mixed>
     */
    private static function list(array $data, string $key, \Closure $fault): array
    {
        $value = $data[$key] ?? null;
        if (!\is_array($value) || !array_is_list($value)) {
            throw $fault($key.': a list is expected');
        }

        return $value;
    }

    /**
     * @param array<mixed>                       $data
     * @param \Closure(string): \LogicException $fault
     */
    private static function string(array $data, string $key, \Closure $fault): string
    {
        $value = $data[$key] ?? null;
        if (!\is_string($value) || '' === trim($value)) {
            throw $fault($key.': a text is expected');
        }

        return $value;
    }

    /**
     * @param array<mixed>                       $data
     * @param \Closure(string): \LogicException $fault
     */
    private static function optional(array $data, string $key, \Closure $fault): ?string
    {
        return null === ($data[$key] ?? null) ? null : self::string($data, $key, $fault);
    }

    /**
     * A list of texts (codes, sentences); absent, empty.
     *
     * @param array<mixed>                       $data
     * @param \Closure(string): \LogicException $fault
     *
     * @return list<string>
     */
    private static function names(array $data, string $key, \Closure $fault): array
    {
        if (!isset($data[$key])) {
            return [];
        }
        $names = [];
        foreach (self::list($data, $key, $fault) as $name) {
            if (!\is_string($name) || '' === $name) {
                throw $fault($key.': texts are expected');
            }
            $names[] = $name;
        }

        return $names;
    }

    /**
     * A list of account numbers, written as texts of digits; absent, empty.
     *
     * @param array<mixed>                       $data
     * @param \Closure(string): \LogicException $fault
     *
     * @return list<string>
     */
    private static function numbers(array $data, string $key, \Closure $fault): array
    {
        $numbers = self::names($data, $key, $fault);
        foreach ($numbers as $number) {
            if (1 !== preg_match('/^[1-8]\d{0,7}$/', $number)) {
                throw $fault($key.': « '.$number.' » is not an account number');
            }
        }

        return $numbers;
    }
}
