<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

/** A budget, or one of its tables, that cannot be calculated as set (lot 5, step 5.3), with the sentence to print. */
final class BudgetRefused extends \DomainException
{
}
