<?php

namespace App\Support;

final class FuelCustomerAccess
{
    /** @param list<string> $permissions */
    public static function capabilities(int $businessId, array $permissions): array
    {
        $search = in_array(Permissions::CUSTOMERS_VIEW, $permissions, true)
            && module_enabled('customers', $businessId);

        return [
            'customer_search' => $search,
            'customer_tax_lookup' => $search
                && in_array(Permissions::CUSTOMERS_CREATE, $permissions, true)
                && module_enabled('fel_gt', $businessId),
        ];
    }
}
