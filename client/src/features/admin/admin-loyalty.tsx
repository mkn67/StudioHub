"use client";

import { useState } from "react";
import { RefreshCw } from "lucide-react";
import { ApiMessage, useApiAction } from "@/components/api-ui";
import { apiRequest } from "@/services/api/client";
import { useResource } from "@/services/api/use-resource";
import {
  type LoyaltyPointTransaction,
  type LoyaltyTier,
  formatApiTime,
  loyaltyTransactionLabels,
} from "@/services/api/contracts";
import { HostPageHeader, HostPanel, HostResourceState } from "@/features/host/host-ui";
import { hostMoney } from "@/features/host/host-presentation";

type AdminLoyaltyOverviewData = {
  loyalty: {
    settings: {
      vnd_per_point: number;
      min_payable_amount: number;
      allow_stacking: number;
      strict_promo_threshold: number;
    };
    tiers: LoyaltyTier[];
    transactions: LoyaltyPointTransaction[];
  };
};

export function AdminLoyaltyPage() {
  const overview = useResource<AdminLoyaltyOverviewData>("/api/admin/loyalty");
  const action = useApiAction();

  const [vndPerPoint, setVndPerPoint] = useState("");
  const [minPayable, setMinPayable] = useState("");

  const d = overview.data;

  const updateTierPercent = (tier: LoyaltyTier, nextPct: string) => {
    const pct = Number(nextPct);
    if (!Number.isFinite(pct) || pct < 0 || pct > 100) return;
    void action.run(async () => {
      await apiRequest(`/api/admin/loyalty/tiers/${tier.tier_code}`, {
        method: "PATCH",
        body: { discount_percent: pct },
      });
      overview.reload();
    });
  };

  const saveSettings = (e: React.FormEvent) => {
    e.preventDefault();
    if (!d) return;
    const nextVnd = vndPerPoint.trim() ? Number(vndPerPoint) : d.loyalty.settings.vnd_per_point;
    const nextMin = minPayable.trim() ? Number(minPayable) : d.loyalty.settings.min_payable_amount;
    void action.run(async () => {
      await apiRequest("/api/admin/loyalty/settings", {
        method: "PATCH",
        body: {
          vnd_per_point: nextVnd,
          min_payable_amount: nextMin,
        },
      });
      setVndPerPoint("");
      setMinPayable("");
      overview.reload();
    });
  };

  return (
    <>
      <HostPageHeader
        title="Hạng thành viên & Tích điểm"
        description="Cấu hình ngưỡng hạng thành viên, tỷ lệ ưu đãi toàn nền tảng và theo dõi nhật ký điểm thưởng."
        action={
          <button className="btn secondary" onClick={overview.reload}>
            <RefreshCw size={17} />
            Làm mới
          </button>
        }
      />

      <HostResourceState resource={overview} />
      <ApiMessage error={action.error} />

      {d && (
        <>
          <HostPanel title="Cấu hình quy đổi điểm & hạn mức thanh toán" description="Áp dụng thống nhất khi tính ưu đãi hạng thành viên và điểm tích lũy đơn hoàn tất.">
            <form className="host-form-grid" onSubmit={saveSettings}>
              <label>
                Tỷ lệ quy đổi (VND / 1 điểm)
                <input
                  type="number"
                  min={1000}
                  step={1000}
                  placeholder={String(d.loyalty.settings.vnd_per_point)}
                  value={vndPerPoint}
                  onChange={(e) => setVndPerPoint(e.target.value)}
                />
              </label>
              <label>
                Thanh toán tối thiểu (VND)
                <input
                  type="number"
                  min={0}
                  step={1000}
                  placeholder={String(d.loyalty.settings.min_payable_amount)}
                  value={minPayable}
                  onChange={(e) => setMinPayable(e.target.value)}
                />
              </label>
              <button className="btn" type="submit" disabled={action.busy}>Cập nhật cấu hình</button>
            </form>
            <p className="host-help" style={{ marginTop: "0.75rem" }}>
              Quy đổi hiện tại: {hostMoney(d.loyalty.settings.vnd_per_point)} chi tiêu = 1 điểm · Thanh toán tối thiểu: {hostMoney(d.loyalty.settings.min_payable_amount)} · Quy tắc chọn ưu đãi: {d.loyalty.settings.allow_stacking ? "Cho phép cộng dồn" : "Áp dụng tối đa 1 ưu đãi mỗi đơn"}.
            </p>
          </HostPanel>

          <HostPanel title="Hạng thành viên & mức ưu đãi" description="Điều chỉnh tỷ lệ giảm giá theo từng hạng thành viên.">
            <div className="host-table-scroll">
              <table className="host-table">
                <thead>
                  <tr>
                    <th>Mã hạng</th>
                    <th>Tên hiển thị</th>
                    <th>Chi tiêu tối thiểu</th>
                    <th>Giảm giá (%)</th>
                    <th>Tối đa / đơn</th>
                    <th>Chỉnh nhanh %</th>
                  </tr>
                </thead>
                <tbody>
                  {d.loyalty.tiers.map((tier) => (
                    <tr key={tier.tier_code}>
                      <td><strong>{tier.tier_code}</strong></td>
                      <td>{tier.display_name}</td>
                      <td>{hostMoney(tier.min_spending)}</td>
                      <td>{tier.discount_percent}%</td>
                      <td>{tier.max_discount_amount ? hostMoney(tier.max_discount_amount) : "Không giới hạn"}</td>
                      <td>
                        <div style={{ display: "flex", gap: "0.4rem" }}>
                          <button className="btn secondary" disabled={action.busy} onClick={() => updateTierPercent(tier, String(Math.min(50, Number(tier.discount_percent) + 1)))}>+1%</button>
                          <button className="btn secondary" disabled={action.busy || Number(tier.discount_percent) <= 0} onClick={() => updateTierPercent(tier, String(Math.max(0, Number(tier.discount_percent) - 1)))}>-1%</button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </HostPanel>

          <HostPanel title="Nhật ký điểm thưởng gần đây" description="Theo dõi toàn bộ biến động tích điểm và điều chỉnh sau hoàn tiền.">
            <div className="host-table-scroll">
              <table className="host-table">
                <thead>
                  <tr>
                    <th>Thời gian</th>
                    <th>Khách hàng</th>
                    <th>Loại</th>
                    <th>Biến động</th>
                    <th>Số dư sau GD</th>
                    <th>Mô tả</th>
                  </tr>
                </thead>
                <tbody>
                  {d.loyalty.transactions.map((tx) => (
                    <tr key={tx.transaction_id}>
                      <td>{formatApiTime(tx.created_at)}</td>
                      <td>{tx.customer_email ?? `#${tx.customer_id}`}</td>
                      <td>{loyaltyTransactionLabels[tx.transaction_type] ?? tx.transaction_type}</td>
                      <td><strong>{tx.points_delta >= 0 ? `+${tx.points_delta}` : tx.points_delta}</strong></td>
                      <td>{tx.balance_after}</td>
                      <td>{tx.description}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </HostPanel>
        </>
      )}
    </>
  );
}
