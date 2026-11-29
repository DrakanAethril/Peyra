<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Doctrine\ReferenceMemo;
use App\Entity\Accounting\Account;
use App\Entity\Analytics\AnalyticSection;
use App\Entity\Dossier\Dossier;
use App\Repository\Analytics\AnalyticAccountSettingRepository;
use App\Repository\Analytics\AnalyticKeyRepository;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryFields;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The ventilation of an entry's lines (lot 5, step 5.1), read for the Ledger and for the grid's
 * check: each line's Analytique cell - or its account's ventilation by default - read by
 * AnalyticCatalogue, its faults under `line.<i>.analytic`, its amounts shared out per axis by
 * AllocationSplit. The Ledger makes the rows (LedgerDoorTest); this only plans them.
 */
final readonly class AnalyticAllocations
{
    public function __construct(
        private AnalyticSectionRepository $sections,
        private AnalyticKeyRepository $keys,
        private AnalyticAccountSettingRepository $settings,
        private ReferenceMemo $memo,
    ) {
    }

    /** Read once per dossier until a flush touches the analytic plan or an account (ReferenceMemo). */
    public function catalogue(Dossier $dossier): AnalyticCatalogue
    {
        return $this->memo->value('analytic-catalogue|'.$dossier->getId(), fn (): AnalyticCatalogue => $this->readCatalogue($dossier));
    }

    private function readCatalogue(Dossier $dossier): AnalyticCatalogue
    {
        $sectionAxes = [];
        foreach ($this->sections->findBy(['dossier' => $dossier]) as $section) {
            $sectionAxes[$section->getCode()] = $section->getAxis()->getCode();
        }
        $keySpecs = [];
        $defaults = [];
        $nonIncorporable = [];
        foreach ($this->keys->findBy(['dossier' => $dossier]) as $key) {
            $keySpecs[$key->getCode()] = $key->getSpec();
        }
        foreach ($this->settings->findBy(['dossier' => $dossier]) as $setting) {
            $number = '#'.$setting->getAccount()->getNumber();
            if ('' !== $setting->getSpec()) {
                $defaults[$number] = $setting->getSpec();
            }
            if ($setting->isNonIncorporable()) {
                $nonIncorporable[$number] = true;
            }
        }

        return new AnalyticCatalogue($sectionAxes, $keySpecs, $defaults, $nonIncorporable);
    }

    /**
     * The grid's reading of a draft: the faults of its Analytique cells, and the axes each line
     * leaves partly unventilated (the control of the assistance level).
     *
     * @param callable(string): ?Account        $accountOf
     * @param (callable(): AnalyticCatalogue)|null $catalogueOf the catalogue already read (a grid's), else read here
     *
     * @return array{errors: array<string, string>, partial: array<int, array<string, BigDecimal>>}
     */
    public function review(Dossier $dossier, EntryDraft $draft, callable $accountOf, ?callable $catalogueOf = null): array
    {
        $catalogue = null;
        $errors = [];
        $partial = [];
        foreach ($draft->lines as $index => $line) {
            $account = $accountOf(trim($line->account));
            if (null === $account || ('' === trim($line->analytic) && !\in_array($account->getClassDigit(), [6, 7], true))) {
                continue;
            }
            $catalogue ??= null === $catalogueOf ? $this->catalogue($dossier) : $catalogueOf();
            $read = $catalogue->lineShares($account->getNumber(), $account->getClassDigit(), $line->analytic);
            if (null !== $read->error) {
                $errors['line.'.$index.'.analytic'] = $read->error;
            } elseif ([] !== AnalyticCatalogue::partialAxes($read->shares)) {
                $partial[$index] = AnalyticCatalogue::partialAxes($read->shares);
            }
        }

        return ['errors' => $errors, 'partial' => $partial];
    }

    /**
     * The Ledger's plan: by line index, each section with its rate and amount; null when a cell
     * does not read, its faults then written in `$draft->errors`.
     *
     * @return array<int, list<array{section: AnalyticSection, rate: BigDecimal, amount: Money}>>|null by position in `$fields->lines`
     */
    public function plan(Dossier $dossier, EntryDraft $draft, EntryFields $fields): ?array
    {
        $catalogue = null;
        $plan = [];
        foreach ($fields->lines as $position => $line) {
            $text = $line->analytic;
            $index = $line->index;
            $class = $line->account->getClassDigit();
            if ('' === trim($text) && 6 !== $class && 7 !== $class) {
                continue;
            }
            $catalogue ??= $this->catalogue($dossier);
            $read = $catalogue->lineShares($line->account->getNumber(), $class, $text);
            if (null !== $read->error) {
                $draft->errors['line.'.$index.'.analytic'] = $read->error;
                continue;
            }
            if ([] === $read->shares) {
                continue;
            }
            $plan[$position] = $this->shares($dossier, $read->shares, $line->debit->isZero() ? $line->credit : $line->debit);
        }

        return [] === array_filter(array_keys($draft->errors), static fn (string $key): bool => str_ends_with($key, '.analytic')) ? $plan : null;
    }

    /**
     * @param list<AnalyticShare> $shares
     *
     * @return list<array{section: AnalyticSection, rate: BigDecimal, amount: Money}>
     */
    private function shares(Dossier $dossier, array $shares, Money $amount): array
    {
        $byAxis = [];
        foreach ($shares as $share) {
            $byAxis[$share->axis][] = $share;
        }
        $planned = [];
        foreach ($byAxis as $axisShares) {
            $amounts = AllocationSplit::split($amount, array_map(static fn (AnalyticShare $share): BigDecimal => $share->rate, $axisShares));
            foreach ($axisShares as $i => $share) {
                $code = $share->section;
                $section = $this->memo->entity(
                    'analytic-section|'.$dossier->getId().'|'.$code,
                    fn (): ?AnalyticSection => $this->sections->findOneBy(['dossier' => $dossier, 'code' => $code]),
                    static fn (AnalyticSection $known): bool => $known->getCode() === $code,
                ) ?? throw new \LogicException('A section read is in the dossier.');
                if ($amounts[$i]->isZero()) {
                    continue;
                }
                $planned[] = ['section' => $section, 'rate' => $share->rate, 'amount' => $amounts[$i]];
            }
        }

        return $planned;
    }
}
