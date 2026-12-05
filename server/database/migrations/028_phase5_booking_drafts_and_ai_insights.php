<?php

declare(strict_types=1);

// Phase 5: Persisted Chat-to-Checkout Booking Drafts & Host Smart Insight Q&A Conversations
return static function (PDO $db): void {
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS booking_drafts (
            draft_id VARCHAR(64) PRIMARY KEY,
            customer_id INT NOT NULL,
            room_id INT NOT NULL,
            rate_id INT NOT NULL,
            start_time DATETIME NOT NULL,
            end_time DATETIME NOT NULL,
            party_size INT UNSIGNED NOT NULL DEFAULT 1,
            equipments_json JSON NULL,
            benefit_type VARCHAR(30) NOT NULL DEFAULT 'none',
            host_loyalty_policy_id BIGINT UNSIGNED NULL,
            quote_snapshot JSON NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            converted_booking_id INT NULL,
            request_fingerprint CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT chk_bdraft_party CHECK (party_size > 0),
            CONSTRAINT chk_bdraft_benefit CHECK (benefit_type IN ('none', 'membership', 'host_loyalty')),
            CONSTRAINT chk_bdraft_status CHECK (status IN ('active', 'converted', 'expired', 'cancelled')),
            CONSTRAINT fk_bdraft_customer FOREIGN KEY (customer_id) REFERENCES users (user_id) ON DELETE CASCADE,
            CONSTRAINT fk_bdraft_room FOREIGN KEY (room_id) REFERENCES rooms (room_id) ON DELETE CASCADE,
            CONSTRAINT fk_bdraft_rate FOREIGN KEY (rate_id) REFERENCES room_rates (rate_id) ON DELETE CASCADE,
            CONSTRAINT fk_bdraft_booking FOREIGN KEY (converted_booking_id) REFERENCES bookings (booking_id) ON DELETE SET NULL,
            INDEX idx_bdraft_customer_status (customer_id, status, expires_at),
            INDEX idx_bdraft_fingerprint (customer_id, request_fingerprint, status, expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS host_insight_conversations (
            conversation_id CHAR(36) PRIMARY KEY,
            host_id INT NOT NULL,
            period_from DATE NULL,
            period_to DATE NULL,
            studio_id INT NULL,
            context_json JSON NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_hic_host FOREIGN KEY (host_id) REFERENCES users (user_id) ON DELETE CASCADE,
            CONSTRAINT fk_hic_studio FOREIGN KEY (studio_id) REFERENCES studios (studio_id) ON DELETE SET NULL,
            INDEX idx_hic_host_updated (host_id, updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS host_insight_messages (
            message_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            conversation_id CHAR(36) NOT NULL,
            role VARCHAR(20) NOT NULL,
            content TEXT NOT NULL,
            metadata_json JSON NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT chk_him_role CHECK (role IN ('user', 'assistant')),
            CONSTRAINT fk_him_conv FOREIGN KEY (conversation_id) REFERENCES host_insight_conversations (conversation_id) ON DELETE CASCADE,
            INDEX idx_him_conv_created (conversation_id, message_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);
};
