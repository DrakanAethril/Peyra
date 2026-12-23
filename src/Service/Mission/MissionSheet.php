<?php

declare(strict_types=1);

namespace App\Service\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Audit\AuditAction;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTool;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Service\Audit\AuditTrail;
use App\Service\EInvoicing\Platform\CustomerResponse;
use App\Service\EInvoicing\Platform\LifecycleCodes;
use App\Service\Shared\Assistance\StudentAssistanceLevels;
use App\Service\Shared\Referential\Referential;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of a mission of the library (step 2.9a): created on a template, its tabs written
 * (Général, Tâches, Référentiel, Réglages, Facture électronique), duplicated. Each gesture is checked by MissionRules - a
 * refusal is MissionRefused and writes nothing -, recorded in the audit trail (subject `mission`)
 * and flushed. Who may is MissionVoter's.
 */
final readonly class MissionSheet
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AuditTrail $auditTrail,
        private Referential $referential,
        private CurrentMission $current,
        private MissionAssignmentRepository $assignments,
        private LifecycleCodes $lifecycle,
    ) {
    }

    /**
     * A new mission on a template: every module open, at the default level with « Laisser saisir »
     * (design-ux.md § 3.4: « Guidé » goes with « Proposer », the three other levels with « Laisser
     * saisir »). Written by a command (a name in place of the author), it is the common library's (step 12.4).
     */
    public function create(Dossier $template, string $title, User|string $author, \DateTimeImmutable $at): Mission
    {
        if (!$template->isTemplate()) {
            throw new \LogicException('A mission is played on a template.');
        }
        $errors = array_intersect_key(MissionRules::general($title, '', [MissionModule::Documents->value]), ['title' => true]);
        if ([] !== $errors) {
            throw MissionRefused::of($errors);
        }
        $mission = new Mission($template, $author instanceof User ? $author : null, $title, MissionModule::cases(), StudentAssistanceLevels::DEFAULT, AccountingBehaviour::LetEnter, $at);
        $this->entityManager->persist($mission);
        $this->entityManager->flush();
        $this->trail($mission, AuditAction::MissionCreated, $author, \sprintf('Mission « %s » créée sur %s', $title, $template->getLibraryTitle()));

        return $mission;
    }

    /**
     * The Général tab: title, statement, modules open and - when `$tool` is given - where the mission
     * is played (« Mission réalisée sur Sage », lot 8): refused once the mission is given, and on Sage
     * only with tasks the student declares.
     *
     * @param list<string> $modules MissionModule values
     */
    public function describe(Mission $mission, string $title, string $statement, array $modules, User|string $actor, ?MissionTool $tool = null): void
    {
        $errors = MissionRules::general($title, $statement, $modules);
        if (null !== $tool && $tool !== $mission->getTool()) {
            if ([] !== $this->assignments->findByMission($mission)) {
                $errors['tool'] = \sprintf('La mission est déjà donnée : elle reste réalisée %s.', $mission->getTool()->where());
            } elseif (MissionTool::Sage === $tool && [] !== MissionRules::tasks($mission->getTasks(), true)) {
                $errors['tool'] = MissionRules::SAGE_TASKS.' Changez d’abord ce qui coche ses tâches (onglet Tâches).';
            }
        }
        if ([] !== $errors) {
            throw MissionRefused::of($errors);
        }
        $mission->describe($title, $statement, array_values(array_filter(array_map(MissionModule::tryFrom(...), $modules))));
        if (null !== $tool) {
            $mission->playOn($tool);
        }
        $this->changed($mission, $actor, 'général');
    }

    /** @param list<array{key?: string, title: string, instruction: string, check?: string}> $tasks in their order */
    public function setTasks(Mission $mission, array $tasks, User|string $actor): void
    {
        $errors = MissionRules::tasks($tasks, $mission->isOnSage());
        if ([] !== $errors) {
            throw MissionRefused::of($errors);
        }
        $mission->setTasks($tasks);
        $this->changed($mission, $actor, 'tâches');
    }

    /**
     * Mission › Facture électronique (lot 6, step 6.3j1): the customers' answers the platform writes on the
     * invoices the students deposit (EInvoicePlatform::deliverDueResponses()), in their order. A row keeps its
     * key: what the platform already wrote follows it.
     *
     * @param list<array{key: string, customer: string, status: string, reason: string, comment: string, delay: string, count: string}> $rows
     * @param list<string>                                                                                                                $customers the template's customer codes
     */
    public function respondAsCustomers(Mission $mission, array $rows, array $customers, User|string $actor): void
    {
        $errors = MissionRules::customerResponses($rows, $customers, array_keys($this->lifecycle->refusalReasons()));
        if ([] !== $errors) {
            throw MissionRefused::of($errors);
        }
        $mission->respondAsCustomers(array_map(static function (array $row): CustomerResponse {
            $status = LifecycleStatus::from((int) $row['status']);

            return new CustomerResponse(
                $row['key'],
                '' === $row['customer'] ? null : $row['customer'],
                $status,
                (int) $row['delay'],
                '' === $row['count'] ? null : (int) $row['count'],
                LifecycleStatus::Refused === $status ? $row['reason'] : null,
                '' === $row['comment'] ? null : $row['comment'],
            );
        }, $rows));
        $this->changed($mission, $actor, 'facture électronique');
    }

    /** @param list<string> $codes */
    public function aimAt(Mission $mission, array $codes, User|string $actor): void
    {
        $known = array_map(static fn ($activity): string => $activity->code, $this->referential->activities());
        $codes = array_values(array_unique($codes));
        $errors = MissionRules::activities($codes, $known);
        if ([] !== $errors) {
            throw MissionRefused::of($errors);
        }
        // Kept in the référentiel's order.
        $mission->aimAt(array_values(array_intersect($known, $codes)));
        $this->changed($mission, $actor, 'référentiel');
    }

    public function settle(Mission $mission, ?AssistanceLevel $level, ?AccountingBehaviour $behaviour, bool $guidedEntryOpen, User|string $actor): void
    {
        $errors = [];
        if (null === $level) {
            $errors['level'] = 'Choisissez le niveau d’assistance.';
        }
        if (null === $behaviour) {
            $errors['behaviour'] = 'Choisissez le comportement comptable des modules.';
        }
        if (null === $level || null === $behaviour) {
            throw MissionRefused::of($errors);
        }
        $mission->settle($level, $behaviour, $guidedEntryOpen);
        $this->changed($mission, $actor, 'réglages');
    }

    /** A copy of a mission the teacher reads, theirs, « (copie) », given to nobody. */
    public function duplicate(Mission $source, User $author, \DateTimeImmutable $at): Mission
    {
        $template = $source->getTemplate() ?? throw MissionRefused::of(['template' => 'Le dossier modèle de cette mission a été supprimé : elle ne se duplique plus.']);
        $title = mb_substr($source->getTitle().' (copie)', 0, MissionRules::TITLE_MAX);
        $copy = new Mission($template, $author, $title, $source->getModules(), $source->getAssistanceLevel(), $source->getBehaviour(), $at);
        $copy->describe($title, $source->getStatement(), $source->getModules());
        $copy->setTasks($source->getTasks());
        $copy->respondAsCustomers($source->getCustomerResponses());
        $copy->aimAt($source->getActivities());
        $copy->settle($source->getAssistanceLevel(), $source->getBehaviour(), $source->isGuidedEntryOpen());
        $copy->playOn($source->getTool());
        $copy->startWith($source->getPrelude());
        $this->entityManager->persist($copy);
        $this->entityManager->flush();
        $this->trail($copy, AuditAction::MissionCreated, $author, \sprintf('Mission « %s » créée en copie de la mission %d', $title, (int) $source->getId()));

        return $copy;
    }

    private function changed(Mission $mission, User|string $actor, string $tab): void
    {
        $this->trail($mission, AuditAction::MissionChanged, $actor, \sprintf('Mission « %s » modifiée (%s)', $mission->getTitle(), $tab));
        $this->current->reset();
    }

    private function trail(Mission $mission, AuditAction $action, User|string $actor, string $summary): void
    {
        $this->auditTrail->record($action, $actor, 'mission', (string) $mission->getId(), $summary);
        $this->entityManager->flush();
    }
}
