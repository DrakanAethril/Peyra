<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\EInvoicing\LifecycleStatus;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/einvoicing.yaml` read whole (step 6.3k): the days the company enters the reform, the last day an
 * invoice is deposited the day it is dated, the last day a period of e-reporting may end to be transmitted, what
 * the customers answer, the e-reporting transmissions made late, and the article each revenue account is sold under
 * on the invoices adopted from the entries. The file's `pieces` are read by
 * DemoDocumentFile. A firm on VAT on receipts adds four optional parts (step 9B.7b): `summaries`, `non_taxable`,
 * `receipts` and `collect_until`. One with public buyers adds `references` and `customer_answers`; `to_deposit` and
 * `to_collect` name the invoices a mission starts from, wherever they stand in the year (step 9C.7b).
 *
 * @phpstan-type Answer array{status: LifecycleStatus, after: int, until: ?\DateTimeImmutable, reason: ?string, comment: ?string}
 */
final readonly class DemoEInvoicingFile
{
    /**
     * @param list<Answer>                  $answers    applied to every deposited invoice dated up to their `until`
     * @param array<string, list<Answer>>   $exceptions an invoice's number => the answers that replace those
     * @param array<string, int>            $late       the first day of a period => the days its transmission is late
     * @param array<array-key, array{article: string, designation: string}> $articles a revenue account, or an analytic section of 701000 => its article
     * @param list<string>                  $summaries  customers whose entries sum up many small files: never adopted
     * @param list<string>                  $nonTaxable customers outside VAT: kept as private ones (no SIREN), their invoices go to the e-reporting
     * @param array<string, list<string>>   $receipts   a bank entry's document => the adopted invoices it settles whole
     * @param ?\DateTimeImmutable           $collectUntil the last day a receipt is declared by 212 the day it arrives
     * @param array<array-key, string>      $references a customer's code => the purchase order or contract its invoices carry (BT-13)
     * @param array<string, list<Answer>>   $customerAnswers a customer's code => the answers that replace `answers`
     * @param list<string>                  $toDeposit  invoices left out of the platform whatever their day
     * @param list<string>                  $toCollect  invoices whose receipt is left undeclared whatever its day
     */
    private function __construct(
        public \DateTimeImmutable $issuingFrom,
        public \DateTimeImmutable $eReportingFrom,
        public string $platformName,
        public string $platformNumber,
        public \DateTimeImmutable $depositUntil,
        public \DateTimeImmutable $eReportingUntil,
        public array $answers,
        public array $exceptions,
        public array $late,
        public array $articles,
        public array $summaries,
        public array $nonTaxable,
        public array $receipts,
        public ?\DateTimeImmutable $collectUntil,
        public array $references = [],
        public array $customerAnswers = [],
        public array $toDeposit = [],
        public array $toCollect = [],
    ) {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        if (!\is_array($data) || !\is_array($data['settings'] ?? null) || !\is_array($data['answers'] ?? null) || !array_is_list($data['answers'])) {
            throw new \InvalidArgumentException($origin.' : « settings », « deposit_until » et « answers » sont attendus.');
        }
        $settings = $data['settings'];
        $references = [];
        foreach (\is_array($data['references'] ?? null) ? $data['references'] : [] as $code => $reference) {
            $references[$code] = self::text($reference, $origin, 'references.'.$code);
        }
        $late = [];
        foreach (\is_array($data['late'] ?? null) ? $data['late'] : [] as $day => $days) {
            if (!\is_int($days) || $days < 1) {
                throw new \InvalidArgumentException($origin.' : late.'.$day.' : un nombre de jours entier est attendu.');
            }
            $late[self::day((string) $day, $origin, 'late')->format('Y-m-d')] = $days;
        }
        $articles = [];
        foreach (\is_array($data['articles'] ?? null) ? $data['articles'] : [] as $key => $row) {
            $articles[$key] = ['article' => self::text(\is_array($row) ? ($row['article'] ?? null) : null, $origin, 'articles.'.$key.'.article'), 'designation' => self::text(\is_array($row) ? ($row['designation'] ?? null) : null, $origin, 'articles.'.$key.'.designation')];
        }
        $receipts = [];
        foreach (\is_array($data['receipts'] ?? null) ? $data['receipts'] : [] as $entry => $invoices) {
            $receipts[(string) $entry] = self::texts($invoices, $origin, 'receipts.'.$entry);
        }

        return new self(
            self::day($settings['issuing_from'] ?? null, $origin, 'settings.issuing_from'),
            self::day($settings['ereporting_from'] ?? null, $origin, 'settings.ereporting_from'),
            self::text($settings['platform_name'] ?? null, $origin, 'settings.platform_name'),
            self::text($settings['platform_number'] ?? null, $origin, 'settings.platform_number'),
            self::day($data['deposit_until'] ?? null, $origin, 'deposit_until'),
            self::day($data['ereporting_until'] ?? null, $origin, 'ereporting_until'),
            array_map(static fn (mixed $step): array => self::answer($step, $origin, 'answers'), $data['answers']),
            self::answersBy($data, 'exceptions', $origin),
            $late,
            $articles,
            self::texts($data['summaries'] ?? [], $origin, 'summaries'),
            self::texts($data['non_taxable'] ?? [], $origin, 'non_taxable'),
            $receipts,
            isset($data['collect_until']) ? self::day($data['collect_until'], $origin, 'collect_until') : null,
            $references,
            self::answersBy($data, 'customer_answers', $origin),
            self::texts($data['to_deposit'] ?? [], $origin, 'to_deposit'),
            self::texts($data['to_collect'] ?? [], $origin, 'to_collect'),
        );
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<string, list<Answer>>
     */
    private static function answersBy(array $data, string $part, string $origin): array
    {
        $answers = [];
        foreach (\is_array($data[$part] ?? null) ? $data[$part] : [] as $key => $steps) {
            if (!\is_array($steps) || !array_is_list($steps)) {
                throw new \InvalidArgumentException($origin.' : '.$part.'.'.$key.' : une liste est attendue.');
            }
            $answers[(string) $key] = array_map(static fn (mixed $step): array => self::answer($step, $origin, $part.'.'.$key), $steps);
        }

        return $answers;
    }

    /** @return list<string> */
    private static function texts(mixed $list, string $path, string $where): array
    {
        if (!\is_array($list) || !array_is_list($list)) {
            throw new \InvalidArgumentException($path.' : '.$where.' : une liste est attendue.');
        }

        return array_map(static fn (mixed $text): string => self::text($text, $path, $where), $list);
    }

    /**
     * @return Answer
     */
    private static function answer(mixed $step, string $path, string $where): array
    {
        if (!\is_array($step) || !\is_int($step['status'] ?? null) || !\is_int($step['after'] ?? null) || $step['after'] < 0) {
            throw new \InvalidArgumentException($path.' : '.$where.' : un statut entier et un délai « after » sont attendus.');
        }
        $status = LifecycleStatus::tryFrom($step['status']) ?? throw new \InvalidArgumentException($path.' : '.$where.' : statut '.$step['status'].' inconnu.');

        return [
            'status' => $status,
            'after' => $step['after'],
            'until' => isset($step['until']) ? self::day($step['until'], $path, $where.'.until') : null,
            'reason' => isset($step['reason']) ? self::text($step['reason'], $path, $where.'.reason') : null,
            'comment' => isset($step['comment']) ? self::text($step['comment'], $path, $where.'.comment') : null,
        ];
    }

    private static function day(mixed $text, string $path, string $where): \DateTimeImmutable
    {
        $date = \is_string($text) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $text) : false;

        return false !== $date && $date->format('Y-m-d') === $text ? $date : throw new \InvalidArgumentException($path.' : '.$where.' : une date AAAA-MM-JJ entre guillemets est attendue.');
    }

    private static function text(mixed $value, string $path, string $where): string
    {
        return \is_string($value) && '' !== trim($value) ? trim($value) : throw new \InvalidArgumentException($path.' : '.$where.' : un texte est attendu.');
    }
}
