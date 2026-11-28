<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Entity\Analytics\AnalyticAxis;
use App\Entity\Analytics\CostStudy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Analytics\CostCentreRole;
use App\Enum\Audit\AuditAction;
use App\Repository\Analytics\AnalyticKeyRepository;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Repository\Inventory\ArticleRepository;
use App\Service\Analytics\AnalyticSpec;
use App\Service\Audit\AuditTrail;
use App\Service\Shared\DateValue;
use App\Service\Shared\DecimalParseError;
use App\Service\Shared\DecimalParser;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the cost studies (lot 5, step 5.2): create one, save its hypotheses - every
 * field checked, nothing saved while one is wrong -, save the figures a student typed at « Aucun
 * filet », delete one. Each gesture goes to the dossier's trail. What a study's tables say is
 * FullCostReader's and FullCosts', read again at each display.
 */
final readonly class CostStudies
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AnalyticSectionRepository $sections,
        private AnalyticKeyRepository $keys,
        private ArticleRepository $articles,
        private AuditTrail $auditTrail,
    ) {
    }

    /** @return array{study: ?CostStudy, errors: array<string, string>} */
    public function create(Dossier $dossier, string $label, ?AnalyticAxis $axis, string $start, string $end, User|string $actor): array
    {
        $errors = [];
        $label = trim($label);
        if ('' === $label || mb_strlen($label) > 80) {
            $errors['label'] = 'Donnez un nom à l’étude, 80 caractères au plus.';
        }
        if (null === $axis) {
            $errors['axis'] = 'Choisissez l’axe dont les sections sont les centres d’analyse.';
        }
        [$from, $to] = $this->period($start, $end, $errors);
        if ([] !== $errors || null === $axis || null === $from || null === $to) {
            return ['study' => null, 'errors' => $errors];
        }
        $study = new CostStudy($dossier, $label, $axis, $from, $to);
        $this->entityManager->persist($study);
        $this->done($dossier, $actor, \sprintf('Étude de coûts « %s » créée', $label));

        return ['study' => $study, 'errors' => []];
    }

    /**
     * @param array{label: string, start: string, end: string, directAccounts: string, labourRate: ?int, comment: string} $fields
     * @param list<array<string, string>>                                                                                  $centres  rows {section, role, key, unit, quantity}
     * @param list<array<string, string>>                                                                                  $products rows {article, produced, sold, price (cents), hours, materials, units}
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function save(CostStudy $study, array $fields, array $centres, array $products, User|string $actor): array
    {
        $errors = [];
        $label = trim($fields['label']);
        if ('' === $label || mb_strlen($label) > 80) {
            $errors['label'] = 'Donnez un nom à l’étude, 80 caractères au plus.';
        }
        [$from, $to] = $this->period($fields['start'], $fields['end'], $errors);
        $direct = preg_split('/[\s,;]+/', trim($fields['directAccounts']), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($direct as $prefix) {
            if (1 !== preg_match('/^6\d{0,7}$/', $prefix)) {
                $errors['directAccounts'] = \sprintf('« %s » n’est pas un début de compte de charges : écrivez par exemple 601 602 641.', $prefix);
            }
        }
        if (null === $fields['labourRate'] || $fields['labourRate'] < 0) {
            $errors['labourRate'] = 'Saisissez le coût horaire de la main-d’œuvre directe (0 s’il n’y en a pas).';
        }
        $comment = trim($fields['comment']);
        if (mb_strlen($comment) > 10000) {
            $errors['comment'] = 'Le commentaire fait 10 000 caractères au plus.';
        }

        $savedCentres = $this->centres($study, $centres, $errors);
        $savedProducts = $this->products($study, $products, $errors);
        if ([] !== $errors || null === $from || null === $to) {
            return $errors;
        }
        $study->describe($label, $from, $to, implode(' ', array_values(array_unique($direct))), Money::cents((int) $fields['labourRate']), $comment);
        $study->setCentres($savedCentres);
        $study->setProducts($savedProducts);
        $this->done($study->getDossier(), $actor, \sprintf('Hypothèses de l’étude de coûts « %s » enregistrées', $label));

        return [];
    }

    /**
     * The partial-cost hypotheses (step 5.2b): by centre, the variable share of its charges (0 to
     * 100 %, empty: 0 %) and its normal activity (positive, empty: no rational imputation); by
     * product of the study, its specific fixed charges (empty: none). Nothing is saved while one is
     * wrong.
     *
     * @param list<array<string, string>> $centres  rows {section, variable, normal}
     * @param list<array<string, string>> $products rows {article, specific (cents)}
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function savePartial(CostStudy $study, array $centres, array $products, string $comment, User|string $actor): array
    {
        $errors = [];
        $sections = [];
        foreach ($this->sections->findBy(['axis' => $study->getAxis()]) as $section) {
            $sections[$section->getCode()] = true;
        }
        $saved = ['centres' => [], 'products' => []];
        foreach ($centres as $row) {
            $code = $row['section'] ?? '';
            if (!isset($sections[$code])) {
                continue;
            }
            $at = 'partial.centre.'.$code.'.';
            $values = [];
            foreach (['variable' => 'La part variable', 'normal' => 'L’activité normale'] as $field => $what) {
                $values[$field] = '';
                $typed = trim($row[$field] ?? '');
                if ('' === $typed) {
                    continue;
                }
                try {
                    $number = DecimalParser::parse(rtrim($typed, " %\u{00A0}"));
                    $values[$field] = (string) $number->strippedOfTrailingZeros();
                    if ('variable' === $field && ($number->isNegative() || $number->isGreaterThan(100))) {
                        $errors[$at.$field] = $what.' est un pourcentage de 0 à 100.';
                    } elseif ('normal' === $field && !$number->isPositive()) {
                        $errors[$at.$field] = $what.' est un nombre d’unités d’œuvre positif.';
                    }
                } catch (DecimalParseError $error) {
                    $errors[$at.$field] = $error->getMessage();
                }
            }
            $saved['centres'][$code] = ['variable' => $values['variable'], 'normal' => $values['normal']];
        }
        $studied = array_flip(array_map(static fn (array $product): string => $product['article'], $study->getProducts()));
        foreach ($products as $row) {
            $code = $row['article'] ?? '';
            if (!isset($studied[$code])) {
                continue;
            }
            $specific = trim($row['specific'] ?? '');
            if ('' !== $specific && 1 !== preg_match('/^\d{1,15}$/', $specific)) {
                $errors['partial.product.'.$code.'.specific'] = 'Les charges fixes spécifiques sont un montant positif ou nul.';
            }
            $saved['products'][$code] = ['specific' => '' === $specific ? 0 : (int) $specific];
        }
        $comment = trim($comment);
        if (mb_strlen($comment) > 10000) {
            $errors['comment'] = 'Le commentaire fait 10 000 caractères au plus.';
        }
        if ([] !== $errors) {
            return $errors;
        }
        $study->setPartial($saved);
        $study->describe($study->getLabel(), $study->getPeriodStart(), $study->getPeriodEnd(), $study->getDirectAccounts(), $study->getLabourRate(), $comment);
        $this->done($study->getDossier(), $actor, \sprintf('Hypothèses de coûts partiels de l’étude « %s » enregistrées', $study->getLabel()));

        return [];
    }

    /**
     * The figures a student typed (« Aucun filet »), by cell; a cell left empty is forgotten, and a
     * cell the study no longer has is not kept.
     *
     * @param array<string, ?int> $answers by cell id, cents
     * @param list<string>        $cells   the study's cells now
     */
    public function saveAnswers(CostStudy $study, array $answers, array $cells, User|string $actor): void
    {
        $kept = [];
        foreach ($cells as $cell) {
            $value = $answers[$cell] ?? null;
            if (null !== $value) {
                $kept[$cell] = $value;
            }
        }
        $study->setAnswers($kept);
        $this->done($study->getDossier(), $actor, \sprintf('Tableaux de l’étude de coûts « %s » enregistrés', $study->getLabel()));
    }

    public function delete(CostStudy $study, User|string $actor): void
    {
        $dossier = $study->getDossier();
        $label = $study->getLabel();
        $this->entityManager->remove($study);
        $this->done($dossier, $actor, \sprintf('Étude de coûts « %s » supprimée', $label));
    }

    /**
     * @param array<string, string> $errors
     *
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable}
     */
    private function period(string $start, string $end, array &$errors): array
    {
        $from = DateValue::parse($start);
        $to = DateValue::parse($end);
        if (null === $from) {
            $errors['periodStart'] = 'Saisissez le premier jour de la période.';
        }
        if (null === $to) {
            $errors['periodEnd'] = 'Saisissez le dernier jour de la période.';
        } elseif (null !== $from && $to < $from) {
            $errors['periodEnd'] = 'La période finit après son premier jour.';
        }

        return [$from, $to];
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, string>       $errors
     *
     * @return list<array{section: string, role: string, key: string, unit: string, quantity: string}>
     */
    private function centres(CostStudy $study, array $rows, array &$errors): array
    {
        $axis = $study->getAxis();
        $sectionAxes = [];
        foreach ($this->sections->findBy(['axis' => $axis], ['code' => 'ASC']) as $section) {
            $sectionAxes[$section->getCode()] = $axis->getCode();
        }
        $keySpecs = [];
        foreach ($this->keys->findBy(['dossier' => $study->getDossier()]) as $key) {
            $keySpecs[$key->getCode()] = $key->getSpec();
        }
        $roles = [];
        foreach ($rows as $row) {
            $code = $row['section'] ?? '';
            if (isset($sectionAxes[$code])) {
                $roles[$code] = CostCentreRole::tryFrom($row['role'] ?? '');
            }
        }

        $saved = [];
        foreach ($rows as $row) {
            $code = $row['section'] ?? '';
            if (!isset($sectionAxes[$code])) {
                continue;
            }
            $at = 'centre.'.$code.'.';
            $role = $roles[$code] ?? null;
            if (null === $role) {
                $errors[$at.'role'] = 'Choisissez le rôle du centre.';
                continue;
            }
            $key = mb_strtoupper(trim($row['key'] ?? ''));
            $unit = trim($row['unit'] ?? '');
            $quantity = '';
            if ($role->isPrincipal()) {
                $key = '';
                if (mb_strlen($unit) > 60) {
                    $errors[$at.'unit'] = 'L’unité d’œuvre tient en 60 caractères.';
                }
                if ('' !== trim($row['quantity'] ?? '')) {
                    try {
                        $number = DecimalParser::parse($row['quantity']);
                        if (!$number->isPositive()) {
                            $errors[$at.'quantity'] = 'Le nombre d’unités d’œuvre est positif.';
                        }
                        $quantity = (string) $number->strippedOfTrailingZeros();
                    } catch (DecimalParseError $error) {
                        $errors[$at.'quantity'] = $error->getMessage();
                    }
                }
            } else {
                $unit = '';
                $refusal = self::keyRefusal($code, $key, $sectionAxes, $keySpecs);
                if (null !== $refusal) {
                    $errors[$at.'key'] = $refusal;
                }
            }
            $saved[] = ['section' => $code, 'role' => $role->value, 'key' => $key, 'unit' => $unit, 'quantity' => $quantity];
        }

        return $saved;
    }

    /**
     * An auxiliary's key: sections of the axis or a key, 100 % in all, never itself.
     *
     * @param array<string, string> $sectionAxes
     * @param array<string, string> $keySpecs
     */
    private static function keyRefusal(string $code, string $key, array $sectionAxes, array $keySpecs): ?string
    {
        if ('' === $key) {
            return 'Un centre auxiliaire se répartit : écrivez sa clé, par exemple ATELIER:60 POSE:40.';
        }
        $resolved = AnalyticSpec::resolve($key, $sectionAxes, $keySpecs);
        if (null !== $resolved->error) {
            return $resolved->error;
        }
        $total = BigDecimal::zero();
        foreach ($resolved->shares as $share) {
            if ($share->section === $code) {
                return 'Un centre ne se répartit pas sur lui-même.';
            }
            $total = $total->plus($share->rate);
        }

        return $total->isEqualTo(100) ? null : 'La clé répartit 100 % des charges du centre.';
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, string>       $errors
     *
     * @return list<array{article: string, produced: string, sold: string, price: int, hours: string, materials: string, units: string}>
     */
    private function products(CostStudy $study, array $rows, array &$errors): array
    {
        $dossier = $study->getDossier();
        $sections = [];
        foreach ($this->sections->findBy(['axis' => $study->getAxis()]) as $section) {
            $sections[$section->getCode()] = true;
        }
        $saved = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            $code = mb_strtoupper(trim($row['article'] ?? ''));
            if ('' === $code) {
                continue;
            }
            $at = 'product.'.$index.'.';
            if (null === $this->articles->findOneByCode($dossier, $code)) {
                $errors[$at.'article'] = \sprintf('%s n’est pas un article du dossier.', $code);
            } elseif (isset($seen[$code])) {
                $errors[$at.'article'] = \sprintf('%s est déjà étudié plus haut.', $code);
            }
            $seen[$code] = true;
            $numbers = [];
            foreach (['produced' => 'La quantité produite', 'sold' => 'La quantité vendue', 'hours' => 'Le temps de main-d’œuvre directe'] as $field => $what) {
                $typed = trim($row[$field] ?? '');
                try {
                    $number = '' === $typed ? BigDecimal::zero() : DecimalParser::parse($typed);
                    if ($number->isNegative()) {
                        $errors[$at.$field] = $what.' n’est pas négatif.';
                    }
                    $numbers[$field] = (string) $number->strippedOfTrailingZeros();
                } catch (DecimalParseError $error) {
                    $errors[$at.$field] = $error->getMessage();
                    $numbers[$field] = '0';
                }
            }
            $price = trim($row['price'] ?? '');
            if (1 !== preg_match('/^\d{1,15}$/', $price)) {
                $errors[$at.'price'] = 'Saisissez le prix de vente unitaire.';
            }
            $materials = CostQuantities::parse($row['materials'] ?? '');
            if (null !== $materials['error']) {
                $errors[$at.'materials'] = $materials['error'];
            }
            foreach ($materials['values'] as $material) {
                if (null === $this->articles->findOneByCode($dossier, $material['code'])) {
                    $errors[$at.'materials'] = \sprintf('%s n’est pas un article du dossier.', $material['code']);
                }
            }
            $units = CostQuantities::parse($row['units'] ?? '');
            if (null !== $units['error']) {
                $errors[$at.'units'] = $units['error'];
            }
            foreach ($units['values'] as $unit) {
                if (!isset($sections[$unit['code']])) {
                    $errors[$at.'units'] = \sprintf('%s n’est pas une section de l’axe %s.', $unit['code'], $study->getAxis()->getCode());
                }
            }
            $saved[] = [
                'article' => $code,
                'produced' => $numbers['produced'],
                'sold' => $numbers['sold'],
                'price' => (int) $price,
                'hours' => $numbers['hours'],
                'materials' => CostQuantities::text($row['materials'] ?? ''),
                'units' => CostQuantities::text($row['units'] ?? ''),
            ];
        }

        return $saved;
    }

    private function done(Dossier $dossier, User|string $actor, string $summary): void
    {
        $this->auditTrail->inDossier($dossier, AuditAction::CostStudyChanged, $actor, $summary, ['dossier' => $dossier->getId()]);
        $this->entityManager->flush();
    }
}
