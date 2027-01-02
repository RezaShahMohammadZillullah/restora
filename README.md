# Restora — Restaurant Operations SaaS

PHP/MySQL multi-tenant restaurant operations platform, designed for dedicated cPanel subdomains.

## Current branch status
The foundation branch includes a central Master Server administrator, restaurant tenant provisioning and suspension, owner/staff authentication and account management, menu category/item management, tenant-scoped POS and payment APIs, waiter ordering and table management, kitchen workflow, inventory tracking, QR/customer display, owner reports, a first-run cPanel installer, and CI integration tests. It is still a pre-release build: full browser end-to-end acceptance, payment-provider integration/reconciliation, security review, and a hosted cPanel restore rehearsal are not yet certified.

## Architecture
- One central PHP application and MySQL database.
- Each restaurant is a tenant, resolved by an exact active host mapping.
- Tenant-owned operational records carry restaurant_id; composite foreign keys add tenant-isolation protection.
- The application root and private config/storage must be outside public_html; only public/ is the subdomain document root.

## cPanel first installation
See [cpanel/INSTALL.txt](cpanel/INSTALL.txt). The first-run installer at /install.php creates the schema, first restaurant, exact subdomain mapping, owner account, and private configuration. It refuses a non-empty database and deletes itself after successful setup.

## Backup and rollback
See [cpanel/RESTORE.txt](cpanel/RESTORE.txt). Before every release, preserve a full application-root archive and a matching phpMyAdmin SQL export. Restore both matching snapshots together. The documented manual cPanel rollback is not yet a certified hosted restore rehearsal; do not use this branch for a live paying restaurant until release gates pass.

## Local setup
1. Create a MySQL database and user.
2. Copy app/config.example.php to a private config.php outside the web root.
3. Set credentials and an absolute private storage path.
4. Import database/schema.sql, then database/tenant-integrity.sql.
5. Point the web root to public/. Set RESTORA_CONFIG if the private config is not at ../private/config.php.

Never commit production secrets or put them in the public directory.

## Security baseline
Prepared statements, exact tenant host mapping, secure sessions, CSRF protection, role authorization, audit logging, tenant-isolation tests and tested backup/restore are mandatory release requirements.

Proprietary — all rights reserved unless a separate license is added.
