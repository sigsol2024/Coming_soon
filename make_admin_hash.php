<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (! function_exists('readline')) {
    fwrite(STDERR, "The PHP readline extension is required to create a password hash interactively.\n");
    exit(1);
}

$password = readline('Admin password: ');
$confirmation = readline('Confirm password: ');
if (! is_string($password) || strlen($password) < 12 || strlen($password) > 4096) {
    fwrite(STDERR, "Use a password between 12 and 4096 bytes.\n");
    exit(1);
}
if (! is_string($confirmation) || ! hash_equals($password, $confirmation)) {
    fwrite(STDERR, "The passwords did not match.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
if (! is_string($hash)) {
    fwrite(STDERR, "PHP could not create the password hash.\n");
    exit(1);
}

fwrite(STDOUT, $hash."\n");
