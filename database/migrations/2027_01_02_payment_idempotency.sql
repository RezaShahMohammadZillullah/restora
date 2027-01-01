-- Payment ledger idempotency for existing installations.
-- Run once after the base schema and tenant-integrity migration.
ALTER TABLE payments
  ADD COLUMN idempotency_key CHAR(36) NULL AFTER reference,
  ADD UNIQUE KEY uq_payments_tenant_idempotency (restaurant_id,idempotency_key);
