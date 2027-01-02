# Authentication and POS API

All restaurant endpoints are tenant-host scoped. The HTTP Host must match an active row in restaurant_domains. Client-supplied tenant identifiers are ignored.

## Master Server
The central administration page is /master.html. Master routes are checked before restaurant tenant resolution and require a platform_admins session:
- GET /api/master-csrf — obtain the session CSRF token.
- POST /api/master-login — platform administrator email/password.
- GET /api/master-me — current platform administrator.
- GET /api/master-restaurants — list tenant workspaces and active user counts.
- POST /api/master-restaurants — create a restaurant, map its exact subdomain and create its first owner. Body: {"name":"Cafe Name","domain":"cafe.example.com","owner_name":"Owner Name","owner_email":"owner@example.com","owner_password":"12-or-more-characters"}.
- POST /api/master-restaurant-status — suspend or reactivate a tenant. Body: {"restaurant_id":1,"status":"suspended"} or {"restaurant_id":1,"status":"active"}.
- POST /api/master-logout — end the platform administrator session.

Master routes do not accept a client-supplied tenant ID for authorization. The platform administrator identity is stored separately from restaurant staff sessions.

## Restaurant session flow
1. GET /api/csrf and retain csrf_token.
2. POST /api/login with JSON email/password and X-CSRF-Token.
3. Store the returned csrf_token in memory and use it in X-CSRF-Token for state-changing requests.
4. GET /api/me to confirm the active session.
5. POST /api/logout with X-CSRF-Token.

Sessions are server-side PHP sessions with HttpOnly, SameSite=Lax cookies and session ID regeneration on login.

## Staff management
Owner/manager only:
- GET /api/staff-admin — list tenant staff accounts.
- POST /api/staff-user — create cashier, waiter or kitchen accounts; only the owner can also create managers. Password minimum 12 characters.
- POST /api/staff-status — activate/disable a staff account. Managers cannot change owner/manager accounts; an administrator cannot disable their own account.
- POST /api/staff-password — reset a staff password. Managers cannot reset owner/manager passwords; owner accounts cannot be reset from staff administration.

## Menu management
Owner/manager only:
- GET /api/menu-admin — list categories and all menu items, including unavailable items.
- POST /api/menu-category — create a category with name and optional sort_order.
- POST /api/menu-item — create or update a menu item (item_id omitted for create); fields: name, category_id, description, price, is_available.
- POST /api/menu-item-availability — toggle whether an item can be ordered. Historical order lines are retained.

## POS
- GET /api/menu — authenticated staff menu.
- GET /api/orders — latest 100 non-cancelled orders.
- POST /api/orders — cashier/waiter/manager/owner can create an order.
  Example body:
  {"order_type":"dine_in","table_label":"T4","idempotency_key":"6f9c82e1-9d8b-4e5f-a51f-84d720f80b2c","items":[{"menu_item_id":12,"quantity":2}]}

The server loads current menu prices from the tenant's own menu rows. Submitted client prices are ignored. A repeated idempotency key returns the existing order.

## Kitchen
- GET /api/kitchen — owner/manager/kitchen ticket list.
- POST /api/kitchen-status with {"order_id":1,"from":"new","status":"accepted"}.
Allowed transitions are new → accepted → preparing → ready → served. Updates use tenant_id and expected current state in the SQL WHERE clause.

## Release caveats
This is an early API slice, not a complete POS/KDS interface. Before production: add login throttling, password reset and account lifecycle, automated browser tests, stricter tax/discount policy, payment reconciliation, kitchen ticket grouping, polling strategy and a complete security review.
