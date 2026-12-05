"use client";
import { useState } from "react";
import Link from "next/link";
import { Printer, RefreshCw, Banknote, ClipboardList, CheckCircle2, ReceiptText } from "lucide-react";
import { useResource } from "@/services/api/use-resource";
import { type BookingPage, bookingLabels, formatApiTime, paymentStatusLabels, sqlVietnamTime } from "@/services/api/contracts";
import type { HostBooking } from "./host-types";
import { hostMoney, reportingPreset, formatComparisonDelta } from "./host-presentation";
import { HostPageHeader, HostPanel, HostKpi, HostStatusBadge, HostEmptyState, HostResourceState, HostPagination } from "./host-ui";
import { financialReportSummary, queryPath, record, records, text } from "@/services/api/management";
import { PrintableRevenueReport } from "./printable-revenue-report";
import { RestHostOverview } from "./rest-reporting";
import "./host-print.css";

export { RestHostOverview as HostOverview };

type HostBookingPage = Omit<BookingPage, "items"> & { items: HostBooking[] };

export function HostBookings({ basePath = "/host/bookings" }: { basePath?: string }) {
  const [status, setStatus] = useState(""), [page, setPage] = useState(1);
  const list = useResource<HostBookingPage>(`/api/bookings?page=${page}&limit=12&status=${status}`);
  return <>
    <HostPageHeader title="Quản lý đơn thuê" description="Theo dõi và xử lý đơn thuê Studio." action={<button className="btn secondary" onClick={list.reload}><RefreshCw size={17}/>Làm mới</button>}/>
    <div className="host-status-filters" role="group" aria-label="Lọc đơn theo trạng thái">{[["", "Tất cả"], ...Object.entries(bookingLabels)].map(([value, label]) => <button key={value} aria-pressed={status === value} data-status={value} onClick={() => { setStatus(value); setPage(1); }}>{label}</button>)}</div>
    <HostPanel title="Danh sách đơn thuê" description={list.data ? `${list.data.total_items} đơn phù hợp` : undefined}>
      <HostResourceState resource={list}/>
      {list.data?.items.length === 0 && <HostEmptyState title="Chưa có đơn thuê phù hợp" description={status ? `Không có đơn thuộc trạng thái “${bookingLabels[status]}”.` : "Các đơn thuê của Studio sẽ xuất hiện tại đây."} action={status ? <button className="btn secondary" onClick={() => { setStatus(""); setPage(1); }}>Xóa bộ lọc</button> : undefined}/>}
      {!!list.data?.items.length && <div className="host-table-scroll" tabIndex={0} aria-label="Bảng đơn thuê có thể cuộn ngang"><table className="host-table"><thead><tr><th>Mã đơn / khách hàng</th><th>Phòng</th><th>Thời gian thuê</th><th>Trạng thái</th><th>Tổng giá thuê</th><th><span className="host-sr-only">Chi tiết</span></th></tr></thead><tbody>{list.data.items.map(booking => <tr key={booking.booking_id}><td><Link className="host-inline-link" href={`${basePath}/${booking.booking_id}`}>{booking.booking_code}</Link>{booking.customer_name && <small>{booking.customer_name}</small>}</td><td><strong>{booking.room_name}</strong><small>{booking.studio_name}</small></td><td>{formatApiTime(booking.start_time)}<small>Đến {formatApiTime(booking.end_time)}</small></td><td><HostStatusBadge status={booking.status}/>{booking.payment_status && <small>{paymentStatusLabels[booking.payment_status] ?? booking.payment_status}</small>}</td><td className="host-number"><strong>{hostMoney(booking.total_amount)}</strong><small>Cọc: {hostMoney(booking.deposit_amount)}</small></td><td><Link className="host-icon-button" href={`${basePath}/${booking.booking_id}`} aria-label={`Chi tiết ${booking.booking_code}`}><ArrowUpRightIcon/></Link></td></tr>)}</tbody></table></div>}
    </HostPanel>
    <HostPagination page={page} total={list.data?.total_pages ?? 1} onChange={setPage} loading={list.loading}/>
  </>;
}

function ArrowUpRightIcon() {
  return <span aria-hidden="true" style={{ fontWeight: 700 }}>↗</span>;
}

const adminStudiosPage = (val: unknown) => ({ items: records(record(val).items) });

type ReportPresetKey = "today" | "7" | "30" | "month" | "last_month" | "custom";

function ReportScopeControls({
  role,
  studioFilter,
  hostFilter,
  onStudioChange,
  onHostChange,
}: {
  role: "host" | "admin";
  studioFilter: string;
  hostFilter: string;
  onStudioChange: (value: string) => void;
  onHostChange: (value: string) => void;
}) {
  const hostStudios = useResource<Record<string, unknown>[]>(role === "host" ? "/api/studios/mine" : null, records);
  const adminHosts = useResource<{ items: { user_id: number; full_name: string }[] }>(role === "admin" ? "/api/admin/users?role=host&limit=50" : null);
  const adminStudios = useResource<{ items: Record<string, unknown>[] }>(
    role === "admin" ? "/api/admin/studios?limit=100" : null,
    adminStudiosPage
  );

  if (role === "host") {
    return (
      <label>Phạm vi Studio
        <select aria-label="Lọc theo Studio" value={studioFilter} onChange={e => onStudioChange(e.target.value)}>
          <option value="">Tất cả Studio của tôi</option>
          {(hostStudios.data ?? []).map(s => (
            <option key={text(s.studio_id)} value={text(s.studio_id)}>{text(s.name)}</option>
          ))}
        </select>
      </label>
    );
  }

  return (
    <>
      <label>Chủ Studio
        <select aria-label="Lọc theo Chủ Studio" value={hostFilter} onChange={e => { onHostChange(e.target.value); onStudioChange(""); }}>
          <option value="">Tất cả Chủ Studio</option>
          {(adminHosts.data?.items ?? []).map(h => (
            <option key={h.user_id} value={String(h.user_id)}>{h.full_name}</option>
          ))}
        </select>
      </label>
      <label>Studio cụ thể
        <select aria-label="Lọc theo Studio" value={studioFilter} onChange={e => onStudioChange(e.target.value)}>
          <option value="">Tất cả Studio</option>
          {(adminStudios.data?.items ?? [])
            .filter(s => !hostFilter || text(s.host_id) === hostFilter)
            .map(s => (
              <option key={text(s.studio_id)} value={text(s.studio_id)}>{text(s.name)}</option>
            ))}
        </select>
      </label>
    </>
  );
}

export function HostReports({ role = "host" }: { role?: "host" | "admin" }) {
  const today = sqlVietnamTime(new Date()).slice(0, 10);
  const [preset, setPreset] = useState<ReportPresetKey>("month");
  const [draft, setDraft] = useState(() => reportingPreset("month", today));
  const [appliedRange, setAppliedRange] = useState(() => reportingPreset("month", today));
  const [studioFilter, setStudioFilter] = useState("");
  const [hostFilter, setHostFilter] = useState("");

  const endpoint = queryPath(`/api/${role}/reports/summary`, {
    from: appliedRange.from,
    to: appliedRange.to,
    studio_id: studioFilter || undefined,
    host_id: role === "admin" && hostFilter ? hostFilter : undefined,
  });

  const reportRes = useResource(endpoint, financialReportSummary);
  const report = reportRes.data;

  function choosePreset(next: Exclude<ReportPresetKey, "custom">) {
    const range = reportingPreset(next, today);
    setPreset(next);
    setDraft(range);
    setAppliedRange(range);
  }

  function applyCustom(e: React.FormEvent) {
    e.preventDefault();
    setPreset("custom");
    setAppliedRange({ ...draft });
  }

  const daily = report?.daily_series ?? [];
  const maxBookings = Math.max(1, ...daily.map(d => d.bookings));
  const maxRevenue = Math.max(1, ...daily.map(d => Math.max(d.host_realized_revenue, d.successful_payments)));

  return <>
    <div className="host-screen-only">
      <HostPageHeader
        title="Báo cáo doanh thu &amp; hiệu suất"
        description={role === "host"
          ? "Phân tích hiệu quả kinh doanh theo kỳ, phòng, Studio và xuất bản in báo cáo doanh thu A4."
          : "Thống kê doanh thu toàn hệ thống, tách biệt ưu đãi, hoàn tiền và đối soát theo Chủ Studio / Studio."}
        action={
          <div className="host-actions">
            <button type="button" className="btn secondary" onClick={reportRes.reload}><RefreshCw size={17}/>Làm mới</button>
            <button
              type="button"
              className="btn"
              disabled={!report || reportRes.loading}
              onClick={() => window.print()}
            >
              <Printer size={17}/>In báo cáo doanh thu
            </button>
          </div>
        }
      />

      <div className="host-report-toolbar">
        <div className="host-segmented" role="group" aria-label="Kỳ báo cáo">
          {[
            ["today", "Hôm nay"],
            ["7", "7 ngày gần đây"],
            ["30", "30 ngày gần đây"],
            ["month", "Tháng này"],
            ["last_month", "Tháng trước"],
          ].map(([key, label]) => (
            <button
              key={key}
              type="button"
              aria-pressed={preset === key}
              onClick={() => choosePreset(key as Exclude<ReportPresetKey, "custom">)}
            >
              {label}
            </button>
          ))}
          <button type="button" aria-pressed={preset === "custom"} onClick={() => setPreset("custom")}>Tùy chỉnh</button>
        </div>

        <form className="host-date-form" onSubmit={applyCustom}>
          <ReportScopeControls
            role={role}
            studioFilter={studioFilter}
            hostFilter={hostFilter}
            onStudioChange={setStudioFilter}
            onHostChange={setHostFilter}
          />
          <label>Từ ngày
            <input name="from" type="date" required value={draft.from} onChange={e => setDraft({ ...draft, from: e.target.value })}/>
          </label>
          <label>Đến trước ngày
            <input name="to" type="date" required value={draft.to} onChange={e => setDraft({ ...draft, to: e.target.value })}/>
          </label>
          <button className="btn" type="submit">Áp dụng</button>
        </form>
      </div>

      <HostResourceState resource={reportRes}/>

      {report && <>
        <p className="host-period-label">
          <strong>Phạm vi:</strong> {report.scope.label} · Kỳ {report.period.from.split("-").reverse().join("/")} – trước{" "}
          {report.period.to.split("-").reverse().join("/")} ({report.period.days} ngày · giờ {report.timezone})
        </p>

        <div className="host-kpi-grid">
          <HostKpi
            label="Tổng đơn / Hoàn thành"
            value={`${report.bookings.total} / ${report.bookings.completed}`}
            icon={<ClipboardList size={22}/>}
            tone="blue"
            detail={formatComparisonDelta(report.comparison.bookings_change_pct)}
          />
          <HostKpi
            label="Thanh toán thành công"
            value={hostMoney(report.financials.successful_payments)}
            icon={<Banknote size={22}/>}
            tone="cyan"
            detail={formatComparisonDelta(report.comparison.payments_change_pct)}
          />
          <HostKpi
            label="Hoàn tiền / Tiền ròng"
            value={hostMoney(report.financials.net_customer_payments)}
            icon={<ReceiptText size={22}/>}
            tone="yellow"
            detail={`Hoàn: ${hostMoney(report.financials.successful_refunds)} (${report.financials.refund_count} giao dịch)`}
          />
          <HostKpi
            label="Doanh thu thực nhận Host"
            value={hostMoney(report.financials.host_realized_revenue)}
            icon={<CheckCircle2 size={22}/>}
            tone="mint"
            detail={formatComparisonDelta(report.comparison.realized_change_pct)}
          />
        </div>

        <HostPanel title="Phân tách chỉ tiêu tài chính &amp; đối soát sổ cái" description="Số liệu nhất quán tuyệt đối với HostFinanceService và sổ cái tài chính (không tính trùng hoàn tiền).">
          <div className="host-table-scroll">
            <table className="host-table">
              <thead>
                <tr>
                  <th>Chỉ tiêu tài chính</th>
                  <th>Giá trị</th>
                  <th>Kỳ trước / Trạng thái</th>
                  <th>Mốc thời gian &amp; ghi nhận</th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td>Tổng giá trị đơn gốc</td>
                  <td className="host-number"><strong>{hostMoney(report.financials.original_booking_value)}</strong></td>
                  <td>Đơn hủy: {report.bookings.cancelled} ({report.bookings.cancellation_rate === null ? "—" : `${report.bookings.cancellation_rate}%`})</td>
                  <td><small>{report.timestamp_definitions.bookings}</small></td>
                </tr>
                <tr>
                  <td>Ưu đãi hạng thành viên / Khách quen Host</td>
                  <td className="host-number">-{hostMoney(report.financials.membership_discount)} / -{hostMoney(report.financials.host_loyalty_discount)}</td>
                  <td>Tổng giảm: {hostMoney(report.financials.total_discounts)}</td>
                  <td><small>Tách riêng nguồn tài trợ nền tảng vs Host (không Voucher)</small></td>
                </tr>
                <tr>
                  <td>Tổng khách cần thanh toán (sau ưu đãi)</td>
                  <td className="host-number">{hostMoney(report.financials.customer_payable_amount)}</td>
                  <td>TB đơn: {hostMoney(report.bookings.average_booking_value)}</td>
                  <td><small>{report.bookings.average_duration_hours} giờ/đơn</small></td>
                </tr>
                <tr>
                  <td>Thanh toán thành công − Hoàn tiền thành công</td>
                  <td className="host-number"><strong>{hostMoney(report.financials.net_customer_payments)}</strong></td>
                  <td>{hostMoney(report.financials.successful_payments)} − {hostMoney(report.financials.successful_refunds)}</td>
                  <td><small>{report.timestamp_definitions.payments}</small></td>
                </tr>
                <tr>
                  <td>Doanh thu thực nhận Host (đã kết toán + trợ giá)</td>
                  <td className="host-number"><strong>{hostMoney(report.financials.host_realized_revenue)}</strong></td>
                  <td>Kỳ trước: {hostMoney(report.comparison.previous.host_realized_revenue)} ({formatComparisonDelta(report.comparison.realized_change_pct)})</td>
                  <td><small>{report.timestamp_definitions.settlement}</small></td>
                </tr>
                <tr>
                  <td>Số dư chờ quyết toán / Khả dụng hiện tại</td>
                  <td className="host-number">{hostMoney(report.financials.pending_settlement)} / {hostMoney(report.financials.available_balance)}</td>
                  <td>{report.financials.unresolved_bookings_count > 0 ? `${report.financials.unresolved_bookings_count} đơn chờ xử lý hoàn` : "Sổ cái khớp 100%"}</td>
                  <td><small>Công suất: {report.occupancy.status === "available" && report.occupancy.rate !== null ? `${report.occupancy.rate}% (${report.occupancy.used_hours}/${report.occupancy.capacity_hours} giờ)` : "Chưa có phòng hoạt động"}</small></td>
                </tr>
              </tbody>
            </table>
          </div>
        </HostPanel>

        <HostPanel title="Xu hướng theo ngày trong kỳ" description="Theo dõi số đơn bắt đầu thuê và doanh thu theo từng ngày (giờ Việt Nam).">
          {daily.length === 0 ? (
            <HostEmptyState title="Chưa có dữ liệu trong kỳ" description="Thử mở rộng khoảng ngày hoặc chọn bộ lọc khác."/>
          ) : <>
            <div className="host-report-charts">
              {([
                { key: "bookings", title: "Đơn đặt theo ngày", color: "bookings" },
                { key: "host_realized_revenue", title: "Doanh thu Host thực nhận (VND)", color: "revenue" },
              ] as const).map(chart => (
                <section className="host-report-chart" key={chart.key} aria-label={chart.title}>
                  <h3>{chart.title}</h3>
                  <div className="host-report-bars" style={{ gridTemplateColumns: `repeat(${daily.length}, minmax(10px, 1fr))` }}>
                    {daily.map(row => {
                      const value = chart.key === "bookings" ? row.bookings : row.host_realized_revenue;
                      const max = chart.key === "bookings" ? maxBookings : maxRevenue;
                      const height = value > 0 ? Math.max(6, (value / max) * 100) : 0;
                      return (
                        <div className="host-report-bar-item" key={`${chart.key}-${row.date}`} title={`${row.date}: ${chart.key === "bookings" ? value : hostMoney(value)}`}>
                          <div className="host-report-bar-track">
                            <span className={`host-report-bar ${chart.color}`} style={{ height: `${height}%` }}/>
                          </div>
                          <small>{row.date.slice(8, 10)}</small>
                        </div>
                      );
                    })}
                  </div>
                </section>
              ))}
            </div>
            <div className="host-table-scroll">
              <table className="host-table">
                <thead>
                  <tr>
                    <th>Ngày</th>
                    <th>Đơn đặt</th>
                    <th>Hoàn thành</th>
                    <th>Hủy</th>
                    <th>Thanh toán</th>
                    <th>Hoàn tiền</th>
                    <th>Tiền khách ròng</th>
                    <th>Doanh thu Host</th>
                  </tr>
                </thead>
                <tbody>
                  {daily.map(row => (
                    <tr key={row.date}>
                      <td>{row.date}</td>
                      <td>{row.bookings}</td>
                      <td>{row.completed_bookings}</td>
                      <td>{row.cancelled_bookings}</td>
                      <td className="host-number">{hostMoney(row.successful_payments)}</td>
                      <td className="host-number">{hostMoney(row.successful_refunds)}</td>
                      <td className="host-number">{hostMoney(row.net_customer_payments)}</td>
                      <td className="host-number"><strong>{hostMoney(row.host_realized_revenue)}</strong></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </>}
        </HostPanel>

        <HostPanel title="Hiệu suất theo từng phòng" description="Công suất tính trên số giờ mở cửa thực tế của chính sách Studio trong kỳ.">
          {report.room_performance.length === 0 ? (
            <HostEmptyState title="Chưa có phòng trong phạm vi" description="Chọn phạm vi Studio khác hoặc thêm phòng để theo dõi."/>
          ) : (
            <div className="host-table-scroll">
              <table className="host-table">
                <thead>
                  <tr>
                    <th>Phòng</th>
                    <th>Đơn / Hoàn thành / Hủy</th>
                    <th>Thanh toán</th>
                    <th>Hoàn tiền</th>
                    <th>Doanh thu Host</th>
                    <th>Công suất</th>
                  </tr>
                </thead>
                <tbody>
                  {report.room_performance.map(room => (
                    <tr key={room.room_id}>
                      <td><strong>{room.room_name}</strong><small>{room.studio_name}</small></td>
                      <td>{room.bookings} / {room.completed_bookings} / {room.cancelled_bookings}</td>
                      <td className="host-number">{hostMoney(room.successful_payments)}</td>
                      <td className="host-number">{hostMoney(room.successful_refunds)}</td>
                      <td className="host-number"><strong>{hostMoney(room.host_realized_revenue)}</strong></td>
                      <td>{room.occupancy_rate}% <small>{room.used_hours}/{room.capacity_hours} giờ</small></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </HostPanel>

        <HostPanel title="Hiệu suất theo Studio" description="Tổng hợp đơn đặt, dòng tiền khách hàng và doanh thu Host theo từng Studio.">
          {report.studio_performance.length === 0 ? (
            <HostEmptyState title="Chưa có dữ liệu Studio" description="Thay đổi bộ lọc để xem hiệu suất Studio."/>
          ) : (
            <div className="host-table-scroll">
              <table className="host-table">
                <thead>
                  <tr>
                    <th>Studio</th>
                    <th>Đơn / Hoàn thành</th>
                    <th>Thanh toán</th>
                    <th>Hoàn tiền</th>
                    <th>Tiền khách ròng</th>
                    <th>Doanh thu Host</th>
                  </tr>
                </thead>
                <tbody>
                  {report.studio_performance.map(st => (
                    <tr key={st.studio_id}>
                      <td><strong>{st.studio_name}</strong><small>{st.host_name}</small></td>
                      <td>{st.bookings} / {st.completed_bookings}</td>
                      <td className="host-number">{hostMoney(st.successful_payments)}</td>
                      <td className="host-number">{hostMoney(st.successful_refunds)}</td>
                      <td className="host-number">{hostMoney(st.net_customer_payments)}</td>
                      <td className="host-number"><strong>{hostMoney(st.host_realized_revenue)}</strong></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </HostPanel>

        {role === "admin" && !!report.host_performance.length && (
          <HostPanel title="Tổng hợp theo Chủ Studio" description="Đối chiếu kết quả kinh doanh và số dư hiện tại của từng Host.">
            <div className="host-table-scroll">
              <table className="host-table">
                <thead>
                  <tr>
                    <th>Chủ Studio</th>
                    <th>Số Studio</th>
                    <th>Đơn / Hoàn thành</th>
                    <th>Thanh toán</th>
                    <th>Hoàn tiền</th>
                    <th>Doanh thu Host</th>
                    <th>Chờ quyết toán / Khả dụng</th>
                  </tr>
                </thead>
                <tbody>
                  {report.host_performance.map(h => (
                    <tr key={h.host_id}>
                      <td><strong>{h.host_name}</strong></td>
                      <td>{h.studio_count}</td>
                      <td>{h.bookings} / {h.completed_bookings}</td>
                      <td className="host-number">{hostMoney(h.successful_payments)}</td>
                      <td className="host-number">{hostMoney(h.successful_refunds)}</td>
                      <td className="host-number"><strong>{hostMoney(h.host_realized_revenue)}</strong></td>
                      <td className="host-number">{hostMoney(h.pending_balance)} / {hostMoney(h.available_balance)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </HostPanel>
        )}
      </>}
    </div>
    {report && <PrintableRevenueReport report={report}/>}
  </>;
}
