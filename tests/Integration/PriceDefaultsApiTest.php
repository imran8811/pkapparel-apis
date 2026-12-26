<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Models\StaffUser;

/** Admin → Price calculation: the default values of each product, read by sales staff and saved by admins (real routes, real database). */
final class PriceDefaultsApiTest extends IntegrationTestCase
{
    private const TEST_IP = '192.0.2.93'; // TEST-NET address

    private const PASSWORD = 'correct horse battery';

    /** @var array<string, string> role => email */
    private const ACCOUNTS = [
        'admin' => 'price-admin@example.test',
        'sales' => 'price-sales@example.test',
        'production' => 'price-production@example.test',
    ];

    /** @var list<array<string, mixed>> the defaults saved before the test, put back afterwards */
    private array $savedDefaults = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $this->savedDefaults = $this->db->fetchAll("SELECT * FROM settings WHERE name LIKE 'price-defaults:%'");
        $this->db->execute("DELETE FROM settings WHERE name LIKE 'price-defaults:%'");
        $staff = $this->app->container->get(StaffUser::class);
        foreach (self::ACCOUNTS as $role => $email) {
            $staff->create('Price ' . ucfirst($role), $email, self::PASSWORD, $role);
        }
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->db->execute("DELETE FROM settings WHERE name LIKE 'price-defaults:%'");
        foreach ($this->savedDefaults as $row) {
            $this->db->insert('settings', $row);
        }
    }

    public function testAdminsSaveDefaultsThatSalesStaffRead(): void
    {
        $sales = $this->login('sales');
        $none = $this->send('GET', '/v1/admin/price-defaults', null, $sales);
        self::assertSame(200, $none->status(), $none->body());
        self::assertStringContainsString('"products":{}', $none->body(), 'An object, also when nothing is saved');

        $denied = $this->send('PUT', '/v1/admin/price-defaults/men-jeans-pant', $this->input(), $sales);
        self::assertSame(403, $denied->status(), 'Only admins save the defaults');

        $admin = $this->login('admin');
        $saved = $this->send('PUT', '/v1/admin/price-defaults/men-jeans-pant', $this->input(), $admin);
        self::assertSame(200, $saved->status(), $saved->body());
        $values = $saved->decoded()['data'];
        self::assertSame(['30', '32', '34', '36', '38', '40', '42'], $values['sizes']);
        self::assertSame('40', $values['big_from']);
        self::assertSame('Stretch denim, 11 oz', $values['fabric']);
        self::assertSame(90000, $values['fabric_rate_cents']);
        self::assertSame('1.3', $values['consumption']);
        self::assertSame('1.42', $values['big_consumption']);
        self::assertSame(22000, $values['stitching_cents']);
        self::assertSame(0, $values['printing_cents'], 'A cost left out is 0');
        self::assertSame('15', $values['profit_percent']);
        self::assertSame(0, $values['profit_cents']);
        self::assertSame('Price Admin', $values['saved_by']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $values['saved_at']);

        $read = $this->send('GET', '/v1/admin/price-defaults', null, $sales)->decoded()['data']['products'];
        self::assertSame(['men-jeans-pant'], array_keys($read));
        // MySQL keeps a JSON object's keys in its own order.
        ksort($values);
        ksort($read['men-jeans-pant']);
        self::assertSame($values, $read['men-jeans-pant']);

        // Boys and girls are departments of the calculator; other products are not.
        $boys = $this->input(['sizes' => ['4Y', '6Y', '8Y', '10Y', '12Y', '14Y'], 'big_from' => '10Y']);
        self::assertSame(200, $this->send('PUT', '/v1/admin/price-defaults/boys-jeans-short', $boys, $admin)->status());
        self::assertSame(404, $this->send('PUT', '/v1/admin/price-defaults/kids-jeans-pant', $boys, $admin)->status());
        self::assertSame(404, $this->send('PUT', '/v1/admin/price-defaults/men-sweater', $this->input(), $admin)->status());

        $production = $this->login('production');
        self::assertSame(403, $this->send('GET', '/v1/admin/price-defaults', null, $production)->status(), 'Production staff see no costs');
    }

    public function testValuesAreChecked(): void
    {
        $admin = $this->login('admin');
        $problems = function (array $changes) use ($admin): array {
            $response = $this->send('PUT', '/v1/admin/price-defaults/men-jeans-pant', $this->input($changes), $admin);
            self::assertSame(422, $response->status(), $response->body());

            return $response->decoded()['error']['fields'];
        };

        self::assertArrayHasKey('sizes', $problems(['sizes' => []]));
        self::assertArrayHasKey('sizes', $problems(['sizes' => ['30', '32', '30']]), 'Each size once');
        self::assertArrayHasKey('sizes', $problems(['sizes' => ['30', '<b>']]));
        self::assertArrayHasKey('big_from', $problems(['big_from' => '44']), 'One of the sizes');
        self::assertArrayHasKey('big_from', $problems(['big_from' => '30']), 'Not the first size: there must be regular sizes');
        self::assertArrayHasKey('consumption', $problems(['consumption' => '1,30']));
        self::assertArrayHasKey('consumption', $problems(['consumption' => '']), 'A fabric rate needs a consumption');
        self::assertArrayHasKey('big_consumption', $problems(['big_consumption' => '']), 'Big sizes need theirs');
        self::assertArrayHasKey('fabric_rate_cents', $problems(['fabric_rate_cents' => 0]), 'A consumption needs a rate');
        self::assertArrayHasKey('fabric_unit', $problems(['fabric_unit' => 'roll']));
        self::assertArrayHasKey('profit_percent', $problems(['profit_percent' => '15%']));
        self::assertArrayHasKey('stitching_cents', $problems(['stitching_cents' => -100]));

        self::assertArrayHasKey('accessories.0.carton_pieces', $problems(['accessories' => [['name' => 'Carton box', 'carton_cents' => 30000]]]));

        // Accessories one by one: their total replaces the one amount.
        $items = $this->input(['accessories' => [['name' => 'Brand label', 'cents' => 800], ['name' => 'Carton box', 'carton_cents' => 30000, 'carton_pieces' => 50]]]);
        $listed = $this->send('PUT', '/v1/admin/price-defaults/men-jeans-pant', $items, $admin)->decoded()['data'];
        self::assertSame(['Brand label', 'Carton box'], array_column($listed['accessories'], 'name'));
        self::assertSame(1400, $listed['accessories_cents']);

        // No big sizes: one price for every size, so no fabric is needed for big sizes.
        $tees = $this->input([
            'sizes' => ['S', 'M', 'L', 'XL'],
            'big_from' => null,
            'big_consumption' => '',
            'fabric_unit' => 'kg',
            'consumption' => 0.23,
            'profit_type' => 'amount',
            'profit_cents' => 5000,
        ]);
        $saved = $this->send('PUT', '/v1/admin/price-defaults/men-t-shirt', $tees, $admin);
        self::assertSame(200, $saved->status(), $saved->body());
        $values = $saved->decoded()['data'];
        self::assertNull($values['big_from']);
        self::assertSame('0', $values['big_consumption']);
        self::assertSame('0.23', $values['consumption'], 'A number is kept as the decimal written');
        self::assertNull($values['profit_percent'], 'Profit as an amount');
        self::assertSame(5000, $values['profit_cents']);
    }

    /**
     * Men's jeans pants in waist sizes 30–42, the big sizes from 40.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function input(array $changes = []): array
    {
        return array_merge([
            'sizes' => ['30', '32', '34', '36', '38', '40', '42'],
            'big_from' => '40',
            'fabric' => 'Stretch denim, 11 oz',
            'fabric_unit' => 'm',
            'fabric_rate_cents' => 90000,
            'consumption' => '1.3',
            'big_consumption' => '1.42',
            'cutting_cents' => 2000,
            'stitching_cents' => 22000,
            'washing_cents' => 15000,
            'packing_cents' => 3500,
            'accessories_cents' => 16000,
            'overhead_cents' => 8000,
            'profit_type' => 'percent',
            'profit_percent' => '15',
            'shipping_cents' => 0,
        ], $changes);
    }

    private function cleanUp(): void
    {
        $emails = array_values(self::ACCOUNTS);
        $in = implode(', ', array_fill(0, count($emails), '?'));
        $this->db->execute("DELETE t FROM auth_tokens t JOIN staff_users s ON s.id = t.user_id AND t.user_type = 'staff' WHERE s.email IN ({$in})", $emails);
        $this->db->execute("DELETE FROM staff_users WHERE email IN ({$in})", $emails);
        $limiter = new RateLimiter($this->db);
        foreach ($emails as $email) {
            $limiter->clear('staff-login:' . $email);
        }
        $limiter->clear('staff-login-ip:' . self::TEST_IP);
    }

    private function login(string $role): string
    {
        $response = $this->send('POST', '/v1/admin/auth/login', ['email' => self::ACCOUNTS[$role], 'password' => self::PASSWORD]);
        self::assertSame(200, $response->status(), $response->body());

        return $response->decoded()['data']['token'];
    }

    /** @param array<string, mixed>|null $body JSON body; for GET requests, the query string */
    private function send(string $method, string $path, ?array $body = null, ?string $token = null): Response
    {
        $headers = ['x-client-key' => $this->app->config()->string('client_key'), 'x-client-ip' => self::TEST_IP];
        if ($token !== null) {
            $headers['authorization'] = 'Bearer ' . $token;
        }
        if ($method === 'GET') {
            return $this->app->handle(new Request('GET', $path, $body ?? [], $headers));
        }
        $headers['content-type'] = 'application/json';

        return $this->app->handle(new Request($method, $path, [], $headers, $body === null ? '' : (string) json_encode($body)));
    }
}
