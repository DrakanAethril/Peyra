<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Entity\Dossier\Dossier;
use App\Entity\Finance\InvestmentStudy;
use App\Entity\Identity\User;
use App\Enum\Audit\AuditAction;
use App\Service\Audit\AuditTrail;
use App\Service\Shared\DecimalParseError;
use App\Service\Shared\DecimalParser;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the investment studies (lot 5, step 5.5): create one, save its project or its
 * financing - every field checked, nothing saved while one is wrong -, save the figures a student
 * typed at « Aucun filet », delete one. Each gesture goes to the dossier's trail. What a study's
 * tables say is InvestmentStudyReader's, worked out again at each display.
 */
final readonly class InvestmentStudies
{
    /** The longest project life a study takes, in years: the rows of the form. */
    public const int MAX_YEARS = 10;

    public function __construct(private EntityManagerInterface $entityManager, private AuditTrail $auditTrail)
    {
    }

    /** @return array{study: ?InvestmentStudy, errors: array<string, string>} */
    public function create(Dossier $dossier, string $label, User|string $actor): array
    {
        $errors = [];
        $label = $this->label($label, $errors);
        if ([] !== $errors) {
            return ['study' => null, 'errors' => $errors];
        }
        $study = new InvestmentStudy($dossier, $label);
        $this->entityManager->persist($study);
        $this->done($dossier, $actor, \sprintf('Étude d’investissement « %s » créée', $label));

        return ['study' => $study, 'errors' => []];
    }

    /**
     * The project (step 1): its name, cost, life, resale value, working capital, rates, and year by
     * year the revenue and the cash charges (by year index from 0).
     *
     * @param array{label: string, amount: string, years: string, residual: string, workingCapital: string, discountRate: string, taxRate: string, comment: string} $fields
     * @param array<string, string>                                                                                                                                  $revenues
     * @param array<string, string>                                                                                                                                  $charges
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function saveProject(InvestmentStudy $study, array $fields, array $revenues, array $charges, User|string $actor): array
    {
        $errors = [];
        $label = $this->label($fields['label'], $errors);
        $comment = $this->comment($fields['comment'], $errors);
        $amount = $this->cents($fields['amount'], 'amount', 'Saisissez le coût de l’investissement, hors taxes.', $errors);
        if (0 === $amount && !isset($errors['amount'])) {
            $errors['amount'] = 'Saisissez le coût de l’investissement, hors taxes.';
        }
        $years = $this->years($fields['years'], 'years', 'La durée du projet', self::MAX_YEARS, $errors);
        $residual = $this->cents($fields['residual'], 'residual', 'La valeur résiduelle est un montant positif ou nul.', $errors);
        $working = $this->cents($fields['workingCapital'], 'workingCapital', 'Le BFR est un montant positif ou nul.', $errors);
        $discount = $this->rate($fields['discountRate'], 'discountRate', 'Le taux d’actualisation', true, $errors);
        $tax = $this->rate($fields['taxRate'], 'taxRate', 'Le taux d’IS', false, $errors);
        $inflows = [];
        $outflows = [];
        for ($k = 0; $k < $years; ++$k) {
            $inflows[] = $this->cents($revenues[(string) $k] ?? '', 'year.'.$k, 'Année '.($k + 1).' : un chiffre d’affaires et des charges positifs ou nuls.', $errors);
            $outflows[] = $this->cents($charges[(string) $k] ?? '', 'year.'.$k, 'Année '.($k + 1).' : un chiffre d’affaires et des charges positifs ou nuls.', $errors);
        }
        $loanYears = $study->getFinancing()['loanYears'];
        if (!isset($errors['years']) && $loanYears > $years) {
            $errors['years'] = \sprintf('L’emprunt est remboursé en %d ans : le projet dure au moins autant.', $loanYears);
        }
        if ([] !== $errors) {
            return $errors;
        }
        $study->describe($label, $comment);
        $study->setProject(['amount' => $amount, 'years' => $years, 'residual' => $residual, 'workingCapital' => $working, 'discountRate' => $discount, 'taxRate' => $tax, 'revenues' => $inflows, 'charges' => $outflows]);
        $this->done($study->getDossier(), $actor, \sprintf('Projet de l’étude « %s » enregistré', $label));

        return [];
    }

    /**
     * The financing (steps 2 and 3): the loan, the lease, the owners' contribution and the opening cash.
     *
     * @param array{loanCapital: string, loanRate: string, loanYears: string, loanMode: string, rent: string, leaseYears: string, option: string, contribution: string, openingCash: string} $fields
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function saveFinancing(InvestmentStudy $study, array $fields, string $comment, User|string $actor): array
    {
        $errors = [];
        $comment = $this->comment($comment, $errors);
        $project = $study->getProject();
        $life = null === $project ? self::MAX_YEARS : $project['years'];
        $capital = $this->cents($fields['loanCapital'], 'loanCapital', 'Le capital emprunté est un montant positif ou nul.', $errors);
        $loanRate = $this->rate($fields['loanRate'], 'loanRate', 'Le taux de l’emprunt', false, $errors);
        $loanYears = 0;
        $mode = LoanMode::tryFrom($fields['loanMode']) ?? LoanMode::Annuity;
        if ($capital > 0) {
            $loanYears = $this->years($fields['loanYears'], 'loanYears', 'La durée de l’emprunt', $life, $errors);
            if (null !== $project && !isset($errors['loanCapital']) && $capital > $project['amount']) {
                $errors['loanCapital'] = 'L’emprunt finance l’investissement : il n’en dépasse pas le coût.';
            }
        }
        $rent = $this->cents($fields['rent'], 'rent', 'Le loyer est un montant positif ou nul.', $errors);
        $option = $this->cents($fields['option'], 'option', 'L’option d’achat est un montant positif ou nul.', $errors);
        $leaseYears = 0;
        if ($rent > 0) {
            $leaseYears = $this->years($fields['leaseYears'], 'leaseYears', 'La durée du crédit-bail', self::MAX_YEARS, $errors);
        }
        $contribution = $this->cents($fields['contribution'], 'contribution', 'L’apport est un montant positif ou nul.', $errors);
        $opening = $this->cents($fields['openingCash'], 'openingCash', 'La trésorerie de départ est un montant positif ou nul.', $errors);
        if ([] !== $errors) {
            return $errors;
        }
        $study->describe($study->getLabel(), $comment);
        $study->setFinancing(['loanCapital' => $capital, 'loanRate' => $loanRate, 'loanYears' => $loanYears, 'loanMode' => $mode->value, 'rent' => $rent, 'leaseYears' => $leaseYears, 'option' => $option, 'contribution' => $contribution, 'openingCash' => $opening]);
        $this->done($study->getDossier(), $actor, \sprintf('Financement de l’étude « %s » enregistré', $study->getLabel()));

        return [];
    }

    /**
     * The figures a student typed at « Aucun filet », kept only for the cells the study has now.
     *
     * @param array<string, ?int> $answers
     * @param list<string>        $cells
     */
    public function saveAnswers(InvestmentStudy $study, array $answers, array $cells, User|string $actor): void
    {
        $kept = [];
        foreach ($cells as $cell) {
            $value = $answers[$cell] ?? null;
            if (null !== $value) {
                $kept[$cell] = $value;
            }
        }
        $study->setAnswers($kept);
        $this->done($study->getDossier(), $actor, \sprintf('Tableaux de l’étude « %s » enregistrés', $study->getLabel()));
    }

    public function delete(InvestmentStudy $study, User|string $actor): void
    {
        $dossier = $study->getDossier();
        $label = $study->getLabel();
        $this->entityManager->remove($study);
        $this->done($dossier, $actor, \sprintf('Étude d’investissement « %s » supprimée', $label));
    }

    /** @param array<string, string> $errors */
    private function label(string $label, array &$errors): string
    {
        $label = trim($label);
        if ('' === $label || mb_strlen($label) > 80) {
            $errors['label'] = 'Donnez un nom à l’étude, 80 caractères au plus.';
        }

        return $label;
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

    /** @param array<string, string> $errors */
    private function cents(string $typed, string $field, string $sentence, array &$errors): int
    {
        $typed = trim($typed);
        if ('' === $typed) {
            return 0;
        }
        if (1 !== preg_match('/^\d{1,15}$/', $typed)) {
            $errors[$field] = $sentence;

            return 0;
        }

        return (int) $typed;
    }

    /** @param array<string, string> $errors */
    private function years(string $typed, string $field, string $what, int $most, array &$errors): int
    {
        $typed = trim($typed);
        if (1 !== preg_match('/^\d{1,2}$/', $typed) || (int) $typed < 1 || (int) $typed > $most) {
            $errors[$field] = \sprintf('%s est un nombre d’années, de 1 à %d.', $what, $most);

            return 1;
        }

        return (int) $typed;
    }

    /**
     * A rate in percent, from 0 to 100, kept as its decimal text.
     *
     * @param array<string, string> $errors
     */
    private function rate(string $typed, string $field, string $what, bool $required, array &$errors): string
    {
        $typed = trim($typed);
        if ('' === $typed) {
            if ($required) {
                $errors[$field] = $what.' est à saisir, en %.';
            }

            return '0';
        }
        try {
            $rate = DecimalParser::parse($typed);
        } catch (DecimalParseError $error) {
            $errors[$field] = $what.' : '.$error->getMessage();

            return '0';
        }
        if ($rate->isNegative() || $rate->isGreaterThan(100) || ($required && $rate->isZero())) {
            $errors[$field] = $what.' : un pourcentage '.($required ? 'positif' : 'de 0').' à 100.';
        }

        return (string) BigDecimal::of($rate)->strippedOfTrailingZeros();
    }

    private function done(Dossier $dossier, User|string $actor, string $summary): void
    {
        $this->auditTrail->inDossier($dossier, AuditAction::InvestmentStudyChanged, $actor, $summary, ['dossier' => $dossier->getId()]);
        $this->entityManager->flush();
    }
}
