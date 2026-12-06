<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\Cii;

use App\Enum\Sales\SalesDocumentType;
use App\Enum\ThirdParty\PaymentMethod;
use App\Service\EInvoicing\Cii\CiiCodes;
use App\Tests\Support\SalesInvoiceFixtures as F;
use PHPUnit\Framework\TestCase;

/** The code tables of `config/einvoicing/cii.yaml` (step 6.3b): read whole, a broken file refused. */
final class CiiCodesTest extends TestCase
{
    public function testTheShippedFileIsComplete(): void
    {
        $codes = F::codes();
        $codes->check();

        self::assertSame('urn:cen.eu:en16931:2017', $codes->profile());
        self::assertSame(['380', '381', '386'], [$codes->invoiceType(SalesDocumentType::Invoice), $codes->invoiceType(SalesDocumentType::CreditNote), $codes->invoiceType(SalesDocumentType::Deposit)]);
        self::assertSame('58', $codes->paymentMeans(PaymentMethod::Transfer));
        self::assertSame('VATEX-EU-IC', $codes->exemption('K')['code'] ?? null);
        self::assertNull($codes->exemption('S'));
    }

    public function testAUnitOfPeyraHasItsRecommendation20Code(): void
    {
        $codes = F::codes();

        self::assertSame('H87', $codes->unit('Pièce'));
        self::assertSame('MTK', $codes->unit('m²'));
        self::assertSame('HUR', $codes->unit(' heure de pose '));
        self::assertSame('C62', $codes->unit('palette'));
    }

    public function testABrokenFileIsRefusedWhole(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'cii');
        file_put_contents($file, "profile: urn:cen.eu:en16931:2017\ncurrency: EUR\n");
        try {
            $this->expectException(\UnexpectedValueException::class);
            new CiiCodes($file)->check();
        } finally {
            unlink($file);
        }
    }
}
