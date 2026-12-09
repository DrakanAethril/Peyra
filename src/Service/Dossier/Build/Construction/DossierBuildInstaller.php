<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\User;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Analytics\AnalyticAxisRepository;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Accounting\Chart\AccountDraft;
use App\Service\Accounting\Chart\AccountNumber;
use App\Service\Accounting\Chart\AccountSheet;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Accounting\Journal\JournalDraft;
use App\Service\Accounting\Journal\JournalSheet;
use App\Service\Accounting\Subscription\SubscriptionRun;
use App\Service\Accounting\Template\StandardTemplates;
use App\Service\Analytics\AnalyticStructure;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\Chunk\CompanyChunk;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Format\Chunk\PayrollChunk;
use App\Service\Dossier\Build\Format\Chunk\ScenarioChunk;
use App\Service\Dossier\Build\Validation\BuildBase;
use App\Service\Dossier\Build\Validation\BuildPreview;
use App\Service\Dossier\Build\Validation\BuildRehearsal;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\Dossier\Exercises;
use App\Service\Dossier\Library\TemplateCardDraft;
use App\Service\Dossier\Library\TemplateCards;
use App\Service\Inventory\ArticleSheet;
use App\Service\ThirdParty\ThirdPartySheet;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Installs an accepted chunk into the template of its construction, in its author's name, through the doors of the
 * screens - never an entity written by hand (conception § 17.5.2). The validator played those doors at blank: a door
 * that refuses here is a fault of Peyra, thrown as DossierBuildInstallFailed, and the runner takes the template back
 * to the chunk's step point. Nothing here computes an amount.
 *
 * `societe` (step 10.6a): the library card (TemplateCards), the exercises besides the current one - opened with the
 * template (TemplateFactory::open()) -, the accounts it adds or renames (AccountSheet), its journals (JournalSheet), the
 * standard entry templates every dossier receives (StandardTemplates, step 10.7b), its third parties (ThirdPartySheet), its articles (ArticleSheet) and its analytic structure (AnalyticStructure). Its banks
 * are an account and a journal already installed; their IBAN and authorised overdraft stay in the document, which the
 * plausibility report reads.
 *
 * `ouverture` (step 10.6b): DossierBuildOpening.
 *
 * `scenario`: nothing, but in a prolongation (step 10.10b) the template's date moved to the one it arrives at.
 *
 * `operations` (step 10.7): the subscriptions generated up to its end, then DossierBuildOperations, with the sales' numbers the chunks installed before gave their `ref`;
 * what it numbered and the pièces it leaves to the print pass are kept on the chunk.
 *
 * `paie` (step 10.8a): DossierBuildPayroll. After an `operations` or a `paie`, the months it completes are assembled
 * (DossierBuildAssembly) and kept on the chunk.
 *
 * `missions` (step 10.9): DossierBuildMissions, each mission and its answer key replayed.
 */
final readonly class DossierBuildInstaller
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DossierContext $context,
        private TemplateCards $cards,
        private Exercises $exercises,
        private AccountRepository $accounts,
        private AccountSheet $accountSheet,
        private JournalSheet $journalSheet,
        private ThirdPartySheet $thirdPartySheet,
        private ArticleSheet $articleSheet,
        private AnalyticStructure $analyticStructure,
        private AnalyticAxisRepository $analyticAxes,
        private AssistanceLevels $assistanceLevels,
        private StandardTemplates $standardTemplates,
        private DossierBuildOpening $opening,
        private DossierBuildOperations $operations,
        private DossierBuildChunkRepository $chunks,
        private SubscriptionRun $subscriptions,
        private DossierBuildPayroll $payroll,
        private DossierBuildAssembly $assembly,
        private DossierBuildHistory $history,
        private DossierBuildMissions $missions,
        private DossierDates $dates,
    ) {
    }

    /**
     * @param BuildPreview $preview what the validator computed of the chunk, against the chunks installed before it
     *
     * @throws DossierBuildInstallFailed
     */
    public function install(Dossier $template, BuildDocument $document, BuildPreview $preview, User $by, DossierBuildChunk $received, \DateTimeImmutable $now): void
    {
        $chunk = $document->chunk;
        match (true) {
            $chunk instanceof CompanyChunk => $this->context->within($template, fn () => $this->company($template, $chunk, $by)),
            $chunk instanceof OpeningChunk => $this->context->within($template, fn () => $this->opening->install($template, $chunk, $preview, $by)),
            $chunk instanceof ScenarioChunk => $this->scenario($template, $chunk, $by, $now),
            $chunk instanceof OperationsChunk => $this->operations($template, $chunk, $preview, $by, $received, $now),
            $chunk instanceof PayrollChunk => $this->context->within($template, fn () => $this->payroll->install($template, $chunk, $by)),
            $chunk instanceof MissionsChunk => $this->missions->install($template, $chunk, $by, $received, $now),
        };
        if ($chunk instanceof OperationsChunk || $chunk instanceof PayrollChunk) {
            $this->assemble($template, $document, $by, $received, $now);
        }
    }

    /** The months this chunk completes, assembled (DossierBuildAssembly) and kept on it. */
    private function assemble(Dossier $template, BuildDocument $document, User $by, DossierBuildChunk $received, \DateTimeImmutable $now): void
    {
        $build = $received->getBuild();
        $documents = [...array_map(static fn (array $pair): BuildDocument => $pair[0], $this->history->pairs($build)), $document];
        $assembled = [];
        foreach ($this->chunks->findInstalled($build) as $installed) {
            $assembled = [...$assembled, ...$installed->getAssembled()];
        }
        $base = $build->getBase();
        $months = $this->context->within($template, fn (): array => $this->assembly->assemble($template, $documents, $assembled, $by, $now, null === $base ? null : BuildBase::fromArray($base)));
        $received->recordAssembled($months);
    }

    /**
     * The scenario writes nothing into the template: the assembly of each month reads it (step 10.8). A prolongation's
     * moves the template's date to the one it arrives at (`dossier_date`, step 10.10b), through the date's own door.
     */
    private function scenario(Dossier $template, ScenarioChunk $chunk, User $by, \DateTimeImmutable $now): void
    {
        $date = $chunk->scenario->optionalDate('dossier_date');
        if (null === $date) {
            return;
        }
        $this->context->within($template, function () use ($template, $date, $by, $now): void {
            $this->dates->move($template, $date, $by, $now);
            $this->entityManager->flush();
        });
    }

    private function operations(Dossier $template, OperationsChunk $chunk, BuildPreview $preview, User $by, DossierBuildChunk $received, \DateTimeImmutable $now): void
    {
        $refs = [];
        foreach ($this->chunks->findInstalled($received->getBuild()) as $installed) {
            $refs += $installed->getRefs();
        }
        $installed = $this->context->within($template, function () use ($template, $chunk, $preview, $by, $refs, $now): array {
            // The subscriptions' occurrences up to the chunk's end first: a settlement of the chunk may name one.
            $outcome = $this->subscriptions->generate($template, $chunk->to, $by, $now);
            if ([] !== $outcome->faults) {
                throw DossierBuildInstallFailed::door('Les abonnements', $outcome->faults);
            }

            return $this->operations->install($template, $chunk, $preview, $by, $refs);
        });
        $received->recordInstallation($installed['refs'], $installed['prints'], $now);
    }

    private function company(Dossier $template, CompanyChunk $chunk, User $by): void
    {
        $card = new TemplateCardDraft();
        $card->title = $chunk->company->library['title'];
        $card->description = $chunk->company->library['description'];
        $card->level = $chunk->company->library['level']->value;
        $card->processes = array_map(static fn ($process): string => $process->value, $chunk->company->library['processes']);
        if (!$this->cards->check($card)) {
            throw DossierBuildInstallFailed::door('La fiche du modèle', $card->errors);
        }
        $this->cards->save($template, $card, $by);

        foreach ($chunk->company->exercises as $exercise) {
            if ($exercise['start'] <= $template->getDossierDate() && $template->getDossierDate() <= $exercise['end']) {
                continue;
            }
            try {
                $this->exercises->open($template, $exercise['code'], $exercise['start'], $exercise['end']);
            } catch (\InvalidArgumentException $exception) {
                throw DossierBuildInstallFailed::door('L’exercice '.$exercise['code'], [$exception->getMessage()]);
            }
        }
        $this->entityManager->flush();

        foreach ($chunk->chart->accounts as $entry) {
            $account = $this->accounts->findOneByNumber($template, $entry['number']);
            $draft = null === $account ? new AccountDraft() : AccountDraft::of($account);
            if (null === $account) {
                $draft->number = $entry['number'];
                $draft->lettrable = AccountNumber::isLettrableByDefault($entry['number']);
                $draft->collective = AccountNumber::isCollectiveByDefault($entry['number']);
            }
            $draft->label = $entry['label'];
            if (!$this->accountSheet->check($draft, $template, $account)) {
                throw DossierBuildInstallFailed::door('Le compte '.$entry['number'], $draft->errors);
            }
            null === $account ? $this->accountSheet->create($template, $draft, $by) : $this->accountSheet->update($account, $draft, $by);
            $this->entityManager->flush();
        }

        foreach ($chunk->chart->journals as $entry) {
            $draft = new JournalDraft();
            $draft->code = $entry['code'];
            $draft->label = $entry['label'];
            $draft->type = $entry['type']->value;
            $draft->counterpart = $entry['counterpart'] ?? '';
            $fields = $this->journalSheet->check($draft, $template) ?? throw DossierBuildInstallFailed::door('Le journal '.$entry['code'], $draft->errors);
            $this->journalSheet->create($template, $draft, $fields, $by);
            $this->entityManager->flush();
        }
        // The entry templates every dossier receives (constitution, capital, allocation of the result), once its journals are there.
        try {
            $this->standardTemplates->install($template, $by);
        } catch (\LogicException $missing) {
            throw DossierBuildInstallFailed::door('Les modèles d’écriture standard', [$missing->getMessage()]);
        }

        foreach ($chunk->thirdParties->drafts as $draft) {
            $draft = BuildRehearsal::withDefaultCollective($draft);
            $fields = $this->thirdPartySheet->check($draft, $template) ?? throw DossierBuildInstallFailed::door('Le tiers '.$draft->code, $draft->errors);
            $this->thirdPartySheet->create($template, $draft, $fields, $by);
            $this->entityManager->flush();
        }

        foreach ($chunk->articles as $draft) {
            $draft = clone $draft;
            $fields = $this->articleSheet->check($draft, $template) ?? throw DossierBuildInstallFailed::door('L’article '.$draft->code, $draft->errors);
            $this->articleSheet->create($template, $fields, $by);
            $this->entityManager->flush();
        }

        if (null !== $chunk->analytics) {
            $this->analytics($template, $chunk, $by);
        }
    }

    private function analytics(Dossier $template, CompanyChunk $chunk, User $by): void
    {
        $analytics = $chunk->analytics ?? throw new \LogicException('An analytic structure.');
        $fail = static fn (string $what, array $errors) => [] === $errors ? null : throw DossierBuildInstallFailed::door($what, $errors);
        $level = $this->assistanceLevels->for($template);
        foreach ($analytics->axes as $axis) {
            $fail('L’axe '.$axis['code'], $this->analyticStructure->createAxis($template, $axis['code'], $axis['label'], $by));
            $created = $this->analyticAxes->findOneBy(['dossier' => $template, 'code' => $axis['code']]) ?? throw new \LogicException('The axis was created.');
            foreach ($axis['sections'] as $section) {
                $fail('La section '.$section['code'], $this->analyticStructure->createSection($created, $section['code'], $section['label'], $by));
            }
        }
        foreach ($analytics->keys as $key) {
            $fail('La clé '.$key['code'], $this->analyticStructure->saveKey($template, null, $key['code'], $key['label'], $key['spec'], $level, $by)['errors']);
        }
        foreach ($analytics->accounts as $setting) {
            $account = $this->accounts->findOneByNumber($template, $setting['account']) ?? throw DossierBuildInstallFailed::door('La ventilation du compte '.$setting['account'], ['le compte n’est pas dans le plan.']);
            $fail('La ventilation du compte '.$setting['account'], $this->analyticStructure->saveAccountSetting($account, $setting['spec'], $setting['nonIncorporable'], $level, $by)['errors']);
        }
    }
}
