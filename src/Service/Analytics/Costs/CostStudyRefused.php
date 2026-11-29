<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

/** A cost study that cannot be calculated as set (lot 5, step 5.2), with the sentence to print. */
final class CostStudyRefused extends \DomainException
{
}
