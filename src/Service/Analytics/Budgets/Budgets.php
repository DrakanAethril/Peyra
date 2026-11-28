<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Entity\Analytics\Budget;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Analytics\ForecastBasis;
use App\Enum\Audit\AuditAction;
use App\Repository\Inventory\ArticleRepository;
use App\Service\Analytics\Costs\CostQuantities;
use App\Service\Audit\AuditTrail;
use App\Service\Shared\DateValue;
use App\Service\Shared\DecimalParseError;
use App\Service\Shared\DecimalParser;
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

    private function done(Dossier $dossier, User|string $actor, string $summary): void
    {
        $this->auditTrail->inDossier($dossier, AuditAction::BudgetChanged, $actor, $summary, ['dossier' => $dossier->getId()]);
        $this->entityManager->flush();
    }
}
