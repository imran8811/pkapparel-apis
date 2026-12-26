-- The accessories of a quotation style, one by one (owner request 2026-12-25): brand label, care label, hang tag, printed
-- poly bag, carton box, stickers, zipper… Each has a name and its cost per piece in paisa; a carton box has the price of
-- one carton and the pieces in it, and costs price ÷ pieces per piece. All are optional.
-- accessories_cents stays the total per piece, so the prices are worked out as before.
-- A JSON list: [{"name": "Brand label", "cents": 800, "carton_cents": null, "carton_pieces": null},
-- {"name": "Carton box", "cents": 600, "carton_cents": 30000, "carton_pieces": 50}]. NULL when the style has only the
-- total, as every existing style.
-- Safe to import again: it runs only when it is still needed.

SET @step := (SELECT IF(COUNT(*) = 0, 'ALTER TABLE quotation_styles ADD COLUMN accessories JSON NULL AFTER accessories_cents', 'DO 0')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotation_styles' AND COLUMN_NAME = 'accessories');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;
