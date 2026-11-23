<?php

declare(strict_types=1);

use App\Controllers\Account;
use App\Controllers\Admin;
use App\Controllers\CartController;
use App\Controllers\ContentController;
use App\Controllers\HealthController;
use App\Controllers\InquiryController;
use App\Controllers\InquiryFileController;
use App\Controllers\PageController;
use App\Controllers\PostController;
use App\Controllers\RedirectController;
use App\Controllers\ReviewController;
use App\Controllers\ShopController;
use App\Controllers\SiteController;
use App\Controllers\StockCartController;
use App\Controllers\StockController;
use App\Core\Router;
use App\Middleware\IdentifyBuyer;
use App\Middleware\RequireClientKey;
use App\Middleware\RequireCustomer;
use App\Middleware\RequireStaff;

/*
 * Every API route lives in this file.
 * Everything except /v1/health is only reachable by the website (X-Client-Key).
 * Buyer account routes need a buyer login token, admin routes a staff login token (Authorization: Bearer …).
 * Cart routes work for guests too: their cart is found by the token of their cart cookie (X-Cart-Token).
 */
return static function (Router $router): void {
    $router->get('/v1/health', [HealthController::class, 'show']);

    $router->group('/v1', static function (Router $router): void {
        // Site-wide settings
        $router->get('/site', [SiteController::class, 'show']);

        // Marketing content
        $router->get('/faqs', [ContentController::class, 'faqs']);
        $router->get('/testimonials', [ContentController::class, 'testimonials']);
        $router->get('/certifications', [ContentController::class, 'certifications']);
        $router->get('/factory', [ContentController::class, 'factory']);
        $router->get('/pages/{slug:[a-z0-9-]+}', [PageController::class, 'show']);

        // Blog
        $router->get('/posts', [PostController::class, 'index']);
        $router->get('/posts/{slug:[a-z0-9-]+}', [PostController::class, 'show']);

        // Wholesale shop
        $router->get('/products', [ShopController::class, 'products']);
        $router->get('/products/legacy/{article:[A-Za-z0-9-]+}', [ShopController::class, 'legacy']);
        $router->get('/products/{slug:[a-z0-9-]+}', [ShopController::class, 'product']);
        $router->get('/shop/sections', [ShopController::class, 'sections']);
        $router->get('/shop/categories', [ShopController::class, 'categories']);

        // Stock: ready clothes sold by set, by department and category
        $router->get('/stock/sections', [StockController::class, 'sections']);
        $router->get('/stock/styles', [StockController::class, 'styles']);
        $router->get('/stock/styles/{slug:[a-z0-9-]+}', [StockController::class, 'style']);

        // Website forms (files are uploaded one at a time before the form is sent)
        $router->post('/inquiries', [InquiryController::class, 'store']);
        $router->post('/inquiry-files', [InquiryFileController::class, 'store']);

        // Reviews of delivered orders, from the emailed link
        $router->get('/reviews/{token:[a-f0-9]+}', [ReviewController::class, 'show']);
        $router->post('/reviews/{token:[a-f0-9]+}', [ReviewController::class, 'store']);

        // Redirects the website follows, and missing addresses reported by its "page not found" page
        $router->get('/redirects', [RedirectController::class, 'index']);
        $router->post('/missing-pages', [RedirectController::class, 'missing']);

        // Cart (guests and buyers)
        $router->group('/cart', static function (Router $router): void {
            $router->get('', [CartController::class, 'show']);
            $router->post('/lines', [CartController::class, 'add']);
            $router->put('/lines/{colorId:\d+}', [CartController::class, 'update']);
            $router->delete('/lines/{colorId:\d+}', [CartController::class, 'destroy']);
        }, [IdentifyBuyer::class]);

        // Stock cart: sets of stock colors (the same cart, guests and buyers)
        $router->group('/stock/cart', static function (Router $router): void {
            $router->get('', [StockCartController::class, 'show']);
            $router->post('/lines', [StockCartController::class, 'add']);
            $router->put('/lines/{colorId:\d+}', [StockCartController::class, 'update']);
            $router->delete('/lines/{colorId:\d+}', [StockCartController::class, 'destroy']);
        }, [IdentifyBuyer::class]);

        // Buyer accounts
        $router->post('/account/signup', [Account\AuthController::class, 'signup']);
        $router->post('/account/login', [Account\AuthController::class, 'login']);
        $router->post('/account/verify-email', [Account\AuthController::class, 'verifyEmail']);
        $router->post('/account/forgot-password', [Account\AuthController::class, 'forgotPassword']);
        $router->post('/account/reset-password', [Account\AuthController::class, 'resetPassword']);

        $router->group('/account', static function (Router $router): void {
            $router->get('', [Account\ProfileController::class, 'show']);
            $router->put('', [Account\ProfileController::class, 'update']);
            $router->put('/password', [Account\ProfileController::class, 'changePassword']);
            $router->post('/logout', [Account\AuthController::class, 'logout']);
            $router->post('/verify-email/resend', [Account\AuthController::class, 'resendVerification']);

            $router->get('/addresses', [Account\AddressController::class, 'index']);
            $router->post('/addresses', [Account\AddressController::class, 'store']);
            $router->put('/addresses/{id:\d+}', [Account\AddressController::class, 'update']);
            $router->delete('/addresses/{id:\d+}', [Account\AddressController::class, 'destroy']);

            $router->get('/checkout', [Account\OrderController::class, 'checkout']);
            $router->get('/stock-checkout', [Account\StockOrderController::class, 'checkout']);
            $router->post('/stock-orders', [Account\StockOrderController::class, 'store']);
            $router->post('/sample-orders/quote', [Account\SampleOrderController::class, 'quote']);
            $router->post('/sample-orders', [Account\SampleOrderController::class, 'store']);
            $router->get('/orders', [Account\OrderController::class, 'index']);
            $router->post('/orders', [Account\OrderController::class, 'store']);
            $router->get('/orders/{orderNo:PK-[0-9-]+}', [Account\OrderController::class, 'show']);
            $router->get('/orders/{orderNo:PK-[0-9-]+}/proforma', [Account\OrderController::class, 'proforma']);
            $router->post('/orders/{orderNo:PK-[0-9-]+}/cancel', [Account\OrderController::class, 'cancel']);
            $router->post('/orders/{orderNo:PK-[0-9-]+}/payments', [Account\OrderController::class, 'submitPayment']);
            $router->get('/orders/{orderNo:PK-[0-9-]+}/invoice', [Account\OrderController::class, 'invoice']);
            $router->get('/orders/{orderNo:PK-[0-9-]+}/receipts/{receiptNo:RCPT-[0-9-]+}', [Account\OrderController::class, 'receipt']);
            $router->get('/orders/{orderNo:PK-[0-9-]+}/documents/{id:\d+}', [Account\OrderController::class, 'document']);
            $router->get('/orders/{orderNo:PK-[0-9-]+}/photos/{id:\d+}', [Account\OrderController::class, 'photo']);
            $router->get('/orders/{orderNo:PK-[0-9-]+}/review', [Account\ReviewController::class, 'show']);
            $router->post('/orders/{orderNo:PK-[0-9-]+}/review', [Account\ReviewController::class, 'store']);
        }, [RequireCustomer::class]);

        // Admin panel
        $router->post('/admin/auth/login', [Admin\AuthController::class, 'login']);

        $router->group('/admin', static function (Router $router): void {
            $router->get('/auth/me', [Admin\AuthController::class, 'me']);
            $router->post('/auth/logout', [Admin\AuthController::class, 'logout']);
            $router->put('/auth/password', [Admin\AuthController::class, 'changePassword']);

            $router->get('/dashboard', [Admin\DashboardController::class, 'show']);
            $router->get('/launch-checklist', [Admin\LaunchChecklistController::class, 'show']);
            $router->put('/launch-checklist/{key:[a-z_]+}', [Admin\LaunchChecklistController::class, 'tick']);

            $router->get('/inquiries', [Admin\InquiryController::class, 'index']);
            $router->get('/inquiries/{id:\d+}', [Admin\InquiryController::class, 'show']);
            $router->patch('/inquiries/{id:\d+}', [Admin\InquiryController::class, 'update']);
            $router->get('/inquiry-files/{id:\d+}', [Admin\InquiryController::class, 'file']);

            $router->get('/reviews', [Admin\ReviewController::class, 'index']);
            $router->post('/reviews/{id:\d+}/approve', [Admin\ReviewController::class, 'approve']);
            $router->post('/reviews/{id:\d+}/hide', [Admin\ReviewController::class, 'hide']);
            $router->post('/reviews/{id:\d+}/feature', [Admin\ReviewController::class, 'feature']);

            $router->get('/redirects', [Admin\RedirectController::class, 'index']);
            $router->post('/redirects', [Admin\RedirectController::class, 'store']);
            $router->put('/redirects/{id:\d+}', [Admin\RedirectController::class, 'update']);
            $router->delete('/redirects/{id:\d+}', [Admin\RedirectController::class, 'destroy']);
            $router->get('/missing-pages', [Admin\RedirectController::class, 'missing']);
            $router->post('/missing-pages/{id:\d+}/ignore', [Admin\RedirectController::class, 'ignore']);
            $router->post('/missing-pages/{id:\d+}/restore', [Admin\RedirectController::class, 'restore']);

            foreach (['faqs' => Admin\FaqController::class, 'testimonials' => Admin\TestimonialController::class, 'certifications' => Admin\CertificationController::class] as $path => $controller) {
                $router->get("/{$path}", [$controller, 'index']);
                $router->post("/{$path}", [$controller, 'store']);
                $router->put("/{$path}/{id:\\d+}", [$controller, 'update']);
                $router->delete("/{$path}/{id:\\d+}", [$controller, 'destroy']);
            }

            $router->get('/factory/departments', [Admin\FactoryController::class, 'index']);
            $router->get('/factory/departments/{slug:[a-z0-9-]+}', [Admin\FactoryController::class, 'show']);
            $router->put('/factory/departments/{slug:[a-z0-9-]+}', [Admin\FactoryController::class, 'update']);

            $router->get('/posts', [Admin\PostController::class, 'index']);
            $router->post('/posts', [Admin\PostController::class, 'store']);
            $router->get('/posts/{id:\d+}', [Admin\PostController::class, 'show']);
            $router->put('/posts/{id:\d+}', [Admin\PostController::class, 'update']);
            $router->delete('/posts/{id:\d+}', [Admin\PostController::class, 'destroy']);

            $router->get('/product-types', [Admin\ProductController::class, 'types']);
            $router->get('/products', [Admin\ProductController::class, 'index']);
            $router->post('/products', [Admin\ProductController::class, 'store']);
            $router->get('/products/{id:\d+}', [Admin\ProductController::class, 'show']);
            $router->put('/products/{id:\d+}', [Admin\ProductController::class, 'update']);
            $router->delete('/products/{id:\d+}', [Admin\ProductController::class, 'destroy']);
            $router->post('/products/{id:\d+}/colors', [Admin\ProductColorController::class, 'store']);
            $router->put('/product-colors/{id:\d+}', [Admin\ProductColorController::class, 'update']);
            $router->delete('/product-colors/{id:\d+}', [Admin\ProductColorController::class, 'destroy']);

            // The wholesale shop's departments and categories (the texts of their pages are under /categories).
            foreach (['departments' => Admin\ShopDepartmentController::class, 'categories' => Admin\ShopCategoryController::class] as $path => $controller) {
                $router->get("/shop/{$path}", [$controller, 'index']);
                $router->post("/shop/{$path}", [$controller, 'store']);
                $router->put("/shop/{$path}/{id:\\d+}", [$controller, 'update']);
                $router->delete("/shop/{$path}/{id:\\d+}", [$controller, 'destroy']);
            }

            foreach (['departments' => Admin\StockDepartmentController::class, 'categories' => Admin\StockCategoryController::class] as $path => $controller) {
                $router->get("/stock/{$path}", [$controller, 'index']);
                $router->post("/stock/{$path}", [$controller, 'store']);
                $router->put("/stock/{$path}/{id:\\d+}", [$controller, 'update']);
                $router->delete("/stock/{$path}/{id:\\d+}", [$controller, 'destroy']);
            }
            $router->get('/stock/styles', [Admin\StockStyleController::class, 'index']);
            $router->post('/stock/styles', [Admin\StockStyleController::class, 'store']);
            $router->get('/stock/styles/{id:\d+}', [Admin\StockStyleController::class, 'show']);
            $router->put('/stock/styles/{id:\d+}', [Admin\StockStyleController::class, 'update']);
            $router->delete('/stock/styles/{id:\d+}', [Admin\StockStyleController::class, 'destroy']);
            $router->post('/stock/styles/{id:\d+}/colors', [Admin\StockColorController::class, 'store']);
            $router->put('/stock/colors/{id:\d+}', [Admin\StockColorController::class, 'update']);
            $router->delete('/stock/colors/{id:\d+}', [Admin\StockColorController::class, 'destroy']);
            $router->post('/stock/colors/{id:\d+}/stock', [Admin\StockColorController::class, 'stock']);
            $router->get('/stock/movements', [Admin\StockStyleController::class, 'movements']);
            $router->get('/stock/export', [Admin\StockToolsController::class, 'export']);
            $router->post('/stock/import', [Admin\StockToolsController::class, 'import']);
            $router->get('/stock/import-listings/template', [Admin\StockToolsController::class, 'listingsTemplate']);
            $router->post('/stock/import-listings', [Admin\StockToolsController::class, 'importListings']);
            $router->get('/stock/report', [Admin\StockToolsController::class, 'report']);
            $router->get('/stock/from-wholesale', [Admin\StockToolsController::class, 'wholesale']);
            $router->post('/stock/from-wholesale', [Admin\StockToolsController::class, 'copyFromWholesale']);

            $router->get('/size-charts', [Admin\SizeChartController::class, 'index']);
            $router->post('/size-charts', [Admin\SizeChartController::class, 'store']);
            $router->put('/size-charts/{id:\d+}', [Admin\SizeChartController::class, 'update']);
            $router->delete('/size-charts/{id:\d+}', [Admin\SizeChartController::class, 'destroy']);

            $router->get('/categories', [Admin\CategoryController::class, 'index']);
            $router->put('/categories/{id:\d+}', [Admin\CategoryController::class, 'update']);

            $router->get('/pages', [Admin\PageController::class, 'index']);
            $router->get('/pages/{slug:[a-z0-9-]+}', [Admin\PageController::class, 'show']);
            $router->put('/pages/{slug:[a-z0-9-]+}', [Admin\PageController::class, 'update']);

            $router->get('/customers', [Admin\CustomerController::class, 'index']);
            $router->get('/customers/{id:\d+}', [Admin\CustomerController::class, 'show']);
            $router->patch('/customers/{id:\d+}', [Admin\CustomerController::class, 'update']);

            $router->get('/orders', [Admin\OrderController::class, 'index']);
            $router->get('/orders/{id:\d+}', [Admin\OrderController::class, 'show']);
            $router->get('/orders/{id:\d+}/proforma', [Admin\OrderController::class, 'proforma']);
            $router->get('/orders/{id:\d+}/invoice', [Admin\OrderController::class, 'invoice']);
            $router->post('/orders/{id:\d+}/hold', [Admin\OrderController::class, 'hold']);
            $router->post('/orders/{id:\d+}/resume', [Admin\OrderController::class, 'resume']);
            $router->post('/orders/{id:\d+}/cancel', [Admin\OrderController::class, 'cancel']);
            $router->put('/orders/{id:\d+}/due-date', [Admin\OrderController::class, 'dueDate']);
            $router->put('/orders/{id:\d+}/charges', [Admin\OrderController::class, 'charges']);
            $router->post('/orders/{id:\d+}/ready-to-ship', [Admin\OrderController::class, 'readyToShip']);
            $router->post('/orders/{id:\d+}/send-price', [Admin\OrderController::class, 'sendPrice']);
            $router->post('/orders/{id:\d+}/ship', [Admin\OrderController::class, 'ship']);
            $router->post('/orders/{id:\d+}/deliver', [Admin\OrderController::class, 'deliver']);
            $router->post('/orders/{id:\d+}/collected', [Admin\OrderController::class, 'collected']);
            $router->post('/orders/{id:\d+}/notes', [Admin\OrderController::class, 'note']);
            $router->put('/orders/{id:\d+}/stages/{stage:[a-z]+}', [Admin\ProductionController::class, 'stage']);
            $router->post('/orders/{id:\d+}/photos', [Admin\ProductionController::class, 'upload']);
            $router->get('/order-photos/{id:\d+}', [Admin\ProductionController::class, 'file']);
            $router->delete('/order-photos/{id:\d+}', [Admin\ProductionController::class, 'destroy']);
            $router->post('/orders/{id:\d+}/documents', [Admin\OrderDocumentController::class, 'store']);
            $router->get('/order-documents/{id:\d+}', [Admin\OrderDocumentController::class, 'file']);
            $router->delete('/order-documents/{id:\d+}', [Admin\OrderDocumentController::class, 'destroy']);

            $router->get('/invoices', [Admin\InvoiceController::class, 'index']);
            $router->post('/invoices', [Admin\InvoiceController::class, 'store']);
            $router->get('/invoices/defaults', [Admin\InvoiceController::class, 'defaults']);
            $router->get('/invoices/{id:\d+}', [Admin\InvoiceController::class, 'show']);
            $router->put('/invoices/{id:\d+}', [Admin\InvoiceController::class, 'update']);
            $router->get('/invoices/{id:\d+}/pdf', [Admin\InvoiceController::class, 'pdf']);
            $router->post('/invoices/{id:\d+}/send', [Admin\InvoiceController::class, 'send']);
            $router->post('/invoices/{id:\d+}/paid', [Admin\InvoiceController::class, 'paid']);
            $router->post('/invoices/{id:\d+}/unpaid', [Admin\InvoiceController::class, 'unpaid']);
            $router->post('/invoices/{id:\d+}/cancel', [Admin\InvoiceController::class, 'cancel']);
            $router->post('/invoices/{id:\d+}/duplicate', [Admin\InvoiceController::class, 'duplicate']);

            // Quotations (sales staff and admins): costed per style, the buyer's PDF and the costing sheet.
            $router->get('/quotations', [Admin\QuotationController::class, 'index']);
            $router->post('/quotations', [Admin\QuotationController::class, 'store']);
            $router->get('/quotations/defaults', [Admin\QuotationController::class, 'defaults']);
            $router->get('/quotations/{id:\d+}', [Admin\QuotationController::class, 'show']);
            $router->put('/quotations/{id:\d+}', [Admin\QuotationController::class, 'update']);
            $router->get('/quotations/{id:\d+}/pdf', [Admin\QuotationController::class, 'pdf']);
            $router->get('/quotations/{id:\d+}/costing', [Admin\QuotationController::class, 'costing']);
            $router->post('/quotations/{id:\d+}/send', [Admin\QuotationController::class, 'send']);
            $router->post('/quotations/{id:\d+}/status', [Admin\QuotationController::class, 'status']);
            $router->post('/quotations/{id:\d+}/duplicate', [Admin\QuotationController::class, 'duplicate']);

            $router->get('/payments', [Admin\PaymentController::class, 'index']);
            $router->post('/payments/{id:\d+}/confirm', [Admin\PaymentController::class, 'confirm']);
            $router->post('/payments/{id:\d+}/reject', [Admin\PaymentController::class, 'reject']);
            $router->get('/payments/{id:\d+}/receipt', [Admin\PaymentController::class, 'receipt']);
            $router->get('/payments/{id:\d+}/slip', [Admin\OrderController::class, 'slip']);
            $router->post('/orders/{id:\d+}/payments', [Admin\PaymentController::class, 'record']);

            $router->get('/staff', [Admin\StaffController::class, 'index']);
            $router->post('/staff', [Admin\StaffController::class, 'store']);
            $router->put('/staff/{id:\d+}', [Admin\StaffController::class, 'update']);
            $router->post('/staff/{id:\d+}/reset-password', [Admin\StaffController::class, 'resetPassword']);

            $router->get('/shipping/zones', [Admin\ShippingController::class, 'index']);
            $router->post('/shipping/zones', [Admin\ShippingController::class, 'store']);
            $router->put('/shipping/zones/{id:\d+}', [Admin\ShippingController::class, 'update']);
            $router->delete('/shipping/zones/{id:\d+}', [Admin\ShippingController::class, 'destroy']);

            $router->get('/addons', [Admin\AddonController::class, 'index']);
            $router->post('/addons', [Admin\AddonController::class, 'store']);
            $router->put('/addons/{id:\d+}', [Admin\AddonController::class, 'update']);
            $router->delete('/addons/{id:\d+}', [Admin\AddonController::class, 'destroy']);

            $router->get('/settings', [Admin\SettingsController::class, 'index']);
            $router->put('/settings/{group:[a-z_]+}', [Admin\SettingsController::class, 'update']);

            $router->post('/uploads', [Admin\UploadController::class, 'store']);
        }, [RequireStaff::class]);
    }, [RequireClientKey::class]);
};
