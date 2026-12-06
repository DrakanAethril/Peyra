<?php

declare(strict_types=1);

namespace App\Service\EInvoicing;

use App\Enum\EInvoicing\OperationCategory;

/**
 * The category of the operation a sales document is proposed with (lot 6, step 6.3a, pure), read from
 * the revenue accounts of its lines' articles: 701 to 703 and 707 sell goods, 704 to 706 services;
 * 708 (port, packing, accessory income) and a free line follow the other lines. Goods and services
 * together are « les deux ». Nothing but accessories and free lines: no proposal, the person chooses.
 *
 * Peyra's rule, not the administration's (plan, donnees/facture-electronique/calendrier-et-mentions.yaml,
 * `operation_category_rule`, verified: false). A supply with fitting (« fourniture et pose ») is a
 * service for the VAT although its supplies are in 701: the proposal says « les deux », and the
 * category stays the person's to change on the draft (QUESTIONS.md, 2026-12-05).
 */
final class OperationCategories
{
    /** @var list<string> */
    public const array GOODS = ['701', '702', '703', '707'];

    /** @var list<string> */
    public const array SERVICES = ['704', '705', '706'];

    /**
     * @param list<?string> $accounts the revenue account of each line's article (« 701000 »); null for a free line or an article without one
     */
    public static function propose(array $accounts): ?OperationCategory
    {
        $goods = false;
        $services = false;
        foreach ($accounts as $account) {
            $root = null === $account ? '' : substr($account, 0, 3);
            $goods = $goods || \in_array($root, self::GOODS, true);
            $services = $services || \in_array($root, self::SERVICES, true);
        }

        return match (true) {
            $goods && $services => OperationCategory::Both,
            $goods => OperationCategory::Goods,
            $services => OperationCategory::Services,
            default => null,
        };
    }
}
