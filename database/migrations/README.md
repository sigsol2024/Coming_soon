# Database migrations

Add future database changes as a new PHP file named:

```text
YYYY_MM_DD_NNNN_short_description.php
```

Each file must return a callable that accepts the PDO connection:

```php
<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec('ALTER TABLE waitlist ADD COLUMN example_field VARCHAR(40) NULL');
};
```

The signed-in admin page runs pending files in filename order. Successful migration IDs are recorded in `schema_migrations` and are not run again. Failed migrations are logged and retried on a later admin request, so write each migration to be safe to retry. Do not edit or rename a migration after it has been deployed.

The `database/` directory is blocked from direct web access. The SQL baseline in `../schema.sql` is for a fresh install or phpMyAdmin import; use a new migration file to update an existing installation.
