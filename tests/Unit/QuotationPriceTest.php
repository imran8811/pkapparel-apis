<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Quotations;
use PHPUnit\Framework\TestCase;

/** How a quotation style's price is made (the admin form shows the same figures while staff type). */
final class QuotationPriceTest extends TestCase
{
    /** @var array<string, mixed> Rs 850 per metre × 1.35 m, Rs 350 of making and other costs, 15% profit. */
    private const JEANS = [
        'fabric_rate_cents' => 85000, 'fabric_consumption' => '1.35',
        'cutting_cents' => 2500, 'stitching_cents' => 12000, 'washing_cents' => 8000, 'packing_cents' => 1500,
        'printing_cents' => 0, 'embroidery_cents' => 0, 'accessories_cents' => 6000, 'overhead_cents' => 5000, 'extra_cents' => 0,
        'profit_type' => 'percent', 'profit_percent' => '15', 'profit_cents' => 0,
    ];

    public function testFabricIsRateTimesConsumptionAndProfitIsOnTheCost(): void
    {
        // Fabric 850 × 1.35 = 1,147.50; cost 1,497.50; profit 15% = 224.625 → 224.63; price 1,722.13 → Rs 1,722.
        self::assertSame(
            ['fabric_cost_cents' => 114750, 'cost_cents' => 149750, 'profit_cents' => 22463, 'price_cents' => 172213, 'unit_price_cents' => 172200],
            Quotations::price(self::JEANS, 'PKR', null),
        );
    }

    public function testAnotherCurrencyIsTheRupeePriceAtTheExchangeRate(): void
    {
        // Rs 1,722.13 ÷ 280.5 = $6.1395… → $6.14; at 300 → $5.7404… → $5.74.
        self::assertSame(614, Quotations::price(self::JEANS, 'USD', '280.5')['unit_price_cents']);
        self::assertSame(574, Quotations::price(self::JEANS, 'EUR', '300')['unit_price_cents']);
        self::assertSame(0, Quotations::price(self::JEANS, 'USD', null)['unit_price_cents'], 'No rate, no price');
    }

    public function testShippingIsAddedAfterTheProfit(): void
    {
        // Rs 30 of shipping per piece: the cost and the 15% profit stay the same, the price is Rs 30 more.
        $price = Quotations::price(['shipping_cents' => 3000] + self::JEANS, 'PKR', null);
        self::assertSame([114750, 149750, 22463, 175213, 175200], array_values($price));
    }

    public function testFabricsOfOtherPartsAreAddedToTheCost(): void
    {
        // A polo: Rs 1,100 per kg × 0.22 kg of pique = 242; its collar in 2×2 rib, Rs 950 per kg × 0.035 kg = 33.25;
        // Rs 60 of stitching. Cost 335.25; 10% profit = 33.525 → 33.53; price 368.78 → Rs 369.
        $polo = [
            'fabric_rate_cents' => 110000, 'fabric_consumption' => '0.22',
            'other_fabrics' => [['part' => 'Collar', 'rate_cents' => 95000, 'consumption' => '0.035']],
            'stitching_cents' => 6000, 'profit_type' => 'percent', 'profit_percent' => '10',
        ];
        self::assertSame(
            ['fabric_cost_cents' => 24200, 'cost_cents' => 33525, 'profit_cents' => 3353, 'price_cents' => 36878, 'unit_price_cents' => 36900],
            Quotations::price($polo, 'PKR', null),
            'fabric_cost_cents stays the main fabric\'s',
        );
        self::assertSame(3325, Quotations::fabricCost(95000, '0.035'));

        // Each fabric rounds to the paisa on its own, so the costing sheet's lines add up: 0.5 + 0.5 paisa → 1 + 1.
        $halves = ['fabric_rate_cents' => 1, 'fabric_consumption' => '0.5', 'other_fabrics' => [['rate_cents' => 1, 'consumption' => '0.5']], 'profit_type' => 'amount'];
        self::assertSame(2, Quotations::price($halves, 'PKR', null)['cost_cents']);
    }

    public function testProfitAsAnAmountAndRounding(): void
    {
        $style = ['profit_type' => 'amount', 'profit_cents' => 15000, 'fabric_consumption' => '2'] + self::JEANS;
        $price = Quotations::price($style, 'PKR', null);
        // Fabric 850 × 2 = 1,700; cost 2,050; + Rs 150 = 2,200.
        self::assertSame([170000, 205000, 15000, 220000, 220000], array_values($price));

        // Halves round up: 333.33 × 1.5 = 499.995 → 500.00; 12.5% of 0.01 → 0; Rs 0.50 → Rs 1.
        $small = ['fabric_rate_cents' => 33333, 'fabric_consumption' => '1.5', 'profit_type' => 'percent', 'profit_percent' => '12.5'];
        self::assertSame(49999 + 1, Quotations::price($small, 'PKR', null)['fabric_cost_cents']);
        self::assertSame(100, Quotations::price(['extra_cents' => 50, 'profit_type' => 'amount'], 'PKR', null)['unit_price_cents']);
        self::assertSame(0, Quotations::price(['extra_cents' => 49, 'profit_type' => 'amount'], 'PKR', null)['unit_price_cents']);
    }
}
