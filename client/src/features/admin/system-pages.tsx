"use client";
import { useState } from "react";
import Link from "next/link";
import { Search, RotateCcw, ShieldCheck, ArrowUpRight, UserX } from "lucide-react";
import { useApiSession } from "@/components/api-session";
import { useApiAction } from "@/components/api-ui";
import { Modal } from "@/components/ui";
import { apiRequest, ApiError } from "@/services/api/client";
import { useResource } from "@/services/api/use-resource";
import type { ApiUser } from "@/services/api/contracts";
import type { HostRoom } from "@/features/host/host-types";
import { records, text } from "@/services/api/management";
import { HostPageHeader, HostPanel, HostResourceState, HostEmptyState, HostPagination, HostImage } from "@/features/host/host-ui";

const roles = { customer: "Khách hàng", host: "Chủ Studio", admin: "Quản trị viên" };
const statusLabels: Record<string, string> = {
  active: "Hoạt động",
  locked: "Đã khóa",
  deactivated: "Đã vô hiệu hóa",
};

export function AdminUsers({ permissions = false }: { permissions?: boolean }) {
  const session = useApiSession(), action = useApiAction();
  const [page, setPage] = useState(1), [query, setQuery] = useState("");
  const [draft, setDraft] = useState({ search: "", role: "", status: "" }), [saved, setSaved] = useState("");
  const [deleteTarget, setDeleteTarget] = useState<ApiUser | null>(null);
  const [deleteReason, setDeleteReason] = useState("");
  const [deleteBusy, setDeleteBusy] = useState(false);
  const [deleteError, setDeleteError] = useState("");
  const list = useResource<{ items: ApiUser[]; total_pages: number; total_items: number }>(`/api/admin/users?page=${page}&limit=12&${query}`);
  const catalog = useResource("/api/admin/roles", records);

  function mutate(user: ApiUser, kind: "role" | "status", value: string) {
    const consequence = kind === "role"
      ? `Đổi vai trò của ${user.email} thành ${roles[value as keyof typeof roles]}? Quyền truy cập của tài khoản sẽ thay đổi.`
      : `${value === "locked" ? "Khóa" : "Mở khóa"} tài khoản ${user.email}? ${value === "locked" ? "Tài khoản sẽ không thể tiếp tục truy cập các chức năng cần đăng nhập." : "Tài khoản được phép đăng nhập trở lại."}`;
    if (!window.confirm(consequence)) return;
    setSaved("");
    void action.run(async () => {
      await apiRequest(`/api/admin/users/${user.user_id}/${kind}`, { method: "PATCH", body: { [kind]: value } });
      list.reload();
      setSaved("Thay đổi tài khoản đã được máy chủ xác nhận.");
    });
  }

  async function confirmDeactivate() {
    if (!deleteTarget || deleteBusy) return;
    setDeleteBusy(true);
    setDeleteError("");
    setSaved("");
    try {
      await apiRequest(`/api/admin/users/${deleteTarget.user_id}`, {
        method: "DELETE",
        body: deleteReason.trim() ? { reason: deleteReason.trim() } : {},
      });
      setDeleteTarget(null);
      setDeleteReason("");
      list.reload();
      setSaved(`Đã vô hiệu hóa an toàn tài khoản ${deleteTarget.full_name} (${roles[deleteTarget.role]}). Mọi dữ liệu lịch sử được giữ nguyên.`);
    } catch (error) {
      setDeleteError(error instanceof ApiError ? error.message : "Không thể vô hiệu hóa tài khoản lúc này.");
    } finally {
      setDeleteBusy(false);
    }
  }

  const reset = () => { setDraft({ search: "", role: "", status: "" }); setQuery(""); setPage(1); };

  return <>
    <HostPageHeader title={permissions ? "Vai trò & phân quyền" : "Quản lý tài khoản"} description={permissions ? "Xem vai trò tài khoản và các thao tác phân công hiện được hỗ trợ." : "Tra cứu và quản lý tài khoản trong hệ thống."}/>
    <HostResourceState resource={catalog}/>
    {permissions && <>
      <div className="workspace-role-explanation">
        {catalog.data?.map(item => <div key={text(item.role_id)}><ShieldCheck size={22}/><h2>{text(item.role_name)}</h2><p>{text(item.description)}</p></div>)}
      </div>
      <HostPanel title="Phạm vi phân quyền hiện tại"><p>Danh mục vai trò do máy chủ cung cấp. API chưa trả ma trận quyền chi tiết hoặc hỗ trợ tạo vai trò.</p></HostPanel>
    </>}
    <form className="workspace-admin-filters" onSubmit={event => { event.preventDefault(); setQuery(new URLSearchParams(draft).toString()); setPage(1); }}>
      <label>Tìm tài khoản<input aria-label="Tìm tài khoản" name="search" placeholder="Tên, email hoặc số điện thoại" value={draft.search} onChange={event => setDraft({ ...draft, search: event.target.value })}/></label>
      <label>Vai trò<select aria-label="Vai trò" value={draft.role} onChange={event => setDraft({ ...draft, role: event.target.value })}><option value="">Tất cả vai trò</option>{Object.entries(roles).map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></label>
      <label>Trạng thái<select aria-label="Trạng thái" value={draft.status} onChange={event => setDraft({ ...draft, status: event.target.value })}><option value="">Tất cả trạng thái</option><option value="active">Hoạt động</option><option value="locked">Đã khóa</option><option value="deactivated">Đã vô hiệu hóa</option></select></label>
      <button className="btn" type="submit"><Search size={17}/>Tìm kiếm</button>
      <button className="btn secondary" type="button" onClick={reset}><RotateCcw size={17}/>Xóa bộ lọc</button>
    </form>
    {action.error && <p className="host-form-error" role="alert">{action.error}</p>}
    {saved && <p className="host-success" role="status">{saved}</p>}
    <HostPanel title={permissions ? "Phân công vai trò tài khoản" : "Danh sách tài khoản"} description={list.data ? `${list.data.total_items} tài khoản phù hợp` : undefined}>
      <HostResourceState resource={list}/>
      {list.data?.items.length === 0 && <HostEmptyState title="Không tìm thấy tài khoản" description="Thử tìm kiếm khác hoặc xóa bộ lọc đang áp dụng." action={<button className="btn secondary" onClick={reset}>Xóa bộ lọc</button>}/>}
      {!!list.data?.items.length && <div className="host-table-scroll" tabIndex={0} aria-label="Bảng tài khoản có thể cuộn ngang"><table className="host-table"><thead><tr><th>Tài khoản</th><th>Email</th><th>Vai trò hiện tại</th><th>Trạng thái</th><th>{permissions ? "Phân công" : "Thao tác tài khoản"}</th></tr></thead><tbody>{list.data.items.map(user => {
        const userStatus = user.status ?? "active";
        const isSelf = user.user_id === session.user?.user_id;
        const isDeactivated = userStatus === "deactivated";
        return <tr key={user.user_id}>
          <td><strong>{user.full_name}</strong>{isSelf && <small>Phiên của bạn</small>}{user.deactivation_reason && <small>Lý do: {user.deactivation_reason}</small>}</td>
          <td>{user.email}<small>{user.phone}</small></td>
          <td><span className="host-badge">{roles[user.role]}</span></td>
          <td><span className="host-badge" data-status={isDeactivated || userStatus === "locked" ? "rejected" : userStatus}>{statusLabels[userStatus] ?? userStatus}</span></td>
          <td>
            {!isSelf && !isDeactivated && (permissions
              ? user.role !== "admin" && <button className="btn secondary" disabled={action.busy || !catalog.data?.some(item => item.role_name === (user.role === "host" ? "customer" : "host"))} onClick={() => mutate(user, "role", user.role === "host" ? "customer" : "host")}>{user.role === "host" ? "Chuyển thành khách" : "Cấp vai trò Host"}</button>
              : <div className="host-actions">
                  <button className="btn secondary" disabled={action.busy || deleteBusy} onClick={() => mutate(user, "status", userStatus === "locked" ? "active" : "locked")}>{userStatus === "locked" ? "Mở khóa" : "Khóa"}</button>
                  <button className="btn destructive" type="button" disabled={action.busy || deleteBusy} onClick={() => { setDeleteError(""); setDeleteReason(""); setDeleteTarget(user); }} aria-label={`Xóa tài khoản ${user.full_name}`}><UserX size={16}/>Xóa tài khoản</button>
                </div>
            )}
          </td>
        </tr>;
      })}</tbody></table></div>}
      <p className="workspace-admin-note">Không thể tự khóa, tự vô hiệu hóa tài khoản đang đăng nhập hoặc vô hiệu hóa quản trị viên hoạt động cuối cùng. Thao tác “Xóa tài khoản” áp dụng vô hiệu hóa mềm để giữ nguyên đơn đặt, thanh toán, hoàn tiền và sổ cái lịch sử.</p>
    </HostPanel>
    <HostPagination page={page} total={list.data?.total_pages ?? 1} onChange={setPage} loading={list.loading}/>
    {deleteTarget && (
      <Modal title="Xác nhận xóa (vô hiệu hóa) tài khoản" onClose={() => { if (!deleteBusy) setDeleteTarget(null); }} className="host-dialog">
        <div className="host-editor">
          <div className="host-editor-intro">
            <span>{deleteTarget.full_name} · {roles[deleteTarget.role]}</span>
            <p>{deleteTarget.email}</p>
          </div>
          <p><strong>Cơ chế thực hiện:</strong> Hệ thống sẽ <strong>vô hiệu hóa tài khoản</strong> và thu hồi mọi phiên đăng nhập đang hoạt động (không xóa vật lý dữ liệu).</p>
          <ul style={{ margin: "12px 0 16px", paddingLeft: "20px", lineHeight: 1.6 }}>
            <li>Tài khoản sẽ bị chặn đăng nhập mới và toàn bộ token hiện tại bị vô hiệu lực.</li>
            <li>Các bản ghi lịch sử (đơn đặt phòng, thanh toán, hoàn tiền, sổ cái tài chính) được giữ nguyên để đối soát.</li>
            {deleteTarget.role === "host" && <li>Các Studio thuộc Chủ Studio này sẽ được chuyển sang trạng thái ẩn (inactive).</li>}
            <li>Máy chủ sẽ từ chối nếu tài khoản còn đơn chưa kết thúc, hoàn tiền chờ xử lý hoặc số dư Host chưa tất toán.</li>
          </ul>
          <label>Lý do vô hiệu hóa (tùy chọn)
            <textarea name="reason" maxLength={500} value={deleteReason} onChange={e => setDeleteReason(e.target.value)} disabled={deleteBusy} placeholder="Ví dụ: Chủ tài khoản yêu cầu ngừng hoạt động hoặc vi phạm quy chế"/>
          </label>
          {deleteError && <p className="host-form-error" role="alert">{deleteError}</p>}
          <div className="host-editor-footer">
            <button type="button" className="btn secondary" disabled={deleteBusy} onClick={() => setDeleteTarget(null)}>Hủy</button>
            <button type="button" className="btn destructive" disabled={deleteBusy} onClick={() => void confirmDeactivate()}>
              {deleteBusy ? "Đang xử lý…" : "Xác nhận vô hiệu hóa tài khoản"}
            </button>
          </div>
        </div>
      </Modal>
    )}
  </>;
}

export function AdminCatalog() {
  const [page, setPage] = useState(1), [keyword, setKeyword] = useState(""), [draft, setDraft] = useState("");
  const list = useResource<{ items: HostRoom[]; pagination: { total_items: number; total_pages: number } }>(`/api/rooms?page=${page}&limit=12&keyword=${encodeURIComponent(keyword)}`);
  return <><HostPageHeader title="Studio & phòng" description="Tham khảo các phòng đang công khai trên StudioHub."/><HostPanel title="Phạm vi danh mục"><p>Danh sách dưới đây chỉ gồm các phòng đang công khai. Quản lý toàn bộ Studio, phòng ẩn hoặc bảo trì và các thao tác quản trị chưa được hỗ trợ tại đây.</p></HostPanel>
    <form className="workspace-admin-filters" onSubmit={event => { event.preventDefault(); setKeyword(draft.trim()); setPage(1); }}><label>Tìm Studio / phòng<input aria-label="Tìm Studio / phòng" value={draft} onChange={event => setDraft(event.target.value)} placeholder="Tên Studio hoặc phòng"/></label><button className="btn" type="submit"><Search size={17}/>Tìm kiếm</button><button className="btn secondary" type="button" onClick={() => { setDraft(""); setKeyword(""); setPage(1); }}>Xóa bộ lọc</button></form>
    <HostPanel title="Phòng đang công khai" description={list.data ? `${list.data.pagination.total_items} phòng trong danh mục công khai` : undefined}><HostResourceState resource={list}/>{list.data?.items.length === 0 && <HostEmptyState title="Không tìm thấy phòng công khai" description="Thử một từ khóa khác hoặc xóa bộ lọc."/>}{!!list.data?.items.length && <div className="host-table-scroll" tabIndex={0} aria-label="Danh mục phòng công khai"><table className="host-table"><thead><tr><th>Phòng</th><th>Studio</th><th>Diện tích / sức chứa</th><th><span className="host-sr-only">Xem phòng</span></th></tr></thead><tbody>{list.data.items.map(room => <tr key={room.room_id}><td><div className="host-table-resource"><HostImage src={room.thumbnail_url} alt={room.name}/><strong>{room.name}</strong></div></td><td>{room.studio?.name}<small>{room.studio?.district}, {room.studio?.city}</small></td><td>{room.area} m²<small>{room.capacity} người</small></td><td><Link className="host-icon-button" href={`/rooms/${room.room_id}`} target="_blank" rel="noopener noreferrer" aria-label={`Xem ${room.name}`}><ArrowUpRight size={18}/></Link></td></tr>)}</tbody></table></div>}</HostPanel><HostPagination page={page} total={list.data?.pagination.total_pages ?? 1} onChange={setPage} loading={list.loading}/></>;
}
