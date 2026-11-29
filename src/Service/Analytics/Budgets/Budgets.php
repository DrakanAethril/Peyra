<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Entity\Analytics\Budget;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Analytics\BudgetCashLine;
use App\Enum\Analytics\ForecastBasis;
use App\Enum\Audit\AuditAction;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Repository\Inventory\ArticleRepository;
use App\Service\Analytics\Costs\CostQuantities;
use App\Service\Audit\AuditTrail;
use App\Service\Shared\DateValue;
use App\Service\Shared\DecimalParseError;
use App\Service\Shared\DecimalParser;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the budgets (lot 5, step 5.3): create one, save its hypotheses - every field
 * checked, nothing saved while one is wrong -, save the figures a student typed at « Aucun filet »,
 * delete one. Each gesture goes to the dossier's trail. What a budget's tables say is
 * BudgetReader's, SalesForecast's and BudgetPlan's, worked out again at each display.
 */
final readonly class Budgets
{
    public const int MAX_OBSERVATIONS = 120;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ArticleRepository $articles,
        private AuditTrail $auditTrail,
        private AnalyticSectionRepository $sections,
    ) {
    }

    /** @return array{budget: ?Budget, errors: array<string, string>} */
    public function create(Dossier $dossier, string $label, string $firstMonth, string $months, User|string $actor): array
    {
        $errors = [];
        $label = $this->label($label, $errors);
        $month = $this->month($firstMonth, $errors);
        $count = $this->count($months, $errors);
        if ([] !== $errors || null === $month || null === $count) {
            return ['budget' => null, 'errors' => $errors];
        }
        $budget = new Budget($dossier, $label, $month, $count);
        $this->entityManager->persist($budget);
        $this->done($dossier, $actor, \sprintf('Budget « %s » créé', $label));

        return ['budget' => $budget, 'errors' => []];
    }

    /**
     * The budget's description and its sales forecast (step 1).
     *
     * @param array{label: string, firstMonth: string, months: string, comment: string}                         $fields
     * @param array{firstYear: string, seasons: string, basis: string, observations: string, horizon: string} $forecast
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function saveForecast(Budget $budget, array $fields, array $forecast, User|string $actor): array
    {
        $errors = [];
        $label = $this->label($fields['label'], $errors);
        $month = $this->month($fields['firstMonth'], $errors);
        $count = $this->count($fields['months'], $errors);
        $comment = $this->comment($fields['comment'], $errors);
        $firstYear = trim($forecast['firstYear']);
        if (1 !== preg_match('/^(19|20)\d{2}$/', $firstYear)) {
            $errors['forecast.firstYear'] = 'Saisissez l’année de la première observation, par exemple 2023.';
        }
        $seasons = (int) $forecast['seasons'];
        if (!\in_array($seasons, SalesForecast::SEASONS, true)) {
            $errors['forecast.seasons'] = 'Choisissez le nombre de saisons par an.';
        }
        $basis = ForecastBasis::tryFrom($forecast['basis']);
        if (null === $basis) {
            $errors['forecast.basis'] = 'Choisissez la base des coefficients saisonniers.';
        }
        $horizon = trim($forecast['horizon']);
        if (1 !== preg_match('/^\d{1,2}$/', $horizon) || (int) $horizon < 1 || (int) $horizon > 24) {
            $errors['forecast.horizon'] = 'Prévoyez de 1 à 24 périodes.';
        }
        $observations = [];
        foreach (preg_split('/[;\r\n]+/', $forecast['observations'], -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $index => $text) {
            if ('' === trim($text)) {
                continue;
            }
            try {
                $value = DecimalParser::parse($text);
                if ($value->isNegative()) {
                    $errors['forecast.observations'] = \sprintf('L’observation n° %d est négative : des ventes ne le sont pas.', $index + 1);
                }
                $observations[] = (string) $value->strippedOfTrailingZeros();
            } catch (DecimalParseError $error) {
                $errors['forecast.observations'] = \sprintf('Observation n° %d : %s', $index + 1, $error->getMessage());
            }
        }
        if (\count($observations) > self::MAX_OBSERVATIONS) {
            $errors['forecast.observations'] = \sprintf('%d observations au plus.', self::MAX_OBSERVATIONS);
        }
        if ([] !== $errors || null === $month || null === $count || null === $basis) {
            return $errors;
        }
        $budget->describe($label, $month, $count, $comment);
        $budget->setForecast(['firstYear' => (int) $firstYear, 'seasons' => $seasons, 'basis' => $basis->value, 'observations' => $observations, 'horizon' => (int) $horizon]);
        $this->done($budget->getDossier(), $actor, \sprintf('Prévision des ventes du budget « %s » enregistrée', $label));

        return [];
    }

    /**
     * The products (step 2): each row `{article, price (cents), initial, materials, s0…s11 (sold),
     * f0…f11 (final stock)}`; an empty article is skipped.
     *
     * @param list<array<string, string>> $rows
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function saveProducts(Budget $budget, array $rows, string $comment, User|string $actor): array
    {
        $errors = [];
        $comment = $this->comment($comment, $errors);
        $dossier = $budget->getDossier();
        $saved = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            $code = mb_strtoupper(trim($row['article'] ?? ''));
            if ('' === $code) {
                continue;
            }
            $at = 'product.'.$index.'.';
            $this->article($dossier, $code, $seen, $at, $errors);
            $price = $this->cents($row['price'] ?? '', $at.'price', 'Saisissez le prix de vente unitaire hors taxes.', true, $errors);
            $initial = $this->quantity($row['initial'] ?? '', $at.'initial', 'Le stock initial', $errors);
            $materials = CostQuantities::parse($row['materials'] ?? '');
            if (null !== $materials['error']) {
                $errors[$at.'materials'] = $materials['error'];
            }
            foreach ($materials['values'] as $material) {
                if (null === $this->articles->findOneByCode($dossier, $material['code'])) {
                    $errors[$at.'materials'] = \sprintf('%s n’est pas un article du dossier.', $material['code']);
                }
            }
            $sales = [];
            $finals = [];
            for ($m = 0; $m < $budget->getMonths(); ++$m) {
                $sales[] = $this->quantity($row['s'.$m] ?? '', $at.'s'.$m, 'La quantité vendue', $errors);
                $finals[] = $this->quantity($row['f'.$m] ?? '', $at.'f'.$m, 'Le stock final', $errors);
            }
            $saved[] = ['article' => $code, 'price' => $price, 'initial' => $initial, 'materials' => CostQuantities::text($row['materials'] ?? ''), 'sales' => $sales, 'finals' => $finals];
        }
        if ([] !== $errors) {
            return $errors;
        }
        $budget->setProducts($saved);
        $this->keepComment($budget, $comment);
        $this->done($dossier, $actor, \sprintf('Ventes et production du budget « %s » enregistrées', $budget->getLabel()));

        return [];
    }

    /**
     * The materials whose supply is planned (step 3): each row `{article, price, initial, safety,
     * delay, orderCost, rate, quantity}`; an empty article is skipped.
     *
     * @param list<array<string, string>> $rows
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function saveMaterials(Budget $budget, array $rows, string $comment, User|string $actor): array
    {
        $errors = [];
        $comment = $this->comment($comment, $errors);
        $dossier = $budget->getDossier();
        $saved = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            $code = mb_strtoupper(trim($row['article'] ?? ''));
            if ('' === $code) {
                continue;
            }
            $at = 'material.'.$index.'.';
            $this->article($dossier, $code, $seen, $at, $errors);
            $delay = trim($row['delay'] ?? '');
            if ('' !== $delay && (1 !== preg_match('/^\d{1,3}$/', $delay) || (int) $delay > 365)) {
                $errors[$at.'delay'] = 'Le délai de livraison est un nombre de jours, de 0 à 365.';
            }
            $rate = $this->quantity($row['rate'] ?? '', $at.'rate', 'Le taux de possession', $errors);
            if (BigDecimal::of($rate)->isGreaterThan(100)) {
                $errors[$at.'rate'] = 'Le taux de possession est un pourcentage de 0 à 100.';
            }
            $quantity = trim($row['quantity'] ?? '');
            if ('' !== $quantity) {
                $quantity = $this->quantity($quantity, $at.'quantity', 'La quantité commandée', $errors);
                if (!isset($errors[$at.'quantity']) && !BigDecimal::of($quantity)->isPositive()) {
                    $errors[$at.'quantity'] = 'La quantité commandée est positive ; laissez-la vide pour celle du modèle de Wilson.';
                }
            }
            $saved[] = [
                'article' => $code,
                'price' => $this->cents($row['price'] ?? '', $at.'price', 'Saisissez le prix d’achat unitaire.', true, $errors),
                'initial' => $this->quantity($row['initial'] ?? '', $at.'initial', 'Le stock initial', $errors),
                'safety' => $this->quantity($row['safety'] ?? '', $at.'safety', 'Le stock de sécurité', $errors),
                'delay' => (int) $delay,
                'orderCost' => $this->cents($row['orderCost'] ?? '', $at.'orderCost', 'Le coût de passation d’une commande est un montant positif ou nul.', false, $errors),
                'rate' => $rate,
                'quantity' => $quantity,
            ];
        }
        if ([] !== $errors) {
            return $errors;
        }
        $budget->setMaterials($saved);
        $this->keepComment($budget, $comment);
        $this->done($dossier, $actor, \sprintf('Approvisionnements du budget « %s » enregistrés', $budget->getLabel()));

        return [];
    }

    /**
     * The cash step's hypotheses (step 5.3b): `fields` the VAT rate and the terms (`vatRate`,
     * `collection0`…`2`, `payment0`…`2`, percents), `opening` the opening balance sheet in cents by
     * OpeningBalance field, `lines` the monthly amounts in cents keyed `<line>.<month>`, `investments`
     * rows `{label, date, amount, years}` (an empty label is skipped).
     *
     * @param array<string, string>       $fields
     * @param array<string, string>       $opening
     * @param array<string, string>       $lines
     * @param list<array<string, string>> $investments
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function saveCash(Budget $budget, array $fields, array $opening, array $lines, array $investments, string $comment, User|string $actor): array
    {
        $errors = [];
        $comment = $this->comment($comment, $errors);
        $vatRate = $this->percent($fields['vatRate'] ?? '', 'vatRate', 'Le taux de TVA', $errors);
        $terms = [];
        foreach (['collection' => 'Les délais d’encaissement des ventes', 'payment' => 'Les délais de paiement des achats'] as $kind => $what) {
            $terms[$kind] = [];
            for ($k = 0; $k < 3; ++$k) {
                $terms[$kind][] = $this->percent($fields[$kind.$k] ?? '', $kind, $what, $errors);
            }
            if (!isset($errors[$kind]) && 0 !== BigDecimal::sum(BigDecimal::zero(), ...array_map(static fn (string $p): BigDecimal => BigDecimal::of($p), $terms[$kind]))->compareTo(100)) {
                $errors[$kind] = $what.' font 100 % à eux trois.';
            }
        }
        $balance = [];
        foreach (OpeningBalance::FIELDS as $field) {
            $balance[$field] = $this->signedCents($opening[$field] ?? '', 'opening.'.$field, $errors);
        }
        $assets = $balance['fixedAssets'] + $balance['stocks'] + $balance['receivables'] + $balance['otherAssets'] + $balance['cash'];
        $liabilities = $balance['equity'] + $balance['loans'] + $balance['payables'] + $balance['liabilities'];
        if (!isset($errors['opening']) && $assets !== $liabilities) {
            $errors['opening'] = \sprintf('Le bilan d’ouverture ne s’équilibre pas : actif %s, passif %s.', FrenchFormat::amount(Money::cents($assets)), FrenchFormat::amount(Money::cents($liabilities)));
        }
        $monthly = [];
        foreach (BudgetCashLine::cases() as $line) {
            $monthly[$line->value] = [];
            for ($m = 0; $m < $budget->getMonths(); ++$m) {
                $monthly[$line->value][] = $this->cents($lines[$line->value.'.'.$m] ?? '', 'line.'.$line->value, $line->label().' : un montant positif ou nul par mois.', false, $errors);
            }
        }
        foreach ([BudgetCashLine::Receivables->value => 'receivables', BudgetCashLine::Payables->value => 'payables', BudgetCashLine::Liabilities->value => 'liabilities'] as $line => $field) {
            if (!isset($errors['line.'.$line]) && array_sum($monthly[$line]) > $balance[$field]) {
                $errors['line.'.$line] = \sprintf('L’échéancier dépasse le poste du bilan d’ouverture (%s).', FrenchFormat::amount(Money::cents($balance[$field])));
            }
        }
        $saved = [];
        foreach ($investments as $index => $row) {
            $label = trim($row['label'] ?? '');
            if ('' === $label) {
                continue;
            }
            $at = 'investment.'.$index.'.';
            if (mb_strlen($label) > 80) {
                $errors[$at.'label'] = 'Le libellé fait 80 caractères au plus.';
            }
            $date = DateValue::parse($row['date'] ?? '');
            if (null === $date || $date < $budget->getFirstMonth() || $date > $budget->getLastDay()) {
                $errors[$at.'date'] = 'Saisissez une date d’acquisition comprise dans le budget.';
            }
            $years = trim($row['years'] ?? '');
            if (1 !== preg_match('/^\d{1,2}$/', $years) || (int) $years < 1 || (int) $years > 50) {
                $errors[$at.'years'] = 'La durée d’amortissement est un nombre d’années, de 1 à 50.';
            }
            $amount = $this->cents($row['amount'] ?? '', $at.'amount', 'Saisissez le montant HT de l’investissement.', true, $errors);
            if (0 === $amount && !isset($errors[$at.'amount'])) {
                $errors[$at.'amount'] = 'Saisissez le montant HT de l’investissement.';
            }
            $saved[] = ['label' => $label, 'date' => null === $date ? '' : $date->format('Y-m-d'), 'amount' => $amount, 'years' => (int) $years];
        }
        if ([] !== $errors) {
            return $errors;
        }
        $finance = $budget->getFinance();
        $budget->setFinance(['vatRate' => $vatRate, 'collection' => $terms['collection'], 'payment' => $terms['payment'], 'opening' => $balance, 'lines' => $monthly, 'investments' => $saved, 'unitCosts' => $finance['unitCosts'], 'taxRate' => $finance['taxRate']]);
        $this->keepComment($budget, $comment);
        $this->done($budget->getDossier(), $actor, \sprintf('Trésorerie du budget « %s » enregistrée', $budget->getLabel()));

        return [];
    }

    /**
     * The forecast statements' hypotheses (step 5.3b): each product's unit cost in cents, by article,
     * and the income tax rate.
     *
     * @param array<string, string> $unitCosts
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function saveStatements(Budget $budget, array $unitCosts, string $taxRate, string $comment, User|string $actor): array
    {
        $errors = [];
        $comment = $this->comment($comment, $errors);
        $rate = $this->percent($taxRate, 'taxRate', 'Le taux de l’impôt sur les bénéfices', $errors);
        $costs = [];
        foreach ($budget->getProducts() as $product) {
            $costs[] = ['article' => $product['article'], 'cost' => $this->cents($unitCosts[$product['article']] ?? '', 'cost.'.$product['article'], 'Le coût unitaire est un montant positif ou nul.', false, $errors)];
        }
        if ([] !== $errors) {
            return $errors;
        }
        $finance = $budget->getFinance();
        $finance['unitCosts'] = $costs;
        $finance['taxRate'] = $rate;
        $budget->setFinance($finance);
        $this->keepComment($budget, $comment);
        $this->done($budget->getDossier(), $actor, \sprintf('Prévisionnels du budget « %s » enregistrés', $budget->getLabel()));

        return [];
    }

    /**
     * The variances' hypotheses (step 5.3b): the months analysed, what each product actually sold
     * (rows `{article, quantity, revenue}`, an empty article skipped), the product whose costs are
     * analysed with its actual production, and the elements of its standard cost (rows `{label,
     * kind, stdQuantity, stdPrice, actualQuantity, actualCost, fixed, normal}`, an empty label skipped).
     *
     * @param list<array<string, string>> $actuals
     * @param list<array<string, string>> $elements
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function saveVariances(Budget $budget, string $months, array $actuals, string $article, string $production, array $elements, string $comment, User|string $actor): array
    {
        $errors = [];
        $comment = $this->comment($comment, $errors);
        $months = trim($months);
        if (1 !== preg_match('/^\d{1,2}$/', $months) || (int) $months < 1 || (int) $months > $budget->getMonths()) {
            $errors['months'] = \sprintf('Analysez de 1 à %d mois.', $budget->getMonths());
        }
        $products = array_map(static fn (array $p): string => $p['article'], $budget->getProducts());
        $sold = [];
        $seen = [];
        foreach ($actuals as $index => $row) {
            $code = mb_strtoupper(trim($row['article'] ?? ''));
            if ('' === $code) {
                continue;
            }
            $at = 'actual.'.$index.'.';
            if (!\in_array($code, $products, true) || isset($seen['#'.$code])) {
                $errors[$at.'article'] = \sprintf('%s n’est pas un produit du budget, ou il est déjà nommé.', $code);
            }
            $seen['#'.$code] = true;
            $sold[] = ['article' => $code, 'quantity' => $this->quantity($row['quantity'] ?? '', $at.'quantity', 'La quantité vendue', $errors), 'revenue' => $this->cents($row['revenue'] ?? '', $at.'revenue', 'Le chiffre d’affaires réalisé est un montant positif ou nul.', false, $errors)];
        }
        $article = mb_strtoupper(trim($article));
        $made = $this->quantity($production, 'production', 'La production réelle', $errors);
        $kept = [];
        foreach ($elements as $index => $row) {
            $label = trim($row['label'] ?? '');
            if ('' === $label) {
                continue;
            }
            $at = 'element.'.$index.'.';
            if (mb_strlen($label) > 80) {
                $errors[$at.'label'] = 'Le libellé fait 80 caractères au plus.';
            }
            $kind = 'centre' === ($row['kind'] ?? '') ? 'centre' : 'direct';
            $normal = $this->quantity($row['normal'] ?? '', $at.'normal', 'L’activité normale', $errors);
            if ('centre' === $kind && !isset($errors[$at.'normal']) && !BigDecimal::of($normal)->isPositive()) {
                $errors[$at.'normal'] = 'Un centre demande son activité normale.';
            }
            $kept[] = [
                'label' => $label,
                'kind' => $kind,
                'stdQuantity' => $this->quantity($row['stdQuantity'] ?? '', $at.'stdQuantity', 'La quantité préétablie', $errors),
                'stdPrice' => $this->cents($row['stdPrice'] ?? '', $at.'stdPrice', 'Saisissez le coût préétabli d’une unité.', true, $errors),
                'actualQuantity' => $this->quantity($row['actualQuantity'] ?? '', $at.'actualQuantity', 'La quantité réelle', $errors),
                'actualCost' => $this->cents($row['actualCost'] ?? '', $at.'actualCost', 'Le coût réel est un montant positif ou nul.', false, $errors),
                'fixed' => 'centre' === $kind ? $this->cents($row['fixed'] ?? '', $at.'fixed', 'Les charges fixes sont un montant positif ou nul.', false, $errors) : 0,
                'normal' => 'centre' === $kind ? $normal : '0',
            ];
        }
        if ([] !== $kept && '' === $article) {
            $errors['article'] = 'Nommez le produit dont les coûts sont analysés.';
        }
        if ([] !== $errors) {
            return $errors;
        }
        $budget->setVariances(['months' => (int) $months, 'actuals' => $sold, 'article' => $article, 'production' => $made, 'elements' => $kept]);
        $this->keepComment($budget, $comment);
        $this->done($budget->getDossier(), $actor, \sprintf('Écarts du budget « %s » enregistrés', $budget->getLabel()));

        return [];
    }

    /**
     * The analytic section each product's actual sales are read on (step 5.3b), by article; empty
     * for none.
     *
     * @param array<string, string> $sections
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function saveTracking(Budget $budget, array $sections, string $comment, User|string $actor): array
    {
        $errors = [];
        $comment = $this->comment($comment, $errors);
        $kept = [];
        foreach ($budget->getProducts() as $product) {
            $code = mb_strtoupper(trim($sections[$product['article']] ?? ''));
            if ('' === $code) {
                continue;
            }
            if (null === $this->sections->findOneBy(['code' => $code])) {
                $errors['section.'.$product['article']] = \sprintf('%s n’est pas une section analytique du dossier.', $code);
            }
            $kept[] = ['article' => $product['article'], 'section' => $code];
        }
        if ([] !== $errors) {
            return $errors;
        }
        $budget->setTracking($kept);
        $this->keepComment($budget, $comment);
        $this->done($budget->getDossier(), $actor, \sprintf('Suivi du réalisé du budget « %s » enregistré', $budget->getLabel()));

        return [];
    }

    /**
     * The figures a student typed (« Aucun filet »), by cell; a cell left empty is forgotten, and a
     * cell the budget no longer has is not kept.
     *
     * @param array<string, ?int> $answers by cell id, cents or hundredths
     * @param list<string>        $cells   the budget's cells now
     */
    public function saveAnswers(Budget $budget, array $answers, array $cells, User|string $actor): void
    {
        $kept = [];
        foreach ($cells as $cell) {
            $value = $answers[$cell] ?? null;
            if (null !== $value) {
                $kept[$cell] = $value;
            }
        }
        $budget->setAnswers($kept);
        $this->done($budget->getDossier(), $actor, \sprintf('Tableaux du budget « %s » enregistrés', $budget->getLabel()));
    }

    public function delete(Budget $budget, User|string $actor): void
    {
        $dossier = $budget->getDossier();
        $label = $budget->getLabel();
        $this->entityManager->remove($budget);
        $this->done($dossier, $actor, \sprintf('Budget « %s » supprimé', $label));
    }

    /** @param array<string, string> $errors */
    private function label(string $label, array &$errors): string
    {
        $label = trim($label);
        if ('' === $label || mb_strlen($label) > 80) {
            $errors['label'] = 'Donnez un nom au budget, 80 caractères au plus.';
        }

        return $label;
    }

    /**
     * The first month: « 2027-01 », or a day of it (the date field's « 2027-01-01 »); the budget
     * starts on the month's first day.
     *
     * @param array<string, string> $errors
     */
    private function month(string $text, array &$errors): ?\DateTimeImmutable
    {
        $text = trim($text);
        $day = DateValue::parse($text);
        if (null !== $day) {
            return $day->modify('first day of this month');
        }
        if (1 === preg_match('/^(\d{4})-(\d{2})$/', $text, $match) && (int) $match[2] >= 1 && (int) $match[2] <= 12) {
            return new \DateTimeImmutable($match[1].'-'.$match[2].'-01');
        }
        $errors['firstMonth'] = 'Saisissez le premier mois du budget.';

        return null;
    }

    /** @param array<string, string> $errors */
    private function count(string $text, array &$errors): ?int
    {
        $text = trim($text);
        if (1 !== preg_match('/^\d{1,2}$/', $text) || (int) $text < 1 || (int) $text > 12) {
            $errors['months'] = 'Un budget couvre de 1 à 12 mois.';

            return null;
        }

        return (int) $text;
    }

    /** @param array<string, string> $errors */
    private function comment(string $comment, array &$errors): string
    {
        $comment = trim($comment);
        if (mb_strlen($comment) > 10000) {
            $errors['comment'] = 'Le commentaire fait 10 000 caractères au plus.';
        }

        return $comment;
    }

    private function keepComment(Budget $budget, string $comment): void
    {
        $budget->describe($budget->getLabel(), $budget->getFirstMonth(), $budget->getMonths(), $comment);
    }

    /**
     * @param array<string, bool>   $seen
     * @param array<string, string> $errors
     */
    private function article(Dossier $dossier, string $code, array &$seen, string $at, array &$errors): void
    {
        if (null === $this->articles->findOneByCode($dossier, $code)) {
            $errors[$at.'article'] = \sprintf('%s n’est pas un article du dossier.', $code);
        } elseif (isset($seen['#'.$code])) {
            $errors[$at.'article'] = \sprintf('%s est déjà nommé plus haut.', $code);
        }
        $seen['#'.$code] = true;
    }

    /** @param array<string, string> $errors */
    private function cents(string $typed, string $field, string $sentence, bool $required, array &$errors): int
    {
        $typed = trim($typed);
        if ('' === $typed && !$required) {
            return 0;
        }
        if (1 !== preg_match('/^\d{1,15}$/', $typed)) {
            $errors[$field] = $sentence;

            return 0;
        }

        return (int) $typed;
    }

    /**
     * A quantity (or a rate, « 12 % » read as 12) positive or nil, empty for 0, kept as its decimal text.
     *
     * @param array<string, string> $errors
     */
    private function quantity(string $typed, string $field, string $what, array &$errors): string
    {
        $typed = trim($typed);
        if ('' === $typed) {
            return '0';
        }
        try {
            $number = DecimalParser::parse($typed);
            if ($number->isNegative()) {
                $errors[$field] = $what.' n’est pas négatif.';
            }

            return (string) $number->strippedOfTrailingZeros();
        } catch (DecimalParseError $error) {
            $errors[$field] = $what.' : '.$error->getMessage();

            return '0';
        }
    }

    /**
     * A percent from 0 to 100, kept as its decimal text; empty is 0.
     *
     * @param array<string, string> $errors
     */
    private function percent(string $typed, string $field, string $what, array &$errors): string
    {
        $value = $this->quantity($typed, $field, $what, $errors);
        if (!isset($errors[$field]) && BigDecimal::of($value)->isGreaterThan(100)) {
            $errors[$field] = $what.' : un pourcentage de 0 à 100.';
        }

        return $value;
    }

    /**
     * An amount in cents that may be negative (an opening heading); empty is 0.
     *
     * @param array<string, string> $errors
     */
    private function signedCents(string $typed, string $field, array &$errors): int
    {
        $typed = trim($typed);
        if ('' === $typed) {
            return 0;
        }
        if (1 !== preg_match('/^-?\d{1,15}$/', $typed)) {
            $errors[$field] = 'Saisissez un montant.';
            $errors['opening'] ??= 'Un poste du bilan d’ouverture n’est pas un montant.';

            return 0;
        }

        return (int) $typed;
    }

    private function done(Dossier $dossier, User|string $actor, string $summary): void
    {
        $this->auditTrail->inDossier($dossier, AuditAction::BudgetChanged, $actor, $summary, ['dossier' => $dossier->getId()]);
        $this->entityManager->flush();
    }
}
