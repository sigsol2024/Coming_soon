<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__.'/lib/waitlist.php';

function create_admin_input(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $value = fgets(STDIN);

    return is_string($value) ? rtrim($value, "\r\n") : '';
}

$email = strtolower(trim(create_admin_input('First admin email: ')));
$password = create_admin_input('Admin password (12+ characters): ');
$confirmation = create_admin_input('Confirm password: ');

if (strlen($email) > 160 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Enter a valid email address no longer than 160 bytes.\n");
    exit(1);
}
if (strlen($password) < 12 || strlen($password) > 4096) {
    fwrite(STDERR, "Use a password between 12 and 4096 bytes.\n");
    exit(1);
}
if (! hash_equals($password, $confirmation)) {
    fwrite(STDERR, "The passwords did not match.\n");
    exit(1);
}

try {
    $config = require __DIR__.'/config.php';
    $store = waitlist_open($config);
    waitlist_create_schema($store->pdo);
    $lock = $store->pdo->query("SELECT GET_LOCK('clikessence_waitlist_admin_setup', 10)");
    if ((int) $lock->fetchColumn() !== 1) {
        throw new RuntimeException('Could not acquire the first-admin setup lock.');
    }

    try {
        $count = (int) $store->pdo->query('SELECT COUNT(*) FROM waitlist_admins')->fetchColumn();
        if ($count > 0) {
            fwrite(STDERR, "An admin account already exists. Sign in and update it from Admin profile.\n");
            exit(1);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        if (! is_string($hash)) {
            throw new RuntimeException('Could not hash the admin password.');
        }
        $insert = $store->pdo->prepare(
            'INSERT INTO waitlist_admins (email, password_hash, credential_version, created_at, updated_at)
             VALUES (?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
        );
        $insert->execute([$email, $hash]);
        fwrite(STDOUT, "First admin account created. Sign in at /admin/.\n");
    } finally {
        $store->pdo->query("SELECT RELEASE_LOCK('clikessence_waitlist_admin_setup')");
    }
} catch (Throwable) {
    fwrite(STDERR, "Could not create the first admin. Check config.local.php, MySQL access, and the selected database.\n");
    exit(1);
}
