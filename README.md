# PK Apparel API

The REST API behind pkapparel.com: plain PHP 8.2+ (no framework) on MySQL.
It holds everything the website shows or saves: site settings, marketing content, the blog, the wholesale catalog, inquiries with their attachments, buyer accounts, carts, orders (bulk and sample) with their payments, production and shipping, buyer reviews, and staff accounts.

**Only the website talks to it.** The Next.js website (the separate `web` repository) calls it from its server.
Every request needs the shared `X-Client-Key`. Buyer account routes also need a buyer login token, and admin routes a staff login token. Browsers never call this API directly.

## Requirements

- **PHP 8.2+** (8.3 recommended) with these extensions:
  - `pdo_mysql`, `mbstring`, `intl`, `gd`, `curl`, `dom` and `openssl`
  - `zip` (checks Excel and Word files attached to quote requests)
  - `exif` (optional, used to turn photos upright)
- **MySQL 8+ or MariaDB 10.4+**, utf8mb4
- **Composer**
- **A web server** whose document root is `public/` (Apache with `public/.htaccess`, or LiteSpeed)
  - Never point the domain at the API folder itself: that would serve the source code, `storage/` and `vendor/`. As a safety net, the folder's own `.htaccess` sends every request into `public/` and turns off folder listings, and `storage/.htaccess` refuses all access.
  - Create `.env` on the server itself. Don't upload the one from your computer, a zip of the folder, `storage/logs/*` or `tests/`.

## Set up locally

1. Install the dependencies: `composer install`
2. Copy `.env.example` to `.env` and fill it in.
3. Create the database and its user, then run `php bin/migrate.php`.
4. Serve `public/`:
   - With XAMPP: an Apache vhost on port 8080 (see [Local XAMPP setup](#local-xampp-setup)).
   - Without Apache, for a quick test: `php -S 127.0.0.1:8099 -t public public/index.php`
5. Check that http://127.0.0.1:8080/v1/health reports `"status":"ok"`.

## Commands

All of these run from this folder.

| Task | Command |
|---|---|
| Apply new database migrations | `php bin/migrate.php` |
| Run the tests | `composer test` (unit and integration tests; the integration tests use the local database) |
| Admin accounts | `php bin/create-staff.php` (see [Staff accounts](#staff-accounts)) |
| Daily order emails and clean-up | `php bin/daily.php`, once a day from cron (see [Daily job](#daily-job-cron)) |
| Send a test email | `php bin/send-test-email.php you@example.com` |
| Check the shared secrets | `php bin/check-keys.php`: length and fingerprint of `CLIENT_KEY` and `REVALIDATE_SECRET`, without showing them. When the website's build fails with "This API only accepts requests from the PK Apparel website", its log shows the fingerprint of its `API_CLIENT_KEY`: the two must be equal. |
| Refresh the website's cache | `php bin/revalidate.php <tag> …` (see the tags below) |
| Import the old blog posts | `php bin/import-legacy-posts.php` |
| Import the old shop's products | `php bin/import-legacy-products.php` |

**On hosting without a terminal (cPanel):**
- **New migrations:** in phpMyAdmin, open the database, then *Import* each new file from `database/migrations`, in number order.
  - If the database has a `schema_migrations` table, record each one on the *SQL* tab, so `bin/migrate.php` never applies it twice: `INSERT IGNORE INTO schema_migrations (version) VALUES ('0025_product_range');` (the file name without `.sql`).
  - Upload the new API files and import their migration together: the new code reads the new columns.
  - `0026_stock`, `0027_stock_orders`, `0028_single_color_stock`, `0029_stock_piece_price`, `0032_stock_departments_categories`, `0033_style_no_in_web_addresses`, `0034_quotations`, `0035_quotation_style_shipping`, `0036_wholesale_without_sets`, `0037_shop_departments_categories`, `0038_remove_stock`, `0039_quotation_style_other_fabrics` and `0040_quotation_style_accessories` only change what is missing, so importing them again is safe, for example after an import that stopped with an error.
  - `0036_wholesale_without_sets` removes a column the old code still saves: upload the new API files first, then import it.
  - `0037_shop_departments_categories`: upload the new API files and import it, then redeploy the website. The new website reads the shop's departments and categories from the API (`/v1/shop/sections`), so it needs the new API; the old website keeps working with the new API meanwhile.
  - `0038_remove_stock` removes the stock module (owner decision 2026-12-01): its tables and columns, every stock order and stock account (all test data), the stock settings, the stock pages' terms and privacy, and redirects under `/stock`. Deploy the new website first, then upload the new API files (the old ones save `customers.channel`), then import it. Before importing it, run the preview query written at the top of the file on the *SQL* tab: it lists the orders and accounts it deletes and their private files, and changes nothing. After importing it, delete those files (under `storage/private/`) and the folder `public/uploads/stock`.
  - `0039_quotation_style_other_fabrics` adds the other fabrics of a quotation's styles. Import it and upload the new API files together, then redeploy the website: the new website sends the other fabrics, and the old API would drop them without a word, so its prices would not match the form's.
  - `0040_quotation_style_accessories` adds the accessories of a quotation's styles one by one. Import it, then upload the new API files (they save the new column), then redeploy the website. In between, prices stay right: the total is sent and saved as before.
  - `0033_style_no_in_web_addresses` adds the style no. to the end of existing web addresses (`mens-slim-jeans` → `mens-slim-jeans-1051`; shown ones keep their old address as a redirect). Before importing it, run the preview query written at the top of the file on the *SQL* tab: it lists every address that will change and changes nothing. After importing it, redeploy the website.
- **Refreshing the website's cache:** a new website deployment rebuilds every page from the API, so it shows the new data. Vercel's *Redeploy* does the same when the website code has not changed.
- **Any other `php bin/…` command** can run from cPanel's *Cron Jobs*: add a job for the next minute, wait for it, then delete it.

**The import scripts** add only what is missing. `--dry-run` shows what they would do. `--overwrite` also replaces items imported before, which **loses edits made in the admin**.
They read the old site's files and database, set in `LEGACY_*` in `.env`, and never change them.

**Website cache tags:**
- `site`
- `faqs`, `testimonials`, `certifications`, `factory`
- `posts`, `post:<slug>`, `pages`, `page:<slug>`
- `products`, `product:<slug>`, `categories`
- `redirects`

## Staff accounts

Staff log in to the website's admin panel at `/admin`. Admins manage accounts there (*Staff accounts*: add, change role, switch off, new password). The first admin account is created here:

```
php bin/create-staff.php --name="Your Name" --email=you@example.com --role=admin
```

- A new account gets a generated password, printed once. Change it under *My account* after logging in.
- `--reset-password --email=…` gives an account a new password and logs it out everywhere.
- `--deactivate` / `--activate` turn an account off or on. A deactivated account is locked out immediately.
- `--list` shows all accounts.

| Role | Can use |
|---|---|
| `admin` | everything: the only role that confirms, rejects or records payments; company settings, bank details and staff accounts |
| `editor` | website content: blog, pages, FAQs, reviews, certificates, factory, shop styles, the shop's departments and categories, size charts and shop category texts |
| `sales` | orders (every step except payments), the payment queue (read only), customers, inquiries, shipping rates and add-ons |
| `production` | orders: production stages, photos and notes |

## How it is built

- **Request flow:** `public/index.php` → `App\Core\App` → Router (`routes/api.php`) → middleware → controller → models (PDO).
  - Services are created by a small autowiring container.
  - Middleware: `RequireClientKey` checks the client key; `RequireStaff` checks the admin login; `RequireCustomer` checks a buyer login; `IdentifyBuyer` (cart routes) accepts a buyer login or a guest's cart token (`X-Cart-Token`).
- **Responses:**
  - success: `{"data": …, "meta": …}`
  - errors: `{"error": {"code", "message", "fields"}}`
  - Input is checked with `App\Core\Validator`.
- **Units:** money in integer cents (USD), weights in grams, sizes in millimetres, times in UTC.
- **Database changes** are numbered SQL files in `database/migrations`.
  - Never edit one that has been applied anywhere; add a new one.
  - SQL must work on both MySQL 8 and MariaDB 10.4.
- **Rich text** (posts, pages, shop texts) is cleaned by `App\Core\HtmlSanitizer` before it is stored.
- **The wholesale shop's departments and categories** (Men, Women…; Jeans pants, T-shirts…) are kept by staff in *Shop categories* (owner request 2026-11-23; `ShopDepartment`, `ShopCategory`).
  - A department sells a category when it has a page for it (a row of `categories`, whose text staff edit under *Category texts*). Adding one adds its pages with a first text; removing one removes them, and their addresses redirect to the page above (`ShopSections`).
  - A category's styles have the specs and sizes of its `kind` (`ProductTypes::KINDS`): a new category borrows one, e.g. cargo shorts with the details of jeans shorts. The nine categories the shop started with are each their own kind.
  - Slugs are part of the shop's addresses (`/wholesale-shop/{department}/{category}`), so they never change. One with styles cannot be deleted, nor the last one, nor a department that is the only one selling a category.
- **Web addresses** of wholesale styles are made from the name, then the style no. (`Text::styleSlug()`, e.g. `men-s-sky-blue-stretch-jeans-1051`; owner request 2026-11-17) when staff leave the address empty. The admin forms show the same address while the name and style no. are typed (the website's `lib/slug.ts`).
- **Logins** are random tokens. Only their SHA-256 hash is stored (`auth_tokens`), and login is rate-limited. Staff sessions last 7 days, buyer sessions 30 days.
- **After each admin change**, `App\Services\WebRevalidator` calls the website's `POST /api/revalidate` with the matching cache tags, so the website shows the change at once.

### Buyers, cart and orders

- **Accounts** (`/v1/account/*`): signup, login, email confirmation and password reset by single-use emailed links (`customer_tokens`, stored hashed), profile, password, address book. Placing an order needs a confirmed email address.
- **Cart** (`/v1/cart`): one line per color of a style, with a quantity per size. There are no sets (owner request 2026-11-21).
  - **Sizes a style does not list** (e.g. 38 for jeans listed in 26–36): buyers can add up to 10 per color (`CartService::size()`). A size the style lists keeps its spelling ("xl" → "XL"), other waist and letter sizes are written the usual way ("w 38" → "38", "xxxl" → "3XL"), and anything else is the buyer's text: up to 20 letters, numbers, spaces and . / - + ( ) ' ". They cost the same per piece and need the minimum per size like the style's sizes.
  - Sizes come after the style's own, in natural order (`ProductTypes::sortSizeQty`), in the cart and in orders. Order lines are put back in that order when read, because MySQL keeps JSON keys in its own order (L, M, S).
  - It is always priced from the catalog (`App\Services\CartPricing`): color or style price, volume tiers across all colors of a style, the minimum per color, the minimum per size (`commerce.min_pcs_per_size`, 20 by default, or the style's own), and colors no longer sold. A guest's cart is merged into the account at login or signup.
- **Freight estimates** (`App\Services\Freight`): staff keep zones of countries with air rates (per chargeable kg), sea rates (per CBM) and courier rates for samples (per piece) in rate bands; the cheapest band applies. Packing comes from each style, or the `commerce.packing` defaults. Without a rate, checkout says the freight will be quoted.
  - A style's own packing is also shown on its product page (owner request 2026-11-23); the defaults never are, as they don't fit every style (650 g a piece is a pair of jeans, not a T-shirt).
- **Orders** (`App\Services\OrderService`):
  - Placing an order freezes copies of the lines, prices, buyer and address, empties the cart and emails the buyer the **proforma invoice** (PDF), with the bank details, and staff a summary.
  - Order numbers look like `PK-261016-482` (Pakistan date plus a random code).
  - The deposit (`commerce.deposit_percent`, 50%) covers the goods and priced add-ons. Freight is an estimate until staff confirm it and is paid with the balance, together with "price on request" add-ons.
- **Payment reports:** the buyer reports each transfer (transaction ID, amount, date, sender, optional slip). A transaction ID can be used only once (until the payment is rejected).
- **Bank details** are the private `bank` setting: never in `/v1/site`, and only shown to the buyer of an order with an amount due.
- **PDFs** are made with dompdf from `templates/pdf/` (DejaVu Sans; the logo is `templates/pdf/logo.png`): the proforma invoice, the balance invoice and receipts. They are made when needed from the order's current figures, not stored. The font cache lives in `storage/cache/dompdf`.

### Order management (`/v1/admin/orders/*`, `/v1/admin/payments`)

- **Payments** (`App\Services\PaymentReview`, admins only):
  - Confirming records the amount that arrived, gives a receipt number (`RCPT-2026-00001`) and emails the buyer the receipt PDF.
  - A confirmed deposit makes the order **Confirmed** and sets the production due date (today plus the lead time). A short deposit waits unless the admin starts production anyway.
  - Rejecting emails the buyer the reason and frees the transaction ID. Staff can also record a transfer the buyer did not report.
- **Workflow** (`App\Services\OrderWorkflow`): hold and resume, cancel, a new due date, the final freight and prices for "on request" add-ons (one total per order), ready to ship, shipped, delivered, internal notes.
  - **Ready to ship** issues the balance invoice (`INV-2026-00001`) and emails it. It needs the freight (the estimate is used if none was entered) and every add-on priced, and marks unfinished production stages done.
  - **Shipping** needs the full payment, or a reason that is kept in the history.
- **Production** (`App\Services\Production`): seven stages with start and done dates and a note, and photos with a preview copy. Starting the first stage moves the order to *In production*. Updates can email the buyer.
- **Documents** (`App\Services\OrderDocuments`): staff upload the commercial invoice, packing list, B/L or AWB, QC report and other files (PDF or photo), each shared with the buyer or kept for staff.
- **Receipt and invoice numbers** count up per year in `document_sequences`.
- **Every step** is written to the order history (`order_events`) with who did it. The buyer sees only the steps meant for them.
- **Times:** due dates and "late" use the Pakistan date (`Asia/Karachi`).

### Invoices made by staff (`/v1/admin/invoices`)

For buyers who order outside the website (e.g. samples agreed on WhatsApp). Sales staff and admins; `App\Services\Invoices`, tables `invoices` and `invoice_lines`.

- **Three types**, numbered per year in `document_sequences`:
  - `sample`: samples plus the courier, paid in full (`SI-2026-00001`);
  - `proforma`: a production order, asking for a deposit (`deposit_percent`, from `commerce.deposit_percent`) with the balance before shipment (`PI-2026-00001`);
  - `commercial`: the final invoice (`INV-2026-00001`, the same series as the orders' balance invoices).
- **Contents:** the buyer and an optional consignee (copies, not links: `customer_id` only records the account it was filled from), dates, shipping method, Incoterm, lines (description, details, HS code, quantity, unit, price), courier or freight, discount, and money already received (deducted). Notes and terms are printed; staff notes are not.
- **Amounts** (`Invoices::totals`): total = lines + shipping − discount. Due now is the total less what was received, or for a proforma its deposit share of the total less what was received.
- **The PDF** (`templates/pdf/invoice.php`, `GET …/{id}/pdf`) prints the company details from Settings (legal name, the first address with its post code, NTN, phone, email, website from `WEB_URL`), the amount in words, the bank account (the private `bank` setting) and the invoice number as the payment reference. Paid and cancelled invoices say so.
- **Steps:** `POST …/{id}/send {to, message?}` emails the PDF with the bank details (up to 5 addresses; replies go to `MAIL_ADMIN_TO`); `…/paid {paid_on, payment_reference?}` and `…/unpaid`; `…/cancel`; `…/duplicate {type?}` starts a new invoice from this one (e.g. the proforma once the samples are approved). `GET …/defaults` gives the new-invoice form its terms, dates and whether the bank details are filled in.
- **Editing:** an invoice can be changed until it is paid or cancelled; its type and number stay. Cancelled invoices keep their number, so the numbering has no gaps.

### Quotations (`/v1/admin/quotations`)

When a buyer sends artwork, sizes and colors and asks for prices (owner request 2026-11-18). Sales staff and admins; `App\Services\Quotations`, tables `quotations` and `quotation_styles` (migration `0034_quotations`), numbered `QT-2026-00001` per year in `document_sequences`.

- **Styles:** one quotation holds up to 50 styles, each with its own inputs: the buyer's article no. and/or a description, fabric, colors, sizes, details and an optional quantity, then its costs per piece in rupees.
- **Price per piece** (`Quotations::price`, in whole paisa; the admin form shows the same while staff type):
  - fabric cost = fabric rate (per metre, yard or kg) × consumption per piece (up to 3 decimals), to the paisa. A CMT price leaves both empty;
  - other fabrics (`other_fabrics`, a JSON list, migration `0039_quotation_style_other_fabrics`; owner request 2026-12-24): up to 10 parts of a style in another fabric, e.g. a polo's collar in 2×2 rib or a hoodie's hood. Each has the part (once per style), the fabric's name, a rate per metre, yard or kg and the consumption per piece, both given or both empty, and costs rate × consumption, to the paisa, like the main fabric. `fabric_cost_cents` stays the main fabric's;
  - accessories (`accessories`, a JSON list, migration `0040_quotation_style_accessories`; owner request 2026-12-25): up to 30 optional items, each with a name (once per style) and its cost per piece in `cents`. A carton box has the price of one carton (`carton_cents`) and the pieces in it (`carton_pieces`), and costs price ÷ pieces, to the paisa. `accessories_cents` is their total; a style saved without the list keeps the one amount it was given;
  - cost = fabric + other fabrics + cutting + stitching + washing + packing labour + printing + embroidery + accessories + overhead + extra (the extra cost can have a label);
  - profit = a percentage of the cost (to the paisa) or an amount per piece;
  - shipping per piece, in rupees (`shipping_cents`, migration `0035_quotation_style_shipping`), is added after the profit, so no profit is charged on it;
  - price = cost + profit + shipping, quoted in rupees to the rupee, or in USD, EUR or GBP at the exchange rate typed in (rupees for 1 unit; to the cent). A new quotation starts from the latest rate used per currency.
  - The figures are stored when the quotation is saved, so a quotation keeps its prices.
- **Two PDFs:** `GET …/{id}/pdf` is the buyer's quotation (`templates/pdf/quotation.php`): the styles with their price per piece and, where a quantity is given, the amount and total. It never shows the costs or the profit; other fabrics show as "Collar: Rib 2×2" when their fabric's name is given. `GET …/{id}/costing` is the costing sheet for staff (`templates/pdf/costing-sheet.php`, A4 landscape): the styles side by side with the fabric, every cost, the profit and the prices, plus the staff notes.
- **Steps:** `POST …/{id}/send {to, message?}` emails the buyer's PDF (up to 5 addresses; replies go to `MAIL_ADMIN_TO`); a quotation made from a quote request (`inquiry_id`) moves that inquiry to "Quote sent". `…/status {status: open|accepted|declined}` records the buyer's answer; `…/duplicate` starts a revised quotation dated today. `GET …/defaults` gives the new-quotation form its dates, terms, delivery time and latest exchange rates.
- **Editing:** while open (accepted and declined ones are reopened first); the number stays. Stages: not sent, sent, expired (open and past its validity date), accepted, declined.

### Price calculation defaults (`/v1/admin/price-defaults`)

The default values of the admin's Price calculation page (owner request 2026-12-17), where staff work out a price per piece for a buyer's quotation. `App\Services\PriceDefaults`; no table and no migration: each product is one row of `settings`, named `price-defaults:{product}`.

- **Products:** a department (`men`, `women`, `boys`, `girls`; the shop itself has only Men and Women) and a kind of garment from `ProductTypes::KINDS`, e.g. `men-jeans-pant`. The website lists which products it shows and has starting values for each; only what an admin saved is stored here.
- **Values:** the sizes (1–20, in their order), the first big size (`big_from`, not the first size; null for one price for every size), the fabric, its unit and rate, the fabric per piece for regular and for big sizes, the same costs per piece as a quotation (with the same `accessories` list), the profit and shipping. Amounts are paisa (`…_cents`), decimals stay as typed. The prices are worked out on the website, like a quotation's (`Quotations::price`).
- **Access:** `GET` (sales staff and admins) returns `{products: {…}}` with each saved product's values, `saved_at` and `saved_by`. `PUT …/{product}` (admins only) checks and saves one product's values for all staff.

### Quote requests, samples and reviews

- **Files on quote requests:** the website uploads each file alone to `POST /v1/inquiry-files` (at most 4 MB, 30 per hour per visitor).
  - Accepted: PDF (Illustrator files saved with PDF content count too), Excel and Word (`.xlsx`, `.docx`; files with macros are refused) and JPG or PNG. Files are checked by their content.
  - The answer is a token. The form sends up to 5 tokens as `files` with `POST /v1/inquiries` (`App\Services\InquiryAttachments`).
  - Staff download the files with `GET /v1/admin/inquiry-files/{id}`. Uploads never sent with a form are deleted by the daily job after 24 hours.
- **Sample orders** (`orders.kind = 'sample'`, `App\Services\SampleOrders`):
  - The buyer sees the price with `POST /v1/account/sample-orders/quote` and orders with `POST /v1/account/sample-orders`.
  - Up to 10 pieces, at most 3 of each color and size. The minimum per size does not apply.
  - The price is each style's sample price (`commerce.sample_price_cents`, $100 by default) plus the courier from the zone's courier rate. It is paid in full before dispatch: no deposit, production stages or balance invoice.
  - Without a courier rate for the country, or with a custom-design sample (an "on request" line, with the buyer's files as `design` documents), the order waits as *Waiting for our price*. Staff enter the charges, then `POST /v1/admin/orders/{id}/send-price` emails the sample invoice. Reminders count from that moment (`priced_at`).
  - Once paid, samples ship straight away. The ready time is `commerce.sample_lead_time_days` (7), or `custom_sample_lead_time_days` (14) with a custom design.
- **Sample credit:** when the deposit of a buyer's bulk order is confirmed, their paid sample orders that were not deducted yet are deducted from it.
  - Only the samples count, not the courier. The amount is stored in `orders.credit_cents`, and each sample order gets `credited_to_order_id`.
  - The order total, the balance invoice and the PDFs show the deduction.
- **Reviews** (`App\Services\Reviews`, table `reviews`):
  - The daily job emails a review link 7 days after a bulk order is delivered (once; the link works for 90 days): `GET`/`POST /v1/reviews/{token}`.
  - Buyers can also write one from the order page: `/v1/account/orders/{orderNo}/review`.
  - New reviews wait for staff (`GET /v1/admin/reviews?status=pending`, then `POST …/{id}/approve` or `…/hide`).
  - Approved reviews appear in `GET /v1/products/{slug}` (`reviews`) for every style in the order, and those product pages are refreshed.
  - `…/{id}/feature` copies an approved review into the home page reviews (`testimonials`). Hiding the review deletes that copy.
- **Product types** (`App\Models\ProductTypes`, the one definition of segments, types, size systems and specs):
  - Segments are men and women. Cargo trousers and chino pants are men only, denim skirts women only. The website's `lib/nav.ts` mirrors the type list (slug, label, segments).
  - **Size systems:** each style and size chart has one. `waist` is inches 24–48, `letter` is XXS–5XL (`2XL` is written `XXL`), and `other` keeps the style's own list in the order typed. The API checks sizes against the system and keeps them in size order. A style can only use a size chart of its own system.
  - **Specs per type:** e.g. rise and inseam for jeans, neckline and sleeve for T-shirts, collar and placket for polo shirts. Specs shared by all types stay in their own columns (`fit`, `fabric`, `composition`, `fabric_weight`, `stretch`, `wash`, `closure`); the others are kept in `products.attributes` (JSON). The admin sends them as `specs: {key: value}`; specs the type does not show are cleared. Colors may only change fabric details (`ProductTypes::COLOR_SPECS`).
  - `GET /v1/products/{slug}` returns `specs`, `spec_fields` (labels in display order, e.g. "Inseam", "Finish") and `size_system`. `GET /v1/admin/product-types` returns the definitions with suggested values, for the admin forms.
- **Add-ons per product type:** `customization_options.product_types` (JSON; empty means every type). Checkout only offers, and accepts, add-ons that fit at least one style in the cart.
- **Lists show the newest first** (owner request 2026-11-18), by the date added (`created_at`, then `id` for rows added in the same second):
  - `GET /v1/products` sorts `newest` by default. `featured` puts featured styles first, then the staff order (`sort_order`); `price-asc` and `price-desc` show styles of the same price newest first. A product page's `related` styles are the newest too.
  - `GET /v1/admin/products` is newest first; the admin list carries `created_at`.

### Redirects and the launch checklist

- **Redirects** (`App\Services\Redirects`, table `redirects`): old addresses that lead to a page of the website, or to another website.
  - The website reads them all with `GET /v1/redirects` (cache tag `redirects`) and follows them only where no page exists. A redirect may lead to an address that redirects again; the website sends visitors straight to the end of the chain.
  - Staff manage them with `GET`/`POST /v1/admin/redirects` and `PUT`/`DELETE /v1/admin/redirects/{id}` (editors and admins).
  - Addresses are stored as paths: decoded, without a trailing slash, compared without regard to case. A pasted full link keeps its path.
  - Refused: the website's own areas (`/admin`, `/account`, `/checkout` and others), the home page, an address where a style or published post lives, and redirects that would go in a circle.
  - **Automatic redirects:** changing the address of a style that was in the shop, or of a published post, adds a redirect from the old address.
- **Missing addresses** (table `missing_pages`): the website's "page not found" page reports each address with `POST /v1/missing-pages`.
  - At most 30 reports per visitor and hour. Bot probes (`.php`, `/wp-…`, dot files) and the website's own areas are dropped.
  - Staff see them most visited first (`GET /v1/admin/missing-pages?status=open|ignored`) and can redirect or ignore them (`POST /v1/admin/missing-pages/{id}/ignore` or `/restore`). Adding a redirect takes the address off the list.
  - The daily job deletes addresses nobody has hit for 90 days.
- **Old shop links:** the old site's sitemap numbered its product links 10051–10076 instead of using the article numbers, and Google indexed them. `App\Services\Catalog::legacy()` maps those numbers to their articles.
- **Launch checklist** (`App\Services\LaunchChecklist`, admins only): `GET /v1/admin/launch-checklist` lists what is still missing before the shop takes orders.
  - Most items are checked from the settings and data: legal name, bank details, freight and courier rates, add-on prices, email sending, an admin account with a real email, current certificates, factory numbers, error details hidden (`APP_DEBUG=false`), the daily job running.
  - The rest are ticked by hand with `PUT /v1/admin/launch-checklist/{key}` (`{done}`), stored in the `launch_checklist` setting.

| Folder | What it contains |
|---|---|
| `public/` | `index.php` (the only entry point), `.htaccess`, `uploads/` |
| `src/` | `Core/`, `Controllers/` (`Admin/` for the admin panel), `Middleware/`, `Models/`, `Services/` |
| `routes/api.php` | every route |
| `config/app.php` | settings, read from `.env` |
| `database/migrations/` | numbered SQL files |
| `templates/` | email templates (`email/`) and the PDFs (`pdf/`: proforma and sample invoice, balance invoice, receipt, and `invoice.php` for invoices made by staff) |
| `bin/` | command-line scripts |
| `tests/` | PHPUnit tests |
| `storage/` | logs, cache and private files (`private/payment-slips`, `private/documents`, `private/production`, `private/inquiries`); must be writable and must not be web-accessible |

## Configuration (`.env`)

`.env` holds secrets, so it is never committed. The template is `.env.example`.

- **`APP_ENV`, `APP_DEBUG`, `APP_URL`:** set `APP_DEBUG=false` in production. `APP_BASE_PATH` is only needed when the API lives in a sub-folder.
- **`CLIENT_KEY`:** a long random secret that the website sends with every request. It must equal `API_CLIENT_KEY` in the website's `.env.local`.
- **`WEB_URL` and `REVALIDATE_SECRET`:** where the website is, and the secret for its cache refresh endpoint. The secret must equal the website's `REVALIDATE_SECRET`. `WEB_REVALIDATE=0` turns the calls off (the tests do this).
- **`DB_*`:** the database connection.
- **`MAIL_*`:** email (see below).
- **`LEGACY_*`:** the old website's database and files, used only by the import scripts.

To make a secret: `php -r "echo bin2hex(random_bytes(32));"`

## Email

- **In development,** use `MAIL_DRIVER=log`. Emails are then written to `storage/logs/mail-YYYY-MM-DD.log` instead of being sent (attachments are listed by name and size).
- **For real sending,** use `MAIL_DRIVER=smtp` with `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_ENCRYPTION`.
- **Staff notifications** (inquiries with their file list, new orders and sample orders, payment reports, cancellations, new reviews, the daily summary) go to `MAIL_ADMIN_TO`.
- **Emails to buyers:**
  - accounts and inquiries: inquiry replies, "confirm your email", password reset
  - orders: order placed (proforma invoice attached), payment details received, payment confirmed (receipt attached) or rejected, production updates, on hold, resumed, new ready date, cancelled, ready to ship (balance invoice attached), shipped, delivered
  - sample orders: placed (sample invoice attached, or "we are pricing it"), priced (sample invoice attached), then the same payment and shipping emails in sample wording
  - from the daily job: payment reminders, the automatic cancellation and review requests
  - invoices made by staff (Admin → Invoices): the invoice with its PDF attached and the bank details, sent when staff click "Send by email"
- **Links in emails** point to `WEB_URL`, so set it to the live website address in production.

**On the hosting (cPanel), send through its own mailbox, `info@pkapparel.com`:**
- Shared hosting usually blocks outside mail servers such as Gmail's. Mail sent from your own domain's mailbox also keeps `info@pkapparel.com` as the sender.
- Settings: `MAIL_HOST` and `MAIL_PORT` come from cPanel → Email Accounts → Connect Devices (Secure SSL/TLS settings: usually `mail.pkapparel.com`, port 465). Then `MAIL_ENCRYPTION=ssl`, `MAIL_USERNAME=info@pkapparel.com`, and the mailbox password in `MAIL_PASSWORD`.
- Check with `php bin/send-test-email.php you@gmail.com`. If it says "Not sent", the reason is in `storage/logs/api-<date>.log` ("Email could not be sent").
- When the domain moves to Vercel, `mail.pkapparel.com` (and the MX record) must keep pointing at the hosting server.

**Gmail (only where outside mail servers are allowed):** turn on 2-Step Verification, create an App Password at https://myaccount.google.com/apppasswords, and use `MAIL_HOST=smtp.gmail.com`, port 587, `MAIL_ENCRYPTION=tls`. Gmail sends with the Gmail address as the sender.

Never send a password by chat or email. Until the password is filled in, emails go to the log file and a warning is logged.

## Daily job (cron)

`php bin/daily.php` does the daily order chores:
- reminds buyers whose deposit (or sample payment) has not arrived, 3 and 7 days after the order or after staff sent the price
- cancels orders still unpaid after 30 days, and tells the buyer
- asks buyers for a review 7 days after delivery (bulk orders, once each)
- deletes files uploaded for a quote request or sample order that was never sent (after 24 hours), and missing addresses nobody has hit for 90 days
- records when it ran (`daily_job.last_run_at`), so the admin's launch checklist can show that the cron job works
- emails staff a summary: payments to check, sample orders to price, late orders, orders due within 3 days, reviews to approve, and what the job did (nothing is sent when there is nothing to report)

Run it once a day with a cron job (in cPanel: *Cron Jobs*), using the server's PHP 8.2+ command and the path to this folder, for example:

```
0 2 * * * php /home/<account>/<api folder>/bin/daily.php
```

The time is in the server's time zone: 02:00 UTC is 07:00 in Lahore. Running it again on the same day sends nothing twice. It prints one line, such as `reminders sent: 0, orders cancelled: 0, review requests: 1, unsent uploads deleted: 0, staff summary: sent`.

## Uploaded files

**Where they live:** images uploaded in the admin and imported photos are stored in `public/uploads`:
- `blog/`, `pages/`
- `products/`
- `site/factory/`, `site/certificates/`

The database stores relative paths such as `uploads/products/2026/10/….jpg`.

**How uploads are processed** (`App\Services\ImageStore`):
- Each upload is checked to be a real image (at most 10 MB and 50 megapixels).
- It is re-encoded, which removes hidden data and photo metadata.
- It is turned upright and scaled to at most 2400 px. Photos are saved as JPEG; images with transparency are saved as PNG.

`public/uploads/.htaccess` stops anything in that folder from running as code. The website serves these files on its own domain by proxying `/uploads/*` to this API.

**Order files are private** (`App\Services\PrivateFiles`), stored in `storage/private`, never in `public/uploads`:
- `payment-slips/`: transfer slips; only staff can download them.
- `documents/`: files staff attach to an order; the buyer can download the ones shared with them.
- `production/`: production photos, each with a small preview copy; staff and the buyer of that order can see them.
- `inquiries/`: files attached to quote requests (staff only), and the design files of custom samples (which become documents of the sample order).

Photos are re-encoded like other uploads; PDFs are checked by their signature, and Excel and Word files by their content (no macros). The limit is 4 MB, because the website's host accepts at most 4.5 MB per request. The website streams these files through its own routes, checking the login.

## Local XAMPP setup

Changes made on 2026-10-15. Each changed file has a backup next to it with the suffix `.bak-pkapparel`.

- `D:\xampp\php\php.ini`: enabled the `gd`, `intl`, `sodium` and `zip` extensions.
- `D:\xampp\apache\conf\extra\httpd-vhosts.conf`: added `Listen 8080` and a vhost for `D:/pkapparel/api/public` (local requests only).
- User PATH: added `D:\xampp\php` so `php` and `composer` work in new terminals.
- MariaDB:
  - created the database `pkapparel` and its user `pkapparel`
  - gave that user read-only access to the old site's database (`pkappar2_wholesale_2166718`) for the imports
