export type ApiUser = {
    user_id: number;
    full_name: string;
    email: string;
    phone: string | null;
    date_of_birth?: string | null;
    address?: string | null;
    avatar_url?: string | null;
    role: "customer" | "host" | "admin";
    status?: string;
    deactivated_at?: string | null;
    deactivation_reason?: string | null;
};
export type Rate = {
    rate_id: number;
    rate_unit: string;
    unit_price: number;
    unit_minutes: number;
    minimum_units: number;
    maximum_units: number | null;
};
export type ApiRoom = {
    room_id: number;
    studio_id: number;
    name: string;
    status?: string;
    description: string | null;
    area: number;
    ceiling_height?: number | null;
    capacity: number;
    rules?: string | null;
    thumbnail_url: string | null;
    studio: {
        name: string;
        description?: string | null;
        address: string;
        district: string;
        city: string;
        phone?: string | null;
        public_email?: string | null;
        host_name?: string | null;
        host_email?: string | null;
        host_phone?: string | null;
        host_avatar_url?: string | null;
        cover_url?: string | null;
        host_bio?: string | null;
        is_demo_profile?: boolean;
    };
    images?: {
        image_url: string;
        alt?: string;
        source_url?: string;
    }[];
    media_notice?: string | null;
    video_reference?: { url: string; label: string; kind: "reference-not-room-tour" } | null;
    rates?: Rate[];
    policy?: {
        payment_minutes: number;
        deposit_percent: number;
        cancel_hours: number;
        change_hours: number;
        overtime_per_30m: number;
        open_hour: number;
        close_hour: number;
        buffer_minutes: number;
        minimum_advance_minutes: number;
    } | null;
    amenities?: { amenity_id: number; name: string }[];
    soundproof_level?: string | null;
    power_specs?: string | null;
    space_types?: { space_type_id: number; name: string; category?: string | null; description?: string | null }[];
    primary_space_type?: { space_type_id: number; name: string; category?: string | null; description?: string | null } | null;
    display_rate?: {
        unit_price: number;
        rate_unit: string;
        unit_minutes?: number;
    } | null;
    review_summary?: { average_rating: number; review_count: number };
};
export type EquipmentItem = {
    equipment_id: number;
    name: string;
    unit_price: number;
    pricing_unit: string;
    total_quantity: number;
    status: string;
};
export type ApiPaymentRecord = {
    payment_id: number;
    payment_type: string;
    payment_method?: string;
    amount: number;
    status: string;
    transaction_code?: string;
    provider_transaction_code?: string | null;
    failure_reason?: string | null;
    idempotency_key?: string | null;
    paid_at?: string | null;
    created_at?: string;
};
export type ApiRefundRecord = {
    refund_id: number;
    payment_id: number;
    booking_id?: number;
    amount: number;
    status: string;
    refund_type?: string;
    reason: string;
    notes?: string | null;
    transaction_code: string;
    payment_type?: string;
    payment_transaction_code?: string;
    created_at: string;
};
export type ApiBooking = {
    booking_id: number;
    booking_code: string;
    room_name: string;
    studio_name: string;
    status: string;
    payment_status?: string;
    start_time: string;
    end_time: string;
    expires_at: string | null;
    completed_at?: string | null;
    total_amount: number;
    deposit_amount: number;
    room_amount: number;
    equipment_amount: number;
    original_amount?: number;
    discount_amount?: number;
    discount_type?: string | null;
    discount_funding_source?: string | null;
    membership_tier?: string | null;
    host_loyalty_policy_id?: number | null;
    discount_label?: string | null;
    paid_total?: number;
    refunded_total?: number;
    remaining_amount?: number;
    refundable_amount?: number;
    reschedule_count?: number;
    overtime_minutes?: number;
    overtime_amount?: number;
    change_hours?: number;
    overtime_per_30m?: number;
    payments?: ApiPaymentRecord[];
    refunds?: ApiRefundRecord[];
};
export type HostFinanceSummary = {
    host_id: number;
    available_balance: number;
    pending_balance: number;
    total_revenue: number;
    total_gross_payments: number;
    total_refunded: number;
    reconciled: boolean;
    is_simulation: boolean;
    insufficient_balance_policy: string;
    updated_at: string | null;
};
export type HostFinanceTransaction = {
    transaction_id: number;
    host_id: number;
    studio_id: number | null;
    studio_name?: string | null;
    booking_id: number | null;
    booking_code?: string | null;
    booking_status?: string | null;
    booking_payment_status?: string | null;
    payment_id: number | null;
    payment_transaction_code?: string | null;
    payment_type?: string | null;
    refund_id: number | null;
    refund_transaction_code?: string | null;
    refund_reason?: string | null;
    refund_type?: string | null;
    transaction_type: string;
    amount: number;
    pending_delta: number;
    available_delta: number;
    pending_balance_after: number;
    available_balance_after: number;
    status: string;
    idempotency_key: string;
    description: string;
    metadata?: Record<string, unknown> | null;
    created_at: string;
};
export type HostFinanceTransactionPage = {
    items: HostFinanceTransaction[];
    total_items: number;
    total_pages: number;
    page: number;
    limit: number;
};
export type HostRefundHistoryItem = ApiRefundRecord & {
    booking_code?: string;
    booking_status?: string;
    booking_payment_status?: string;
    room_name?: string;
    studio_name?: string;
    payment_amount?: number;
};
export type HostRefundHistoryPage = {
    items: HostRefundHistoryItem[];
    total_items: number;
    total_pages: number;
    page: number;
    limit: number;
};
export type BookingPage = {
    items: ApiBooking[];
    total_pages: number;
    page: number;
    total_items: number;
};
export type Quote = {
    available: boolean;
    start_time: string;
    end_time: string;
    busy_end: string;
    policy?: {
        open_hour: number;
        close_hour: number;
        buffer_minutes: number;
        minimum_advance_minutes: number;
        deposit_percent: number;
        cancel_hours: number;
        change_hours?: number;
        overtime_per_30m?: number;
        refund_tiers: { hours: number; percent: number }[];
    };
    pricing: {
        rate_unit?: string;
        rental_units?: number;
        room_unit_price?: number;
        original_amount?: number;
        discount_amount?: number;
        discount_type?: string | null;
        discount_funding_source?: string | null;
        membership_tier?: string | null;
        host_loyalty_policy_id?: number | null;
        discount_label?: string | null;
        total_amount: number;
        deposit_amount: number;
        remaining_amount?: number;
        room_amount: number;
        equipment_amount: number;
        equipments?: {
            equipment_id: number;
            name: string;
            quantity: number;
            pricing_unit: string;
            unit_price: number;
            equipment_hours?: number | null;
            subtotal: number;
        }[];
    };
    eligible_benefits?: {
        allow_stacking: boolean;
        membership: { tier_code: string; label: string; discount_amount: number } | null;
        host_loyalty: { policy_id: number; label: string; discount_amount: number; completed_bookings: number } | null;
    } | null;
};
export type LoyaltyTier = {
    tier_code: string;
    display_name: string;
    min_spending: number;
    discount_percent: number;
    max_discount_amount: number | null;
    status?: string;
};
export type LoyaltyPointTransaction = {
    transaction_id: number;
    customer_id: number;
    customer_email?: string;
    customer_name?: string;
    transaction_type: string;
    points_delta: number;
    balance_after: number;
    booking_id?: number | null;
    booking_code?: string | null;
    description: string;
    created_at: string;
};
export type CustomerLoyaltySummary = {
    customer_id: number;
    tier_code: string;
    tier_name: string;
    tier_discount_percent: number;
    tier_max_discount_amount: number | null;
    lifetime_eligible_spending: number;
    points_balance: number;
    available_points: number;
    points_deficit: number;
    total_points_earned: number;
    total_points_redeemed: number;
    next_tier: (LoyaltyTier & { remaining_spending: number }) | null;
    progress_percent: number;
    vnd_per_point: number;
    tiers: LoyaltyTier[];
    transactions: LoyaltyPointTransaction[];
};
export type HostLoyaltyPolicy = {
    policy_id: number;
    host_id: number;
    studio_id: number | null;
    studio_name?: string | null;
    room_id: number | null;
    room_name?: string | null;
    name: string;
    description?: string | null;
    min_completed_bookings: number;
    min_host_spending: number;
    discount_type: "percentage" | "fixed";
    discount_value: number;
    max_discount_amount: number | null;
    starts_at?: string | null;
    expires_at?: string | null;
    status: "active" | "inactive";
    used_bookings_count?: number;
    total_discount_impact?: number;
};
export type HostLoyaltyResponse = {
    loyalty_policies: HostLoyaltyPolicy[];
    discount_impact: {
        discounted_bookings: number;
        host_funded_discounts: number;
        platform_subsidized_discounts: number;
        returning_customer_discounts: number;
    };
};
export type CalendarData = {
    busy_slots: {
        busy_start: string;
        busy_end: string;
    }[];
};
export const unitLabels: Record<string, string> = { hour: "giờ", half_day: "nửa ngày", day: "ngày", week: "tuần", month: "tháng", session: "buổi" };
export const bookingLabels: Record<string, string> = { pending: "Đang xử lý", confirmed: "Đã xác nhận", checked_in: "Đã nhận phòng", completed: "Hoàn thành", cancelled: "Đã hủy", rejected: "Đã từ chối", expired: "Hết hạn" };
export const paymentStatusLabels: Record<string, string> = {
    unpaid: "Chưa thanh toán",
    pending: "Đang xử lý thanh toán",
    deposit_paid: "Đã cọc",
    partially_paid: "Đã đặt cọc",
    paid: "Đã thanh toán",
    failed: "Thanh toán thất bại",
    refund_pending: "Đang chờ hoàn tiền",
    partially_refunded: "Đã hoàn một phần",
    refunded: "Đã hoàn tiền (sandbox)",
};
export const paymentTypeLabels: Record<string, string> = { deposit: "Tiền cọc", remaining: "Phần còn lại", full: "Thanh toán đủ", refund: "Hoàn tiền" };
export const paymentRecordStatusLabels: Record<string, string> = { pending: "Đang xử lý", success: "Thành công", failed: "Thất bại" };
export const refundStatusLabels: Record<string, string> = { pending: "Đang chờ hoàn", success: "Đã hoàn tiền", failed: "Hoàn tiền thất bại" };
export const financeTransactionTypeLabels: Record<string, string> = {
    booking_payment: "Thu tiền đơn thuê",
    settlement: "Quyết toán doanh thu",
    refund: "Hoàn tiền cho khách",
    refund_reversal: "Đảo giao dịch hoàn tiền",
    adjustment: "Điều chỉnh số dư",
    platform_subsidy: "Trợ giá ưu đãi nền tảng",
    subsidy_reversal: "Điều chỉnh trợ giá sau hoàn tiền",
};
export const loyaltyTransactionLabels: Record<string, string> = {
    EARN: "Tích điểm đơn hoàn thành",
    REFUND_ADJUSTMENT: "Điều chỉnh sau hoàn tiền",
    ADMIN_ADJUSTMENT: "Điều chỉnh quản trị",
    EXPIRATION: "Điểm hết hạn",
};
export function createIdempotencyKey(prefix = "req"): string {
    const cleanPrefix = prefix.replace(/[^A-Za-z0-9_-]/g, "").slice(0, 12) || "req";
    const randomPart = typeof globalThis.crypto !== "undefined" && typeof globalThis.crypto.randomUUID === "function"
        ? globalThis.crypto.randomUUID()
        : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
    return `${cleanPrefix}_${randomPart}`.slice(0, 96);
}
export function vnTimestamp(value: string) {
    const normalized = value.replace(" ", "T");
    return new Date(/(?:Z|[+-]\d\d:\d\d)$/.test(normalized) ? normalized : normalized + "+07:00");
}
export function formatApiTime(value: string) {
    return vnTimestamp(value).toLocaleString("vi-VN", { timeZone: "Asia/Ho_Chi_Minh" });
}
export function sqlVietnamTime(date: Date) {
    if (!Number.isFinite(date.getTime()))
        throw new Error("Ngày giờ không hợp lệ.");
    return new Date(date.getTime() + 7 * 3600000).toISOString().slice(0, 19).replace("T", " ");
}
export type LocationAreaOption = {
    key: string;
    district: string;
    city: string;
    label: string;
    value: string;
    room_count: number;
    studio_count: number;
};
export type LocationsResponse = {
    items: LocationAreaOption[];
    cities: { city: string; room_count: number; studio_count: number }[];
};
export type RecommendedRoom = ApiRoom & {
    recommendation_reasons?: string[];
    favorited_at?: string | null;
    booking_history?: {
        bookings_count: number;
        last_booked_at: string;
        last_booking_id: number | null;
        last_booking_code: string | null;
        last_booking_status: string | null;
    };
};
export type CompareRoomItem = ApiRoom & {
    equipments?: {
        equipment_id: number;
        name: string;
        category: string;
        unit_price: number;
        pricing_unit: string;
        total_quantity: number;
    }[];
    equipments_count?: number;
};
export type CompareRoomsResponse = {
    items: CompareRoomItem[];
    count: number;
    unavailable_ids: number[];
};
export type CustomerFavoritesResponse = {
    items: RecommendedRoom[];
    room_ids: number[];
    total: number;
};
export function rentalRange(date: string, time: string, units: number, rate: Rate) {
    const minutes = Number(rate.unit_minutes);
    if (!Number.isInteger(units) || units < Math.max(1, Number(rate.minimum_units)) ||
        (rate.maximum_units != null && units > Number(rate.maximum_units)) || !Number.isFinite(minutes) || minutes <= 0)
        throw new Error("Thời lượng không phù hợp với bảng giá.");
    const start = vnTimestamp(`${date} ${time}:00`);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date) || !/^\d{2}:\d{2}$/.test(time) || sqlVietnamTime(start).slice(0, 16) !== `${date} ${time}`)
        throw new Error("Ngày giờ không hợp lệ.");
    return { start_time: sqlVietnamTime(start), end_time: sqlVietnamTime(new Date(start.getTime() + minutes * units * 60000)) };
}
