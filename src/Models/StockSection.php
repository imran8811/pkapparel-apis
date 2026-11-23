<?php

declare(strict_types=1);

namespace App\Models;

/**
 * How stock listings are grouped (owner request 2026-11-17): departments (Men, Women, Boys) and categories (Jeans,
 * Cotton pants), kept by staff in Admin → Stock categories. A listing has one of each, by slug. Slugs are part of the
 * stock pages' addresses, so they never change once made; names can.
 */
abstract class StockSection extends Section
{
    protected const STYLES_TABLE = 'stock_styles';
}
