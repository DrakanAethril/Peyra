<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

/**
 * What a column of an inventory cycle's hypotheses holds (step 3.5), and so how it is typed, read and
 * kept (InventoryRows): a text, an account number, a third party's code, an amount in cents, a
 * percentage in hundredths (typed like an amount, « 50,00 »), a day, an exact decimal (an exchange
 * rate), a whole number, one of a list, a box.
 */
enum InventoryFieldType: string
{
    case Text = 'text';
    case Account = 'account';
    case ThirdParty = 'third_party';
    case Amount = 'amount';
    case Hundredths = 'hundredths';
    case Date = 'date';
    case Decimal = 'decimal';
    case Count = 'count';
    case Choice = 'choice';
    case Flag = 'flag';
}
