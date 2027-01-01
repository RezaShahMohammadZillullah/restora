# Restora — Restaurant Operations SaaS

PHP/MySQL multi-tenant restaurant operations platform, designed for cPanel hosting and an offline-capable PWA.

## Current status
Foundation phase only; not production-ready POS. This branch establishes private configuration loading, tenant resolution, a tenant-keyed schema and a health endpoint. Features will be added and tested incrementally.

## Architecture
- One central PHP application and MySQL database.
- Each restaurant is a tenant, resolved by an exact active host mapping.
- Tenant-owned operational records carry restaurant_id.
- Private configuration and storage must live outside the public document root.
- POS, kitchen display, QR ordering, waiter workflow, inventory, owner reports and offline sync are planned modules.

## Local setup
1. Create a MySQL database and user.
2. Copy app/config.example.php to a private config.php outside the web root.
3. Set credentials and an absolute private storage path.
4. Import database/schema.sql.
5. Point the web root to public/.
6. Set RESTORA_CONFIG to the private config file's absolute path.

Never commit production secrets or put them in the public directory.

## cPanel deployment
Use a dedicated subdomain and database/user. Keep existing applications untouched. Point the subdomain document root to public/ and keep private config/storage outside it. Deployment and backup/restore procedures are release gates and will be added after browser-based workflows are implemented and tested.

## Security baseline
Prepared statements, exact tenant host mapping, secure sessions, CSRF protection, role authorization, audit logging, tenant-isolation tests and tested backup/restore are mandatory release requirements.

Proprietary — all rights reserved unless a separate license is added.
