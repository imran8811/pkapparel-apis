<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Database;
use App\Core\HtmlSanitizer;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Text;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Product;
use App\Models\ProductColor;
use App\Models\ProductTypes;
use App\Models\ShopCategory;
use App\Models\ShopDepartment;
use App\Models\ShopPage;
use App\Models\SizeChart;
use App\Services\ImageStore;
use App\Services\Redirects;
use App\Services\ShopSections;
use App\Services\WebRevalidator;

/** Styles in the wholesale shop (admin and editor). Colors and their photos are saved by ProductColorController. */
final class ProductController extends AdminController
{
    public function __construct(
        private readonly Product $products,
        private readonly ProductColor $colors,
        private readonly SizeChart $charts,
        private readonly HtmlSanitizer $sanitizer,
        private readonly WebRevalidator $revalidator,
        private readonly Redirects $redirects,
        private readonly ImageStore $images,
        private readonly Database $db,
        private readonly ShopDepartment $departments,
        private readonly ShopCategory $categories,
        private readonly ShopPage $pages,
        private readonly ShopSections $sections,
    ) {
    }

    /** GET /v1/admin/products?status=active&q=…&page=1: the newest styles first. */
    public function index(Request $request): Response
    {
        $this->authorize($request, 'editor');
        [$page, $perPage] = $this->pagination($request, 50);
        $filters = Validator::make($request->allQuery(), [
            'status' => 'nullable|in:' . implode(',', Product::STATUSES),
            'q' => 'nullable|string|max:80',
        ])->validate();

        $result = $this->products->adminList($filters['status'] ?? null, $filters['q'] ?? null, $page, $perPage);
        $items = array_map(static fn (array $p): array => [
            'id' => $p['id'],
            'slug' => $p['slug'],
            'name' => $p['name'],
            'style_no' => $p['style_no'],
            'segment' => $p['segment'],
            'product_type' => $p['product_type'],
            'price_cents' => $p['price_cents'],
            'status' => $p['status'],
            'is_featured' => $p['is_featured'],
            'color_count' => $p['color_count'],
            'thumbnail' => $p['thumbnail'] ?? null,
            // The date added: the list is newest first.
            'created_at' => $p['created_at'],
            'updated_at' => $p['updated_at'],
        ], $result['items']);

        return Response::data($items, self::paginationMeta($page, $perPage, $result['total']) + ['counts' => $this->products->countByStatus()]);
    }

    /**
     * GET /v1/admin/product-types: the size systems, the kinds with their specs (`types`), and the shop's departments and
     * categories (each with its kind and the departments that sell it), for the style, size chart, add-on and stock forms.
     */
    public function types(Request $request): Response
    {
        $this->authorize($request, 'editor', 'sales');

        return Response::data(ProductTypes::describe() + $this->sections->describe());
    }

    /** GET /v1/admin/products/{id}: the style with all its colors, photos and price tiers. */
    public function show(Request $request): Response
    {
        $this->authorize($request, 'editor');

        return Response::data($this->present($this->id($request)));
    }

    /**
     * POST /v1/admin/products: the first color may come along as "color": {name, images, code?, hex?}; it is checked
     * first, so the style is saved with it or not at all. With a photo, the style is shown in the shop at once (owner
     * request 2026-11-16: the add form publishes); without one it is a draft, as a style needs a photo to be shown.
     */
    public function store(Request $request): Response
    {
        $this->authorize($request, 'editor');
        $data = $this->validated($request, null);
        $color = $this->firstColor($request->all()['color'] ?? null);
        $data['status'] = $color !== null && $color['photos'] !== [] ? 'active' : 'draft';
        $tiers = $data['tiers'];
        unset($data['tiers']);

        $id = $this->db->transaction(function () use ($data, $tiers, $color): int {
            $id = $this->products->create($data);
            $this->products->replaceTiers($id, $tiers);
            if ($color !== null) {
                $this->colors->create($id, $color['data'], $color['photos']);
            }

            return $id;
        });
        $this->revalidator->revalidate(['products', 'product:' . $data['slug']]);

        return Response::data($this->present($id), [], 201);
    }

    /** PUT /v1/admin/products/{id} */
    public function update(Request $request): Response
    {
        $this->authorize($request, 'editor');
        $id = $this->id($request);
        $before = $this->findOrFail($id);
        $data = $this->validated($request, $id);

        if ($data['status'] === 'active' && !$this->hasColorWithPhoto($id)) {
            throw new ValidationException(['status' => 'Add at least one color with a photo before showing this style in the shop.']);
        }
        $tiers = $data['tiers'];
        unset($data['tiers']);

        $this->products->update($id, $data);
        $this->products->replaceTiers($id, $tiers);
        $this->products->touch($id);
        // A style that was in the shop keeps its old address working.
        if ($before['status'] === 'active') {
            $this->redirects->moved(self::path($before), self::path($data), 'style');
        }
        $this->revalidator->revalidate(array_values(array_unique(['products', 'product:' . $before['slug'], 'product:' . $data['slug']])));

        return Response::data($this->present($id));
    }

    /** DELETE /v1/admin/products/{id} */
    public function destroy(Request $request): Response
    {
        $this->authorize($request, 'editor');
        $id = $this->id($request);
        $product = $this->findOrFail($id);

        $this->products->delete($id);
        $this->revalidator->revalidate(['products', 'product:' . $product['slug']]);

        return Response::noContent();
    }

    /**
     * A new style's first color, with its photos (more colors, their own prices and fabric details are added on the
     * style's page). Without a code (the add form has none), the next free one is used.
     *
     * @return array{data: array<string, mixed>, photos: list<array{path: string, alt: string, width: int, height: int}>}|null
     */
    private function firstColor(mixed $input): ?array
    {
        if ($input === null) {
            return null;
        }
        $data = self::nested($input, ['code' => ['nullable', ...ProductColor::CODE_RULES]] + ProductColor::RULES, 'color');
        if (isset($data['code']) && $this->colors->codeExists($data['code'])) {
            throw new ValidationException(['color.code' => 'Another color already uses this code.']);
        }
        $data['code'] ??= $this->colors->nextCode();
        $photos = $this->images->photos($input['images'] ?? [], ProductColor::MAX_PHOTOS, 'color.images');

        return [
            'data' => [
                'code' => $data['code'],
                'name' => $data['name'],
                'slug' => Text::slug($data['name'], 70) ?: 'color',
                'hex' => isset($data['hex']) ? strtolower($data['hex']) : null,
                'price_cents' => null,
                'spec_overrides' => [],
                'is_active' => true,
                'sort_order' => 10,
            ],
            'photos' => $photos,
        ];
    }

    /** @return array<string, mixed> */
    private function present(int $id): array
    {
        $product = $this->findOrFail($id);
        $product['specs'] = ProductTypes::values($product);
        $product['colors'] = $this->colors->forProducts([$id], false)[$id] ?? [];
        $product['tiers'] = $this->products->tiers($id);

        return $product;
    }

    /** @return array<string, mixed> */
    private function findOrFail(int $id): array
    {
        return $this->products->find($id) ?? throw HttpException::notFound('This style does not exist.');
    }

    /** @param array<string, mixed> $product The style's address in the shop. */
    private static function path(array $product): string
    {
        return "/wholesale-shop/{$product['segment']}/{$product['product_type']}/{$product['slug']}";
    }

    private function hasColorWithPhoto(int $id): bool
    {
        foreach ($this->colors->forProducts([$id], true, 1)[$id] ?? [] as $color) {
            if ($color['images'] !== []) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?int $id): array
    {
        $input = $request->all();
        $data = Validator::make($input, [
            'name' => 'required|string|min:3|max:200',
            'slug' => 'nullable|slug|max:190',
            'style_no' => 'nullable|string|max:40',
            'segment' => 'required|in:' . implode(',', $this->departments->slugs()),
            'product_type' => 'required|in:' . implode(',', $this->categories->slugs()),
            'specs' => 'nullable|array',
            'description_html' => 'nullable|string|max:200000',
            'features' => 'nullable|array|max:12',
            'size_system' => 'nullable|in:' . implode(',', array_keys(ProductTypes::SIZE_SYSTEMS)),
            'sizes' => 'required|array|max:20',
            'size_chart_id' => 'nullable|int|min:1',
            'price_cents' => 'required|int|min:1|max:100000000',
            'moq_per_color' => 'nullable|int|min:1|max:100000',
            'min_pcs_per_size' => 'nullable|int|min:1|max:10000',
            'lead_time_days' => 'nullable|int|min:1|max:365',
            'sample_price_cents' => 'nullable|int|min:0|max:10000000',
            'piece_weight_g' => 'nullable|int|min:1|max:10000',
            'pcs_per_carton' => 'nullable|int|min:1|max:10000',
            'carton_length_mm' => 'nullable|int|min:1|max:5000',
            'carton_width_mm' => 'nullable|int|min:1|max:5000',
            'carton_height_mm' => 'nullable|int|min:1|max:5000',
            'carton_weight_g' => 'nullable|int|min:0|max:100000',
            'seo_title' => 'nullable|string|max:200',
            'seo_description' => 'nullable|string|max:320',
            'status' => 'nullable|in:' . implode(',', Product::STATUSES),
            'is_featured' => 'nullable|bool',
            'sort_order' => 'nullable|int|min:0|max:1000000',
        ])->validate();

        $data += array_fill_keys(['style_no', 'size_chart_id', 'moq_per_color', 'min_pcs_per_size', 'lead_time_days', 'sample_price_cents', 'piece_weight_g', 'pcs_per_carton',
            'carton_length_mm', 'carton_width_mm', 'carton_height_mm', 'carton_weight_g', 'seo_title', 'seo_description'], null);
        $data['status'] ??= 'draft';
        $data['is_featured'] ??= false;
        $data['sort_order'] ??= 0;

        // Without one, the address is made from the name and style no.
        $data['slug'] = ($data['slug'] ?? null) ?: Text::styleSlug($data['name'], $data['style_no']);
        if ($this->products->slugExists($data['slug'], $id)) {
            throw new ValidationException(['slug' => 'Another style already uses this web address.']);
        }
        // The style's specs and sizes are those of its category's kind.
        $category = $this->categories->findBySlug($data['product_type']) ?? throw new ValidationException(['product_type' => 'Choose a category from the list.']);
        if (!$this->pages->exists($data['segment'], $category['slug'])) {
            throw new ValidationException(['product_type' => sprintf('%s are only for %s.', $category['name'], $this->departmentsText($category['slug']))]);
        }
        $kind = (string) $category['kind'];
        $data['size_system'] ??= ProductTypes::sizeSystems($kind)[0];
        if (!in_array($data['size_system'], ProductTypes::sizeSystems($kind), true)) {
            throw new ValidationException(['size_system' => sprintf('%s use %s.', $category['name'], self::systemsText($kind))]);
        }
        if ($data['size_chart_id'] !== null) {
            $chart = $this->charts->find($data['size_chart_id']) ?? throw new ValidationException(['size_chart_id' => 'This size chart does not exist.']);
            if ($chart['size_system'] !== $data['size_system']) {
                throw new ValidationException(['size_chart_id' => sprintf('This chart is for %s. Choose a chart for %s.', self::systemName($chart['size_system']), self::systemName($data['size_system']))]);
            }
        }

        $data['description_html'] = $this->sanitizer->sanitize((string) ($data['description_html'] ?? ''));
        $data['features'] = self::textList($input['features'] ?? [], 'features', 12, 120);
        $data['sizes'] = self::sizes(self::textList($input['sizes'] ?? [], 'sizes', 20, 12), $data['size_system']);
        unset($data['specs']);
        $data += self::specs($input['specs'] ?? [], $kind);
        $data['tiers'] = self::tiers($input['tiers'] ?? [], $data['price_cents']);

        return $data;
    }

    /**
     * The specs of the style's kind: shared ones in their columns, the others in `attributes`.
     * Specs the kind does not show are cleared (e.g. stretch when a style becomes a T-shirt).
     *
     * @return array<string, mixed>
     */
    private static function specs(mixed $input, string $kind): array
    {
        if (!is_array($input)) {
            throw new ValidationException(['specs' => 'Must be a list of details.']);
        }
        $data = array_fill_keys(ProductTypes::COLUMNS, null);
        $attributes = [];
        foreach (ProductTypes::specs($kind) as $field) {
            $value = $input[$field['key']] ?? null;
            if ($value !== null && !is_string($value)) {
                throw new ValidationException(["specs.{$field['key']}" => 'Must be text.']);
            }
            $value = $value === null || trim($value) === '' ? null : trim($value);
            if ($value !== null && mb_strlen($value) > $field['max']) {
                throw new ValidationException(["specs.{$field['key']}" => "Use at most {$field['max']} characters."]);
            }
            if ($field['key'] === 'stretch' && $value !== null && !in_array($value, ['stretch', 'non-stretch'], true)) {
                throw new ValidationException(['specs.stretch' => 'Choose stretch or non-stretch.']);
            }
            if (in_array($field['key'], ProductTypes::COLUMNS, true)) {
                $data[$field['key']] = $value;
            } elseif ($value !== null) {
                $attributes[$field['key']] = $value;
            }
        }
        $data['attributes'] = $attributes;

        return $data;
    }

    /**
     * Sizes as the system writes them, in size order (for "other", in the order typed).
     *
     * @param list<string> $sizes
     * @return list<string>
     */
    private static function sizes(array $sizes, string $system): array
    {
        if ($sizes === []) {
            throw new ValidationException(['sizes' => 'Add at least one size.']);
        }
        $clean = [];
        foreach ($sizes as $size) {
            $normal = ProductTypes::normalizeSize($system, $size);
            if ($normal === null) {
                throw new ValidationException(['sizes' => sprintf('“%s” is not one of the %s.', $size, self::systemName($system))]);
            }
            $clean[] = $normal;
        }
        if (count(array_unique(array_map('mb_strtolower', $clean))) !== count($clean)) {
            throw new ValidationException(['sizes' => 'Each size can only be listed once.']);
        }
        $order = ProductTypes::sizesOf($system);
        if ($order !== null) {
            usort($clean, static fn (string $a, string $b): int => array_search($a, $order, true) <=> array_search($b, $order, true));
        }

        return $clean;
    }

    /** "waist sizes", "letter sizes", "other sizes" */
    private static function systemName(string $system): string
    {
        return $system . ' sizes';
    }

    /** "waist sizes or other sizes" */
    private static function systemsText(string $kind): string
    {
        return implode(' or ', array_map(self::systemName(...), ProductTypes::sizeSystems($kind)));
    }

    /** "men", "men and women": the departments that sell a category, for the message when another one doesn't. */
    private function departmentsText(string $category): string
    {
        $sold = $this->pages->departmentsOf($category);
        $names = array_map(
            static fn (array $department): string => mb_strtolower($department['name']),
            array_values(array_filter($this->departments->all(), static fn (array $department): bool => in_array($department['slug'], $sold, true))),
        );

        return implode(' and ', $names);
    }

    /** @return list<string> Trimmed, non-empty text items. */
    private static function textList(mixed $items, string $field, int $max, int $maxLength): array
    {
        if (!is_array($items) || !array_is_list($items)) {
            throw new ValidationException([$field => 'Must be a list.']);
        }
        $clean = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                throw new ValidationException([$field => 'Must be a list of text.']);
            }
            $text = trim((string) $item);
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > $maxLength) {
                throw new ValidationException([$field => "Each item can be at most {$maxLength} characters."]);
            }
            $clean[] = $text;
        }
        if (count($clean) > $max) {
            throw new ValidationException([$field => "Add at most {$max} items."]);
        }

        return $clean;
    }

    /** @return list<array{min_qty: int, price_cents: int}> Volume prices, lowest quantity first. */
    private static function tiers(mixed $items, int $basePrice): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > 5) {
            throw new ValidationException(['tiers' => 'Add at most 5 volume prices.']);
        }
        $tiers = [];
        foreach ($items as $index => $item) {
            $tier = Validator::make(is_array($item) ? $item : [], [
                'min_qty' => 'required|int|min:2|max:1000000',
                'price_cents' => 'required|int|min:1|max:100000000',
            ]);
            if (!$tier->passes()) {
                $fields = [];
                foreach ($tier->errors() as $name => $message) {
                    $fields["tiers.{$index}.{$name}"] = $message;
                }
                throw new ValidationException($fields);
            }
            $tiers[] = $tier->validate();
        }
        usort($tiers, static fn (array $a, array $b): int => $a['min_qty'] <=> $b['min_qty']);
        if (count(array_unique(array_column($tiers, 'min_qty'))) !== count($tiers)) {
            throw new ValidationException(['tiers' => 'Each quantity can only be used once.']);
        }
        $previous = $basePrice;
        foreach ($tiers as $tier) {
            if ($tier['price_cents'] >= $previous) {
                throw new ValidationException(['tiers' => 'Each volume price must be lower than the one before it.']);
            }
            $previous = $tier['price_cents'];
        }

        return $tiers;
    }
}
