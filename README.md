# Gomez Garage Studio

Source for `gomezgarage.eu/studio` — see [ARCHITECTURE.md](ARCHITECTURE.md) for
full design decisions, page structure, schema and payment flow.

## Stack

- Frontend: static HTML/CSS/vanilla JS (no framework, no build step)
- Backend: PHP 8 + MySQL, PHPMailer, Revolut Merchant API

## Local / server setup

1. **Dependencies**
   ```bash
   composer install
   ```

2. **Config**
   ```bash
   cp config.example.php config.php
   ```
   Fill in `config.php` with real DB credentials, SMTP credentials, and
   Revolut keys (`REVOLUT_SECRET_KEY`, `REVOLUT_PUBLIC_KEY`,
   `REVOLUT_WEBHOOK_SIGNING_SECRET`). This file is gitignored — never commit it.

3. **Database**
   ```bash
   mysql -u <user> -p <database_name> < database/schema.sql
   ```
   This creates all tables and seeds a default admin user:
   - Username: `admin`
   - Password: `ChangeMe123!`

   **Change this password immediately** after your first login at
   `/admin/login.php` (there's no UI for it yet — update the `password_hash`
   column in `admin_users` directly, e.g. via `password_hash()` in a one-off
   PHP snippet).

4. **Web server**
   Point the document root at this folder so it's served at `/studio/`.
   `.htaccess` files already restrict `/admin/`, `/api/`, `/includes/` and
   `/database/` from direct/unwanted access — make sure `AllowOverride All`
   (or equivalent) is enabled so they're honored.

5. **Revolut webhook**
   In the Revolut Business dashboard, point the order webhook at
   `https://gomezgarage.eu/studio/api/webhook.php`.

## Notes

- For the current seven-product draft catalog, video uploads, SKUs and bilingual SEO,
  use [the November catalog and video release](docs/catalog-release/20261107-products-and-video.md).
  Its SQL resets the draft catalog at the owner's request and runs once. Do not
  re-run the full schema on an existing store.

- A fresh `database/schema.sql` installs the six real catalog listings as drafts.
  Complete photographs, prices, stock and specifications in the admin editor.
  For an existing installation, follow [the catalog release guide](docs/catalog-release/README.md)
  and import only its two migration files; do not re-run the full schema.
- Customer accounts, saved addresses, order timelines and custom-request tracking use
  [the customer accounts migration](database/migrations/20261107_customer_accounts.sql).
  For an existing installation, back up the database and import that migration once
  after pulling the matching code. Git pull does not run the migration.
  If an import stopped partway through, use
  [the recovery migration](database/migrations/20261107_customer_accounts_recovery.sql)
  instead of re-running the original file.
- Product shipping measurements use
  [the shipping package migration](database/migrations/20261112_shipping_package_data.sql).
  Run it once on an existing installation before deploying the matching admin code.
  Measurements are for one fully packed product (outer box and packing material
  included); carrier APIs will provide the shipping quotes. Do not enter shipping
  prices here.
- SmartBill fiscal invoicing is prepared as a disabled-by-default provider. Read
  [the SmartBill deployment guide](docs/SMARTBILL.md), back up the production
  database, and run its dedicated migration before enabling the API flag. Never
  place the SmartBill token in the repository.
- Sameday home/Easybox shipping, live quotes and automatic paid-order AWBs are
  prepared as a disabled-by-default provider. Read
  [the Sameday deployment guide](docs/SAMEDAY.md), import its dedicated
  migration and synchronize the account nomenclatures before enabling it.
  Never place the eAWB password in the repository.
- Eurosender live EU checkout quotes and paid-order shipment booking are
  implemented behind separate, disabled-by-default quote and booking gates.
  Follow [the Eurosender deployment guide](docs/EUROSENDER.md), import its
  additive migration and validate live production rates before enabling it.
  Sandbox and production keys are environment-locked and never belong in Git.
- Apache renders `product.html`, `products.html` and `sitemap.xml` through their PHP
  counterparts. Product copy/metadata and published catalog links are available in
  initial HTML; the sitemap follows published products automatically. Existing product
  ID URLs still work; canonical links use descriptive slugs.

## Service API

The separate, disabled-by-default service API is documented in
[docs/agent-api/README.md](docs/agent-api/README.md), including its OpenAPI 3.1
contract, read-only catalog/order access, draft-only product writes, synthetic tests,
synchronization limits, configuration and deployment/rollback gates. It does not load
the shop credentials or change checkout behavior. Draft writes require a separate
database connection and remain unpublished until reviewed in the admin panel. The
default connection reuses the configured service DB user; a separate writer user is
optional when the hosting setup needs one.

The API reports privacy-minimal product-detail view events after the
`product_views_daily` migration is installed. Counts are aggregate by UTC day and
deduplicated at most once per product per browser tab session; when session storage is
unavailable the event is skipped. They are not unique visitors or conversions, and the
browser stores no visitor identifier.

For exact rolling-window views on the admin Products page and the authenticated agent
API, import `database/migrations/20261122_page_view_events.sql` once after deployment.
It stores only page type, product ID and UTC event time. The Products page and each
product detail are counted at most once per browser tab session. The admin shows both
the last 24 hours and the current UTC day; the API additionally compares the last 24
hours with the preceding 24 hours. The WhatsApp growth comparison starts after two
full days of collection; existing aggregate history is not backfilled.
