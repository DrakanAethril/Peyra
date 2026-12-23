<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\Identity\ClassLevel;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTaskCheck;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/einvoicing_missions.yaml` read and checked for its shape (step 6.3k2): the two missions of the
 * electronic invoicing played on the year's template in development, each with the customers' answers it programs,
 * its answer - gestures made through the platform's own doors in the answer key's copy - and its students' plays, and
 * the services invoice with the VAT due on receipt one of them has the student make - none when no gesture makes it.
 * A case of `fixtures/cases/` holds its own (step 9B.9b); `class_level` names the classes given it (second year unless
 * said).
 *
 * @phpstan-import-type TaskRow from DemoMissionFile
 *
 * @phpstan-type DemoEInvoicingResponse array{key: string, customer: string, status: LifecycleStatus, delay: int, reason: string, comment: string}
 * @phpstan-type DemoEInvoicingPlay array{rank: int, gestures: list<string>, declare: list<string>, submit: bool}
 * @phpstan-type DemoEInvoicingMission array{key: string, title: string, classLevel: ClassLevel, statement: string, dueDays: int, level: AssistanceLevel, behaviour: AccountingBehaviour, modules: list<MissionModule>, activities: list<string>, tasks: list<TaskRow>, responses: list<DemoEInvoicingResponse>, answer: list<string>, plays: list<DemoEInvoicingPlay>}
 * @phpstan-type DemoEInvoicingInvoice array{customer: string, designation: string, article: string, unit: string, quantity: string, price: string, rate: string, journal: string, method: string}
 */
final readonly class DemoEInvoicingMissionFile
{
    /** The gestures a mission's answer or a play may name, in the order they are made. */
    public const array GESTURES = ['deposit', 'deposit_first', 'customer_answers', 'cancel', 'complete', 'on_receipts', 'collect', 'answer_received', 'approve_received', 'ereporting', 'ereporting_first'];

    /**
     * @param list<DemoEInvoicingMission> $missions
     * @param ?DemoEInvoicingInvoice      $invoice
     */
    private function __construct(public array $missions, public ?array $invoice)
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
        $invoice = \is_array($data) ? ($data['invoice'] ?? null) : null;
        if (!\is_array($list) || !array_is_list($list) || (null !== $invoice && !\is_array($invoice))) {
            throw new \InvalidArgumentException($origin.' : une liste « missions » est attendue, « invoice » est un dictionnaire.');
        }
        $invoiceRow = null === $invoice ? null : [];
        foreach (null === $invoice ? [] : ['customer', 'designation', 'article', 'unit', 'quantity', 'price', 'rate', 'journal', 'method'] as $field) {
            $invoiceRow[$field] = self::text($invoice[$field] ?? null);
            if ('' === $invoiceRow[$field]) {
                throw new \InvalidArgumentException($origin.' : invoice.'.$field.' : un texte est attendu.');
            }
        }
        $missions = [];
        foreach ($list as $index => $row) {
            $where = 'einvoicing_missions.yaml : missions['.$index.']';
            if (!\is_array($row)) {
                throw new \InvalidArgumentException($where.' : un dictionnaire est attendu.');
            }
            $level = AssistanceLevel::tryFrom(self::text($row['level'] ?? null));
            $behaviour = AccountingBehaviour::tryFrom(self::text($row['behaviour'] ?? null));
            $dueDays = $row['due_days'] ?? null;
            if (null === $level || null === $behaviour || !\is_int($dueDays) || $dueDays < 1 || '' === self::text($row['title'] ?? null) || '' === self::text($row['key'] ?? null)) {
                throw new \InvalidArgumentException($where.' : une clé, un titre, un niveau, un comportement et un délai de rendu en jours sont attendus.');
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
            $responses = [];
            foreach (\is_array($row['responses'] ?? null) ? $row['responses'] : [] as $i => $response) {
                $status = \is_array($response) && \is_int($response['status'] ?? null) ? LifecycleStatus::tryFrom($response['status']) : null;
                if (!\is_array($response) || null === $status || !\is_int($response['delay'] ?? null) || preg_match('/^r[0-9a-f]{1,8}$/', self::text($response['key'] ?? null)) < 1) {
                    throw new \InvalidArgumentException($where.'.responses['.$i.'] : une clé « r… », un statut et un délai entier sont attendus.');
                }
                $responses[] = ['key' => self::text($response['key']), 'customer' => self::text($response['customer'] ?? null), 'status' => $status, 'delay' => $response['delay'], 'reason' => self::text($response['reason'] ?? null), 'comment' => self::text($response['comment'] ?? null)];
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
                'key' => self::text($row['key']), 'title' => self::text($row['title']), 'classLevel' => DemoYearMissionFile::classLevel($row['class_level'] ?? 'second', $where), 'statement' => self::text($row['statement'] ?? null), 'dueDays' => $dueDays, 'level' => $level, 'behaviour' => $behaviour,
                'modules' => $modules, 'activities' => self::texts($row['activities'] ?? null), 'tasks' => $tasks, 'responses' => $responses, 'answer' => self::gestures($row['answer'] ?? null, $where.'.answer'), 'plays' => $plays,
            ];
        }

        $named = array_merge(...array_map(static fn (array $mission): array => array_merge($mission['answer'], ...array_column($mission['plays'], 'gestures')), $missions), ...[[]]);
        if (null === $invoiceRow && \in_array('on_receipts', $named, true)) {
            throw new \InvalidArgumentException($origin.' : le geste « on_receipts » attend la facture « invoice ».');
        }

        /* @var ?DemoEInvoicingInvoice $invoiceRow */
        return new self($missions, $invoiceRow);
    }

    /** @return list<string> */
    private static function gestures(mixed $values, string $where): array
    {
        $gestures = self::texts($values);
        if ([] !== array_diff($gestures, self::GESTURES)) {
            throw new \InvalidArgumentException($where.' : des gestes parmi '.implode(', ', self::GESTURES).' sont attendus.');
        }

        return $gestures;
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
