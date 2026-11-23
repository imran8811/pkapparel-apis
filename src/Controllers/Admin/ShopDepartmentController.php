<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Database;
use App\Models\ShopCategory;
use App\Models\ShopDepartment;
use App\Models\ShopPage;
use App\Services\ShopSections;
use App\Services\WebRevalidator;

/**
 * /v1/admin/shop/departments: Men, Women… A department's page is /wholesale-shop/{slug}. Its name in titles
 * (`possessive`, "Men's") is made from the name unless staff type one ("Kids'" for Kids).
 */
final class ShopDepartmentController extends ShopSectionController
{
    public function __construct(
        ShopDepartment $departments,
        private readonly ShopCategory $categories,
        private readonly ShopPage $pages,
        ShopSections $shop,
        Database $db,
        WebRevalidator $revalidator,
    ) {
        parent::__construct($departments, $shop, $db, $revalidator);
    }

    protected function label(): string
    {
        return 'department';
    }

    protected function rules(): array
    {
        return ['possessive' => 'nullable|string|max:' . ShopDepartment::NAME_MAX];
    }

    protected function prepare(array $data, ?array $before): array
    {
        $possessive = trim((string) ($data['possessive'] ?? ''));
        $data['possessive'] = $possessive === '' ? ShopSections::possessive($data['name']) : $possessive;

        return $data;
    }

    protected function saved(array $section, ?array $before, array $data): void
    {
        if ($before === null) {
            $this->shop->departmentAdded($section);
        } else {
            $this->shop->departmentRenamed($before, $section);
        }
    }

    protected function deleteProblem(array $section): ?string
    {
        // Every category is sold in a department, so the shop always has a category page.
        $names = array_column($this->categories->all(), 'name', 'slug');
        $only = array_values(array_filter(
            $this->pages->categoriesOf($section['slug']),
            fn (string $category): bool => $this->pages->departmentsOf($category) === [$section['slug']],
        ));
        if ($only === []) {
            return null;
        }
        $list = implode(', ', array_map(static fn (string $slug): string => $names[$slug] ?? $slug, $only));

        return count($only) === 1
            ? "{$list} is only sold in {$section['name']}: sell it in another department, or delete it, first."
            : "{$list} are only sold in {$section['name']}: sell them in another department, or delete them, first.";
    }

    protected function removed(array $section): void
    {
        $this->shop->departmentRemoved($section);
    }
}
