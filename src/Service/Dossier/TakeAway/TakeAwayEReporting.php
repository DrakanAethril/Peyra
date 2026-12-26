<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EReportingFiling;
use App\Enum\EInvoicing\EReportingKind;
use App\Repository\EInvoicing\EReportingFilingRepository;
use App\Repository\Sales\TillReportRepository;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\EReporting\EReportingInternationalLine;
use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;
use App\Service\Shared\Money;

/**
 * The days of the till (« tickets Z ») and the e-reporting transmitted, as two spreadsheets of an archive (step 15.2):
 * they are on the e-reporting's screens and in no edition. A line per rate; the tickets from the dossier's entry into the
 * e-reporting to its date, the transmissions the platform accepted, as frozen on their acknowledgement - a rejection
 * transmitted nothing. Nothing more than those screens show: neither a day before the entry, nor what the till took for
 * others (TillReport::getCollectedForOthers()). Null when the dossier has none: its archive says nothing of it.
 */
final readonly class TakeAwayEReporting
{
    public function __construct(private TillReportRepository $tills, private EReportingFilingRepository $filings, private EReportingFilings $eReporting)
    {
    }

    public function tills(Dossier $dossier): ?ExportTable
    {
        $entry = $this->eReporting->entryDay($dossier);
        $reports = null === $entry ? [] : $this->tills->findBetween($dossier, $entry, $dossier->getDossierDate());
        if ([] === $reports) {
            return null;
        }
        $table = new ExportTable('Tickets Z', [
            new Column('Jour', ColumnKind::Day),
            new Column('Ticket', ColumnKind::Code, 20),
            new Column('Nature', ColumnKind::Text, 24),
            new Column('Taux de TVA (%)', ColumnKind::Number, 16),
            new Column('Base HT', ColumnKind::Amount),
            new Column('TVA', ColumnKind::Amount),
        ]);
        foreach ($reports as $report) {
            foreach ($report->getSales() as $sale) {
                $table->add([$report->getDay(), $report->getNumber(), 'B' === $sale['category'] ? 'Livraison de biens' : 'Prestation de services', $sale['rate'], Money::cents($sale['base']), Money::cents($sale['vat'])]);
            }
        }

        return $table;
    }

    public function filings(Dossier $dossier): ?ExportTable
    {
        $table = new ExportTable('E-reporting', [
            new Column('Transmission', ColumnKind::Code, 18),
            new Column('Données', ColumnKind::Text, 14),
            new Column('Du', ColumnKind::Day),
            new Column('Au', ColumnKind::Day),
            new Column('Échéance', ColumnKind::Day),
            new Column('Déposée le', ColumnKind::Day),
            new Column('Opération', ColumnKind::Text, 32),
            new Column('Jour', ColumnKind::Day),
            new Column('Documents', ColumnKind::Code, 32),
            new Column('Tiers', ColumnKind::Text, 28),
            new Column('Pays', ColumnKind::Code, 8),
            new Column('Catégorie', ColumnKind::Code, 12),
            new Column('Taux de TVA (%)', ColumnKind::Number, 16),
            new Column('Base HT', ColumnKind::Amount),
            new Column('TVA', ColumnKind::Amount),
            new Column('Encaissé TTC', ColumnKind::Amount),
        ]);
        foreach (EReportingKind::cases() as $kind) {
            foreach ($this->filings->findOfDossier($dossier, $kind) as $filing) {
                if ($filing->isDeposited()) {
                    $head = [$filing->getNumber(), $kind->label(), $filing->getPeriodStart(), $filing->getPeriodEnd(), $filing->getDueOn(), $filing->getFiledOn()];
                    foreach (self::lines($filing) as $line) {
                        $table->add([...$head, ...$line]);
                    }
                }
            }
        }

        return [] === $table->rows() ? null : $table;
    }

    /** @return list<list<string|Money|\DateTimeImmutable|null>> operation, day, documents, party, country, category, rate, base, VAT, amount received */
    private static function lines(EReportingFiling $filing): array
    {
        $content = $filing->getContent();
        $lines = [];
        foreach ($content->b2c as $line) {
            $lines[] = ['Ventes à des particuliers', $line->day, self::numbers($line->sources), null, null, $line->category, $line->rate, $line->base, $line->vat, null];
        }
        foreach ($content->international as $line) {
            foreach ($line->byRate as $rate) {
                $lines[] = [EReportingInternationalLine::PURCHASE === $line->direction ? 'Achat hors de France' : 'Vente hors de France', $line->date, $line->number, $line->party, $line->country, $line->category, $rate->rate, $rate->base, $rate->vat, null];
            }
        }
        foreach ($content->b2cPayments as $line) {
            $lines[] = ['Encaissements de particuliers', $line->day, self::numbers($line->sources), null, null, null, $line->rate, null, null, $line->amount];
        }
        foreach ($content->internationalPayments as $line) {
            foreach ($line->byRate as $rate => $amount) {
                $lines[] = ['Encaissement hors de France', $line->paidOn, $line->number, $line->party, $line->country, null, (string) $rate, null, null, $amount];
            }
        }

        return $lines;
    }

    /** @param list<array{id: ?int, number: string}> $sources */
    private static function numbers(array $sources): string
    {
        return implode(', ', array_column($sources, 'number'));
    }
}
