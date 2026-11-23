<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Database;
use App\Core\ValidationException;
use App\Models\CustomizationOption;
use App\Models\ProductTypes;
use App\Models\ShopCategory;
use App\Models\ShopDepartment;
use App\Models\ShopPage;
use App\Services\ShopSections;
use App\Services\WebRevalidator;

/**
 * /v1/admin/shop/categories: Jeans pants, T-shirts… A category is sold in the departments staff tick (`departments`,
 * at least one), each giving it a page (/wholesale-shop/{department}/{slug}). Its styles have the specs and sizes of its
 * `kind` (ProductTypes::KINDS). Changing the kind keeps what styles saved (specs the new kind lacks are no longer shown),
 * but not while styles use sizes the new kind doesn't have.
 */
final class ShopCategoryController extends ShopSectionController
{
    public function __construct(
        private readonly ShopCategory $categories,
        private readonly ShopDepartment $departments,
        private readonly ShopPage $pages,
        private readonly CustomizationOption $addons,
        ShopSections $shop,
        Database $db,
        WebRevalidator $revalidator,
    ) {
        parent::__construct($categories, $shop, $db, $revalidator);
    }

    protected function label(): string
    {
        return 'category';
    }

    protected function rules(): array
    {
        return [
            'kind' => 'required|in:' . implode(',', ProductTypes::kinds()),
            'departments' => 'nullable|array',
        ];
    }

    protected function prepare(array $data, ?array $before): array
    {
        $departments = $this->departments->all();
        $given = $data['departments'] ?? [];
        if (!array_is_list($given) || array_filter($given, 'is_string') !== $given || array_diff($given, array_column($departments, 'slug')) !== []) {
            throw new ValidationException(['departments' => 'Choose departments from the list.']);
        }
        // In the departments' order.
        $data['departments'] = array_values(array_intersect(array_column($departments, 'slug'), $given));
        if ($data['departments'] === []) {
            throw new ValidationException(['departments' => 'Choose at least one department.']);
        }
        if ($before === null) {
            return $data;
        }

        // A department keeps the category while it has styles of it.
        $names = array_column($departments, 'name', 'slug');
        foreach (array_diff($this->pages->departmentsOf($before['slug']), $data['departments']) as $slug) {
            $styles = $this->categories->styleCountIn($before['slug'], $slug);
            if ($styles > 0) {
                throw new ValidationException(['departments' => sprintf(
                    '%s has %d %s style%s (shown or not): move %s to another category first, or keep %s ticked.',
                    $names[$slug] ?? $slug,
                    $styles,
                    $before['name'],
                    $styles === 1 ? '' : 's',
                    $styles === 1 ? 'it' : 'them',
                    $names[$slug] ?? $slug,
                )]);
            }
        }
        // Styles keep their sizes, so the new kind must have them.
        if ($data['kind'] !== $before['kind']) {
            $unknown = array_diff_key($this->categories->sizeSystemsUsed($before['slug']), array_flip(ProductTypes::sizeSystems($data['kind'])));
            if ($unknown !== []) {
                $styles = array_sum($unknown);
                throw new ValidationException(['kind' => sprintf(
                    '%d style%s of %s use%s %s sizes, which %s don\'t have. Change %s sizes first.',
                    $styles,
                    $styles === 1 ? '' : 's',
                    $before['name'],
                    $styles === 1 ? 's' : '',
                    implode(' and ', array_keys($unknown)),
                    ProductTypes::label($data['kind']),
                    $styles === 1 ? 'its' : 'their',
                )]);
            }
        }

        return $data;
    }

    protected function saved(array $section, ?array $before, array $data): void
    {
        if ($before !== null) {
            $this->shop->categoryRenamed($before, $section);
        }
        $this->shop->categorySoldIn($section, $data['departments']);
    }

    protected function deleteProblem(array $section): ?string
    {
        foreach ($this->addons->all() as $addon) {
            if ($addon['product_types'] === [$section['slug']]) {
                return "The add-on “{$addon['name']}” is only offered with {$section['name']}: change it under Add-ons first.";
            }
        }

        return null;
    }

    protected function removed(array $section): void
    {
        $this->shop->categoryRemoved($section);
        // Add-ons offered with it and other categories stay with the others.
        foreach ($this->addons->all() as $addon) {
            if (in_array($section['slug'], $addon['product_types'], true)) {
                $this->addons->updateById($addon['id'], ['product_types' => array_values(array_diff($addon['product_types'], [$section['slug']]))]);
            }
        }
    }

    protected function decorate(array $sections): array
    {
        $order = $this->departments->slugs();
        $sold = $this->pages->departmentsByCategory();

        return array_map(static function (array $category) use ($order, $sold): array {
            $category['departments'] = array_values(array_intersect($order, $sold[$category['slug']] ?? []));

            return $category;
        }, $sections);
    }
}
