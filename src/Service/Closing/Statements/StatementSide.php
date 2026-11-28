<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

/** The statement a post belongs to: the balance sheet's assets or liabilities, or the income statement. */
enum StatementSide: string
{
    case Assets = 'assets';
    case Liabilities = 'liabilities';
    case Income = 'income';
}
