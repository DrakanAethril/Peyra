<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting\Closing;

use App\Enum\Accounting\AssistanceLevel;
use App\Service\Accounting\Closing\ClosingCheck;
use App\Service\Accounting\Closing\ClosingChecks;
use App\Service\Accounting\Closing\ClosingFacts;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/** The controls before a closing, level by level (step 3.8; design-ux.md § 4.8). */
final class ClosingChecksTest extends TestCase
{
    public function testAnExerciseWithEverythingDonePasses(): void
    {
        $checks = ClosingChecks::of(new ClosingFacts(true, 0, [], 0, [], [], null, [], true, Money::cents(1_000), Money::cents(1_000)), Assistance::at(AssistanceLevel::Blocking));

        self::assertSame(['Brouillard', 'Comptes d’attente', 'Lettrage', 'Rapprochement bancaire', 'TVA', 'Équilibre', 'Travaux d’inventaire', 'Impôt sur les sociétés'], array_map(static fn (ClosingCheck $check): string => $check->label, $checks));
        self::assertSame(['passed'], array_values(array_unique(array_map(static fn (ClosingCheck $check): string => $check->state, $checks))));
        self::assertFalse(ClosingChecks::blocks($checks));
        self::assertSame('La balance est équilibrée : 10,00 au débit comme au crédit.', $checks[5]->text);
    }

    public function testGuidedBlocksAndExplains(): void
    {
        $checks = ClosingChecks::of(self::failing(), Assistance::at(AssistanceLevel::Guided));

        self::assertTrue(ClosingChecks::blocks($checks));
        self::assertSame(['blocking', 'blocking', 'blocking', 'blocking', 'blocking', 'passed', 'blocking', 'blocking'], array_map(static fn (ClosingCheck $check): string => $check->state, $checks));
        self::assertSame('3 écritures au brouillard : validez-les ou supprimez-les avant de clore.', $checks[0]->text);
        self::assertSame('Comptes d’attente non soldés : 471000 (50,00 D), 472000 (12,50 C).', $checks[1]->text);
        self::assertSame(['app_accounting_consultation', ['account' => '471000']], [$checks[1]->route, $checks[1]->query]);
        self::assertSame('2 comptes portent des lignes qui se soldent sans être lettrées.', $checks[2]->text);
        self::assertSame('Reste à passer : stocks, extournes.', $checks[6]->text);
        self::assertNotNull($checks[0]->explanation);
        self::assertNull($checks[5]->route);
    }

    public function testBlockingBlocksWithoutExplaining(): void
    {
        $checks = ClosingChecks::of(self::failing(), Assistance::at(AssistanceLevel::Blocking));

        self::assertTrue(ClosingChecks::blocks($checks));
        self::assertNull($checks[0]->explanation);
    }

    public function testWarningsWarnAndTheBrouillardIsValidatedByTheClosing(): void
    {
        $checks = ClosingChecks::of(self::failing(), Assistance::at(AssistanceLevel::Warnings));

        self::assertFalse(ClosingChecks::blocks($checks));
        self::assertSame(['warning', 'warning', 'warning', 'warning', 'warning', 'passed', 'warning', 'warning'], array_map(static fn (ClosingCheck $check): string => $check->state, $checks));
        self::assertSame('3 écritures au brouillard seront validées à la clôture.', $checks[0]->text);
    }

    public function testNoSafetyNetKeepsOnlyTheRefusals(): void
    {
        self::assertSame([], ClosingChecks::of(self::failing(), Assistance::at(AssistanceLevel::None)));

        $checks = ClosingChecks::of(new ClosingFacts(true, 3, refusals: ['La date du dossier ne l’a pas atteint.']), Assistance::at(AssistanceLevel::None));
        self::assertSame([['Clôture', 'blocking', 'La date du dossier ne l’a pas atteint.']], array_map(static fn (ClosingCheck $check): array => [$check->label, $check->state, $check->text], $checks));
        self::assertTrue(ClosingChecks::blocks($checks));
    }

    public function testAPeriodChecksItsBrouillardBankVatAndPayroll(): void
    {
        $checks = ClosingChecks::of(new ClosingFacts(false, 1, vat: ['Mars 2026 : déclaration à préparer.'], bank: [], payroll: ['La paie de mars 2026 n’est pas close.']), Assistance::at(AssistanceLevel::Warnings));

        self::assertSame([
            ['Brouillard', 'warning', '1 écriture au brouillard sera validée à la clôture.'],
            ['Rapprochement bancaire', 'passed', 'Les comptes bancaires sont rapprochés jusqu’au dernier jour.'],
            ['TVA', 'warning', 'Mars 2026 : déclaration à préparer.'],
            ['Paie', 'warning', 'La paie de mars 2026 n’est pas close.'],
        ], array_map(static fn (ClosingCheck $check): array => [$check->label, $check->state, $check->text], $checks));
    }

    private static function failing(): ClosingFacts
    {
        return new ClosingFacts(
            exercise: true,
            drafts: 3,
            suspense: ['471000' => Money::cents(5_000), '472000' => Money::cents(-1_250)],
            toLetter: 2,
            vat: ['Mars 2026 : déclaration à préparer.'],
            bank: ['BQ : rapproché jusqu’au 28/02/2026 seulement.'],
            inventory: ['stocks', 'extournes'],
            corporateTax: false,
            debit: Money::cents(1_000),
            credit: Money::cents(1_000),
        );
    }
}
