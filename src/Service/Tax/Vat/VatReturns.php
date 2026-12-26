<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Tax\VatReturn;
use App\Entity\Tax\VatSettings;
use App\Enum\Audit\AuditAction;
use App\Enum\Tax\VatRegime;
use App\Enum\Tax\VatReturnState;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Tax\VatReturnRepository;
use App\Repository\Tax\VatSettingsRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Regulatory\RegulatoryReader;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the VAT returns (step 3.1a): the dossier's VAT settings, its periods, the workbench
 * of a period (books read, CA3 computed at the millésime of the period's last day, credit carried from
 * the previous return), and a return recorded or prepared. Every gesture goes to the audit trail.
 */
final readonly class VatReturns
{
    public function __construct(
        private VatSettingsRepository $settings,
        private VatReturnRepository $returns,
        private ExerciseRepository $exercises,
        private VatBooks $books,
        private RegulatoryReader $regulatory,
        private AuditTrail $audit,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function settingsOf(Dossier $dossier): VatSettings
    {
        return $this->settings->findOneBy(['dossier' => $dossier]) ?? new VatSettings($dossier);
    }

    /**
     * The same of several dossiers, in one query.
     *
     * @param list<Dossier> $dossiers
     *
     * @return array<int, VatSettings> by dossier
     */
    public function settingsByDossier(array $dossiers): array
    {
        $settings = [];
        foreach ($dossiers as $dossier) {
            $settings[(int) $dossier->getId()] = new VatSettings($dossier);
        }
        foreach ([] === $dossiers ? [] : $this->settings->findBy(['dossier' => $dossiers]) as $row) {
            $settings[(int) $row->getDossier()->getId()] = $row;
        }

        return $settings;
    }

    /**
     * @return array<string, string> field => fault; empty when saved
     */
    public function saveSettings(Dossier $dossier, VatRegime $regime, bool $servicesOnDebits, string $coefficient, User $actor): array
    {
        $coefficient = str_replace(',', '.', trim($coefficient));
        // An exact decimal, never a float (review 3.9).
        if (1 !== preg_match('/^\d{1,3}(\.\d{1,2})?$/', $coefficient) || !BigDecimal::of($coefficient)->isPositive() || BigDecimal::of($coefficient)->isGreaterThan(100)) {
            return ['coefficient' => 'Un pourcentage entre 0 et 100, deux décimales au plus.'];
        }
        $settings = $this->settingsOf($dossier);
        $settings->describe($regime, $servicesOnDebits, (string) BigDecimal::of($coefficient)->toScale(2));
        $this->entityManager->persist($settings);
        $this->audit->inDossier($dossier, AuditAction::VatSettingsChanged, $actor, \sprintf('Réglages de TVA : %s, coefficient de déduction %s %%', $regime->label(), $settings->getDeductionCoefficient()));
        $this->entityManager->flush();

        return [];
    }

    /**
     * The periods of the exercise of the dossier's date, each with its return when one exists.
     *
     * @return list<array{period: VatPeriod, return: ?VatReturn, state: VatReturnState, due: ?int, credit: ?int}>
     */
    public function periods(Dossier $dossier): array
    {
        $months = $this->settingsOf($dossier)->getRegime()->months();
        $exercise = $this->exercises->findAt($dossier, $dossier->getDossierDate());
        if (null === $months || null === $exercise) {
            return [];
        }
        $rows = [];
        foreach (VatPeriods::over($exercise->getStartsOn(), $exercise->getEndsOn(), $months) as $period) {
            $return = $this->returns->findOneBy(['dossier' => $dossier, 'periodStart' => $period->start]);
            $form = null === $return ? null : Ca3Form::of($this->regulatory->of($dossier)->at($period->end));
            $declared = $return?->getDeclared() ?? [];
            $rows[] = [
                'period' => $period,
                'return' => $return,
                'state' => $return?->getState() ?? VatReturnState::ToPrepare,
                'due' => null === $form ? null : ($declared[$form->role('net_vat_due')]['tax'] ?? null),
                'credit' => null === $form ? null : ($declared[$form->role('credit_to_carry')]['tax'] ?? null),
            ];
        }

        return $rows;
    }

    /** The period starting on a day, under the dossier's regime; null when it is not one. */
    public function period(Dossier $dossier, \DateTimeImmutable $start): ?VatPeriod
    {
        $months = $this->settingsOf($dossier)->getRegime()->months();
        if (null === $months) {
            return null;
        }
        $period = VatPeriods::of($start, $months);

        return $period->start == $start ? $period : null;
    }

    /**
     * The preparatory state of the DES (step 9C.4) over the exercise of the dossier's date: the months
     * that have services to business customers of another member state, read from the validated
     * entries as the CA3 reads them.
     *
     * @return list<ServicesDeclarationMonth>
     */
    public function servicesDeclaration(Dossier $dossier): array
    {
        $exercise = $this->exercises->findAt($dossier, $dossier->getDossierDate());
        if (null === $exercise) {
            return [];
        }
        $regulatory = $this->regulatory->of($dossier)->at($exercise->getEndsOn());
        $euCountries = VatBooks::euCountries($regulatory);
        [$facts, $customers] = $this->books->salesTo($dossier, $exercise->getStartsOn(), $exercise->getEndsOn(), array_values(array_diff($euCountries, ['FR'])));
        $reading = VatEntryReading::read($facts, VatBooks::rates($regulatory), $euCountries);

        return ServicesDeclaration::of($reading->itemsOf(VatOperation::ForeignServiceSupply), $customers);
    }

    public function workbench(Dossier $dossier, VatPeriod $period, int $refund = 0): VatWorkbench
    {
        $regulatory = $this->regulatory->of($dossier)->at($period->end);
        $form = Ca3Form::of($regulatory);
        $settings = $this->settingsOf($dossier);
        $facts = $this->books->facts($dossier, $period, $regulatory, $settings->isServicesOnDebits());
        $reading = VatEntryReading::read($facts, VatBooks::rates($regulatory), VatBooks::euCountries($regulatory), servicesOnDebits: $settings->isServicesOnDebits());
        $return = $this->returns->findOneBy(['dossier' => $dossier, 'periodStart' => $period->start]);
        $previousCredit = $this->previousCredit($dossier, $period, $form);
        if (0 === $refund && null !== $return) {
            $refund = $return->getDeclared()[$form->role('refund')]['tax'] ?? 0;
        }

        return new VatWorkbench($settings, $period, $form, $reading, Ca3Calculator::compute($form, $reading, $previousCredit, $refund), $previousCredit, $return, VatBooks::rates($regulatory), $facts);
    }

    /**
     * Records a return - the computed form (G) or the one typed -, prepared when asked. Refused: a form
     * the CA3 does not accept (a refund over the credit), or, when the level blocks, entries of the
     * period still in the brouillard and a cadrage gap with the books (step 3.1b).
     *
     * @param array<string, Ca3Value> $detail
     *
     * @return array<string, string> faults by line (or « drafts »); empty when recorded
     */
    public function record(Dossier $dossier, VatWorkbench $bench, array $detail, bool $prepare, bool $blocksOnDrafts, User|string $actor, bool $blocksOnGaps = false): array
    {
        if (VatReturnState::Filed === $bench->state()) {
            return ['filed' => 'La déclaration est déposée sur le portail fiscal : elle ne se modifie plus.'];
        }
        $values = $bench->form->complete($detail);
        $faults = $bench->form->faults($values);
        if ($prepare && $blocksOnDrafts && [] !== $bench->reading->drafts) {
            $faults['drafts'] = self::draftsSentence(\count($bench->reading->drafts), $bench->period);
        }
        if ($prepare && $blocksOnGaps && [] === $faults && 0 < $gaps = VatReconciliation::gaps($bench->checks($values))) {
            $faults['reconciliation'] = \sprintf('Le cadrage avec la comptabilité montre %d écart%s. Corrigez la déclaration ou les écritures avant de la préparer.', $gaps, $gaps > 1 ? 's' : '');
        }
        if ([] !== $faults) {
            return $faults;
        }
        $return = $bench->return ?? new VatReturn($dossier, $bench->period->start, $bench->period->end, $bench->settings->getRegime());
        $declared = array_map(static fn (Ca3Value $value): array => $value->toArray(), $values);
        if ($prepare) {
            $return->prepare($declared, $dossier->getDossierDate(), $bench->booksBasis());
        } else {
            $return->record($declared);
        }
        $this->entityManager->persist($return);
        $this->audit->inDossier($dossier, AuditAction::VatReturnRecorded, $actor, \sprintf('Déclaration de TVA %s %s', $bench->period->label(), $prepare ? 'préparée' : 'enregistrée'), ['period' => $bench->period->key(), 'net_vat_due' => $values[$bench->form->role('net_vat_due')]->tax ?? 0, 'credit_to_carry' => $values[$bench->form->role('credit_to_carry')]->tax ?? 0]);
        $this->entityManager->flush();

        return [];
    }

    public static function draftsSentence(int $count, VatPeriod $period): string
    {
        return \sprintf('%d écriture%s de la période %s encore au brouillard. Validez-les ou supprimez-les avant de préparer la déclaration.', $count, $count > 1 ? 's' : '', $count > 1 ? 'sont' : 'est');
    }

    private function previousCredit(Dossier $dossier, VatPeriod $period, Ca3Form $form): int
    {
        $previous = $this->returns->findOneBy(['dossier' => $dossier, 'periodEnd' => $period->start->modify('-1 day'), 'state' => [VatReturnState::Prepared, VatReturnState::Filed]]);

        return null === $previous ? 0 : ($previous->getDeclared()[$form->role('credit_to_carry')]['tax'] ?? 0);
    }
}
