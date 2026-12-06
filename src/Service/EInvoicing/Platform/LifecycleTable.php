<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Enum\EInvoicing\LifecycleStatus;

/**
 * The transitions the simulated platform admits (lot 6, step 6.3d; `config/einvoicing/lifecycle.yaml`,
 * `transitions`, a choice of Peyra - the norm XP Z12-012 is not public): the statuses a deposit gives,
 * those the platform sets on its own after 200 in their order, what each other status must follow,
 * and the statuses after which nothing is accepted.
 */
final readonly class LifecycleTable
{
    /**
     * @param list<LifecycleStatus>                    $initial   what a deposit gives: 200 or 213
     * @param list<LifecycleStatus>                    $automatic set by the platform after 200, in this order
     * @param array<int, list<LifecycleStatus>>        $allowed   a status (by code) => the statuses it may follow
     * @param list<LifecycleStatus>                    $terminal  nothing follows them
     */
    public function __construct(
        public array $initial,
        public array $automatic,
        public array $allowed,
        public array $terminal,
    ) {
    }
}
