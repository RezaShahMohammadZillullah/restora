# Build and verification plan

## Phase 1 — Foundation
- [x] Dedicated feature branch.
- [x] Private configuration loader and PDO connection.
- [x] Exact-host tenant resolution.
- [ ] PHP lint and schema import on supported MySQL/MariaDB.
- [ ] Automated cross-tenant access rejection tests.

## Phase 2 — Core workflows
- Owner/manager/cashier authentication and role permissions.
- Menu/category management.
- POS order creation, pricing, discount/tax and payment transactions.
- KDS state transitions and polling endpoint.
- Receipt/token print view with browser/hardware tests.

## Phase 3 — Restaurant operations
- QR menu and customer ordering.
- Waiter/table workflow and customer order-status display.
- Inventory stock movements, recipe consumption and purchase tracking.
- Owner dashboard and daily reports.

## Phase 4 — Offline PWA
- IndexedDB-backed local order queue.
- UUID idempotency keys, safe retries and conflict handling.
- Service worker caching and tested update strategy.

## Release gates
No production deployment or ZIP until security review, tenant-isolation tests, schema migration tests, backup/restore tests and end-to-end workflow tests pass. Never use live restaurant data in early tests.
