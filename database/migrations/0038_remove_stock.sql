-- The stock module is removed (owner decision 2026-12-01): the stock pages, listings, cart, orders, accounts and settings
-- go, with their tables and columns. Visitors from Pakistan see the website's /retail page instead. Every stock order and
-- stock account was test data, so they are deleted, not kept: every order of kind "stock", every account opened on the
-- stock pages (customers.channel "stock") and every other order of those accounts (an account with orders cannot be
-- deleted). Their lines, payments, timeline, shipments, documents and reviews go with them, as do the accounts'
-- addresses, carts and email links. Invoices and quotations made out to those accounts stay, without the link.
--
-- Order: deploy the new website, then upload the new API files, then import this. The old API still saves
-- customers.channel when someone signs up.
--
-- Before importing it, run the preview below in phpMyAdmin's SQL tab (copy the query between the two "preview" lines): it
-- lists the orders and accounts this deletes and the private files of those orders, and changes nothing. After importing
-- it, delete those files (under storage/private/) and the folder public/uploads/stock (the listings' photos).
--
-- Safe to import again: each step runs only when it is still needed. Migrations 0026 to 0033 stay as they are: a new
-- database still runs them in order, and this one then removes what they made.

/* ---------- preview: copy from the next line ----------
SELECT 'order' AS what, CONCAT(o.order_no, ' (', o.kind, ', ', c.email, ')') AS detail
FROM orders o JOIN customers c ON c.id = o.customer_id
WHERE o.kind = 'stock' OR c.channel = 'stock'
UNION ALL
SELECT 'account', c.email FROM customers c WHERE c.channel = 'stock'
UNION ALL
SELECT 'file', CONCAT('storage/private/', p.slip_path)
FROM order_payments p JOIN orders o ON o.id = p.order_id JOIN customers c ON c.id = o.customer_id
WHERE (o.kind = 'stock' OR c.channel = 'stock') AND p.slip_path IS NOT NULL
UNION ALL
SELECT 'file', CONCAT('storage/private/', d.path)
FROM order_documents d JOIN orders o ON o.id = d.order_id JOIN customers c ON c.id = o.customer_id
WHERE o.kind = 'stock' OR c.channel = 'stock'
UNION ALL
SELECT 'file', CONCAT('storage/private/', f.path)
FROM order_photos f JOIN orders o ON o.id = f.order_id JOIN customers c ON c.id = o.customer_id
WHERE o.kind = 'stock' OR c.channel = 'stock'
UNION ALL
SELECT 'file', CONCAT('storage/private/', f.preview_path)
FROM order_photos f JOIN orders o ON o.id = f.order_id JOIN customers c ON c.id = o.customer_id
WHERE o.kind = 'stock' OR c.channel = 'stock'
UNION ALL
SELECT 'stock listings', COUNT(*) FROM stock_styles;
---------- preview: copy up to the line above ---------- */

-- The stock accounts' logins (auth_tokens has no foreign key to customers).
SET @step := (SELECT IF(COUNT(*) = 1, 'DELETE FROM auth_tokens WHERE user_type = ''customer'' AND user_id IN (SELECT id FROM customers WHERE channel = ''stock'')', 'DO 0')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'channel');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;

-- Every order of the stock accounts, then every other stock order.
SET @step := (SELECT IF(COUNT(*) = 1, 'DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE channel = ''stock'')', 'DO 0')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'channel');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;

DELETE FROM orders WHERE kind = 'stock';

-- The stock accounts, with their addresses, carts and email links.
SET @step := (SELECT IF(COUNT(*) = 1, 'DELETE FROM customers WHERE channel = ''stock''', 'DO 0')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'channel');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;

-- Order lines: the stock color and the number of sets. The foreign key goes first; its index goes with the column.
SET @step := (SELECT IF(COUNT(*) = 1, 'ALTER TABLE order_lines DROP FOREIGN KEY order_lines_stock_color', 'DO 0')
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'order_lines' AND CONSTRAINT_NAME = 'order_lines_stock_color' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;

SET @step := (SELECT IF(COUNT(*) = 1, 'ALTER TABLE order_lines DROP COLUMN stock_color_id', 'DO 0')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_lines' AND COLUMN_NAME = 'stock_color_id');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;

SET @step := (SELECT IF(COUNT(*) = 1, 'ALTER TABLE order_lines DROP COLUMN sets', 'DO 0')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_lines' AND COLUMN_NAME = 'sets');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;

-- Accounts: where they were opened, and the city that only stock accounts gave.
SET @step := (SELECT IF(COUNT(*) = 1, 'ALTER TABLE customers DROP COLUMN channel', 'DO 0')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'channel');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;

SET @step := (SELECT IF(COUNT(*) = 1, 'ALTER TABLE customers DROP COLUMN city', 'DO 0')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'city');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;

-- The stock tables, each before the tables it refers to.
DROP TABLE IF EXISTS stock_cart_lines;
DROP TABLE IF EXISTS stock_movements;
DROP TABLE IF EXISTS stock_images;
DROP TABLE IF EXISTS stock_colors;
DROP TABLE IF EXISTS stock_styles;
DROP TABLE IF EXISTS stock_categories;
DROP TABLE IF EXISTS stock_departments;

-- The stock settings, the stock pages' terms and privacy, and redirects from or to the stock pages.
DELETE FROM settings WHERE name IN ('stock', 'stock_payment');

DELETE FROM pages WHERE slug IN ('stock-terms', 'stock-privacy');

DELETE FROM redirects
WHERE from_path = '/stock' OR from_path LIKE '/stock/%'
   OR to_path = '/stock' OR to_path LIKE '/stock/%' OR to_path LIKE '/stock?%';
