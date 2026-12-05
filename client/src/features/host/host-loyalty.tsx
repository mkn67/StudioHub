"use client";

import { useState } from "react";
import { Users, TrendingDown, Percent, RefreshCw } from "lucide-react";
import { ApiMessage, useApiAction } from "@/components/api-ui";
import { apiRequest } from "@/services/api/client";
import { useResource } from "@/services/api/use-resource";
import {
  type HostLoyaltyPolicy,
  type HostLoyaltyResponse,
  formatApiTime,
} from "@/services/api/contracts";
import { HostPageHeader, HostPanel, HostKpi, HostResourceState, HostStatusBadge, HostEmptyState } from "./host-ui";
import { useHostContext } from "./host-context";
import { hostMoney } from "./host-presentation";

export function HostLoyaltyPage() {
  const { studios, studioId } = useHostContext();
  const data = useResource<HostLoyaltyResponse>("/api/host/loyalty");
  const action = useApiAction();

  const [pName, setPName] = useState("");
  const [pStudioId, setPStudioId] = useState("");
  const [pMinBookings, setPMinBookings] = useState("1");
  const [pMinSpending, setPMinSpending] = useState("0");
  const [pType, setPType] = useState<"percentage" | "fixed">("percentage");
  const [pValue, setPValue] = useState("5");
  const [pMax, setPMax] = useState("100000");

  const d = data.data;
  const activeStudioId = pStudioId || studioId;

  const createPolicy = (e: React.FormEvent) => {
    e.preventDefault();
    void action.run(async () => {
      await apiRequest("/api/host/loyalty-policies", {
        method: "POST",
        body: {
          name: pName,
          studio_id: activeStudioId ? Number(activeStudioId) : null,
          min_completed_bookings: Number(pMinBookings || 1),
          min_host_spending: Number(pMinSpending || 0),
          discount_type: pType,
          discount_value: Number(pValue),
          max_discount_amount: pType === "percentage" && pMax.trim() ? Number(pMax) : null,
        },
      });
      setPName("");
      data.reload();
    });
  };

  const togglePolicy = (p: HostLoyaltyPolicy) => {
    void action.run(async () => {
      await apiRequest(`/api/host/loyalty-policies/${p.policy_id}`, {
        method: "PATCH",
        body: { status: p.status === "active" ? "inactive" : "active" },
      });
      data.reload();
    });
  };

  return (
    <>
      <HostPageHeader
        title="Ưu đãi khách quen"
        description="Thiết lập chính sách giảm giá riêng cho khách hàng đã từng hoàn thành đơn tại Studio của bạn."
        action={
          <button className="btn secondary" onClick={data.reload}>
            <RefreshCw size={17} />
            Làm mới
          </button>
        }
      />

      <HostResourceState resource={data} />
      <ApiMessage error={action.error} />

      {d && (
        <div className="host-kpi-grid">
          <HostKpi
            label="Đơn áp dụng ưu đãi"
            value={d.discount_impact.discounted_bookings}
            icon={<Users size={22} />}
            tone="cyan"
            detail="Tổng số đơn hưởng ưu đãi tại Studio của bạn"
          />
          <HostKpi
            label="Ưu đãi do Host tài trợ"
            value={hostMoney(d.discount_impact.host_funded_discounts)}
            icon={<TrendingDown size={22} />}
            tone="yellow"
            detail="Khấu trừ trực tiếp từ doanh thu đơn"
          />
          <HostKpi
            label="Ưu đãi khách quen"
            value={hostMoney(d.discount_impact.returning_customer_discounts)}
            icon={<Users size={22} />}
            tone="mint"
            detail="Áp dụng theo lịch sử hoàn thành với bạn"
          />
          <HostKpi
            label="Trợ giá hạng thành viên"
            value={hostMoney(d.discount_impact.platform_subsidized_discounts)}
            icon={<Percent size={22} />}
            tone="blue"
            detail="Nền tảng ghi nhận bù cho Host khi hoàn tất"
          />
        </div>
      )}

      <div style={{ marginTop: "1rem" }}>
        <HostPanel title="Chính sách khách hàng thân thiết riêng" description="Chỉ áp dụng cho khách đã có đơn Hoàn thành tại Studio của bạn. Lịch sử khách quen hoàn toàn tách biệt giữa các Host.">
          <form className="host-form-grid" onSubmit={createPolicy}>
            <label>
              Tên chính sách
              <input required placeholder="Ưu đãi khách quay lại 8%" value={pName} onChange={(e) => setPName(e.target.value)} />
            </label>
            <label>
              Studio áp dụng
              <select value={activeStudioId} onChange={(e) => setPStudioId(e.target.value)}>
                <option value="">Tất cả Studio của tôi</option>
                {(studios.data ?? []).map((st) => (
                  <option key={st.studio_id} value={st.studio_id}>{st.name}</option>
                ))}
              </select>
            </label>
            <label>
              Số đơn hoàn thành tối thiểu
              <input type="number" min={1} required value={pMinBookings} onChange={(e) => setPMinBookings(e.target.value)} />
            </label>
            <label>
              Tổng chi tiêu tối thiểu với Host (VND)
              <input type="number" min={0} value={pMinSpending} onChange={(e) => setPMinSpending(e.target.value)} />
            </label>
            <label>
              Loại giảm
              <select value={pType} onChange={(e) => setPType(e.target.value as "percentage" | "fixed")}>
                <option value="percentage">Theo phần trăm (%)</option>
                <option value="fixed">Số tiền cố định (VND)</option>
              </select>
            </label>
            <label>
              Mức giảm
              <input type="number" min={1} max={pType === "percentage" ? 100 : 10000000} required value={pValue} onChange={(e) => setPValue(e.target.value)} />
            </label>
            {pType === "percentage" && (
              <label>
                Giảm tối đa (VND)
                <input type="number" min={1000} value={pMax} onChange={(e) => setPMax(e.target.value)} />
              </label>
            )}
            <button className="btn" type="submit" disabled={action.busy}>Lưu chính sách khách quen</button>
          </form>
        </HostPanel>
      </div>

      {d && (
        <HostPanel title="Chính sách khách quen đang cấu hình" description={`${d.loyalty_policies.length} chính sách`}>
          {d.loyalty_policies.length === 0 ? (
            <HostEmptyState title="Chưa có chính sách khách quen" description="Thiết lập ưu đãi riêng cho khách đã từng hoàn thành đơn với bạn." />
          ) : (
            <div className="host-table-scroll">
              <table className="host-table">
                <thead>
                  <tr>
                    <th>Tên chính sách</th>
                    <th>Điều kiện Host</th>
                    <th>Mức giảm</th>
                    <th>Lượt áp dụng</th>
                    <th>Trạng thái</th>
                    <th>Cập nhật</th>
                    <th>Thao tác</th>
                  </tr>
                </thead>
                <tbody>
                  {d.loyalty_policies.map((p) => (
                    <tr key={p.policy_id}>
                      <td><strong>{p.name}</strong><small>{p.studio_name ?? "Mọi Studio của tôi"}</small></td>
                      <td>&ge; {p.min_completed_bookings} đơn hoàn thành · &ge; {hostMoney(p.min_host_spending)}</td>
                      <td>{p.discount_type === "percentage" ? `${p.discount_value}%${p.max_discount_amount ? ` (tối đa ${hostMoney(p.max_discount_amount)})` : ""}` : hostMoney(p.discount_value)}</td>
                      <td>{p.used_bookings_count ?? 0} đơn</td>
                      <td><HostStatusBadge status={p.status} /></td>
                      <td>{p.starts_at ? formatApiTime(p.starts_at) : "Luôn áp dụng"}</td>
                      <td>
                        <button className="btn secondary" disabled={action.busy} onClick={() => togglePolicy(p)}>
                          {p.status === "active" ? "Tạm tắt" : "Kích hoạt"}
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </HostPanel>
      )}
    </>
  );
}
