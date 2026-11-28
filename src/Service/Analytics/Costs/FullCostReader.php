<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Entity\Analytics\CostStudy;
use App\Enum\Analytics\CostCentreRole;
use App\Enum\Inventory\StockValuationMethod;
use App\Repository\Analytics\AnalyticKeyRepository;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Inventory\ArticleRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Analytics\AnalyticReader;
use App\Service\Analytics\AnalyticSpec;
use App\Service\Inventory\Stock\StockReader;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * What a cost study is calculated from (lot 5, step 5.2), read from the dossier at each display:
 *
 * - the centres: every section of the study's axis, with its role (« principal · production »
 *   until one is chosen), an auxiliary's key resolved (AnalyticSpec: sections or a key's code);
 * - the primary distribution: the analytic balance of the axis over the study's period
 *   (AnalyticReader, brouillard included), its charge accounts less the direct ones, and the
 *   analytic operations (charges supplétives, differences of incorporation);
 * - each product: its article, its stock when the period opens (step 2.5), its materials
 *   at the cost their next exit would go out at on the period's last day (the stock's valuation
 *   method), else - nothing in stock - the article's purchase price, the source said.
 */
final readonly class FullCostReader
{
    public function __construct(
        private AnalyticReader $analytics,
        private AnalyticSectionRepository $sections,
        private AnalyticKeyRepository $keys,
        private ArticleRepository $articles,
        private StockReader $stocks,
        private ExerciseRepository $exercises,
    ) {
    }

    /**
     * The study calculated: its full costs, then its partial costs drawn from them (step 5.2b) -
     * each with the sentence of a refusal instead.
     *
     * @return array{result: ?FullCostResult, refusal: ?string, partial: ?PartialCostResult, partialRefusal: ?string}
     */
    public function calculate(CostStudy $study): array
    {
        try {
            $input = $this->read($study);
            $result = FullCosts::compute($input);
        } catch (CostStudyRefused $refused) {
            return ['result' => null, 'refusal' => $refused->getMessage(), 'partial' => null, 'partialRefusal' => null];
        }
        try {
            $partial = PartialCosts::compute(PartialCostInputs::build($input, $result, $study->getPartial(), $study->getPeriodStart(), $study->getPeriodEnd()));

            return ['result' => $result, 'refusal' => null, 'partial' => $partial, 'partialRefusal' => null];
        } catch (CostStudyRefused $refused) {
            return ['result' => $result, 'refusal' => null, 'partial' => null, 'partialRefusal' => $refused->getMessage()];
        }
    }

    public function read(CostStudy $study): FullCostInput
    {
        $axis = $study->getAxis();
        $dossier = $study->getDossier();
        $saved = [];
        foreach ($study->getCentres() as $centre) {
            $saved[$centre['section']] = $centre;
        }
        $sections = $this->sections->findBy(['axis' => $axis], ['code' => 'ASC']);
        $sectionAxes = [];
        foreach ($sections as $section) {
            $sectionAxes[$section->getCode()] = $axis->getCode();
        }
        $keySpecs = [];
        foreach ($this->keys->findBy(['dossier' => $dossier]) as $key) {
            $keySpecs[$key->getCode()] = $key->getSpec();
        }

        $centres = [];
        foreach ($sections as $section) {
            $code = $section->getCode();
            $entry = $saved[$code] ?? null;
            $role = CostCentreRole::tryFrom($entry['role'] ?? '') ?? CostCentreRole::Production;
            $rates = [];
            if (!$role->isPrincipal()) {
                $resolved = AnalyticSpec::resolve($entry['key'] ?? '', $sectionAxes, $keySpecs);
                if (null !== $resolved->error) {
                    throw new CostStudyRefused(\sprintf('La clé du centre %s ne se lit pas : %s', $code, $resolved->error));
                }
                foreach ($resolved->shares as $share) {
                    $rates[$share->section] = $share->rate;
                }
            }
            $quantity = $entry['quantity'] ?? '';
            $centres[] = new CostCentre($code, $section->getLabel(), $role, $rates, $entry['unit'] ?? '', '' === $quantity ? null : BigDecimal::of($quantity));
        }

        $direct = preg_split('/\s+/', $study->getDirectAccounts(), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $charges = [];
        foreach ($this->analytics->balance($axis, $study->getPeriodStart(), $study->getPeriodEnd(), EntryScope::WithDrafts) as $balance) {
            foreach ($balance->lines as $line) {
                $account = $line->account;
                if ($line->charges->isZero() || (null !== $account && (!str_starts_with($account, '6') || self::isDirect($account, $direct)))) {
                    continue;
                }
                $key = null === $account ? '~'.$line->label : '#'.$account;
                $known = $charges[$key] ?? new PrimaryCharge($account, null === $account ? $line->label : $account.' · '.$line->label, []);
                $amounts = $known->amounts;
                $amounts[$balance->section->getCode()] = ($amounts[$balance->section->getCode()] ?? Money::zero())->plus($line->charges);
                $charges[$key] = new PrimaryCharge($known->account, $known->label, $amounts);
            }
        }
        ksort($charges);

        $products = [];
        // The stock the period opens with: the evening before it - or, for a period that opens an
        // exercise, the evening of its first day, where the dossier carries its opening stock in.
        $start = $study->getPeriodStart();
        $opensExercise = $this->exercises->findAt($dossier, $start)?->getStartsOn()->format('Y-m-d') === $start->format('Y-m-d');
        $before = $opensExercise ? $start : $start->modify('-1 day');
        $openingSource = \sprintf('fiche de stock du produit au %s%s', FrenchFormat::date($before), $opensExercise ? ', stock d’ouverture de l’exercice' : '');
        $end = $study->getPeriodEnd();
        foreach ($study->getProducts() as $row) {
            $article = $this->articles->findOneByCode($dossier, $row['article']) ?? throw new CostStudyRefused(\sprintf('L’article %s n’est plus dans le dossier.', $row['article']));
            $opening = $article->isStockTracked() ? $this->stocks->card($article, $before)->closing : null;
            $materials = [];
            foreach (CostQuantities::parse($row['materials'])['values'] as $component) {
                $material = $this->articles->findOneByCode($dossier, $component['code']) ?? throw new CostStudyRefused(\sprintf('L’article %s n’est plus dans le dossier.', $component['code']));
                $cost = $material->isStockTracked() ? $this->stocks->card($material, $end)->nextExitCost : null;
                if (null !== $cost) {
                    $source = \sprintf('%s du stock au %s', match ($material->getValuationMethod()) {
                        StockValuationMethod::Fifo => 'coût du lot le plus ancien (PEPS)',
                        StockValuationMethod::PeriodicAverage => 'CMUP du mois',
                        StockValuationMethod::WeightedAverage => 'CMUP',
                    }, FrenchFormat::date($end));
                } else {
                    $cost = $material->getPurchasePrice() ?? throw new CostStudyRefused(\sprintf('%s n’a ni stock ni prix d’achat : son coût n’est pas connu.', $material->getCode()));
                    $source = 'prix d’achat de l’article (rien en stock)';
                }
                $materials[] = new CostMaterial($material->getCode(), $material->getDesignation(), $component['quantity'], $cost, $source);
            }
            $units = [];
            foreach (CostQuantities::parse($row['units'])['values'] as $unit) {
                $units[$unit['code']] = $unit['quantity'];
            }
            $products[] = new CostProduct(
                $article->getCode(),
                $article->getDesignation(),
                BigDecimal::of($row['produced']),
                BigDecimal::of($row['sold']),
                Money::cents($row['price']),
                $opening->quantity ?? BigDecimal::zero(),
                $opening->value ?? Money::zero(),
                BigDecimal::of($row['hours']),
                $materials,
                $units,
                $openingSource,
            );
        }

        return new FullCostInput($centres, array_values($charges), $study->getLabourRate(), $products);
    }

    /** @param list<string> $prefixes */
    private static function isDirect(string $account, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($account, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
