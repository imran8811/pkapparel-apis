-- Wholesale shop departments and categories (owner request 2026-11-23): staff add, rename, reorder and delete them in
-- Admin → Shop categories, as they do for the stock (0032). Until now they were fixed in the code (App\Models\ProductTypes):
-- the departments Men and Women, and nine categories.
--
-- A department's slug is kept in products.segment and is its page's address (/wholesale-shop/men). A category's slug is
-- kept in products.product_type (/wholesale-shop/men/jeans-pant). Slugs never change once made; names can.
-- `possessive` is the department's name in titles: "Men's" in "Men's jeans pants".
-- `kind` is the kind of garment whose details (specs) and sizes the category's styles have: one of
-- App\Models\ProductTypes::KINDS. Each of the nine categories so far is its own kind; a new one borrows one (e.g. cargo
-- shorts have the details of jeans shorts).
--
-- A category is sold in a department when the department has a page for it: a row of `categories` (the page texts of
-- Admin → Category texts) with the department as segment and the category as product_type. Those rows exist already
-- for every category each department sells (cargo trousers and chino pants for men only, denim skirts for women only).
-- The foreign keys stop a department or category with styles from being deleted.
--
-- Safe to import again: the tables, rows and keys are only added when they are missing.

CREATE TABLE IF NOT EXISTS shop_departments (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug       VARCHAR(20)  NOT NULL,
    name       VARCHAR(60)  NOT NULL,
    possessive VARCHAR(60)  NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY shop_departments_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shop_categories (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug       VARCHAR(40)  NOT NULL,
    name       VARCHAR(60)  NOT NULL,
    kind       VARCHAR(40)  NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY shop_categories_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO shop_departments (slug, name, possessive, sort_order) VALUES
('men', 'Men', 'Men''s', 10),
('women', 'Women', 'Women''s', 20)
ON DUPLICATE KEY UPDATE slug = slug;

-- In the order of the website's menus until now: denim and twill, then the knit tops.
INSERT INTO shop_categories (slug, name, kind, sort_order) VALUES
('jeans-pant', 'Jeans pants', 'jeans-pant', 10),
('denim-jacket', 'Denim jackets', 'denim-jacket', 20),
('jeans-short', 'Jeans shorts', 'jeans-short', 30),
('cargo-trouser', 'Cargo trousers', 'cargo-trouser', 40),
('chino-pant', 'Chino pants', 'chino-pant', 50),
('denim-skirt', 'Denim skirts', 'denim-skirt', 60),
('t-shirt', 'T-shirts', 't-shirt', 70),
('hoodie', 'Hoodies', 'hoodie', 80),
('polo-shirt', 'Polo shirts', 'polo-shirt', 90)
ON DUPLICATE KEY UPDATE slug = slug;

-- Any other department or category a style has (none is expected), so the foreign keys below can be added.
INSERT INTO shop_departments (slug, name, possessive, sort_order)
SELECT DISTINCT p.segment, CONCAT(UPPER(LEFT(p.segment, 1)), SUBSTRING(p.segment, 2)), CONCAT(UPPER(LEFT(p.segment, 1)), SUBSTRING(p.segment, 2), '''s'), 100
FROM products p
WHERE NOT EXISTS (SELECT 1 FROM shop_departments d WHERE d.slug = p.segment);

INSERT INTO shop_categories (slug, name, kind, sort_order)
SELECT DISTINCT p.product_type, CONCAT(UPPER(LEFT(REPLACE(p.product_type, '-', ' '), 1)), SUBSTRING(REPLACE(p.product_type, '-', ' '), 2)), p.product_type, 100
FROM products p
WHERE NOT EXISTS (SELECT 1 FROM shop_categories c WHERE c.slug = p.product_type);

SET @step := (SELECT IF(COUNT(*) = 0, 'ALTER TABLE products ADD CONSTRAINT products_department FOREIGN KEY (segment) REFERENCES shop_departments (slug)', 'DO 0')
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND CONSTRAINT_NAME = 'products_department' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;

SET @step := (SELECT IF(COUNT(*) = 0, 'ALTER TABLE products ADD CONSTRAINT products_category FOREIGN KEY (product_type) REFERENCES shop_categories (slug)', 'DO 0')
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND CONSTRAINT_NAME = 'products_category' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;
