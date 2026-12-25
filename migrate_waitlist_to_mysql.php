<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__.'/lib/waitlist.php';

$config = require __DIR__.'/config.php';
$sourcePath = __DIR__.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'waitlist.sqlite';
if (! is_file($sourcePath)) {
    $backupPath = __DIR__.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'waitlist.backup.sqlite';
    if (is_file($backupPath)) {
        $sourcePath = $backupPath;
    }
}
if (! is_file($sourcePath)) {
    fwrite(STDOUT, "No legacy SQLite waitlist was found. Nothing to import.\n");
    exit(0);
}
if (! extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "The PDO SQLite extension is needed only to read the legacy waitlist file.\n");
    exit(1);
}

try {
    $source = new PDO('sqlite:'.$sourcePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $target = waitlist_open($config);
    $entries = $source->query('SELECT role, email, phone, created_at, admin_notified_at, confirmation_sent_at FROM waitlist ORDER BY id')->fetchAll();
    $insert = $target->pdo->prepare(
        'INSERT IGNORE INTO waitlist (role, email, phone, created_at, admin_notified_at, confirmation_sent_at) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $imported = 0;
    $skipped = 0;
    foreach ($entries as $entry) {
        $insert->execute([
            (string) $entry['role'],
            (string) $entry['email'],
            (string) $entry['phone'],
            (string) $entry['created_at'],
            $entry['admin_notified_at'] ?? null,
            $entry['confirmation_sent_at'] ?? null,
        ]);
        if ($insert->rowCount() === 1) {
            $imported++;
        } else {
            $skipped++;
        }
    }
    fwrite(STDOUT, 'Imported '.$imported.' entries. Existing matching entries skipped: '.$skipped.".\n");
    fwrite(STDOUT, "The SQLite file was left untouched.\n");
} catch (Throwable) {
    fwrite(STDERR, "The import could not finish. Check MySQL settings and confirm that the legacy database is readable. No source file was removed.\n");
    exit(1);
}
