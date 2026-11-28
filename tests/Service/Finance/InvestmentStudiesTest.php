<?php

declare(strict_types=1);

namespace App\Tests\Service\Finance;

use App\Service\Finance\Investment\InvestmentStudies;
use App\Service\Finance\Investment\InvestmentStudyReader;
use App\Tests\Support\BuildsLedger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The door of the investment studies (step 5.5): every field checked before anything is saved, the
 * tables worked out from the saved hypotheses, the answers kept for the study's own cells only.
 */
final class InvestmentStudiesTest extends KernelTestCase
{
    use BuildsLedger;

    public function testHypothesesAreCheckedThenWorkedOut(): void
    {
        $dossier = $this->ledgerDossier();
        $door = self::getContainer()->get(InvestmentStudies::class);
        $study = $door->create($dossier, 'Centre d’usinage', 'test')['study'] ?? throw new \LogicException('created');

        $fields = ['label' => 'Centre d’usinage', 'amount' => '', 'years' => '12', 'residual' => '', 'workingCapital' => '', 'discountRate' => '0', 'taxRate' => '25', 'comment' => ''];
        self::assertSame([
            'amount' => 'Saisissez le coût de l’investissement, hors taxes.',
            'years' => 'La durée du projet est un nombre d’années, de 1 à 10.',
            'discountRate' => 'Le taux d’actualisation : un pourcentage positif à 100.',
        ], $door->saveProject($study, $fields, [], [], 'test'));
        self::assertNull($study->getProject(), 'Nothing is saved while a field is wrong.');

        $fields = ['amount' => '10000000', 'years' => '5', 'discountRate' => '10'] + $fields;
        self::assertSame([], $door->saveProject($study, $fields, array_fill(0, 5, '6000000'), array_fill(0, 5, '2000000'), 'test'));
        // A loan longer than the project, or above its cost, is refused.
        $financing = ['loanCapital' => '12000000', 'loanRate' => '5', 'loanYears' => '6', 'loanMode' => 'annuity', 'rent' => '', 'leaseYears' => '', 'option' => '', 'contribution' => '', 'openingCash' => ''];
        self::assertSame(['loanYears', 'loanCapital'], array_keys($door->saveFinancing($study, $financing, '', 'test')));
        self::assertSame([], $door->saveFinancing($study, ['loanCapital' => '10000000', 'loanYears' => '5'] + $financing, '', 'test'));

        // The textbook case of InvestmentCalculationsTest: NPV 32 677,54, IRR 22,11 %, the loan the least costly.
        $calculation = InvestmentStudyReader::calculate($study);
        self::assertSame(3_267_754, $calculation->project?->npv->cents);
        self::assertSame('22.11', (string) $calculation->project->irrPercent());
        self::assertSame(2_309_748, $calculation->loan?->rows[0]->payment->cents);
        self::assertSame('loan', $calculation->comparison?->best()->key);
        self::assertSame(2211, $calculation->cells()['irr']->cents);

        $door->saveAnswers($study, ['npv' => 3_267_754, 'irr' => 2_210, 'other.cell' => 1, 'flow.0' => null], array_keys($calculation->cells()), 'test');
        self::assertSame(['npv' => 3_267_754, 'irr' => 2_210], $study->getAnswers());
    }
}
