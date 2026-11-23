<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Migrator;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Models\StaffUser;
use App\Services\ImageStore;

/** The wholesale shop's departments and categories (owner request 2026-11-23): kept by staff, with their pages. */
final class ShopSectionsApiTest extends IntegrationTestCase
{
    private const TEST_IP = '192.0.2.83';

    private const EDITOR = 'shop-sections-editor@example.test';

    private const ADMIN = 'shop-sections-admin@example.test';

    private const SALES = 'shop-sections-sales@example.test';

    private const PASSWORD = 'correct horse battery';

    /** @var array<string, string> email => login token */
    private array $tokens = [];

    /** @var list<string> uploaded files to remove */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $staff = $this->app->container->get(StaffUser::class);
        $staff->create('Shop Editor', self::EDITOR, self::PASSWORD, 'editor');
        $staff->create('Shop Admin', self::ADMIN, self::PASSWORD, 'admin');
        $staff->create('Shop Sales', self::SALES, self::PASSWORD, 'sales');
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
        $this->db->execute("DELETE FROM products WHERE slug LIKE 'test-shop%'");
        $this->db->execute("DELETE FROM customization_options WHERE name LIKE 'TEST %'");
        $this->db->execute("DELETE FROM categories WHERE segment LIKE 'test-%' OR product_type LIKE 'test-%'");
        $this->db->execute("DELETE FROM shop_categories WHERE slug LIKE 'test-%'");
        $this->db->execute("DELETE FROM shop_departments WHERE slug LIKE 'test-%'");
        $this->db->execute("DELETE FROM redirects WHERE from_path LIKE '/wholesale-shop/test-%' OR from_path LIKE '/wholesale-shop/%/test-%'");
        foreach ([self::EDITOR, self::ADMIN, self::SALES] as $email) {
            $this->db->execute("DELETE t FROM auth_tokens t JOIN staff_users s ON s.id = t.user_id AND t.user_type = 'staff' WHERE s.email = ?", [$email]);
            $this->db->execute('DELETE FROM staff_users WHERE email = ?', [$email]);
            (new RateLimiter($this->db))->clear('staff-login:' . $email);
        }
        (new RateLimiter($this->db))->clear('staff-login-ip:' . self::TEST_IP);
    }

    public function testTheShopStartsWithItsDepartmentsAndCategories(): void
    {
        $sections = $this->send('GET', '/v1/shop/sections')->decoded()['data'];
        self::assertSame([['slug' => 'men', 'name' => 'Men', 'possessive' => "Men's"], ['slug' => 'women', 'name' => 'Women', 'possessive' => "Women's"]], array_slice($sections['departments'], 0, 2));
        self::assertSame(
            ['jeans-pant', 'denim-jacket', 'jeans-short', 'cargo-trouser', 'chino-pant', 'denim-skirt', 't-shirt', 'hoodie', 'polo-shirt'],
            array_slice(array_column($sections['categories'], 'slug'), 0, 9),
            'In the order of the menus until now',
        );
        $categories = array_column($sections['categories'], null, 'slug');
        self::assertSame(['men'], $categories['cargo-trouser']['departments'], 'Cargo trousers and chino pants are men only');
        self::assertSame(['men'], $categories['chino-pant']['departments']);
        self::assertSame(['women'], $categories['denim-skirt']['departments'], 'Denim skirts are women only');
        self::assertSame(['men', 'women'], $categories['t-shirt']['departments']);
        self::assertSame(['Jeans pants', 'jeans-pant', true], [$categories['jeans-pant']['name'], $categories['jeans-pant']['kind'], $categories['jeans-pant']['stretch']]);
        self::assertFalse($categories['hoodie']['stretch'], 'Knit tops have no stretch setting');

        $catalog = $this->admin('GET', '/v1/admin/product-types')->decoded()['data'];
        self::assertSame(array_slice($sections['departments'], 0, 2), array_slice($catalog['departments'], 0, 2));
        self::assertSame($categories['t-shirt'], array_column($catalog['categories'], null, 'slug')['t-shirt']);
        self::assertSame(['letter', 'other'], array_column($catalog['types'], null, 'slug')['t-shirt']['size_systems'], 'The kinds, with their sizes and specs');
        self::assertArrayNotHasKey('segments', $catalog);
    }

    public function testStaffAddRenameAndDeleteDepartments(): void
    {
        $added = $this->admin('POST', '/v1/admin/shop/departments', ['name' => 'Test boys']);
        self::assertSame(201, $added->status(), $added->body());
        $boys = $added->decoded()['data'];
        self::assertSame(['test-boys', 'Test boys', "Test boys'", 0], [$boys['slug'], $boys['name'], $boys['possessive'], $boys['styles']]);
        self::assertSame("Test boys' clothing", $this->page('test-boys', '')['title'], 'Its page, with a first title');
        self::assertStringStartsWith("<p>Test boys' clothing, made to order", $this->page('test-boys', '')['intro_html']);
        $this->admin('POST', '/v1/admin/shop/departments', ['name' => 'Test <b>bold</b> & co', 'slug' => 'test-bold']);
        self::assertStringStartsWith('<p>Test &lt;b&gt;bold&lt;/b&gt; &amp; co\'s clothing,', $this->page('test-bold', '')['intro_html'], 'Names are text in the intro');
        self::assertContains('test-boys', array_column($this->send('GET', '/v1/shop/sections')->decoded()['data']['departments'], 'slug'));
        self::assertSame(422, $this->send('GET', '/v1/products', ['segment' => 'test-pets'])->status());
        self::assertSame(200, $this->send('GET', '/v1/products', ['segment' => 'test-boys'])->status());

        $refused = fn (array $input): array => $this->admin('POST', '/v1/admin/shop/departments', $input)->decoded()['error']['fields'] ?? [];
        self::assertArrayHasKey('name', $refused(['name' => 'TEST BOYS']), 'Names are unique in any letter case');
        self::assertArrayHasKey('slug', $refused(['name' => 'Test lads', 'slug' => 'test-boys']), 'So are web addresses');
        self::assertArrayHasKey('name', $refused(['name' => '!!']), 'The name makes the web address');
        self::assertArrayHasKey('slug', $refused(['name' => 'Test kids', 'slug' => 'Test Kids']));

        // A rename keeps the web address; the name in titles follows unless staff type one, and so do the titles.
        $renamed = $this->admin('PUT', "/v1/admin/shop/departments/{$boys['id']}", ['name' => 'Test kid', 'slug' => 'test-kid', 'sort_order' => 25])->decoded()['data'];
        self::assertSame(['test-boys', "Test kid's", 25], [$renamed['slug'], $renamed['possessive'], $renamed['sort_order']]);
        self::assertSame("Test kid's clothing", $this->page('test-boys', '')['title']);
        $page = $this->page('test-boys', '');
        $this->admin('PUT', "/v1/admin/categories/{$page['id']}", ['title' => 'Clothes for kids', 'intro_html' => '<p>Kids.</p>']);
        $typed = $this->admin('PUT', "/v1/admin/shop/departments/{$boys['id']}", ['name' => 'Test kids', 'possessive' => 'Test children’s'])->decoded()['data'];
        self::assertSame('Test children’s', $typed['possessive']);
        self::assertSame('Clothes for kids', $this->page('test-boys', '')['title'], 'A title staff wrote stays');

        self::assertSame(403, $this->admin('GET', '/v1/admin/shop/departments', null, self::SALES)->status(), 'Editors and admins only');
        self::assertSame(403, $this->admin('POST', '/v1/admin/shop/categories', ['name' => 'Test hats', 'kind' => 't-shirt', 'departments' => ['men']], self::SALES)->status());

        // Deleting it removes its page, whose address then leads to the shop; adding it again takes the address back.
        self::assertSame(204, $this->admin('DELETE', "/v1/admin/shop/departments/{$boys['id']}")->status());
        self::assertNull($this->page('test-boys', ''));
        self::assertSame('/wholesale-shop', $this->redirectFrom('/wholesale-shop/test-boys'));
        self::assertSame(404, $this->admin('PUT', "/v1/admin/shop/departments/{$boys['id']}", ['name' => 'Gone'])->status());
        self::assertSame(201, $this->admin('POST', '/v1/admin/shop/departments', ['name' => 'Test boys again', 'slug' => 'test-boys'])->status());
        self::assertNull($this->redirectFrom('/wholesale-shop/test-boys'));
    }

    public function testStaffAddCategoriesToTheDepartmentsThatSellThem(): void
    {
        $added = $this->admin('POST', '/v1/admin/shop/categories', ['name' => 'Test cargo shorts', 'kind' => 'jeans-short', 'departments' => ['men']]);
        self::assertSame(201, $added->status(), $added->body());
        $shorts = $added->decoded()['data'];
        self::assertSame(['test-cargo-shorts', 'jeans-short', ['men'], 0], [$shorts['slug'], $shorts['kind'], $shorts['departments'], $shorts['styles']]);
        $page = $this->page('men', 'test-cargo-shorts');
        self::assertSame("Men's test cargo shorts", $page['title']);
        self::assertCount(1, $page['faq'], 'A category page starts with the made-to-order question');
        self::assertNull($this->page('women', 'test-cargo-shorts'));
        $listed = array_column($this->send('GET', '/v1/shop/sections')->decoded()['data']['categories'], null, 'slug')['test-cargo-shorts'];
        self::assertSame(['men'], $listed['departments']);
        self::assertTrue($listed['stretch'], 'Shorts have a stretch setting');

        $refused = fn (array $input): array => $this->admin('POST', '/v1/admin/shop/categories', $input + ['name' => 'Test hats', 'kind' => 't-shirt', 'departments' => ['men']])->decoded()['error']['fields'] ?? [];
        self::assertArrayHasKey('kind', $refused(['kind' => 'hat']));
        self::assertSame('Choose at least one department.', $refused(['departments' => []])['departments']);
        self::assertArrayHasKey('departments', $refused(['departments' => ['test-pets']]));
        self::assertArrayHasKey('departments', $refused(['departments' => 'men']));

        // A style in it has the details and sizes of its kind, and only in the departments that sell it.
        $style = $this->admin('POST', '/v1/admin/products', $this->styleInput());
        self::assertSame(201, $style->status(), $style->body());
        $style = $style->decoded()['data'];
        self::assertSame(['fit', 'rise', 'length', 'fabric', 'composition', 'fabric_weight', 'stretch', 'wash', 'closure'], array_keys($style['specs']));
        self::assertSame(['fit' => 'Relaxed', 'length' => '7 in'], array_filter($style['specs']));
        self::assertSame(['30', '32'], $style['sizes']);
        $women = $this->admin('POST', '/v1/admin/products', ['slug' => 'test-shop-shorts-2', 'segment' => 'women'] + $this->styleInput());
        self::assertSame('Test cargo shorts are only for men.', $women->decoded()['error']['fields']['product_type']);
        self::assertSame(200, $this->send('GET', '/v1/products', ['segment' => 'men', 'type' => 'test-cargo-shorts'])->status());

        // Sold in women too, then no longer: its women's page comes and goes, and its address leads to the women's page.
        $both = $this->admin('PUT', "/v1/admin/shop/categories/{$shorts['id']}", ['name' => 'Test cargo shorts', 'kind' => 'jeans-short', 'departments' => ['women', 'men']]);
        self::assertSame(['men', 'women'], $both->decoded()['data']['departments'], 'In the departments\' order');
        self::assertSame("Women's test cargo shorts", $this->page('women', 'test-cargo-shorts')['title']);
        $keepMen = $this->admin('PUT', "/v1/admin/shop/categories/{$shorts['id']}", ['name' => 'Test cargo shorts', 'kind' => 'jeans-short', 'departments' => ['women']]);
        self::assertSame(
            'Men has 1 Test cargo shorts style (shown or not): move it to another category first, or keep Men ticked.',
            $keepMen->decoded()['error']['fields']['departments'],
        );
        self::assertSame(200, $this->admin('PUT', "/v1/admin/shop/categories/{$shorts['id']}", ['name' => 'Test cargo shorts', 'kind' => 'jeans-short', 'departments' => ['men']])->status());
        self::assertNull($this->page('women', 'test-cargo-shorts'));
        self::assertSame('/wholesale-shop/women', $this->redirectFrom('/wholesale-shop/women/test-cargo-shorts'));
        $this->admin('PUT', "/v1/admin/shop/categories/{$shorts['id']}", ['name' => 'Test cargo shorts', 'kind' => 'jeans-short', 'departments' => ['men', 'women']]);
        self::assertNull($this->redirectFrom('/wholesale-shop/women/test-cargo-shorts'), 'Live again');

        // Another kind: only one with the sizes its styles use. The styles then show the new kind's details.
        $tees = $this->admin('PUT', "/v1/admin/shop/categories/{$shorts['id']}", ['name' => 'Test cargo shorts', 'kind' => 't-shirt', 'departments' => ['men']]);
        self::assertSame('1 style of Test cargo shorts uses waist sizes, which T-shirts don\'t have. Change its sizes first.', $tees->decoded()['error']['fields']['kind']);
        self::assertSame(200, $this->admin('PUT', "/v1/admin/shop/categories/{$shorts['id']}", ['name' => 'Test cargo bermudas', 'kind' => 'cargo-trouser', 'departments' => ['men']])->status());
        self::assertContains('pockets', array_keys($this->admin('GET', "/v1/admin/products/{$style['id']}")->decoded()['data']['specs']));
        self::assertSame("Men's test cargo bermudas", $this->page('men', 'test-cargo-shorts')['title'], 'The title follows the name');
        self::assertSame('test-cargo-shorts', array_column($this->admin('GET', '/v1/admin/shop/categories')->decoded()['data'], 'slug', 'id')[$shorts['id']], 'The web address stays');

        // A category with styles stays; without them it goes, and its pages lead to their departments' pages.
        $inUse = $this->admin('DELETE', "/v1/admin/shop/categories/{$shorts['id']}");
        self::assertSame([409, 'Test cargo bermudas has 1 style in the shop (shown or not). Move it to another category first.'], [$inUse->status(), $inUse->decoded()['error']['message']]);
        self::assertSame(204, $this->admin('DELETE', "/v1/admin/products/{$style['id']}")->status());
        self::assertSame(204, $this->admin('DELETE', "/v1/admin/shop/categories/{$shorts['id']}")->status());
        self::assertNull($this->page('men', 'test-cargo-shorts'));
        self::assertSame('/wholesale-shop/men', $this->redirectFrom('/wholesale-shop/men/test-cargo-shorts'));
        self::assertSame(422, $this->send('GET', '/v1/products', ['type' => 'test-cargo-shorts'])->status());
    }

    public function testAProductPageShowsTheDetailsOfItsCategorysKind(): void
    {
        $this->admin('POST', '/v1/admin/shop/categories', ['name' => 'Test sweatshirts', 'kind' => 'hoodie', 'departments' => ['women']]);
        $style = $this->admin('POST', '/v1/admin/products', [
            'name' => 'Test shop crew sweatshirt', 'slug' => 'test-shop-sweatshirt', 'segment' => 'women', 'product_type' => 'test-sweatshirts',
            'specs' => ['fit' => 'Oversized', 'stretch' => 'stretch'], 'sizes' => ['m', 'S'], 'price_cents' => 900,
            'color' => ['name' => 'Heather gray', 'images' => [['path' => $this->upload(), 'alt' => 'Test sweatshirt, front']]],
        ]);
        self::assertSame(201, $style->status(), $style->body());
        self::assertSame(['active', 'letter', ['S', 'M']], [$style->decoded()['data']['status'], $style->decoded()['data']['size_system'], $style->decoded()['data']['sizes']]);

        $page = $this->send('GET', '/v1/products/test-shop-sweatshirt')->decoded()['data'];
        self::assertSame(['women', 'test-sweatshirts'], [$page['segment'], $page['product_type']]);
        self::assertSame(['Fit', 'Closure', 'Hood', 'Pockets', 'Fabric', 'Composition', 'Fabric weight', 'Finish'], array_column($page['spec_fields'], 'label'));
        self::assertArrayNotHasKey('stretch', $page['specs']);
        $counts = array_column(array_filter(
            $this->send('GET', '/v1/shop/categories')->decoded()['data'],
            static fn (array $page): bool => $page['product_type'] === 'test-sweatshirts',
        ), 'style_count', 'segment');
        self::assertSame(['women' => 1], $counts);
    }

    public function testAddOnsFollowTheCategories(): void
    {
        $tops = $this->admin('POST', '/v1/admin/shop/categories', ['name' => 'Test tank tops', 'kind' => 't-shirt', 'departments' => ['men']])->decoded()['data'];
        $only = $this->admin('POST', '/v1/admin/addons', ['name' => 'TEST tank print', 'pricing' => 'on_request', 'product_types' => ['test-tank-tops']], self::ADMIN);
        self::assertSame(201, $only->status(), $only->body());
        self::assertArrayHasKey('product_types', $this->admin('POST', '/v1/admin/addons', ['name' => 'TEST hat print', 'pricing' => 'on_request', 'product_types' => ['test-hats']], self::ADMIN)->decoded()['error']['fields']);

        $refused = $this->admin('DELETE', "/v1/admin/shop/categories/{$tops['id']}");
        self::assertSame([409, 'The add-on “TEST tank print” is only offered with Test tank tops: change it under Add-ons first.'], [$refused->status(), $refused->decoded()['error']['message']]);

        $addon = $only->decoded()['data'];
        $this->admin('PUT', "/v1/admin/addons/{$addon['id']}", ['name' => 'TEST tank print', 'pricing' => 'on_request', 'product_types' => ['test-tank-tops', 't-shirt']], self::ADMIN);
        self::assertSame(204, $this->admin('DELETE', "/v1/admin/shop/categories/{$tops['id']}")->status());
        $kept = array_column($this->admin('GET', '/v1/admin/addons', null, self::ADMIN)->decoded()['data'], null, 'id')[$addon['id']];
        self::assertSame(['t-shirt'], $kept['product_types'], 'The add-on stays with the other categories');
    }

    public function testADepartmentGoesOnlyWhenItsCategoriesAreSoldElsewhere(): void
    {
        $girls = $this->admin('POST', '/v1/admin/shop/departments', ['name' => 'Test girls'])->decoded()['data'];
        $skirts = $this->admin('POST', '/v1/admin/shop/categories', ['name' => 'Test tutus', 'kind' => 'denim-skirt', 'departments' => ['test-girls']])->decoded()['data'];
        $this->admin('PUT', '/v1/admin/shop/categories/' . $this->categoryId('denim-skirt'), ['name' => 'Denim skirts', 'kind' => 'denim-skirt', 'departments' => ['women', 'test-girls']]);
        self::assertSame("Test girls' denim skirts", $this->page('test-girls', 'denim-skirt')['title']);

        $refused = $this->admin('DELETE', "/v1/admin/shop/departments/{$girls['id']}");
        self::assertSame([409, 'Test tutus is only sold in Test girls: sell it in another department, or delete it, first.'], [$refused->status(), $refused->decoded()['error']['message']]);
        self::assertSame(204, $this->admin('DELETE', "/v1/admin/shop/categories/{$skirts['id']}")->status());
        self::assertSame(204, $this->admin('DELETE', "/v1/admin/shop/departments/{$girls['id']}")->status());
        self::assertSame(['women'], array_column($this->send('GET', '/v1/shop/sections')->decoded()['data']['categories'], null, 'slug')['denim-skirt']['departments']);
        self::assertSame('/wholesale-shop?type=denim-skirt', $this->redirectFrom('/wholesale-shop/test-girls/denim-skirt'), 'Its category pages lead to the shop\'s list of that category');
        self::assertSame('/wholesale-shop', $this->redirectFrom('/wholesale-shop/test-girls'));
    }

    public function testTheMigrationIsSafeToImportAgain(): void
    {
        $migration = Migrator::split((string) file_get_contents(dirname(__DIR__, 2) . '/database/migrations/0037_shop_departments_categories.sql'));
        foreach ([...$migration, ...$migration] as $statement) {
            $this->db->exec($statement);
        }

        self::assertSame(['men', 'women'], array_column($this->db->fetchAll("SELECT slug FROM shop_departments WHERE slug IN ('men', 'women') ORDER BY sort_order"), 'slug'));
        self::assertSame(9, (int) $this->db->fetchValue("SELECT COUNT(*) FROM shop_categories WHERE slug = kind AND slug NOT LIKE 'test-%'"));
        self::assertSame(2, (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'products'
             AND CONSTRAINT_NAME IN ('products_department', 'products_category') AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
        ));
    }

    /** @return array<string, mixed> A style in the category of testStaffAddCategoriesToTheDepartmentsThatSellThem. */
    private function styleInput(): array
    {
        return [
            'name' => 'Test shop cargo shorts', 'slug' => 'test-shop-shorts', 'segment' => 'men', 'product_type' => 'test-cargo-shorts',
            'specs' => ['fit' => 'Relaxed', 'length' => '7 in', 'neckline' => 'Crew neck'], 'sizes' => ['32', 'W30'], 'price_cents' => 900,
        ];
    }

    /** @return array<string, mixed>|null A department's page ($category '') or a category's in a department, as the admin edits its text. */
    private function page(string $department, string $category): ?array
    {
        foreach ($this->admin('GET', '/v1/admin/categories')->decoded()['data'] as $page) {
            if ($page['segment'] === $department && $page['product_type'] === $category) {
                return $page;
            }
        }

        return null;
    }

    private function redirectFrom(string $path): ?string
    {
        $to = $this->db->fetchValue('SELECT to_path FROM redirects WHERE from_path = ?', [$path]);

        return $to === null ? null : (string) $to;
    }

    private function categoryId(string $slug): int
    {
        return (int) $this->db->fetchValue('SELECT id FROM shop_categories WHERE slug = ?', [$slug]);
    }

    private function upload(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'pk') . '.jpg';
        $image = imagecreatetruecolor(1200, 1600);
        imagefill($image, 0, 0, imagecolorallocate($image, 120, 120, 128));
        imagejpeg($image, $file);
        $this->files[] = $file;
        $stored = $this->app->container->get(ImageStore::class)->store($file, 'test-sweatshirt.jpg', 'products');
        $this->files[] = $stored['path'];

        return $stored['path'];
    }

    /** @param array<string, mixed>|null $body JSON body; for GET, the query string */
    private function admin(string $method, string $path, ?array $body = null, string $email = self::EDITOR): Response
    {
        if (!isset($this->tokens[$email])) {
            $login = $this->send('POST', '/v1/admin/auth/login', ['email' => $email, 'password' => self::PASSWORD]);
            $this->tokens[$email] = $login->decoded()['data']['token'];
        }

        return $this->send($method, $path, $body, $this->tokens[$email]);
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
