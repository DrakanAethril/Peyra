<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing;

use App\Enum\EInvoicing\OperationCategory;
use App\Service\EInvoicing\InvoiceMentions;
use PHPUnit\Framework\TestCase;

/**
 * The new mentions an invoice owes a professional customer in France (step 6.3a): the customer's
 * SIREN and the operation's category; an individual, a foreign customer or a quote owes neither.
 */
final class InvoiceMentionsTest extends TestCase
{
    public function testAProfessionalCustomerInFranceOwesBoth(): void
    {
        $missing = InvoiceMentions::missing(true, false, 'FR', null, null, 'Garage Lenoir');

        self::assertCount(2, $missing);
        self::assertStringContainsString('SIREN du client Garage Lenoir', $missing[0]);
        self::assertStringContainsString('catégorie de l’opération', $missing[1]);
    }

    public function testNothingIsMissingOnceBothAreThere(): void
    {
        self::assertSame([], InvoiceMentions::missing(true, false, null, '552100554', OperationCategory::Goods, 'Garage Lenoir'));
    }

    public function testOnlyTheCategoryWhenTheSirenIsKnown(): void
    {
        $missing = InvoiceMentions::missing(true, false, '', '552100554', null, 'Garage Lenoir');

        self::assertCount(1, $missing);
        self::assertStringContainsString('catégorie', $missing[0]);
    }

    public function testNeitherForAnIndividualAForeignCustomerOrAQuote(): void
    {
        self::assertSame([], InvoiceMentions::missing(true, true, 'FR', null, null, 'Girard'));
        self::assertSame([], InvoiceMentions::missing(true, false, 'BE', null, null, 'Brasserie de Liège'));
        self::assertSame([], InvoiceMentions::missing(false, false, 'FR', null, null, 'Garage Lenoir'));
    }
}
