"use client";
import { useState } from "react";
import { useResource } from "@/services/api/use-resource";
import { apiRequest } from "@/services/api/client";
import { records, record, text } from "@/services/api/management";
import { useApiAction } from "@/components/api-ui";
import { HostEditor, HostPanel, HostResourceState, HostEmptyState, HostAddButton, HostPageHeader, HostStatusBadge, hostStatusOptions } from "./host-ui";
import { useHostContext } from "./host-context";
import type { HostRoom } from "./host-types";

const roomMetric = new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 1 });

function roomRange(rooms: HostRoom[], key: "area" | "capacity", unit: string): string {
  const values = rooms.map(room => room[key]);
  const minimum = Math.min(...values);
  const maximum = Math.max(...values);
  return `${roomMetric.format(minimum)}${maximum === minimum ? "" : `–${roomMetric.format(maximum)}`} ${unit}`;
}

function roomTypeSummary(item: Record<string, unknown>, rooms: HostRoom[] | null, roomsUnavailable: boolean): string {
  if (rooms === null) return roomsUnavailable ? "Chưa thể tổng hợp thông số phòng vật lý" : "Đang lấy thông số phòng vật lý…";
  const assigned = rooms.filter(room => String(room.room_type_id ?? "") === String(item.room_type_id));
  if (assigned.length) {
    return `${assigned.length} phòng vật lý · ${roomRange(assigned, "area", "m²")} · ${roomRange(assigned, "capacity", "người")}`;
  }
  const reference = [
    item.area == null ? null : `${roomMetric.format(Number(item.area))} m²`,
    item.capacity == null ? null : `${roomMetric.format(Number(item.capacity))} người`,
  ].filter(Boolean).join(" · ");
  return reference ? `Chưa có phòng vật lý · Quy mô tham khảo: ${reference}` : "Chưa có phòng vật lý · Chưa có thông số thực tế";
}

export function RestRoomTypes({ studioId, rooms, roomsUnavailable }: { studioId: string; rooms: HostRoom[] | null; roomsUnavailable: boolean }) {
  const list = useResource(`/api/host/room-types?studio_id=${studioId}`, records);
  const [editor, setEditor] = useState<{ id?: string; name?: string; description?: string; area?: string; capacity?: string; status?: string } | null>(null);
  return <HostPanel title="Loại phòng của Studio" description="Quy mô thực tế được tổng hợp từ các phòng vật lý đã gắn loại." action={<HostAddButton onClick={() => setEditor({})}>Thêm loại phòng</HostAddButton>}><HostResourceState resource={list}/>{list.data?.length === 0 && <HostEmptyState title="Chưa có loại phòng" description="Tạo loại phòng riêng cho Studio đang chọn."/>}<div className="host-resource-rows host-room-type-list">{list.data?.map(item => <article className="host-room-row host-room-type-row" key={text(item.room_type_id)}><div><div className="host-title-line"><h3>{text(item.name)}</h3><HostStatusBadge status={text(item.status, "active")}/></div><p className="host-room-type-metrics">{roomTypeSummary(item, rooms, roomsUnavailable)}</p>{!!item.description && <p>{text(item.description, "")}</p>}</div><button className="btn secondary" aria-label={`Sửa loại phòng ${text(item.name)}`} onClick={() => setEditor({ id: text(item.room_type_id), name: text(item.name, ""), description: text(item.description, ""), area: text(item.area, ""), capacity: text(item.capacity, ""), status: text(item.status) })}>Chỉnh sửa</button></article>)}</div>{editor && <HostEditor title={editor.id ? "Sửa loại phòng" : "Thêm loại phòng"} path={`/api/host/room-types${editor.id ? `/${editor.id}` : ""}`} method={editor.id ? "PATCH" : "POST"} extra={editor.id ? {} : { studio_id: Number(studioId) }} fields={[{ name: "name", label: "Tên loại phòng", value: editor.name }, { name: "description", label: "Mô tả", required: false, value: editor.description }, { name: "area", label: "Diện tích tham khảo (m²)", type: "number", step: "any", min: 1, required: false, value: editor.area }, { name: "capacity", label: "Sức chứa tham khảo (người)", type: "number", min: 1, required: false, value: editor.capacity }, { name: "status", label: "Trạng thái", options: hostStatusOptions, value: editor.status ?? "active" }]} onClose={() => setEditor(null)} onSaved={() => { list.reload(); setEditor(null); }}/>}</HostPanel>;
}
export function RestRoomCreate({ studioId, onClose, onSaved }: { studioId: string; onClose: () => void; onSaved: () => void }) {
  const types = useResource(`/api/host/room-types?studio_id=${studioId}`, records), spaces = useResource("/api/space-types", records), amenities = useResource("/api/amenities", records);
  return <><HostResourceState resource={types}/><HostResourceState resource={spaces}/><HostResourceState resource={amenities}/>{types.data && spaces.data && amenities.data && <HostEditor title="Thêm phòng vật lý" path="/api/rooms" extra={{ studio_id: Number(studioId) }} fields={[
    { name: "name", label: "Tên phòng" }, { name: "room_type_id", label: "Loại phòng của Studio", options: types.data.filter(t => t.status === "active").map(t => ({ value: text(t.room_type_id), label: text(t.name) })) },
    { name: "space_type_id", label: "Loại không gian công khai", options: spaces.data.map(t => ({ value: text(t.space_type_id), label: text(t.name) })) },
    { name: "area", label: "Diện tích (m²)", type: "number", step: "any", min: 1 }, { name: "capacity", label: "Sức chứa (người)", type: "number", min: 1 },
    { name: "ceiling_height", label: "Chiều cao trần (m)", type: "number", step: "any", min: 0, required: false, clearable: true },
    { name: "soundproof_level", label: "Cách âm / xử lý âm học (mặc định: Chuẩn Studio)", required: false, clearable: true }, { name: "power_specs", label: "Thông số nguồn điện", required: false, clearable: true },
    { name: "description", label: "Mô tả phòng" },
    { name: "rules", label: "Nội quy phòng" },
  ]} mapBody={(body, data) => { const { space_type_id, ...rest } = body; return { ...rest, room_type_id: Number(rest.room_type_id), space_type_ids: [Number(space_type_id)], amenity_ids: data.getAll("amenity_ids").map(Number) }; }} onClose={onClose} onSaved={onSaved}><p>Để gửi duyệt, phòng cần mô tả, nội quy, ít nhất 3 ảnh và một bảng giá còn hiệu lực. Phòng mới sẽ ở trạng thái chờ Admin duyệt.</p><fieldset><legend>Tiện ích có sẵn</legend>{amenities.data.map(item => <label className="host-checkbox" key={text(item.amenity_id)}><input type="checkbox" name="amenity_ids" value={text(item.amenity_id)}/>{text(item.name)}</label>)}</fieldset></HostEditor>}</>;
}
export function RestHostPolicies() {
  const { studios, studioId, selectStudio } = useHostContext();
  const studioSelector = studios.data?.length ? <label className="host-policy-studio-select"><span>Studio</span><select value={studioId} onChange={e => { if (window.confirm("Chuyển Studio và bỏ thay đổi chưa lưu?")) selectStudio(e.target.value); }}>{studios.data.map(s => <option key={s.studio_id} value={s.studio_id}>{s.name}</option>)}</select></label> : null;
  return <><HostPageHeader title="Chính sách Studio" description="Cấu hình điều kiện thuê của Studio." action={studioSelector}/><HostResourceState resource={studios}/>{studioId && <RestPolicyForm key={studioId} studioId={studioId}/>}</>;
}
const policySections: { title: string; subtitle: string; fields: [string, string, number, number][] }[] = [
  {
    title: "Giờ hoạt động & lịch hẹn",
    subtitle: "Khung giờ nhận khách, thời gian chuẩn bị giữa các lượt và hạn đặt trước tối thiểu.",
    fields: [
      ["open_hour", "Giờ mở cửa", 0, 23],
      ["close_hour", "Giờ đóng cửa", 1, 24],
      ["buffer_minutes", "Thời gian dọn/setup giữa hai lượt (phút)", 0, 480],
      ["minimum_advance_minutes", "Thời gian đặt trước tối thiểu (phút)", 0, 10080],
    ],
  },
  {
    title: "Đặt cọc, thanh toán & thay đổi lịch",
    subtitle: "Tỷ lệ đặt cọc, thời hạn giữ chỗ chờ thanh toán và điều kiện hủy/đổi lịch.",
    fields: [
      ["deposit_percent", "Tỷ lệ cọc (%)", 0, 100],
      ["payment_minutes", "Hạn thanh toán (phút)", 1, 1440],
      ["cancel_hours", "Hạn hủy (giờ)", 0, 720],
      ["change_hours", "Hạn đổi lịch (giờ)", 0, 720],
    ],
  },
];
function RestPolicyForm({ studioId }: { studioId: string }) {
  const resource = useResource(`/api/host/policies?studio_id=${studioId}`, record), action = useApiAction(), [saved, setSaved] = useState(false);
  const policy = resource.data;
  return <HostPanel title="Điều kiện thuê và hoàn cọc" description="Thông số mới được áp dụng cho các đơn đặt phòng tạo sau khi lưu."><HostResourceState resource={resource}/>{policy && <form key={JSON.stringify(policy)} className="workspace-account-form host-policy-form" onChange={() => setSaved(false)} onSubmit={e => {
    e.preventDefault(); const data = new FormData(e.currentTarget); setSaved(false);
    void action.run(async () => {
      let refund_tiers: unknown;
      try { refund_tiers = JSON.parse(String(data.get("refund_tiers"))); } catch { throw new Error("Mốc hoàn cọc cần là mảng JSON hợp lệ."); }
      await apiRequest("/api/host/policies", { method: "PATCH", body: { studio_id: Number(studioId), ...Object.fromEntries(["payment_minutes", "deposit_percent", "cancel_hours", "change_hours", "overtime_per_30m", "open_hour", "close_hour", "buffer_minutes", "minimum_advance_minutes"].map(key => [key, Number(data.get(key))])), refund_tiers } }); resource.reload(); setSaved(true);
    });
  }}><fieldset className="host-policy-sections" disabled={action.busy}>
    {policySections.map(section => <section className="host-policy-group" key={section.title}>
      <div className="host-policy-group-head"><h3>{section.title}</h3><p>{section.subtitle}</p></div>
      <div className="host-fields">{section.fields.map(([key, label, min, max]) => <label key={key}>{label}<input name={key} type="number" min={min} max={max} required defaultValue={text(policy[key], "")}/></label>)}</div>
    </section>)}
    <section className="host-policy-group">
      <div className="host-policy-group-head"><h3>Phụ thu quá giờ</h3><p>Áp dụng khi chốt đơn hoàn thành có thời gian trả phòng trễ sau check-in.</p></div>
      <div className="host-policy-overtime-row">
        <label>Phí quá giờ / 30 phút (VND)<input name="overtime_per_30m" type="number" min={0} max={100000000} required defaultValue={text(policy.overtime_per_30m, "")}/></label>
        <p className="host-policy-overtime-hint">Đặt <strong>0</strong> nếu Studio không thu phụ phí quá giờ. Hệ thống làm tròn theo từng block 30 phút khi chốt đơn.</p>
      </div>
    </section>
    <RefundTiers initial={policy.refund_tiers}/>
  </fieldset><div className="workspace-form-footer"><div className="host-policy-feedback">{action.error ? <p className="host-form-error" role="alert">{action.error}</p> : saved ? <p className="host-success" role="status">Chính sách đã được máy chủ lưu.</p> : <span>Máy chủ sẽ kiểm tra tính hợp lệ của các mốc trước khi cập nhật.</span>}</div><button className="btn" disabled={action.busy}>Lưu chính sách</button></div></form>}</HostPanel>;
}
function RefundTiers({ initial }: { initial: unknown }) {
  const [tiers, setTiers] = useState(() => records(initial).map(t => ({ hours: text(t.hours, ""), percent: text(t.percent, "") })));
  return <fieldset className="workspace-refund-tiers"><legend className="host-sr-only">Mốc hoàn cọc</legend><input type="hidden" name="refund_tiers" value={JSON.stringify(tiers.map(t => ({ hours: Number(t.hours), percent: Number(t.percent) })))}/><div className="host-policy-tiers-head"><div><h3>Mốc hoàn cọc khi hủy</h3><p>Sắp xếp mốc giảm dần theo số giờ. Máy chủ kiểm tra chính sách trước khi lưu.</p></div><button className="btn secondary" type="button" disabled={tiers.length >= 10} onClick={() => setTiers([...tiers, { hours: "", percent: "" }])}>Thêm mốc hoàn cọc</button></div>{tiers.length > 0 ? <div className="host-policy-tier-list">{tiers.map((tier, index) => <div className="host-policy-tier-row" key={index}><label>Trước giờ thuê (giờ)<input type="number" aria-label={`Mốc ${index + 1} số giờ`} min={0} required value={tier.hours} onChange={e => setTiers(tiers.map((t, i) => i === index ? { ...t, hours: e.target.value } : t))}/></label><label>Tỷ lệ hoàn (%)<input type="number" aria-label={`Mốc ${index + 1} tỷ lệ hoàn`} min={0} max={100} required value={tier.percent} onChange={e => setTiers(tiers.map((t, i) => i === index ? { ...t, percent: e.target.value } : t))}/></label><button type="button" className="btn secondary" onClick={() => setTiers(tiers.filter((_, i) => i !== index))}>Bỏ mốc {index + 1}</button></div>)}</div> : <p className="host-policy-tiers-empty">Chưa có mốc hoàn cọc tự động. Nhấn “Thêm mốc hoàn cọc” nếu muốn cấu hình mức hoàn theo thời hạn hủy.</p>}</fieldset>;
}
