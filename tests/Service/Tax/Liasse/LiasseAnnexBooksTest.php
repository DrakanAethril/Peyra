<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Liasse;

use App\Entity\Dossier\Dossier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Tax\Liasse\LiasseAnnexBooks;
use App\Service\Tax\Liasse\Liasses;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The annexed tables read from a dossier (step 3.7c): the demonstration moved to 30/06/2026, the day the
 * van I07 is sold (donnees/demo/immobilisations.yaml, FixedAssetPostingsTest): the 2059-A takes its line
 * from the fiche and its way out, the 2054 its cession. Every amount is worked out in its comment.
 */
final class LiasseAnnexBooksTest extends KernelTestCase
{
    private Dossier $dossier;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $installer = self::getContainer()->get(DemoInstaller::class);
        $installer->installTemplate('test', new \DateTimeImmutable('2026-11-28 09:00'));
        $this->dossier = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');
    }

    public function testTheVanSoldOnThe30thOfJuneOnThe2059AAndThe2054(): void
    {
        self::getContainer()->get(DossierContext::class)->within($this->dossier, function (): void {
            $liasses = self::getContainer()->get(Liasses::class);
            $exercise = $liasses->exercise($this->dossier) ?? throw new \LogicException('The exercise.');
            self::assertSame([], self::getContainer()->get(LiasseAnnexBooks::class)->disposals($this->dossier, $exercise), 'Au 31/03, la cession du 30/06 n’est pas encore là.');

            $this->dossier->moveDate(new \DateTimeImmutable('2026-06-30'), new \DateTimeImmutable('2026-11-28 09:05'));
            $disposals = self::getContainer()->get(LiasseAnnexBooks::class)->disposals($this->dossier, $exercise);
            self::assertSame(['I07'], array_map(static fn ($disposal): string => $disposal->code, $disposals));
            // Cost 21 500,00; 16 841,67 + 2 150,00 = 18 991,67 depreciated, no dérogatoire; sold 7 500,00.
            self::assertSame([2_150_000, 1_899_167, 750_000], [$disposals[0]->cost->cents, $disposals[0]->depreciation->cents, $disposals[0]->price->cents]);

            $bench = $liasses->workbench($this->dossier, $exercise, true, true) ?? throw new \LogicException('The return.');
            // 18 991,67 rounds to 18 992: residual 21 500 − 18 992 = 2 508, gain 7 500 − 2 508 = 4 992, short term.
            self::assertSame([21500, 18992, 2508, 7500, 4992, 4992], [
                $bench->value('2059A-I07-origin'), $bench->value('2059A-I07-other'), $bench->value('2059A-I07-residual'),
                $bench->value('2059A-I07-price'), $bench->value('2059A-I07-global'), $bench->value('2059A-I07-short'),
            ]);
            self::assertSame(4992, $bench->value('2059A-short'));
            self::assertStringStartsWith('I07', $bench->forms->form('2059a')?->lines()[0]->label ?? '');
            // The van leaves the 2054 (transport) and its depreciation the 2055.
            self::assertSame([21500, 18992], [$bench->value('MP'), $bench->value('QJ')]);
        });
    }
}
