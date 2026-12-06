<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\EInvoicing\EReportingPreparation;
use App\Entity\Identity\User;
use App\Enum\Audit\AuditAction;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\EReportingPeriodState;
use App\Repository\EInvoicing\EReportingFilingRepository;
use App\Repository\EInvoicing\EReportingPreparationRepository;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Audit\AuditTrail;
use App\Service\EInvoicing\EInvoicingSettingsSheet;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Tax\Vat\VatReturns;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The only door of the e-reporting of transactions (lot 6, step 6.3h): the calendar of a dossier's periods, a
 * period's preparation, its draft saved (F10) and its deposit on the simulated platform (Ctrl Entrée), each write
 * on the audit trail. The deposit plays EReportingControls like an invoice's: at G and B a failure stops it and
 * nothing is kept, at A and 0 the transmission leaves and is kept with 301 Rejetée; under the dossier's lock, so
 * that two deposits of one period make one 300.
 */
final readonly class EReportingFilings
{
    public const string REGULATORY_KEY = 'fiscal.ereporting.transactions';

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

    /** How often its VAT regime transmits, on the dossier's date (dated value `fiscal.ereporting.transactions`). */
    public function frequency(Dossier $dossier): EReportingFrequency
    {
        $regime = $this->vat->settingsOf($dossier)->getRegime()->value;
        $regulatory = $this->regulatory->at($dossier->getDossierDate());
        $tree = $regulatory->value(self::REGULATORY_KEY)->getTree();
        $days = \is_array($tree) && \is_array($tree[$regime] ?? null) && \is_array($tree[$regime]['due_days'] ?? null) ? $tree[$regime]['due_days'] : [];

        return new EReportingFrequency(
            $regulatory->text(self::REGULATORY_KEY, $regime, 'period'),
            array_map(static fn (int|string $index): int => $regulatory->integer(self::REGULATORY_KEY, $regime, 'due_days', $index), array_keys($days)),
        );
    }

    /**
     * Every period from the dossier's entry into the e-reporting to its date, newest first, with where each stands
     * and its transmission accepted; empty before the entry. A fixed number of queries.
     *
     * @return list<array{period: EReportingPeriod, state: EReportingPeriodState, deposited: ?EReportingFiling, rejected: int}>
     */
    public function calendar(Dossier $dossier): array
    {
        $today = $dossier->getDossierDate();
        $entry = $this->entryDay($dossier);
        if (null === $entry || $entry > $today) {
            return [];
        }
        $periods = EReportingPeriods::between($entry, $today, $this->frequency($dossier));
        $days = [];
        foreach ($this->sources->sales($dossier, $entry, $today) as $sale) {
            if ($sale->individual || !$sale->isDomestic()) {
                $days[] = $sale->date;
            }
        }
        foreach ($this->sources->purchases($dossier, $entry, $today, $this->regulatory->at($today)) as $purchase) {
            $days[] = $purchase->date;
        }
        $deposited = [];
        $rejected = [];
        foreach ($this->filings->findOfDossier($dossier, EReportingKind::Transactions) as $filing) {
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

    /** The period a key names (its first day), if it is one of the calendar's; null otherwise. */
    public function period(Dossier $dossier, string $key): ?EReportingPeriod
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $key);
        $entry = $this->entryDay($dossier);
        if (false === $day || $day->format('Y-m-d') !== $key || null === $entry || $day > $dossier->getDossierDate()) {
            return null;
        }
        $period = EReportingPeriods::containing($day, $this->frequency($dossier));

        return $period->key() === $key && $period->end >= $entry ? $period : null;
    }

    /** A period's preparation: what it transmits with the draft's choices, and what the platform would say today. */
    public function sheet(Dossier $dossier, EReportingPeriod $period): EReportingSheet
    {
        $preparation = $this->preparationOf($dossier, $period);
        $content = $this->content($dossier, $period, $preparation?->getCategories() ?? []);
        $filings = array_values(array_filter($this->filings->findOfDossier($dossier, EReportingKind::Transactions), static fn (EReportingFiling $filing): bool => $filing->getPeriodStart()->format('Y-m-d') === $period->key()));
        $deposited = array_values(array_filter($filings, static fn (EReportingFiling $filing): bool => $filing->isDeposited()))[0] ?? null;
        $today = $dossier->getDossierDate();

        return new EReportingSheet(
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

    /** Deposits a period's transactions on the simulated platform (Ctrl Entrée). */
    public function file(Dossier $dossier, EReportingPeriod $period, User|string $by): EReportingOutcome
    {
        $preparation = $this->preparationOf($dossier, $period);
        $content = $this->content($dossier, $period, $preparation?->getCategories() ?? []);
        if ($content->isEmpty()) {
            return EReportingOutcome::refused('Rien à transmettre : la période ne compte ni vente à un particulier, ni opération avec un professionnel établi hors de France.');
        }
        $on = $dossier->getDossierDate();
        $stops = Assistance::at($this->levels->for($dossier))->previewsPlatformRejections();
        $faults = $this->faults($dossier, $period, $content, $on);
        if ([] !== $faults && $stops) {
            return EReportingOutcome::stopped($faults);
        }

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($dossier, LockMode::PESSIMISTIC_WRITE);
            $faults = $this->faults($dossier, $period, $content, $on);
            if ([] !== $faults && $stops) {
                $connection->rollBack();

                return EReportingOutcome::stopped($faults);
            }
            $year = (int) $on->format('Y');
            $number = \sprintf('ER-%d-%06d', $year, $this->filings->countInYear($dossier, $year) + 1);
            $filing = new EReportingFiling($dossier, EReportingKind::Transactions, $period->start, $period->end, $number, $content, $on, $period->dueOn, $faults, $by instanceof User ? $by : null);
            $this->entityManager->persist($filing);
            if ([] === $faults) {
                $this->audit->inDossier($dossier, AuditAction::EReportingFiled, $by, \sprintf('E-reporting %s déposé (%s, transmission %s)', $period->label(), $period->span(), $number), ['period' => $period->key(), 'number' => $number]);
            } else {
                $this->audit->inDossier($dossier, AuditAction::EReportingRejected, $by, \sprintf('E-reporting %s rejeté par la plateforme agréée (transmission %s, %s)', $period->label(), $number, implode(', ', array_map(static fn (PortalFault $fault): string => $fault->code, $faults))), ['period' => $period->key(), 'number' => $number]);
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
     * What a period transmits: its sales and foreign purchases from the dossier's entry into the e-reporting, the
     * draft's categories applied.
     *
     * @param array<string, string> $categories
     */
    public function content(Dossier $dossier, EReportingPeriod $period, array $categories): EReportingContent
    {
        [$from, $to] = $this->span($dossier, $period);

        return EReportingTransactions::of(
            null === $from ? [] : $this->sources->sales($dossier, $from, $to),
            $this->purchasesOf($dossier, $period),
            $categories,
            $dossier->getCompany()->getSiren(),
            $this->vat->settingsOf($dossier)->isServicesOnDebits(),
        );
    }

    /** @return list<PortalFault> */
    private function faults(Dossier $dossier, EReportingPeriod $period, EReportingContent $content, \DateTimeImmutable $on): array
    {
        $deposited = $this->filings->findDeposited($dossier, EReportingKind::Transactions, $period->start);

        return EReportingControls::check($content, $period, $on, $deposited?->getNumber(), $this->codes->rejectionReasons());
    }

    /** @return list<EReportingPurchase> */
    private function purchasesOf(Dossier $dossier, EReportingPeriod $period): array
    {
        [$from, $to] = $this->span($dossier, $period);

        return null === $from ? [] : $this->sources->purchases($dossier, $from, $to, $this->regulatory->at($to));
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
