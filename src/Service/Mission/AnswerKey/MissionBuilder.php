<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Document\SlipPlace;
use App\Enum\Dossier\BuildGestureKind;
use App\Service\Accounting\Closing\ClosingRefused;
use App\Service\Document\Documents;
use App\Service\Document\Generator\InvoiceGenerator;
use App\Service\Document\Preparation\PiecePreparation;
use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Build\Format\Chunk\BuildMission;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\MissionSheet;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A mission written in `peyra-dossier/1` (conception § 17.5.4, step 10.9) installed on its template, in its author's name
 * and through the doors of the screens:
 *
 * 1. its pièces, generated in the template (InvoiceGenerator) and arriving on their date - a doublon's second arrival the
 *    day after, never after the mission's date -, then prepared as « Préparer la pièce » does: the lines of the right
 *    entry on the accounts the answer files them to (`process_pieces`), then the errors slipped in, in their order;
 * 2. the mission itself (MissionSheet), given to nobody, its document kept (Mission::keepBuilt()) for the gift;
 * 3. its answer key replayed: the copy (AnswerKeys::play()) moved to the mission's date, the `setup` played and made the
 *    starting state (AnswerKeys::rebase()), the markers of its texts resolved there (MissionMarkers), the `answer`
 *    played (AnswerGestures::playBuilt()) and « Enregistrer comme corrigé » (AnswerKeys::record()).
 *
 * Nothing here computes an amount. A door's refusal is thrown with its words (\InvalidArgumentException, MissionRefused):
 * the caller says where it came from. It lives beside AnswerKeys because it prepares the pièces' answer keys
 * (AnswerKeyStaysHomeTest); the construction calls install(), the connector's `mission_create` build() (BuiltMissions, § 17.13).
 */
final readonly class MissionBuilder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DossierContext $context,
        private InvoiceGenerator $invoices,
        private Documents $documents,
        private PiecePreparation $preparation,
        private MissionSheet $sheet,
        private AnswerKeys $answerKeys,
        private DossierDates $dates,
        private AnswerGestures $gestures,
        private MissionMarkers $markers,
    ) {
    }

    /**
     * @param callable(Mission): void $created told of the mission once it exists, before its answer key is played - so
     *                                        that a caller can undo it should what follows fail
     *
     * @throws \InvalidArgumentException|MissionRefused|ClosingRefused an answer whose closing the books refuse
     */
    public function install(Dossier $template, BuildMission $written, MissionMarkerFacts $facts, User $author, \DateTimeImmutable $now, string $origin, callable $created): Mission
    {
        $sheet = $written->sheet;
        $pieces = $this->context->within($template, fn (): array => $this->pieces($template, $written, $sheet->date('date'), $author, $origin, static function (): void {}));

        $mission = $this->sheet->create($template, $sheet->text('title'), $author, $now);
        $created($mission);
        $this->complete($mission, $written, $facts, $pieces, $author, $now, $origin, static function (): void {});

        return $mission;
    }

    /**
     * A mission created through the connector (`mission_create`, step 10.16b), its title written, built in the
     * background: its pièces generated in its template, then everything install() does after the mission exists. The
     * answer key waits for its author's review.
     *
     * @param callable(Document|Dossier): void $made told of each pièce generated and of the answer key's copy as they
     *                                              come, so that the caller can take them away should what follows fail
     *
     * @throws \InvalidArgumentException|MissionRefused|ClosingRefused
     */
    public function build(Mission $mission, BuildMission $written, MissionMarkerFacts $facts, User $author, \DateTimeImmutable $now, string $origin, callable $made): void
    {
        $template = $mission->getTemplate() ?? throw new \LogicException('A mission is built on its template.');
        $pieces = $this->context->within($template, fn (): array => $this->pieces($template, $written, $written->sheet->date('date'), $author, $origin, $made));
        $this->complete($mission, $written, $facts, $pieces, $author, $now, $origin, $made);
    }

    /**
     * The mission's settings and its answer key replayed and recorded - recorded by Peyra from gestures its author did not
     * play: it waits for « J'ai relu le corrigé » (AnswerKeys::review()), or for the construction's publication.
     *
     * @param list<int>                        $pieces
     * @param callable(Document|Dossier): void $made
     *
     * @throws \InvalidArgumentException|MissionRefused|ClosingRefused
     */
    private function complete(Mission $mission, BuildMission $written, MissionMarkerFacts $facts, array $pieces, User $author, \DateTimeImmutable $now, string $origin, callable $made): void
    {
        $sheet = $written->sheet;
        $date = $sheet->date('date');
        $tasks = array_map(static fn (BuildRecord $task): array => ['title' => $task->text('title'), 'instruction' => $task->text('instruction'), 'check' => $task->text('check')], $sheet->records('tasks'));
        $this->sheet->describe($mission, $sheet->text('title'), $sheet->text('statement'), $sheet->texts('modules'), $author);
        $this->sheet->setTasks($mission, $tasks, $author);
        $this->sheet->aimAt($mission, $sheet->texts('activities'), $author);
        $this->sheet->settle($mission, AssistanceLevel::from($sheet->text('level')), AccountingBehaviour::from($sheet->text('behaviour')), false, $author);
        $this->entityManager->flush();
        $keys = [];
        $rows = $sheet->records('tasks');
        foreach ($mission->getTasks() as $rank => $task) {
            $keys[isset($rows[$rank]) ? $rows[$rank]->text('key') : ''] = $task['key'];
        }
        // Kept for the gift (step 10.16a): MissionSetups plays its date and its setup in each dossier it is given to, and
        // copies its pièces into the dossiers made before they were (step 10.16b).
        $mission->keepBuilt($sheet->raw(), $keys, $pieces);

        $copy = $this->answerKeys->play($mission, $author, $now);
        $made($copy);
        $this->dates->move($copy, $date, $author, $now);
        $this->entityManager->flush();
        if ([] !== $written->setup) {
            $this->context->within($copy, fn () => $this->gestures->playBuilt($copy, $mission, $written->setup, $keys, $author, $now, $origin.'.setup'));
            $this->answerKeys->rebase($mission);
        }

        // The markers, read where the mission starts: the template's books, the mission's pièces, its setup played.
        $resolve = fn (string $text): string => $this->markers->resolve($copy, $text, $facts);
        [$title, $statement, $resolved] = $this->context->within($copy, static fn (): array => [
            $resolve($sheet->text('title')),
            $resolve($sheet->text('statement')),
            array_map(static fn (array $task): array => ['key' => $task['key'], 'title' => $resolve($task['title']), 'instruction' => $resolve($task['instruction']), 'check' => $task['check']], $mission->getTasks()),
        ]);
        $this->sheet->describe($mission, $title, $statement, $sheet->texts('modules'), $author);
        $this->sheet->setTasks($mission, $resolved, $author);
        $this->entityManager->flush();

        $this->context->within($copy, fn () => $this->gestures->playBuilt($copy, $mission, $written->answer, $keys, $author, $now, $origin.'.answer'));
        $this->answerKeys->record($mission, $author, $now, false);
    }

    /**
     * The mission's pièces in the template: generated, arriving on their day, the right entry's lines on the answer's
     * accounts once an error is to be slipped into it, then the errors.
     *
     * @param callable(Document|Dossier): void $made
     *
     * @return list<int> the pièces generated, doublons' second arrivals included
     */
    private function pieces(Dossier $template, BuildMission $written, \DateTimeImmutable $date, User $author, string $origin, callable $made): array
    {
        $ids = [];
        $accounts = [];
        foreach ($written->answer as $gesture) {
            if (BuildGestureKind::ProcessPieces === $gesture->kind) {
                foreach ($gesture->data->records('pieces') as $row) {
                    if (!($row->has('set_aside') && $row->bool('set_aside'))) {
                        $accounts[$row->text('supplier').'|'.$row->text('number')] ??= $row->texts('accounts');
                    }
                }
            }
        }
        foreach ($written->pieces as $index => $order) {
            $where = \sprintf('%s.pieces[%d] (%s)', $origin, $index, $order->number);
            $invoice = $this->invoices->prepare($template, $order) ?? throw new \InvalidArgumentException($where.' : '.implode(' ', $order->errors));
            $generated = $this->invoices->generate($template, $invoice, $author);
            foreach ($generated as $rank => $document) {
                $made($document);
                // A doublon's second arrival comes the day after the first, the mission's day at the latest.
                $this->documents->scheduleArrival($document, min($invoice->operation->date->modify('+'.$rank.' day'), $date), $author);
            }
            $this->entityManager->flush();
            foreach ($generated as $document) {
                $ids[] = (int) $document->getId();
            }
            $errors = $written->errors[$index] ?? [];
            if ([] === $errors) {
                continue;
            }
            $first = $generated[0] ?? throw new \LogicException('The generator makes the pièce.');
            $this->fixAccounts($first, $accounts[$order->supplier.'|'.$order->number] ?? [], $author, $where);
            foreach ($errors as $error) {
                $refusal = $this->preparation->slip($first, $error->text('target'), SlipPlace::from($error->text('place')), $error->text('wrong'), $author);
                if (null !== $refusal) {
                    throw new \InvalidArgumentException($where.' : '.$error->text('target').' : '.$refusal);
                }
            }
            $this->entityManager->flush();
        }

        return $ids;
    }

    /** @param list<string> $accounts the right account of each line of the entry, in its order */
    private function fixAccounts(Document $piece, array $accounts, User $author, string $where): void
    {
        $proposal = $this->preparation->answerKey($piece)->proposal;
        foreach ($accounts as $line => $account) {
            $current = $proposal?->lines[$line] ?? null;
            if (null === $current || $current->account === $account) {
                continue;
            }
            $refusal = $this->preparation->fixAccount($piece, $line, $account, $author);
            if (null !== $refusal) {
                throw new \InvalidArgumentException(\sprintf('%s : accounts[%d] : %s', $where, $line, $refusal));
            }
        }
    }
}
