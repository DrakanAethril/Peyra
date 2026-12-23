<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Dossier\Dossier;
use App\Entity\Tax\VatFiling;
use App\Repository\Dossier\ExerciseRepository;
use App\Service\Accounting\Closing\ClosingReadings;
use App\Service\Tax\Portal\VatFilings;
use App\Service\Tax\Vat\VatCheck;
use App\Service\Tax\Vat\VatReturns;
use Doctrine\ORM\EntityManagerInterface;

/**
 * December 2026 of a case whose inventory is passed (step 11.2b): its CA3 as the books give it goes through the
 * blocking cadrage, is filed in January, and the closing of the year finds no gap in any of the twelve returns. In the dossier's context.
 */
trait FilesDecemberVat
{
    /** The turnover's control of December, for the figures of the case. */
    private function fileDecemberUnderBlockingControls(Dossier $dossier): VatCheck
    {
        $container = static::getContainer();
        $returns = $container->get(VatReturns::class);
        $period = $returns->period($dossier, new \DateTimeImmutable('2026-12-01')) ?? throw new \LogicException('December.');
        $bench = $returns->workbench($dossier, $period);
        self::assertSame([], $returns->record($dossier, $bench, $bench->computation->values, true, true, 'test', true), 'Une déclaration juste passe les contrôles bloquants après inventaire.');

        $exercise = $container->get(ExerciseRepository::class)->findAt($dossier, $period->end) ?? throw new \LogicException('2026');
        $dossier->moveDate(new \DateTimeImmutable('2027-01-12'), new \DateTimeImmutable('2026-12-23 10:00'));
        self::assertInstanceOf(VatFiling::class, $container->get(VatFilings::class)->file($dossier, $returns->workbench($dossier, $period), 'test'));
        $container->get(EntityManagerInterface::class)->flush();
        self::assertSame([], $container->get(ClosingReadings::class)->exerciseFacts($dossier, $exercise)->vat, 'La clôture ne relève aucun écart de TVA.');

        $bench = $returns->workbench($dossier, $period);

        return $bench->checks($bench->declared())[0];
    }
}
