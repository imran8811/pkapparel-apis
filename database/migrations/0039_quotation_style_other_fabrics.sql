-- Fabrics for other parts of a quotation style (owner request 2026-12-24): a polo's collar in 2×2 rib, a hoodie's hood,
-- cuffs and waistband in rib… The main (body) fabric keeps its own columns; each other fabric has the part, the fabric's
-- name (printed on the buyer's quotation), a rate per metre, yard or kg and the consumption per piece. Its cost
-- (rate × consumption, to the paisa) is added to the style's cost, like the main fabric's.
-- A JSON list: [{"part": "Collar", "fabric": "Rib 2×2", "rate_cents": 90000, "unit": "kg", "consumption": "0.04",
-- "cost_cents": 3600}]. NULL when the style has none, as every existing style.
-- Safe to import again: it runs only when it is still needed.

SET @step := (SELECT IF(COUNT(*) = 0, 'ALTER TABLE quotation_styles ADD COLUMN other_fabrics JSON NULL AFTER fabric_cost_cents', 'DO 0')
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotation_styles' AND COLUMN_NAME = 'other_fabrics');
PREPARE migration_step FROM @step;
EXECUTE migration_step;
DEALLOCATE PREPARE migration_step;
