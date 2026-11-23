<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Models\StaffUser;
use App\Services\ImageStore;

/** A style's packing on its product page (owner request 2026-11-23): its own, never the shop's default packing. */
final class ProductPackingTest extends IntegrationTestCase
{
    private const TEST_IP = '192.0.2.84';

    private const EDITOR = 'packing-editor@example.test';

    private const PASSWORD = 'correct horse battery';

    private ?string $token = null;

    /** @var list<string> uploaded files to remove */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $this->app->container->get(StaffUser::class)->create('Packing Editor', self::EDITOR, self::PASSWORD, 'editor');
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $public = dirname($this->app->config()->string('paths.uploads'));
        foreach ($this->files as $file) {
            @unlink(str_starts_with($file, 'uploads/') ? "{$public}/{$file}" : $file);
        }
    }

    private function cleanUp(): void
    {
        $this->db->execute("DELETE FROM products WHERE slug LIKE 'test-packing%'");
        $this->db->execute("DELETE t FROM auth_tokens t JOIN staff_users s ON s.id = t.user_id AND t.user_type = 'staff' WHERE s.email = ?", [self::EDITOR]);
        $this->db->execute('DELETE FROM staff_users WHERE email = ?', [self::EDITOR]);
        (new RateLimiter($this->db))->clear('staff-login:' . self::EDITOR);
        (new RateLimiter($this->db))->clear('staff-login-ip:' . self::TEST_IP);
    }

    public function testTheProductPageShowsTheStylesOwnPacking(): void
    {
        $this->style('test-packing-jeans', [
            'piece_weight_g' => 650, 'pcs_per_carton' => 50, 'carton_length_mm' => 600, 'carton_width_mm' => 400, 'carton_height_mm' => 405, 'carton_weight_g' => 1200,
        ]);
        self::assertSame(
            ['piece_weight_g' => 650, 'pcs_per_carton' => 50, 'carton_length_mm' => 600, 'carton_width_mm' => 400, 'carton_height_mm' => 405, 'carton_weight_g' => 1200],
            $this->send('GET', '/v1/products/test-packing-jeans')->decoded()['data']['packing'],
        );

        // What staff leave empty stays empty: the settings' default packing is for freight estimates only.
        $this->style('test-packing-tee', ['piece_weight_g' => 190]);
        self::assertSame(
            ['piece_weight_g' => 190, 'pcs_per_carton' => null, 'carton_length_mm' => null, 'carton_width_mm' => null, 'carton_height_mm' => null, 'carton_weight_g' => null],
            $this->send('GET', '/v1/products/test-packing-tee')->decoded()['data']['packing'],
        );
    }

    /** @param array<string, int> $packing An active jeans style (its first color has a photo) with this packing. */
    private function style(string $slug, array $packing): void
    {
        $style = $this->admin('POST', '/v1/admin/products', [
            'name' => "Test packing {$slug}", 'slug' => $slug, 'segment' => 'men', 'product_type' => 'jeans-pant', 'sizes' => ['30', '32'], 'price_cents' => 500,
            'color' => ['name' => 'Indigo', 'images' => [['path' => $this->upload(), 'alt' => 'Test jeans, front']]],
        ] + $packing);
        self::assertSame(201, $style->status(), $style->body());
        self::assertSame('active', $style->decoded()['data']['status']);
    }

    private function upload(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'pk') . '.jpg';
        $image = imagecreatetruecolor(1200, 1600);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 42, 68));
        imagejpeg($image, $file);
        $this->files[] = $file;
        $stored = $this->app->container->get(ImageStore::class)->store($file, 'test-packing.jpg', 'products');
        $this->files[] = $stored['path'];

        return $stored['path'];
    }

    /** @param array<string, mixed>|null $body */
    private function admin(string $method, string $path, ?array $body = null): Response
    {
        if ($this->token === null) {
            $login = $this->send('POST', '/v1/admin/auth/login', ['email' => self::EDITOR, 'password' => self::PASSWORD]);
            $this->token = $login->decoded()['data']['token'];
        }

        return $this->send($method, $path, $body, $this->token);
    }

    /** @param array<string, mixed>|null $body */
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
