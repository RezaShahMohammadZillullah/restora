-- Apply once to an existing Restora database after taking a verified backup.
ALTER TABLE orders
 ADD COLUMN display_key_hash CHAR(64) NULL AFTER idempotency_key,
 ADD UNIQUE KEY uq_order_display_key (restaurant_id, display_key_hash);
