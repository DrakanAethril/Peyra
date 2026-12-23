<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * What a sale sells, read from its revenue accounts (step 9C.4, pure): services (704 works, 705
 * studies, 706 services, and their rebates) or goods (701 to 703 products, 707 merchandise). The other
 * lines of a sale (708 accessory revenue, port or expenses recharged, a discount) follow the goods when
 * the sale has any, else the services when it has any.
 */
final class SaleNature
{
    /** French territory for VAT although not France in a third party's address. */
    public const string MONACO = 'MC';

    private const array SERVICES = ['704', '705', '706', '7094', '7095', '7096'];
    private const array GOODS = ['701', '702', '703', '707', '7091', '7092', '7093', '7097'];

    /**
     * @param list<string> $accounts the accounts of a sale's base lines
     *
     * @return list<bool> for each, whether it is a service
     */
    public static function services(array $accounts): array
    {
        $starts = static fn (string $account, array $prefixes): bool => array_any($prefixes, static fn (string $prefix): bool => str_starts_with($account, $prefix));
        $goods = array_any($accounts, static fn (string $a): bool => $starts($a, self::GOODS));
        $services = array_any($accounts, static fn (string $a): bool => $starts($a, self::SERVICES));

        return array_map(static fn (string $a): bool => $starts($a, self::SERVICES) || ($services && !$goods), $accounts);
    }

    /**
     * Whether a sale delivers goods: their VAT is due on delivery, on debits or not.
     *
     * @param list<string> $accounts
     */
    public static function hasGoods(array $accounts): bool
    {
        return array_any($accounts, static fn (string $a): bool => array_any(self::GOODS, static fn (string $prefix): bool => str_starts_with($a, $prefix)));
    }
}
