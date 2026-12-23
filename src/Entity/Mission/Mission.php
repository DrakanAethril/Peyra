<?php

declare(strict_types=1);

namespace App\Entity\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Mission\BuiltMissionPlay;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTaskCheck;
use App\Enum\Mission\MissionTool;
use App\Repository\Mission\MissionRepository;
use App\Service\EInvoicing\Platform\CustomerResponse;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A mission of the library (step 2.9a; conception § 4, design-ux.md § 3.3 « Mission (composition) »):
 * a teacher's - or the common library's, delivered with Peyra (step 12.4) -, tied to the template it is played on - its pièces are that template's, with the
 * dossier's date each arrives on -, with its statement, its ordered tasks, the activities of the
 * référentiel it aims at, the modules it opens and its two settings (design-ux.md § 3.4). Given to a
 * distribution of its template (MissionAssignment), it sets them for that distribution's dossiers.
 * Written by MissionSheet alone, but for the document of a built mission (MissionBuilder).
 */
#[ORM\Entity(repositoryClass: MissionRepository::class)]
#[ORM\Table(name: 'mission')]
class Mission
{
    /** A task's key: « t » and up to eight hexadecimal digits (« t1 » for the tasks of step 2.9a). */
    public const string TASK_KEY = '/^t[0-9a-f]{1,8}$/';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Dossier $template;

    /** The teacher whose mission it is; null: a mission of the common library, delivered with Peyra (step 12.4, MissionVoter). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'RESTRICT')]
    private ?User $author;

    /**
     * What a delivered mission is known by (« demo:tva-du-mois »): it is installed once, whatever its title says since.
     * Null on a teacher's.
     */
    #[ORM\Column(length: 120, unique: true, nullable: true)]
    private ?string $deliveredAs = null;

    /**
     * What is played in each dossier the mission is given to before a student opens it (step 12.4): the dossier's date
     * and the gestures of the months before (MissionPrelude, its shape). Null: the dossier stays as its distribution made it.
     *
     * @var array<array-key, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $prelude = null;

    #[ORM\Column(length: 120)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $statement = '';

    /**
     * In their order. `key` names a task for good (« t3f9a01c2 »: what the student ticked follows it when the
     * tasks are reordered), `check` is what ticks it (MissionTaskCheck). Rows of step 2.9a have neither:
     * getTasks() reads them as « t<rank> », declared.
     *
     * @var list<array{key?: string, title: string, instruction: string, check?: string}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $tasks = [];

    /** @var list<string> codes of the référentiel's activities (« A1.2 ») */
    #[ORM\Column(type: Types::JSON)]
    private array $activities = [];

    /** @var list<string> MissionModule values */
    #[ORM\Column(type: Types::JSON)]
    private array $modules = [];

    #[ORM\Column(length: 16, enumType: AssistanceLevel::class)]
    private AssistanceLevel $assistanceLevel;

    #[ORM\Column(length: 16, enumType: AccountingBehaviour::class)]
    private AccountingBehaviour $behaviour;

    /** « Saisie guidée ouverte » (design-ux.md § 3.2): the guided entry offered at A and 0 too. */
    #[ORM\Column]
    private bool $guidedEntryOpen = false;

    /** Where it is played (lot 8): in Peyra, or on Sage - then the copies are handed in by a Sage deposit. */
    #[ORM\Column(length: 8, enumType: MissionTool::class, options: ['default' => 'peyra'])]
    private MissionTool $tool = MissionTool::Peyra;

    /**
     * The customers' answers the simulated platform writes on the invoices the students deposit (lot 6, step 6.3e:
     * CustomerResponse::toArray(), in their order; null: none). Part of the answer key.
     *
     * @var list<array<array-key, mixed>>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $customerResponses = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * A mission written in `peyra-dossier/1` (lot 10, step 10.16a): its object as the document wrote it (`document`, read
     * again by BuildDocumentReader::mission()) and its tasks' keys turned into the mission's (`taskKeys`) - what the gift
     * plays in each dossier (its date, its `setup`) and the due date it proposes (`due_days`). Null for a mission written
     * at the screen.
     *
     * Since step 10.16b it also keeps the pièces its building generated in the template (`pieces`, their ids, copied at
     * the gift into the dossiers that lack them) and, for a mission created through the connector, the sentences its
     * last play of the answer key stopped on (`failure`).
     *
     * @var array{document: array<array-key, mixed>, taskKeys: array<string, string>, pieces?: list<int>, failure?: list<string>}|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $built = null;

    /** A mission created through the connector whose answer key Peyra has to play, or failed to (step 10.16b). */
    #[ORM\Column(length: 16, nullable: true, enumType: BuiltMissionPlay::class)]
    private ?BuiltMissionPlay $builtPlay = null;

    /** @param list<MissionModule> $modules */
    public function __construct(Dossier $template, ?User $author, string $title, array $modules, AssistanceLevel $level, AccountingBehaviour $behaviour, \DateTimeImmutable $at)
    {
        $this->template = $template;
        $this->author = $author;
        $this->title = $title;
        $this->modules = array_map(static fn (MissionModule $module): string => $module->value, $modules);
        $this->assistanceLevel = $level;
        $this->behaviour = $behaviour;
        $this->createdAt = $at;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** The template it is played on; null once that template was deleted. */
    public function getTemplate(): ?Dossier
    {
        return $this->template;
    }

    public function getAuthor(): ?User
    {
        return $this->author;
    }

    /** Of the common library: every teacher reads, gives and duplicates it, nobody changes it. */
    public function isCommon(): bool
    {
        return null === $this->author;
    }

    public function getDeliveredAs(): ?string
    {
        return $this->deliveredAs;
    }

    public function deliverAs(string $key): void
    {
        if (null !== $this->author) {
            throw new \LogicException('A delivered mission is nobody’s.');
        }
        $this->deliveredAs = $key;
    }

    /** @return array<array-key, mixed>|null MissionPrelude::of() reads it */
    public function getPrelude(): ?array
    {
        return $this->prelude;
    }

    /** @param array<array-key, mixed>|null $prelude as MissionPrelude::toArray() writes it */
    public function startWith(?array $prelude): void
    {
        $this->prelude = $prelude;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getStatement(): string
    {
        return $this->statement;
    }

    /** @return list<array{key: string, title: string, instruction: string, check: string}> */
    public function getTasks(): array
    {
        $tasks = [];
        foreach ($this->tasks as $i => $task) {
            $check = MissionTaskCheck::tryFrom($task['check'] ?? '') ?? MissionTaskCheck::Declared;
            $tasks[] = ['key' => $task['key'] ?? 't'.($i + 1), 'title' => $task['title'], 'instruction' => $task['instruction'], 'check' => $check->value];
        }

        return $tasks;
    }

    /** @return list<string> */
    public function getActivities(): array
    {
        return $this->activities;
    }

    /** @return list<MissionModule> in the enum's order */
    public function getModules(): array
    {
        return array_values(array_filter(MissionModule::cases(), fn (MissionModule $module): bool => \in_array($module->value, $this->modules, true)));
    }

    public function opens(MissionModule $module): bool
    {
        return \in_array($module->value, $this->modules, true);
    }

    public function getAssistanceLevel(): AssistanceLevel
    {
        return $this->assistanceLevel;
    }

    public function getBehaviour(): AccountingBehaviour
    {
        return $this->behaviour;
    }

    public function isGuidedEntryOpen(): bool
    {
        return $this->guidedEntryOpen;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getTool(): MissionTool
    {
        return $this->tool;
    }

    public function isOnSage(): bool
    {
        return MissionTool::Sage === $this->tool;
    }

    /** MissionSheet::useTool() is the one caller: it refuses a change once the mission is given. */
    public function playOn(MissionTool $tool): void
    {
        $this->tool = $tool;
    }

    /** @param list<MissionModule> $modules */
    public function describe(string $title, string $statement, array $modules): void
    {
        $this->title = $title;
        $this->statement = $statement;
        $this->modules = array_map(static fn (MissionModule $module): string => $module->value, $modules);
    }

    /**
     * A task without a key, or with one another task already holds, gets a new one, drawn at random
     * (« t3f9a01c2 »): a key is never given again, so a task removed takes what students ticked with it.
     *
     * @param array<array-key, array{key?: string, title: string, instruction: string, check?: string}> $tasks
     */
    public function setTasks(array $tasks): void
    {
        $rows = [];
        $taken = [];
        foreach (array_values($tasks) as $task) {
            $key = $task['key'] ?? '';
            while (1 !== preg_match(self::TASK_KEY, $key) || isset($taken[$key])) {
                $key = 't'.bin2hex(random_bytes(4));
            }
            $taken[$key] = true;
            $check = MissionTaskCheck::tryFrom($task['check'] ?? '') ?? MissionTaskCheck::Declared;
            $rows[] = ['key' => $key, 'title' => $task['title'], 'instruction' => $task['instruction'], 'check' => $check->value];
        }
        $this->tasks = $rows;
    }

    /** @return list<CustomerResponse> in their order */
    public function getCustomerResponses(): array
    {
        return array_map(static fn (array $row): CustomerResponse => CustomerResponse::fromArray($row), $this->customerResponses ?? []);
    }

    /**
     * A response without a key, or with one another response already holds, gets a new one, drawn at random
     * (« r3f9a01c2 »), as a task does: what the platform wrote follows its key.
     *
     * @param list<CustomerResponse> $responses
     */
    public function respondAsCustomers(array $responses): void
    {
        $rows = [];
        $taken = [];
        foreach ($responses as $response) {
            $key = $response->key;
            while (1 !== preg_match(CustomerResponse::KEY, $key) || isset($taken[$key])) {
                $key = 'r'.bin2hex(random_bytes(4));
            }
            $taken[$key] = true;
            $rows[] = $response->withKey($key)->toArray();
        }
        $this->customerResponses = [] === $rows ? null : $rows;
    }

    /** @param array<array-key, string> $activities */
    public function aimAt(array $activities): void
    {
        $this->activities = array_values($activities);
    }

    public function settle(AssistanceLevel $level, AccountingBehaviour $behaviour, bool $guidedEntryOpen): void
    {
        $this->assistanceLevel = $level;
        $this->behaviour = $behaviour;
        $this->guidedEntryOpen = $guidedEntryOpen;
    }

    /**
     * @param array<array-key, mixed> $document
     * @param array<string, string>   $taskKeys
     * @param list<int>               $pieces   the pièces generated in the template
     */
    public function keepBuilt(array $document, array $taskKeys, array $pieces = []): void
    {
        $this->built = ['document' => $document, 'taskKeys' => $taskKeys, 'pieces' => $pieces];
    }

    /** @return array{document: array<array-key, mixed>, taskKeys: array<string, string>, pieces?: list<int>, failure?: list<string>}|null */
    public function getBuilt(): ?array
    {
        return $this->built;
    }

    /**
     * The pièces its building generated in the template, by id.
     *
     * @return list<int>
     */
    public function getBuiltPieces(): array
    {
        return $this->built['pieces'] ?? [];
    }

    public function getBuiltPlay(): ?BuiltMissionPlay
    {
        return $this->builtPlay;
    }

    /**
     * What its last play of the answer key stopped on (step 10.16b), empty otherwise.
     *
     * @return list<string>
     */
    public function getBuiltFailure(): array
    {
        return $this->built['failure'] ?? [];
    }

    /**
     * A mission created or replaced through the connector (step 10.16b): its document kept, its answer key to be played
     * in the background. Its tasks' keys and pièces come with the play.
     *
     * @param array<array-key, mixed> $document
     */
    public function awaitPlay(array $document): void
    {
        $this->built = ['document' => $document, 'taskKeys' => [], 'pieces' => []];
        $this->builtPlay = BuiltMissionPlay::Waiting;
    }

    public function played(): void
    {
        $this->builtPlay = null;
    }

    /** @param list<string> $failure */
    public function playFailed(array $failure): void
    {
        $this->built = ['document' => $this->built['document'] ?? [], 'taskKeys' => [], 'pieces' => [], 'failure' => $failure];
        $this->builtPlay = BuiltMissionPlay::Failed;
    }

    /** The days the mission proposes to hand it in: a built one's `due_days`, a delivered one's prelude; null for a mission written at the screen. */
    public function getDueDays(): ?int
    {
        $days = $this->built['document']['due_days'] ?? $this->prelude['dueDays'] ?? null;

        return \is_int($days) ? $days : null;
    }
}
