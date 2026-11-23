<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Departments and categories that staff keep for a shop: the stock's (StockSection) and the wholesale shop's
 * (ShopSection). A style has one of each, by slug, in a column of its table. Slugs are part of the pages' addresses, so
 * they never change once made; names can.
 */
abstract class Section extends Repository
{
    /** The table of the styles in them. */
    protected const STYLES_TABLE = '';

    /** The column of that table that holds the slug. */
    protected const STYLE_COLUMN = '';

    public const NAME_MAX = 60;

    public const SLUG_MAX = 20;

    /** @return list<array<string, mixed>> Every one in staff order, with the number of styles in it (any status) as `styles`. */
    public function withCounts(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT t.*, (SELECT COUNT(*) FROM ' . static::STYLES_TABLE . ' s WHERE s.' . static::STYLE_COLUMN . ' = t.slug) AS styles
             FROM ' . $this->table() . ' t ORDER BY t.sort_order, t.id',
        );

        return array_map(static function (array $row): array {
            $row = static::cast($row);
            $row['styles'] = (int) $row['styles'];

            return $row;
        }, $rows);
    }

    /** @return list<string> Every slug, in staff order. */
    public function slugs(): array
    {
        return array_map('strval', array_column($this->db->fetchAll('SELECT slug FROM ' . $this->table() . ' ORDER BY sort_order, id'), 'slug'));
    }

    /** @return array<string, mixed>|null */
    public function findBySlug(string $slug): ?array
    {
        $row = $this->db->fetch('SELECT * FROM ' . $this->table() . ' WHERE slug = ?', [$slug]);

        return $row === null ? null : static::cast($row);
    }

    public function slugExists(string $slug): bool
    {
        return $this->db->fetchValue('SELECT id FROM ' . $this->table() . ' WHERE slug = ?', [$slug]) !== null;
    }

    /** Whether another one has this name (in any letter case). */
    public function nameExists(string $name, ?int $exceptId = null): bool
    {
        return $this->db->fetchValue('SELECT id FROM ' . $this->table() . ' WHERE LOWER(name) = LOWER(?) AND id <> ?', [$name, $exceptId ?? 0]) !== null;
    }

    /** Styles in it, whatever their status. */
    public function styleCount(string $slug): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM ' . static::STYLES_TABLE . ' WHERE ' . static::STYLE_COLUMN . ' = ?', [$slug]);
    }
}
