<?php

declare(strict_types=1);

// Phase 1/1.1 hardening & Host financial accounts on top of origin/main (018..022):
// - Allow multiple partial refunds per payment_id on booking_refunds
// - Add payment callback idempotency & refund audit metadata columns if missing
// - Widen bookings.payment_status check constraint (deposit_paid + refund/failed states)
// - Create host_financial_accounts and host_financial_transactions ledger tables
return static function (PDO $db): void {
    $hasTable = static function (string $table) use ($db): bool {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.tables '
            . 'WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $stmt->execute([$table]);
        return (int) $stmt->fetchColumn() > 0;
    };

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

    // 1. Widen bookings.payment_status & lifecycle constraints safely while keeping 'deposit_paid'
    if (!$hasColumn('bookings', 'payment_status')) {
        $db->exec("ALTER TABLE bookings ADD COLUMN payment_status VARCHAR(30) NOT NULL DEFAULT 'unpaid'");
    } else {
        $db->exec("ALTER TABLE bookings MODIFY COLUMN payment_status VARCHAR(30) NOT NULL DEFAULT 'unpaid'");
    }
    if (!$hasColumn('bookings', 'request_key')) {
        $db->exec('ALTER TABLE bookings ADD COLUMN request_key VARCHAR(100) NULL');
    }
    if (!$hasIndex('bookings', 'uq_booking_request')) {
        $db->exec('ALTER TABLE bookings ADD UNIQUE KEY uq_booking_request (customer_id, request_key)');
    }

    foreach (['chk_bookings_payment_status'] as $chk) {
        if ($hasConstraint('bookings', $chk)) {
            $db->exec("ALTER TABLE bookings DROP CHECK `{$chk}`");
        }
    }
    $db->exec(
        "ALTER TABLE bookings ADD CONSTRAINT chk_bookings_payment_status "
        . "CHECK (payment_status IN ('unpaid','pending','deposit_paid','partially_paid','paid','failed','refund_pending','partially_refunded','refunded'))"
    );

    foreach (['chk_bookings_status', 'chk_bookings_lifecycle'] as $checkName) {
        if ($hasConstraint('bookings', $checkName)) {
            $db->exec("ALTER TABLE bookings DROP CHECK `{$checkName}`");
        }
    }
    $db->exec(
        "ALTER TABLE bookings ADD CONSTRAINT chk_bookings_lifecycle "
        . "CHECK (status IN ('pending','confirmed','checked_in','completed','cancelled','rejected','expired'))"
    );

    // 2. Payments hardening columns
    if (!$hasColumn('payments', 'failure_reason')) {
        $db->exec('ALTER TABLE payments ADD COLUMN failure_reason VARCHAR(100) NULL');
    }
    if (!$hasColumn('payments', 'expires_at')) {
        $db->exec('ALTER TABLE payments ADD COLUMN expires_at DATETIME NULL');
    }
    if (!$hasColumn('payments', 'callback_event_id')) {
        $db->exec('ALTER TABLE payments ADD COLUMN callback_event_id VARCHAR(100) NULL');
    }
    if (!$hasIndex('payments', 'uq_payments_callback_event')) {
        $db->exec('ALTER TABLE payments ADD UNIQUE KEY uq_payments_callback_event (callback_event_id)');
    }

    // 3. Support multiple partial refunds per payment on booking_refunds
    if (!$hasColumn('booking_refunds', 'refund_type')) {
        $db->exec("ALTER TABLE booking_refunds ADD COLUMN refund_type VARCHAR(20) NOT NULL DEFAULT 'full'");
    }
    if (!$hasColumn('booking_refunds', 'initiated_by')) {
        $db->exec('ALTER TABLE booking_refunds ADD COLUMN initiated_by INT NULL');
    }
    if (!$hasColumn('booking_refunds', 'notes')) {
        $db->exec('ALTER TABLE booking_refunds ADD COLUMN notes VARCHAR(255) NULL');
    }
    if (!$hasIndex('booking_refunds', 'idx_booking_refunds_payment')) {
        $db->exec('ALTER TABLE booking_refunds ADD INDEX idx_booking_refunds_payment (payment_id)');
    }
    if (!$hasConstraint('booking_refunds', 'fk_booking_refund_initiator')) {
        $db->exec('ALTER TABLE booking_refunds ADD CONSTRAINT fk_booking_refund_initiator FOREIGN KEY (initiated_by) REFERENCES users(user_id) ON DELETE SET NULL');
    }

    $uniquePaymentIdxStmt = $db->prepare(
        "SELECT index_name FROM information_schema.statistics "
        . "WHERE table_schema = DATABASE() AND table_name = 'booking_refunds' "
        . "AND column_name = 'payment_id' AND non_unique = 0 AND index_name <> 'PRIMARY'"
    );
    $uniquePaymentIdxStmt->execute();
    foreach ($uniquePaymentIdxStmt->fetchAll(PDO::FETCH_COLUMN) as $idxName) {
        $db->exec("ALTER TABLE booking_refunds DROP INDEX `{$idxName}`");
    }

    // 4. Host financial ledger tables
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS host_financial_accounts (
            host_id INT PRIMARY KEY,
            available_balance BIGINT NOT NULL DEFAULT 0,
            pending_balance BIGINT NOT NULL DEFAULT 0,
            total_revenue BIGINT NOT NULL DEFAULT 0,
            total_refunded BIGINT NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_host_fin_acc_user FOREIGN KEY (host_id) REFERENCES users (user_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS host_financial_transactions (
            transaction_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            host_id INT NOT NULL,
            studio_id INT NULL,
            booking_id INT NULL,
            payment_id INT NULL,
            refund_id BIGINT UNSIGNED NULL,
            transaction_type VARCHAR(30) NOT NULL,
            amount BIGINT NOT NULL,
            pending_delta BIGINT NOT NULL DEFAULT 0,
            available_delta BIGINT NOT NULL DEFAULT 0,
            pending_balance_after BIGINT NOT NULL,
            available_balance_after BIGINT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'posted',
            idempotency_key VARCHAR(120) NOT NULL UNIQUE,
            description VARCHAR(255) NOT NULL,
            metadata JSON NULL,
            created_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT chk_hft_type CHECK (transaction_type IN ('booking_payment', 'settlement', 'refund', 'refund_reversal', 'adjustment', 'platform_subsidy', 'subsidy_reversal')),
            CONSTRAINT chk_hft_amount CHECK (amount >= 0),
            CONSTRAINT chk_hft_status CHECK (status IN ('posted', 'reversed')),
            CONSTRAINT fk_hft_host FOREIGN KEY (host_id) REFERENCES users (user_id) ON DELETE RESTRICT,
            CONSTRAINT fk_hft_studio FOREIGN KEY (studio_id) REFERENCES studios (studio_id) ON DELETE SET NULL,
            CONSTRAINT fk_hft_booking FOREIGN KEY (booking_id) REFERENCES bookings (booking_id) ON DELETE SET NULL,
            CONSTRAINT fk_hft_payment FOREIGN KEY (payment_id) REFERENCES payments (payment_id) ON DELETE SET NULL,
            CONSTRAINT fk_hft_refund FOREIGN KEY (refund_id) REFERENCES booking_refunds (refund_id) ON DELETE SET NULL,
            CONSTRAINT fk_hft_actor FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL,
            INDEX idx_hft_host_created (host_id, created_at, transaction_id),
            INDEX idx_hft_booking (booking_id),
            INDEX idx_hft_payment (payment_id),
            INDEX idx_hft_refund (refund_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    if ($hasTable('host_financial_transactions')) {
        if ($hasConstraint('host_financial_transactions', 'chk_hft_type')) {
            $db->exec('ALTER TABLE host_financial_transactions DROP CHECK `chk_hft_type`');
        }
        $db->exec(
            "ALTER TABLE host_financial_transactions ADD CONSTRAINT chk_hft_type "
            . "CHECK (transaction_type IN ('booking_payment', 'settlement', 'refund', 'refund_reversal', 'adjustment', 'platform_subsidy', 'subsidy_reversal'))"
        );
    }

    // 5. Backfill bookings.payment_status accurately using canonical 'deposit_paid' for partial payments
    $db->exec("
        UPDATE bookings b
        LEFT JOIN (
            SELECT booking_id,
                   COALESCE(SUM(CASE WHEN status = 'success' THEN amount ELSE 0 END), 0) AS paid_total,
                   MAX(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS has_pending,
                   MAX(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS has_failed
            FROM payments
            GROUP BY booking_id
        ) p ON p.booking_id = b.booking_id
        LEFT JOIN (
            SELECT booking_id,
                   COALESCE(SUM(CASE WHEN status = 'success' THEN amount ELSE 0 END), 0) AS refunded_total,
                   MAX(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS has_pending_refund
            FROM booking_refunds
            GROUP BY booking_id
        ) r ON r.booking_id = b.booking_id
        SET b.payment_status = CASE
            WHEN COALESCE(p.paid_total, 0) > 0 THEN
                CASE
                    WHEN COALESCE(r.has_pending_refund, 0) = 1 THEN 'refund_pending'
                    WHEN COALESCE(r.refunded_total, 0) >= p.paid_total THEN 'refunded'
                    WHEN COALESCE(r.refunded_total, 0) > 0 THEN 'partially_refunded'
                    WHEN p.paid_total >= b.total_amount THEN 'paid'
                    ELSE 'deposit_paid'
                END
            WHEN COALESCE(p.has_pending, 0) = 1 THEN 'pending'
            WHEN COALESCE(p.has_failed, 0) = 1 THEN 'failed'
            ELSE 'unpaid'
        END
    ");

    // 6. Restore expiry-aware room overlap triggers (001_integration.php previously overwrote them without expires_at > NOW()).
    $db->exec('DROP TRIGGER IF EXISTS trg_bookings_no_overlap_ins');
    $db->exec(<<<'SQL'
        CREATE TRIGGER trg_bookings_no_overlap_ins
        BEFORE INSERT ON bookings
        FOR EACH ROW
        BEGIN
          IF NEW.status IN ('confirmed', 'checked_in')
             OR (NEW.status = 'pending' AND NEW.expires_at > NOW()) THEN
            IF EXISTS (
              SELECT 1 FROM bookings b
              WHERE b.room_id = NEW.room_id
                AND (b.status IN ('confirmed', 'checked_in')
                     OR (b.status = 'pending' AND b.expires_at > NOW()))
                AND NEW.busy_start < b.busy_end
                AND NEW.busy_end   > b.busy_start
            ) THEN
              SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ROOM_OCCUPIED';
            END IF;
          END IF;
        END
    SQL);

    $db->exec('DROP TRIGGER IF EXISTS trg_bookings_no_overlap_upd');
    $db->exec(<<<'SQL'
        CREATE TRIGGER trg_bookings_no_overlap_upd
        BEFORE UPDATE ON bookings
        FOR EACH ROW
        BEGIN
          IF NEW.status IN ('confirmed', 'checked_in')
             OR (NEW.status = 'pending' AND NEW.expires_at > NOW()) THEN
            IF EXISTS (
              SELECT 1 FROM bookings b
              WHERE b.room_id = NEW.room_id
                AND b.booking_id <> NEW.booking_id
                AND (b.status IN ('confirmed', 'checked_in')
                     OR (b.status = 'pending' AND b.expires_at > NOW()))
                AND NEW.busy_start < b.busy_end
                AND NEW.busy_end   > b.busy_start
            ) THEN
              SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ROOM_OCCUPIED';
            END IF;
          END IF;
        END
    SQL);
};
