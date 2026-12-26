# ClikEssence Coming Soon

This independently deployed site stores waitlist submissions and admin accounts in MySQL. Its environment configuration is `config.php`, which is intentionally ignored by Git because it contains server credentials.

## Configure the environment

Edit the local `config.php` placeholders for the database host, database name, database user, password, and optional Brevo settings. Copy the completed file to the production server beside `index.php`. Since Git ignores this file, upload it separately during deployment.

The `config.php` file is blocked from direct web access. Do not add it to the repository.

## Set up MySQL

1. Create or select the database in phpMyAdmin.
2. Import [`database/schema.sql`](database/schema.sql) using phpMyAdmin's **Import** tab.
3. Ensure `config.php` contains the credentials for that database.

The schema uses `CREATE TABLE IF NOT EXISTS`. Importing it again will not delete signup records or change existing table definitions. It creates the waitlist, rate-limit, admin login-limit, admin account, and migration-tracking tables.

If you have PHP CLI access, `php setup_mysql.php` installs the same schema from that file.

## First admin sign-in

Importing the schema seeds one temporary admin account only when the admin table is empty. Its first sign-in is forced to the Admin profile page, and the signup list stays locked until the password is replaced. Re-importing the schema will not create another account while any admin row exists.

Temporary login: `admin@clikessence.local`. Use the one-time password provided with the project handoff, then change it immediately. Admin profile also lets you update the email. Changing credentials signs out other admin sessions. Login is limited to five failed attempts per IP in 15 minutes. A signed-in session expires after four hours.

Admin sign-in requires HTTPS outside a local loopback connection. Set `admin_trust_proxy_https` to `true` only if your trusted hosting proxy replaces `X-Forwarded-Proto`.

## Admin-triggered schema updates

After a successful admin login, the admin page checks `database/migrations/` and runs pending migration files in filename order. Successful migration IDs are recorded in `schema_migrations`, so they run once. If an update fails, the admin page stops loading waitlist data, records the failure where possible, writes a server error-log entry, and retries the migration on a later admin request.

Add future changes as a new file such as `database/migrations/2026_11_17_0002_add_signup_source.php`. Each file returns a callable receiving the PDO connection; see `database/migrations/README.md`. Make migrations safe to retry and do not edit or rename one after deploying it. Update `database/schema.sql` too so new installs receive the latest baseline.

The public signup page does not run schema changes. The baseline tables must be imported before signups or admin login can use the database.

## Import an existing SQLite waitlist

If this project has `storage/waitlist.sqlite`, configure MySQL and import `database/schema.sql` first, then run:

```sh
php migrate_waitlist_to_mysql.php
```

The import keeps the SQLite source untouched and skips records already present in MySQL. It prints counts only. The live site reads and writes MySQL only.

## Email configuration

Brevo values can be set in `config.php`. Leave them blank to store waitlist signups without sending email, or configure the API key, sender, and recipient to enable notifications.
