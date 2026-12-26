<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\EInvoicing\EReportingPreparation;
use App\Entity\Identity\User;
use App\Entity\Tax\VatSettings;
use App\Enum\Audit\AuditAction;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\EReportingPeriodState;
use App\Repository\EInvoicing\EReportingFilingRepository;
use App\Repository\EInvoicing\EReportingPreparationRepository;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Audit\AuditTrail;
use App\Service\EInvoicing\EInvoicingSettingsSheet;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Tax\Vat\VatReturns;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The only door of the e-reporting (lot 6, steps 6.3h and 6.3i), transactions and payments each with its own
 * periods and transmissions, never mixed (G6.29): the calendar of a dossier's periods, a period's preparation, its
 * draft saved (F10, the transactions' categories) and its deposit on the simulated platform (Ctrl Entrée), each
 * write on the audit trail. The deposit plays EReportingControls like an invoice's: at G and B a failure stops it
 * and nothing is kept, at A and 0 the transmission leaves and is kept with 301 Rejetée; under the dossier's lock,
 * so that two deposits of one period make one 300. Numbers « ER-2026-000001 » run across both kinds.
 *
 * @phpstan-type EReportingCalendarLine array{period: EReportingPeriod, state: EReportingPeriodState, deposited: ?EReportingFiling, rejected: int}
 */
final readonly class EReportingFilings
{
    /** @var list<string> */
    public const array CATEGORIES = ['LB', 'PS', 'LBPS'];

    public function __construct(
        private EReportingSources $sources,
        private EReportingFilingRepository $filings,
        private EReportingPreparationRepository $preparations,
        private EReportingCodes $codes,
        private EInvoicingSettingsSheet $settings,
        private VatReturns $vat,
        private RegulatoryReader $regulatory,
        private AssistanceLevels $levels,
        private AuditTrail $audit,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** The day the dossier enters the e-reporting (Réglages); null when its calendar does not read. */
    public function entryDay(Dossier $dossier): ?\DateTimeImmutable
    {
        return $this->settings->effective($dossier)?->eReportingFrom;
    }

    /** How often its VAT regime transmits a kind, on the dossier's date (dated values `fiscal.ereporting.transactions` and `.payments`). */
    public function frequency(Dossier $dossier, EReportingKind $kind = EReportingKind::Transactions): EReportingFrequency
    {
        return self::frequencyOf($this->vat->settingsOf($dossier), $this->regulatory->of($dossier)->at($dossier->getDossierDate()), $kind);
    }

    private static function frequencyOf(VatSettings $settings, RegulatorySnapshot $regulatory, EReportingKind $kind): EReportingFrequency
    {
        $key = $kind->regulatoryKey();
        $regime = $settings->getRegime()->value;
        $tree = $regulatory->value($key)->getTree();
        $days = \is_array($tree) && \is_array($tree[$regime] ?? null) && \is_array($tree[$regime]['due_days'] ?? null) ? $tree[$regime]['due_days'] : [];

        return new EReportingFrequency(
            $regulatory->text($key, $regime, 'period'),
            array_map(static fn (int|string $index): int => $regulatory->integer($key, $regime, 'due_days', $index), array_keys($days)),
        );
    }

    /** The dossier opted for VAT on the debits (VatSettings): it transmits no payment. */
    public function optedForDebits(Dossier $dossier): bool
    {
        return $this->vat->settingsOf($dossier)->isServicesOnDebits();
    }

    /**
     * Every period of a kind from the dossier's entry into the e-reporting to its date, newest first, with where
     * each stands and its transmission accepted; empty before the entry. A fixed number of queries.
     *
     * @return list<EReportingCalendarLine>
     */
    public function calendar(Dossier $dossier, EReportingKind $kind = EReportingKind::Transactions): array
    {
        return $this->calendars([$dossier], [$kind])[(int) $dossier->getId()]['calendars'][$kind->value];
    }

    /**
     * The calendars of several dossiers and the day each entered the e-reporting (step 15.2): the same reading as
     * calendar(), in the same number of queries whatever the dossiers. The caller reads across them
     * (DossierContext::across()).
     *
     * @param list<Dossier>        $dossiers
     * @param list<EReportingKind> $kinds
     *
     * @return array<int, array{entry: ?\DateTimeImmutable, calendars: array<string, list<EReportingCalendarLine>>}> by dossier
     */
    public function calendars(array $dossiers, array $kinds): array
    {
        $snapshots = $this->regulatory->onTheDatesOf($dossiers);
        $entered = $this->settings->effectiveOf($dossiers, $snapshots);
        $spans = [];
        foreach ($dossiers as $dossier) {
            $id = (int) $dossier->getId();
            $entry = $entered[$id]?->eReportingFrom;
            if (null !== $entry && $entry <= $dossier->getDossierDate()) {
                $spans[$id] = [$entry, $dossier->getDossierDate()];
            }
        }
        $inside = array_values(array_filter($dossiers, static fn (Dossier $dossier): bool => isset($spans[(int) $dossier->getId()])));
        $settings = $this->vat->settingsByDossier($inside);
        $transactions = \in_array(EReportingKind::Transactions, $kinds, true) ? $this->sources->transactionDays($spans) : [];
        // A dossier that opted for VAT on the debits transmits no payment.
        $invoices = \in_array(EReportingKind::Payments, $kinds, true) ? $this->sources->paidInvoicesOf(array_map(
            static fn (array $span): \DateTimeImmutable => $span[1],
            array_filter($spans, static fn (int $id): bool => !$settings[$id]->isServicesOnDebits(), \ARRAY_FILTER_USE_KEY),
        )) : [];
        $filings = [] === $inside ? [] : $this->filings->findOfDossiers($inside, $kinds);

        $calendars = [];
        foreach ($dossiers as $dossier) {
            $id = (int) $dossier->getId();
            $lines = [];
            foreach ($kinds as $kind) {
                $lines[$kind->value] = !isset($spans[$id]) ? [] : self::lines(
                    $spans[$id],
                    self::frequencyOf($settings[$id], $snapshots[$id], $kind),
                    EReportingKind::Payments === $kind ? self::paymentDays($dossier, $invoices[$id] ?? [], $spans[$id], $settings[$id]->isServicesOnDebits()) : $transactions[$id] ?? [],
                    array_values(array_filter($filings[$id] ?? [], static fn (EReportingFiling $filing): bool => $kind === $filing->getKind())),
                );
            }
            $calendars[$id] = ['entry' => $entered[$id]?->eReportingFrom, 'calendars' => $lines];
        }

        return $calendars;
    }

    /**
     * The days a period may transmit a payment of.
     *
     * @param list<EReportingPaidInvoice>                 $invoices
     * @param array{\DateTimeImmutable, \DateTimeImmutable} $span
     *
     * @return list<\DateTimeImmutable>
     */
    private static function paymentDays(Dossier $dossier, array $invoices, array $span, bool $debits): array
    {
        $content = EReportingPayments::of($invoices, $span[0], $span[1], $dossier->getCompany()->getSiren(), $debits);

        return [
            ...array_map(static fn (EReportingB2cPaymentLine $line): \DateTimeImmutable => $line->day, $content->b2cPayments),
            ...array_map(static fn (EReportingPaymentLine $line): \DateTimeImmutable => $line->paidOn, $content->internationalPayments),
        ];
    }

    /**
     * The periods of a span, newest first.
     *
     * @param array{\DateTimeImmutable, \DateTimeImmutable} $span
     * @param list<\DateTimeImmutable>                     $days    those with something to transmit
     * @param list<EReportingFiling>                       $filings of the kind, oldest first
     *
     * @return list<EReportingCalendarLine>
     */
    private static function lines(array $span, EReportingFrequency $frequency, array $days, array $filings): array
    {
        [$entry, $today] = $span;
        $periods = EReportingPeriods::between($entry, $today, $frequency);
        $deposited = [];
        $rejected = [];
        foreach ($filings as $filing) {
            $key = $filing->getPeriodStart()->format('Y-m-d');
            if ($filing->isDeposited()) {
                $deposited[$key] = $filing;
            } else {
                $rejected[$key] = ($rejected[$key] ?? 0) + 1;
            }
        }

        $rows = [];
        foreach (array_reverse($periods) as $period) {
            $hasOperations = [] !== array_filter($days, static fn (\DateTimeImmutable $day): bool => $period->contains($day));
            $rows[] = [
                'period' => $period,
                'state' => EReportingPeriods::state($period, $today, $hasOperations, isset($deposited[$period->key()])),
                'deposited' => $deposited[$period->key()] ?? null,
                'rejected' => $rejected[$period->key()] ?? 0,
            ];
        }

        return $rows;
    }

    /** The period of a kind a key names (its first day), if it is one of the calendar's; null otherwise. */
    public function period(Dossier $dossier, string $key, EReportingKind $kind = EReportingKind::Transactions): ?EReportingPeriod
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $key);
        $entry = $this->entryDay($dossier);
        if (false === $day || $day->format('Y-m-d') !== $key || null === $entry || $day > $dossier->getDossierDate()) {
            return null;
        }
        $period = EReportingPeriods::containing($day, $this->frequency($dossier, $kind));

        return $period->key() === $key && $period->end >= $entry ? $period : null;
    }

    /** A period's preparation: what it transmits with the draft's choices, and what the platform would say today. */
    public function sheet(Dossier $dossier, EReportingPeriod $period, EReportingKind $kind = EReportingKind::Transactions): EReportingSheet
    {
        $preparation = EReportingKind::Transactions === $kind ? $this->preparationOf($dossier, $period) : null;
        $content = $this->content($dossier, $period, $preparation?->getCategories() ?? [], $kind);
        $filings = array_values(array_filter($this->filings->findOfDossier($dossier, $kind), static fn (EReportingFiling $filing): bool => $filing->getPeriodStart()->format('Y-m-d') === $period->key()));
        $deposited = array_values(array_filter($filings, static fn (EReportingFiling $filing): bool => $filing->isDeposited()))[0] ?? null;
        $today = $dossier->getDossierDate();

        return new EReportingSheet(
            $kind,
            $period,
            EReportingPeriods::state($period, $today, !$content->isEmpty(), null !== $deposited),
            $content,
            $preparation,
            $filings,
            $deposited,
            $content->isEmpty() ? [] : EReportingControls::check($content, $period, $today, $deposited?->getNumber(), $this->codes->rejectionReasons()),
        );
    }

    /**
     * Saves the draft (F10): the category chosen for each foreign purchase of the period, among LB, PS, LBPS.
     *
     * @param array<string, string> $categories a purchase's key => the category chosen
     *
     * @return array<string, string> field => fault; empty when saved
     */
    public function saveDraft(Dossier $dossier, EReportingPeriod $period, array $categories, User|string $by): array
    {
        if (null !== $this->filings->findDeposited($dossier, EReportingKind::Transactions, $period->start)) {
            return ['period' => 'La période est déjà transmise : sa préparation ne se modifie plus.'];
        }
        $keys = array_map(static fn (EReportingPurchase $purchase): string => $purchase->key(), $this->purchasesOf($dossier, $period));
        $chosen = [];
        $errors = [];
        foreach ($categories as $key => $category) {
            if (!\in_array($key, $keys, true)) {
                continue;
            }
            if (!\in_array($category, self::CATEGORIES, true)) {
                $errors[$key] = 'Une catégorie parmi LB, PS et LBPS.';
                continue;
            }
            $chosen[$key] = $category;
        }
        if ([] !== $errors) {
            return $errors;
        }
        $on = $dossier->getDossierDate();
        $preparation = $this->preparationOf($dossier, $period);
        if (null === $preparation) {
            $preparation = new EReportingPreparation($dossier, EReportingKind::Transactions, $period->start, $on);
            $this->entityManager->persist($preparation);
        }
        $preparation->save($chosen, $on, $by instanceof User ? $by : null);
        $this->audit->inDossier($dossier, AuditAction::EReportingPrepared, $by, \sprintf('Préparation de l’e-reporting enregistrée (%s)', $period->label()), ['period' => $period->key()]);
        $this->entityManager->flush();

        return [];
    }

    /** Deposits a period's transactions or payments on the simulated platform (Ctrl Entrée). */
    public function file(Dossier $dossier, EReportingPeriod $period, User|string $by, EReportingKind $kind = EReportingKind::Transactions): EReportingOutcome
    {
        $preparation = EReportingKind::Transactions === $kind ? $this->preparationOf($dossier, $period) : null;
        $content = $this->content($dossier, $period, $preparation?->getCategories() ?? [], $kind);
        if ($content->isEmpty()) {
            return EReportingOutcome::refused(EReportingKind::Payments === $kind
                ? 'Rien à transmettre : aucun encaissement d’une facture à TVA sur les encaissements, ni d’un particulier, ni d’un professionnel établi hors de France, sur la période.'
                : 'Rien à transmettre : la période ne compte ni vente à un particulier, ni opération avec un professionnel établi hors de France.');
        }
        $on = $dossier->getDossierDate();
        $stops = Assistance::at($this->levels->for($dossier))->previewsPlatformRejections();
        $faults = $this->faults($dossier, $kind, $period, $content, $on);
        if ([] !== $faults && $stops) {
            return EReportingOutcome::stopped($faults);
        }

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($dossier, LockMode::PESSIMISTIC_WRITE);
            $faults = $this->faults($dossier, $kind, $period, $content, $on);
            if ([] !== $faults && $stops) {
                $connection->rollBack();

                return EReportingOutcome::stopped($faults);
            }
            $year = (int) $on->format('Y');
            $number = \sprintf('ER-%d-%06d', $year, $this->filings->countInYear($dossier, $year) + 1);
            $filing = new EReportingFiling($dossier, $kind, $period->start, $period->end, $number, $content, $on, $period->dueOn, $faults, $by instanceof User ? $by : null);
            $this->entityManager->persist($filing);
            if ([] === $faults) {
                $this->audit->inDossier($dossier, AuditAction::EReportingFiled, $by, \sprintf('E-reporting %s déposé (%s, %s, transmission %s)', $period->label(), $kind->data(), $period->span(), $number), ['kind' => $kind->value, 'period' => $period->key(), 'number' => $number]);
            } else {
                $this->audit->inDossier($dossier, AuditAction::EReportingRejected, $by, \sprintf('E-reporting %s rejeté par la plateforme agréée (%s, transmission %s, %s)', $period->label(), $kind->data(), $number, implode(', ', array_map(static fn (PortalFault $fault): string => $fault->code, $faults))), ['kind' => $kind->value, 'period' => $period->key(), 'number' => $number]);
            }
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $failure) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $failure;
        }

        return EReportingOutcome::kept($filing);
    }

    /** A transmission by its number. */
    public function filing(Dossier $dossier, string $number): ?EReportingFiling
    {
        return $this->filings->findOneByNumber($dossier, $number);
    }

    /**
     * What a period transmits from the dossier's entry into the e-reporting: its sales and foreign purchases, the
     * draft's categories applied, or its payments.
     *
     * @param array<string, string> $categories
     */
    public function content(Dossier $dossier, EReportingPeriod $period, array $categories, EReportingKind $kind = EReportingKind::Transactions): EReportingContent
    {
        [$from, $to] = $this->span($dossier, $period);
        if (EReportingKind::Payments === $kind) {
            return null === $from ? new EReportingContent($dossier->getCompany()->getSiren(), $this->optedForDebits($dossier), [], []) : $this->payments($dossier, $from, $to);
        }

        return EReportingTransactions::of(
            null === $from ? [] : $this->sources->sales($dossier, $from, $to),
            $this->purchasesOf($dossier, $period),
            $categories,
            $dossier->getCompany()->getSiren(),
            $this->vat->settingsOf($dossier)->isServicesOnDebits(),
        );
    }

    /** The payments received between two days, as EReportingPayments reads them. */
    private function payments(Dossier $dossier, \DateTimeImmutable $from, \DateTimeImmutable $to): EReportingContent
    {
        $debits = $this->optedForDebits($dossier);

        return EReportingPayments::of($debits ? [] : $this->sources->paidInvoices($dossier, $to), $from, $to, $dossier->getCompany()->getSiren(), $debits);
    }

    /** @return list<PortalFault> */
    private function faults(Dossier $dossier, EReportingKind $kind, EReportingPeriod $period, EReportingContent $content, \DateTimeImmutable $on): array
    {
        $deposited = $this->filings->findDeposited($dossier, $kind, $period->start);

        return EReportingControls::check($content, $period, $on, $deposited?->getNumber(), $this->codes->rejectionReasons());
    }

    /** @return list<EReportingPurchase> */
    private function purchasesOf(Dossier $dossier, EReportingPeriod $period): array
    {
        [$from, $to] = $this->span($dossier, $period);

        return null === $from ? [] : $this->sources->purchases($dossier, $from, $to, $this->regulatory->of($dossier)->at($to));
    }

    /** @return array{?\DateTimeImmutable, \DateTimeImmutable} the period's days from the entry into the e-reporting; null when it is all before */
    private function span(Dossier $dossier, EReportingPeriod $period): array
    {
        $entry = $this->entryDay($dossier);
        if (null === $entry || $entry > $period->end) {
            return [null, $period->end];
        }

        return [max($entry, $period->start), $period->end];
    }

    private function preparationOf(Dossier $dossier, EReportingPeriod $period): ?EReportingPreparation
    {
        return $this->preparations->findOneBy(['dossier' => $dossier, 'kind' => EReportingKind::Transactions, 'periodStart' => $period->start]);
    }
}
