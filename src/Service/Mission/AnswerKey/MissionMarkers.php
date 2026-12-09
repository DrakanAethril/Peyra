<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Document\DocumentRepository;
use App\Repository\Sales\SalesDocumentRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Closing\Inventory\LoanDates;
use App\Service\Document\Preparation\PiecePreparation;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Shared\DateValue;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Tax\Vat\VatReturns;

/**
 * The markers of a mission's texts replaced by what they cite, in the French format (conception § 17.3.6, step 10.9), read
 * in the dossier the mission starts from - its answer key's copy once the setup is played - in its context:
 *
 * - `achat:<fournisseur>:<numéro>:ht|tva|ttc` - the pièce's right totals (its answer key's reading, not the errors
 *   slipped in), else a purchase of the construction no pièce carries (MissionMarkerFacts);
 * - `vente:<ref>:numero|ht|tva|ttc` - the commercial document the `ref` was numbered;
 * - `solde:<compte>[:<auxiliaire>]:<date>` - the account's (or the third party's) balance from the exercise's start to
 *   that day, brouillard included, without its sign;
 * - `net:<matricule>:<AAAA-MM>` - the net to pay of the validated payslip;
 * - `tva:<AAAA-MM>:a_payer` - the VAT due the month's return declares, in whole euros as the CA3 does;
 * - `emprunt:<code>:capital_restant:<date>` - the capital still owed after the last instalment on or before that day.
 *
 * Reads only. A marker that does not resolve is thrown, in a French sentence: the validator let through only markers
 * that name what the construction has, so it is a fault of Peyra or a return left undone (`vat_left`).
 */
final readonly class MissionMarkers
{
    public const string PATTERN = '/\{\{([^{}]*)\}\}/u';

    public function __construct(
        private DocumentRepository $documents,
        private PiecePreparation $preparation,
        private SalesDocumentRepository $sales,
        private AccountRepository $accounts,
        private ThirdPartyRepository $thirdParties,
        private LedgerReader $ledger,
        private PayrollStatementsReader $statements,
        private VatReturns $vatReturns,
    ) {
    }

    /** @throws \InvalidArgumentException */
    public function resolve(Dossier $dossier, string $text, MissionMarkerFacts $facts): string
    {
        return (string) preg_replace_callback(self::PATTERN, function (array $match) use ($dossier, $facts): string {
            $marker = $match[1];
            $value = $this->value($dossier, explode(':', $marker), $facts);
            if (\is_string($value)) {
                return $value;
            }

            return FrenchFormat::amount($value ?? throw new \InvalidArgumentException(\sprintf('Le marqueur « {{%s}} » ne se résout pas dans le dossier.', $marker)));
        }, $text);
    }

    /** @param list<string> $parts */
    private function value(Dossier $dossier, array $parts, MissionMarkerFacts $facts): Money|string|null
    {
        $name = array_shift($parts);

        return match ($name) {
            'achat' => 3 === \count($parts) ? $this->purchase($dossier, $parts[0], $parts[1], $parts[2], $facts) : null,
            'vente' => 2 === \count($parts) ? $this->sale($dossier, $parts[0], $parts[1], $facts) : null,
            'solde' => \in_array(\count($parts), [2, 3], true) ? $this->balance($dossier, $parts[0], 3 === \count($parts) ? $parts[1] : null, $parts[\count($parts) - 1]) : null,
            'net' => 2 === \count($parts) ? $this->net($dossier, $parts[0], $parts[1]) : null,
            'tva' => 2 === \count($parts) && 'a_payer' === $parts[1] ? $this->vat($dossier, $parts[0]) : null,
            'emprunt' => 3 === \count($parts) && 'capital_restant' === $parts[1] ? self::owed($facts, $parts[0], $parts[2]) : null,
            default => null,
        };
    }

    private function purchase(Dossier $dossier, string $supplier, string $number, string $part, MissionMarkerFacts $facts): ?Money
    {
        $piece = array_find($this->documents->findAllInDossier($dossier), static fn (Document $document): bool => null === $document->getDuplicateOf() && $number === $document->getNumber() && $supplier === $document->getThirdParty()?->getCode());
        if (null !== $piece) {
            $reading = $this->preparation->answerKey($piece)->reading;

            return match ($part) {
                'ht' => $reading->totalExcludingTax,
                'tva' => $reading->totalVat,
                'ttc' => $reading->totalIncludingTax,
                default => null,
            };
        }

        return $facts->purchases[$supplier.'|'.$number][$part] ?? null;
    }

    private function sale(Dossier $dossier, string $ref, string $part, MissionMarkerFacts $facts): Money|string|null
    {
        $number = $facts->refs[$ref] ?? null;
        if (null === $number || 'numero' === $part) {
            return $number;
        }
        $totals = $this->sales->findOneBy(['dossier' => $dossier, 'number' => $number])?->getTotals();

        return match ($part) {
            'ht' => $totals?->excludingTax,
            'tva' => $totals?->vat,
            'ttc' => $totals?->includingTax,
            default => null,
        };
    }

    private function balance(Dossier $dossier, string $number, ?string $auxiliary, string $date): ?Money
    {
        $day = self::day($date);
        $account = $this->accounts->findOneByNumber($dossier, $number);
        if (null === $day || null === $account) {
            return null;
        }
        $from = $this->ledger->exerciseStart($dossier, $day);
        if (null === $auxiliary) {
            return $this->ledger->accountBalance($account, $from, $day, EntryScope::WithDrafts)->balance()->abs();
        }
        $party = $this->thirdParties->findOneByCode($dossier, $auxiliary);

        return null === $party ? null : $this->ledger->thirdPartyBalance($party, $from, $day, EntryScope::WithDrafts)->balance()->abs();
    }

    private function net(Dossier $dossier, string $number, string $month): ?Money
    {
        if (1 !== preg_match('/^\d{4}-\d{2}$/', $month)) {
            return null;
        }
        foreach ($this->statements->of($dossier, new \DateTimeImmutable($month.'-01'))->payslips as $payslip) {
            if ($payslip->number === $number) {
                return $payslip->payslip->totals->netPay;
            }
        }

        return null;
    }

    private function vat(Dossier $dossier, string $month): ?Money
    {
        foreach ($this->vatReturns->periods($dossier) as $row) {
            if ($row['period']->start->format('Y-m') === $month && null !== $row['due']) {
                return Money::cents(100 * $row['due']);
            }
        }

        return null;
    }

    private static function owed(MissionMarkerFacts $facts, string $code, string $date): ?Money
    {
        $loan = $facts->loans[$code] ?? null;
        $day = self::day($date);
        if (null === $loan || null === $day) {
            return null;
        }
        if ($day < $loan['released']) {
            return Money::zero();
        }
        $owed = $loan['schedule']->capital;
        foreach ($loan['schedule']->rows as $row) {
            if (LoanDates::after($loan['first'], $row->period - 1) <= $day) {
                $owed = $row->closing;
            }
        }

        return $owed;
    }

    private static function day(string $text): ?\DateTimeImmutable
    {
        return 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) ? DateValue::parse($text) : null;
    }
}
