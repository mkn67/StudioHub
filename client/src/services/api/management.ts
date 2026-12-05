import { apiRequest, ApiError } from "./client";

export type Scalar = string | number | boolean | null;
export type RecordData = Record<string, unknown>;
export type ResourcePage = { items: RecordData[]; page: number; limit: number };
export function record(value: unknown): RecordData {
  if (!value || typeof value !== "object" || Array.isArray(value)) throw new ApiError("Dữ liệu API không đúng cấu trúc đối tượng.", 200, "contract_error");
  return value as RecordData;
}
export function records(value: unknown): RecordData[] {
  if (!Array.isArray(value)) throw new ApiError("Dữ liệu API không đúng cấu trúc danh sách.", 200, "contract_error");
  return value.map(record);
}
export function nullableRecord(value: unknown): RecordData | null { return value === null ? null : record(value); }
export function applicationPage(value: unknown) {
  const data = record(value), pagination = record(data.pagination);
  if (!Number.isInteger(pagination.total_pages)) throw new ApiError("Phân trang hồ sơ không hợp lệ.", 200, "contract_error");
  return { items: records(data.items), pagination };
}
export function reportSeries(value: unknown) {
  const data = record(value);
  const series = records(data.series).map(row => {
    if (typeof row.date !== "string") throw new ApiError("Chuỗi báo cáo thiếu ngày.", 200, "contract_error");
    return { date: row.date, bookings: finiteNumber(row.bookings), revenue: finiteNumber(row.revenue) };
  });
  return { period: record(data.period), series };
}
export function hostOverview(value: unknown) {
  const data = record(value);
  const currentPeriod = data.current_period ? record(data.current_period) : null;
  return {
    statistics: statistics(data.statistics),
    upcoming_bookings: records(data.upcoming_bookings),
    today_bookings: Array.isArray(data.today_bookings) ? records(data.today_bookings) : [],
    attention_bookings: Array.isArray(data.attention_bookings) ? records(data.attention_bookings) : [],
    recent_activity: Array.isArray(data.recent_activity) ? records(data.recent_activity) : [],
    as_of: typeof data.as_of === "string" ? data.as_of : "",
    today_bookings_count: data.today_bookings_count !== undefined ? finiteNumber(data.today_bookings_count) : 0,
    upcoming_bookings_count: data.upcoming_bookings_count !== undefined ? finiteNumber(data.upcoming_bookings_count) : 0,
    awaiting_confirmation_count: data.awaiting_confirmation_count !== undefined ? finiteNumber(data.awaiting_confirmation_count) : 0,
    awaiting_checkin_count: data.awaiting_checkin_count !== undefined ? finiteNumber(data.awaiting_checkin_count) : 0,
    checked_in_count: data.checked_in_count !== undefined ? finiteNumber(data.checked_in_count) : 0,
    active_studios: data.active_studios !== undefined ? finiteNumber(data.active_studios) : 0,
    active_rooms: data.active_rooms !== undefined ? finiteNumber(data.active_rooms) : 0,
    published_rooms: data.published_rooms !== undefined ? finiteNumber(data.published_rooms) : 0,
    pending_review_rooms: data.pending_review_rooms !== undefined ? finiteNumber(data.pending_review_rooms) : 0,
    pending_settlement: data.pending_settlement !== undefined ? finiteNumber(data.pending_settlement) : 0,
    available_balance: data.available_balance !== undefined ? finiteNumber(data.available_balance) : 0,
    unresolved_bookings_count: data.unresolved_bookings_count !== undefined ? finiteNumber(data.unresolved_bookings_count) : 0,
    current_period: currentPeriod ? {
      from: text(currentPeriod.from, ""),
      to: text(currentPeriod.to, ""),
      total_bookings: finiteNumber(currentPeriod.total_bookings),
      successful_payments: finiteNumber(currentPeriod.successful_payments),
      successful_refunds: finiteNumber(currentPeriod.successful_refunds),
      net_customer_payments: finiteNumber(currentPeriod.net_customer_payments),
      host_realized_revenue: finiteNumber(currentPeriod.host_realized_revenue),
    } : null,
  };
}

export function adminOverview(value: unknown) {
  const data = record(value);
  const pending = record(data.pending_actions);
  const current = record(data.current_period);
  return {
    as_of: text(data.as_of, ""),
    active_customers: finiteNumber(data.active_customers),
    active_hosts: finiteNumber(data.active_hosts),
    locked_accounts: finiteNumber(data.locked_accounts),
    deactivated_accounts: finiteNumber(data.deactivated_accounts),
    published_studios: finiteNumber(data.published_studios),
    published_rooms: finiteNumber(data.published_rooms),
    today_bookings_count: finiteNumber(data.today_bookings_count),
    pending_actions: {
      host_applications: finiteNumber(pending.host_applications),
      room_reviews: finiteNumber(pending.room_reviews),
      refund_exceptions: finiteNumber(pending.refund_exceptions),
      identity_verifications: finiteNumber(pending.identity_verifications),
      legal_profiles: finiteNumber(pending.legal_profiles),
      total: finiteNumber(pending.total),
    },
    current_period: {
      from: text(current.from, ""),
      to: text(current.to, ""),
      total_bookings: finiteNumber(current.total_bookings),
      completed_bookings: finiteNumber(current.completed_bookings),
      successful_payments: finiteNumber(current.successful_payments),
      successful_refunds: finiteNumber(current.successful_refunds),
      net_customer_payments: finiteNumber(current.net_customer_payments),
      host_realized_revenue: finiteNumber(current.host_realized_revenue),
      pending_settlement: finiteNumber(current.pending_settlement),
    },
    recent_activity: Array.isArray(data.recent_activity) ? records(data.recent_activity) : [],
  };
}

export type FinancialReportSummary = ReturnType<typeof financialReportSummary>;

function nullableNumber(value: unknown): number | null {
  return value === null || value === undefined ? null : finiteNumber(value);
}

export function financialReportSummary(value: unknown) {
  const data = record(value);
  const scope = record(data.scope);
  const period = record(data.period);
  const prevPeriod = record(data.previous_period);
  const bookings = record(data.bookings);
  const fin = record(data.financials);
  const occ = record(data.occupancy);
  const comp = record(data.comparison);
  const prevComp = record(comp.previous);
  const ts = record(data.timestamp_definitions);

  return {
    timezone: text(data.timezone, "Asia/Ho_Chi_Minh"),
    generated_at: text(data.generated_at, ""),
    scope: {
      role: text(scope.role, "host") as "host" | "admin",
      host_id: nullableNumber(scope.host_id),
      studio_id: nullableNumber(scope.studio_id),
      host_name: typeof scope.host_name === "string" ? scope.host_name : null,
      studio_name: typeof scope.studio_name === "string" ? scope.studio_name : null,
      label: text(scope.label, ""),
    },
    period: { from: text(period.from, ""), to: text(period.to, ""), days: finiteNumber(period.days) },
    previous_period: { from: text(prevPeriod.from, ""), to: text(prevPeriod.to, ""), days: finiteNumber(prevPeriod.days) },
    timestamp_definitions: {
      bookings: text(ts.bookings, ""),
      completed_revenue: text(ts.completed_revenue, ""),
      payments: text(ts.payments, ""),
      refunds: text(ts.refunds, ""),
      settlement: text(ts.settlement, ""),
    },
    bookings: {
      total: finiteNumber(bookings.total),
      completed: finiteNumber(bookings.completed),
      cancelled: finiteNumber(bookings.cancelled),
      pending: finiteNumber(bookings.pending),
      confirmed: finiteNumber(bookings.confirmed),
      checked_in: finiteNumber(bookings.checked_in),
      rejected: finiteNumber(bookings.rejected),
      expired: finiteNumber(bookings.expired),
      cancellation_rate: nullableNumber(bookings.cancellation_rate),
      average_booking_value: finiteNumber(bookings.average_booking_value),
      average_duration_hours: finiteNumber(bookings.average_duration_hours),
    },
    financials: {
      original_booking_value: finiteNumber(fin.original_booking_value),
      membership_discount: finiteNumber(fin.membership_discount),
      host_loyalty_discount: finiteNumber(fin.host_loyalty_discount),
      total_discounts: finiteNumber(fin.total_discounts),
      customer_payable_amount: finiteNumber(fin.customer_payable_amount),
      successful_payments: finiteNumber(fin.successful_payments),
      successful_refunds: finiteNumber(fin.successful_refunds),
      net_customer_payments: finiteNumber(fin.net_customer_payments),
      platform_subsidies: finiteNumber(fin.platform_subsidies),
      settled_cash_revenue: finiteNumber(fin.settled_cash_revenue),
      host_realized_revenue: finiteNumber(fin.host_realized_revenue),
      completed_booking_revenue: finiteNumber(fin.completed_booking_revenue),
      refund_count: finiteNumber(fin.refund_count),
      pending_refund_count: finiteNumber(fin.pending_refund_count),
      failed_refund_count: finiteNumber(fin.failed_refund_count),
      pending_settlement: finiteNumber(fin.pending_settlement),
      available_balance: finiteNumber(fin.available_balance),
      account_total_revenue: finiteNumber(fin.account_total_revenue),
      account_total_refunded: finiteNumber(fin.account_total_refunded),
      unresolved_bookings_count: finiteNumber(fin.unresolved_bookings_count),
    },
    occupancy: {
      status: text(occ.status, "unavailable") as "available" | "unavailable",
      rate: nullableNumber(occ.rate),
      used_hours: finiteNumber(occ.used_hours),
      capacity_hours: finiteNumber(occ.capacity_hours),
      active_rooms: finiteNumber(occ.active_rooms),
      active_studios: finiteNumber(occ.active_studios),
    },
    comparison: {
      previous: {
        total_bookings: finiteNumber(prevComp.total_bookings),
        completed_bookings: finiteNumber(prevComp.completed_bookings),
        successful_payments: finiteNumber(prevComp.successful_payments),
        successful_refunds: finiteNumber(prevComp.successful_refunds),
        net_customer_payments: finiteNumber(prevComp.net_customer_payments),
        host_realized_revenue: finiteNumber(prevComp.host_realized_revenue),
      },
      bookings_change_pct: nullableNumber(comp.bookings_change_pct),
      completed_change_pct: nullableNumber(comp.completed_change_pct),
      payments_change_pct: nullableNumber(comp.payments_change_pct),
      net_cash_change_pct: nullableNumber(comp.net_cash_change_pct),
      realized_change_pct: nullableNumber(comp.realized_change_pct),
    },
    daily_series: records(data.daily_series).map(row => ({
      date: text(row.date, ""),
      bookings: finiteNumber(row.bookings),
      completed_bookings: finiteNumber(row.completed_bookings),
      cancelled_bookings: finiteNumber(row.cancelled_bookings),
      revenue: finiteNumber(row.revenue),
      successful_payments: finiteNumber(row.successful_payments),
      successful_refunds: finiteNumber(row.successful_refunds),
      net_customer_payments: finiteNumber(row.net_customer_payments),
      host_realized_revenue: finiteNumber(row.host_realized_revenue),
    })),
    room_performance: records(data.room_performance).map(row => ({
      room_id: finiteNumber(row.room_id),
      room_name: text(row.room_name, ""),
      studio_id: finiteNumber(row.studio_id),
      studio_name: text(row.studio_name, ""),
      status: text(row.status, ""),
      bookings: finiteNumber(row.bookings),
      completed_bookings: finiteNumber(row.completed_bookings),
      cancelled_bookings: finiteNumber(row.cancelled_bookings),
      successful_payments: finiteNumber(row.successful_payments),
      successful_refunds: finiteNumber(row.successful_refunds),
      net_customer_payments: finiteNumber(row.net_customer_payments),
      host_realized_revenue: finiteNumber(row.host_realized_revenue),
      completed_revenue: finiteNumber(row.completed_revenue),
      used_hours: finiteNumber(row.used_hours),
      capacity_hours: finiteNumber(row.capacity_hours),
      occupancy_rate: finiteNumber(row.occupancy_rate),
    })),
    studio_performance: records(data.studio_performance).map(row => ({
      studio_id: finiteNumber(row.studio_id),
      studio_name: text(row.studio_name, ""),
      host_id: finiteNumber(row.host_id),
      host_name: text(row.host_name, ""),
      status: text(row.status, ""),
      bookings: finiteNumber(row.bookings),
      completed_bookings: finiteNumber(row.completed_bookings),
      cancelled_bookings: finiteNumber(row.cancelled_bookings),
      successful_payments: finiteNumber(row.successful_payments),
      successful_refunds: finiteNumber(row.successful_refunds),
      net_customer_payments: finiteNumber(row.net_customer_payments),
      host_realized_revenue: finiteNumber(row.host_realized_revenue),
    })),
    host_performance: Array.isArray(data.host_performance) ? records(data.host_performance).map(row => ({
      host_id: finiteNumber(row.host_id),
      host_name: text(row.host_name, ""),
      studio_count: finiteNumber(row.studio_count),
      bookings: finiteNumber(row.bookings),
      completed_bookings: finiteNumber(row.completed_bookings),
      cancelled_bookings: finiteNumber(row.cancelled_bookings),
      successful_payments: finiteNumber(row.successful_payments),
      successful_refunds: finiteNumber(row.successful_refunds),
      net_customer_payments: finiteNumber(row.net_customer_payments),
      host_realized_revenue: finiteNumber(row.host_realized_revenue),
      pending_balance: finiteNumber(row.pending_balance),
      available_balance: finiteNumber(row.available_balance),
    })) : [],
  };
}
export function finiteNumber(value: unknown): number {
  if ((typeof value !== "string" && typeof value !== "number") || value === "" || !Number.isFinite(Number(value))) throw new ApiError("Số liệu API không hợp lệ.", 200, "contract_error");
  return Number(value);
}
export function statistics(value: unknown) {
  const data = record(value), period = record(data.period);
  if (typeof period.from !== "string" || typeof period.to !== "string") throw new ApiError("Báo cáo thiếu kỳ thời gian.", 200, "contract_error");
  return { total_bookings: finiteNumber(data.total_bookings), total_revenue: finiteNumber(data.total_revenue), occupancy_rate: finiteNumber(data.occupancy_rate), total_studios: finiteNumber(data.total_studios), total_rooms: finiteNumber(data.total_rooms), period: { from: period.from, to: period.to }, ...(data.total_customers === undefined ? {} : { total_customers: finiteNumber(data.total_customers) }) };
}
export function resourcePage(value: unknown): ResourcePage {
  const data = record(value);
  if (!Number.isInteger(data.page) || !Number.isInteger(data.limit)) throw new ApiError("API không trả phân trang hợp lệ.", 200, "contract_error");
  return { items: records(data.items), page: Number(data.page), limit: Number(data.limit) };
}
export function text(value: unknown, fallback = "—"): string {
  return typeof value === "string" || typeof value === "number" ? String(value) : fallback;
}
export function queryPath(path: string, params: Record<string, string | number | undefined>) {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) if (value !== undefined && value !== "") query.set(key, String(value));
  return `${path}${query.size ? `?${query}` : ""}`;
}
export function validateUpload(file: FormDataEntryValue | null, document = false): asserts file is File {
  const types = document ? ["application/pdf", "image/jpeg", "image/png"] : ["image/jpeg", "image/png", "image/webp"];
  if (!(file instanceof File) || !file.size || file.size > 5 * 1024 * 1024 || !types.includes(file.type))
    throw new Error(document ? "Chọn tài liệu PDF/JPG/PNG tối đa 5 MiB." : "Chọn ảnh JPG/PNG/WebP tối đa 5 MiB.");
}
export async function downloadContract(id: number | string): Promise<Blob> {
  if (!/^[1-9]\d*$/.test(String(id))) throw new ApiError("Mã hợp đồng không hợp lệ.", 0, "contract_error");
  const grant = record(await apiRequest(`/api/host/contracts/${id}/document-access`, { method: "POST" }));
  // Never forward a Bearer token to a URL supplied by a response on another origin.
  const path = text(grant.access_url, "");
  if (!new RegExp(`^/api/host/contracts/${id}/documents/[a-f0-9]{64}$`).test(path))
    throw new ApiError("Đường dẫn truy cập hợp đồng không hợp lệ.", 200, "contract_error");
  return apiRequest<Blob>(path, { responseType: "pdf" });
}
