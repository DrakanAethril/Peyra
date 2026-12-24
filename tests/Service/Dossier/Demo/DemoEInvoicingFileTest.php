<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Demo;

use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\OperationCategory;
use App\Service\Dossier\Demo\DemoDocumentFile;
use App\Service\Dossier\Demo\DemoEInvoicingFile;
use App\Service\Dossier\Demo\DemoEInvoicingMissionFile;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/** `fixtures/demo/einvoicing.yaml` is read whole and strictly (step 6.3k). */
final class DemoEInvoicingFileTest extends TestCase
{
    private const string FILE = __DIR__.'/../../../../fixtures/demo/einvoicing.yaml';

    public function testTheShippedFileReadsWhole(): void
    {
        $file = DemoEInvoicingFile::read(self::FILE);

        self::assertSame('2026-09-01', $file->issuingFrom->format('Y-m-d'));
        self::assertSame('2026-09-01', $file->eReportingFrom->format('Y-m-d'));
        self::assertSame('2026-12-14', $file->depositUntil->format('Y-m-d'));
        self::assertSame('2026-11-30', $file->eReportingUntil->format('Y-m-d'));
        self::assertSame([204, 205], array_map(static fn (array $step): int => $step['status']->value, $file->answers));
        self::assertSame(LifecycleStatus::Disputed, $file->exceptions['FV-2026-0141'][1]['status']);
        self::assertSame('TX_TVA_ERR', $file->exceptions['FV-2026-0154'][1]['reason']);
        self::assertSame(['2026-10-11' => 6], $file->late);
        self::assertSame(['article' => 'SV001', 'designation' => 'Pose et installation', 'rate' => null, 'category' => null], $file->articles['704000']);
        self::assertSame([[], []], [$file->advances, $file->tillReports]);
        self::assertSame([[], [], [], null], [$file->summaries, $file->nonTaxable, $file->receipts, $file->collectUntil]);
    }

    public function testTheCaseOfAFirmOnVatOnReceiptsReadsItsFourMoreParts(): void
    {
        $file = DemoEInvoicingFile::read(__DIR__.'/../../../../fixtures/cases/trois-rivieres/einvoicing.yaml');

        self::assertSame([['C0900'], ['C0123', 'C0124']], [$file->summaries, $file->nonTaxable]);
        self::assertSame('2026-12-20', $file->collectUntil?->format('Y-m-d'));
        self::assertCount(17, $file->receipts['REM-SEPA-2612']);
        self::assertSame(['FV-2026-0315'], $file->receipts['VIR-PHAR-0315']);
        self::assertStringContainsString('receipts.VIR-PHAR-0315', $this->refusal(['receipts' => ['VIR-PHAR-0315' => 'FV-2026-0315']]));
    }

    /** Step 9C.7b: the buyers' contracts, a customer's own answers, and what a mission starts from. */
    public function testTheCaseWithPublicBuyersReadsItsFourMoreParts(): void
    {
        $file = DemoEInvoicingFile::read(__DIR__.'/../../../../fixtures/cases/alveole/einvoicing.yaml');

        self::assertSame('Marché 2024-MOE-03', $file->references['C0116']);
        self::assertSame([204], array_map(static fn (array $step): int => $step['status']->value, $file->customerAnswers['C0119']));
        self::assertSame(['FV-2026-0227', 'FV-2026-0236'], $file->toDeposit);
        self::assertCount(6, $file->toCollect);
        self::assertStringContainsString('references.C0116', $this->refusal(['references' => ['C0116' => '']]));
        self::assertStringContainsString('customer_answers.C0116', $this->refusal(['customer_answers' => ['C0116' => ['status' => 204]]]));
        self::assertStringContainsString('to_collect', $this->refusal(['to_collect' => 'FV-2026-0210']));
    }

    /** Step 9D.B: an article's own rate and category, the deposits received, and the days of the till. */
    public function testTheCaseOfAHotelReadsItsTillAndItsDeposits(): void
    {
        $file = DemoEInvoicingFile::read(__DIR__.'/../../../../fixtures/cases/hautes-fourmes/einvoicing.yaml');

        self::assertSame(['article' => 'V016', 'designation' => 'Boissons alcoolisées servies sur place', 'rate' => '20', 'category' => OperationCategory::Services], $file->articles['707200']);
        self::assertSame(['FV-2026-0012', 'FV-2026-0018', 'FV-2026-0019', null], array_column($file->advances, 'invoice'));
        self::assertCount(122, $file->tillReports, 'Un ticket par jour, du 01/09 au 31/12.');
        $first = $file->tillReports[0];
        self::assertSame(['Z-2026-0217', '2026-09-01', 'Z-2026-0217-0222', 1200], [$first['number'], $first['date']->format('Y-m-d'), $first['entry'], $first['for_others']->cents]);
        self::assertSame([64700, 9900, 60000, 5000, 21600, 1800], array_values(array_map(static fn (Money $amount): int => $amount->cents, $first['sales'])));

        self::assertStringContainsString('advances.AR-1.category', $this->refusal(['advances' => ['AR-1' => ['designation' => 'Arrhes']]]));
        self::assertStringContainsString('till_reports[0].sales', $this->refusal(['till_reports' => [['number' => 'Z-1', 'date' => '2026-09-01', 'entry' => 'Z-1', 'sales' => ['706100' => '12,5']]]]));
        self::assertStringContainsString('par compte de produits', $this->refusal(['till_reports' => [['number' => 'Z-1', 'date' => '2026-09-01', 'entry' => 'Z-1']]]));
    }

    /** Step 9E.C2: a shop's account sold at two rates has one article for each, found by the rate its line is labelled with. */
    public function testTheCaseOfAShopNamesAnArticleByItsAccountAndItsRate(): void
    {
        $file = DemoEInvoicingFile::read(__DIR__.'/../../../../fixtures/cases/panier-des-sucs/einvoicing.yaml');

        self::assertSame(['20', '5.5'], [$file->articles['707100@20']['rate'], $file->articles['707100@5.5']['rate']]);
        self::assertSame('20', $file->articleOf('707100', 'Épicerie, 20 %')['rate'] ?? null);
        self::assertSame('5.5', $file->articleOf('707100', "Épicerie, 5,5\u{00A0}%")['rate'] ?? null, 'Espace insécable comprise.');
        self::assertNull($file->articleOf('707100', 'Épicerie'), 'Sans le taux, rien ne dit lequel des deux.');
        self::assertSame('5.5', $file->articleOf('707300', 'Fruits et légumes')['rate'] ?? null, 'Un compte à un seul taux garde son article.');
        self::assertCount(119, $file->tillReports, 'Un ticket par jour ouvert, du 01/09 au 31/12.');

        self::assertStringContainsString('articles.707100@7', $this->refusal(['articles' => ['707100@7' => ['article' => 'V001', 'designation' => 'Épicerie']]]));
        self::assertStringContainsString('sans « rate »', $this->refusal(['articles' => ['707100@20' => ['article' => 'V001', 'designation' => 'Épicerie', 'rate' => '10']]]));
    }

    public function testItsPiecesReadThroughTheGeneratorsOwnReader(): void
    {
        $pieces = DemoDocumentFile::read(self::FILE);

        self::assertSame(['CW-INV-261001', 'HAR-2026-0231', 'FA-2611-0457', 'PRL-26-02874', 'FM-2026-0911'], array_map(static fn ($order): string => $order->number, $pieces->orders));
        self::assertSame(['', '', 'facturx', 'facturx', 'facturx'], array_map(static fn ($order): string => $order->format, $pieces->orders));
        self::assertSame([''], array_values(array_unique(array_map(static fn ($order): string => $order->category, $pieces->orders))), 'Goods, unless the file says otherwise.');
        // The Irish commission and the telephone are services, the jams and the cleaning products goods (step 9D.B).
        self::assertSame(['services', 'services', 'services', 'services', 'services', '', ''], array_map(static fn ($order): string => $order->category, DemoDocumentFile::read(\dirname(__DIR__, 4).'/fixtures/cases/hautes-fourmes/einvoicing.yaml')->orders));
    }

    public function testAnUnknownStatusOrABadDayRefusesTheFile(): void
    {
        self::assertStringContainsString('statut 299 inconnu', $this->refusal(['answers' => [['status' => 299, 'after' => 1]]]));
        self::assertStringContainsString('settings.issuing_from', $this->refusal(['settings' => ['issuing_from' => '01/09/2026']]));
        self::assertStringContainsString('late.2026-10-11', $this->refusal(['late' => ['2026-10-11' => 0]]));
        self::assertStringContainsString('exceptions.FV-2026-0141', $this->refusal(['exceptions' => ['FV-2026-0141' => ['x' => 1]]]));
    }

    public function testTheMissionsNeedAnInvoiceOnlyForTheGestureThatMakesOne(): void
    {
        $mission = ['key' => 'issue', 'title' => 'T', 'level' => 'warnings', 'behaviour' => 'post', 'due_days' => 7, 'answer' => ['deposit', 'complete']];
        self::assertNull(DemoEInvoicingMissionFile::fromArray(['missions' => [$mission]], 'x.yaml')->invoice);

        $this->expectExceptionMessage('on_receipts');
        DemoEInvoicingMissionFile::fromArray(['missions' => [[...$mission, 'plays' => [['rank' => 0, 'gestures' => ['on_receipts']]]]]], 'x.yaml');
    }

    /** @param array<string, mixed> $change what replaces the shipped file's keys */
    private function refusal(array $change): string
    {
        $data = [
            'settings' => ['issuing_from' => '2026-09-01', 'ereporting_from' => '2026-09-01', 'platform_name' => 'P', 'platform_number' => '0238'],
            'deposit_until' => '2026-12-14',
            'ereporting_until' => '2026-11-30',
            'answers' => [['status' => 204, 'after' => 1]],
            ...$change,
        ];
        $path = tempnam(sys_get_temp_dir(), 'einv');
        \assert(false !== $path);
        file_put_contents($path, json_encode($data, \JSON_THROW_ON_ERROR));
        try {
            DemoEInvoicingFile::read($path);
        } catch (\InvalidArgumentException $refusal) {
            return $refusal->getMessage();
        } finally {
            unlink($path);
        }

        return 'accepted';
    }
}
