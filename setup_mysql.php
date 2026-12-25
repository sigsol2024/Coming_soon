<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__.'/lib/waitlist.php';

try {
    $config = require __DIR__.'/config.php';
    $store = waitlist_open($config);
    waitlist_create_schema($store->pdo);
    fwrite(STDOUT, "MySQL waitlist tables are ready.\n");
} catch (Throwable) {
    fwrite(STDERR, "Could not set up MySQL. Check config.local.php and database permissions.\n");
    exit(1);
}
