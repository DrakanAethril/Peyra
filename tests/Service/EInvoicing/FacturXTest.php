<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing;

use App\Service\EInvoicing\Cii\CiiReadRefused;
use App\Service\EInvoicing\FacturXReader;
use App\Service\Shared\Pdf\NoPdfMemo;
use App\Service\Shared\Pdf\PdfRenderer;
use App\Service\Shared\Pdf\PdfRenderingFailed;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Twig\Environment;

/**
 * A Factur-X is made by the real Gotenberg of the stack and read back (step 6.3c): the reference XML
 * of FV-2026-0257 comes out of the PDF to the character, the PDF declares PDF/A-3 and the profile.
 */
final class FacturXTest extends KernelTestCase
{
    private const string HTML = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><link rel="stylesheet" href="doc-fonts.css"><link rel="stylesheet" href="doc.css"><link rel="stylesheet" href="doc-print.css"></head><body class="px-docbody"><p>Facture FV-2026-0257 · 2 622,00 €</p></body></html>';

    public function testTheReferenceXmlComesOutOfTheFacturXToTheCharacter(): void
    {
        $xml = (string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/EInvoicing/FV-2026-0257.xml');

        $pdf = self::getContainer()->get(PdfRenderer::class)->facturXFromHtml(self::HTML, $xml);

        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertSame($xml, new FacturXReader()->extract($pdf));
        self::assertSame(1, self::getContainer()->get(PdfRenderer::class)->pageCount($pdf));
    }

    public function testThePdfDeclaresPdfA3AndTheProfile(): void
    {
        $pdf = self::getContainer()->get(PdfRenderer::class)->facturXFromHtml(self::HTML, '<?xml version="1.0"?><x/>');

        // Read by Gotenberg itself (exiftool): the XMP's PDF/A part and conformance, then the fx: properties.
        $metadata = $this->metadata($pdf);
        self::assertSame(3, $metadata['Part'] ?? null);
        self::assertSame('B', $metadata['Conformance'] ?? null);
        self::assertSame('EN 16931', $metadata['ConformanceLevel'] ?? null);
        self::assertSame('INVOICE', $metadata['DocumentType'] ?? null);
        self::assertSame('factur-x.xml', $metadata['DocumentFileName'] ?? null);
    }

    public function testAPdfWithNoXmlIsNotAFacturX(): void
    {
        $plain = self::getContainer()->get(PdfRenderer::class)->render(self::HTML);

        $this->expectException(CiiReadRefused::class);
        $this->expectExceptionMessage('Ce PDF n’est pas une Factur-X');
        new FacturXReader()->extract($plain);
    }

    public function testSomethingThatIsNotAPdfIsRefused(): void
    {
        $this->expectException(CiiReadRefused::class);
        $this->expectExceptionMessage('Ce fichier n’est pas un PDF.');
        new FacturXReader()->extract('<html>facture</html>');
    }

    public function testTheMemoKeepsTheXmlApartFromThePlainPdf(): void
    {
        $renderer = self::getContainer()->get(PdfRenderer::class);

        $plain = $renderer->render(self::HTML);
        $facturX = $renderer->facturXFromHtml(self::HTML, '<?xml version="1.0"?><a/>');
        $other = $renderer->facturXFromHtml(self::HTML, '<?xml version="1.0"?><b/>');

        self::assertSame('<?xml version="1.0"?><a/>', new FacturXReader()->extract($facturX));
        self::assertSame('<?xml version="1.0"?><b/>', new FacturXReader()->extract($other));
        self::assertNotSame($plain, $facturX);
    }

    public function testAGotenbergThatRefusesAFieldGivesItsMessage(): void
    {
        self::bootKernel();
        $client = new MockHttpClient(new MockResponse('invalid form data: facturxConformanceLevel', ['http_code' => 400]));
        $renderer = new PdfRenderer($client, self::getContainer()->get(Environment::class), new NullLogger(), 'http://gotenberg:3000', \dirname(__DIR__, 3), new NoPdfMemo());

        $this->expectException(PdfRenderingFailed::class);
        $this->expectExceptionMessage('invalid form data: facturxConformanceLevel');
        $renderer->facturXFromHtml(self::HTML, '<x/>');
    }

    /** @return array<string, mixed> */
    private function metadata(string $pdf): array
    {
        $form = new FormDataPart(['document.pdf' => new DataPart($pdf, 'document.pdf', 'application/pdf')]);
        $answer = self::getContainer()->get(HttpClientInterface::class)->request('POST', rtrim((string) getenv('GOTENBERG_URL'), '/').'/forms/pdfengines/metadata/read', [
            'headers' => $form->getPreparedHeaders()->toArray(),
            'body' => $form->bodyToIterable(),
        ])->toArray();
        $metadata = $answer['document.pdf'] ?? [];
        \assert(\is_array($metadata));

        return $metadata;
    }
}
