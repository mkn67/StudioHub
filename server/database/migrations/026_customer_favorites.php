<?php

declare(strict_types=1);

// Phase 3: Customer Favorites / Saved Rooms
return static function (PDO $db): void {
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_favorites (
            favorite_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL,
            room_id INT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_customer_favorite_room (customer_id, room_id),
            CONSTRAINT fk_cf_customer FOREIGN KEY (customer_id) REFERENCES users (user_id) ON DELETE CASCADE,
            CONSTRAINT fk_cf_room FOREIGN KEY (room_id) REFERENCES rooms (room_id) ON DELETE CASCADE,
            INDEX idx_cf_customer_created (customer_id, created_at),
            INDEX idx_cf_room (room_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);
};
