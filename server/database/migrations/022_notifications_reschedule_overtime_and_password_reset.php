<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $hasCol = static function (string $table, string $column) use ($db): bool {
        $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $stmt->execute([$table, $column]);
        return (int) $stmt->fetchColumn() > 0;
    };

    if (!$hasCol('bookings', 'reschedule_count')) {
        $db->exec('ALTER TABLE bookings ADD COLUMN reschedule_count TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER policy_snapshot');
    }
    if (!$hasCol('bookings', 'overtime_minutes')) {
        $db->exec('ALTER TABLE bookings ADD COLUMN overtime_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER reschedule_count');
    }
    if (!$hasCol('bookings', 'overtime_amount')) {
        $db->exec('ALTER TABLE bookings ADD COLUMN overtime_amount DECIMAL(12, 2) NOT NULL DEFAULT 0.00 AFTER overtime_minutes');
    }

    $db->exec("
        CREATE TABLE IF NOT EXISTS notifications (
            notification_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            type VARCHAR(60) NOT NULL,
            title VARCHAR(180) NOT NULL,
            body TEXT NOT NULL,
            link VARCHAR(255) NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
            INDEX idx_notifications_user_unread (user_id, is_read, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS password_reset_requests (
            reset_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            code_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
            INDEX idx_password_reset_user_exp (user_id, expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
