"use client";
import Link from "next/link";
import { useResource } from "@/services/api/use-resource";
import { hostOverview, reportSeries, text } from "@/services/api/management";
import { HostPanel, HostPageHeader, HostResourceState, HostEmptyState, HostKpi, HostStatusBadge } from "./host-ui";
import { hostMoney } from "./host-presentation";
import { formatApiTime, paymentStatusLabels } from "@/services/api/contracts";
import { CalendarDays, Clock3, DoorOpen, Wallet, Banknote, BarChart3, ArrowUpRight, Sparkles } from "lucide-react";

export function RestHostOverview() {
  const resource = useResource("/api/host/overview", hostOverview);
  const data = resource.data;
  const upcoming = data?.upcoming_bookings ?? [];
  const todayList = data?.today_bookings ?? [];
  const attention = data?.attention_bookings ?? [];
  const recent = data?.recent_activity ?? [];

  return <>
    <HostPageHeader
      title="Tổng quan vận hành Host"
      description="Theo dõi ca thuê hôm nay, đơn cần xử lý và tình trạng số dư thực tế tại các Studio của bạn."
      action={<div className="host-actions">
        <Link className="btn secondary" href="/host/calendar"><CalendarDays size={17}/>Lịch phòng</Link>
        <Link className="btn" href="/host/insights"><Sparkles size={17}/>Phân tích thông minh</Link>
      </div>}
    />
    <HostResourceState resource={resource}/>
    {data && <>
      <div className="host-kpi-grid">
        <HostKpi
          label="Đơn hôm nay"
          value={data.today_bookings_count}
          icon={<CalendarDays size={22}/>}
          tone="cyan"
          detail={`${data.upcoming_bookings_count} đơn sắp tới`}
        />
        <HostKpi
          label="Cần xác nhận / Check-in"
          value={`${data.awaiting_confirmation_count} / ${data.awaiting_checkin_count}`}
          icon={<Clock3 size={22}/>}
          tone="yellow"
          detail={`${data.checked_in_count} ca đang sử dụng`}
        />
        <HostKpi
          label="Phòng hoạt động"
          value={data.active_rooms}
          icon={<DoorOpen size={22}/>}
          tone="blue"
          detail={`${data.active_studios} Studio · ${data.published_rooms} phòng đang đăng`}
        />
        <HostKpi
          label="Số dư khả dụng"
          value={hostMoney(data.available_balance)}
          icon={<Wallet size={22}/>}
          tone="mint"
          detail={`Chờ quyết toán: ${hostMoney(data.pending_settlement)}`}
        />
      </div>

      {data.current_period && (
        <HostPanel
          title="Tóm tắt tài chính kỳ hiện tại"
          description={`Từ ${data.current_period.from} đến trước ${data.current_period.to} (giờ Việt Nam)`}
          action={<Link className="host-inline-link" href="/host/reports">Mở báo cáo chi tiết <ArrowUpRight size={16}/></Link>}
        >
          <div className="host-overview-finance-strip">
            <div><span>Thanh toán thành công</span><strong>{hostMoney(data.current_period.successful_payments)}</strong></div>
            <div><span>Hoàn tiền thành công</span><strong>{hostMoney(data.current_period.successful_refunds)}</strong></div>
            <div><span>Doanh thu thực nhận Host</span><strong>{hostMoney(data.current_period.host_realized_revenue)}</strong></div>
            <div><span>Đơn phát sinh</span><strong>{data.current_period.total_bookings}</strong></div>
          </div>
          {data.unresolved_bookings_count > 0 && (
            <p className="host-form-error" role="status">
              Lưu ý: Có {data.unresolved_bookings_count} đơn đã từ chối/hết hạn đang chờ đối soát hoàn tiền trong mục{" "}
              <Link className="host-inline-link" href="/host/finance">Số dư &amp; hoàn tiền</Link>.
            </p>
          )}
        </HostPanel>
      )}

      <div className="host-overview-grid">
        <HostPanel
          title="Đơn hôm nay &amp; cần chú ý"
          description="Ưu tiên các ca thuê trong ngày, đơn chờ duyệt hoặc đang check-in."
          action={<Link className="host-inline-link" href="/host/bookings">Quản lý đơn <ArrowUpRight size={16}/></Link>}
        >
          {todayList.length === 0 && attention.length === 0 && (
            <HostEmptyState title="Chưa có ca cần xử lý ngay" description="Các ca thuê hôm nay hoặc đơn chờ xác nhận sẽ hiển thị tại đây."/>
          )}
          {(todayList.length > 0 ? todayList : attention).map(item => (
            <article key={text(item.booking_id)} className="host-room-row">
              <div>
                <Link className="host-inline-link" href={`/host/bookings/${text(item.booking_id)}`}>{text(item.booking_code)}</Link>
                <p>{text(item.room_name)} · {formatApiTime(text(item.start_time, ""))}</p>
                {Boolean(item.payment_status) && <small>Thanh toán: {paymentStatusLabels[text(item.payment_status)] ?? text(item.payment_status)}</small>}
              </div>
              <HostStatusBadge status={text(item.status)}/>
            </article>
          ))}
        </HostPanel>

        <HostPanel
          title="Đơn sắp tới"
          description="Tối đa 10 ca thuê kế tiếp thuộc quyền quản lý của bạn."
          action={<Link className="host-inline-link" href="/host/calendar">Mở lịch <ArrowUpRight size={16}/></Link>}
        >
          {upcoming.length === 0 && <HostEmptyState title="Chưa có đơn thuê sắp tới" description="Đơn mới sẽ xuất hiện ở đây."/>}
          {upcoming.map(item => (
            <article key={text(item.booking_id)} className="host-room-row">
              <div>
                <Link className="host-inline-link" href={`/host/bookings/${text(item.booking_id)}`}>{text(item.booking_code)}</Link>
                <p>{text(item.room_name)} · {formatApiTime(text(item.start_time, ""))}</p>
              </div>
              <HostStatusBadge status={text(item.status)}/>
            </article>
          ))}
        </HostPanel>
      </div>

      <div className="host-overview-bottom">
        <HostPanel title="Hoạt động gần đây" description="Cập nhật đơn thuê mới nhất tại Studio của bạn.">
          {recent.length === 0 && <HostEmptyState title="Chưa có cập nhật mới" description="Hoạt động đặt, thanh toán và hoàn tất đơn sẽ hiển thị tại đây."/>}
          {recent.map(item => (
            <article key={`recent-${text(item.booking_id)}`} className="host-room-row">
              <div>
                <Link className="host-inline-link" href={`/host/bookings/${text(item.booking_id)}`}>{text(item.booking_code)}</Link>
                <p>{text(item.room_name)} · {hostMoney(Number(item.total_amount ?? 0))}</p>
              </div>
              <HostStatusBadge status={text(item.status)}/>
            </article>
          ))}
        </HostPanel>
        <div className="host-quick-panel">
          <span className="host-eyebrow">Điều hướng nhanh</span>
          <h2>Vận hành hàng ngày.<br/>Dễ theo dõi.</h2>
          <p>Phân tách theo dõi trực tiếp tại Tổng quan và phân tích lịch sử chi tiết tại Báo cáo.</p>
          <Link href="/host/bookings">Quản lý đơn thuê <ArrowUpRight size={18}/></Link>
          <Link href="/host/equipments">Quản lý thiết bị <ArrowUpRight size={18}/></Link>
          <Link href="/host/finance">Số dư &amp; hoàn tiền <Banknote size={18}/></Link>
          <Link href="/host/reports">Báo cáo &amp; In doanh thu <BarChart3 size={18}/></Link>
          <Link href="/host/insights">Phân tích thông minh (AI) <Sparkles size={18}/></Link>
        </div>
      </div>
    </>}
  </>;
}

export function RestReportSeries({ role, period }: { role: "host" | "admin"; period: string }) {
  const resource = useResource(`/api/${role}/reports/series${period ? `?${period}` : ""}`, reportSeries);
  const rows = resource.data?.series;
  const maxBookings = Math.max(1, ...(rows ?? []).map(row => Number(row.bookings)));
  const maxRevenue = Math.max(1, ...(rows ?? []).map(row => Number(row.revenue)));
  return <HostPanel title="Xu hướng theo ngày trong kỳ" description={`${role === "host" ? "Tất cả Studio thuộc Host" : "Toàn hệ thống"} · ngày theo giờ Việt Nam. Biểu đồ dùng đúng dữ liệu API trả về.`}><HostResourceState resource={resource}/>{rows?.length === 0 && <HostEmptyState title="Chưa có số liệu xu hướng" description="Chọn kỳ khác để tra cứu."/>}{!!rows?.length && <><div className="host-report-charts">{([{ key: "bookings", title: "Đơn bắt đầu thuê", color: "bookings" }, { key: "revenue", title: "Doanh thu đơn hoàn tất", color: "revenue" }] as const).map(chart => <section className="host-report-chart" key={chart.key} aria-label={chart.title}><h3>{chart.title}</h3><div className="host-report-bars" style={{ gridTemplateColumns: `repeat(${rows.length}, minmax(10px, 1fr))` }}>{rows.map(row => { const value = Number(row[chart.key]); const max = chart.key === "bookings" ? maxBookings : maxRevenue; const height = value > 0 ? Math.max(5, value / max * 100) : 0; return <div className="host-report-bar-item" key={`${chart.key}-${text(row.date)}`} title={`${text(row.date)}: ${chart.key === "revenue" ? hostMoney(value) : value}`}><div className="host-report-bar-track"><span className={`host-report-bar ${chart.color}`} style={{ height: `${height}%` }}/></div><small>{text(row.date).slice(8, 10)}</small></div>; })}</div><p className="host-report-axis">Ngày trong tháng · rê chuột lên cột để xem số liệu chính xác</p></section>)}</div><div className="host-table-scroll"><table className="host-table"><thead><tr><th>Ngày</th><th>Đơn bắt đầu thuê</th><th>Doanh thu đơn hoàn tất (VND)</th></tr></thead><tbody>{rows.map(row => <tr key={text(row.date)}><td>{text(row.date)}</td><td>{text(row.bookings)}</td><td>{hostMoney(Number(row.revenue))}</td></tr>)}</tbody></table></div></>}</HostPanel>;
}
