<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Plausibility;

use App\Enum\Dossier\PlausibilityLevel;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Shared\Portal\WorkingDays;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The plausibility report of a construction (conception § 17.4.4): pure, on the figures Peyra computed and on the
 * scenario, it never refuses - it signals, at two degrees (« à regarder », information), and lists the names the teacher
 * must reread. It is recalculated at every chunk, handed to the model and shown to the teacher. The model commits to
 * ranges in its scenario; Peyra measures. Every threshold is a named constant.
 *
 * @phpstan-import-type Delay from PlausibilityFacts
 */
final class DossierPlausibility
{
    /** A month's revenue, purchases, payroll or cash further than this share of its target is pointed at. */
    public const int MONTH_GAP_PERCENT = 10;
    /** The provisional result further than this share of the scenario's `result_target` brought back to the months built. */
    public const int RESULT_GAP_PERCENT = 15;
    /** An average settlement delay beyond this multiple (in tenths: 15 = one and a half times) of the terms. */
    public const int DELAY_TENTHS = 15;
    /** The balancing account carries more than this share of the opening balance's total. */
    public const int BALANCING_PERCENT = 5;

    /** How many names a signal that lists some spells out. */
    private const int LISTED = 5;

    private const array RATIOS = [
        'gross_margin_rate' => ['Le taux de marque', '%'],
        'payroll_share' => ['La part de la masse salariale dans le chiffre d’affaires', '%'],
        'purchases_share' => ['La part des achats dans le chiffre d’affaires', '%'],
        'customer_days' => ['Le délai moyen de règlement des clients', 'jours'],
        'supplier_days' => ['Le délai moyen de règlement des fournisseurs', 'jours'],
        'stock_days' => ['La rotation du stock', 'jours'],
    ];

    /** @var list<PlausibilitySignal> */
    private array $signals = [];

    private function __construct(private readonly PlausibilityFacts $facts)
    {
    }

    public static function report(PlausibilityFacts $facts): PlausibilityReport
    {
        $plausibility = new self($facts);
        $plausibility->scenarioGaps();
        $plausibility->cash();
        $plausibility->ratios();
        $plausibility->delays();
        $plausibility->calendar();
        $plausibility->stocks();
        $plausibility->opening();
        $plausibility->missions();

        return new PlausibilityReport($plausibility->signals, $facts->names);
    }

    private function scenarioGaps(): void
    {
        $facts = $this->facts;
        foreach ($facts->targets as $month => $target) {
            if (\in_array($month, $facts->coveredMonths, true)) {
                $this->gap('scenario.revenue_gap', $month, 'Chiffre d’affaires HT', $facts->revenue[$month] ?? Money::zero(), $target['revenue'], self::MONTH_GAP_PERCENT);
                $this->gap('scenario.purchases_gap', $month, 'Achats HT', $facts->purchases[$month] ?? Money::zero(), $target['purchases'], self::MONTH_GAP_PERCENT);
            }
            if (null !== $target['payroll'] && isset($facts->payroll[$month])) {
                $this->gap('scenario.payroll_gap', $month, 'Masse salariale brute', $facts->payroll[$month], $target['payroll'], self::MONTH_GAP_PERCENT);
            }
            if ($facts->cashIsFinal) {
                foreach ($target['cash'] as $bank => $aimed) {
                    if (isset($facts->cash[$month][$bank])) {
                        $this->gap('scenario.cash_gap', $month, 'Trésorerie de '.$bank.' en fin de mois', $facts->cash[$month][$bank], $aimed, self::MONTH_GAP_PERCENT);
                    }
                }
            }
        }
        $result = $facts->resultToDate();
        $target = $facts->resultTargetToDate();
        if (null !== $facts->resultTarget && null !== $result && null !== $target) {
            $this->resultGap($result, $facts->resultTarget, $target);
        }
    }

    /**
     * The provisional result against the scenario's target brought back to the months it covers (step 10.Q): « 40 000 €
     * sur l'exercice, soit 10 000 € pour 3 mois construits ».
     */
    private function resultGap(Money $result, Money $exerciseTarget, Money $target): void
    {
        $facts = $this->facts;
        if ($result->minus($target)->abs()->cents * 100 <= self::RESULT_GAP_PERCENT * $target->abs()->cents) {
            return;
        }
        $what = 'Résultat provisoire'.($facts->holdsStock() ? ', corrigé de la variation de stock' : '');
        $months = $facts->resultMonths;
        $aimed = null === $months || null === $facts->exerciseMonths || $months >= $facts->exerciseMonths
            ? \sprintf('pour une cible de %s', FrenchFormat::amountInEuros($target))
            : \sprintf('pour une cible ramenée aux mois construits : %s sur l’exercice de %d mois, soit %s pour %d mois construit%s', FrenchFormat::amountInEuros($exerciseTarget), $facts->exerciseMonths, FrenchFormat::amountInEuros($target), $months, $months > 1 ? 's' : '');
        $this->signal('scenario.result_gap', PlausibilityLevel::Look, \sprintf('%s : %s, %s (écart de plus de %d %%).', $what, FrenchFormat::amountInEuros($result), $aimed, self::RESULT_GAP_PERCENT));
    }

    /** Points at an actual figure further than `$percent` % of its target (a zero target tolerates only zero). */
    private function gap(string $code, ?string $month, string $what, Money $actual, Money $target, int $percent): void
    {
        $difference = $actual->minus($target)->abs();
        if ($difference->cents * 100 <= $percent * $target->abs()->cents) {
            return;
        }
        $when = null === $month ? '' : ' ('.FrenchFormat::period(new \DateTimeImmutable($month.'-01')).')';
        $this->signal($code, PlausibilityLevel::Look, \sprintf('%s%s : %s, pour une cible de %s (écart de plus de %d %%).', $what, $when, FrenchFormat::amountInEuros($actual), FrenchFormat::amountInEuros($target), $percent), $month);
    }

    private function cash(): void
    {
        $facts = $this->facts;
        foreach ($facts->cash as $month => $banks) {
            foreach ($banks as $account => $balance) {
                $allowed = $facts->overdrafts[$account] ?? null;
                if (null !== $allowed && $balance->compareTo($allowed->negated()) < 0) {
                    $this->signal('cash.overdraft', PlausibilityLevel::Look, \sprintf('La banque %s finit %s à %s, sous le découvert autorisé de %s.', $account, FrenchFormat::period(new \DateTimeImmutable($month.'-01')), FrenchFormat::amountInEuros($balance), FrenchFormat::amountInEuros($allowed)), $month);
                }
            }
        }
        if (!$facts->cashIsFinal) {
            foreach ($facts->targets as $month => $target) {
                if ([] !== $target['cash'] && isset($facts->cash[$month])) {
                    $this->signal('scenario.cash_provisional', PlausibilityLevel::Info, 'La trésorerie visée n’est comparée qu’une fois les mois assemblés : celle de l’aperçu est provisoire, sans la TVA, la paie, les échéances d’emprunt ni les abonnements que Peyra écrit lui-même.', $month);

                    break;
                }
            }
        }
    }

    private function ratios(): void
    {
        $facts = $this->facts;
        $revenue = Money::sum($this->within($facts->revenue));
        $purchases = Money::sum($this->within($facts->purchases));
        $payroll = Money::sum($this->within($facts->payroll));
        $measured = [];
        if ($revenue->isPositive()) {
            $measured['purchases_share'] = self::share($purchases, $revenue);
            $measured['payroll_share'] = self::share($payroll, $revenue);
            // Corrected by the variation of stock (step 10.Q); not measured when the stock makes it unknowable.
            $cost = $facts->costOfGoodsSold($purchases);
            if (null !== $cost) {
                $measured['gross_margin_rate'] = self::share($revenue->minus($cost), $revenue);
            }
        }
        if ([] !== $facts->customerDelays) {
            $measured['customer_days'] = self::mean($facts->customerDelays, 'days');
        }
        if ([] !== $facts->supplierDelays) {
            $measured['supplier_days'] = self::mean($facts->supplierDelays, 'days');
        }
        if (null !== $facts->openingStock && $purchases->isPositive() && $facts->coveredDays > 0) {
            $measured['stock_days'] = $facts->openingStock->toDecimal()->multipliedBy($facts->coveredDays)->dividedBy($purchases->toDecimal(), 1, RoundingMode::HalfUp);
        }
        $unknown = $facts->stockUnknown();
        $hidden = [];
        if (null !== $unknown && $revenue->isPositive() && \in_array('gross_margin_rate', array_column($facts->expectedRatios, 'ratio'), true)) {
            $hidden[] = 'le taux de marque';
        }
        if (null !== $unknown && null !== $facts->resultTarget && null !== $facts->provisionalResult) {
            $hidden[] = 'le résultat provisoire';
        }
        if (null !== $unknown && [] !== $hidden) {
            $this->signal('stock.variation_unknown', PlausibilityLevel::Info, \sprintf('%s %s au scénario : %s.', ucfirst(implode(' et ', $hidden)), \count($hidden) > 1 ? 'ne sont pas comparés' : 'n’est pas comparé', $unknown));
        }
        foreach ($facts->expectedRatios as $range) {
            $value = $measured[$range['ratio']] ?? null;
            if (null === $value || ($value->isGreaterThanOrEqualTo($range['min']) && $value->isLessThanOrEqualTo($range['max']))) {
                continue;
            }
            [$name, $unit] = self::RATIOS[$range['ratio']] ?? [$range['ratio'], ''];
            $this->signal('ratio.out_of_range', PlausibilityLevel::Look, \sprintf('%s est de %s %s, hors de la fourchette que le scénario annonce (%s à %s %s).', $name, FrenchFormat::number($value), $unit, FrenchFormat::number($range['min']), FrenchFormat::number($range['max']), $unit), null, 'expected_ratios.'.$range['ratio']);
        }
    }

    private function delays(): void
    {
        foreach ([['customers', 'des clients', $this->facts->customerDelays], ['suppliers', 'des fournisseurs', $this->facts->supplierDelays]] as [$code, $who, $delays]) {
            $actual = array_sum(array_column($delays, 'days'));
            $terms = array_sum(array_column($delays, 'terms'));
            if ($terms > 0 && $actual * 10 > $terms * self::DELAY_TENTHS) {
                $count = \count($delays);
                $this->signal('delay.'.$code, PlausibilityLevel::Look, \sprintf('Les règlements %s prennent en moyenne %s jours, pour des conditions de %s jours en moyenne (%d factures réglées) : plus d’une fois et demie les conditions.', $who, FrenchFormat::number(BigDecimal::of($actual)->dividedBy($count, 1, RoundingMode::HalfUp)), FrenchFormat::number(BigDecimal::of($terms)->dividedBy($count, 1, RoundingMode::HalfUp)), $count));
            }
        }
    }

    private function calendar(): void
    {
        $facts = $this->facts;
        $days = [];
        foreach ($facts->operations as $operation) {
            $date = $operation['date'];
            $holiday = \in_array($date->format('m-d'), WorkingDays::holidays((int) $date->format('Y')), true);
            if ($holiday || '7' === $date->format('N')) {
                $days[$date->format('Y-m-d')]['holiday'] = $holiday;
                $days[$date->format('Y-m-d')]['at'][] = $operation['chunk'].' : '.$operation['path'];
            }
        }
        ksort($days);
        foreach ($days as $day => $found) {
            $date = new \DateTimeImmutable($day);
            $at = $found['at'];
            $this->signal(
                $found['holiday'] ? 'calendar.holiday' : 'calendar.sunday',
                PlausibilityLevel::Look,
                \sprintf('%d opération%s datée%s %s, %s (%s%s) : une entreprise de ce secteur n’y travaille pas, sauf à le dire dans le scénario.', \count($at), \count($at) > 1 ? 's' : '', \count($at) > 1 ? 's' : '', $found['holiday'] ? 'du jour férié' : 'du dimanche', FrenchFormat::longDate($date), implode(', ', \array_slice($at, 0, 3)), \count($at) > 3 ? ', …' : ''),
                $date->format('Y-m'),
                $at[0],
            );
        }
        if ($facts->missionsProcessPieces) {
            foreach ($facts->coveredMonths as $month) {
                if (0 === ($facts->printed[$month] ?? 0)) {
                    $this->signal('calendar.no_printed_piece', PlausibilityLevel::Look, \sprintf('Aucune pièce imprimée (`paper`) en %s alors qu’une mission fait traiter des pièces : les étudiants n’auraient rien à lire ce mois-là.', FrenchFormat::period(new \DateTimeImmutable($month.'-01'))), $month);
                }
            }
        }
    }

    private function stocks(): void
    {
        $facts = $this->facts;
        if (!$facts->complete) {
            return;
        }
        $idle = array_values(array_filter($facts->trackedArticles, static fn (string $article): bool => !\in_array($article, $facts->movedArticles, true)));
        if ([] === $idle) {
            return;
        }
        $shown = implode(', ', \array_slice($idle, 0, self::LISTED));
        $this->signal('stock.no_movement', PlausibilityLevel::Look, \sprintf('%d article%s suivi%s en stock %s aucun mouvement de l’exercice (aucune ligne d’achat, de vente ni d’inventaire) : %s%s.', \count($idle), \count($idle) > 1 ? 's' : '', \count($idle) > 1 ? 's' : '', \count($idle) > 1 ? 'n’ont' : 'n’a', $shown, \count($idle) > self::LISTED ? ' et '.(\count($idle) - self::LISTED).' autres' : ''), null, 'articles');
    }

    private function opening(): void
    {
        $facts = $this->facts;
        $balancing = $facts->balancing;
        if (null === $balancing) {
            return;
        }
        $carried = $balancing['debit']->plus($balancing['credit']);
        if ($carried->isZero()) {
            return;
        }
        $account = $balancing['account'];
        $side = $balancing['debit']->isPositive() ? 'au débit' : 'au crédit';
        $total = $facts->openingTotal;
        if (null !== $total && $carried->cents * 100 > self::BALANCING_PERCENT * $total->cents) {
            // A result of the past exercise left unallocated is a legitimate carry-forward (recette 10.17): a signal, worded as a question.
            $this->signal('opening.balancing_share', PlausibilityLevel::Look, \sprintf('Peyra porte %s %s de %s, plus de %d %% du total de la balance d’ouverture (%s) : vérifie que ce report à nouveau est voulu (un résultat antérieur non affecté, par exemple) et non un compte oublié dans la balance.', $side, $account, FrenchFormat::amountInEuros($carried), self::BALANCING_PERCENT, FrenchFormat::amountInEuros($total)), null, 'opening.balancing_account');
        }
        $contrary = ('110000' === $account && $balancing['debit']->isPositive())
            || ('119000' === $account && $balancing['credit']->isPositive())
            || (str_starts_with($account, '5') && $balancing['credit']->isPositive());
        if ($contrary) {
            $this->signal('opening.balancing_sign', PlausibilityLevel::Look, \sprintf('Peyra porte %s %s de %s, du côté contraire à ce compte : choisis un autre compte d’équilibrage (110000 créditeur, 119000 débiteur, une banque débitrice) ou corrige la balance.', $side, $account, FrenchFormat::amountInEuros($carried)), null, 'opening.balancing_account');
        }
    }

    private function missions(): void
    {
        $facts = $this->facts;
        if (null !== $facts->missionProcesses) {
            foreach ($facts->processes as $process) {
                if (!\in_array($process, $facts->missionProcesses, true)) {
                    $this->signal('missions.process_unworked', PlausibilityLevel::Look, \sprintf('Le processus %s figure à la fiche de bibliothèque mais aucune mission du dossier n’en travaille une activité.', $process), null, 'library.processes');
                }
            }
        }
        foreach ($facts->statements as $statement) {
            $text = preg_replace('/\{\{[^}]*\}\}/', '', $statement['text']) ?? $statement['text'];
            if (1 === preg_match('/\d+,\d+(?!\d)(?!\s*%)/u', $text, $found)) {
                $this->signal('missions.hand_written_amount', PlausibilityLevel::Look, \sprintf('Un montant est écrit à la main (« %s ») : utilise un marqueur, que Peyra remplace par le montant calculé.', $found[0]), null, $statement['path']);
            }
        }
    }

    /**
     * @param array<string, Money> $byMonth
     *
     * @return list<Money> the months the operations cover
     */
    private function within(array $byMonth): array
    {
        $in = [];
        foreach ($this->facts->coveredMonths as $month) {
            if (isset($byMonth[$month])) {
                $in[] = $byMonth[$month];
            }
        }

        return $in;
    }

    private static function share(Money $part, Money $whole): BigDecimal
    {
        return $part->toDecimal()->multipliedBy(100)->dividedBy($whole->toDecimal(), 1, RoundingMode::HalfUp);
    }

    /** @param list<Delay> $delays */
    private static function mean(array $delays, string $key): BigDecimal
    {
        return BigDecimal::of(array_sum(array_column($delays, $key)))->dividedBy(\count($delays), 1, RoundingMode::HalfUp);
    }

    private function signal(string $code, PlausibilityLevel $level, string $message, ?string $month = null, ?string $path = null): void
    {
        $this->signals[] = new PlausibilitySignal($code, $level, $message, $month, $path);
    }
}
