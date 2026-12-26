<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $check = $pdo->prepare(
        'SELECT 1
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = ?
           AND column_name = ?
         LIMIT 1'
    );
    $check->execute(['waitlist_admins', 'must_change_password']);
    if ($check->fetchColumn() === false) {
        $pdo->exec(
            'ALTER TABLE waitlist_admins
             ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 1 AFTER credential_version'
        );
    }
};
