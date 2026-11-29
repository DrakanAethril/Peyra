<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

use App\Entity\Accounting\Account;
use App\Entity\Accounting\Entry;
use App\Entity\Accounting\EntryLine;
use App\Entity\Accounting\Journal;
use App\Entity\Assets\FixedAsset;
use App\Entity\Banking\Payment;
use App\Entity\Dossier\Dossier;
use App\Entity\Inventory\Article;
use App\Entity\Inventory\StockMovement;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\MonthlyPayslip;
use App\Entity\Sales\SalesDocument;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\EntryState;
use App\Enum\Accounting\JournalType;
use App\Enum\Assets\DepreciationMethod;
use App\Enum\Banking\PaymentDirection;
use App\Enum\Inventory\StockMovementKind;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\PayslipStatus;
use App\Enum\Payroll\Sex;
use App\Enum\Sales\SalesDocumentState;
use App\Enum\Sales\SalesDocumentType;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The dossier projected onto the teaching schema (step 5.6, conception § 7): its rows, table by
 * table, in TeachingSchema's columns - read through the ORM in the dossier's context, so the
 * dossier filter holds. Amounts become euros written as exact decimal texts (« 1234.50 »), dates
 * « AAAA-MM-JJ », a choice its French word. Nothing of the application's own tables leaves: a row
 * here is what a student may read of their dossier anyway.
 *
 * @phpstan-type Row array<string, int|string|null>
 */
final readonly class SqlProjection
{
    private const array SALES_TYPES = [SalesDocumentType::Invoice, SalesDocumentType::CreditNote, SalesDocumentType::Deposit];

    public function __construct(private EntityManagerInterface $entityManager, private DossierContext $context)
    {
    }

    /** @return array<string, list<Row>> by table, in TeachingSchema's order */
    public function rows(Dossier $dossier): array
    {
        return $this->context->within($dossier, fn (): array => [
            'compte' => array_map(static fn (Account $account): array => [
                'numero' => $account->getNumber(),
                'intitule' => $account->getLabel(),
                'classe' => $account->getClassDigit(),
                'lettrable' => (int) $account->isLettrable(),
                'collectif' => (int) $account->isCollective(),
            ], $this->all(Account::class, 'x.number')),
            'journal' => array_map(static fn (Journal $journal): array => [
                'code' => $journal->getCode(),
                'intitule' => $journal->getLabel(),
                'type' => self::journalType($journal->getType()),
                'compte_contrepartie' => $journal->getCounterpartAccount()?->getNumber(),
            ], $this->all(Journal::class, 'x.code')),
            'tiers' => array_map(static fn (ThirdParty $party): array => [
                'id' => (int) $party->getId(),
                'code' => $party->getCode(),
                'nom' => $party->getName(),
                'type' => $party->getKind()->csvValue(),
                'compte' => $party->getAccount()?->getNumber(),
                'code_auxiliaire' => $party->getAuxiliaryCode(),
                'siren' => $party->getSiren(),
                'ville' => $party->getCity(),
                'mode_reglement' => $party->getPaymentMethod()->csvValue(),
            ], $this->all(ThirdParty::class, 'x.code')),
            'ecriture' => array_map(static fn (Entry $entry): array => [
                'id' => (int) $entry->getId(),
                'journal' => $entry->getJournal()->getCode(),
                'numero' => $entry->getNumberLabel(),
                'date' => $entry->getEntryDate()->format('Y-m-d'),
                'piece' => $entry->getDocument(),
                'libelle' => $entry->getLabel(),
                'etat' => EntryState::Validated === $entry->getState() ? 'validee' : 'brouillard',
                'contrepassation_de' => $entry->getReversalOf()?->getId(),
            ], $this->all(Entry::class, 'x.entryDate, x.id')),
            'ligne_ecriture' => array_map(static fn (EntryLine $line): array => [
                'id' => (int) $line->getId(),
                'ecriture_id' => (int) $line->getEntry()->getId(),
                'compte' => $line->getAccount()->getNumber(),
                'tiers_id' => $line->getThirdParty()?->getId(),
                'libelle' => $line->getLabel(),
                'debit' => self::euros($line->getDebit()),
                'credit' => self::euros($line->getCredit()),
                'echeance' => $line->getDueDate()?->format('Y-m-d'),
                'lettrage' => $line->getLetter(),
            ], $this->all(EntryLine::class, 'x.id')),
            ...$this->commerce(),
            ...$this->payroll(),
            'immobilisation' => array_map(static fn (FixedAsset $asset): array => [
                'id' => (int) $asset->getId(),
                'code' => $asset->getCode(),
                'designation' => $asset->getLabel(),
                'compte' => $asset->getAccount()->getNumber(),
                'date_acquisition' => $asset->getAcquiredOn()->format('Y-m-d'),
                'date_mise_en_service' => $asset->getInServiceOn()->format('Y-m-d'),
                'valeur_origine' => self::euros($asset->getCost()),
                'mode_amortissement' => self::method($asset->getMethod()),
                'duree' => $asset->getYears(),
                'date_cession' => $asset->getDisposedOn()?->format('Y-m-d'),
                'prix_cession' => null === $asset->getDisposedOn() ? null : self::euros($asset->getDisposalPrice()),
            ], $this->all(FixedAsset::class, 'x.code')),
        ]);
    }

    /** Euros as an exact decimal text: « 1234.50 », « -12.00 ». */
    public static function euros(Money $money): string
    {
        return (string) $money->toDecimal();
    }

    /** @return array<string, list<Row>> article, facture, ligne_facture, reglement, mouvement_stock */
    private function commerce(): array
    {
        $articles = $this->all(Article::class, 'x.code');
        $articleIds = [];
        foreach ($articles as $article) {
            $articleIds[$article->getCode()] = (int) $article->getId();
        }
        $invoices = [];
        $lines = [];
        foreach ($this->all(SalesDocument::class, 'x.date, x.id') as $document) {
            if (SalesDocumentState::Validated !== $document->getState() || !\in_array($document->getType(), self::SALES_TYPES, true)) {
                continue;
            }
            $totals = $document->getTotals();
            $invoices[] = [
                'id' => (int) $document->getId(),
                'numero' => $document->getNumber(),
                'type' => match ($document->getType()) {
                    SalesDocumentType::CreditNote => 'avoir',
                    SalesDocumentType::Deposit => 'acompte',
                    default => 'facture',
                },
                'date' => $document->getDate()->format('Y-m-d'),
                'tiers_id' => (int) $document->getThirdParty()->getId(),
                'echeance' => $document->getDueDate()?->format('Y-m-d'),
                'reference' => $document->getReference(),
                'total_ht' => self::euros($totals->excludingTax),
                'tva' => self::euros($totals->vat),
                'total_ttc' => self::euros($totals->includingTax),
                'ecriture_id' => $document->getEntry()?->getId(),
            ];
            foreach ($document->getLines() as $rank => $line) {
                $lines[] = [
                    'id' => \count($lines) + 1,
                    'facture_id' => (int) $document->getId(),
                    'rang' => $rank + 1,
                    'article_id' => null === $line->article ? null : ($articleIds[$line->article] ?? null),
                    'designation' => $line->designation,
                    'quantite' => (string) $line->quantity,
                    'prix_unitaire_ht' => self::euros($line->unitPrice),
                    'remise' => null === $line->discount || $line->discount->isZero() ? null : (string) $line->discount,
                    'montant_ht' => self::euros($line->net()),
                    'taux_tva' => $line->rate,
                ];
            }
        }

        return [
            'article' => array_map(static fn (Article $article): array => [
                'id' => (int) $article->getId(),
                'code' => $article->getCode(),
                'designation' => $article->getDesignation(),
                'unite' => $article->getUnit(),
                'prix_vente_ht' => null === $article->getSalePrice() ? null : self::euros($article->getSalePrice()),
                'prix_achat_ht' => null === $article->getPurchasePrice() ? null : self::euros($article->getPurchasePrice()),
                'taux_tva' => $article->getVatRate(),
                'suivi_en_stock' => (int) $article->isStockTracked(),
                'stock_minimum' => null === $article->getMinimumStock() ? null : (string) $article->getMinimumStock(),
            ], $articles),
            'facture' => $invoices,
            'ligne_facture' => $lines,
            'reglement' => array_map(static fn (Payment $payment): array => [
                'id' => (int) $payment->getId(),
                'sens' => PaymentDirection::Receipt === $payment->getDirection() ? 'encaissement' : 'decaissement',
                'mode' => $payment->getMethod()->csvValue(),
                'tiers_id' => (int) $payment->getThirdParty()->getId(),
                'journal' => $payment->getJournal()->getCode(),
                'date' => $payment->getPaidOn()->format('Y-m-d'),
                'reference' => $payment->getReference(),
                'montant' => self::euros($payment->getAmount()),
                'echeance' => $payment->getDueOn()?->format('Y-m-d'),
                'ecriture_id' => $payment->getEntry()?->getId(),
            ], $this->all(Payment::class, 'x.paidOn, x.id')),
            'mouvement_stock' => array_map(static fn (StockMovement $movement): array => [
                'id' => (int) $movement->getId(),
                'article_id' => (int) $movement->getArticle()->getId(),
                'date' => $movement->getDate()->format('Y-m-d'),
                'type' => match ($movement->getKind()) {
                    StockMovementKind::Entry => 'entree',
                    StockMovementKind::Exit => 'sortie',
                    StockMovementKind::Transfer => 'transfert',
                    StockMovementKind::Adjustment => 'ajustement',
                },
                'quantite' => (string) $movement->getQuantity(),
                'valeur' => null === $movement->getValue() ? null : self::euros($movement->getValue()),
                'depot' => $movement->getLocation(),
                'libelle' => $movement->getLabel(),
            ], $this->all(StockMovement::class, 'x.date, x.id')),
        ];
    }

    /** @return array<string, list<Row>> salarie, bulletin */
    private function payroll(): array
    {
        $payslips = [];
        foreach ($this->all(MonthlyPayslip::class, 'x.month, x.id') as $payslip) {
            $frozen = $payslip->getFrozen();
            $figures = null === $frozen ? null : PayslipSnapshot::fromArray($frozen);
            $payslips[] = [
                'id' => (int) $payslip->getId(),
                'salarie_id' => (int) $payslip->getEmployee()->getId(),
                'mois' => $payslip->getMonth()->format('Y-m'),
                'etat' => match ($payslip->getStatus()) {
                    PayslipStatus::ToDo => 'a_faire',
                    PayslipStatus::Calculated => 'calcule',
                    PayslipStatus::Modified => 'modifie',
                    PayslipStatus::Validated => 'valide',
                },
                'brut' => null === $figures ? null : self::euros($figures->gross),
                'cotisations_salariales' => null === $figures ? null : self::euros($figures->totals->employeeContributions),
                'cotisations_patronales' => null === $figures ? null : self::euros($figures->totals->employerContributions),
                'net_imposable' => null === $figures ? null : self::euros($figures->totals->netTaxable),
                'net_a_payer' => null === $figures ? null : self::euros($figures->totals->netPay),
                'cout_employeur' => null === $figures ? null : self::euros($figures->totals->employerCost),
            ];
        }

        return [
            'salarie' => array_map(static fn (Employee $employee): array => [
                'id' => (int) $employee->getId(),
                'matricule' => $employee->getRegistrationNumber(),
                'nom' => $employee->getLastName(),
                'prenom' => $employee->getFirstName(),
                'sexe' => Sex::Male === $employee->getSex() ? 'H' : 'F',
                'date_naissance' => $employee->getBirthDate()->format('Y-m-d'),
                'contrat' => match ($employee->getContractType()) {
                    ContractType::Permanent => 'CDI',
                    ContractType::FixedTerm => 'CDD',
                    ContractType::Apprenticeship => 'apprentissage',
                },
                'date_entree' => $employee->getHiredOn()->format('Y-m-d'),
                'date_sortie' => $employee->getExitOn()?->format('Y-m-d'),
            ], $this->all(Employee::class, 'x.registrationNumber')),
            'bulletin' => $payslips,
        ];
    }

    /**
     * Every row of an entity in the dossier's context, in the order given.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function all(string $class, string $order): array
    {
        $builder = $this->entityManager->createQueryBuilder()->select('x')->from($class, 'x');
        foreach (explode(',', $order) as $field) {
            $builder->addOrderBy(trim($field));
        }
        /** @var list<T> $rows */
        $rows = $builder->getQuery()->getResult();

        return $rows;
    }

    private static function journalType(JournalType $type): string
    {
        return match ($type) {
            JournalType::Purchases => 'achats',
            JournalType::Sales => 'ventes',
            JournalType::Bank => 'banque',
            JournalType::Cash => 'caisse',
            JournalType::General => 'operations_diverses',
            JournalType::Opening => 'a_nouveaux',
        };
    }

    private static function method(DepreciationMethod $method): string
    {
        return match ($method) {
            DepreciationMethod::Linear => 'lineaire',
            DepreciationMethod::Declining => 'degressif',
            DepreciationMethod::Units => 'unites_oeuvre',
            DepreciationMethod::None => 'non_amortie',
        };
    }
}
