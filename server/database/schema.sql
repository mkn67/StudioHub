-- ==============================================================================
-- Schema: Studio & Equipment Rental Management System
-- Target: MySQL 8.0.16+ (InnoDB, utf8mb4, snake_case)
-- Specifications: Báo cáo đồ án mục 3.2 và Implementation Plan (áp dụng D1-D15)
-- ==============================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- Xóa các bảng cũ trước khi tạo mới (tránh lỗi xung đột khóa ngoại và dữ liệu cũ)
DROP TABLE IF EXISTS host_insight_messages;
DROP TABLE IF EXISTS host_insight_conversations;
DROP TABLE IF EXISTS booking_drafts;
DROP TABLE IF EXISTS customer_favorites;
DROP TABLE IF EXISTS loyalty_point_transactions;
DROP TABLE IF EXISTS customer_loyalty_accounts;
DROP TABLE IF EXISTS host_loyalty_policies;
DROP TABLE IF EXISTS loyalty_settings;
DROP TABLE IF EXISTS membership_tiers;
DROP TABLE IF EXISTS host_financial_transactions;
DROP TABLE IF EXISTS host_financial_accounts;
DROP TABLE IF EXISTS booking_refunds;
DROP TABLE IF EXISTS service_order_refunds;
DROP TABLE IF EXISTS refund_exception_actions;
DROP TABLE IF EXISTS inventory_reservations;
DROP TABLE IF EXISTS inventory_movements;
DROP TABLE IF EXISTS consumable_items;
DROP TABLE IF EXISTS project_bookings;
DROP TABLE IF EXISTS project_revisions;
DROP TABLE IF EXISTS project_files;
DROP TABLE IF EXISTS project_tracks;
DROP TABLE IF EXISTS project_members;
DROP TABLE IF EXISTS production_projects;
DROP TABLE IF EXISTS service_order_entitlements;
DROP TABLE IF EXISTS service_order_payments;
DROP TABLE IF EXISTS service_order_items;
DROP TABLE IF EXISTS service_orders;
DROP TABLE IF EXISTS service_package_items;
DROP TABLE IF EXISTS service_packages;
DROP TABLE IF EXISTS booking_services;
DROP TABLE IF EXISTS contract_document_access_grants;
DROP TABLE IF EXISTS host_contracts;
DROP TABLE IF EXISTS host_legal_profiles;
DROP TABLE IF EXISTS host_applications;
DROP TABLE IF EXISTS identity_verifications;
DROP TABLE IF EXISTS account_notification_preferences;
DROP TABLE IF EXISTS email_change_requests;
DROP TABLE IF EXISTS studio_policies;
DROP TABLE IF EXISTS api_rate_limits;
DROP TABLE IF EXISTS revoked_jwt_tokens;
DROP TABLE IF EXISTS audit_logs;
DROP TABLE IF EXISTS payments;
DROP TABLE IF EXISTS booking_details;
DROP TABLE IF EXISTS room_reviews;
DROP TABLE IF EXISTS bookings;
DROP TABLE IF EXISTS equipment_images;
DROP TABLE IF EXISTS equipments;
DROP TABLE IF EXISTS equipment_categories;
DROP TABLE IF EXISTS room_rates;
DROP TABLE IF EXISTS room_images;
DROP TABLE IF EXISTS room_amenities;
DROP TABLE IF EXISTS room_space_types;
DROP TABLE IF EXISTS host_room_types;
DROP TABLE IF EXISTS rooms;
DROP TABLE IF EXISTS amenities;
DROP TABLE IF EXISTS space_types;
DROP TABLE IF EXISTS studios;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS roles;

SET FOREIGN_KEY_CHECKS = 1;

-- 1. Bảng roles: Vai trò người dùng trong hệ thống
CREATE TABLE IF NOT EXISTS roles (
    role_id INT AUTO_INCREMENT PRIMARY KEY,
    role_name VARCHAR(50) NOT NULL UNIQUE,
    description VARCHAR(255) NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Bảng users: Tài khoản người dùng (Admin, Host, Customer)
CREATE TABLE IF NOT EXISTS users (
    user_id INT AUTO_INCREMENT PRIMARY KEY,
    role_id INT NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    phone VARCHAR(20) NULL,
    date_of_birth DATE NULL,
    address VARCHAR(255) NULL,
    avatar_url VARCHAR(255) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    deactivated_at DATETIME NULL,
    deactivated_by INT NULL,
    deactivation_reason VARCHAR(500) NULL,
    token_valid_after DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT chk_users_status CHECK (status IN ('active', 'locked', 'deactivated')),
    CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles (role_id) ON DELETE RESTRICT,
    CONSTRAINT fk_users_deactivated_by FOREIGN KEY (deactivated_by) REFERENCES users (user_id) ON DELETE SET NULL,
    INDEX idx_users_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Bảng studios: Cơ sở studio do Host làm chủ
CREATE TABLE IF NOT EXISTS studios (
    studio_id INT AUTO_INCREMENT PRIMARY KEY,
    host_id INT NOT NULL,
    name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    address VARCHAR(255) NOT NULL,
    district VARCHAR(100) NULL,
    city VARCHAR(100) NOT NULL DEFAULT 'TP. Hồ Chí Minh',
    phone VARCHAR(20) NULL,
    public_email VARCHAR(150) NULL,
    cover_url VARCHAR(255) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT chk_studios_status CHECK (status IN ('active', 'inactive')),
    CONSTRAINT fk_studios_host FOREIGN KEY (host_id) REFERENCES users (user_id) ON DELETE RESTRICT,
    INDEX idx_studios_host (host_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Bảng space_types: Danh mục loại hình không gian studio
CREATE TABLE IF NOT EXISTS space_types (
    space_type_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE,
    description VARCHAR(255) NULL,
    category VARCHAR(100) NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Bảng amenities: Tiện ích phòng studio
CREATE TABLE IF NOT EXISTS amenities (
    amenity_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE,
    icon VARCHAR(50) NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Bảng rooms: Phòng cho thuê tại studio
CREATE TABLE IF NOT EXISTS rooms (
    room_id INT AUTO_INCREMENT PRIMARY KEY,
    studio_id INT NOT NULL,
    name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    area DECIMAL(8, 2) NOT NULL,
    ceiling_height DECIMAL(4, 2) NULL,
    capacity INT UNSIGNED NOT NULL,
    soundproof_level VARCHAR(50) NULL,
    power_specs VARCHAR(100) NULL,
    rules TEXT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    review_status VARCHAR(20) NOT NULL DEFAULT 'approved',
    review_reason TEXT NULL,
    reviewed_at DATETIME NULL,
    reviewed_by INT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT chk_rooms_area CHECK (area > 0),
    CONSTRAINT chk_rooms_capacity CHECK (capacity > 0),
    CONSTRAINT chk_rooms_status CHECK (status IN ('active', 'maintenance', 'inactive')),
    CONSTRAINT chk_rooms_review_status CHECK (review_status IN ('draft', 'pending_review', 'approved', 'rejected')),
    CONSTRAINT fk_rooms_studio FOREIGN KEY (studio_id) REFERENCES studios (studio_id) ON DELETE RESTRICT,
    CONSTRAINT fk_rooms_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users (user_id) ON DELETE SET NULL,
    INDEX idx_rooms_studio_status (studio_id, status),
    INDEX idx_rooms_review_status (review_status, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Bảng room_space_types: Liên kết phòng và loại hình không gian
CREATE TABLE IF NOT EXISTS room_space_types (
    room_id INT NOT NULL,
    space_type_id INT NOT NULL,
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (room_id, space_type_id),
    CONSTRAINT fk_rst_room FOREIGN KEY (room_id) REFERENCES rooms (room_id) ON DELETE CASCADE,
    CONSTRAINT fk_rst_type FOREIGN KEY (space_type_id) REFERENCES space_types (space_type_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Bảng room_amenities: Liên kết phòng và tiện ích
CREATE TABLE IF NOT EXISTS room_amenities (
    room_id INT NOT NULL,
    amenity_id INT NOT NULL,
    PRIMARY KEY (room_id, amenity_id),
    CONSTRAINT fk_ra_room FOREIGN KEY (room_id) REFERENCES rooms (room_id) ON DELETE CASCADE,
    CONSTRAINT fk_ra_amenity FOREIGN KEY (amenity_id) REFERENCES amenities (amenity_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Bảng room_images: Hình ảnh của phòng
CREATE TABLE IF NOT EXISTS room_images (
    image_id INT AUTO_INCREMENT PRIMARY KEY,
    room_id INT NOT NULL,
    image_url VARCHAR(255) NOT NULL,
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_images_room FOREIGN KEY (room_id) REFERENCES rooms (room_id) ON DELETE CASCADE,
    INDEX idx_room_images_sort (room_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Bảng room_rates: Bảng giá cho thuê phòng
CREATE TABLE IF NOT EXISTS room_rates (
    rate_id INT AUTO_INCREMENT PRIMARY KEY,
    room_id INT NOT NULL,
    rate_unit VARCHAR(20) NOT NULL,
    unit_minutes INT UNSIGNED NOT NULL,
    unit_price DECIMAL(12, 2) NOT NULL,
    minimum_units INT UNSIGNED NOT NULL DEFAULT 1,
    maximum_units INT UNSIGNED NULL,
    effective_from DATE NOT NULL,
    effective_to DATE NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_rates_unit CHECK (rate_unit IN ('hour', 'half_day', 'day', 'week', 'month', 'session')),
    CONSTRAINT chk_rates_unit_minutes CHECK (unit_minutes > 0),
    CONSTRAINT chk_rates_price CHECK (unit_price >= 0),
    CONSTRAINT chk_rates_min_units CHECK (minimum_units > 0),
    CONSTRAINT chk_rates_max_units CHECK (maximum_units IS NULL OR maximum_units >= minimum_units),
    CONSTRAINT chk_rates_date_range CHECK (effective_to IS NULL OR effective_to >= effective_from),
    CONSTRAINT chk_rates_status CHECK (status IN ('active', 'inactive')),
    CONSTRAINT fk_rates_room FOREIGN KEY (room_id) REFERENCES rooms (room_id) ON DELETE CASCADE,
    INDEX idx_room_rates_room_status (room_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Bảng equipment_categories: Danh mục thiết bị thuộc studio
CREATE TABLE IF NOT EXISTS equipment_categories (
    category_id INT AUTO_INCREMENT PRIMARY KEY,
    studio_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_eq_cat_studio FOREIGN KEY (studio_id) REFERENCES studios (studio_id) ON DELETE CASCADE,
    INDEX idx_eq_cat_studio (studio_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. Bảng equipments: Thiết bị và đạo cụ cho thuê
CREATE TABLE IF NOT EXISTS equipments (
    equipment_id INT AUTO_INCREMENT PRIMARY KEY,
    studio_id INT NOT NULL,
    category_id INT NOT NULL,
    name VARCHAR(150) NOT NULL,
    brand VARCHAR(100) NULL,
    description TEXT NULL,
    unit_price DECIMAL(12, 2) NOT NULL,
    pricing_unit VARCHAR(20) NOT NULL DEFAULT 'session',
    total_quantity INT UNSIGNED NOT NULL,
    image_url VARCHAR(255) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT chk_equipments_pricing_unit CHECK (pricing_unit IN ('session', 'hour')),
    CONSTRAINT chk_equipments_price CHECK (unit_price >= 0),
    CONSTRAINT chk_equipments_qty CHECK (total_quantity >= 0),
    CONSTRAINT chk_equipments_status CHECK (status IN ('active', 'maintenance', 'inactive')),
    CONSTRAINT fk_eq_studio FOREIGN KEY (studio_id) REFERENCES studios (studio_id) ON DELETE CASCADE,
    CONSTRAINT fk_eq_category FOREIGN KEY (category_id) REFERENCES equipment_categories (category_id) ON DELETE RESTRICT,
    INDEX idx_equipments_studio_status (studio_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12b. Bảng host_loyalty_policies: Chính sách ưu đãi khách quen riêng của Host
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. Bảng bookings: Đơn đặt phòng và lịch thuê
CREATE TABLE IF NOT EXISTS bookings (
    booking_id INT AUTO_INCREMENT PRIMARY KEY,
    booking_code VARCHAR(50) NOT NULL UNIQUE,
    room_id INT NOT NULL,
    customer_id INT NOT NULL,
    rate_id INT NOT NULL,
    booking_type VARCHAR(20) NOT NULL DEFAULT 'short_term',
    start_time DATETIME NOT NULL,
    end_time DATETIME NOT NULL,
    busy_start DATETIME NOT NULL,
    busy_end DATETIME NOT NULL,
    party_size INT UNSIGNED NOT NULL DEFAULT 1,
    rate_unit VARCHAR(20) NOT NULL,
    rental_units DECIMAL(8, 2) NOT NULL,
    room_unit_price DECIMAL(12, 2) NOT NULL,
    room_amount DECIMAL(12, 2) NOT NULL,
    equipment_amount DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    original_amount BIGINT NOT NULL DEFAULT 0,
    discount_amount BIGINT NOT NULL DEFAULT 0,
    discount_type VARCHAR(30) NULL,
    discount_funding_source VARCHAR(20) NULL,
    host_loyalty_policy_id BIGINT UNSIGNED NULL,
    membership_tier_snapshot VARCHAR(30) NULL,
    discount_snapshot JSON NULL,
    total_amount DECIMAL(12, 2) NOT NULL,
    deposit_amount DECIMAL(12, 2) NOT NULL,
    customer_name VARCHAR(100) NOT NULL,
    customer_phone VARCHAR(20) NOT NULL,
    customer_email VARCHAR(150) NOT NULL,
    note TEXT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    payment_status VARCHAR(24) NOT NULL DEFAULT 'unpaid',
    expires_at DATETIME NULL,
    completed_at DATETIME NULL,
    policy_snapshot JSON NULL,
    reschedule_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
    overtime_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    overtime_amount DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    request_key VARCHAR(100) NULL,
    request_hash CHAR(64) NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT chk_bookings_type CHECK (booking_type IN ('short_term', 'long_term')),
    CONSTRAINT chk_bookings_time_order CHECK (end_time > start_time),
    CONSTRAINT chk_bookings_busy_order CHECK (busy_end > busy_start),
    CONSTRAINT chk_bookings_party_size CHECK (party_size > 0),
    CONSTRAINT chk_bookings_rental_units CHECK (rental_units > 0),
    CONSTRAINT chk_bookings_total_amount CHECK (total_amount >= 0),
    CONSTRAINT chk_bookings_deposit_amount CHECK (deposit_amount >= 0),
    CONSTRAINT chk_bookings_status CHECK (status IN ('pending', 'confirmed', 'checked_in', 'completed', 'cancelled', 'rejected', 'expired')),
    CONSTRAINT chk_bookings_payment_status CHECK (payment_status IN ('unpaid', 'pending', 'deposit_paid', 'partially_paid', 'paid', 'failed', 'refund_pending', 'partially_refunded', 'refunded')),
    CONSTRAINT chk_bookings_pending_expires CHECK (status <> 'pending' OR expires_at IS NOT NULL),
    CONSTRAINT chk_bookings_completed_time CHECK (status <> 'completed' OR completed_at IS NOT NULL),
    CONSTRAINT fk_bookings_room FOREIGN KEY (room_id) REFERENCES rooms (room_id) ON DELETE RESTRICT,
    CONSTRAINT fk_bookings_customer FOREIGN KEY (customer_id) REFERENCES users (user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_bookings_rate FOREIGN KEY (rate_id) REFERENCES room_rates (rate_id) ON DELETE RESTRICT,
    CONSTRAINT fk_bk_host_loyalty_policy FOREIGN KEY (host_loyalty_policy_id) REFERENCES host_loyalty_policies (policy_id) ON DELETE SET NULL,
    INDEX idx_bookings_room_lookup (room_id, status, busy_start, busy_end),
    INDEX idx_bookings_expires (status, expires_at),
    INDEX idx_bookings_completed (status, completed_at),
    INDEX idx_bookings_customer (customer_id),
    INDEX idx_bookings_host_loyalty (host_loyalty_policy_id),
    UNIQUE KEY uq_booking_request (customer_id, request_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. Room reviews: one public rating per completed customer booking
CREATE TABLE IF NOT EXISTS room_reviews (
    review_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id INT NOT NULL,
    room_id INT NOT NULL,
    customer_id INT NOT NULL,
    rating TINYINT UNSIGNED NOT NULL,
    review_text VARCHAR(1200) NOT NULL DEFAULT '',
    status VARCHAR(20) NOT NULL DEFAULT 'published',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (review_id),
    UNIQUE KEY uq_room_reviews_booking (booking_id),
    KEY idx_room_reviews_public (room_id, status, created_at),
    CONSTRAINT chk_room_reviews_rating CHECK (rating BETWEEN 1 AND 5),
    CONSTRAINT chk_room_reviews_status CHECK (status IN ('published', 'hidden')),
    CONSTRAINT fk_room_reviews_booking FOREIGN KEY (booking_id) REFERENCES bookings (booking_id) ON DELETE CASCADE,
    CONSTRAINT fk_room_reviews_room FOREIGN KEY (room_id) REFERENCES rooms (room_id) ON DELETE CASCADE,
    CONSTRAINT fk_room_reviews_customer FOREIGN KEY (customer_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15. Bảng booking_details: Chi tiết thiết bị thuê kèm trong đơn
CREATE TABLE IF NOT EXISTS booking_details (
    detail_id INT AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    equipment_id INT NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    pricing_unit VARCHAR(20) NOT NULL,
    unit_price DECIMAL(12, 2) NOT NULL,
    equipment_hours DECIMAL(8, 2) NULL,
    subtotal DECIMAL(12, 2) NOT NULL,
    CONSTRAINT chk_bd_qty CHECK (quantity > 0),
    CONSTRAINT chk_bd_pricing_unit CHECK (pricing_unit IN ('session', 'hour')),
    CONSTRAINT chk_bd_unit_price CHECK (unit_price >= 0),
    CONSTRAINT chk_bd_subtotal CHECK (subtotal >= 0),
    CONSTRAINT fk_bd_booking FOREIGN KEY (booking_id) REFERENCES bookings (booking_id) ON DELETE CASCADE,
    CONSTRAINT fk_bd_equipment FOREIGN KEY (equipment_id) REFERENCES equipments (equipment_id) ON DELETE RESTRICT,
    INDEX idx_booking_details_eq_bk (equipment_id, booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 16. Bảng payments: Giao dịch thanh toán cọc/hoàn tất đơn
CREATE TABLE IF NOT EXISTS payments (
    payment_id INT AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    payment_type VARCHAR(20) NOT NULL,
    payment_method VARCHAR(50) NOT NULL DEFAULT 'sandbox_qr',
    amount DECIMAL(12, 2) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'success',
    transaction_code VARCHAR(100) NOT NULL UNIQUE,
    idempotency_key VARCHAR(100) NOT NULL UNIQUE,
    failure_reason VARCHAR(100) NULL,
    expires_at DATETIME NULL,
    callback_event_id VARCHAR(100) NULL,
    paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_payments_type CHECK (payment_type IN ('deposit', 'remaining', 'full')),
    CONSTRAINT chk_payments_status CHECK (status IN ('pending', 'success', 'failed')),
    -- A zero-value "remaining" settlement is valid when the deposit covered the full total.
    CONSTRAINT chk_payments_amount CHECK (amount >= 0),
    CONSTRAINT fk_payments_booking FOREIGN KEY (booking_id) REFERENCES bookings (booking_id) ON DELETE CASCADE,
    UNIQUE KEY uq_payments_callback_event (callback_event_id),
    INDEX idx_payments_lookup (booking_id, payment_type, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 17. Bảng audit_logs: Nhật ký hoạt động và kiểm toán hệ thống
CREATE TABLE IF NOT EXISTS audit_logs (
    log_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    action VARCHAR(50) NOT NULL,
    entity_type VARCHAR(50) NOT NULL,
    entity_id INT NOT NULL,
    metadata JSON NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE SET NULL,
    INDEX idx_audit_entity (entity_type, entity_id),
    INDEX idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 18. Bảng revoked_jwt_tokens: JWT tokens đã bị thu hồi (logout)
CREATE TABLE IF NOT EXISTS revoked_jwt_tokens (
    jti CHAR(64) NOT NULL PRIMARY KEY,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_revoked_jwt_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 19. Bảng api_rate_limits: Giới hạn tốc độ API theo bucket
CREATE TABLE IF NOT EXISTS api_rate_limits (
    bucket_key CHAR(64) NOT NULL PRIMARY KEY,
    scope VARCHAR(40) NOT NULL,
    window_started_at DATETIME NOT NULL,
    request_count INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX idx_api_rate_limits_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 20. Bảng studio_policies: Chính sách thanh toán và hủy đặt phòng của từng studio
CREATE TABLE IF NOT EXISTS studio_policies (
    studio_id INT PRIMARY KEY,
    payment_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 15,
    deposit_percent DECIMAL(5,2) NOT NULL DEFAULT 30.00,
    cancel_hours SMALLINT UNSIGNED NOT NULL DEFAULT 24,
    change_hours SMALLINT UNSIGNED NOT NULL DEFAULT 24,
    refund_tiers JSON NULL,
    overtime_per_30m INT UNSIGNED NOT NULL DEFAULT 0,
    open_hour TINYINT UNSIGNED NOT NULL DEFAULT 8,
    close_hour TINYINT UNSIGNED NOT NULL DEFAULT 22,
    buffer_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    minimum_advance_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 120,
    updated_by INT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT chk_policy_payment_minutes CHECK (payment_minutes BETWEEN 1 AND 1440),
    CONSTRAINT chk_policy_deposit_percent CHECK (deposit_percent BETWEEN 0 AND 100),
    CONSTRAINT chk_policy_hours CHECK (open_hour < close_hour AND close_hour <= 24),
    CONSTRAINT chk_policy_buffer CHECK (buffer_minutes <= 480),
    CONSTRAINT chk_policy_minimum_advance CHECK (minimum_advance_minutes <= 10080),
    CONSTRAINT fk_studio_policy_studio FOREIGN KEY (studio_id) REFERENCES studios(studio_id) ON DELETE CASCADE,
    CONSTRAINT fk_studio_policy_user FOREIGN KEY (updated_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 21. Bảng booking_refunds: Giao dịch hoàn tiền cho booking
CREATE TABLE IF NOT EXISTS booking_refunds (
    refund_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payment_id INT NOT NULL,
    booking_id INT NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'success',
    refund_type VARCHAR(20) NOT NULL DEFAULT 'full',
    reason VARCHAR(50) NOT NULL,
    initiated_by INT NULL,
    notes VARCHAR(255) NULL,
    transaction_code VARCHAR(100) NOT NULL UNIQUE,
    idempotency_key VARCHAR(100) NOT NULL UNIQUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_booking_refund_amount CHECK (amount > 0),
    CONSTRAINT chk_booking_refund_status CHECK (status IN ('pending','success','failed')),
    CONSTRAINT fk_booking_refund_payment FOREIGN KEY (payment_id) REFERENCES payments(payment_id) ON DELETE RESTRICT,
    CONSTRAINT fk_booking_refund_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE RESTRICT,
    CONSTRAINT fk_booking_refund_initiator FOREIGN KEY (initiated_by) REFERENCES users(user_id) ON DELETE SET NULL,
    INDEX idx_booking_refunds_payment (payment_id),
    INDEX idx_booking_refunds_booking (booking_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 22. Bảng notifications: Thông báo trong ứng dụng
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 23. Bảng password_reset_requests: Yêu cầu đặt lại mật khẩu chế độ sandbox
CREATE TABLE IF NOT EXISTS password_reset_requests (
    reset_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    code_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
    INDEX idx_password_reset_user_exp (user_id, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 24. Bảng host_financial_accounts: Tổng hợp số dư mô phỏng của Host
CREATE TABLE IF NOT EXISTS host_financial_accounts (
    host_id INT PRIMARY KEY,
    available_balance BIGINT NOT NULL DEFAULT 0,
    pending_balance BIGINT NOT NULL DEFAULT 0,
    total_revenue BIGINT NOT NULL DEFAULT 0,
    total_refunded BIGINT NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_host_fin_acc_user FOREIGN KEY (host_id) REFERENCES users (user_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 25. Bảng host_financial_transactions: Sổ cái giao dịch tài chính Host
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 26. Bảng membership_tiers: Hạng thành viên khách hàng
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 27. Bảng loyalty_settings: Cấu hình quy tắc tích điểm và ưu đãi toàn hệ thống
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 28. Bảng customer_loyalty_accounts: Tài khoản điểm và chi tiêu tích lũy của khách hàng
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 29. Bảng loyalty_point_transactions: Sổ cái biến động điểm thưởng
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 30. Bảng customer_favorites: Danh sách phòng Studio yêu thích của khách hàng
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 31. Bảng booking_drafts: Bản nháp đặt phòng tạo từ AI trợ lý (không giữ lịch/chưa thanh toán)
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 32. Bảng host_insight_conversations: Hội thoại trợ lý phân tích thông minh của Host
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 33. Bảng host_insight_messages: Tin nhắn trợ lý phân tích thông minh của Host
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



