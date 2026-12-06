<?php

declare(strict_types=1);

namespace App\Tests\Command\Shared;

use App\Command\Shared\PdfCheckCommand;
use App\Service\EInvoicing\FacturXReader;
use App\Service\Shared\Pdf\NoPdfMemo;
use App\Service\Shared\Pdf\PdfRenderer;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Twig\Environment;

/** `app:pdf:check` asks the real Gotenberg of the stack, and fails with a sentence when it is down. */
final class PdfCheckCommandTest extends KernelTestCase
{
    public function testSaysGotenbergProducesAPdf(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:pdf:check'));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('et une Factur-X', $tester->getDisplay());
    }

    public function testAGotenbergThatIsDownFails(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);
        $renderer = new PdfRenderer(new MockHttpClient(new MockResponse('', ['http_code' => 503])), $twig, new NullLogger(), 'http://gotenberg:3000', \dirname(__DIR__, 3), new NoPdfMemo());
        $tester = new CommandTester(new PdfCheckCommand($renderer, new FacturXReader()));

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('Gotenberg failed on', $tester->getDisplay());
    }
}
