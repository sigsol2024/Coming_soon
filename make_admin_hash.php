<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function make_admin_hash_input(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $value = fgets(STDIN);

    return is_string($value) ? rtrim($value, "\r\n") : '';
}

$password = make_admin_hash_input('Admin password: ');
$confirmation = make_admin_hash_input('Confirm password: ');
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
