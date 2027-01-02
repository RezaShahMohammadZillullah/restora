# Waiter App, Table Management and Order History

The waiter workspace is available at `/waiter.html` after deployment. It uses the restaurant's mapped host to resolve the tenant and requires an active user account with the `waiter`, `owner`, or `manager` role.

## Table setup

1. Sign in as an owner or manager.
2. Use **Table management** to add each dine-in table and its seat capacity.
3. Waiters see active tables in the order form. Tables with active orders are shown as occupied and cannot be selected for a new table order.
4. An occupied table cannot be renamed or deactivated until its active order is completed. Historical orders retain the original table label.
5. Deactivation is soft: old orders and audit history are retained.

## Waiter workflow

- Select a table or choose Takeaway.
- Add menu items, quantities and special instructions.
- Submit the order; the server calculates prices and sends the ticket to the Kitchen Display.
- The active order list is scoped to the signed-in waiter. Owners and managers can see all restaurant orders.
- Use Refresh to update order status and table occupancy; the History view shows served and cancelled orders.

## API routes

- `GET /api/tables` — tenant-scoped table list with active-order occupancy.
- `POST /api/tables` — owner/manager creates a table.
- `POST /api/table-update` — owner/manager renames or changes capacity.
- `POST /api/table-deactivate` — owner/manager deactivates an unoccupied table.
- `GET /api/waiter-orders?view=active|history` — own orders for waiters; all restaurant orders for owners/managers.

All write routes require the session CSRF token. Table queries are tenant-scoped; waiter dine-in orders must reference an active table in the same restaurant.

## Existing installation migration

Before deploying this feature to an existing database, take a verified database backup, then apply:

`database/migrations/2027_01_02_restaurant_tables.sql`

Fresh installations receive the table registry from `database/schema.sql`. Do not apply the migration twice; it is intended for installations that do not yet have `restaurant_tables`.

## Current limitations

- Table occupancy is based on orders in new, accepted, preparing or ready states. It clears when the kitchen marks an order served or the order is cancelled.
- Waiters can review their own orders but cannot edit, void or merge an existing order yet.
- Order status and occupancy refresh when the user presses Refresh or after submitting an order; realtime push updates are not included.

## Editing and voiding orders

- On the Waiter App, an unpaid order in `new` or `accepted` status can have items added, quantities changed, items removed (provided at least one item remains), or instructions updated.
- Each edit is re-priced from the restaurant's current available menu price and recalculates the order total on the server. The change is recorded in the audit log.
- A waiter can void only their own order while it is still `new`. Managers/owners can void active unpaid orders. Orders with any recorded payment cannot be voided; use the separate refund process.
- Orders already being prepared, ready, served, or paid are locked against waiter edits to prevent kitchen/billing disagreement.

## Offline waiter order queue

- If the waiter loses connectivity while preparing an order, the order payload and UUID idempotency key are saved in browser local storage for that browser, restaurant host, and signed-in user.
- When connectivity returns, the app automatically retries the same request with the same idempotency key. This prevents a retry from creating a second order if the server accepted the first request but the response was lost.
- The waiter can also press Retry. The saved order survives a page refresh on the same browser profile.
- This is an online-reconnect queue, not a full offline POS: menu browsing and order editing still require a working app session, and background sync while the browser is fully closed is not guaranteed. Clear browser storage only after confirming there are no pending orders.
