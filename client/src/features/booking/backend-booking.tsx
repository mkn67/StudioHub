"use client";
import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useApiSession } from "@/components/api-session";
import { ApiMessage, useApiAction } from "@/components/api-ui";
import { apiRequest, ApiError } from "@/services/api/client";
import { useResource } from "@/services/api/use-resource";
import type { ApiRoom, EquipmentItem, Quote, ApiBooking, BookingPage, CalendarData } from "@/services/api/contracts";
import {
    rentalRange,
    sqlVietnamTime,
    formatApiTime,
    vnTimestamp,
    bookingLabels,
    unitLabels,
    paymentStatusLabels,
    paymentTypeLabels,
    paymentRecordStatusLabels,
    refundStatusLabels,
    createIdempotencyKey,
} from "@/services/api/contracts";
import { money } from "@/domain/models";

function paymentStatusFor(booking: ApiBooking): string {
    if (booking.payment_status) return booking.payment_status;
    const successful = booking.payments?.filter(payment => payment.status === "success") ?? [];
    if (!successful.length) return "unpaid";
    if (successful.some(payment => ["remaining", "full"].includes(payment.payment_type))) return "paid";
    return "deposit_paid";
}

function localSqlDate(value: Date) {
    return new Intl.DateTimeFormat("sv-SE", { timeZone: "Asia/Ho_Chi_Minh", year: "numeric", month: "2-digit", day: "2-digit" }).format(value);
}

function monthBounds(month: string) {
    const [year, monthNumber] = month.split("-").map(Number);
    const lastDay = new Date(Date.UTC(year, monthNumber, 0)).getUTCDate();
    return { from: `${month}-01`, to: `${month}-${String(lastDay).padStart(2, "0")}` };
}

function monthGrid(month: string) {
    const [year, monthNumber] = month.split("-").map(Number);
    const daysInMonth = new Date(Date.UTC(year, monthNumber, 0)).getUTCDate();
    const firstWeekday = (new Date(Date.UTC(year, monthNumber - 1, 1)).getUTCDay() + 6) % 7;
    return Array.from({ length: 42 }, (_, index) => {
        const day = index - firstWeekday + 1;
        if (day < 1 || day > daysInMonth) return null;
        return `${month}-${String(day).padStart(2, "0")}`;
    });
}

function shiftMonth(month: string, amount: number) {
    const [year, monthNumber] = month.split("-").map(Number);
    return new Date(Date.UTC(year, monthNumber - 1 + amount, 1)).toISOString().slice(0, 7);
}

function suggestAvailableStarts(
    date: string,
    selectedTime: string,
    durationMinutes: number,
    busySlots: CalendarData["busy_slots"],
    policy?: { open_hour?: number; close_hour?: number; buffer_minutes?: number } | null
) {
    const openHour = policy?.open_hour ?? 8;
    const closeHour = policy?.close_hour ?? 22;
    const bufferMinutes = policy?.buffer_minutes ?? 30;
    const suggestions: { date: string; time: string; label: string }[] = [];
    const base = vnTimestamp(`${date} 00:00:00`);
    const selectedStart = vnTimestamp(`${date} ${selectedTime}:00`).getTime();
    for (let dayOffset = 0; dayOffset < 14 && suggestions.length < 4; dayOffset++) {
        const day = localSqlDate(new Date(base.getTime() + dayOffset * 86400000));
        for (let hour = openHour; hour < closeHour && suggestions.length < 4; hour++) {
            const time = `${String(hour).padStart(2, "0")}:00`;
            const start = vnTimestamp(`${day} ${time}:00`);
            const end = new Date(start.getTime() + durationMinutes * 60000);
            const close = new Date(vnTimestamp(`${day} 00:00:00`).getTime() + closeHour * 3600000);
            if (start <= new Date() || start.getTime() < selectedStart || end > close) continue;
            const busyEnd = new Date(end.getTime() + bufferMinutes * 60000);
            const overlaps = busySlots.some(slot => vnTimestamp(slot.busy_start).getTime() < busyEnd.getTime() && vnTimestamp(slot.busy_end).getTime() > start.getTime());
            if (!overlaps && !(day === date && time === selectedTime)) suggestions.push({ date: day, time, label: `${day} · ${time}` });
        }
    }
    return suggestions;
}

export function BackendBookingWizard({ id, embedded = false }: { id: string; embedded?: boolean }) {
    const room = useResource<ApiRoom>(`/api/rooms/${encodeURIComponent(id)}`);
    const session = useApiSession();
    const router = useRouter();
    const equipment = useResource<EquipmentItem[]>(room.data ? `/api/equipments?studio_id=${room.data.studio_id}` : null);
    const draftKey = `studiohub.api-booking-draft.${id}`;
    const idempotencyStorageKey = `studiohub.api-booking-request.${id}`;
    const [selection, setSelection] = useState<Record<string, string>>({});
    const [draftReady, setDraftReady] = useState(false);
    const [serverDraftId, setServerDraftId] = useState<string | null>(null);
    const [draftBanner, setDraftBanner] = useState<{
        status: "loading" | "ready" | "error";
        notice?: string;
        liveAvailable?: boolean;
        unavailabilityReason?: string | null;
        priceChanged?: boolean;
        previousTotal?: number;
        currentTotal?: number;
        alternatives?: { date?: string; start_time: string; end_time: string }[];
        errorMessage?: string;
    } | null>(null);
    const [quote, setQuote] = useState<{ key: string; value: Quote } | null>(null);
    const [quoteError, setQuoteError] = useState<{ key: string; message: string } | null>(null);
    const [suggestions, setSuggestions] = useState<{ date: string; time: string; label: string }[]>([]);
    const [quotingKey, setQuotingKey] = useState<string | null>(null);
    const [defaultDate] = useState(() => sqlVietnamTime(new Date(Date.now() + 86400000)).slice(0, 10));
    const [calendarMonth, setCalendarMonth] = useState(() => defaultDate.slice(0, 7));
    const action = useApiAction();
    const r = room.data;
    const bounds = monthBounds(calendarMonth);
    const calendar = useResource<CalendarData>(r ? `/api/rooms/${encodeURIComponent(id)}/calendar?from=${bounds.from}&to=${bounds.to}` : null);
    const values: Record<string, string> = {
        date: defaultDate, time: "09:00", units: String(r?.rates?.[0]?.minimum_units ?? 1), party_size: "1",
        rate_id: String(r?.rates?.[0]?.rate_id ?? ""), benefit_type: "none", host_loyalty_policy_id: "", ...selection
    };
    const rate = r?.rates?.find(item => item.rate_id === Number(values.rate_id));
    const units = Number(values.units);
    const selectionKey = JSON.stringify(values);
    const currentQuote = quote?.key === selectionKey ? quote.value : null;
    const currentQuoteError = quoteError?.key === selectionKey ? quoteError.message : "";
    const quoting = quotingKey === selectionKey;
    const change = (key: string, value: string) => {
        if (key === "date" && /^\d{4}-\d{2}-\d{2}$/.test(value)) setCalendarMonth(value.slice(0, 7));
        setSelection(previous => ({ ...previous, [key]: value }));
    };
    const calendarDays = monthGrid(calendarMonth);
    const selectedMonthTitle = new Intl.DateTimeFormat("vi-VN", { month: "long", year: "numeric", timeZone: "Asia/Ho_Chi_Minh" })
        .format(new Date(`${calendarMonth}-01T12:00:00+07:00`));
    const today = localSqlDate(new Date());
    const busyDates = new Set((calendar.data?.busy_slots ?? []).flatMap(slot => {
        const start = vnTimestamp(slot.busy_start).getTime();
        const end = vnTimestamp(slot.busy_end).getTime();
        const dates: string[] = [];
        for (let cursor = new Date(`${bounds.from}T00:00:00+07:00`); localSqlDate(cursor) <= bounds.to; cursor = new Date(cursor.getTime() + 86400000)) {
            const date = localSqlDate(cursor);
            const dayStart = vnTimestamp(`${date} 00:00:00`).getTime();
            const dayEnd = dayStart + 86400000;
            if (start < dayEnd && end > dayStart) dates.push(date);
        }
        return dates;
    }));
    const payload = () => {
        if (!r || !rate) throw new Error("Phòng chưa có bảng giá khả dụng.");
        const benefitType = values.benefit_type;
        const base: {
            room_id: number;
            rate_id: number;
            start_time: string;
            end_time: string;
            party_size: number;
            equipments: { equipment_id: number; quantity: number }[];
            benefit_type?: "membership" | "host_loyalty" | "none";
            host_loyalty_policy_id?: number;
        } = {
            room_id: r.room_id,
            rate_id: rate.rate_id,
            ...rentalRange(values.date, values.time, units, rate),
            party_size: Number(values.party_size),
            equipments: (equipment.data ?? [])
                .filter(item => ["available", "active"].includes(item.status) && Number(values[`equipment:${item.equipment_id}`]) > 0)
                .map(item => ({ equipment_id: item.equipment_id, quantity: Number(values[`equipment:${item.equipment_id}`]) }))
        };
        if (benefitType === "none") {
            base.benefit_type = "none";
        } else if (benefitType === "membership") {
            base.benefit_type = "membership";
        } else if (benefitType === "host_loyalty" && Number(values.host_loyalty_policy_id) > 0) {
            base.benefit_type = "host_loyalty";
            base.host_loyalty_policy_id = Number(values.host_loyalty_policy_id);
        }
        return base;
    };
    let preview = "";
    try {
        if (rate) {
            const range = rentalRange(values.date, values.time, units, rate);
            preview = `${formatApiTime(range.start_time)} – ${formatApiTime(range.end_time)}`;
        }
    } catch { /* The quote below shows the actionable validation message. */ }

    useEffect(() => {
        const searchParams = typeof window !== "undefined" ? new URLSearchParams(window.location.search) : null;
        const urlDraftId = searchParams?.get("draftId") ?? "";
        const hasServerDraft = /^[a-f0-9]{32,64}$/.test(urlDraftId);

        if (hasServerDraft) {
            if (!session.ready) return;
            if (!session.user) {
                router.replace(`/login?returnTo=${encodeURIComponent(`/rooms/${id}/book?draftId=${urlDraftId}`)}`);
                return;
            }
            let active = true;
            const loadTimer = window.setTimeout(() => {
                if (active) setDraftBanner({ status: "loading" });
            }, 0);
            void apiRequest<{
                draft_id: string;
                room_id: number;
                rate_id: number;
                start_time: string;
                end_time: string;
                party_size: number;
                equipments: { equipment_id: number; quantity: number }[];
                benefit_type?: string;
                host_loyalty_policy_id?: number | null;
                previous_quote?: { total_amount?: number; rental_units?: number } | null;
                current_quote?: { total_amount?: number; rental_units?: number } | null;
                price_changed?: boolean;
                live_available?: boolean;
                unavailability_reason?: string | null;
                alternatives?: { date?: string; start_time: string; end_time: string }[];
                availability_notice?: string;
            }>(`/api/booking-drafts/${encodeURIComponent(urlDraftId)}`)
                .then(data => {
                    if (!active) return;
                    const unitsValue = data.current_quote?.rental_units ?? data.previous_quote?.rental_units ?? 1;
                    const draftDate = data.start_time.slice(0, 10);
                    const nextSelection: Record<string, string> = {
                        rate_id: String(data.rate_id),
                        date: draftDate,
                        time: data.start_time.slice(11, 16),
                        units: String(Math.max(1, Number(unitsValue) || 1)),
                        party_size: String(Math.max(1, Number(data.party_size) || 1)),
                        benefit_type: data.benefit_type === "membership" || data.benefit_type === "host_loyalty" ? data.benefit_type : "none",
                        host_loyalty_policy_id: data.host_loyalty_policy_id ? String(data.host_loyalty_policy_id) : "",
                    };
                    for (const eq of data.equipments ?? []) {
                        if (eq && Number(eq.equipment_id) > 0 && Number(eq.quantity) > 0) {
                            nextSelection[`equipment:${eq.equipment_id}`] = String(eq.quantity);
                        }
                    }
                    setSelection(nextSelection);
                    if (/^\d{4}-\d{2}-\d{2}$/.test(draftDate)) setCalendarMonth(draftDate.slice(0, 7));
                    setServerDraftId(data.draft_id);
                    setDraftBanner({
                        status: "ready",
                        notice: data.availability_notice,
                        liveAvailable: data.live_available !== false,
                        unavailabilityReason: data.unavailability_reason ?? null,
                        priceChanged: Boolean(data.price_changed),
                        previousTotal: Number(data.previous_quote?.total_amount ?? 0),
                        currentTotal: Number(data.current_quote?.total_amount ?? 0),
                        alternatives: data.alternatives ?? [],
                    });
                    setDraftReady(true);
                })
                .catch(error => {
                    if (!active) return;
                    setDraftBanner({
                        status: "error",
                        errorMessage: error instanceof Error ? error.message : "Không thể tải bản nháp đặt phòng.",
                    });
                    setDraftReady(true);
                });
            return () => {
                active = false;
                window.clearTimeout(loadTimer);
            };
        }

        const timer = window.setTimeout(() => {
            try {
                const draft: unknown = JSON.parse(window.sessionStorage.getItem(draftKey) ?? "{}");
                if (draft && typeof draft === "object" && !Array.isArray(draft)) {
                    const restored = Object.fromEntries(Object.entries(draft).filter(([key, value]) =>
                        /^(date|time|units|party_size|rate_id|benefit_type|host_loyalty_policy_id|equipment:\d+)$/.test(key) && typeof value === "string"
                    ));
                    setSelection(restored);
                    if (typeof restored.date === "string" && /^\d{4}-\d{2}-\d{2}$/.test(restored.date)) setCalendarMonth(restored.date.slice(0, 7));
                }
            } catch { /* Draft storage is optional. */ }
            setDraftReady(true);
        }, 0);
        return () => window.clearTimeout(timer);
    }, [draftKey, id, router, session.ready, session.user]);

    useEffect(() => {
        if (!draftReady) return;
        try { window.sessionStorage.setItem(draftKey, JSON.stringify(selection)); }
        catch { /* Draft storage is optional. */ }
    }, [draftKey, draftReady, selection]);

    useEffect(() => {
        if (!draftReady || !r || !rate || equipment.loading || equipment.error) return;
        let active = true;
        const timer = window.setTimeout(() => {
            setQuotingKey(selectionKey);
            setQuoteError(null);
            setSuggestions([]);
            let body: ReturnType<typeof payload>;
            try { body = payload(); }
            catch (error) {
                if (active) {
                    setQuoteError({ key: selectionKey, message: error instanceof Error ? error.message : "Lựa chọn chưa hợp lệ." });
                    setQuotingKey(null);
                }
                return;
            }
            void apiRequest<Quote>("/api/bookings/check-availability", { method: "POST", body })
                .then(result => {
                    if (!active) return;
                    if (!result.available) {
                        setQuoteError({ key: selectionKey, message: "Khung giờ này đã có người đặt. Hãy chọn giờ hoặc ngày khác." });
                        setQuote(null);
                    } else {
                        setQuote({ key: selectionKey, value: result });
                    }
                })
                .catch(async error => {
                    if (active) {
                        setQuote(null);
                        setQuoteError({ key: selectionKey, message: error instanceof Error ? error.message : "Không thể kiểm tra giá và lịch trống." });
                    }
                    if (active && error instanceof ApiError && error.status === 409) {
                        try {
                            const from = values.date;
                            const to = localSqlDate(new Date(vnTimestamp(`${from} 00:00:00`).getTime() + 13 * 86400000));
                            const calendar = await apiRequest<CalendarData>(`/api/rooms/${encodeURIComponent(id)}/calendar?from=${from}&to=${to}`);
                            const durationMinutes = rate ? Number(rate.unit_minutes) * units : 0;
                            const next = suggestAvailableStarts(from, values.time, durationMinutes, calendar.busy_slots, r.policy);
                            if (active) setSuggestions(next);
                        } catch { /* Suggestions are optional; the customer can still choose another time manually. */ }
                    }
                })
                .finally(() => { if (active) setQuotingKey(null); });
        }, 400);
        return () => { active = false; window.clearTimeout(timer); };
        // The serialized selection includes every quote input; a changed choice invalidates the old quote.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [selectionKey, r, equipment.loading, equipment.error, draftReady]);

    return <div className={embedded ? "booking-flow booking-flow-embedded" : "container account-page booking-flow"}>
        <header className="booking-flow-heading">
            <p className="booking-eyebrow">Đặt không gian · {r?.studio.name ?? "Studio"}</p>
            {embedded ? <h3>{r?.name ?? "Đặt phòng Studio"}</h3> : <h1>{r?.name ?? "Đặt phòng Studio"}</h1>}
            <p>Chọn gói thuê và thiết bị. Lịch trống cùng tổng tiền sẽ được máy chủ kiểm tra tự động.</p>
        </header>
        <ApiMessage loading={room.loading || equipment.loading} error={room.error || equipment.error}/>
        {draftBanner && (
            <section className={`surface booking-draft-banner${draftBanner.status === "error" || draftBanner.liveAvailable === false ? " is-warning" : ""}`} role="status" style={{ marginBottom: "1rem", padding: "0.9rem 1rem", borderLeft: "4px solid var(--brand)" }}>
                {draftBanner.status === "loading" && <p>Đang nạp bản nháp từ Trợ lý AI và kiểm tra lại lịch trống, giá trực tiếp…</p>}
                {draftBanner.status === "error" && <p><strong>Không thể dùng bản nháp:</strong> {draftBanner.errorMessage} Bạn vẫn có thể chọn lại ngày giờ bên dưới.</p>}
                {draftBanner.status === "ready" && (
                    <div>
                        <p><strong>Đã điền sẵn từ Trợ lý AI.</strong> {draftBanner.notice}</p>
                        {draftBanner.priceChanged && (
                            <p style={{ marginTop: "0.35rem" }}>
                                <strong>Giá vừa thay đổi:</strong> Từ {money(draftBanner.previousTotal ?? 0)} sang {money(draftBanner.currentTotal ?? 0)} theo biểu giá hiện tại.
                            </p>
                        )}
                        {draftBanner.liveAvailable === false && (
                            <div style={{ marginTop: "0.45rem" }}>
                                <p><strong>Khung giờ trong bản nháp hiện không còn trống:</strong> {draftBanner.unavailabilityReason ?? "Vui lòng chọn khung giờ khác."}</p>
                                {draftBanner.alternatives && draftBanner.alternatives.length > 0 && (
                                    <div className="actions" style={{ marginTop: "0.5rem", flexWrap: "wrap", gap: "0.5rem" }}>
                                        {draftBanner.alternatives.map(alt => (
                                            <button
                                                type="button"
                                                key={alt.start_time}
                                                className="btn secondary"
                                                onClick={() => {
                                                    const nextDate = alt.start_time.slice(0, 10);
                                                    setCalendarMonth(nextDate.slice(0, 7));
                                                    setSelection(prev => ({
                                                        ...prev,
                                                        date: nextDate,
                                                        time: alt.start_time.slice(11, 16),
                                                    }));
                                                }}
                                            >
                                                Chọn {alt.start_time.slice(0, 10)} · {alt.start_time.slice(11, 16)} → {alt.end_time.slice(11, 16)}
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                )}
            </section>
        )}
        {r && <form className="booking-flow-grid" onSubmit={event => {
            event.preventDefault();
            const contact = Object.fromEntries(new FormData(event.currentTarget));
            void action.run(async () => {
                if (!currentQuote || !session.user) throw new Error("Cần báo giá còn hiệu lực và tài khoản khách hàng.");
                const bookingBody = { ...payload(), ...contact, ...(serverDraftId ? { draft_id: serverDraftId } : {}) };
                let requestKey = "";
                try {
                    const previous = JSON.parse(window.sessionStorage.getItem(idempotencyStorageKey) ?? "null") as { key?: string; body?: string } | null;
                    const serialized = JSON.stringify(bookingBody);
                    if (previous?.key && previous.body === serialized) requestKey = previous.key;
                    else {
                        requestKey = crypto.randomUUID();
                        window.sessionStorage.setItem(idempotencyStorageKey, JSON.stringify({ key: requestKey, body: serialized }));
                    }
                } catch {
                    requestKey = crypto.randomUUID();
                }
                const booking = await apiRequest<ApiBooking>("/api/bookings", {
                    method: "POST", body: bookingBody, idempotencyKey: requestKey
                });
                try { window.sessionStorage.removeItem(idempotencyStorageKey); } catch { /* Optional retry protection. */ }
                try { window.sessionStorage.removeItem(draftKey); } catch { /* Optional draft. */ }
                router.push(`/payment/${booking.booking_id}`);
            });
        }}>
            <div className="booking-flow-main">
                <section className="surface booking-step">
                    <div className="booking-step-title"><span>01</span><div><h2>Chọn gói thuê</h2><p>Mỗi phòng có bảng giá và thời lượng riêng.</p></div></div>
                    {r.rates?.length ? <div className="booking-rate-grid">
                        {r.rates.map(item => {
                            const chosen = values.rate_id === String(item.rate_id);
                            const duration = item.unit_minutes >= 1440
                                ? `${item.unit_minutes / 1440} ngày / đơn vị`
                                : `${item.unit_minutes / 60} giờ / đơn vị`;
                            return <label className={`booking-rate-card${chosen ? " selected" : ""}`} key={item.rate_id}>
                                <input type="radio" value={item.rate_id} checked={chosen}
                                    onChange={() => setSelection(previous => ({ ...previous, rate_id: String(item.rate_id), units: String(item.minimum_units) }))}/>
                                <span><strong>{unitLabels[item.rate_unit] ?? item.rate_unit}</strong><small>{duration}</small></span>
                                <b>{money(item.unit_price)}</b>
                            </label>;
                        })}
                    </div> : <p>Phòng này chưa có bảng giá khả dụng.</p>}
                </section>

                <section className="surface booking-step">
                    <div className="booking-step-title"><span>02</span><div><h2>Ngày giờ và ekip</h2><p>Thời gian bạn chọn đã gồm chuẩn bị và trả phòng.</p></div></div>
                    <section className="booking-calendar" aria-label="Lịch đặt phòng">
                        <div className="booking-calendar-heading">
                            <div><strong>Chọn ngày trên lịch</strong><small>Lịch bận chỉ để tham khảo; máy chủ xác nhận khung giờ khi bạn chọn.</small></div>
                            <div className="booking-calendar-nav">
                                <button type="button" aria-label="Tháng trước" onClick={() => setCalendarMonth(value => shiftMonth(value, -1))}>‹</button>
                                <strong aria-live="polite">{selectedMonthTitle}</strong>
                                <button type="button" aria-label="Tháng sau" onClick={() => setCalendarMonth(value => shiftMonth(value, 1))}>›</button>
                            </div>
                        </div>
                        <div className="booking-calendar-weekdays" aria-hidden="true">{["T2", "T3", "T4", "T5", "T6", "T7", "CN"].map(day => <span key={day}>{day}</span>)}</div>
                        <div className="booking-calendar-grid">
                            {calendarDays.map((date, index) => date ? <button
                                key={date}
                                type="button"
                                className={`booking-calendar-day${values.date === date ? " selected" : ""}${busyDates.has(date) ? " has-booking" : ""}`}
                                aria-pressed={values.date === date}
                                aria-label={`${date}${calendar.loading ? ", đang tải lịch" : calendar.error ? ", chưa xác định được lịch" : busyDates.has(date) ? ", có lịch bận" : ", chưa thấy lịch bận"}`}
                                title={busyDates.has(date) ? "Có lịch bận trong ngày; vẫn có thể còn khung giờ khác" : "Chưa thấy lịch bận trong ngày; xác nhận lại khi chọn giờ"}
                                disabled={date < today}
                                onClick={() => change("date", date)}
                            ><span>{Number(date.slice(-2))}</span>{busyDates.has(date) && <i aria-hidden="true"/>}{date === today && <small>Hôm nay</small>}</button> : <span className="booking-calendar-empty" key={`empty-${index}`} aria-hidden="true"/>)}
                        </div>
                        <div className="booking-calendar-legend"><span><i className="booking-calendar-dot busy"/>Ngày có lịch bận</span><span>{calendar.loading ? "Đang tải lịch…" : calendar.error ? "Không tải được lịch; trạng thái ngày chưa xác định" : "Ngày không có dấu chấm chưa ghi nhận lịch bận; máy chủ vẫn xác nhận khi chọn giờ."}</span></div>
                    </section>
                    <div className="booking-field-grid">
                        <label>Ngày bắt đầu <small>Giờ Việt Nam</small>
                            <input required type="date" min={today} value={values.date} onChange={event => change("date", event.target.value)}/>
                        </label>
                        <label>Giờ bắt đầu
                            <input required type="time" value={values.time} onChange={event => change("time", event.target.value)}/>
                        </label>
                        <label>Số {unitLabels[rate?.rate_unit ?? "hour"] ?? "đơn vị"} thuê
                            <input required type="number" min={rate?.minimum_units ?? 1}
                                max={rate?.maximum_units ?? undefined} step={1} value={values.units}
                                onChange={event => change("units", event.target.value)}/>
                        </label>
                        <label>Số người tham gia <small>Tối đa {r.capacity} người</small>
                            <input required type="number" min={1} max={r.capacity} step={1}
                                value={values.party_size} onChange={event => change("party_size", event.target.value)}/>
                        </label>
                    </div>
                    {rate && <p className="booking-help">Gói {unitLabels[rate.rate_unit] ?? rate.rate_unit}: {rate.unit_minutes >= 1440 ? `${rate.unit_minutes / 1440} ngày` : `${rate.unit_minutes / 60} giờ`} mỗi đơn vị; từ {rate.minimum_units} đến {rate.maximum_units ?? "không giới hạn"} đơn vị. {["day", "week", "month"].includes(rate.rate_unit) ? "Phòng được giữ liên tục qua giờ đóng cửa; bàn giao bắt đầu trong giờ hoạt động." : "Giờ kết thúc phải nằm trong giờ hoạt động của Studio."}</p>}
                    {preview && <p className="booking-range">Dự kiến: {preview}</p>}
                </section>

                <section className="surface booking-step">
                    <div className="booking-step-title"><span>03</span><div><h2>Thiết bị thuê thêm</h2><p>Chọn số lượng; tiền thiết bị sẽ hiện trong báo giá.</p></div></div>
                    <div className="booking-equipment-list">
                        {equipment.data?.filter(item => ["available", "active"].includes(item.status)).map(item =>
                            <label className="booking-equipment-row" key={item.equipment_id}>
                                <span><strong>{item.name}</strong><small>{money(item.unit_price)} / {unitLabels[item.pricing_unit] ?? item.pricing_unit} · còn {item.total_quantity}</small></span>
                                <input aria-label={`Số lượng ${item.name}`} type="number" min={0}
                                    max={item.total_quantity} step={1}
                                    value={values[`equipment:${item.equipment_id}`] ?? "0"}
                                    onChange={event => change(`equipment:${item.equipment_id}`, event.target.value)}/>
                            </label>
                        )}
                        {equipment.data?.length === 0 && <p>Studio chưa có thiết bị cho thuê thêm.</p>}
                    </div>
                </section>

                <section className="surface booking-step">
                    <div className="booking-step-title"><span>04</span><div><h2>Thông tin liên hệ</h2><p>Studio dùng thông tin này để trao đổi về đơn thuê.</p></div></div>
                    {session.user?.role === "customer" ? <>
                        <div className="booking-field-grid">
                            <label>Người liên hệ<input name="customer_name" required defaultValue={session.user.full_name}/></label>
                            <label>Số điện thoại<input name="customer_phone" required type="tel" defaultValue={session.user.phone ?? ""}/></label>
                            <label className="booking-full-width">Email<input type="email" name="customer_email" required defaultValue={session.user.email}/></label>
                            <label className="booking-full-width">Ghi chú cho Studio<textarea name="note"/></label>
                        </div>
                        <label className="checkbox-label"><input required type="checkbox"/> Tôi đã kiểm tra thời gian, giá và nội quy Studio.</label>
                    </> : <p>Đặt phòng cần tài khoản khách hàng. <Link href={`/login?returnTo=${encodeURIComponent(`/rooms/${id}/book`)}`}>Đăng nhập để tiếp tục</Link>.</p>}
                </section>

                <section className="surface booking-step">
                    <div className="booking-step-title"><span>05</span><div><h2>Ưu đãi thành viên &amp; Khách quen</h2><p>Mỗi đơn áp dụng tối đa một ưu đãi có lợi nhất trên tiền phòng; không cộng dồn.</p></div></div>
                    {session.user?.role === "customer" ? (
                        <div className="actions" style={{ flexWrap: "wrap", gap: "0.65rem" }}>
                            <button
                                type="button"
                                className={values.benefit_type === "none" ? "btn" : "btn secondary"}
                                onClick={() => setSelection(prev => ({ ...prev, benefit_type: "none", host_loyalty_policy_id: "" }))}
                            >
                                Không dùng ưu đãi
                            </button>
                            {currentQuote?.eligible_benefits?.membership && (
                                <button
                                    type="button"
                                    className={values.benefit_type === "membership" ? "btn" : "btn secondary"}
                                    onClick={() => setSelection(prev => ({ ...prev, benefit_type: "membership", host_loyalty_policy_id: "" }))}
                                >
                                    Dùng {currentQuote.eligible_benefits.membership.label} (-{money(currentQuote.eligible_benefits.membership.discount_amount)})
                                </button>
                            )}
                            {currentQuote?.eligible_benefits?.host_loyalty && (
                                <button
                                    type="button"
                                    className={values.benefit_type === "host_loyalty" ? "btn" : "btn secondary"}
                                    onClick={() => {
                                        const pol = currentQuote.eligible_benefits?.host_loyalty;
                                        if (!pol) return;
                                        setSelection(prev => ({ ...prev, benefit_type: "host_loyalty", host_loyalty_policy_id: String(pol.policy_id) }));
                                    }}
                                >
                                    Dùng {currentQuote.eligible_benefits.host_loyalty.label} (-{money(currentQuote.eligible_benefits.host_loyalty.discount_amount)})
                                </button>
                            )}
                        </div>
                    ) : (
                        <p>Đăng nhập tài khoản khách hàng để xem ưu đãi hạng thành viên và ưu đãi khách quen tại Studio này.</p>
                    )}
                </section>
            </div>

            <aside className="surface booking-quote">
                <p className="booking-eyebrow">Báo giá từ máy chủ</p>
                <h2>Chi phí đặt phòng</h2>
                {quoting && <p role="status">Đang kiểm tra lịch trống và cập nhật giá…</p>}
                {!quoting && currentQuoteError && <p className="booking-quote-error" role="alert">{currentQuoteError}</p>}
                {!quoting && currentQuoteError && suggestions.length > 0 && <div className="booking-time-suggestions"><strong>Khung giờ gần nhất nên thử</strong><small>Chọn khung giờ để kiểm tra lại giá và lịch trực tiếp với máy chủ.</small>{suggestions.map(item => <button key={`${item.date}-${item.time}`} type="button" onClick={() => { change("date", item.date); change("time", item.time); }}>{item.label}<span>→</span></button>)}</div>}
                {!quoting && !currentQuote && !currentQuoteError && <p>Chọn gói và thời gian để xem chi phí.</p>}
                {currentQuote && !quoting && <>
                    <p className="booking-quote-range">{formatApiTime(currentQuote.start_time)}<br/>đến {formatApiTime(currentQuote.end_time)}</p>
                    <dl className="booking-cost-lines">
                        <div><dt>Giá phòng{currentQuote.pricing.rental_units && currentQuote.pricing.room_unit_price != null ? ` · ${currentQuote.pricing.rental_units} × ${money(currentQuote.pricing.room_unit_price)}` : ""}</dt><dd>{money(currentQuote.pricing.room_amount)}</dd></div>
                        {currentQuote.pricing.equipments?.map((item, index) =>
                            <div key={`${item.equipment_id}-${index}`}><dt>{item.name} · {item.quantity} × {item.pricing_unit === "hour" ? `${item.equipment_hours ?? 0} giờ` : "1 buổi"}</dt><dd>{money(item.subtotal)}</dd></div>
                        )}
                        {(currentQuote.pricing.equipments?.length ?? 0) > 1 && <div><dt>Thiết bị thuê thêm</dt><dd>{money(currentQuote.pricing.equipment_amount)}</dd></div>}
                        {(currentQuote.pricing.discount_amount ?? 0) > 0 && (
                            <div><dt>Ưu đãi áp dụng ({currentQuote.pricing.discount_label || currentQuote.pricing.discount_type})</dt><dd>-{money(currentQuote.pricing.discount_amount ?? 0)}</dd></div>
                        )}
                        <div className="booking-total"><dt>Tổng tiền</dt><dd>{money(currentQuote.pricing.total_amount)}</dd></div>
                        <div><dt>Cọc cần thanh toán</dt><dd>{money(currentQuote.pricing.deposit_amount)}</dd></div>
                        <div><dt>Còn lại khi nhận phòng</dt><dd>{money(currentQuote.pricing.remaining_amount ?? Math.max(0, currentQuote.pricing.total_amount - currentQuote.pricing.deposit_amount))}</dd></div>
                    </dl>
                    <p className="booking-help">Studio giữ lịch đến {formatApiTime(currentQuote.busy_end)} để dọn phòng. Tiền đặt cọc nằm trong tổng tiền sau ưu đãi, không cộng thêm.</p>
                    {currentQuote.policy && <section className="booking-policy-summary" aria-label="Điều kiện thuê của Studio">
                        <h3>Điều kiện thuê</h3>
                        <p>Hoạt động {String(currentQuote.policy.open_hour).padStart(2, "0")}:00–{String(currentQuote.policy.close_hour).padStart(2, "0")}:00 · Cần đặt trước ít nhất {currentQuote.policy.minimum_advance_minutes} phút · Dọn/setup {currentQuote.policy.buffer_minutes} phút.</p>
                        <p>Tiền cọc {currentQuote.policy.deposit_percent}% · Hạn hủy: trước {currentQuote.policy.cancel_hours} giờ · Đổi lịch: trước {currentQuote.policy.change_hours ?? currentQuote.policy.cancel_hours} giờ{(currentQuote.policy.overtime_per_30m ?? 0) > 0 ? ` · Quá giờ: ${money(currentQuote.policy.overtime_per_30m!)}/30 phút` : ""}.</p>
                        {currentQuote.policy.refund_tiers.length > 0
                            ? <ul>{currentQuote.policy.refund_tiers.map((tier, index) => <li key={`${tier.hours}-${index}`}>Hủy trước ít nhất {tier.hours} giờ: hoàn {tier.percent}% khoản đã thanh toán (ghi nhận sandbox).</li>)}</ul>
                            : <p>Studio chưa cấu hình các mốc hoàn tiền riêng.</p>}
                    </section>}
                </>}
                <button className="btn" type="submit" disabled={action.busy || quoting || !currentQuote || !session.user || session.user.role !== "customer" || equipment.loading || !!equipment.error}>
                    {action.busy ? "Đang tạo đơn…" : "Tạo đơn giữ chỗ"}
                </button>
                <ApiMessage error={action.error}/>
                <p className="booking-help">Máy chủ kiểm tra lịch và giá lần nữa khi tạo đơn. Thanh toán hiện ở chế độ mô phỏng, không chuyển tiền thật.</p>
            </aside>
        </form>}
    </div>;
}
export function BackendBookings({ host = false, history = false }: {
    host?: boolean;
    history?: boolean;
}) {
    const [page, setPage] = useState(1), [status, setStatus] = useState(history ? "completed" : "");
    const list = useResource<BookingPage>(`/api/bookings?page=${page}&limit=12&status=${status}`);
    const statusOptions = history ? Object.entries(bookingLabels).filter(([key]) => ["completed", "cancelled", "rejected", "expired"].includes(key)) : Object.entries(bookingLabels);
    return <section className="booking-manage-page">
      <div className="booking-manage-head">
        <div>
          <p className="booking-eyebrow">{host ? "Quản lý vận hành" : "Theo dõi đặt phòng"}</p>
          <h1>{host ? "Quản lý đơn thuê" : history ? "Lịch sử thuê" : "Đơn của tôi"}</h1>
          {history && <p className="booking-manage-lead">Các đơn đã kết thúc. Chọn trạng thái để xem lại từng nhóm đơn.</p>}
          {!host && !history && <p className="booking-manage-lead">Đơn “Đang xử lý” có thể đang chờ thanh toán hoặc chờ Studio xác nhận. Mở mã đơn để xem hạn xử lý.</p>}
        </div>
        <div className="booking-manage-toolbar">
          <label className="booking-filter-field">
            <span>Trạng thái</span>
            <select value={status} onChange={e => { setStatus(e.target.value); setPage(1); }}>
              {!history && <option value="">Tất cả</option>}
              {statusOptions.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </select>
          </label>
          <button className="btn secondary" onClick={list.reload}>Làm mới</button>
        </div>
      </div>
      <ApiMessage loading={list.loading} error={list.error}/>
      {list.data && <><div className="surface booking-table-card"><div className="api-table-wrap"><table><thead><tr><th>Mã đơn</th><th>Phòng</th><th>Bắt đầu</th><th>Trạng thái đơn</th><th>Thanh toán</th><th>Tổng</th></tr></thead><tbody>{list.data.items.map(b => <tr key={b.booking_id}><td><Link className="booking-code-link" href={`${host ? "/host/bookings" : "/my-bookings"}/${b.booking_id}`}>{b.booking_code}</Link></td><td><span className="booking-room-cell">{b.room_name}</span></td><td>{formatApiTime(b.start_time)}</td><td><span className={`booking-status-pill ${b.status}`}>{bookingLabels[b.status] ?? b.status}</span></td><td><span className={`payment-badge ${paymentStatusFor(b)}`}>{paymentStatusLabels[paymentStatusFor(b)] ?? paymentStatusFor(b)}</span></td><td className="booking-money-cell">{money(b.total_amount)}</td></tr>)}</tbody></table></div>{!list.data.items.length && <p className="booking-empty-note">{history ? "Chưa có đơn nào ở trạng thái này." : "Chưa có đơn thuê phù hợp."}</p>}</div><div className="actions booking-pagination"><button className="btn secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Trang trước</button><span>Trang {page} / {list.data.total_pages}</span><button className="btn secondary" disabled={page >= list.data.total_pages} onClick={() => setPage(page + 1)}>Trang sau</button></div></>}
    </section>;
}
export function BackendBookingDetail({ id, host = false, payment = false, paymentResult = false }: {
    id: string;
    host?: boolean;
    payment?: boolean;
    paymentResult?: boolean;
}) {
    const booking = useResource<ApiBooking>(`/api/bookings/${encodeURIComponent(id)}`), action = useApiAction();
    const router = useRouter();
    const [sandboxConsent, setSandboxConsent] = useState(false);
    const [initialPlan, setInitialPlan] = useState<"deposit" | "full">("deposit");
    const [paymentNotice, setPaymentNotice] = useState<{ tone: "info" | "error" | "success"; text: string } | null>(null);
    const [paymentKeys, setPaymentKeys] = useState<Record<string, string>>(() => ({
        deposit: createIdempotencyKey("paydep"),
        full: createIdempotencyKey("payful"),
        remaining: createIdempotencyKey("payrem"),
    }));
    const [refundAmount, setRefundAmount] = useState("");
    const [refundReason, setRefundReason] = useState("manual_refund");
    const [refundKey, setRefundKey] = useState(() => createIdempotencyKey("ref"));
    const [rescheduleOpen, setRescheduleOpen] = useState(false);
    const [rescheduleDate, setRescheduleDate] = useState("");
    const [rescheduleTime, setRescheduleTime] = useState("09:00");
    const [overtimeOpen, setOvertimeOpen] = useState(false);
    const [overtimeMinutes, setOvertimeMinutes] = useState(0);
    const b = booking.data;
    const savedReview = useResource<{ review_id: number; rating: number; review_text: string } | null>(!host && !payment && b?.status === "completed" ? `/api/bookings/${encodeURIComponent(id)}/review` : null);
    const mutate = (suffix: string, body?: unknown, method: "POST" | "PATCH" = "POST", idempotencyKey?: string) => {
        void action.run(async () => {
            await apiRequest(`/api/bookings/${id}/${suffix}`, { method, body, idempotencyKey });
            booking.reload();
        });
    };
    const triggerSandboxPayment = (paymentType: "deposit" | "full" | "remaining") => {
        const key = paymentKeys[paymentType] ?? createIdempotencyKey("pay");
        setPaymentNotice(null);
        void action.run(async () => {
            const res = await apiRequest<{ status: string; failure_reason?: string | null; transaction_code?: string }>(`/api/bookings/${id}/payments`, {
                method: "POST",
                body: { payment_type: paymentType, payment_method: "sandbox_qr" },
                idempotencyKey: key,
            });
            if (res.status === "failed") {
                setPaymentKeys(prev => ({ ...prev, [paymentType]: createIdempotencyKey("pay") }));
                setPaymentNotice({
                    tone: "error",
                    text: `Thanh toán mô phỏng thất bại (${res.failure_reason ?? "sandbox_declined"}). Bạn có thể thử lại trước khi đơn hết hạn.`,
                });
                booking.reload();
                return;
            }
            if (res.status === "pending") {
                setPaymentNotice({
                    tone: "info",
                    text: `Giao dịch ${res.transaction_code ?? ""} đang chờ máy chủ xác nhận. Hãy tải lại để cập nhật trạng thái thực tế.`,
                });
                booking.reload();
                return;
            }
            setPaymentNotice({
                tone: "success",
                text: `Máy chủ đã ghi nhận thanh toán thành công (${res.transaction_code ?? ""}).`,
            });
            booking.reload();
            if (payment && !paymentResult) {
                router.push(`/payment/${id}/result`);
            }
        });
    };
    const paid = b?.paid_total ?? (b?.payments?.filter(p => p.status === "success").reduce((sum, p) => sum + Number(p.amount), 0) ?? 0);
    const refunded = b?.refunded_total ?? (b?.refunds?.filter(r => r.status === "success").reduce((sum, r) => sum + Number(r.amount), 0) ?? 0);
    const paymentStatus = b ? paymentStatusFor(b) : "unpaid";
    const pendingMessage = b?.status === "pending" ? paid > 0 ? "Đã ghi nhận thanh toán · đang chờ Studio xác nhận" : "Đang giữ lịch tạm thời · chờ thanh toán" : null;
    const overtimeBlocks = overtimeMinutes > 0 ? Math.ceil(overtimeMinutes / 30) : 0;
    const estimatedOvertimeFee = overtimeBlocks * (b?.overtime_per_30m ?? 0);
    const remainingDue = b ? (b.remaining_amount ?? Math.max(0, Number(b.total_amount) - paid)) : 0;
    const refundable = b ? (b.refundable_amount ?? Math.max(0, paid - refunded)) : 0;

    const resultSummary = (() => {
        if (!b || !paymentResult) return null;
        if (b.status === "expired") {
            return {
                tone: "error",
                title: "Đơn đặt phòng đã hết hạn",
                detail: refunded > 0 ? `Khoản đã thu (${money(refunded)}) đã được ghi nhận hoàn tiền mô phỏng.` : "Thời hạn giữ chỗ đã kết thúc và lịch phòng đã được giải phóng.",
            };
        }
        if (["cancelled", "rejected"].includes(b.status)) {
            return {
                tone: "error",
                title: `Đơn đã ${b.status === "rejected" ? "bị từ chối" : "hủy"}`,
                detail: refunded > 0 ? `Đã ghi nhận hoàn tiền mô phỏng ${money(refunded)}.` : "Đơn không còn hiệu lực thanh toán.",
            };
        }
        if (paymentStatus === "failed") {
            return {
                tone: "error",
                title: "Thanh toán chưa thành công",
                detail: "Giao dịch gần nhất thất bại. Bạn có thể quay lại bước thanh toán để thử lại nếu đơn chưa hết hạn.",
            };
        }
        if (paymentStatus === "pending") {
            return {
                tone: "info",
                title: "Đang chờ xác nhận thanh toán",
                detail: "Máy chủ chưa nhận được kết quả cuối cùng. Nhấn Làm mới để đồng bộ trạng thái.",
            };
        }
        if (["deposit_paid", "partially_paid", "paid", "partially_refunded", "refunded"].includes(paymentStatus)) {
            return {
                tone: "success",
                title: "Đã nhận kết quả thanh toán từ máy chủ",
                detail: `Trạng thái đơn: ${bookingLabels[b.status] ?? b.status} · Trạng thái thanh toán: ${paymentStatusLabels[paymentStatus] ?? paymentStatus}.`,
            };
        }
        return {
            tone: "info",
            title: "Chưa ghi nhận thanh toán",
            detail: "Đơn hiện chưa có giao dịch thanh toán thành công nào trên máy chủ.",
        };
    })();

    return <section className="booking-detail-page">
      <div className="booking-detail-topbar">
        <div>
          <p className="booking-eyebrow">{host ? "Quản lý đơn thuê" : "Thông tin đơn đặt"}</p>
          <h1>{paymentResult ? "Kết quả thanh toán sandbox" : payment ? "Thanh toán sandbox" : "Chi tiết đơn thuê"}</h1>
          {b && <p className="booking-detail-subtitle">{b.booking_code} · {b.room_name}{b.studio_name ? ` · ${b.studio_name}` : ""}</p>}
        </div>
        <div className="actions">
          {paymentResult && b && <Link className="btn secondary" href={`/my-bookings/${b.booking_id}`}>Xem chi tiết đơn</Link>}
          {paymentResult && b && b.status === "pending" && paid === 0 && <Link className="btn" href={`/payment/${b.booking_id}`}>Quay lại thanh toán</Link>}
          <button className="btn secondary" onClick={booking.reload}>Làm mới</button>
        </div>
      </div>
      <ApiMessage loading={booking.loading} error={booking.error || action.error}/>
      {paymentNotice && <p className="note" role={paymentNotice.tone === "error" ? "alert" : "status"}>{paymentNotice.text}</p>}
      {resultSummary && <div className="surface booking-detail-card" role="status" style={{ marginBottom: "1rem" }}>
        <strong>{resultSummary.title}</strong>
        <p style={{ marginBottom: 0 }}>{resultSummary.detail}</p>
      </div>}
      {b && <div className="booking-detail-grid">
        <div className="booking-detail-main">
          <div className="surface booking-detail-card">
            <div className="booking-detail-badges">
              <span className={`booking-status-pill ${b.status}`}>{bookingLabels[b.status] ?? b.status}</span>
              <span className={`payment-badge ${paymentStatus}`}>Thanh toán: {paymentStatusLabels[paymentStatus] ?? paymentStatus}</span>
            </div>
            <p className="booking-status-explainer"><strong>{pendingMessage ?? bookingLabels[b.status] ?? b.status}</strong></p>
            <dl className="booking-info-list">
              <div><dt>Mã đơn</dt><dd>{b.booking_code}</dd></div>
              <div><dt>Không gian</dt><dd>{b.room_name}</dd></div>
              <div><dt>Thời gian thuê</dt><dd>{formatApiTime(b.start_time)} – {formatApiTime(b.end_time)}</dd></div>
            </dl>
            {b.status === "pending" && b.expires_at && <BookingExpiry expiresAt={b.expires_at} paid={paid > 0}/>}
          </div>

          <div className="surface booking-detail-card">
            <h2>Giao dịch</h2>
            {b.payments?.length ? <ul className="booking-tx-list">{b.payments.map(p => <li key={p.payment_id}>
              <div>
                <strong>{p.transaction_code ? `${p.transaction_code} · ` : ""}{paymentTypeLabels[p.payment_type] ?? p.payment_type}</strong>
                <span className={`booking-tx-status ${p.status}`}>{paymentRecordStatusLabels[p.status] ?? p.status}</span>
                {p.failure_reason && <small style={{ display: "block", color: "var(--muted)" }}>Lý do: {p.failure_reason}</small>}
              </div>
              <span className="booking-tx-amount">{money(p.amount)}</span>
            </li>)}</ul> : <p className="booking-empty-note">Chưa có giao dịch.</p>}
          </div>

          <div className="surface booking-detail-card">
            <h2>Lịch sử hoàn tiền</h2>
            {b.refunds?.length ? <ul className="booking-tx-list">{b.refunds.map(ref => <li key={ref.refund_id}>
              <div>
                <strong>{ref.transaction_code}</strong>
                <span className={`booking-tx-status ${ref.status}`}>{refundStatusLabels[ref.status] ?? ref.status}</span>
                <small style={{ display: "block", color: "var(--muted)" }}>{ref.reason} · {formatApiTime(ref.created_at)}</small>
              </div>
              <span className="booking-tx-amount">{money(ref.amount)}</span>
            </li>)}</ul> : <p className="booking-empty-note">Chưa có giao dịch hoàn tiền.</p>}
          </div>

          {!host && rescheduleOpen && ["pending", "confirmed"].includes(b.status) && <form className="booking-policy-summary" onSubmit={e => {
            e.preventDefault();
            if (!rescheduleDate || !rescheduleTime) return;
            const nextStart = sqlVietnamTime(vnTimestamp(`${rescheduleDate} ${rescheduleTime}:00`));
            void action.run(async () => {
              await apiRequest(`/api/bookings/${id}/reschedule`, { method: "POST", body: { start_time: nextStart } });
              setRescheduleOpen(false);
              booking.reload();
            });
          }}><h3>Đổi lịch đơn thuê</h3><p>Mỗi đơn được đổi lịch tối đa 1 lần, trước giờ bắt đầu ít nhất {b.change_hours ?? 24} giờ và giữ nguyên thời lượng.</p><div className="booking-field-grid"><label>Ngày mới<input type="date" required value={rescheduleDate} onChange={e => setRescheduleDate(e.target.value)}/></label><label>Giờ bắt đầu mới<input type="time" required value={rescheduleTime} onChange={e => setRescheduleTime(e.target.value)}/></label></div><div className="actions"><button className="btn" type="submit" disabled={action.busy}>{action.busy ? "Đang cập nhật…" : "Xác nhận đổi lịch"}</button><button className="btn secondary" type="button" disabled={action.busy} onClick={() => setRescheduleOpen(false)}>Đóng</button></div></form>}

          {host && overtimeOpen && b.status === "checked_in" && <form className="booking-policy-summary" onSubmit={e => {
            e.preventDefault();
            void action.run(async () => {
              await apiRequest(`/api/bookings/${id}/status`, { method: "PATCH", body: { status: "completed", overtime_minutes: overtimeMinutes } });
              setOvertimeOpen(false);
              booking.reload();
            });
          }}><h3>Hoàn thành đơn &amp; Ghi nhận quá giờ</h3><p>Đơn giá phụ thu của Studio: {money(b.overtime_per_30m ?? 0)} / 30 phút.</p><label>Số phút quá giờ (0–480)<input type="number" min={0} max={480} step={5} value={overtimeMinutes} onChange={e => setOvertimeMinutes(Math.max(0, Math.min(480, Number(e.target.value) || 0)))}/></label><p>Tạm tính: {overtimeBlocks} block × {money(b.overtime_per_30m ?? 0)} = <strong>{money(estimatedOvertimeFee)}</strong></p><div className="actions"><button className="btn" type="submit" disabled={action.busy}>{action.busy ? "Đang chốt…" : "Xác nhận hoàn thành"}</button><button className="btn secondary" type="button" disabled={action.busy} onClick={() => setOvertimeOpen(false)}>Đóng</button></div></form>}

          {!host && !payment && b.status === "completed" && <section className="booking-review-form"><h2>Đánh giá lượt thuê</h2><ApiMessage loading={savedReview.loading} error={savedReview.error}/>{savedReview.data ? <p role="status">Bạn đã đánh giá lượt thuê này · {"★".repeat(savedReview.data.rating)}{"☆".repeat(5 - savedReview.data.rating)}</p> : !savedReview.loading && <form onSubmit={event => { event.preventDefault(); const data = new FormData(event.currentTarget); void action.run(async () => { await apiRequest(`/api/bookings/${encodeURIComponent(id)}/review`, { method: "POST", body: { rating: Number(data.get("rating")), review_text: String(data.get("review_text") ?? "") } }); savedReview.reload(); }); }}><label>Điểm đánh giá<select name="rating" defaultValue="5">{[5, 4, 3, 2, 1].map(value => <option key={value} value={value}>{value} sao</option>)}</select></label><label>Chia sẻ trải nghiệm<textarea name="review_text" maxLength={1200} placeholder="Không gian, thiết bị và trải nghiệm làm việc tại studio…"/></label><button className="btn" disabled={action.busy}>Gửi đánh giá</button></form>}</section>}
        </div>

        <aside className="booking-detail-aside">
          <div className="surface booking-quote booking-detail-summary">
            <h2>Tóm tắt chi phí</h2>
            <dl className="booking-cost-lines">
              <div><dt>Phòng studio</dt><dd>{money(b.room_amount)}</dd></div>
              {Number(b.equipment_amount) > 0 && <div><dt>Thiết bị đi kèm</dt><dd>{money(b.equipment_amount)}</dd></div>}
              {(b.overtime_amount ?? 0) > 0 && <div><dt>Phụ thu quá giờ ({b.overtime_minutes ?? 0} phút)</dt><dd>{money(b.overtime_amount ?? 0)}</dd></div>}
              {(b.discount_amount ?? 0) > 0 && <div><dt>Ưu đãi áp dụng{b.discount_label ? ` (${b.discount_label})` : ""}</dt><dd>-{money(b.discount_amount ?? 0)}</dd></div>}
              <div><dt>Cọc tối thiểu</dt><dd>{money(b.deposit_amount)}</dd></div>
              <div><dt>Đã ghi nhận</dt><dd>{money(paid)}</dd></div>
              {refunded > 0 && <div><dt>Đã hoàn (sandbox)</dt><dd>{money(refunded)}</dd></div>}
              <div className="booking-total"><dt>Tổng</dt><dd>{money(b.total_amount)}</dd></div>
              {remainingDue > 0 && paid > 0 && <div><dt>Còn lại cần thanh toán</dt><dd>{money(remainingDue)}</dd></div>}
            </dl>
            {!host && (["pending", "confirmed", "checked_in"].includes(b.status) || (b.status === "completed" && remainingDue > 0)) && <div className="booking-summary-actions">
              {((b.status === "pending" && paid === 0) || (["confirmed", "checked_in", "completed"].includes(b.status) && remainingDue > 0)) && <>
                <p className="booking-sandbox-note">Thanh toán mô phỏng trên máy chủ, không chuyển tiền thật. Khoản hoàn nếu đủ điều kiện sẽ được ghi nhận vào sổ cái sandbox.</p>
                {b.status === "pending" && paid === 0 && <div className="actions" style={{ marginBottom: "0.5rem" }}>
                  <label className="checkbox-label"><input type="radio" name="initialPlan" checked={initialPlan === "deposit"} onChange={() => setInitialPlan("deposit")}/> Trả cọc ({money(b.deposit_amount)})</label>
                  <label className="checkbox-label"><input type="radio" name="initialPlan" checked={initialPlan === "full"} onChange={() => setInitialPlan("full")}/> Trả toàn bộ ({money(b.total_amount)})</label>
                </div>}
                <label className="checkbox-label"><input type="checkbox" checked={sandboxConsent} onChange={e => setSandboxConsent(e.target.checked)}/> Tôi hiểu đây là thanh toán sandbox.</label>
              </>}
              <div className="actions booking-summary-buttons">
                {b.status === "pending" && paid === 0 && <button className="btn" disabled={action.busy || !sandboxConsent} onClick={() => triggerSandboxPayment(initialPlan)}>{action.busy ? "Đang xử lý…" : initialPlan === "full" ? "Mô phỏng thanh toán đủ" : "Mô phỏng trả cọc"}</button>}
                {["confirmed", "checked_in", "completed"].includes(b.status) && remainingDue > 0 && <button className="btn" disabled={action.busy || !sandboxConsent} onClick={() => triggerSandboxPayment("remaining")}>{action.busy ? "Đang xử lý…" : b.status === "completed" ? `Mô phỏng trả phần quá giờ (${money(remainingDue)})` : `Mô phỏng trả phần còn lại (${money(remainingDue)})`}</button>}
                {["pending", "confirmed"].includes(b.status) && (b.reschedule_count ?? 0) < 1 && <button className="btn secondary" disabled={action.busy} onClick={() => { if (!rescheduleDate) setRescheduleDate(sqlVietnamTime(new Date(Date.now() + 86400000)).slice(0, 10)); setRescheduleOpen(v => !v); }}>Đổi lịch</button>}
                {["pending", "confirmed"].includes(b.status) && <button className="btn secondary" disabled={action.busy} onClick={() => { if (window.confirm("Hủy đơn này? Nếu đủ điều kiện hoàn theo chính sách (bao gồm các mốc hoàn tiền bậc thang nếu có), khoản hoàn mô phỏng sẽ được ghi nhận ngay; nếu quá mốc hoàn tiền, tiền cọc sẽ không được hoàn.")) mutate("cancel"); }}>Hủy đơn</button>}
              </div>
            </div>}
            {host && <div className="booking-summary-actions">
              <div className="actions booking-summary-buttons">
                {(b.status === "pending" ? ["confirmed", "rejected"] : b.status === "confirmed" ? ["checked_in", "cancelled"] : b.status === "checked_in" ? ["completed"] : []).map(status => {
                  const disabledByPayment = (status === "confirmed" && paid <= 0) || (status === "completed" && remainingDue > 0);
                  return <button className="btn secondary" disabled={action.busy || disabledByPayment} key={status} title={disabledByPayment ? (status === "confirmed" ? "Khách cần thanh toán cọc hoặc đủ trước khi xác nhận" : "Cần thanh toán đủ trước khi hoàn thành") : undefined} onClick={() => {
                    if (status === "completed") { setOvertimeOpen(v => !v); return; }
                    if (!["cancelled", "rejected"].includes(status) || window.confirm("Từ chối/hủy đơn này? Hệ thống sẽ ghi nhận hoàn tiền mô phỏng nếu khách đã thanh toán.")) mutate("status", { status }, "PATCH");
                  }}>{bookingLabels[status]}</button>;
                })}
              </div>
              {refundable > 0 && <section className="booking-policy-summary" style={{ marginTop: "0.85rem" }}>
                <h3>Hoàn tiền mô phỏng (Sandbox)</h3>
                <p>Số tiền tối đa còn có thể hoàn: <strong>{money(refundable)}</strong>. Thao tác này trừ số dư mô phỏng của Host trên sổ cái.</p>
                <form className="actions" style={{ flexWrap: "wrap", gap: "0.5rem" }} onSubmit={event => {
                  event.preventDefault();
                  const parsed = refundAmount.trim() === "" ? refundable : Number(refundAmount);
                  void action.run(async () => {
                    await apiRequest(`/api/bookings/${id}/refunds`, {
                      method: "POST",
                      body: { amount: parsed, reason: refundReason.trim() || "manual_refund" },
                      idempotencyKey: refundKey,
                    });
                    setRefundKey(createIdempotencyKey("ref"));
                    setRefundAmount("");
                    booking.reload();
                  });
                }}>
                  <label>Số tiền hoàn (VND)<input type="number" min={1} max={refundable} step={1} placeholder={String(refundable)} value={refundAmount} onChange={e => setRefundAmount(e.target.value)}/></label>
                  <label>Lý do<input type="text" maxLength={50} required value={refundReason} onChange={e => setRefundReason(e.target.value)}/></label>
                  <button className="btn secondary" type="submit" disabled={action.busy}>{action.busy ? "Đang xử lý…" : "Thực hiện hoàn tiền"}</button>
                </form>
              </section>}
            </div>}
          </div>
        </aside>
      </div>}
    </section>;
}

function BookingExpiry({ expiresAt, paid }: { expiresAt: string; paid: boolean }) {
    const [now, setNow] = useState(() => Date.now());
    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 1000);
        return () => window.clearInterval(timer);
    }, []);
    const remaining = Math.max(0, Math.floor((vnTimestamp(expiresAt).getTime() - now) / 1000));
    const expired = remaining === 0;
    const hours = Math.floor(remaining / 3600);
    const minutes = Math.floor((remaining % 3600) / 60);
    const seconds = remaining % 60;
    const countdown = `${String(hours).padStart(2, "0")}:${String(minutes).padStart(2, "0")}:${String(seconds).padStart(2, "0")}`;
    return <div className="booking-expiry" aria-live="polite">
        <strong>{paid ? "Thời hạn Studio phản hồi" : "Thời gian giữ lịch chờ thanh toán"}</strong>
        <span>{expired ? "Đã quá hạn · hãy tải lại đơn để đồng bộ trạng thái" : `Còn ${countdown}`}</span>
        <small>Hạn theo máy chủ: {formatApiTime(expiresAt)}</small>
    </div>;
}
