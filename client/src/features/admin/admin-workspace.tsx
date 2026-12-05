"use client";
import Link from "next/link";
import { adminOverview, text } from "@/services/api/management";
import { LayoutDashboard, Users, UserCheck, ShieldCheck, Building2, ReceiptText, ScrollText, Settings, BarChart3, ClipboardList, ArrowUpRight, DoorOpen, Award } from "lucide-react";
import { ManagementWorkspace, type WorkspaceNavGroup } from "@/features/workspace/management-workspace";
import { WorkspaceSettings } from "@/features/workspace/workspace-settings";
import { HostPageHeader, HostPanel, HostKpi, HostEmptyState, HostResourceState } from "@/features/host/host-ui";
import { HostBookings, HostReports } from "@/features/host/host-activity";
import { AdminLoyaltyPage } from "./admin-loyalty";
import { useResource } from "@/services/api/use-resource";
import type { ApiBooking } from "@/services/api/contracts";
import { formatApiTime, bookingLabels, paymentStatusLabels, refundStatusLabels } from "@/services/api/contracts";
import { hostMoney } from "@/features/host/host-presentation";
import { AdminUsers } from "./system-pages";
import { RestAdminApplications as AdminApplications, RestAdminResources as AdminWorkspaceResources, RestAdminAudit as AdminAuditLogs, RestAdminRefunds as AdminRefundExceptions } from "./rest-pages";

const groups: WorkspaceNavGroup[] = [
  { label: "Tổng quan", links: [{ path: "", label: "Tổng quan", icon: LayoutDashboard }] },
  { label: "Quản lý người dùng", links: [{ path: "users", label: "Tài khoản", icon: Users }, { path: "host-requests", label: "Xét duyệt đối tác", icon: UserCheck }, { path: "roles", label: "Phân quyền", icon: ShieldCheck }] },
  { label: "Quản lý tài nguyên", links: [{ path: "studios", label: "Studio & phòng", icon: Building2 }] },
  { label: "Vận hành", links: [{ path: "bookings", label: "Giám sát đơn thuê", icon: ClipboardList }, { path: "refunds", label: "Ngoại lệ hoàn tiền", icon: ReceiptText }, { path: "loyalty", label: "Hạng thành viên & Điểm", icon: Award }, { path: "audit-logs", label: "Nhật ký hoạt động", icon: ScrollText }] },
  { label: "Không gian làm việc", links: [{ path: "reports", label: "Báo cáo", icon: BarChart3 }, { path: "settings", label: "Cài đặt", icon: Settings }] },
];
function AdminOverview() {
  const overview = useResource("/api/admin/overview", adminOverview);
  const data = overview.data;
  return <>
    <HostPageHeader
      title="Tổng quan vận hành hệ thống"
      description="Theo dõi tình trạng tài khoản, cơ sở Studio đang công khai và các hàng đợi cần quản trị viên xử lý."
      action={<Link className="btn secondary" href="/admin/reports"><BarChart3 size={17}/>Mở báo cáo doanh thu</Link>}
    />
    <HostResourceState resource={overview}/>
    {data && <>
      <div className="host-kpi-grid">
        <HostKpi
          label="Khách hàng hoạt động"
          value={data.active_customers}
          icon={<Users size={23}/>}
          tone="cyan"
          detail={`Khóa: ${data.locked_accounts} · Vô hiệu hóa: ${data.deactivated_accounts}`}
        />
        <HostKpi
          label="Chủ Studio hoạt động"
          value={data.active_hosts}
          icon={<UserCheck size={23}/>}
          tone="blue"
          detail={`${data.published_studios} Studio đang hoạt động`}
        />
        <HostKpi
          label="Phòng công khai"
          value={data.published_rooms}
          icon={<DoorOpen size={23}/>}
          tone="mint"
          detail={`Đơn hôm nay: ${data.today_bookings_count}`}
        />
        <HostKpi
          label="Tác vụ chờ xử lý"
          value={data.pending_actions.total}
          icon={<ClipboardList size={23}/>}
          tone="yellow"
          detail={`Duyệt phòng: ${data.pending_actions.room_reviews} · Hồ sơ Host: ${data.pending_actions.host_applications}`}
        />
      </div>

      <HostPanel
        title="Tình hình tài chính kỳ hiện tại"
        description={`Từ ${data.current_period.from} đến trước ${data.current_period.to} (giờ Việt Nam)`}
        action={<Link className="host-inline-link" href="/admin/reports">Báo cáo chi tiết &amp; in A4 <ArrowUpRight size={16}/></Link>}
      >
        <div className="host-overview-finance-strip">
          <div><span>Đơn phát sinh</span><strong>{data.current_period.total_bookings} ({data.current_period.completed_bookings} hoàn thành)</strong></div>
          <div><span>Thanh toán thành công</span><strong>{hostMoney(data.current_period.successful_payments)}</strong></div>
          <div><span>Hoàn tiền thành công</span><strong>{hostMoney(data.current_period.successful_refunds)}</strong></div>
          <div><span>Doanh thu Host đã kết toán</span><strong>{hostMoney(data.current_period.host_realized_revenue)}</strong></div>
        </div>
      </HostPanel>

      <div className="host-overview-grid">
        <HostPanel title="Hàng đợi cần xử lý" description="Truy cập trực tiếp các khu vực đang có mục chờ quản trị viên.">
          <div className="workspace-queue-links">
            <Link href="/admin/host-requests">
              <div><strong>Hồ sơ đăng ký Host chờ duyệt</strong><small>{data.pending_actions.host_applications} hồ sơ đang chờ</small></div>
              <ArrowUpRight size={18}/>
            </Link>
            <Link href="/admin/studios">
              <div><strong>Kiểm duyệt phòng mới</strong><small>{data.pending_actions.room_reviews} phòng chờ duyệt hiển thị</small></div>
              <ArrowUpRight size={18}/>
            </Link>
            <Link href="/admin/refunds">
              <div><strong>Ngoại lệ hoàn tiền</strong><small>{data.pending_actions.refund_exceptions} khoản hoàn chờ đối soát</small></div>
              <ArrowUpRight size={18}/>
            </Link>
            <Link href="/admin/users">
              <div><strong>Quản lý tài khoản</strong><small>Tra cứu, khóa/mở khóa hoặc vô hiệu hóa tài khoản</small></div>
              <ArrowUpRight size={18}/>
            </Link>
          </div>
        </HostPanel>

        <HostPanel
          title="Nhật ký vận hành gần đây"
          description="8 thao tác kiểm toán mới nhất trên hệ thống."
          action={<Link className="host-inline-link" href="/admin/audit-logs">Toàn bộ nhật ký <ArrowUpRight size={16}/></Link>}
        >
          {data.recent_activity.length === 0 ? (
            <HostEmptyState title="Chưa có hoạt động gần đây" description="Các thao tác quản trị sẽ hiển thị tại đây."/>
          ) : (
            <div className="host-table-scroll">
              <table className="host-table">
                <thead><tr><th>Hành động</th><th>Đối tượng</th><th>Thời gian</th></tr></thead>
                <tbody>
                  {data.recent_activity.map(item => (
                    <tr key={text(item.log_id)}>
                      <td><strong>{text(item.action)}</strong><small>{text(item.actor_name, "Hệ thống")}</small></td>
                      <td>{text(item.entity_type)} #{text(item.entity_id)}</td>
                      <td>{formatApiTime(text(item.created_at, ""))}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </HostPanel>
      </div>
    </>}
  </>;
}
function AdminBookingDetail({ id }: { id: string }) {
  const booking = useResource<ApiBooking>(`/api/bookings/${encodeURIComponent(id)}`);
  const b = booking.data;
  return <><HostPageHeader title="Chi tiết đơn thuê" description="Thông tin giám sát đơn thuê, chỉ xem." action={<Link className="btn secondary" href="/admin/bookings">Về danh sách</Link>}/><HostResourceState resource={booking}/>{b && <HostPanel title={b.booking_code} description={b.room_name}><div className="workspace-module-context"><div><strong>{bookingLabels[b.status] ?? b.status}</strong>{b.payment_status && <p>Thanh toán: {paymentStatusLabels[b.payment_status] ?? b.payment_status}</p>}<p>{formatApiTime(b.start_time)} – {formatApiTime(b.end_time)}</p></div><div><strong>Tổng: {hostMoney(b.total_amount)}</strong><p>Tiền cọc: {hostMoney(b.deposit_amount)}</p></div><div><strong>Giao dịch được ghi nhận</strong>{b.payments?.length ? b.payments.map(payment => <p key={payment.payment_id}>{payment.payment_type} · {hostMoney(payment.amount)} · {payment.status}</p>) : <p>Chưa có giao dịch.</p>}{!!b.refunds?.length && <><strong style={{ display: "block", marginTop: "0.75rem" }}>Hoàn tiền</strong>{b.refunds.map(ref => <p key={ref.refund_id}>{ref.transaction_code} · {hostMoney(ref.amount)} · {refundStatusLabels[ref.status] ?? ref.status} · {ref.reason}</p>)}</>}</div></div></HostPanel>}</>;
}
export function AdminWorkspace({ segments }: { segments: string[] }) {
  const path = segments[0] === "analytics" ? "reports" : segments[0] === "promotions" ? "loyalty" : segments[0] ?? "";
  let content;
  if (!path) content = <AdminOverview/>;
  else if (path === "users" || path === "roles") content = <AdminUsers key={path} permissions={path === "roles"}/>;
  else if (path === "settings") content = <WorkspaceSettings role="admin"/>;
  else if (path === "studios") content = <AdminWorkspaceResources/>;
  else if (path === "equipments") content = <HostPanel title="Phạm vi quản lý thiết bị" description="Thiết bị thuộc quyền quản lý trực tiếp của từng Chủ Studio."><HostEmptyState title="Quản lý thiết bị thuộc quyền Chủ Studio" description="Quản trị viên chỉ đối soát dữ liệu qua báo cáo và giám sát đơn thuê; việc tạo, sửa hoặc ngừng cung cấp thiết bị được thực hiện trong không gian làm việc của Chủ Studio." action={<Link className="btn secondary" href="/admin/studios">Về Studio & phòng</Link>}/></HostPanel>;
  else if (path === "host-requests") content = <AdminApplications/>;
  else if (path === "loyalty") content = <AdminLoyaltyPage/>;
  else if (path === "audit-logs") content = <AdminAuditLogs/>;
  else if (path === "refunds") content = <AdminRefundExceptions/>;
  else if (path === "reports") content = <HostReports role="admin"/>;
  else if (path === "bookings") content = segments[1] ? <AdminBookingDetail id={segments[1]}/> : <HostBookings basePath="/admin/bookings"/>;
  else content = <HostEmptyState title="Không tìm thấy trang" description="Chọn một chức năng trong thanh điều hướng." action={<Link className="btn" href="/admin">Về tổng quan</Link>}/>;
  return <ManagementWorkspace role="admin" path={path} title={groups.flatMap(group => group.links).find(link => link.path === path)?.label ?? "Quản trị hệ thống"} groups={groups}>{content}</ManagementWorkspace>;
}
