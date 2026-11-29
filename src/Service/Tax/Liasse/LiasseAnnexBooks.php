<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Assets\FixedAssetRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Accounting\Ledger\Totals;
use App\Service\Assets\FixedAssetPostings;
use App\Service\Assets\Statement\FixedAssetStatements;
use App\Service\Closing\Inventory\InventoryLoans;
use App\Service\Closing\Statements\AccountMovement;
use App\Service\Closing\Statements\StatementsReport;
use App\Service\Shared\FrenchFormat;

/**
 * Reads what the annexed tables of an exercise's tax return are fed from (step 3.7c) and hands it to the
 * pure LiasseAnnexFeed: the register of fixed assets (FixedAssetStatements), the assets disposed of in
 * the exercise and their way out (FixedAssetPostings::disposalCalculation()), the movements of the
 * accounts from its first day up to the dossier's date or its end, brouillard included as the statements
 * the liasse reads, and the loans' capital due within a year (InventoryLoans). Runs in the dossier's
 * context.
 */
final readonly class LiasseAnnexBooks
{
    public function __construct(
        private FixedAssetStatements $statements,
        private FixedAssetRepository $assets,
        private FixedAssetPostings $postings,
        private AccountRepository $accounts,
        private LedgerReader $reader,
        private InventoryLoans $loans,
    ) {
    }

    /** @return list<LiasseDisposal> the assets disposed of in the exercise, up to the dossier's date, by code */
    public function disposals(Dossier $dossier, Exercise $exercise): array
    {
        $at = min($dossier->getDossierDate(), $exercise->getEndsOn());
        $disposals = [];
        foreach ($this->assets->findByDossier($dossier) as $asset) {
            $on = $asset->getDisposedOn();
            if (null === $on || $on < $exercise->getStartsOn() || $on > $at) {
                continue;
            }
            $calculation = $this->postings->disposalCalculation($dossier, $asset);
            if (null === $calculation) {
                continue;
            }
            $disposals[] = new LiasseDisposal(
                $asset->getCode(),
                \sprintf('%s · %s, acquisition du %s', $asset->getCode(), $asset->getLabel(), FrenchFormat::date($asset->getAcquiredOn())),
                $asset->getAccount()->getNumber(),
                $calculation->cost,
                $calculation->depreciation()->plus($calculation->derogatory),
                $calculation->price,
            );
        }
        usort($disposals, static fn (LiasseDisposal $a, LiasseDisposal $b): int => strcmp($a->code, $b->code));

        return $disposals;
    }

    /** @param list<LiasseDisposal> $disposals */
    public function feed(Dossier $dossier, Exercise $exercise, LiasseAnnexMapping $mapping, StatementsReport $report, array $disposals): LiasseAnnexFeed
    {
        $register = [];
        foreach ($this->statements->of($dossier, $exercise)->groups as $group) {
            array_push($register, ...$group->rows);
        }
        $at = min($dossier->getDossierDate(), $exercise->getEndsOn());
        $start = $exercise->getStartsOn();
        $totals = $this->reader->accountTotals($dossier, $start, $at, EntryScope::WithDrafts);
        $opening = $this->reader->openingTotals($dossier, $start, $at, EntryScope::WithDrafts);
        $movements = [];
        foreach ($this->accounts->findPlan($dossier) as $account) {
            $id = (int) $account->getId();
            if (isset($totals[$id])) {
                $open = $opening[$id] ?? Totals::zero();
                $movements[] = new AccountMovement($account->getNumber(), $open->balance(), $totals[$id]->debit->minus($open->debit), $totals[$id]->credit->minus($open->credit));
            }
        }

        return LiasseAnnexFeed::compute($mapping, $register, $disposals, $movements, $report, $this->loans->dueWithinYear($dossier, $exercise, $at));
    }
}
