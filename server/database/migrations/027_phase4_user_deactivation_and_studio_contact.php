<?php

declare(strict_types=1);

// Phase 4: User safe deactivation + token invalidation + Studio optional public contact email
return static function (PDO $db): void {
    $hasColumn = static function (string $table, string $column) use ($db): bool {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.columns '
            . 'WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
        );
        $stmt->execute([$table, $column]);
        return (int) $stmt->fetchColumn() > 0;
    };

    $hasIndex = static function (string $table, string $indexName) use ($db): bool {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.statistics '
            . 'WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
        );
        $stmt->execute([$table, $indexName]);
        return (int) $stmt->fetchColumn() > 0;
    };

    $hasConstraint = static function (string $table, string $constraintName) use ($db): bool {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.table_constraints '
            . 'WHERE constraint_schema = DATABASE() AND table_name = ? AND constraint_name = ?'
        );
        $stmt->execute([$table, $constraintName]);
        return (int) $stmt->fetchColumn() > 0;
    };

    if ($hasConstraint('users', 'chk_users_status')) {
        $db->exec('ALTER TABLE users DROP CHECK chk_users_status');
    }
    $db->exec("ALTER TABLE users ADD CONSTRAINT chk_users_status CHECK (status IN ('active', 'locked', 'deactivated'))");

    if (!$hasColumn('users', 'deactivated_at')) {
        $db->exec('ALTER TABLE users ADD COLUMN deactivated_at DATETIME NULL');
    }
    if (!$hasColumn('users', 'deactivated_by')) {
        $db->exec('ALTER TABLE users ADD COLUMN deactivated_by INT NULL');
    }
    if (!$hasColumn('users', 'deactivation_reason')) {
        $db->exec('ALTER TABLE users ADD COLUMN deactivation_reason VARCHAR(500) NULL');
    }
    if (!$hasColumn('users', 'token_valid_after')) {
        $db->exec('ALTER TABLE users ADD COLUMN token_valid_after DATETIME NULL');
    }
    if (!$hasIndex('users', 'idx_users_status')) {
        $db->exec('ALTER TABLE users ADD INDEX idx_users_status (status)');
    }
    if (!$hasConstraint('users', 'fk_users_deactivated_by')) {
        $db->exec('ALTER TABLE users ADD CONSTRAINT fk_users_deactivated_by FOREIGN KEY (deactivated_by) REFERENCES users (user_id) ON DELETE SET NULL');
    }

    if (!$hasColumn('studios', 'public_email')) {
        $db->exec('ALTER TABLE studios ADD COLUMN public_email VARCHAR(150) NULL');
    }
};
