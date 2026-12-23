<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Sales\SalesDocument;
use App\Enum\Banking\PaymentDirection;
use App\Enum\EInvoicing\EReportingPeriodState;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\Sales\SalesDocumentState;
use App\Enum\Sales\SalesDocumentType;
use App\Enum\ThirdParty\PaymentMethod;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\EInvoicing\EInvoiceRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Banking\Payment\PaymentRequest;
use App\Service\Banking\Payment\Payments;
use App\Service\Dossier\Demo\DemoEInvoicingMissionFile;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Dossier\Source\DossierSource;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\EInvoicing\Platform\IssuedEInvoices;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\EInvoicingTaskRules;
use App\Service\Mission\Play\MissionPlay;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Mission\Preparation\MissionPrelude;
use App\Service\Sales\SalesDocumentDraft;
use App\Service\Sales\SalesDocuments;
use App\Service\Sales\SalesPosting;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The two missions of the electronic invoicing given in development (step 6.3k2,
 * `fixtures/demo/einvoicing_missions.yaml`): « Émettre et suivre ses factures électroniques » and « Recevoir des
 * factures électroniques et transmettre l'e-reporting », each on a distribution of its own of the year's template
 * (a mission is the latest given to its distribution). Each is created in the name of the distribution's author
 * through the mission's own door, its customers' answers programmed as Mission › Facture électronique does, its answer
 * key played in the answer key's copy by the gestures the file names - each through the door its screen uses
 * (EInvoicePlatform, SalesDocuments, Payments, EReportingFilings) - and recorded, then given; its first students play
 * their gestures the same way and hand in. Beside AnswerKeys because it plays answer keys (AnswerKeyStaysHomeTest);
 * called by app:dev:dossiers only.
 *
 * @phpstan-import-type DemoEInvoicingMission from DemoEInvoicingMissionFile
 * @phpstan-import-type DemoEInvoicingInvoice from DemoEInvoicingMissionFile
 */
final readonly class DemoEInvoicingMissions
{
    /** The missions of the file, in the order they are given. */
    public const array KEYS = ['issue', 'receive'];

    /** The part of the source the missions are read from. */
    private const string PART = 'einvoicing_missions';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionRepository $missions,
        private MissionSheet $sheet,
        private AnswerKeys $answerKeys,
        private AnswerKeyStatus $status,
        private MissionAssignments $assignments,
        private MissionAssignmentRepository $assignmentRepository,
        private DistributionCopyRepository $copies,
        private DossierContext $context,
        private StudentMissions $studentMissions,
        private MissionProgressRepository $progresses,
        private MissionPlay $play,
        private RestoreRunner $restoreRunner,
        private CurrentMission $currentMission,
        private EInvoicePlatform $platform,
        private EInvoiceRepository $einvoices,
        private IssuedEInvoices $issued,
        private SalesDocuments $salesDocuments,
        private SalesPosting $salesPosting,
        private Payments $payments,
        private EReportingFilings $filings,
        private DossierSource $source,
    ) {
    }

    /** The same door on another source's `einvoicing_missions` (a case of `fixtures/cases/`, step 9B.9b). */
    public function from(DossierSource $source): self
    {
        return clone($this, ['source' => $source]);
    }

    public function file(): DemoEInvoicingMissionFile
    {
        return DemoEInvoicingMissionFile::fromArray($this->source->part(self::PART), $this->source->origin(self::PART));
    }

    /** The mission of that file key given to the distribution, its students' plays made when `$played`; one already given is left. */
    public function give(Distribution $distribution, string $key, bool $played, \DateTimeImmutable $now): ?Mission
    {
        $file = $this->file();
        $row = null;
        foreach ($file->missions as $one) {
            $row = $one['key'] === $key ? $one : $row;
        }
        $row ??= throw new \InvalidArgumentException('einvoicing_missions.yaml : aucune mission « '.$key.' ».');
        if ($this->isGiven($distribution, $key)) {
            return null;
        }
        $teacher = $distribution->getAuthor() ?? throw new \LogicException('A distribution of the demonstration has its author.');
        $template = $distribution->getTemplate() ?? throw new \LogicException('The distribution keeps its template.');
        $dossiers = [];
        foreach ($this->copies->findByDistribution($distribution) as $copy) {
            if (null !== $copy->getDossier() && null !== $copy->getStudent()) {
                $dossiers[] = [$copy->getDossier(), $copy->getStudent()];
            }
        }
        usort($dossiers, static fn (array $a, array $b): int => strcmp($a[1]->getSortName(), $b[1]->getSortName()));

        $mission = $this->missionOf($template, $teacher, $row, $file->invoice, $now);
        $assignment = $this->assignments->give($mission, $distribution, $now->modify('+'.$row['dueDays'].' days'), $teacher, $now);
        $this->currentMission->reset();
        foreach ($played ? $row['plays'] : [] as $play) {
            if (!isset($dossiers[$play['rank']])) {
                continue;
            }
            [$dossier, $student] = $dossiers[$play['rank']];
            $this->context->within($dossier, function () use ($dossier, $student, $play, $mission, $row, $file, $now): void {
                $this->gestures($dossier, $play['gestures'], $student, $now, $mission, $file->invoice);
                $keys = self::keys($mission, $row);
                foreach ($play['declare'] as $key) {
                    $this->studentMissions->declare($dossier, $keys[$key], true, $student);
                }
                $this->entityManager->flush();
            });
            $progress = $this->progresses->findOneFor($assignment, $dossier);
            $tasks = $this->context->within($dossier, fn (): array => $this->play->tasks($assignment, $dossier, $progress));
            $this->studentMissions->noteActivity($assignment, $dossier, \count(array_filter($tasks, static fn (array $task): bool => $task['done'])), $now->modify('-'.(20 * ($play['rank'] + 1)).' minutes'));
            if ($play['submit']) {
                $point = $this->studentMissions->submit($dossier, $student, $now);
                $this->restoreRunner->preparePoint((int) $point->getId(), $now);
            }
        }

        return $mission;
    }

    /** Whether the distribution already holds the mission of that file key. */
    public function isGiven(Distribution $distribution, string $key): bool
    {
        $title = null;
        foreach ($this->file()->missions as $row) {
            $title = $row['key'] === $key ? $row['title'] : $title;
        }
        foreach ($this->assignmentRepository->findBy(['distribution' => $distribution]) as $assignment) {
            if ($assignment->getMission()->getTitle() === $title) {
                return true;
            }
        }

        return false;
    }

    /**
     * The gestures of an answer or a play, in the file's order, inside the dossier's context.
     *
     * @param list<string>           $gestures
     * @param ?DemoEInvoicingInvoice $invoice
     */
    public function gestures(Dossier $dossier, array $gestures, User|string $actor, \DateTimeImmutable $now, Mission $mission, ?array $invoice): void
    {
        $deposited = [];
        foreach ($gestures as $gesture) {
            match ($gesture) {
                'deposit' => $deposited = $this->deposit($dossier, $actor, $now, false),
                'deposit_first' => $deposited = $this->deposit($dossier, $actor, $now, true),
                'customer_answers' => $this->customerAnswers($mission, $deposited),
                'cancel' => $this->cancel($dossier, $actor),
                'complete' => $this->complete($dossier, $actor),
                'on_receipts' => $this->onReceipts($dossier, $invoice ?? throw new \LogicException('einvoicing_missions.yaml : « on_receipts » sans « invoice ».'), $actor, $now),
                'collect' => $this->collect($dossier, $actor),
                'answer_received' => $this->answerReceived($dossier, $actor, false),
                'approve_received' => $this->answerReceived($dossier, $actor, true),
                'ereporting' => $this->eReporting($dossier, $actor, false),
                'ereporting_first' => $this->eReporting($dossier, $actor, true),
                default => throw new \InvalidArgumentException('einvoicing_missions.yaml : geste inconnu : '.$gesture),
            };
            $this->entityManager->flush();
        }
    }

    /**
     * @param DemoEInvoicingMission  $row
     * @param ?DemoEInvoicingInvoice $invoice
     */
    private function missionOf(Dossier $template, User $teacher, array $row, ?array $invoice, \DateTimeImmutable $now): Mission
    {
        foreach ($this->missions->findByAuthor($teacher) as $mission) {
            if ($mission->getTitle() === $row['title'] && $mission->getTemplate() === $template && $this->status->isRecorded($mission)) {
                return $mission;
            }
        }

        return $this->make($template, $teacher, $row, $invoice, $now);
    }

    /**
     * That mission made on the template, its answer key played and recorded - a teacher's, or the common library's when
     * a command writes it (step 12.4, DeliveredMissions): its prelude is then kept on it, and played in the answer key's
     * copy as it will be in each student's dossier.
     *
     * @param DemoEInvoicingMission  $row
     * @param ?DemoEInvoicingInvoice $invoice
     */
    public function make(Dossier $template, User|string $teacher, array $row, ?array $invoice, \DateTimeImmutable $now, ?MissionPrelude $prelude = null): Mission
    {
        $mission = $this->sheet->create($template, $row['title'], $teacher, $now);
        $this->sheet->describe($mission, $row['title'], $row['statement'], array_map(static fn ($module): string => $module->value, $row['modules']), $teacher);
        $this->sheet->setTasks($mission, $row['tasks'], $teacher);
        $this->sheet->aimAt($mission, $row['activities'], $teacher);
        $this->sheet->settle($mission, $row['level'], $row['behaviour'], false, $teacher);
        $this->sheet->respondAsCustomers($mission, array_map(static fn (array $response): array => [
            'key' => $response['key'], 'customer' => $response['customer'], 'status' => (string) $response['status']->value, 'reason' => $response['reason'],
            'comment' => $response['comment'], 'delay' => (string) $response['delay'], 'count' => '',
        ], $row['responses']), array_values(array_filter(array_unique(array_column($row['responses'], 'customer')))), $teacher);
        $mission->startWith($prelude?->toArray());
        $copy = $this->answerKeys->play($mission, $teacher, $now);
        $this->context->within($copy, fn () => $this->gestures($copy, $row['answer'], $teacher, $now, $mission, $invoice));
        $this->answerKeys->record($mission, $teacher, $now);

        return $mission;
    }

    /**
     * Every invoice validated since the entry into the reform, to a professional established in France, not yet
     * deposited: deposited, at the dossier's date - the oldest only when `$firstOnly`. Answers the invoices deposited.
     *
     * @return list<EInvoice>
     */
    private function deposit(Dossier $dossier, User|string $actor, \DateTimeImmutable $now, bool $firstOnly): array
    {
        $settings = $this->entityManager->getRepository(EInvoicingSettings::class)->findOneBy(['dossier' => $dossier]);
        $from = $settings?->getIssuingFrom() ?? throw new \LogicException('einvoicing_missions.yaml : le dossier n’est pas entré dans l’émission.');
        $made = [];
        /** @var list<SalesDocument> $documents */
        $documents = $this->entityManager->getRepository(SalesDocument::class)->findBy(['type' => SalesDocumentType::Invoice, 'state' => SalesDocumentState::Validated], ['date' => 'ASC', 'id' => 'ASC']);
        foreach ($documents as $document) {
            $customer = $document->getCustomer();
            if ($document->isInternalCancellation() || $customer->isIndividual() || null === $customer->getSiren() || 'FR' !== $customer->getCountry() || $document->getDate() < $from || null !== $this->platform->ofSalesDocument($document)) {
                continue;
            }
            $outcome = $this->platform->deposit($document, $actor, $now);
            if (!$outcome->isDeposited()) {
                throw new \InvalidArgumentException('einvoicing_missions.yaml : '.($document->getNumber() ?? '').' : '.($outcome->refusal ?? implode(' ', array_map(static fn ($fault): string => $fault->code.' '.$fault->motive, $outcome->faults))));
            }
            $made[] = $outcome->einvoice ?? throw new \LogicException('A deposit keeps its invoice.');
            if ($firstOnly) {
                break;
            }
        }

        return $made;
    }

    /**
     * The mission's programmed answers, written now on the invoices just deposited (a student's copy gets them from the
     * platform, an answer key's has no assignment): every answer for its customer or for all, in the order programmed.
     *
     * @param list<EInvoice> $deposited
     */
    private function customerAnswers(Mission $mission, array $deposited): void
    {
        foreach ($mission->getCustomerResponses() as $response) {
            foreach ($deposited as $einvoice) {
                if (null !== $response->customer && $einvoice->getSalesDocument()?->getCustomer()->getCode() !== $response->customer) {
                    continue;
                }
                $fault = $this->platform->recordCustomerAnswer($einvoice, $response->status, $response->reason, $response->comment);
                if (null !== $fault) {
                    throw new \InvalidArgumentException('einvoicing_missions.yaml : '.$einvoice->getNumber().' : statut '.$response->status->value.' : '.$fault->motive);
                }
            }
        }
    }

    /** Each invoice a customer refused, cancelled by its internal credit note, validated and posted. */
    private function cancel(Dossier $dossier, User|string $actor): void
    {
        foreach ($this->einvoices->findIssuedOf($dossier) as $einvoice) {
            if (!$this->platform->awaitsCancellation($einvoice)) {
                continue;
            }
            $credit = $this->platform->cancel($einvoice, $actor);
            if (\is_string($credit)) {
                throw new \InvalidArgumentException('einvoicing_missions.yaml : '.$credit);
            }
            $this->validated($credit, $actor);
        }
    }

    /** 209 Complétée on each invoice its customer suspended (208), with the comment the status asks for. */
    private function complete(Dossier $dossier, User|string $actor): void
    {
        foreach ($this->einvoices->findIssuedOf($dossier) as $einvoice) {
            $codes = array_map(static fn ($status): LifecycleStatus => $status->getCode(), $this->platform->statusesOf($einvoice));
            if (!\in_array(LifecycleStatus::Suspended, $codes, true) || \in_array(LifecycleStatus::Completed, $codes, true)) {
                continue;
            }
            $fault = $this->platform->complete($einvoice, 'Les pièces demandées sont jointes.', $actor);
            if (null !== $fault) {
                throw new \InvalidArgumentException('einvoicing_missions.yaml : '.$einvoice->getNumber().' : statut 209 : '.$fault->motive);
            }
        }
    }

    /**
     * A services invoice with the VAT due on receipt to the file's customer, validated, deposited, its receipt (the
     * invoice's total, by the file's journal and method, on the dossier's day) entered and lettered to it.
     *
     * @param DemoEInvoicingInvoice $spec
     */
    private function onReceipts(Dossier $dossier, array $spec, User|string $actor, \DateTimeImmutable $now): void
    {
        $draft = new SalesDocumentDraft();
        $draft->customer = $spec['customer'];
        $draft->date = $dossier->getDossierDate()->format('Y-m-d');
        $draft->operationCategory = 'services';
        $draft->vatOnReceipts = true;
        $draft->readLines([['article' => $spec['article'], 'designation' => $spec['designation'], 'unit' => $spec['unit'], 'quantity' => $spec['quantity'], 'unitPrice' => $spec['price'], 'discount' => '', 'rate' => $spec['rate']]]);
        $fields = $this->salesDocuments->check($draft, $dossier, SalesDocumentType::Invoice) ?? throw new \InvalidArgumentException('einvoicing_missions.yaml : invoice : '.implode(' ', $draft->errors));
        $document = $this->salesDocuments->create($dossier, SalesDocumentType::Invoice, $fields, $actor);
        $this->entityManager->flush();
        $entry = $this->validated($document, $actor);
        $outcome = $this->platform->deposit($document, $actor, $now);
        if (!$outcome->isDeposited()) {
            throw new \InvalidArgumentException('einvoicing_missions.yaml : invoice : '.($outcome->refusal ?? implode(' ', array_map(static fn ($fault): string => $fault->code.' '.$fault->motive, $outcome->faults))));
        }
        $total = $this->salesDocuments->totals($document)->includingTax;
        $this->payments->record($dossier, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::from($spec['method']), $spec['customer'], $spec['journal'], $dossier->getDossierDate(), 'VIR-'.($document->getNumber() ?? ''), $total, null, [$entry]), $actor);
    }

    /** The 212 Encaissée proposed on each invoice with a receipt to declare. */
    private function collect(Dossier $dossier, User|string $actor): void
    {
        foreach ($this->einvoices->findIssuedOf($dossier) as $einvoice) {
            $proposal = $this->issued->proposedCollection($einvoice);
            if (null === $proposal) {
                continue;
            }
            $fault = $this->platform->collect($einvoice, $proposal->paidOn, $proposal->byRate, $actor);
            if (null !== $fault) {
                throw new \InvalidArgumentException('einvoicing_missions.yaml : '.$einvoice->getNumber().' : statut 212 : '.$fault->motive);
            }
        }
    }

    /** Every invoice received and not yet answered: approved, the one addressed to another company refused DEST_ERR (unless `$approveAll`). */
    private function answerReceived(Dossier $dossier, User|string $actor, bool $approveAll): void
    {
        $own = preg_replace('/\s+/', '', $dossier->getCompany()->getSiren()) ?? '';
        $answers = array_map(static fn (LifecycleStatus $one): int => $one->value, EInvoicingTaskRules::ANSWERS);
        foreach ($this->einvoices->findReceivedOf($dossier) as $einvoice) {
            $codes = array_map(static fn ($status): int => $status->getCode()->value, $this->platform->statusesOf($einvoice));
            if ([] !== array_intersect($codes, $answers)) {
                continue;
            }
            $other = !$approveAll && preg_replace('/\s+/', '', $einvoice->getBuyerSiren() ?? '') !== $own;
            $fault = $other
                ? $this->platform->answer($einvoice, LifecycleStatus::Refused, 'DEST_ERR', null, $actor)
                : $this->platform->answer($einvoice, LifecycleStatus::Approved, null, null, $actor);
            if (null !== $fault) {
                throw new \InvalidArgumentException('einvoicing_missions.yaml : '.$einvoice->getNumber().' : '.$fault->motive);
            }
        }
    }

    /** Every period of the calendar with something to transmit and not yet transmitted, oldest first - the first only when `$firstOnly`. */
    private function eReporting(Dossier $dossier, User|string $actor, bool $firstOnly): void
    {
        $due = [];
        foreach (array_reverse($this->filings->calendar($dossier)) as $row) {
            if (null === $row['deposited'] && \in_array($row['state'], [EReportingPeriodState::ToFile, EReportingPeriodState::Late], true)) {
                $due[] = $row['period'];
            }
        }
        foreach ($firstOnly ? \array_slice($due, 0, 1) : $due as $period) {
            $outcome = $this->filings->file($dossier, $period, $actor);
            if (null === $outcome->filing || !$outcome->filing->isDeposited()) {
                throw new \InvalidArgumentException('einvoicing_missions.yaml : e-reporting '.$period->label().' : '.($outcome->refusal ?? implode(' ', array_map(static fn ($fault): string => $fault->code.' '.$fault->motive, $outcome->faults))));
            }
        }
    }

    /** A document validated and, where the behaviour left it waiting, its entry written; answers the entry's id. */
    private function validated(SalesDocument $document, User|string $actor): int
    {
        if (SalesDocumentState::Draft === $document->getState()) {
            $this->salesDocuments->validate($document, $actor);
        }
        if (null === $document->getEntry()) {
            $this->salesPosting->post($document, $actor);
        }

        return (int) ($document->getEntry()?->getId() ?? throw new \LogicException('einvoicing_missions.yaml : '.($document->getNumber() ?? '').' : aucune écriture.'));
    }

    /**
     * The file's task keys turned into the mission's (MissionSheet gives each task a key of its own; the file's are
     * read by the tasks' order).
     *
     * @param DemoEInvoicingMission $row
     *
     * @return array<string, string>
     */
    private static function keys(Mission $mission, array $row): array
    {
        $keys = [];
        foreach ($mission->getTasks() as $rank => $task) {
            $keys[$row['tasks'][$rank]['key'] ?? ''] = $task['key'];
        }

        return $keys;
    }
}
