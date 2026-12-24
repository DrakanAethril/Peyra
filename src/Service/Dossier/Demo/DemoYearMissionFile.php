<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Closing\InventoryWorkKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTaskCheck;
use App\Service\Shared\Money;
use Symfony\Component\Yaml\Yaml;

/**
 * A source's `year_missions` read and checked for its shape (review 3.9): the demonstration's two missions of lot 3,
 * a case's (step 9B.9), each with its answer - gestures made through the platform's own doors in the answer key's
 * copy - and its students' plays. A case's mission says which template it is given on (`template`: `first` or
 * `year`, the year's by default) and to which year's classes (`class_level`, the second by default); `setup` is played
 * in every dossier before it is given, its entries then no part of the answer.
 *
 * @phpstan-import-type TaskRow from DemoMissionFile
 *
 * @phpstan-type LiquidationGesture array{kind: 'liquidation', lines: list<array{account: string, debit: int, credit: int}>}
 * @phpstan-type SaleGesture array{kind: 'sale', customer: string, date: string, reference: string, onReceipts: bool, lines: list<array{article: string, quantity: string, price: int, rate: string}>}
 * @phpstan-type CyclesGesture array{kind: 'inventory_cycles', cycles: list<InventoryWorkKind>, stocks: list<array{account: string, final: int}>}
 * @phpstan-type EntryGesture array{kind: 'entry', journal: string, date: string, document: string, label: string, lines: list<array{account: string, thirdParty: string, debit: int, credit: int}>}
 * @phpstan-type PostInvoiceGesture array{kind: 'post_invoice', number: string}
 * @phpstan-type TypedGesture LiquidationGesture|SaleGesture|CyclesGesture|EntryGesture|PostInvoiceGesture
 * @phpstan-type DemoYearPlay array{rank: int, gestures: list<string|TypedGesture>, declare: list<string>, submit: bool}
 * @phpstan-type DemoYearMission array{title: string, statement: string, dueDays: int, level: AssistanceLevel, behaviour: AccountingBehaviour, modules: list<MissionModule>, activities: list<string>, tasks: list<TaskRow>, template: string, classLevel: ClassLevel, setup: list<string|TypedGesture>, answer: list<string|TypedGesture>, plays: list<DemoYearPlay>}
 */
final readonly class DemoYearMissionFile
{
    /** The gestures a mission's answer or a play may name, in the order they are made. */
    public const array GESTURES = ['vat', 'dotations', 'inventory', 'corporate_tax', 'validate', 'close'];

    /** The templates a case's mission may be given on: its first quarter's, or its whole year's. */
    public const array TEMPLATES = ['first', 'year'];

    /** @param list<DemoYearMission> $missions */
    private function __construct(public array $missions)
    {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        $list = \is_array($data) ? ($data['missions'] ?? null) : null;
        if (!\is_array($list) || !array_is_list($list)) {
            throw new \InvalidArgumentException($origin.' : une liste « missions » est attendue.');
        }
        $missions = [];
        foreach ($list as $index => $row) {
            $where = 'year_missions.yaml : missions['.$index.']';
            if (!\is_array($row)) {
                throw new \InvalidArgumentException($where.' : un dictionnaire est attendu.');
            }
            $level = AssistanceLevel::tryFrom(self::text($row['level'] ?? null));
            $behaviour = AccountingBehaviour::tryFrom(self::text($row['behaviour'] ?? null));
            $dueDays = $row['due_days'] ?? null;
            if (null === $level || null === $behaviour || !\is_int($dueDays) || $dueDays < 1 || '' === self::text($row['title'] ?? null)) {
                throw new \InvalidArgumentException($where.' : un titre, un niveau, un comportement et un délai de rendu en jours sont attendus.');
            }
            $modules = [];
            foreach (self::texts($row['modules'] ?? null) as $module) {
                $modules[] = MissionModule::tryFrom($module) ?? throw new \InvalidArgumentException($where.' : module inconnu : '.$module);
            }
            $tasks = [];
            foreach (\is_array($row['tasks'] ?? null) ? $row['tasks'] : [] as $i => $task) {
                if (!\is_array($task) || null === MissionTaskCheck::tryFrom(self::text($task['check'] ?? null))) {
                    throw new \InvalidArgumentException($where.'.tasks['.$i.'] : une clé, un titre, une consigne et une vérification sont attendus.');
                }
                $tasks[] = ['key' => self::text($task['key'] ?? null), 'title' => self::text($task['title'] ?? null), 'instruction' => self::text($task['instruction'] ?? null), 'check' => self::text($task['check'])];
            }
            $keys = array_column($tasks, 'key');
            $plays = [];
            foreach (\is_array($row['plays'] ?? null) ? $row['plays'] : [] as $i => $play) {
                $rank = \is_array($play) ? ($play['rank'] ?? null) : null;
                if (!\is_array($play) || !\is_int($rank) || $rank < 0) {
                    throw new \InvalidArgumentException($where.'.plays['.$i.'] : un rang est attendu.');
                }
                $declare = self::texts($play['declare'] ?? null);
                if ([] !== array_diff($declare, $keys)) {
                    throw new \InvalidArgumentException($where.'.plays['.$i.'] : « declare » nomme des tâches de la mission.');
                }
                $plays[] = ['rank' => $rank, 'gestures' => self::gestures($play['gestures'] ?? null, $where.'.plays['.$i.']'), 'declare' => $declare, 'submit' => true === ($play['submit'] ?? false)];
            }
            $missions[] = [
                'title' => self::text($row['title']), 'statement' => self::text($row['statement'] ?? null), 'dueDays' => $dueDays, 'level' => $level, 'behaviour' => $behaviour,
                'modules' => $modules, 'activities' => self::texts($row['activities'] ?? null), 'tasks' => $tasks,
                'template' => self::template($row['template'] ?? 'year', $where), 'classLevel' => self::classLevel($row['class_level'] ?? 'second', $where),
                'setup' => self::gestures($row['setup'] ?? null, $where.'.setup'), 'answer' => self::gestures($row['answer'] ?? null, $where.'.answer'), 'plays' => $plays,
            ];
        }

        return new self($missions);
    }

    /** @return 'first'|'year' */
    public static function template(mixed $value, string $where): string
    {
        return match (self::text($value)) {
            'first' => 'first',
            'year' => 'year',
            default => throw new \InvalidArgumentException($where.' : « template » parmi '.implode(', ', self::TEMPLATES).' est attendu.'),
        };
    }

    public static function classLevel(mixed $value, string $where): ClassLevel
    {
        return match (self::text($value)) {
            'first' => ClassLevel::First,
            'second' => ClassLevel::Second,
            default => throw new \InvalidArgumentException($where.' : « class_level » parmi first, second est attendu.'),
        };
    }

    /**
     * A word of GESTURES, or one of five typed gestures (amounts in euros):
     *
     * - `{entry: {journal, date, document, label, lines: [{account, third_party?, debit?, credit?}]}}`, an entry typed in
     *   the grid and left in the brouillard (step 9D.C);
     * - `{post_invoice: 'FV-2026-0003'}`, a validated sales invoice whose proposed entry is still to post (step 9D.C);
     * - `{liquidation: {lines: [{account, debit, credit}]}}`, the liquidation of the month typed by hand - what a student
     *   who did not read it from the return writes;
     * - `{sale: {customer, date, reference?, on_receipts?, lines: [{article, quantity, price, rate}]}}`, a sales invoice
     *   drafted, validated and posted (step 9C.9);
     * - `{inventory: {cycles: [accruals, stocks…], stocks?: [{account, final}]}}`, the named cycles of the inventory work
     *   posted, `stocks` typing another final value first (a mission that asks for some cycles only, step 9C.9).
     *
     * @return list<string|TypedGesture>
     */
    public static function gestures(mixed $values, string $where): array
    {
        $gestures = [];
        foreach (\is_array($values) ? $values : [] as $value) {
            if (\is_array($value)) {
                $gestures[] = match (true) {
                    isset($value['sale']) => self::sale($value['sale'], $where),
                    isset($value['entry']) => self::entry($value['entry'], $where),
                    isset($value['post_invoice']) => self::postInvoice($value['post_invoice'], $where),
                    isset($value['inventory']) => self::cycles($value['inventory'], $where),
                    default => self::liquidation($value, $where),
                };
                continue;
            }
            $word = self::text($value);
            if (!\in_array($word, self::GESTURES, true)) {
                throw new \InvalidArgumentException($where.' : des gestes parmi '.implode(', ', self::GESTURES).' ou « liquidation » sont attendus.');
            }
            $gestures[] = $word;
        }

        return $gestures;
    }

    /** @return EntryGesture */
    private static function entry(mixed $typed, string $where): array
    {
        $rows = \is_array($typed) ? ($typed['lines'] ?? null) : null;
        if (!\is_array($typed) || '' === self::text($typed['journal'] ?? null) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', self::text($typed['date'] ?? null)) || '' === self::text($typed['document'] ?? null) || !\is_array($rows) || \count($rows) < 2) {
            throw new \InvalidArgumentException($where.' : « entry » attend un journal, une date (AAAA-MM-JJ), une pièce et au moins deux lignes.');
        }
        $lines = [];
        foreach ($rows as $row) {
            $account = \is_array($row) ? self::text($row['account'] ?? null) : '';
            if (!\is_array($row) || '' === $account) {
                throw new \InvalidArgumentException($where.' : chaque ligne de « entry » a un compte, et un débit ou un crédit.');
            }
            $lines[] = ['account' => $account, 'thirdParty' => self::text($row['third_party'] ?? null), 'debit' => Money::euros(self::text($row['debit'] ?? '0'))->cents, 'credit' => Money::euros(self::text($row['credit'] ?? '0'))->cents];
        }

        return ['kind' => 'entry', 'journal' => self::text($typed['journal']), 'date' => self::text($typed['date']), 'document' => self::text($typed['document']), 'label' => self::text($typed['label'] ?? null), 'lines' => $lines];
    }

    /** @return PostInvoiceGesture */
    private static function postInvoice(mixed $typed, string $where): array
    {
        $number = self::text($typed);
        if ('' === $number) {
            throw new \InvalidArgumentException($where.' : « post_invoice » attend le numéro de la facture.');
        }

        return ['kind' => 'post_invoice', 'number' => $number];
    }

    /** @return SaleGesture */
    private static function sale(mixed $typed, string $where): array
    {
        $rows = \is_array($typed) ? ($typed['lines'] ?? null) : null;
        if (!\is_array($typed) || '' === self::text($typed['customer'] ?? null) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', self::text($typed['date'] ?? null)) || !\is_array($rows) || [] === $rows) {
            throw new \InvalidArgumentException($where.' : « sale » attend un client, une date (AAAA-MM-JJ) et ses lignes.');
        }
        $lines = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || '' === self::text($row['article'] ?? null) || '' === self::text($row['quantity'] ?? null)) {
                throw new \InvalidArgumentException($where.' : chaque ligne de « sale » a un article, une quantité, un prix et un taux.');
            }
            $lines[] = ['article' => self::text($row['article']), 'quantity' => self::text($row['quantity']), 'price' => Money::euros(self::text($row['price'] ?? null))->cents, 'rate' => self::text($row['rate'] ?? null)];
        }

        return ['kind' => 'sale', 'customer' => self::text($typed['customer']), 'date' => self::text($typed['date']), 'reference' => self::text($typed['reference'] ?? null), 'onReceipts' => true === ($typed['on_receipts'] ?? false), 'lines' => $lines];
    }

    /** @return CyclesGesture */
    private static function cycles(mixed $typed, string $where): array
    {
        $cycles = [];
        foreach (self::texts(\is_array($typed) ? ($typed['cycles'] ?? null) : null) as $cycle) {
            $cycles[] = InventoryWorkKind::tryFrom($cycle) ?? throw new \InvalidArgumentException($where.' : cycle d’inventaire inconnu : '.$cycle);
        }
        if ([] === $cycles) {
            throw new \InvalidArgumentException($where.' : « inventory » attend ses cycles.');
        }
        $stocks = [];
        foreach (\is_array($typed) && \is_array($typed['stocks'] ?? null) ? $typed['stocks'] : [] as $row) {
            if (!\is_array($row) || '' === self::text($row['account'] ?? null)) {
                throw new \InvalidArgumentException($where.' : « stocks » attend un compte et sa valeur finale.');
            }
            $stocks[] = ['account' => self::text($row['account']), 'final' => Money::euros(self::text($row['final'] ?? null))->cents];
        }

        return ['kind' => 'inventory_cycles', 'cycles' => $cycles, 'stocks' => $stocks];
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return LiquidationGesture
     */
    private static function liquidation(array $value, string $where): array
    {
        $typed = $value['liquidation'] ?? null;
        $rows = \is_array($typed) ? ($typed['lines'] ?? null) : null;
        if (!\is_array($rows) || [] === $rows) {
            throw new \InvalidArgumentException($where.' : « liquidation » attend ses lignes (compte, débit ou crédit).');
        }
        $lines = [];
        foreach ($rows as $row) {
            $account = \is_array($row) ? self::text($row['account'] ?? null) : '';
            if (!\is_array($row) || '' === $account) {
                throw new \InvalidArgumentException($where.' : chaque ligne de « liquidation » a un compte.');
            }
            $lines[] = ['account' => $account, 'debit' => Money::euros(self::text($row['debit'] ?? '0'))->cents, 'credit' => Money::euros(self::text($row['credit'] ?? '0'))->cents];
        }

        return ['kind' => 'liquidation', 'lines' => $lines];
    }

    /** @return list<string> */
    private static function texts(mixed $values): array
    {
        return array_values(array_map(self::text(...), \is_array($values) ? $values : []));
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? trim((string) $value) : '';
    }
}
