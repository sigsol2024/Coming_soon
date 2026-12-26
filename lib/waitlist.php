<?php

declare(strict_types=1);

if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(404);
    exit;
}

final class WaitlistStore
{
    public function __construct(
        public readonly PDO $pdo,
    ) {
    }
}

final class WaitlistMigrationException extends RuntimeException
{
    public function __construct(
        public readonly string $migrationId,
        Throwable $previous,
    ) {
        parent::__construct('A database migration failed.', 0, $previous);
    }
}

function waitlist_open(array $config): WaitlistStore
{
    $driver = strtolower(trim((string) ($config['db_driver'] ?? 'mysql')));
    $mysql = is_array($config['mysql'] ?? null) ? $config['mysql'] : [];
    $port = (int) ($mysql['port'] ?? 3306);
    $mysqlReady = trim((string) ($mysql['host'] ?? '')) !== ''
        && trim((string) ($mysql['database'] ?? '')) !== ''
        && trim((string) ($mysql['username'] ?? '')) !== ''
        && $port >= 1
        && $port <= 65535;

    if ($driver !== 'mysql' || ! extension_loaded('pdo_mysql') || ! $mysqlReady) {
        throw new RuntimeException('Database is not available.');
    }

    $host = trim((string) $mysql['host']);
    $database = trim((string) $mysql['database']);
    $pdo = new PDO(
        'mysql:host='.$host.';port='.$port.';dbname='.$database.';charset=utf8mb4',
        (string) $mysql['username'],
        (string) ($mysql['password'] ?? ''),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    return new WaitlistStore($pdo);
}

function waitlist_create_schema(PDO $pdo): void
{
    $schemaPath = dirname(__DIR__).DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'schema.sql';
    $schema = @file_get_contents($schemaPath);
    if (! is_string($schema) || trim($schema) === '') {
        throw new RuntimeException('The database schema file is unavailable.');
    }

    foreach (explode(';', $schema) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }
}

function waitlist_run_pending_migrations(PDO $pdo): array
{
    $migrationDirectory = dirname(__DIR__).DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'migrations';
    $files = glob($migrationDirectory.DIRECTORY_SEPARATOR.'*.php') ?: [];
    sort($files, SORT_STRING);
    if ($files === []) {
        return [];
    }

    $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
    $lock->execute(['clikessence_waitlist_migrations']);
    if ((int) $lock->fetchColumn() !== 1) {
        throw new RuntimeException('Could not acquire the database migration lock.');
    }

    $applied = [];
    try {
        $tableCheck = $pdo->prepare(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1'
        );
        $tableCheck->execute(['schema_migrations']);
        if ($tableCheck->fetchColumn() === false) {
            $pdo->exec(
                'CREATE TABLE schema_migrations (
                    migration_id VARCHAR(190) NOT NULL PRIMARY KEY,
                    status VARCHAR(16) NOT NULL,
                    started_at DATETIME NOT NULL,
                    finished_at DATETIME NULL,
                    error_message TEXT NULL,
                    KEY schema_migrations_status (status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        }

        $find = $pdo->prepare('SELECT status FROM schema_migrations WHERE migration_id = ?');
        $begin = $pdo->prepare(
            'INSERT INTO schema_migrations (migration_id, status, started_at, finished_at, error_message)
             VALUES (?, \'running\', UTC_TIMESTAMP(), NULL, NULL)
             ON DUPLICATE KEY UPDATE status = \'running\', started_at = UTC_TIMESTAMP(), finished_at = NULL, error_message = NULL'
        );
        $succeed = $pdo->prepare(
            'UPDATE schema_migrations SET status = \'success\', finished_at = UTC_TIMESTAMP(), error_message = NULL WHERE migration_id = ?'
        );
        $fail = $pdo->prepare(
            'UPDATE schema_migrations SET status = \'failed\', finished_at = UTC_TIMESTAMP(), error_message = ? WHERE migration_id = ?'
        );

        foreach ($files as $file) {
            $filename = basename($file);
            if (preg_match('/^([0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{4}_[a-z0-9_]+)\.php$/', $filename, $matches) !== 1) {
                continue;
            }
            $migrationId = $matches[1];
            $find->execute([$migrationId]);
            if ((string) $find->fetchColumn() === 'success') {
                continue;
            }

            $begin->execute([$migrationId]);
            try {
                $migration = require $file;
                if (! is_callable($migration)) {
                    throw new RuntimeException('Migration '.$migrationId.' must return a callable.');
                }
                $migration($pdo);
                $succeed->execute([$migrationId]);
                $applied[] = $migrationId;
            } catch (Throwable $error) {
                try {
                    $message = get_class($error).': '.$error->getMessage();
                    $fail->execute([substr($message, 0, 4000), $migrationId]);
                } catch (Throwable) {
                    // Preserve the migration failure even if the tracking update also fails.
                }
                error_log('Waitlist database migration '.$migrationId.' failed: '.$error->getMessage());
                throw new WaitlistMigrationException($migrationId, $error);
            }
        }
    } finally {
        try {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute(['clikessence_waitlist_migrations']);
        } catch (Throwable $error) {
            error_log('Could not release the waitlist migration lock: '.$error->getMessage());
        }
    }

    return $applied;
}

function waitlist_rate_limited(WaitlistStore $store, string $ipHash, int $now, int $limit = 5, int $windowSeconds = 3600): bool
{
    $resetBefore = $now - $windowSeconds;
    $statement = $store->pdo->prepare(
        'INSERT INTO waitlist_rate_limits (ip_hash, window_started_at, attempt_count, updated_at)
         VALUES (?, ?, 1, ?)
         ON DUPLICATE KEY UPDATE
            attempt_count = IF(window_started_at <= ?, 1, LEAST(attempt_count + 1, ?)),
            window_started_at = IF(window_started_at <= ?, VALUES(window_started_at), window_started_at),
            updated_at = VALUES(updated_at)'
    );
    $statement->execute([$ipHash, $now, $now, $resetBefore, $limit + 1, $resetBefore]);
    $find = $store->pdo->prepare('SELECT attempt_count FROM waitlist_rate_limits WHERE ip_hash = ?');
    $find->execute([$ipHash]);

    return (int) $find->fetchColumn() > $limit;
}

function waitlist_admin_login_blocked(WaitlistStore $store, string $ipHash, int $now, int $limit = 5, int $windowSeconds = 900): bool
{
    $find = $store->pdo->prepare('SELECT window_started_at, failed_attempt_count FROM waitlist_admin_login_limits WHERE ip_hash = ?');
    $find->execute([$ipHash]);
    $row = $find->fetch();
    if (! is_array($row)) {
        return false;
    }

    return $now - (int) $row['window_started_at'] < $windowSeconds
        && (int) $row['failed_attempt_count'] >= $limit;
}

function waitlist_admin_login_failed(WaitlistStore $store, string $ipHash, int $now, int $limit = 5, int $windowSeconds = 900): void
{
    $resetBefore = $now - $windowSeconds;
    $statement = $store->pdo->prepare(
        'INSERT INTO waitlist_admin_login_limits (ip_hash, window_started_at, failed_attempt_count, updated_at)
         VALUES (?, ?, 1, ?)
         ON DUPLICATE KEY UPDATE
            failed_attempt_count = IF(window_started_at <= ?, 1, LEAST(failed_attempt_count + 1, ?)),
            window_started_at = IF(window_started_at <= ?, VALUES(window_started_at), window_started_at),
            updated_at = VALUES(updated_at)'
    );
    $statement->execute([$ipHash, $now, $now, $resetBefore, $limit, $resetBefore]);
}

function waitlist_admin_login_succeeded(WaitlistStore $store, string $ipHash): void
{
    $statement = $store->pdo->prepare('DELETE FROM waitlist_admin_login_limits WHERE ip_hash = ?');
    $statement->execute([$ipHash]);
}

function waitlist_admin_by_email(WaitlistStore $store, string $email): ?array
{
    $statement = $store->pdo->prepare(
        'SELECT id, email, password_hash, credential_version FROM waitlist_admins WHERE email = ? LIMIT 1'
    );
    $statement->execute([$email]);
    $admin = $statement->fetch();

    return is_array($admin) ? $admin : null;
}

function waitlist_admin_by_id(WaitlistStore $store, int $id): ?array
{
    $statement = $store->pdo->prepare(
        'SELECT id, email, password_hash, credential_version, must_change_password FROM waitlist_admins WHERE id = ? LIMIT 1'
    );
    $statement->execute([$id]);
    $admin = $statement->fetch();

    return is_array($admin) ? $admin : null;
}

function waitlist_admin_mark_login(WaitlistStore $store, int $adminId): void
{
    $statement = $store->pdo->prepare('UPDATE waitlist_admins SET last_login_at = UTC_TIMESTAMP() WHERE id = ?');
    $statement->execute([$adminId]);
}

function waitlist_remember(WaitlistStore $store, string $role, string $email, string $phone): array
{
    $find = $store->pdo->prepare('SELECT * FROM waitlist WHERE email = ? AND role = ?');
    $find->execute([$email, $role]);
    $existing = $find->fetch();
    if (is_array($existing)) {
        return ['row' => waitlist_refresh_phone($store, $existing, $phone), 'created' => false];
    }

    $insert = $store->pdo->prepare(
        'INSERT INTO waitlist (role, email, phone, created_at, admin_notified_at, confirmation_sent_at) VALUES (?, ?, ?, ?, NULL, NULL)'
    );
    $inserted = false;
    try {
        $insert->execute([$role, $email, $phone, gmdate('c')]);
        $inserted = true;
    } catch (PDOException $error) {
        $duplicate = $error->getCode() === '23000' || str_contains($error->getMessage(), 'UNIQUE');
        if (! $duplicate) {
            throw $error;
        }
    }

    $find->execute([$email, $role]);
    $row = $find->fetch();
    if (! is_array($row)) {
        throw new RuntimeException('Database is not available.');
    }
    if (! $inserted) {
        return ['row' => waitlist_refresh_phone($store, $row, $phone), 'created' => false];
    }
    return ['row' => $row, 'created' => true];
}

function waitlist_refresh_phone(WaitlistStore $store, array $row, string $phone): array
{
    if (waitlist_filled($row['admin_notified_at'] ?? null) || (string) $row['phone'] === $phone) {
        return $row;
    }
    $update = $store->pdo->prepare('UPDATE waitlist SET phone = ? WHERE id = ? AND (admin_notified_at IS NULL OR admin_notified_at = \'\')');
    $update->execute([$phone, $row['id']]);
    if ($update->rowCount() > 0) {
        $row['phone'] = $phone;
    }

    return $row;
}

function waitlist_deliver(WaitlistStore $store, array $config, int $id, string $column, array $payload): bool
{
    if (! in_array($column, ['admin_notified_at', 'confirmation_sent_at'], true)) {
        return false;
    }
    $token = gmdate('c').'-'.bin2hex(random_bytes(4));
    $claim = $store->pdo->prepare(
        'UPDATE waitlist SET '.$column.' = ? WHERE id = ? AND ('.$column.' IS NULL OR '.$column.' = \'\')'
    );
    $claim->execute([$token, $id]);
    $look = $store->pdo->prepare('SELECT '.$column.' FROM waitlist WHERE id = ?');
    $look->execute([$id]);
    if ((string) $look->fetchColumn() !== $token) {
        return true;
    }
    if (waitlist_send($config, $payload)) {
        return true;
    }
    $release = $store->pdo->prepare('UPDATE waitlist SET '.$column.' = NULL WHERE id = ?');
    $release->execute([$id]);

    return false;
}

function waitlist_brevo_ready(array $config): bool
{
    return trim((string) ($config['brevo_api_key'] ?? '')) !== ''
        && trim((string) ($config['sender_email'] ?? '')) !== ''
        && trim((string) ($config['to_email'] ?? '')) !== '';
}

function waitlist_notify(WaitlistStore $store, array $config, array $row, string $roleLabel): array
{
    $id = (int) $row['id'];
    $adminSent = waitlist_filled($row['admin_notified_at'] ?? null);
    $confirmationSent = waitlist_filled($row['confirmation_sent_at'] ?? null);

    if ($adminSent && $confirmationSent) {
        return ['already' => true, 'reset' => false, 'message' => "You're already on the list."];
    }

    if (! waitlist_brevo_ready($config)) {
        return ['already' => false, 'reset' => true, 'message' => "You're on the list. When ClikEssence is ready, we'll let you know."];
    }

    if (! $adminSent) {
        $adminSent = waitlist_deliver($store, $config, $id, 'admin_notified_at', waitlist_admin_payload($config, $row, $roleLabel));
    }
    if (! $confirmationSent) {
        $confirmationSent = waitlist_deliver($store, $config, $id, 'confirmation_sent_at', waitlist_confirmation_payload($config, $row, $roleLabel));
    }

    if ($adminSent && $confirmationSent) {
        return ['already' => false, 'reset' => true, 'message' => "You're on the list. When ClikEssence is ready, we'll let you know."];
    }

    return ['already' => false, 'reset' => false, 'message' => "You're on the list. We could not send the email just now, so submit this form again in a little while."];
}

function waitlist_admin_payload(array $config, array $row, string $roleLabel): array
{
    return [
        'sender' => [
            'name' => (string) ($config['sender_name'] ?? 'ClikEssence'),
            'email' => (string) $config['sender_email'],
        ],
        'to' => [[
            'email' => (string) $config['to_email'],
            'name' => (string) ($config['to_name'] ?? 'ClikEssence'),
        ]],
        'replyTo' => [
            'email' => (string) $row['email'],
            'name' => $roleLabel,
        ],
        'subject' => 'ClikEssence waitlist: '.$roleLabel,
        'textContent' => "Role: {$roleLabel}\nEmail: {$row['email']}\nPhone: {$row['phone']}\n",
    ];
}

function waitlist_confirmation_payload(array $config, array $row, string $roleLabel): array
{
    $root = dirname(__DIR__);
    $logo = $root.'/assets/clikessence-logo-color.png';
    $mascot = $root.'/assets/blue-orbit-waving.png';
    $roleLine = $roleLabel === 'Business'
        ? 'You joined as a business.'
        : 'You joined as a creator.';

    $text = "You're on the ClikEssence waitlist.\n\n{$roleLine}\n\nWhen ClikEssence is ready, we'll write to you so you can be among the first to get started.\n\nConnect. Create. Grow.\n";

    $html = '<!doctype html><html lang="en"><body style="margin:0;padding:0;background:#DFF1FF;">'
        .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#DFF1FF;padding:32px 12px;font-family:\'Open Sans\',Arial,sans-serif;">'
        .'<tr><td align="center">'
        .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:20px;overflow:hidden;">'
        .'<tr><td style="padding:28px 32px 0;background:#ffffff;">'
        .'<img src="cid:logo.png" width="180" alt="ClikEssence" style="display:block;border:0;height:auto;">'
        .'</td></tr>'
        .'<tr><td style="padding:32px;">'
        .'<p style="margin:0 0 8px;font-size:13px;font-weight:700;letter-spacing:0.06em;text-transform:uppercase;color:#EF751F;">You\'re on the list</p>'
        .'<h1 style="margin:0 0 16px;font-size:28px;line-height:1.25;color:#061431;">We\'ll tell you when ClikEssence is ready.</h1>'
        .'<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#3d5278;">'.$roleLine.' When ClikEssence is ready, we\'ll write to this address so you can be among the first to get started.</p>'
        .'<p style="margin:0;font-size:16px;line-height:1.7;color:#3d5278;">Nothing else will be sent from this signup. Just the news that it\'s time.</p>'
        .'</td></tr>'
        .'<tr><td align="center" style="padding:0 32px 28px;">'
        .'<img src="cid:mascot.png" width="150" alt="" style="display:block;border:0;height:auto;">'
        .'</td></tr>'
        .'<tr><td style="background:#061431;padding:20px 32px;color:#d5e4f5;font-size:13px;">Connect. Create. Grow.</td></tr>'
        .'</table></td></tr></table></body></html>';

    $payload = [
        'sender' => [
            'name' => (string) ($config['sender_name'] ?? 'ClikEssence'),
            'email' => (string) $config['sender_email'],
        ],
        'to' => [[
            'email' => (string) $row['email'],
            'name' => $roleLabel,
        ]],
        'subject' => "You're on the ClikEssence waitlist",
        'htmlContent' => $html,
        'textContent' => $text,
    ];

    $attachments = [];
    foreach (['logo.png' => $logo, 'mascot.png' => $mascot] as $name => $file) {
        if (is_file($file)) {
            $attachments[] = [
                'name' => $name,
                'content' => base64_encode((string) file_get_contents($file)),
            ];
        }
    }
    if ($attachments !== []) {
        $payload['attachment'] = $attachments;
    }

    return $payload;
}

function waitlist_send(array $config, array $payload): bool
{
    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: '.trim((string) $config['brevo_api_key']),
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return $body !== false && $status >= 200 && $status < 300;
}

function waitlist_filled(mixed $value): bool
{
    return trim((string) $value) !== '';
}
