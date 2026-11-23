<?php

declare(strict_types=1);

namespace App\Models;

/**
 * How the wholesale shop's styles are grouped (owner request 2026-11-23): departments (Men, Women…) and categories
 * (Jeans pants, T-shirts…), kept by staff in Admin → Shop categories. A style has one of each, by slug (products.segment
 * and products.product_type). Slugs are part of the shop's addresses (/wholesale-shop/men/jeans-pant), so they never
 * change once made; names can. Which categories a department sells is kept by ShopPage.
 */
abstract class ShopSection extends Section
{
    protected const STYLES_TABLE = 'products';
}
