<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics;

use App\Service\Analytics\AnalyticShare;
use App\Service\Analytics\AnalyticSpec;
use PHPUnit\Framework\TestCase;

/** The text of a ventilation (step 5.1): sections, rates, keys, one axis at 100 % at most. */
final class AnalyticSpecTest extends TestCase
{
    private const array SECTIONS = ['ATELIER' => 'CENTRES', 'POSE' => 'CENTRES', 'BUREAU_ETUDES' => 'CENTRES', 'ADMINISTRATION' => 'CENTRES', 'FENETRES' => 'FAMILLES', 'PORTES' => 'FAMILLES'];

    private const array KEYS = ['ENERGIE' => 'ATELIER:80 BUREAU_ETUDES:5 ADMINISTRATION:15', 'BAD' => 'ENERGIE'];

    public function testSectionsRatesAndTheRestOfAnAxis(): void
    {
        self::assertSame([['ATELIER', 'CENTRES', '100']], self::shares('atelier'));
        self::assertSame([['ATELIER', 'CENTRES', '100'], ['FENETRES', 'FAMILLES', '100']], self::shares('ATELIER FENETRES'));
        // 100 − 12,5 = 87,5 to the bare section.
        self::assertSame([['POSE', 'CENTRES', '12.5'], ['ATELIER', 'CENTRES', '87.5']], self::shares('POSE:12,5 ATELIER'));
        self::assertSame([['ATELIER', 'CENTRES', '60']], self::shares('ATELIER:60'));
        self::assertSame([], self::shares('   '));
    }

    public function testAKeyIsExpandedIntoItsSections(): void
    {
        self::assertSame([['ATELIER', 'CENTRES', '80'], ['BUREAU_ETUDES', 'CENTRES', '5'], ['ADMINISTRATION', 'CENTRES', '15'], ['PORTES', 'FAMILLES', '100']], self::shares('ENERGIE PORTES'));
    }

    public function testWhatIsRefused(): void
    {
        self::assertSame('MAGASIN n’est ni une section ni une clé du dossier.', self::error('MAGASIN'));
        self::assertSame('L’axe CENTRES dépasse 100 % : 110 %.', self::error('ATELIER:60 POSE:50'));
        self::assertSame('La section ATELIER est nommée deux fois.', self::error('ATELIER:50 ATELIER:50'));
        self::assertSame('ATELIER et POSE sont sur l’axe CENTRES sans taux : une seule section prend le reste de l’axe.', self::error('ATELIER POSE'));
        self::assertSame('Il ne reste rien de l’axe CENTRES pour POSE : les autres sections en font déjà 100 %.', self::error('ATELIER:100 POSE'));
        self::assertSame('Le taux de ATELIER est compris entre 0 et 100 % : 0.', self::error('ATELIER:0'));
        self::assertSame('La clé ENERGIE s’applique entière : écrivez ENERGIE sans taux.', self::error('ENERGIE:50'));
        self::assertSame('La clé BAD ne se lit pas : Une clé se compose de sections : ENERGIE est une clé.', self::error('BAD'));
        self::assertSame('« 12 » ne se lit pas : écrivez SECTION, SECTION:taux ou le code d’une clé.', self::error('12'));
    }

    public function testWrittenBackAndTotalledByAxis(): void
    {
        $shares = AnalyticSpec::resolve('POSE:12,5 ATELIER FENETRES', self::SECTIONS)->shares;
        self::assertSame('POSE:12,5 ATELIER:87,5 FENETRES', AnalyticSpec::write($shares));
        self::assertSame(['CENTRES' => '100.0', 'FAMILLES' => '100'], array_map(static fn ($rate): string => (string) $rate, AnalyticSpec::axisTotals($shares)));
    }

    /** @return list<array{string, string, string}> */
    private static function shares(string $text): array
    {
        $result = AnalyticSpec::resolve($text, self::SECTIONS, self::KEYS);
        self::assertNull($result->error);

        return array_map(static fn (AnalyticShare $share): array => [$share->section, $share->axis, (string) $share->rate], $result->shares);
    }

    private static function error(string $text): ?string
    {
        return AnalyticSpec::resolve($text, self::SECTIONS, self::KEYS)->error;
    }
}
