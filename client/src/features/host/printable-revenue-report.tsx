"use client";

import type { FinancialReportSummary } from "@/services/api/management";
import { hostMoney } from "./host-presentation";

function formatVnDate(dateStr: string): string {
  return dateStr ? dateStr.split("-").reverse().join("/") : "—";
}

export function PrintableRevenueReport({ report }: { report: FinancialReportSummary }) {
  const isHost = report.scope.role === "host";
  const fin = report.financials;
  const bk = report.bookings;

  return (
    <section className="printable-revenue-report" aria-label="Bản in báo cáo doanh thu A4">
      <header className="print-report-header">
        <div>
          <div className="print-report-brand">StudioHub</div>
          <h2 className="print-report-title">
            {isHost ? "BÁO CÁO DOANH THU CHỦ STUDIO" : "BÁO CÁO DOANH THU TOÀN HỆ THỐNG"}
          </h2>
          <p>
            <strong>Phạm vi:</strong> {report.scope.label}
          </p>
        </div>
        <div className="print-report-meta">
          <p>
            <strong>Kỳ báo cáo:</strong> {formatVnDate(report.period.from)} – trước{" "}
            {formatVnDate(report.period.to)} ({report.period.days} ngày)
          </p>
          <p>
            <strong>Ngày xuất báo cáo:</strong> {report.generated_at}
          </p>
          <p>
            <strong>Múi giờ:</strong> {report.timezone}
          </p>
        </div>
      </header>

      <div className="print-report-kpis">
        <div className="print-report-kpi">
          <span>Tổng đơn đặt / Hoàn thành / Hủy</span>
          <strong>
            {bk.total} / {bk.completed} / {bk.cancelled}
          </strong>
        </div>
        <div className="print-report-kpi">
          <span>Thanh toán khách hàng thành công</span>
          <strong>{hostMoney(fin.successful_payments)}</strong>
        </div>
        <div className="print-report-kpi">
          <span>Hoàn tiền thành công ({fin.refund_count})</span>
          <strong>{hostMoney(fin.successful_refunds)}</strong>
        </div>
        <div className="print-report-kpi">
          <span>Doanh thu thực nhận Host</span>
          <strong>{hostMoney(fin.host_realized_revenue)}</strong>
        </div>
      </div>

      <section className="print-report-section">
        <h3>1. Tổng hợp tài chính chuẩn hóa (không tính trùng hoàn tiền)</h3>
        <table className="print-report-table">
          <thead>
            <tr>
              <th>Khoản mục tài chính</th>
              <th className="print-report-num">Giá trị (VND)</th>
              <th>Mốc thời gian &amp; định nghĩa ghi nhận</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td>Tổng giá trị đơn gốc (trước giảm giá)</td>
              <td className="print-report-num">{hostMoney(fin.original_booking_value)}</td>
              <td>{report.timestamp_definitions.bookings}</td>
            </tr>
            <tr>
              <td>Ưu đãi hạng thành viên (nền tảng chi trả)</td>
              <td className="print-report-num">-{hostMoney(fin.membership_discount)}</td>
              <td>Giảm trừ trên đơn (nền tảng trợ giá cho Host khi hoàn tất)</td>
            </tr>
            <tr>
              <td>Ưu đãi khách quen của Host</td>
              <td className="print-report-num">-{hostMoney(fin.host_loyalty_discount)}</td>
              <td>Giảm trừ trực tiếp từ chính sách Host</td>
            </tr>
            <tr>
              <td>Tổng khách hàng cần thanh toán (sau ưu đãi)</td>
              <td className="print-report-num">{hostMoney(fin.customer_payable_amount)}</td>
              <td>Giá trị đơn thực tế (không bao gồm đơn hết hạn/từ chối)</td>
            </tr>
            <tr>
              <td>Thanh toán thành công trong kỳ</td>
              <td className="print-report-num">{hostMoney(fin.successful_payments)}</td>
              <td>{report.timestamp_definitions.payments}</td>
            </tr>
            <tr>
              <td>Hoàn tiền thành công trong kỳ</td>
              <td className="print-report-num">-{hostMoney(fin.successful_refunds)}</td>
              <td>{report.timestamp_definitions.refunds}</td>
            </tr>
            <tr>
              <td>Tiền khách ròng (Thanh toán - Hoàn tiền)</td>
              <td className="print-report-num">{hostMoney(fin.net_customer_payments)}</td>
              <td>Không tính trùng khoản hoàn khi trừ doanh thu ròng</td>
            </tr>
            <tr>
              <td>Trợ giá ưu đãi thành viên từ nền tảng</td>
              <td className="print-report-num">{hostMoney(fin.platform_subsidies)}</td>
              <td>{report.timestamp_definitions.settlement}</td>
            </tr>
            <tr>
              <td>
                <strong>Doanh thu thực nhận của Host (đã kết toán)</strong>
              </td>
              <td className="print-report-num">
                <strong>{hostMoney(fin.host_realized_revenue)}</strong>
              </td>
              <td>Số liệu khớp sổ cái tài chính Host</td>
            </tr>
            <tr>
              <td>Số dư chờ quyết toán / Khả dụng hiện tại</td>
              <td className="print-report-num">
                {hostMoney(fin.pending_settlement)} / {hostMoney(fin.available_balance)}
              </td>
              <td>Ảnh chụp số dư tài khoản tài chính Host tại thời điểm xuất</td>
            </tr>
          </tbody>
        </table>
        {fin.unresolved_bookings_count > 0 && (
          <p className="print-report-note">
            Lưu ý đối soát: Có {fin.unresolved_bookings_count} đơn đã từ chối/hết hạn cần xử lý hoàn tiền hoặc đối soát thủ công.
          </p>
        )}
      </section>

      {!!report.room_performance.length && (
        <section className="print-report-section">
          <h3>2. Hiệu suất chi tiết theo từng phòng</h3>
          <table className="print-report-table">
            <thead>
              <tr>
                <th>Phòng / Studio</th>
                <th className="print-report-num">Đơn / Hoàn thành</th>
                <th className="print-report-num">Thanh toán</th>
                <th className="print-report-num">Hoàn tiền</th>
                <th className="print-report-num">Tiền khách ròng</th>
                <th className="print-report-num">Doanh thu Host</th>
                <th className="print-report-num">Công suất</th>
              </tr>
            </thead>
            <tbody>
              {report.room_performance.map(room => (
                <tr key={room.room_id}>
                  <td>
                    {room.room_name} · {room.studio_name}
                  </td>
                  <td className="print-report-num">
                    {room.bookings} / {room.completed_bookings}
                  </td>
                  <td className="print-report-num">{hostMoney(room.successful_payments)}</td>
                  <td className="print-report-num">{hostMoney(room.successful_refunds)}</td>
                  <td className="print-report-num">{hostMoney(room.net_customer_payments)}</td>
                  <td className="print-report-num">{hostMoney(room.host_realized_revenue)}</td>
                  <td className="print-report-num">{room.occupancy_rate}%</td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}

      {!isHost && !!report.host_performance.length && (
        <section className="print-report-section">
          <h3>3. Tổng hợp theo Chủ Studio</h3>
          <table className="print-report-table">
            <thead>
              <tr>
                <th>Chủ Studio</th>
                <th className="print-report-num">Studio</th>
                <th className="print-report-num">Đơn</th>
                <th className="print-report-num">Thanh toán</th>
                <th className="print-report-num">Hoàn tiền</th>
                <th className="print-report-num">Doanh thu Host</th>
              </tr>
            </thead>
            <tbody>
              {report.host_performance.map(host => (
                <tr key={host.host_id}>
                  <td>{host.host_name}</td>
                  <td className="print-report-num">{host.studio_count}</td>
                  <td className="print-report-num">{host.bookings}</td>
                  <td className="print-report-num">{hostMoney(host.successful_payments)}</td>
                  <td className="print-report-num">{hostMoney(host.successful_refunds)}</td>
                  <td className="print-report-num">{hostMoney(host.host_realized_revenue)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}

      {!!report.daily_series.length && (
        <section className="print-report-section">
          <h3>{!isHost && report.host_performance.length ? "4." : "3."} Bảng doanh thu chi tiết theo ngày</h3>
          <table className="print-report-table">
            <thead>
              <tr>
                <th>Ngày</th>
                <th className="print-report-num">Đơn</th>
                <th className="print-report-num">Hoàn thành</th>
                <th className="print-report-num">Hủy</th>
                <th className="print-report-num">Thanh toán</th>
                <th className="print-report-num">Hoàn tiền</th>
                <th className="print-report-num">Tiền khách ròng</th>
                <th className="print-report-num">Doanh thu Host</th>
              </tr>
            </thead>
            <tbody>
              {report.daily_series.map(day => (
                <tr key={day.date}>
                  <td>{formatVnDate(day.date)}</td>
                  <td className="print-report-num">{day.bookings}</td>
                  <td className="print-report-num">{day.completed_bookings}</td>
                  <td className="print-report-num">{day.cancelled_bookings}</td>
                  <td className="print-report-num">{hostMoney(day.successful_payments)}</td>
                  <td className="print-report-num">{hostMoney(day.successful_refunds)}</td>
                  <td className="print-report-num">{hostMoney(day.net_customer_payments)}</td>
                  <td className="print-report-num">{hostMoney(day.host_realized_revenue)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}
    </section>
  );
}
