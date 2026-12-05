<?php

declare(strict_types=1);

// Loyalty & Host Returning Customer Benefits (strictly voucher-free).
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

    // 1. Loyalty configuration & membership tier tables (no voucher tables)
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS membership_tiers (
            tier_code VARCHAR(30) PRIMARY KEY,
            display_name VARCHAR(60) NOT NULL,
            min_spending BIGINT NOT NULL DEFAULT 0,
            discount_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            max_discount_amount BIGINT NULL,
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT chk_tier_spending CHECK (min_spending >= 0),
            CONSTRAINT chk_tier_percent CHECK (discount_percent >= 0 AND discount_percent <= 100),
            CONSTRAINT chk_tier_status CHECK (status IN ('active', 'inactive'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS loyalty_settings (
            setting_id TINYINT UNSIGNED PRIMARY KEY DEFAULT 1,
            vnd_per_point BIGINT NOT NULL DEFAULT 10000,
            min_payable_amount BIGINT NOT NULL DEFAULT 10000,
            allow_stacking TINYINT(1) NOT NULL DEFAULT 0,
            updated_by INT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT chk_ls_vnd_per_point CHECK (vnd_per_point >= 1000),
            CONSTRAINT chk_ls_min_payable CHECK (min_payable_amount >= 0),
            CONSTRAINT fk_ls_updated_by FOREIGN KEY (updated_by) REFERENCES users (user_id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_loyalty_accounts (
            customer_id INT PRIMARY KEY,
            tier_code VARCHAR(30) NOT NULL DEFAULT 'MEMBER',
            lifetime_eligible_spending BIGINT NOT NULL DEFAULT 0,
            points_balance BIGINT NOT NULL DEFAULT 0,
            total_points_earned BIGINT NOT NULL DEFAULT 0,
            total_points_redeemed BIGINT NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_cla_customer FOREIGN KEY (customer_id) REFERENCES users (user_id) ON DELETE CASCADE,
            CONSTRAINT fk_cla_tier FOREIGN KEY (tier_code) REFERENCES membership_tiers (tier_code) ON DELETE RESTRICT,
            CONSTRAINT chk_cla_spending CHECK (lifetime_eligible_spending >= 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS loyalty_point_transactions (
            transaction_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL,
            booking_id INT NULL,
            refund_id BIGINT UNSIGNED NULL,
            transaction_type VARCHAR(30) NOT NULL,
            points_delta BIGINT NOT NULL,
            balance_after BIGINT NOT NULL,
            eligible_amount BIGINT NOT NULL DEFAULT 0,
            idempotency_key VARCHAR(120) NOT NULL UNIQUE,
            description VARCHAR(255) NOT NULL,
            metadata JSON NULL,
            created_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT chk_lpt_type CHECK (transaction_type IN ('EARN', 'REDEEM', 'REFUND_ADJUSTMENT', 'REDEMPTION_REVERSAL', 'ADMIN_ADJUSTMENT', 'EXPIRATION')),
            CONSTRAINT fk_lpt_customer FOREIGN KEY (customer_id) REFERENCES users (user_id) ON DELETE CASCADE,
            CONSTRAINT fk_lpt_booking FOREIGN KEY (booking_id) REFERENCES bookings (booking_id) ON DELETE SET NULL,
            CONSTRAINT fk_lpt_refund FOREIGN KEY (refund_id) REFERENCES booking_refunds (refund_id) ON DELETE SET NULL,
            CONSTRAINT fk_lpt_actor FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL,
            INDEX idx_lpt_customer_created (customer_id, created_at, transaction_id),
            INDEX idx_lpt_booking (booking_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS host_loyalty_policies (
            policy_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            host_id INT NOT NULL,
            studio_id INT NULL,
            room_id INT NULL,
            name VARCHAR(150) NOT NULL,
            description VARCHAR(500) NULL,
            min_completed_bookings INT UNSIGNED NOT NULL DEFAULT 1,
            min_host_spending BIGINT NOT NULL DEFAULT 0,
            discount_type VARCHAR(20) NOT NULL DEFAULT 'percentage',
            discount_value BIGINT NOT NULL,
            max_discount_amount BIGINT NULL,
            starts_at DATETIME NULL,
            expires_at DATETIME NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT chk_hlp_bookings CHECK (min_completed_bookings >= 1),
            CONSTRAINT chk_hlp_spending CHECK (min_host_spending >= 0),
            CONSTRAINT chk_hlp_type CHECK (discount_type IN ('percentage', 'fixed')),
            CONSTRAINT chk_hlp_value CHECK (
                discount_value > 0 AND (discount_type <> 'percentage' OR discount_value <= 100)
            ),
            CONSTRAINT chk_hlp_max CHECK (max_discount_amount IS NULL OR max_discount_amount > 0),
            CONSTRAINT chk_hlp_status CHECK (status IN ('active', 'inactive')),
            CONSTRAINT fk_hlp_host FOREIGN KEY (host_id) REFERENCES users (user_id) ON DELETE CASCADE,
            CONSTRAINT fk_hlp_studio FOREIGN KEY (studio_id) REFERENCES studios (studio_id) ON DELETE CASCADE,
            CONSTRAINT fk_hlp_room FOREIGN KEY (room_id) REFERENCES rooms (room_id) ON DELETE CASCADE,
            INDEX idx_hlp_host_status (host_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    // 2. Additive discount tracking columns on bookings
    $bookingCols = [
        'original_amount'         => 'BIGINT NOT NULL DEFAULT 0 AFTER equipment_amount',
        'discount_amount'         => 'BIGINT NOT NULL DEFAULT 0 AFTER original_amount',
        'discount_type'           => 'VARCHAR(30) NULL AFTER discount_amount',
        'discount_funding_source' => 'VARCHAR(20) NULL AFTER discount_type',
        'host_loyalty_policy_id'  => 'BIGINT UNSIGNED NULL AFTER discount_funding_source',
        'membership_tier_snapshot'=> 'VARCHAR(30) NULL AFTER host_loyalty_policy_id',
        'discount_snapshot'       => 'JSON NULL AFTER membership_tier_snapshot',
    ];
    foreach ($bookingCols as $col => $def) {
        if (!$hasColumn('bookings', $col)) {
            $db->exec("ALTER TABLE bookings ADD COLUMN {$col} {$def}");
        }
    }
    if (!$hasIndex('bookings', 'idx_bookings_host_loyalty')) {
        $db->exec('ALTER TABLE bookings ADD INDEX idx_bookings_host_loyalty (host_loyalty_policy_id)');
    }
    if (!$hasConstraint('bookings', 'fk_bk_host_loyalty_policy')) {
        $db->exec('ALTER TABLE bookings ADD CONSTRAINT fk_bk_host_loyalty_policy FOREIGN KEY (host_loyalty_policy_id) REFERENCES host_loyalty_policies (policy_id) ON DELETE SET NULL');
    }

    // Backfill original_amount for pre-existing bookings
    $db->exec('UPDATE bookings SET original_amount = total_amount WHERE original_amount = 0 AND total_amount > 0');

    // 3. Seed configurable membership tiers (idempotent)
    $tierInsert = $db->prepare(
        'INSERT IGNORE INTO membership_tiers (tier_code, display_name, min_spending, discount_percent, max_discount_amount, sort_order, status) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $tiers = [
        ['MEMBER', 'Thành viên', 0, 0.00, null, 1, 'active'],
        ['SILVER', 'Bạc', 1000000, 2.00, 100000, 2, 'active'],
        ['GOLD', 'Vàng', 3000000, 5.00, 200000, 3, 'active'],
        ['PLATINUM', 'Bạch kim', 5000000, 7.00, 300000, 4, 'active'],
        ['DIAMOND', 'Kim cương', 10000000, 10.00, 500000, 5, 'active'],
    ];
    foreach ($tiers as $t) {
        $tierInsert->execute($t);
    }

    // 4. Seed loyalty settings singleton (10,000 VND = 1 point, min payable 10,000 VND, single-benefit)
    $db->exec(
        'INSERT IGNORE INTO loyalty_settings (setting_id, vnd_per_point, min_payable_amount, allow_stacking) '
        . 'VALUES (1, 10000, 10000, 0)'
    );

    // 5. Reconstruct historical customer eligible spending & tier from qualifying completed bookings (idempotent)
    $custRoleStmt = $db->query("SELECT u.user_id FROM users u JOIN roles r ON r.role_id = u.role_id WHERE r.role_name = 'customer'");
    $customerIds = array_map('intval', $custRoleStmt->fetchAll(PDO::FETCH_COLUMN));
    $tierRows = $db->query("SELECT tier_code, min_spending FROM membership_tiers WHERE status = 'active' ORDER BY min_spending DESC")->fetchAll(PDO::FETCH_ASSOC);

    $spendStmt = $db->prepare(
        "SELECT b.booking_id, "
        . "COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.booking_id = b.booking_id AND p.status = 'success'), 0) AS paid_cash, "
        . "COALESCE((SELECT SUM(br.amount) FROM booking_refunds br WHERE br.booking_id = b.booking_id AND br.status = 'success'), 0) AS refunded_cash "
        . "FROM bookings b "
        . "WHERE b.customer_id = ? AND b.status = 'completed' AND b.payment_status IN ('paid', 'partially_refunded', 'refunded') "
        . "ORDER BY b.booking_id ASC"
    );

    $upsertAccount = $db->prepare(
        'INSERT INTO customer_loyalty_accounts (customer_id, tier_code, lifetime_eligible_spending, points_balance, total_points_earned, total_points_redeemed) '
        . 'VALUES (?, ?, ?, 0, 0, 0) '
        . 'ON DUPLICATE KEY UPDATE tier_code = VALUES(tier_code), lifetime_eligible_spending = VALUES(lifetime_eligible_spending)'
    );

    foreach ($customerIds as $cid) {
        $spendStmt->execute([$cid]);
        $netSpending = 0;
        foreach ($spendStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $net = max(0, (int) round((float) $row['paid_cash']) - (int) round((float) $row['refunded_cash']));
            $netSpending += $net;
        }
        $resolvedTier = 'MEMBER';
        foreach ($tierRows as $tr) {
            if ($netSpending >= (int) $tr['min_spending']) {
                $resolvedTier = (string) $tr['tier_code'];
                break;
            }
        }
        $upsertAccount->execute([$cid, $resolvedTier, $netSpending]);
    }
};
