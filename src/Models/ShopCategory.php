<?php

declare(strict_types=1);

namespace App\Models;

/**
 * The wholesale shop's categories: Jeans pants, T-shirts… A category's page in a department is
 * /wholesale-shop/{department}/{slug} (its slug is kept in products.product_type). Its styles have the specs and sizes
 * of its `kind` (ProductTypes::KINDS): cargo shorts could have those of jeans shorts.
 */
final class ShopCategory extends ShopSection
{
    public const SLUG_MAX = 40;

    protected const TABLE = 'shop_categories';

    protected const FILLABLE = ['slug', 'name', 'kind', 'sort_order'];

    protected const STYLE_COLUMN = 'product_type';

    /** Styles of the category in a department, whatever their status. */
    public function styleCountIn(string $slug, string $department): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM products WHERE product_type = ? AND segment = ?', [$slug, $department]);
    }

    /** Styles of the category in each size system: {"waist": 3}. @return array<string, int> */
    public function sizeSystemsUsed(string $slug): array
    {
        $rows = $this->db->fetchAll('SELECT size_system, COUNT(*) AS styles FROM products WHERE product_type = ? GROUP BY size_system', [$slug]);

        return array_map('intval', array_column($rows, 'styles', 'size_system'));
    }
}
