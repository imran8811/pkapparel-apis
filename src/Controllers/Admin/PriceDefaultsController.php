<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Services\PriceDefaults;

/**
 * /v1/admin/price-defaults: the default values of Admin → Price calculation, per product (e.g. men-jeans-pant). Sales
 * staff and admins read them; only admins save them, for all staff.
 */
final class PriceDefaultsController extends AdminController
{
    public function __construct(private readonly PriceDefaults $defaults)
    {
    }

    /** GET /v1/admin/price-defaults → {products: {"men-jeans-pant": {…, saved_at, saved_by}}}: only the products saved so far. */
    public function index(Request $request): Response
    {
        $this->authorize($request, 'sales');

        return Response::data(['products' => (object) $this->defaults->all()]);
    }

    /**
     * PUT /v1/admin/price-defaults/{product} {sizes[], big_from?, fabric?, fabric_unit, fabric_rate_cents, consumption,
     * big_consumption?, {cost}_cents, extra_label?, profit_type, profit_percent?, profit_cents?, shipping_cents}
     */
    public function update(Request $request): Response
    {
        $this->authorize($request);

        return Response::data($this->defaults->save((string) $request->param('product'), $request->all(), $this->staff($request)));
    }
}
