# Build and verification plan

## Phase 1 — Foundation
- [x] Dedicated feature branch.
- [x] Private configuration loader and PDO connection.
- [x] Exact-host tenant resolution.
- [x] PHP lint and fresh schema import on MySQL 8.0 in CI.
- [x] Automated cross-tenant access rejection tests.

## Phase 2 — Core workflows
- [x] Owner/manager/cashier/waiter/kitchen authentication and role permissions.
- [x] Owner/manager staff account creation and activation/deactivation with role boundaries.
- [x] Menu/category management for owner and manager.
- [x] POS order creation, server-side menu pricing, discount/tax totals and idempotent payment transactions.
- [x] KDS state transitions and polling endpoint.
- [ ] Browser/hardware-tested receipt and token printing.

## Phase 3 — Restaurant operations
- [x] QR menu and customer ordering.
- [x] Waiter/table workflow and customer order-status display.
- [x] Inventory stock movements and low-stock tracking.
- [x] Owner dashboard and daily reports.
- [x] Central Master Server: platform admin login, restaurant onboarding, subdomain mapping, suspend/reactivate.

## Phase 4 — Offline PWA
- [ ] IndexedDB-backed local order queue.
- [x] Waiter localStorage queue with UUID idempotency keys and safe retry.
- [ ] Background sync and closed-browser delivery guarantees.
- [ ] Service worker caching and tested update strategy.

## Verification completed in CI
- PHP lint, MySQL 8.0 schema import, tenant-isolation constraints.
- HTTP POS/Kitchen/QR and waiter/table lifecycle smoke tests.
- Master Server install, admin login, tenant provisioning and suspension over HTTP.
- Database SQL snapshot/restore rehearsal and cPanel file archive rollback rehearsal.
- JavaScript syntax checks and ZIP integrity/content/SHA256 verification.

## Remaining release gates
No production deployment or customer-facing release until a full browser end-to-end test, security review (including login throttling/password recovery), payment reconciliation review, supported-hosting/cPanel install rehearsal, and a complete restore rehearsal on the target hosting account pass. Never use live restaurant data in early tests.
