<?php

if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(404);
    exit;
}

$config = [
    // From Brevo: SMTP & API → API keys. The sender address must be verified in Brevo.
    'brevo_api_key' => '',
    'sender_email' => '',
    'sender_name' => 'ClikEssence',
    // Admin inbox. Each new waitlist role sends one notice here.
    'to_email' => '',
    'to_name' => 'ClikEssence',

    // The waitlist and submission throttling use MySQL.
    'db_driver' => 'mysql',
    'mysql' => [
        'host' => 'localhost',
        'port' => 3306,
        'database' => '',
        'username' => '',
        'password' => '',
    ],
    // Set a password hash created with PHP password_hash() before opening /admin/.
    'admin_username' => 'admin',
    'admin_password_hash' => '',
    'admin_require_https' => true,
    // Enable only when a trusted reverse proxy sets X-Forwarded-Proto itself.
    'admin_trust_proxy_https' => false,
];

$localConfigPath = __DIR__.DIRECTORY_SEPARATOR.'config.local.php';
if (is_file($localConfigPath)) {
    $localConfig = require $localConfigPath;
    if (! is_array($localConfig)) {
        throw new UnexpectedValueException('config.local.php must return an array.');
    }
    $config = array_replace_recursive($config, $localConfig);
}

return $config;
