<?php

declare(strict_types=1);

namespace App\Service\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\Sales\SalesDocument;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\EReportingStatus;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\Sales\SalesDocumentState;
use App\Repository\EInvoicing\EInvoiceRepository;
use App\Repository\EInvoicing\EInvoiceStatusRepository;
use App\Repository\EInvoicing\EReportingFilingRepository;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\EReporting\EReportingB2cLine;
use App\Service\EInvoicing\EReporting\EReportingB2cPaymentLine;
use App\Service\EInvoicing\EReporting\EReportingInternationalLine;
use App\Service\EInvoicing\EReporting\EReportingPaymentLine;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a dossier did on the simulated platform, in numbers and codes (lot 6, step 6.3j2): the invoices it deposited
 * (number, customer, rejected or refused, cancelled by an internal credit note), the invoices it received with the
 * buyer's answer it gave (the last of approved, partly approved, disputed, refused) and the motive of a refusal,
 * and the e-reporting periods it filed and had accepted (300), each with its lines. Since step 12.2, also the invoices
 * it cancelled by an internal credit note, its 209 « Complétée » and its 212 « Encaissée »: three parts absent of what
 * was recorded before, and then compared by nobody. Read alike in a mission's
 * answer-key copy - which the answer key records - and in a student's copy - which the correction compares -,
 * inside the dossier's context, in a fixed number of queries. `keys()` and `outside()` are pure: what the copy
 * held when it was made is left out on both sides, as the answer key's entries leave out its baseline.
 *
 * @phpstan-type IssuedFact array{number: string, customer: string, rejected: ?string, closed: bool, cancelled: bool}
 * @phpstan-type ReceivedFact array{number: string, seller: string, supplier: string, answer: ?int, reason: ?string}
 * @phpstan-type B2cFact array{day: string, category: string, rate: string, base: int, vat: int}
 * @phpstan-type InternationalFact array{direction: string, number: string, date: string, category: ?string, base: int, vat: int}
 * @phpstan-type B2cPaymentFact array{day: string, rate: string, amount: int}
 * @phpstan-type PaymentFact array{number: string, paidOn: string, amount: int}
 * @phpstan-type FilingFact array{number: string, kind: string, start: string, end: string, filedOn: string, dueOn: string, b2c: list<B2cFact>, international: list<InternationalFact>, b2cPayments: list<B2cPaymentFact>, internationalPayments: list<PaymentFact>}
 * @phpstan-type StatusFact array{key: string, number: string, customer: string}
 * @phpstan-type CollectionFact array{key: string, number: string, customer: string, paidOn: string, amounts: array<string, int>}
 * @phpstan-type Facts array{issued: list<IssuedFact>, received: list<ReceivedFact>, filings: list<FilingFact>, cancelled?: list<StatusFact>, completed?: list<StatusFact>, collected?: list<CollectionFact>}
 * @phpstan-type FactKeys array{issued: list<string>, received: list<string>, filings: list<string>, cancelled?: list<string>, completed?: list<string>, collected?: list<string>}
 */
final readonly class EInvoicingFacts
{
    /** The buyer's statuses that answer a received invoice. */
    public const array ANSWERS = [LifecycleStatus::Approved, LifecycleStatus::PartlyApproved, LifecycleStatus::Disputed, LifecycleStatus::Refused];

    public function __construct(
        private EInvoiceRepository $einvoices,
        private EInvoiceStatusRepository $statuses,
        private EReportingFilingRepository $filings,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @return Facts inside the dossier's context */
    public function of(Dossier $dossier): array
    {
        $byInvoice = [];
        foreach ($this->statuses->findOfDossier($dossier) as $status) {
            $byInvoice[(int) $status->getEinvoice()->getId()][] = $status;
        }
        $cancelled = $this->cancelled($dossier);

        $issued = $cancellations = $completed = $collected = [];
        foreach ($this->einvoices->findIssuedOf($dossier) as $einvoice) {
            $statuses = $byInvoice[(int) $einvoice->getId()] ?? [];
            $rejected = null;
            foreach ($statuses as $status) {
                if (LifecycleStatus::Rejected === $status->getCode()) {
                    $rejected = $status->getReasonCode() ?? '';
                }
            }
            $document = $einvoice->getSalesDocument();
            $named = ['number' => $einvoice->getNumber(), 'customer' => $document?->getCustomer()->getCode() ?? ''];
            if (isset($cancelled[(int) $document?->getId()])) {
                $cancellations[] = ['key' => $named['number']] + $named;
            }
            // A second 209 or 212 of the same invoice is another gesture: each is named by its rank.
            $rank = 0;
            foreach ($statuses as $status) {
                if (LifecycleStatus::Completed === $status->getCode()) {
                    $completed[] = ['key' => $named['number'].'#'.++$rank] + $named;
                }
            }
            $rank = 0;
            foreach ($statuses as $status) {
                if (LifecycleStatus::Collected === $status->getCode()) {
                    $amounts = $status->getCollected() ?? [];
                    ksort($amounts);
                    $collected[] = ['key' => $named['number'].'#'.++$rank] + $named + ['paidOn' => ($status->getPaidOn() ?? $status->getPostedOn())->format('Y-m-d'), 'amounts' => $amounts];
                }
            }
            $issued[] = $named + [
                'rejected' => $rejected,
                'closed' => EInvoicePlatform::isClosed($statuses),
                'cancelled' => isset($cancelled[(int) $document?->getId()]),
            ];
        }

        $received = [];
        foreach ($this->einvoices->findReceivedOf($dossier) as $einvoice) {
            $answer = null;
            foreach ($byInvoice[(int) $einvoice->getId()] ?? [] as $status) {
                if (\in_array($status->getCode(), self::ANSWERS, true)) {
                    $answer = $status;
                }
            }
            $received[] = [
                'number' => $einvoice->getNumber(),
                'seller' => $einvoice->getSellerSiren(),
                'supplier' => $einvoice->getDocument()?->getThirdParty()?->getName() ?? CiiInvoiceReader::read($einvoice->getXml())->seller->name,
                'answer' => $answer?->getCode()->value,
                'reason' => $answer instanceof EInvoiceStatus && LifecycleStatus::Refused === $answer->getCode() ? $answer->getReasonCode() : null,
            ];
        }

        $filings = [];
        foreach (EReportingKind::cases() as $kind) {
            foreach ($this->filings->findOfDossier($dossier, $kind) as $filing) {
                if (EReportingStatus::Deposited !== $filing->getStatus()) {
                    continue;
                }
                $content = $filing->getContent();
                $filings[] = [
                    'number' => $filing->getNumber(),
                    'kind' => $kind->value,
                    'start' => $filing->getPeriodStart()->format('Y-m-d'),
                    'end' => $filing->getPeriodEnd()->format('Y-m-d'),
                    'filedOn' => $filing->getFiledOn()->format('Y-m-d'),
                    'dueOn' => $filing->getDueOn()->format('Y-m-d'),
                    'b2c' => array_map(static fn (EReportingB2cLine $line): array => ['day' => $line->day->format('Y-m-d'), 'category' => $line->category, 'rate' => $line->rate, 'base' => $line->base->cents, 'vat' => $line->vat->cents], $content->b2c),
                    'international' => array_map(static fn (EReportingInternationalLine $line): array => ['direction' => $line->direction, 'number' => $line->number, 'date' => $line->date->format('Y-m-d'), 'category' => $line->category, 'base' => $line->base()->cents, 'vat' => $line->vat()->cents], $content->international),
                    'b2cPayments' => array_map(static fn (EReportingB2cPaymentLine $line): array => ['day' => $line->day->format('Y-m-d'), 'rate' => $line->rate, 'amount' => $line->amount->cents], $content->b2cPayments),
                    'internationalPayments' => array_map(static fn (EReportingPaymentLine $line): array => ['number' => $line->number, 'paidOn' => $line->paidOn->format('Y-m-d'), 'amount' => $line->amount()->cents], $content->internationalPayments),
                ];
            }
        }

        return ['issued' => $issued, 'received' => $received, 'filings' => $filings, 'cancelled' => $cancellations, 'completed' => $completed, 'collected' => $collected];
    }

    /**
     * What a copy holds when it is made, by key: the invoices deposited (number), the received invoices already
     * answered (number and seller), the transmissions accepted (number), the invoices cancelled, the 209 and the 212 sent.
     *
     * @param Facts $facts
     *
     * @return FactKeys
     */
    public static function keys(array $facts): array
    {
        return [
            'issued' => array_column($facts['issued'], 'number'),
            'received' => array_values(array_map(static fn (array $one): string => $one['number'].'|'.$one['seller'], array_filter($facts['received'], static fn (array $one): bool => null !== $one['answer']))),
            'filings' => array_column($facts['filings'], 'number'),
            'cancelled' => array_column($facts['cancelled'] ?? [], 'key'),
            'completed' => array_column($facts['completed'] ?? [], 'key'),
            'collected' => array_column($facts['collected'] ?? [], 'key'),
        ];
    }

    /**
     * The facts the keys do not name. A part the keys know nothing of (recorded before step 12.2) is left out whole:
     * what the copy held then cannot be told from what was done in it.
     *
     * @param Facts    $facts
     * @param FactKeys $keys
     *
     * @return Facts
     */
    public static function outside(array $facts, array $keys): array
    {
        $issued = array_flip($keys['issued']);
        $received = array_flip($keys['received']);
        $filings = array_flip($keys['filings']);

        $outside = [
            'issued' => array_values(array_filter($facts['issued'], static fn (array $one): bool => !isset($issued[$one['number']]))),
            'received' => array_values(array_filter($facts['received'], static fn (array $one): bool => !isset($received[$one['number'].'|'.$one['seller']]))),
            'filings' => array_values(array_filter($facts['filings'], static fn (array $one): bool => !isset($filings[$one['number']]))),
        ];
        if (isset($keys['cancelled'], $keys['completed'], $keys['collected'])) {
            [$cancelled, $completed, $collected] = array_map(array_flip(...), [$keys['cancelled'], $keys['completed'], $keys['collected']]);
            $outside['cancelled'] = array_values(array_filter($facts['cancelled'] ?? [], static fn (array $one): bool => !isset($cancelled[$one['key']])));
            $outside['completed'] = array_values(array_filter($facts['completed'] ?? [], static fn (array $one): bool => !isset($completed[$one['key']])));
            $outside['collected'] = array_values(array_filter($facts['collected'] ?? [], static fn (array $one): bool => !isset($collected[$one['key']])));
        }

        return $outside;
    }

    /**
     * The sales documents a validated internal credit note cancels.
     *
     * @return array<int, true>
     */
    private function cancelled(Dossier $dossier): array
    {
        /** @var list<array{source: int|string|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(s.source) AS source')->from(SalesDocument::class, 's')
            ->andWhere('s.dossier = :dossier')->setParameter('dossier', $dossier)
            ->andWhere('s.internalCancellation = true')
            ->andWhere('s.state = :validated')->setParameter('validated', SalesDocumentState::Validated)
            ->getQuery()->getArrayResult();
        $cancelled = [];
        foreach ($rows as $row) {
            if (null !== $row['source']) {
                $cancelled[(int) $row['source']] = true;
            }
        }

        return $cancelled;
    }
}
