<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Vat;

use App\Service\Tax\Vat\ForeignServiceMention;
use PHPUnit\Framework\TestCase;

/** The mention of a sales invoice of services abroad (step 9C.4; CGI art. 259-1, directive art. 196). */
final class ForeignServiceMentionTest extends TestCase
{
    private const array EU = ['FR', 'IT'];
    private const array STUDY = [['account' => '706400', 'rate' => '0']];

    public function testAServiceToABusinessAbroadSaysWhyItBearsNoVat(): void
    {
        self::assertSame('Autoliquidation par le preneur (art. 259-1 du CGI et art. 196 de la directive 2006/112/CE).', ForeignServiceMention::of('IT', false, self::STUDY, self::EU));
        self::assertSame('TVA non applicable, art. 259-1 du CGI.', ForeignServiceMention::of('CH', false, self::STUDY, self::EU));
    }

    public function testNothingElseCarriesIt(): void
    {
        self::assertNull(ForeignServiceMention::of('FR', false, self::STUDY, self::EU));
        self::assertNull(ForeignServiceMention::of('MC', false, self::STUDY, self::EU));
        self::assertNull(ForeignServiceMention::of('CH', true, self::STUDY, self::EU), 'A private person is taxed in France.');
        self::assertNull(ForeignServiceMention::of('IT', false, [['account' => '701000', 'rate' => '0'], ['account' => '708500', 'rate' => '0']], self::EU), 'Goods and their port.');
        self::assertNull(ForeignServiceMention::of('IT', false, [['account' => '706000', 'rate' => '20']], self::EU));
        self::assertNull(ForeignServiceMention::of('IT', false, [], self::EU));
    }
}
