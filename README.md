# Hinlo Laundry Hub

Hinlo Laundry Hub is a single-shop laundry management system with Administrator, Staff, and Customer workflows. Customer drop-off bookings use active service rates, store price snapshots, and capture a preferred pick-up date and time window for Staff confirmation.

## Requirements

- XAMPP with Apache and PHP 8.1 or newer
- Verified target engine: MariaDB 10.11.16 (XAMPP). Compatibility with other database engines has not been verified.
- phpMyAdmin
- Bootstrap 5 for planned public UI assets

## Installation

1. Place this project in `C:\xampp\htdocs\HinloLaundryHub` or configure Apache to serve the `public` directory.
2. Start Apache and MySQL through the XAMPP Control Panel.
3. Open `http://localhost/phpmyadmin`.
4. For local installs, import `database/hinlo_laundry_hub_db.sql` using the phpMyAdmin Import tab. It creates the `hinlo_laundry_hub_db` database, does not drop tables, and inserts missing initial reference rows; it is not a migration for a database with an older table layout. For InfinityFree, use the provider-selected database and the separate export described below.
   - For a database imported before the Customer package booking fields were added, back up the database and apply `database/migrations/001_customer_package_bookings.sql` once. Do not run that one-time migration against a database created from the current schema.
   - For a database imported before the Walk-in preferred-pickup-date and order-linked notification fields were added, back up the database and apply `database/migrations/003_walk_in_pickup_and_notification_links.sql` once. Existing orders remain valid with a NULL preferred-pickup date, and existing unrelated notifications remain valid with a NULL order link.
   - For a database imported before booking fragrance-name snapshots were added, back up the database and apply `database/migrations/004_booking_item_fragrance_snapshot.sql` once. Existing booking selections are backfilled from their linked fragrance where available.
   - For a database imported before service-specific order processing states were added, back up the database and apply `database/migrations/005_service_specific_order_statuses.sql` once. It adds Dry Cleaning and Comforter Cleaning to the order and status-history enums without changing existing records.
   - For databases created before customer email verification and secure password recovery, back up the database and apply `database/migrations/006_customer_authentication.sql` once.
   - For databases created before preferred pick-up time windows were added, back up the database and apply `database/migrations/007_preferred_pickup_windows.sql` once. Existing booking and order pickup-window references remain NULL until new schedules are selected.
5. Copy `.env.example` to `.env` in the project root and fill in the values, or set variables in the Apache/PHP process environment. The shared environment loader reads the database and mail settings from `.env`; process environment values take precedence. Do not commit the filled `.env`.
6. Set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` to the values supplied by the database host, either in `.env` or the Apache/PHP environment. The `.env.example` database defaults are for local development.
7. Configure `APP_BASE_URL` to the public site origin (for example `https://laundry.example.com`, without credentials), `SMTP_HOST`, `SMTP_PORT` (usually 587 for STARTTLS or 465 for implicit TLS), `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_ENCRYPTION` (`tls` or `ssl`), `SMTP_FROM_EMAIL` (a sender authorized by the SMTP provider), and `SMTP_FROM_NAME`. The SMTP account must permit authenticated sending with `AUTH LOGIN`, the server must allow outbound connections from PHP, and the sender must be authorized by the provider. Keep SMTP credentials secret.
8. Never put `.env` or `app/config/database.php` in the source `public` directory. The InfinityFree layout below places them within `htdocs` only with direct HTTP access denied by `.htaccess`.

### InfinityFree database import

For InfinityFree, select the database assigned by the host in phpMyAdmin and import `database/hinlo_laundry_hub_db_infinityfree.sql`; it does not attempt `CREATE DATABASE`, `USE`, or trigger creation. The local/original export retains its trigger definitions. Booking creation and cancellation update slot counters transactionally in PHP; they verify whether a legacy trigger already changed the counter so it is never counted twice. The app has no booking-delete action; deleting bookings directly in SQL is unsupported.

### InfinityFree file deployment

Upload the contents of `public/` to `htdocs/`, then place `app/` and `storage/` inside `htdocs/` alongside `index.php`. Put `.env` at the `htdocs/` root and do not upload `database/`, backups, or Git files. The application bootstrap resolves either the local project-root layout or this htdocs layout. The root, `app/`, and `storage/` `.htaccess` files deny direct HTTP access to environment settings, private PHP code, and storage data; verify the host returns HTTP 403 for those paths after upload. The app uses domain-root URLs, so deploy it at the domain root rather than under a URL subdirectory.

## Database Import

The local/original SQL script creates `hinlo_laundry_hub_db`, selects it, and creates all Phase 1 tables. The InfinityFree variant creates the same tables in the database selected in phpMyAdmin:

- `users`
- `authentication_tokens`
- `login_attempts`
- `customer_profiles`
- `staff_profiles`
- `laundry_categories`
- `services`
- `service_prices`
- `fragrances`
- `booking_slot_types`
- `booking_slots`
- `bookings`
- `booking_items`
- `laundry_orders`
- `order_items`
- `order_status_history`
- `payments`
- `notifications`
- `activity_logs`
- `system_settings`

No user accounts are created. Initial reference data is provided for laundry categories, services, and their prices. No fragrance rows are seeded.

The four daily drop-off slots are 08:00–10:00, 10:00–12:00, 13:00–15:00, and 15:00–17:00. The import creates capacity rows for today and the following six calendar days, with a maximum of five bookings per slot. `BookingSlotAvailability::ensureNextSevenDays(Database::connection())` creates any missing slot rows for the rolling seven calendar days and can safely be called repeatedly. Pending and Confirmed bookings consume capacity, while Cancelled and Completed bookings release it. The application does not delete or move bookings; cancel them instead.

The original export includes five triggers: booking insert/update capacity and counter logic, booking-delete prevention, and service-price scope normalization. The InfinityFree export omits them because that host denies trigger creation. For supported application workflows, booking creation and cancellation lock the slot row and conditionally update `reserved_count` in the same transaction; confirmation preserves the reservation. The PHP paths also recognize a legacy trigger's counter change, preventing a double update. `AdminCatalogManagement` explicitly normalizes `category_scope_id` when adding or updating prices. The application has no booking-delete or slot-move workflow, so those trigger behaviors have no PHP operation to replace; direct SQL deletion or moving bookings is unsupported.

Both exports retain the schema's CHECK constraints, including the slot-capacity constraint. Compatibility and enforcement depend on the target MySQL/MariaDB version; verify the provider's engine supports and enforces these constraints before deployment rather than removing them. Booking requests must remain transactional so failures roll back the booking, counter, and related records together.

The seeded prices are PHP amounts: Wash-Dry-Fold ₱60/kg, Dry Cleaning ₱150/item, Ironing ₱40/kg, and Comforter Cleaning ₱200/item. The Customer package picker maps the existing Wash-Dry-Fold service to Wash, Dry & Fold and keeps Dry Cleaning and Comforter Cleaning as separate per-item services. To enable the other packages, add active PerKilogram services named `Wash Only`, `Wash & Dry`, `Wash, Dry, Fold & Iron`, and `Dry Only`, then configure a general active price for each through the existing catalog/pricing tools. The Customer picker does not offer unpriced or inactive options. The standalone Ironing catalog entry is retained for Admin/Staff use, but is not presented as a Customer package. No combination price is inferred from Wash-Dry-Fold or Ironing. `service_prices.effective_from` records each price version's start. For a transaction time, use the latest effective price at or before that time; a new effective start supersedes the prior price without rewriting it. Re-importing the seed statements does not overwrite existing catalog or price values.

Staff Order Status derives an order's processing route from its snapshotted order-item service names. Mixed-service orders must pass every applicable service stage before Ready for Pick-Up. An unrecognized or missing service snapshot blocks status changes rather than assuming a regular-laundry route.

## Relationships

- `users` owns optional customer or staff profile records. A customer profile and staff profile reference a user independently.
- `booking_slot_types` defines the four fixed daily intervals. `booking_slots` represents one date/interval, its capacity, and its transactionally maintained active reservation count.
- `bookings.customer_id` references a user and `booking_slot_id` references a date-specific slot; `preferred_pickup_date` and `preferred_pickup_slot_type_id` record the customer's requested pickup date and existing daily time window, pending Staff confirmation. Morning drop-offs may request a same-day afternoon pickup; afternoon drop-offs start the next day. `booking_items.booking_id` belongs to a booking and stores service/price/fragrance references plus immutable name, mode, unit-price, estimate, and fragrance-name snapshots for new customer bookings. Legacy rows remain valid with NULL snapshot fields.
- `laundry_orders.booking_id` optionally links an order to a booking. Orders retain the requested pickup date and time-window reference for customer and staff views. Every order belongs to zero or one customer and may record a staff/administrator creator.
- `order_items.order_id` contains order line items. Service, category, fragrance, and price references are retained where available; historical service/category/fragrance names, pricing mode, unit prices, line totals, and the order total are stored as transaction snapshots.
- `order_status_history.order_id` records status changes and links to the user responsible when available.
- `payments.order_id` records payments, and `recorded_by` identifies the staff or administrator who recorded it.
- `notifications.user_id` assigns notifications to a user.
- `activity_logs.user_id` identifies the user who performed an action when available.
- `system_settings` stores independent shop configuration values.

Restrictive deletion rules protect bookings, orders, status history, and payments. User attribution in financial/audit records becomes NULL rather than erasing those records; catalog foreign keys on order items may become NULL while their snapshot values remain. Notifications may be deleted with their user.

`service_prices` uses a generated non-null category scope in its unique key, so a NULL category cannot bypass uniqueness. Each service/category may have only one price beginning at a given timestamp. Effective price periods are represented by successive start times rather than editable end dates; deactivate a price instead of deleting its history. Categories, services, prices, and fragrances have active flags to support deactivation without removing historical order snapshots.

## PHP Foundation

`app/core/Database.php` creates a reusable PDO connection with exceptions enabled, native prepared statements, and associative fetches.

`app/core/BookingSlotAvailability.php` provides the idempotent rolling-seven-day slot provisioning helper. Call it when preparing booking availability; it uses the database's current date and the unique slot/date key.

`app/core/bootstrap.php` loads the foundation helpers and starts a secure session. Session cookies use HttpOnly and SameSite settings and Secure automatically when HTTPS is active.

`app/helpers/validation.php` provides basic reusable validation guards. `app/helpers/escaping.php` provides HTML output escaping. `app/helpers/csrf.php` creates and verifies CSRF tokens.

`app/middleware/RoleMiddleware.php` reloads the account's role and active status from `users` for protected requests. It does not trust a role supplied by the request or stored in the session.

## Authentication

The centralized login page is available at `http://localhost/authentication/login.php` when Apache serves the project's `public` directory. Users may sign in with their existing username or email and password. Only accounts with `status = 'Active'` can log in. Customer accounts must also have `email_verified_at` set. Successful login redirects to the matching Administrator, Staff, or Customer dashboard.

The three dashboard routes are protected independently. Customer registration, email verification, resend verification, forgot password, reset password, and secure logout are public authentication workflows. Logout is a CSRF-protected POST action and invalidates the session. First Administrator Setup remains one-time-only and is blocked while an active Administrator exists.

Administrators can manage Staff at `/admin/staff.php`. Staff accounts and their required profile rows are created in one transaction. Employee numbers use the `EMP-0001` sequence and are generated under a MariaDB advisory lock. Deactivation changes `users.status` to `Inactive`; reactivation changes it to `Active`. Management actions are recorded in `activity_logs` without passwords or password hashes.

The Staff Dashboard is `/staff/dashboard.php`. Its booking count uses Pending or Confirmed bookings scheduled for the current date; pending bookings and order statuses are counted from their current records; payments are counted by `payments.paid_at` for the current date. Navigation entries for unfinished modules are disabled and marked Coming Soon.

## Security Rules

- Database credentials must remain outside public web access.
- Database queries must use PDO prepared statements.
- Passwords must use `password_hash()` and `password_verify()`.
- Form state must use CSRF validation.
- Dynamic output must use `e()` or equivalent HTML escaping.
- Role checks must use server-side authorization, not hidden UI elements.

## Verification Scope

Phases 3 and 4 do not require database schema changes. The Staff Management implementation does not create sample accounts; state-changing tests against existing accounts should be performed by an Administrator when ready.
