<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\ProductTypes;
use App\Models\Settings;

/**
 * The default values of Admin → Price calculation (owner request 2026-12-17), where staff work out a price per piece
 * for a buyer's quotation. A product is a department and a kind of garment, e.g. "men-jeans-pant" (Men's jeans pants).
 * Its values are its sizes, the first of its big sizes (they use more fabric, so they get a price of their own), the
 * fabric with its rate and its consumption for regular and for big sizes, the costs per piece and the profit: the same
 * inputs as a quotation's style (Quotations::price).
 *
 * The admin page has starting values of its own for every product. An admin saves a product's real values here, for
 * all staff; each product is one settings row, "price-defaults:{product}". Nothing else is saved.
 */
final class PriceDefaults
{
    /** The departments of the calculator. The wholesale shop itself has only Men and Women. */
    public const DEPARTMENTS = ['men', 'women', 'boys', 'girls'];

    private const PREFIX = 'price-defaults:';

    private const MAX_SIZES = 20;

    private const MAX_SIZE_LENGTH = 20;

    /** One cost per piece: up to Rs 1,000,000, as in a quotation. */
    private const MAX_COST_CENTS = 100_000_000;

    /** Like the sizes buyers may add in the shop: letters, numbers, spaces and . / - + ( ) ' " */
    private const SIZE_PATTERN = '/^[\p{L}\p{N}][\p{L}\p{N} .\/+()\'"-]*$/u';

    public function __construct(private readonly Settings $settings)
    {
    }

    /** @return array<string, array<string, mixed>> the saved products' values by product, e.g. ['men-jeans-pant' => […]] */
    public function all(): array
    {
        return array_filter($this->settings->withPrefix(self::PREFIX), static fn (mixed $values): bool => is_array($values));
    }

    /**
     * Checks a product's values and saves them as its defaults for all staff, with who saved them and when.
     *
     * @param array<string, mixed> $input
     * @param array{name: string} $staff
     * @return array<string, mixed> the values as saved
     */
    public function save(string $product, array $input, array $staff): array
    {
        if (!self::isProduct($product)) {
            throw HttpException::notFound('This product is not in the price calculation.');
        }
        $values = self::validate($input) + ['saved_at' => gmdate(DATE_ATOM), 'saved_by' => $staff['name']];
        $this->settings->set(self::PREFIX . $product, $values);

        return $values;
    }

    /** "men-jeans-pant": one of the DEPARTMENTS, then a kind of garment (ProductTypes::KINDS). */
    public static function isProduct(string $product): bool
    {
        foreach (self::DEPARTMENTS as $department) {
            if (str_starts_with($product, "{$department}-") && in_array(substr($product, strlen($department) + 1), ProductTypes::kinds(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function validate(array $input): array
    {
        foreach (['consumption', 'big_consumption', 'profit_percent'] as $key) {
            $input[$key] = Quotations::decimalInput($input[$key] ?? null);
        }
        $money = 'nullable|int|min:0|max:' . self::MAX_COST_CENTS;
        $consumption = ['nullable', 'string', 'regex:/^\d{1,4}(\.\d{1,3})?$/'];
        $rules = [
            'big_from' => 'nullable|string|max:' . self::MAX_SIZE_LENGTH,
            'fabric' => 'nullable|string|max:120',
            'fabric_unit' => 'required|in:' . implode(',', array_keys(Quotations::FABRIC_UNITS)),
            'fabric_rate_cents' => $money,
            'consumption' => $consumption,
            'big_consumption' => $consumption,
            'extra_label' => 'nullable|string|max:60',
            'profit_type' => 'required|in:percent,amount',
            'profit_percent' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'profit_cents' => $money,
            'shipping_cents' => $money,
        ];
        foreach (array_keys(Quotations::COSTS) as $key) {
            $rules["{$key}_cents"] = $money;
        }
        $formats = [
            'consumption' => 'Enter the fabric per piece, e.g. 1.35 (up to 3 decimals).',
            'big_consumption' => 'Enter the fabric per piece, e.g. 1.45 (up to 3 decimals).',
            'profit_percent' => 'Enter a percentage, e.g. 15 or 12.5.',
        ];

        $errors = [];
        [$sizes, $sizesError] = self::sizes($input['sizes'] ?? null);
        if ($sizesError !== null) {
            $errors['sizes'] = $sizesError;
        }
        $accessories = Quotations::accessories($input['accessories'] ?? null, 'accessories', $errors);
        $validator = Validator::make($input, $rules);
        if (!$validator->passes()) {
            foreach ($validator->errors() as $name => $message) {
                $errors[$name] = $message === 'The format is not valid.' && isset($formats[$name]) ? $formats[$name] : $message;
            }
            throw new ValidationException($errors);
        }
        $data = $validator->validate();
        $text = static fn (string $key): ?string => isset($data[$key]) && trim((string) $data[$key]) !== '' ? trim((string) $data[$key]) : null;

        $values = [
            'sizes' => $sizes,
            'big_from' => $text('big_from'),
            'fabric' => $text('fabric'),
            'fabric_unit' => (string) $data['fabric_unit'],
            'fabric_rate_cents' => (int) ($data['fabric_rate_cents'] ?? 0),
            'consumption' => $text('consumption') ?? '0',
            'big_consumption' => $text('big_consumption') ?? '0',
        ];
        foreach (array_keys(Quotations::COSTS) as $key) {
            $values["{$key}_cents"] = (int) ($data["{$key}_cents"] ?? 0);
        }
        // One by one, as in a quotation; without a list, the accessories are the one amount sent.
        if ($accessories !== []) {
            $values['accessories_cents'] = array_sum(array_column($accessories, 'cents'));
        }
        $values += [
            'accessories' => $accessories,
            'extra_label' => $text('extra_label'),
            'profit_type' => (string) $data['profit_type'],
            'profit_percent' => $data['profit_type'] === 'percent' ? ($text('profit_percent') ?? '0') : null,
            'profit_cents' => $data['profit_type'] === 'amount' ? (int) ($data['profit_cents'] ?? 0) : 0,
            'shipping_cents' => (int) ($data['shipping_cents'] ?? 0),
        ];

        // Big sizes start after the first size, so there are regular sizes too.
        if ($values['big_from'] !== null && $sizesError === null && array_search($values['big_from'], $sizes, true) < 1) {
            $errors['big_from'] = 'Choose one of the sizes after the first, or no big sizes.';
        }
        $hasRate = $values['fabric_rate_cents'] > 0;
        if ($hasRate && Quotations::scaled($values['consumption'], 3) === 0) {
            $errors['consumption'] = 'Enter the fabric used for one piece.';
        } elseif (!$hasRate && Quotations::scaled($values['consumption'], 3) > 0) {
            $errors['fabric_rate_cents'] = 'Enter the fabric rate.';
        }
        if ($hasRate && $values['big_from'] !== null && Quotations::scaled($values['big_consumption'], 3) === 0) {
            $errors['big_consumption'] = 'Enter the fabric used for one piece in the big sizes.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $values;
    }

    /**
     * The sizes in their order, as written ("30", "XL", "10Y"): 1 to 20, each unique.
     *
     * @return array{0: list<string>, 1: ?string} the sizes, or the problem with them
     */
    private static function sizes(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input) || $input === []) {
            return [[], 'Add at least one size.'];
        }
        if (count($input) > self::MAX_SIZES) {
            return [[], sprintf('Use at most %d sizes.', self::MAX_SIZES)];
        }
        $sizes = [];
        foreach ($input as $size) {
            $size = is_int($size) ? (string) $size : $size;
            $size = is_string($size) ? (string) preg_replace('/\s+/u', ' ', trim($size)) : null;
            if ($size === null || $size === '' || mb_strlen($size) > self::MAX_SIZE_LENGTH || preg_match(self::SIZE_PATTERN, $size) !== 1) {
                return [[], sprintf('Write each size with up to %d letters, numbers, spaces and . / - + ( ) \' "', self::MAX_SIZE_LENGTH)];
            }
            foreach ($sizes as $other) {
                if (mb_strtolower($other) === mb_strtolower($size)) {
                    return [[], "Size {$size} is in the list twice."];
                }
            }
            $sizes[] = $size;
        }

        return [$sizes, null];
    }
}
