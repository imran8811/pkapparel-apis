<?php

declare(strict_types=1);

namespace App\Models;

/**
 * The wholesale shop's departments: Men, Women… A department's page is /wholesale-shop/{slug} (its slug is kept in
 * products.segment). `possessive` is its name in titles: "Men's" in "Men's jeans pants".
 */
final class ShopDepartment extends ShopSection
{
    public const SLUG_MAX = 20;

    protected const TABLE = 'shop_departments';

    protected const FILLABLE = ['slug', 'name', 'possessive', 'sort_order'];

    protected const STYLE_COLUMN = 'segment';
}
