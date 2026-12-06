<?php

declare(strict_types=1);

namespace App\Tests\Service\Document\Processing;

use App\Enum\Accounting\AssistanceLevel;
use App\Service\Document\Processing\EInvoicePieceControls;
use App\Service\Document\Processing\PieceControl;
use App\Service\EInvoicing\Cii\CiiFault;
use PHPUnit\Framework\TestCase;

/**
 * The controls a Factur-X adds to its pièce (step 6.3g): the buyer's SIREN against the dossier's, the same invoice
 * already among the pièces, the rules of the norm for one deposited by hand; blocking at G and B unless a 207
 * (or a reserve) was posted, warning at A, nothing at 0.
 */
final class EInvoicePieceControlsTest extends TestCase
{
    private const string OWN = '999412736';

    public function testTheDossiersOwnInvoicePasses(): void
    {
        $controls = EInvoicePieceControls::check(self::OWN, self::OWN, [], [], AssistanceLevel::Guided, false);

        self::assertSame([['Acheteur : le SIREN du dossier (999412736)', true, false]], self::flat($controls));
    }

    public function testAnotherCompanysInvoiceIsToBeRefusedAndStopsAtGAndB(): void
    {
        foreach ([AssistanceLevel::Guided, AssistanceLevel::Blocking] as $level) {
            $controls = EInvoicePieceControls::check('512904331', self::OWN, [], [], $level, false);
            self::assertSame([['Facture d’une autre société : l’acheteur porte le SIREN 512904331, le dossier le SIREN 999412736. À refuser, motif DEST_ERR.', false, true]], self::flat($controls));
        }
        // A: it warns; a 207 posted (the reserve): it no longer stops.
        self::assertFalse(EInvoicePieceControls::check('512904331', self::OWN, [], [], AssistanceLevel::Warnings, false)[0]->blocking);
        self::assertFalse(EInvoicePieceControls::check('512904331', self::OWN, [], [], AssistanceLevel::Guided, true)[0]->blocking);
        // 0: nothing runs.
        self::assertSame([], EInvoicePieceControls::check('512904331', self::OWN, ['FA-1'], [new CiiFault('BR-CO-15', 'x')], AssistanceLevel::None, false));
    }

    public function testAnInvoiceWithoutTheBuyersSirenSaysSo(): void
    {
        $controls = EInvoicePieceControls::check(null, self::OWN, [], [], AssistanceLevel::Blocking, false);

        self::assertSame('La facture ne porte pas le SIREN de l’acheteur : rien ne dit qu’elle est adressée au dossier. À refuser, motif DEST_ERR.', $controls[0]->message);
        self::assertTrue($controls[0]->blocking);
        self::assertSame([], EInvoicePieceControls::check(null, '', [], [], AssistanceLevel::Guided, false), 'A dossier without SIREN compares nothing.');
    }

    public function testTheSameInvoiceTwiceAndTheRulesOfAHandDepositFail(): void
    {
        $controls = EInvoicePieceControls::check(self::OWN, self::OWN, ['FA-2611-0457'], [new CiiFault('BR-CO-15', 'Le total TTC n’est pas la somme du HT et de la TVA.'), new CiiFault('G1.24', 'Taux de TVA de 19 % hors de la liste française.')], AssistanceLevel::Guided, false);

        self::assertSame([
            ['Acheteur : le SIREN du dossier (999412736)', true, false],
            ['Même fournisseur et même numéro que la pièce FA-2611-0457 : un doublon ne se comptabilise pas deux fois.', false, true],
            ['Règle BR-CO-15 : Le total TTC n’est pas la somme du HT et de la TVA.', false, true],
            ['Règle G1.24 : Taux de TVA de 19 % hors de la liste française.', false, true],
        ], self::flat($controls));
    }

    /**
     * @param list<PieceControl> $controls
     *
     * @return list<array{string, bool, bool}>
     */
    private static function flat(array $controls): array
    {
        return array_map(static fn (PieceControl $control): array => [$control->message, $control->passed, $control->blocking], $controls);
    }
}
