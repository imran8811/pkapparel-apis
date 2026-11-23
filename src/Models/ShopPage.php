<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * The wholesale shop's department pages (/wholesale-shop/men, product_type '') and category pages
 * (/wholesale-shop/men/jeans-pant), with the text staff edit under Category texts: title, intro, FAQ and SEO. Rows of
 * the `categories` table.
 *
 * A department sells a category when it has a page for it, so these rows are also which categories each department
 * sells (owner request 2026-11-23: staff choose them in Admin → Shop categories; ShopSections adds and removes pages).
 */
final class ShopPage
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return array_map([self::class, 'present'], $this->db->fetchAll('SELECT * FROM categories ORDER BY sort_order, id'));
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->db->fetch('SELECT * FROM categories WHERE id = ?', [$id]);

        return $row === null ? null : self::present($row);
    }

    /** @param array{title: string, intro_html: string, faq: list<array{question: string, answer: string}>, seo_title: ?string, seo_description: ?string} $data */
    public function update(int $id, array $data): void
    {
        $this->db->update('categories', [
            'title' => $data['title'],
            'intro_html' => $data['intro_html'],
            'faq' => self::json($data['faq']),
            'seo_title' => $data['seo_title'],
            'seo_description' => $data['seo_description'],
        ], ['id' => $id]);
    }

    /** @return array<string, list<string>> The departments that sell each category, by category slug. */
    public function departmentsByCategory(): array
    {
        $sold = [];
        foreach ($this->db->fetchAll("SELECT segment, product_type FROM categories WHERE product_type <> '' ORDER BY id") as $row) {
            $sold[(string) $row['product_type']][] = (string) $row['segment'];
        }

        return $sold;
    }

    /** @return list<string> The departments that sell a category. */
    public function departmentsOf(string $category): array
    {
        return array_map('strval', array_column($this->db->fetchAll('SELECT segment FROM categories WHERE product_type = ? ORDER BY id', [$category]), 'segment'));
    }

    /** @return list<string> The categories a department sells. */
    public function categoriesOf(string $department): array
    {
        return array_map('strval', array_column($this->db->fetchAll("SELECT product_type FROM categories WHERE segment = ? AND product_type <> '' ORDER BY id", [$department]), 'product_type'));
    }

    /** Whether there is such a page: a department's ($category '') or a category's in a department. */
    public function exists(string $department, string $category): bool
    {
        return $this->db->fetchValue('SELECT id FROM categories WHERE segment = ? AND product_type = ?', [$department, $category]) !== null;
    }

    /**
     * Adds a page with its first text, after the others; a page that exists keeps its own.
     *
     * @param list<array{question: string, answer: string}> $faq
     */
    public function add(string $department, string $category, string $title, string $introHtml, array $faq): void
    {
        if ($this->exists($department, $category)) {
            return;
        }
        $this->db->insert('categories', [
            'segment' => $department,
            'product_type' => $category,
            'title' => $title,
            'intro_html' => $introHtml,
            'faq' => self::json($faq),
            'sort_order' => (int) $this->db->fetchValue('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM categories'),
        ]);
    }

    /** Removes a page with its text: a department's ($category '') or a category's in a department. */
    public function remove(string $department, string $category): void
    {
        $this->db->execute('DELETE FROM categories WHERE segment = ? AND product_type = ?', [$department, $category]);
    }

    /** Gives a page still titled $old (its first title) the title $new. */
    public function retitle(string $department, string $category, string $old, string $new): void
    {
        $this->db->execute('UPDATE categories SET title = ? WHERE segment = ? AND product_type = ? AND title = ?', [$new, $department, $category, $old]);
    }

    /** @param list<array{question: string, answer: string}> $faq */
    private static function json(array $faq): string
    {
        return json_encode(array_values($faq), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'segment' => (string) $row['segment'],
            'product_type' => (string) $row['product_type'],
            'title' => (string) $row['title'],
            'intro_html' => (string) $row['intro_html'],
            'faq' => json_decode((string) $row['faq'], true) ?: [],
            'seo_title' => $row['seo_title'],
            'seo_description' => $row['seo_description'],
            'updated_at' => gmdate(DATE_ATOM, (int) strtotime($row['updated_at'] . ' UTC')),
        ];
    }
}
