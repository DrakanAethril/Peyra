<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing;

use App\Enum\EInvoicing\OperationCategory;
use App\Service\EInvoicing\OperationCategories;
use PHPUnit\Framework\TestCase;

/**
 * The category a document's lines propose (step 6.3a): 701-703 and 707 are goods, 704-706 services,
 * 708 (carriage, packaging) and a free line follow the others, and nothing but them proposes nothing.
 */
final class OperationCategoriesTest extends TestCase
{
    public function testGoodsAlone(): void
    {
        self::assertSame(OperationCategory::Goods, OperationCategories::propose(['707100', '701000']));
    }

    public function testServicesAlone(): void
    {
        self::assertSame(OperationCategory::Services, OperationCategories::propose(['706000', '704000']));
    }

    public function testCarriageFollowsTheGoods(): void
    {
        self::assertSame(OperationCategory::Goods, OperationCategories::propose(['707000', '708500']));
        self::assertNull(OperationCategories::propose(['708500']));
    }

    public function testAFreeLineFollowsAndAloneProposesNothing(): void
    {
        self::assertSame(OperationCategory::Services, OperationCategories::propose(['706000', null]));
        self::assertNull(OperationCategories::propose([null, null]));
        self::assertNull(OperationCategories::propose([]));
    }

    public function testSupplyAndFittingIsBoth(): void
    {
        self::assertSame(OperationCategory::Both, OperationCategories::propose(['701000', '706000', null]));
        self::assertSame('M', OperationCategory::Both->code());
    }
}
