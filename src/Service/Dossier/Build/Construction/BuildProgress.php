<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Dossier\DossierBuildState;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Dossier\Build\Validation\BuildIndex;
use App\Service\Dossier\Build\Validation\BuildOrderRules;
use App\Service\Shared\Money;

/**
 * What the page of a construction reads (conception § 17.6, step 10.14): its chunks with the model's notes and the
 * connection each came through, what Peyra waits for next, and what Peyra computed month by month - the same facts the
 * plausibility report and `dossier_get` read, so the teacher sees what Claude is told. While a chunk installs, a chunk
 * prints or the check runs, the page asks again every two seconds: the figures (a replay of every installed chunk) are
 * then left out and come with the answer that finds the construction at rest.
 *
 * @phpstan-type Month array{month: string, assembled: bool, revenue: ?Money, purchases: ?Money, grossPay: ?Money, vat: ?Money, cash: array<string, Money>, target: ?array{revenue: Money, purchases: Money, payroll: ?Money}}
 * @phpstan-type Row array{chunk: DossierBuildChunk, notes: ?string, origin: string, canRewind: bool, unprinted: list<string>}
 */
final readonly class BuildProgress
{
    public function __construct(
        private DossierBuildChunkRepository $chunks,
        private DossierBuildHistory $history,
        private BuildMonthVat $vat,
        private DossierBuildPrinting $printing,
    ) {
    }

    /**
     * @return array{rows: list<Row>, pending: bool, installing: bool, awaited: list<array{chunk: string, text: string}>, months: list<Month>, provisionalResult: ?Money, stockCorrected: bool, stockUnknown: ?string, resultTarget: ?Money, resultTargetToDate: ?Money, resultMonths: ?int, exerciseMonths: ?int, cashIsFinal: bool, figures: bool}
     */
    public function of(DossierBuild $build): array
    {
        $rows = [];
        $installing = false;
        $assembled = [];
        foreach ($this->chunks->findByBuild($build) as $chunk) {
            $installing = $installing || DossierBuildChunkState::Installing === $chunk->getState();
            if (DossierBuildChunkState::Installed === $chunk->getState()) {
                $assembled = [...$assembled, ...$chunk->getAssembled()];
            }
            $rows[] = [
                'chunk' => $chunk,
                'notes' => self::notesOf($chunk),
                'origin' => null === $chunk->getConnectionId() ? 'À l’écran' : 'Claude, connexion n° '.$chunk->getConnectionId(),
                'canRewind' => DossierBuildState::Building === $build->getState() && DossierBuildChunkState::Installed === $chunk->getState() && BuildChunkKind::Company !== $chunk->getKind(),
                'unprinted' => $chunk->isPrintStopped() ? $this->printing->waiting($chunk) : [],
            ];
        }
        $pending = $installing || DossierBuildState::Checking === $build->getState() || null !== $this->chunks->findPrinting($build);
        $view = ['rows' => $rows, 'pending' => $pending, 'installing' => $installing, 'awaited' => [], 'months' => [], 'provisionalResult' => null, 'stockCorrected' => false, 'stockUnknown' => null, 'resultTarget' => null, 'resultTargetToDate' => null, 'resultMonths' => null, 'exerciseMonths' => null, 'cashIsFinal' => false, 'figures' => !$pending];
        if ($pending) {
            return $view;
        }
        if (DossierBuildState::Building === $build->getState()) {
            $references = $this->history->references($build);
            foreach (BuildOrderRules::awaited(BuildIndex::of($references->accepted, $references)) as $kind => $sentence) {
                $view['awaited'][] = ['chunk' => (string) $kind, 'text' => $sentence];
            }
        }
        $facts = $this->history->facts($build);
        $template = $build->getTemplate();
        $months = array_values(array_unique([...$assembled, ...$facts->coveredMonths]));
        sort($months);
        foreach ($months as $month) {
            $isAssembled = \in_array($month, $assembled, true);
            $from = new \DateTimeImmutable($month.'-01');
            $to = $from->modify('last day of this month');
            $vat = null;
            if ($isAssembled && $to <= $template->getDossierDate()) {
                $figures = $this->vat->of($template, $from, $to);
                $vat = $figures['collected']->minus($figures['deductible']);
            }
            $target = $facts->targets[$month] ?? null;
            $cash = [];
            foreach ($facts->cash[$month] ?? [] as $account => $balance) {
                $cash[(string) $account] = $balance;
            }
            $view['months'][] = [
                'month' => $month,
                'assembled' => $isAssembled,
                'revenue' => $facts->revenue[$month] ?? null,
                'purchases' => $facts->purchases[$month] ?? null,
                'grossPay' => $facts->payroll[$month] ?? null,
                'vat' => $vat,
                'cash' => $cash,
                'target' => null === $target ? null : ['revenue' => $target['revenue'], 'purchases' => $target['purchases'], 'payroll' => $target['payroll']],
            ];
        }
        // Corrected by the variation of stock when Peyra knows it, as the report reads it (step 10.Q); as the ledger says otherwise.
        $corrected = $facts->resultToDate();
        $view['provisionalResult'] = $corrected ?? $facts->provisionalResult;
        $view['stockCorrected'] = null !== $corrected && null !== $facts->provisionalResult && !$corrected->equals($facts->provisionalResult);
        $view['stockUnknown'] = null === $facts->provisionalResult ? null : $facts->stockUnknown();
        $view['resultTarget'] = $facts->resultTarget;
        $view['resultTargetToDate'] = $facts->resultTargetToDate();
        $view['resultMonths'] = $facts->resultMonths;
        $view['exerciseMonths'] = $facts->exerciseMonths;
        $view['cashIsFinal'] = $facts->cashIsFinal;

        return $view;
    }

    /** The model's `notes` of the chunk it sent (what it supposed or chose), read back from the document kept. */
    private static function notesOf(DossierBuildChunk $chunk): ?string
    {
        try {
            $document = json_decode($chunk->getJson(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        $notes = \is_array($document) ? ($document['notes'] ?? null) : null;

        return \is_string($notes) && '' !== trim($notes) ? trim($notes) : null;
    }
}
