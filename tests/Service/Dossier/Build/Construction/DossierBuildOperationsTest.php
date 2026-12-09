<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Construction;

use App\Entity\Accounting\Entry;
use App\Entity\Banking\Payment;
use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\User;
use App\Entity\Inventory\StockMovement;
use App\Entity\Sales\SalesDocument;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Inventory\StockMovementKind;
use App\Enum\Sales\SalesDocumentType;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\DossierContext;
use App\Service\Sales\SalesDocuments;
use App\Service\Shared\Money;
use App\Service\Shared\Pdf\PdfRenderer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The chunks `operations` installed through the doors (lot 10, step 10.7a), into the brouillard: a purchase is its
 * pièce's entry (and its pièce, printed by the print pass when `paper` asks), a sale a validated invoice numbered by the
 * dossier and its entry, a settlement a payment allocated to the invoices it names, a bank line its entry, a transfer two
 * entries through 580000, an `entry` the entry as typed; a tracked article moves its stock. Vasseur's January rewritten
 * gives, before assembly, the purchase and sales entries of fixtures/demo/entries.yaml.
 */
final class DossierBuildOperationsTest extends KernelTestCase
{
    private const string AT = '2026-12-09 10:00';

    private EntityManagerInterface $entityManager;
    private User $teacher;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->teacher = new User('uid:batisseuse', 'batisseuse', 'Bâtisseuse', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher'], new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->persist($this->teacher);
        $this->entityManager->flush();
    }

    public function testTheMiniCorpusInstallsItsTwoMonths(): void
    {
        $build = $this->scenario('mini');
        $this->add($build, $this->json('mini', 'operations-2026-01'));
        $this->add($build, $this->json('mini', 'operations-2026-02'));

        $chunks = $this->chunks($build);
        self::assertSame(DossierBuildChunkState::Installed, $chunks[4]->getState(), (string) $chunks[4]->getFailure());
        self::assertFalse($chunks[3]->isPrinting(), 'La pièce de janvier est imprimée.');
        $template = $this->template($build);
        $this->within($template, function () use ($template, $chunks): void {
            // The purchase: its entry in the brouillard, the supplier's terms as written, and its pièce posted to it.
            $purchase = $this->entry($template, 'MV-26-0004');
            self::assertFalse($purchase->isValidated());
            self::assertSame(EntryOrigin::Proposal, $purchase->getOrigin());
            self::assertSame([['601100', '', '740.00', '0.00', ''], ['445660', '', '40.70', '0.00', ''], ['401000', 'F0001', '0.00', '780.70', '2026-02-28']], self::lines($purchase));
            $piece = $this->entityManager->getRepository(Document::class)->findOneBy(['dossier' => $template, 'entry' => $purchase]);
            self::assertNotNull($piece, 'La pièce `paper` est imprimée et rattachée à son écriture.');
            self::assertSame('2026-01-06', $piece->getReceivedOn()->format('Y-m-d'));
            self::assertNull($this->entityManager->getRepository(Document::class)->findOneBy(['dossier' => $template, 'entry' => $this->entry($template, 'MV-26-0019')]), 'Sans `paper`, pas de pièce.');

            // The sales: numbered by the dossier, their `ref` kept for the chunks after.
            $refs = $chunks[3]->getRefs();
            self::assertSame(['V-JAN-1'], array_keys($refs));
            $sale = $this->entityManager->getRepository(SalesDocument::class)->findOneBy(['dossier' => $template, 'number' => $refs['V-JAN-1']]);
            self::assertNotNull($sale);
            self::assertFalse($sale->isDraft());
            self::assertSame([['411000', 'C0001', '759.60', '0.00'], ['701000', '', '0.00', '720.00'], ['445710', '', '0.00', '39.60']], array_map(static fn (array $line): array => \array_slice($line, 0, 4), self::lines($sale->getEntry() ?? throw new \LogicException('Its entry.'))));
            // A sale's paper is the sales screen's, rendered on demand.
            $february = $this->entityManager->getRepository(SalesDocument::class)->findOneBy(['dossier' => $template, 'number' => $chunks[4]->getRefs()['V-FEV-1'] ?? '']);
            self::assertNotNull($february);
            self::assertStringStartsWith('%PDF', self::getContainer()->get(PdfRenderer::class)->renderTemplate('sales/pdf/document.pdf.html.twig', self::getContainer()->get(SalesDocuments::class)->paper($february)));

            // The settlements: an open invoice of the opening, then January's purchase, for what is left due.
            $payments = $this->entityManager->getRepository(Payment::class)->findBy(['dossier' => $template], ['id' => 'ASC']);
            self::assertCount(2, $payments);
            self::assertSame(['VIR-F25-0042', '480.00', 'AN-2026'], [$payments[0]->getReference(), (string) $payments[0]->getAmount()->toDecimal(), $payments[0]->getAllocations()[0]->getInvoice()->getDocument()]);
            self::assertSame(['VIR-MV-26-0004', '780.70', 'MV-26-0004'], [$payments[1]->getReference(), (string) $payments[1]->getAmount()->toDecimal(), $payments[1]->getAllocations()[0]->getInvoice()->getDocument()]);
            self::assertSame('BQ1', $payments[1]->getJournal()->getCode());
            self::assertFalse($payments[1]->getEntry()?->isValidated(), 'Lettrée à l’assemblage, une fois validée.');

            // The bank's fees, without VAT.
            self::assertSame([['627000', '', '12.00', '0.00', ''], ['512110', '', '0.00', '12.00', '']], self::lines($this->entry($template, 'BQ1-260131')));
        });

        // After a return to a step point the print pass looks again, and prints nothing twice.
        $chunks[3]->requestPrintsAgain(new \DateTimeImmutable(self::AT));
        $this->entityManager->flush();
        $this->advance($build);
        self::assertFalse($this->chunks($build)[3]->isPrinting());
        self::assertSame(1, $this->within($template, fn (): int => $this->entityManager->getRepository(Document::class)->count(['dossier' => $template])));
    }

    /** One chunk with every nature of step 10.7a the corpus leaves out: stock, credit notes, transfer, entry, unbooked bank line. */
    public function testEachNatureGoesThroughItsDoor(): void
    {
        $build = $this->scenario('mini');
        $this->add($build, $this->json('mini', 'operations-2026-01'));
        $this->add($build, (string) json_encode(['format' => 'peyra-dossier/1', 'chunk' => 'operations', 'period' => ['from' => '2026-02-01', 'to' => '2026-02-28'], 'operations' => [
            ['kind' => 'purchase', 'date' => '2026-02-03', 'supplier' => 'F0001', 'number' => 'MV-26-0011', 'lines' => [['article' => 'FARINE', 'account' => '601100', 'quantity' => '10', 'price' => '18.50', 'rate' => '5.5']]],
            ['kind' => 'purchase_credit', 'date' => '2026-02-04', 'supplier' => 'F0001', 'number' => 'AV-26-0002', 'credits' => 'MV-26-0011', 'lines' => [['article' => 'FARINE', 'account' => '601100', 'quantity' => '2', 'price' => '18.50', 'rate' => '5.5']]],
            ['kind' => 'sale_credit', 'date' => '2026-02-05', 'ref' => 'AV-JAN-1', 'customer' => 'C0001', 'credits' => 'V-JAN-1', 'lines' => [['article' => 'PAIN', 'quantity' => '10']]],
            ['kind' => 'transfer', 'date' => '2026-02-06', 'from' => '512110', 'to' => '530000', 'amount' => '200.00'],
            ['kind' => 'entry', 'date' => '2026-02-07', 'journal' => 'OD', 'document' => 'OD-02-01', 'label' => 'Petit matériel payé en espèces', 'lines' => [['account' => '606300', 'debit' => '45.00'], ['account' => '530000', 'credit' => '45.00']]],
            ['kind' => 'bank', 'date' => '2026-02-27', 'bank' => '512110', 'label' => 'Agios', 'account' => '661600', 'amount' => '-3.10', 'booked' => false],
            ['kind' => 'settlement', 'date' => '2026-02-27', 'third_party' => 'F0001', 'invoices' => ['MV-26-0011'], 'bank' => '512110', 'method' => 'cheque'],
        ]], \JSON_THROW_ON_ERROR));

        self::assertSame(DossierBuildChunkState::Installed, $this->chunks($build)[4]->getState(), (string) $this->chunks($build)[4]->getFailure());
        $template = $this->template($build);
        $this->within($template, function () use ($template, $build): void {
            // The stock: in at the line's price, out with the credit note.
            $moves = $this->entityManager->getRepository(StockMovement::class)->findBy(['dossier' => $template], ['id' => 'ASC']);
            $farine = array_values(array_filter($moves, static fn (StockMovement $move): bool => 'Stock d’ouverture' !== $move->getLabel()));
            self::assertSame([[StockMovementKind::Entry, '10', '185.00', 'Facture MV-26-0011'], [StockMovementKind::Exit, '2', null, 'Avoir AV-26-0002']], array_map(static fn (StockMovement $move): array => [$move->getKind(), (string) $move->getQuantity()->strippedOfTrailingZeros(), null === $move->getValue() ? null : (string) $move->getValue()->toDecimal(), $move->getLabel()], $farine));

            // The supplier's credit note, the entry of its invoice reversed.
            self::assertSame([['601100', '', '0.00', '37.00', ''], ['445660', '', '0.00', '2.04', ''], ['401000', 'F0001', '39.04', '0.00', '']], self::lines($this->entry($template, 'AV-26-0002')));

            // The sales credit note, made from the invoice its `credits` names in the chunk before.
            $january = $this->chunks($build)[3]->getRefs()['V-JAN-1'];
            $credit = $this->entityManager->getRepository(SalesDocument::class)->findOneBy(['dossier' => $template, 'type' => SalesDocumentType::CreditNote]);
            self::assertNotNull($credit);
            self::assertSame($january, $credit->getSource()?->getNumber());
            self::assertSame(['AV-JAN-1' => $credit->getNumber()], $this->chunks($build)[4]->getRefs());
            self::assertSame([['411000', 'C0001', '0.00', '25.32']], array_values(array_filter(array_map(static fn (array $line): array => \array_slice($line, 0, 4), self::lines($credit->getEntry() ?? throw new \LogicException('Its entry.'))), static fn (array $line): bool => '411000' === $line[0])));

            // The transfer, through 580000 in each journal.
            $transfers = $this->entityManager->getRepository(Entry::class)->findBy(['dossier' => $template, 'document' => 'VI-260206'], ['id' => 'ASC']);
            self::assertSame(['BQ1', 'CA'], array_map(static fn (Entry $entry): string => $entry->getJournal()->getCode(), $transfers));
            self::assertSame([['580000', '', '200.00', '0.00', ''], ['512110', '', '0.00', '200.00', '']], self::lines($transfers[0]));
            self::assertSame([['530000', '', '200.00', '0.00', ''], ['580000', '', '0.00', '200.00', '']], self::lines($transfers[1]));

            // The entry, as typed.
            $typed = $this->entry($template, 'OD-02-01');
            self::assertSame(EntryOrigin::Manual, $typed->getOrigin());
            self::assertSame([['606300', '', '45.00', '0.00', ''], ['530000', '', '0.00', '45.00', '']], self::lines($typed));

            // A bank line left to the statement writes nothing.
            self::assertSame([], $this->entityManager->getRepository(Entry::class)->findBy(['dossier' => $template, 'document' => 'BQ1-260227']));

            // The settlement pays what the credit note left: 195,18 - 39,04.
            $payment = $this->entityManager->getRepository(Payment::class)->findOneBy(['dossier' => $template, 'reference' => 'CHQ-MV-26-0011']);
            self::assertNotNull($payment);
            self::assertSame('156.14', (string) $payment->getAmount()->toDecimal());
        });
    }

    /**
     * Vasseur's January rewritten as a construction gives, before assembly, the purchase and sales entries of
     * fixtures/demo/entries.yaml: accounts, amounts and third parties, the sales' numbers apart. The rent and the lease
     * are the subscriptions' (the opening's), not operations.
     */
    public function testVasseursJanuaryIsVasseursPurchasesAndSales(): void
    {
        $build = $this->scenario('vasseur-janvier');
        $this->add($build, $this->json('vasseur-janvier', 'operations-2026-01'));

        self::assertSame(DossierBuildChunkState::Installed, $this->chunks($build)[3]->getState(), (string) $this->chunks($build)[3]->getFailure());
        $template = $this->template($build);
        $ours = $this->within($template, function () use ($template): array {
            $entries = [];
            foreach ($this->entityManager->getRepository(Entry::class)->findBy(['dossier' => $template]) as $entry) {
                $journal = $entry->getJournal()->getCode();
                if (\in_array($journal, ['ACH', 'VTE'], true)) {
                    $entries[$journal][] = [$entry->getDocument(), self::summed(array_map(static fn (array $line): array => \array_slice($line, 0, 4), self::lines($entry)))];
                }
            }

            return $entries;
        });

        $vasseur = self::vasseur();
        $purchases = static fn (array $entries): array => array_column($entries, 1, 0);
        self::assertSame($purchases($vasseur['ACH']), $purchases($ours['ACH']));
        self::assertCount(14, $ours['ACH']);

        // The sales, by their customer's line (the numbers apart): the same but for the revenue account Peyra's sales
        // posting chooses - each line on its article's account, a credit note on the same -, where Vasseur's books put a
        // job at 10 % whole on 704000 and the credit note on 709100 (A-VERIFIER, 10.7a).
        $byCustomer = static function (array $entries): array {
            $keyed = [];
            foreach ($entries as [, $lines]) {
                $keyed[(string) current(array_filter($lines, static fn (string $line): bool => str_starts_with($line, '411000|')))] = $lines;
            }
            ksort($keyed);

            return $keyed;
        };
        $theirs = $byCustomer($vasseur['VTE']);
        $mine = $byCustomer($ours['VTE']);
        self::assertSame(array_keys($theirs), array_keys($mine));
        $gaps = [];
        foreach ($theirs as $customer => $lines) {
            if ($lines !== $mine[$customer]) {
                $gaps[$customer] = [array_values(array_diff($lines, $mine[$customer])), array_values(array_diff($mine[$customer], $lines))];
            }
        }
        self::assertSame([
            '411000|C0003|-158.98' => [['709100||132.48'], ['701000||132.48']],
            '411000|C0026|10692.00' => [['704000||-9720.00'], ['701000||-8280.00', '704000||-1440.00']],
            '411000|C0034|3696.00' => [['704000||-3360.00'], ['701000||-2980.00', '704000||-380.00']],
            '411000|C0050|2389.20' => [['704000||-2172.00'], ['701000||-1860.00', '704000||-312.00']],
        ], $gaps);
    }

    /** A construction of the corpus with its chunks `societe`, `ouverture` and `scenario` installed. */
    private function scenario(string $corpus): DossierBuild
    {
        $build = $this->builds()->create($this->teacher, $this->json($corpus, 'societe'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');
        $this->advance($build);
        $this->add($build, $this->json($corpus, 'ouverture'));
        $this->add($build, $this->json($corpus, 'scenario'));

        return $build;
    }

    private function add(DossierBuild $build, string $json): void
    {
        $chunk = $this->builds()->add($this->teacher, $this->build($build), $json, 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuildChunk::class, $chunk, $chunk instanceof BuildRefusal ? $chunk->path.' : '.$chunk->message : '');
        $this->advance($build);
        self::assertSame(DossierBuildChunkState::Installed, $this->chunks($build)[$chunk->getRank() - 1]->getState(), (string) $this->chunks($build)[$chunk->getRank() - 1]->getFailure());
    }

    private function advance(DossierBuild $build): void
    {
        $runner = self::getContainer()->get(DossierBuildRunner::class);
        for ($i = 0; $i < 20 && $runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)); ++$i) {
        }
    }

    private function builds(): DossierBuilds
    {
        return self::getContainer()->get(DossierBuilds::class);
    }

    private function build(DossierBuild $build): DossierBuild
    {
        return $this->entityManager->find(DossierBuild::class, $build->getId()) ?? throw new \LogicException('The construction.');
    }

    private function template(DossierBuild $build): Dossier
    {
        return $this->entityManager->find(Dossier::class, $build->getTemplate()->getId()) ?? throw new \LogicException('The template.');
    }

    /** @return list<DossierBuildChunk> */
    private function chunks(DossierBuild $build): array
    {
        return self::getContainer()->get(DossierBuildChunkRepository::class)->findByBuild($this->build($build));
    }

    private function json(string $corpus, string $chunk): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 4).'/Fixtures/Build/'.$corpus.'/'.$chunk.'.json');
    }

    private function entry(Dossier $template, string $document): Entry
    {
        return $this->entityManager->getRepository(Entry::class)->findOneBy(['dossier' => $template, 'document' => $document]) ?? throw new \LogicException('No entry '.$document.'.');
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function within(Dossier $template, \Closure $work): mixed
    {
        return self::getContainer()->get(DossierContext::class)->within($template, $work);
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: string, 4: string}> account, third party, debit, credit, due date */
    private static function lines(Entry $entry): array
    {
        return array_map(static fn ($line): array => [$line->getAccount()->getNumber(), $line->getThirdParty()?->getCode() ?? '', (string) $line->getDebit()->toDecimal(), (string) $line->getCredit()->toDecimal(), $line->getDueDate()?->format('Y-m-d') ?? ''], $entry->getLines());
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $lines
     *
     * @return list<string> « account|third party|balance », debit positive, summed and sorted
     */
    private static function summed(array $lines): array
    {
        $sums = [];
        foreach ($lines as [$account, $third, $debit, $credit]) {
            $key = $account.'|'.$third;
            $sums[$key] = ($sums[$key] ?? Money::zero())->plus(Money::euros($debit))->minus(Money::euros($credit));
        }
        $rows = [];
        foreach ($sums as $key => $sum) {
            $rows[] = $key.'|'.$sum->toDecimal();
        }
        sort($rows);

        return $rows;
    }

    /** @return array{ACH: list<array{0: string, 1: list<string>}>, VTE: list<array{0: string, 1: list<string>}>} January's purchases and sales of entries.yaml, the subscriptions apart */
    private static function vasseur(): array
    {
        $file = Yaml::parseFile(\dirname(__DIR__, 5).'/fixtures/demo/entries.yaml');
        \assert(\is_array($file) && \is_array($file['entries']));
        $entries = ['ACH' => [], 'VTE' => []];
        foreach ($file['entries'] as $entry) {
            \assert(\is_array($entry) && \is_array($entry['lines']));
            $journal = self::text($entry['journal']);
            if (self::text($entry['date']) >= '2026-02-01' || !isset($entries[$journal]) || \in_array($entry['document'], ['LOY-2026-01', 'LBE-2026-01'], true)) {
                continue;
            }
            $lines = [];
            foreach ($entry['lines'] as $line) {
                \assert(\is_array($line));
                $lines[] = [self::text($line['account']), self::text($line['third_party'] ?? ''), self::text($line['debit'] ?? '0.00'), self::text($line['credit'] ?? '0.00')];
            }
            $entries[$journal][] = [self::text($entry['document']), self::summed($lines)];
        }

        return $entries;
    }

    private static function text(mixed $value): string
    {
        \assert(\is_scalar($value));

        return (string) $value;
    }
}
