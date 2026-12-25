# ClikEssence Coming Soon

This independently deployed site stores waitlist submissions and admin accounts in MySQL. `config.php` is tracked and contains safe defaults. Only server-specific values go in the untracked `config.local.php` beside it.

## Set up MySQL

1. Create or select the database in phpMyAdmin.
2. Import [`database/schema.sql`](database/schema.sql) using phpMyAdmin's **Import** tab.
3. Add the connection details to `config.local.php`.

The schema uses `CREATE TABLE IF NOT EXISTS`. Importing it again will not delete signup records or change existing table definitions. The file creates the waitlist, rate-limit, admin login-limit, and migration-tracking tables.

If you have PHP CLI access, `php setup_mysql.php` installs the same schema from that file.

## Create the first admin account

Create `config.local.php` with your values:

```php
<?php

return [
    'brevo_api_key' => 'your-brevo-api-key',
    'sender_email' => 'verified-sender@example.com',
    'to_email' => 'admin-inbox@example.com',
    'mysql' => [
        'host' => 'your-mysql-host',
        'port' => 3306,
        'database' => 'your-database-name',
        'username' => 'your-database-user',
        'password' => 'your-database-password',
    ],
    // Set true only when a trusted proxy replaces X-Forwarded-Proto.
    'admin_trust_proxy_https' => false,
];
```

There is no demo or default admin account. After importing the schema and configuring the database, run this once from PHP CLI:

```sh
php create_admin.php
```

The command prompts for the first admin email and password, then refuses to create another account if one already exists. Sign in at `/admin/` with that email and password. From **Admin profile**, update either credential; the current password is required and other signed-in sessions are revoked.

If the server does not provide PHP CLI, run `php make_admin_hash.php` on your computer and insert the printed hash through phpMyAdmin:

```sql
INSERT INTO waitlist_admins (email, password_hash, credential_version, created_at, updated_at)
VALUES ('you@example.com', 'PASTE_THE_GENERATED_HASH', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP());
```

Do not paste a real password or password hash into a tracked file. The sign-in page is `/admin/`. The panel has Creator, Business and All tabs, search, pagination, and CSV/PDF exports. Login is limited to five failed attempts per IP in 15 minutes. A signed-in session expires after four hours.

Admin sign-in requires HTTPS outside a local loopback connection. Set `admin_trust_proxy_https` to `true` only if your trusted hosting proxy replaces `X-Forwarded-Proto`.

## Admin-triggered schema updates

After a successful admin login, the admin page checks `database/migrations/` and runs pending migration files in filename order. Successful migration IDs are recorded in `schema_migrations`, so they run once. If an update fails, the admin page stops loading waitlist data, records the failure where possible, writes a server error-log entry, and retries the migration on a later admin request.

Add future changes as a new file such as `database/migrations/2026_11_17_0001_add_signup_source.php`. Each file returns a callable receiving the PDO connection; see `database/migrations/README.md`. Make migrations safe to retry and do not edit or rename one after deploying it. Update `database/schema.sql` too so new installs receive the latest baseline.

The public signup page does not run schema changes. A database must have the baseline tables imported before signups or admin login can use it. The migration runner is an update mechanism for an already initialized database.

The MySQL account used by the PHP app needs normal data access. The phpMyAdmin account used for the first schema import can be separate. The application account also needs table creation/alter permissions when a new migration is pending.

## Import an existing SQLite waitlist

If this project has `storage/waitlist.sqlite`, configure MySQL and import `database/schema.sql` first, then run:

```sh
php migrate_waitlist_to_mysql.php
```

The import keeps the SQLite source untouched and skips records already present in MySQL. It prints counts only. The live site reads and writes MySQL only.

## Email configuration

Brevo values can also be placed in `config.local.php`. Leave them blank to store waitlist signups without sending email, or configure the API key, sender, and recipient to enable notifications.

`config.local.php` is excluded by `.gitignore` and blocked from direct web access. Keep it on the server and out of the public repository.
