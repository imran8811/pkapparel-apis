<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ProductTypes;
use App\Models\ShopCategory;
use App\Models\ShopDepartment;
use App\Models\ShopPage;

/**
 * The wholesale shop's departments and categories and their pages (owner request 2026-11-23). A department has a page
 * (/wholesale-shop/{department}) and one for each category it sells (/wholesale-shop/{department}/{category}), with a
 * text staff edit under Category texts (ShopPage). A new page starts with a title and an intro until staff write
 * theirs; a page that goes away redirects to the page above it, and a page that comes back takes its address back.
 *
 * Titles follow renames while staff keep them as they were made: "Men's jeans pants" becomes "Men's jeans" when the
 * category is renamed Jeans, but a title staff changed stays.
 *
 * Callers run these inside a transaction and then refresh the website (categories, products and redirects).
 */
final class ShopSections
{
    /** The question a new category page starts with, as the shop's made-to-order pages have it. */
    private const FAQ = [[
        'question' => 'How do I order a style that is not in the shop?',
        'answer' => 'Send us a design, a tech pack, a photo or a sample through the quote form or on WhatsApp. We reply with a price, and you can order a sample first.',
    ]];

    public function __construct(
        private readonly ShopDepartment $departments,
        private readonly ShopCategory $categories,
        private readonly ShopPage $pages,
        private readonly Redirects $redirects,
    ) {
    }

    /** "Men's" for Men, "Boys'" for Boys: a department's name in titles, unless staff type another. */
    public static function possessive(string $name): string
    {
        $name = trim($name);

        return preg_match('/s$/i', $name) === 1 ? "{$name}'" : "{$name}'s";
    }

    /** "Men's clothing": the first title of a department's page. */
    public static function departmentTitle(string $possessive): string
    {
        return "{$possessive} clothing";
    }

    /** "Men's jeans pants", but "Men's T-shirts" (a capital that is more than a first letter stays): a category page's first title, as the website's categoryLabel(). */
    public static function categoryTitle(string $possessive, string $category): string
    {
        $name = preg_match('/^\p{Lu}\p{Ll}/u', $category) === 1 ? mb_strtolower(mb_substr($category, 0, 1)) . mb_substr($category, 1) : $category;

        return "{$possessive} {$name}";
    }

    /** Staff-typed names as text in a page's first intro (which is HTML). */
    private static function html(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function departmentPath(string $department): string
    {
        return "/wholesale-shop/{$department}";
    }

    public static function categoryPath(string $department, string $category): string
    {
        return "/wholesale-shop/{$department}/{$category}";
    }

    /**
     * The departments and categories in staff order, each category with the departments that sell it (in their order)
     * and whether its styles have a stretch setting (denim and twill do, knit tops don't).
     *
     * @return array{departments: list<array<string, mixed>>, categories: list<array<string, mixed>>}
     */
    public function describe(): array
    {
        $departments = $this->departments->all();
        $order = array_column($departments, 'slug');
        $sold = $this->pages->departmentsByCategory();

        return [
            'departments' => array_map(
                static fn (array $department): array => ['slug' => $department['slug'], 'name' => $department['name'], 'possessive' => $department['possessive']],
                $departments,
            ),
            'categories' => array_map(static fn (array $category): array => [
                'slug' => $category['slug'],
                'name' => $category['name'],
                'kind' => $category['kind'],
                'stretch' => ProductTypes::hasStretch($category['kind']),
                'departments' => array_values(array_intersect($order, $sold[$category['slug']] ?? [])),
            ], $this->categories->all()),
        ];
    }

    /** @param array<string, mixed> $department A new department's page. */
    public function departmentAdded(array $department): void
    {
        $title = self::departmentTitle($department['possessive']);
        $this->pages->add(
            $department['slug'],
            '',
            $title,
            '<p>' . self::html($title) . ', made to order in our factory in Lahore: choose a style, then the colors and sizes you need, or send us your own design.</p>',
            [],
        );
        $this->redirects->pagesRestored([self::departmentPath($department['slug'])]);
    }

    /**
     * A department that goes: its page leads to the shop, and its category pages to the shop's list of that category.
     *
     * @param array<string, mixed> $department
     */
    public function departmentRemoved(array $department): void
    {
        $moves = [self::departmentPath($department['slug']) => '/wholesale-shop'];
        foreach ($this->pages->categoriesOf($department['slug']) as $category) {
            $moves[self::categoryPath($department['slug'], $category)] = '/wholesale-shop?type=' . $category;
            $this->pages->remove($department['slug'], $category);
        }
        $this->pages->remove($department['slug'], '');
        $this->redirects->pagesRemoved($moves);
    }

    /**
     * A department's new name in titles: its pages still titled with the old one follow.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function departmentRenamed(array $before, array $after): void
    {
        if ($before['possessive'] === $after['possessive']) {
            return;
        }
        $this->pages->retitle($after['slug'], '', self::departmentTitle($before['possessive']), self::departmentTitle($after['possessive']));
        foreach ($this->categories->all() as $category) {
            $this->pages->retitle(
                $after['slug'],
                $category['slug'],
                self::categoryTitle($before['possessive'], $category['name']),
                self::categoryTitle($after['possessive'], $category['name']),
            );
        }
    }

    /**
     * A category's departments from now on (in any order): pages are added for the new ones and removed from the
     * others, whose addresses then lead to the department's page.
     *
     * @param array<string, mixed> $category
     * @param list<string> $departments slugs
     */
    public function categorySoldIn(array $category, array $departments): void
    {
        $current = $this->pages->departmentsOf($category['slug']);
        $restored = [];
        foreach (array_diff($departments, $current) as $slug) {
            $department = $this->departments->findBySlug($slug);
            if ($department === null) {
                continue;
            }
            $title = self::categoryTitle($department['possessive'], $category['name']);
            $this->pages->add($slug, $category['slug'], $title, '<p>' . self::html($title) . ', made to order in our factory in Lahore, in your colors and sizes and with your own labels if you like.</p>', self::FAQ);
            $restored[] = self::categoryPath($slug, $category['slug']);
        }
        $moves = [];
        foreach (array_diff($current, $departments) as $slug) {
            $this->pages->remove($slug, $category['slug']);
            $moves[self::categoryPath($slug, $category['slug'])] = self::departmentPath($slug);
        }
        $this->redirects->pagesRestored($restored);
        $this->redirects->pagesRemoved($moves);
    }

    /**
     * A category's new name: its pages still titled with the old one follow.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function categoryRenamed(array $before, array $after): void
    {
        if ($before['name'] === $after['name']) {
            return;
        }
        foreach ($this->departments->all() as $department) {
            $this->pages->retitle(
                $department['slug'],
                $after['slug'],
                self::categoryTitle($department['possessive'], $before['name']),
                self::categoryTitle($department['possessive'], $after['name']),
            );
        }
    }

    /** @param array<string, mixed> $category A category that goes: its pages lead to their departments' pages. */
    public function categoryRemoved(array $category): void
    {
        $this->categorySoldIn($category, []);
    }
}
