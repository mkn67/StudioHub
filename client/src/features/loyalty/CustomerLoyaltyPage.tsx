"use client";

import Link from "next/link";
import { Award, Sparkles, ArrowUpRight } from "lucide-react";
import { useApiSession } from "@/components/api-session";
import { ApiMessage } from "@/components/api-ui";
import { Empty } from "@/components/ui";
import { useResource } from "@/services/api/use-resource";
import {
  type CustomerLoyaltySummary,
  formatApiTime,
  loyaltyTransactionLabels,
} from "@/services/api/contracts";
import { money } from "@/domain/models";
import "./loyalty.css";

export function CustomerLoyaltyPage() {
  const session = useApiSession();
  const isCustomer = session.user?.role === "customer";
  const loyalty = useResource<CustomerLoyaltySummary>(isCustomer ? "/api/customer/loyalty" : null);

  if (!session.ready) {
    return <div className="container account-page loyalty-page"><ApiMessage loading /></div>;
  }

  if (!isCustomer) {
    return (
      <div className="container account-page loyalty-page">
        <Empty
          title="Hạng thành viên & Điểm thưởng"
          text="Vui lòng đăng nhập bằng tài khoản khách hàng để xem hạng thành viên, tiến độ thăng hạng và lịch sử tích điểm của bạn."
          href="/login?returnTo=/profile/loyalty"
          label="Đăng nhập"
        />
      </div>
    );
  }

  const s = loyalty.data;

  return (
    <div className="container account-page loyalty-page">
      <header className="loyalty-header">
        <h1>Hạng thành viên & Điểm thưởng</h1>
        <p>Tích lũy chi tiêu hợp lệ khi hoàn thành đơn thuê để thăng hạng và nhận giảm giá tự động cho các lần đặt tiếp theo.</p>
      </header>

      <ApiMessage loading={loyalty.loading} error={loyalty.error} />

      {s && (
        <>
          <div className="loyalty-grid">
            <div className="tier-card" data-tier={s.tier_code}>
              <div className="tier-card-top">
                <div>
                  <span className="tier-badge">
                    <Award size={16} />
                    {s.tier_name} ({s.tier_code})
                  </span>
                  <h2 style={{ marginTop: "0.75rem", marginBottom: "0.25rem" }}>
                    {s.tier_discount_percent > 0
                      ? `Ưu đãi hạng thành viên ${s.tier_discount_percent}%`
                      : "Thành viên tiêu chuẩn StudioHub"}
                  </h2>
                  <p style={{ margin: 0, opacity: 0.9 }}>
                    {s.tier_max_discount_amount
                      ? `Giảm tối đa ${money(s.tier_max_discount_amount)} mỗi đơn phòng.`
                      : "Áp dụng tự động trên tiền phòng ở bước tạo đơn."}
                  </p>
                </div>
              </div>

              <div className="tier-stats-row">
                <div className="tier-stat-box">
                  <small>Điểm thưởng khả dụng</small>
                  <strong data-testid="loyalty-points-balance">{s.points_balance.toLocaleString("vi-VN")} điểm</strong>
                </div>
                <div className="tier-stat-box">
                  <small>Chi tiêu tích lũy hợp lệ</small>
                  <strong>{money(s.lifetime_eligible_spending)}</strong>
                </div>
              </div>

              {s.next_tier ? (
                <div>
                  <div style={{ display: "flex", justifyContent: "space-between", fontSize: "0.9rem" }}>
                    <span>Tiến độ lên hạng {s.next_tier.display_name}</span>
                    <strong>{s.progress_percent}%</strong>
                  </div>
                  <div className="tier-progress-track">
                    <div className="tier-progress-fill" style={{ width: `${s.progress_percent}%` }} />
                  </div>
                  <small>
                    Còn {money(s.next_tier.remaining_spending)} chi tiêu hoàn tất để đạt {s.next_tier.display_name} (giảm {s.next_tier.discount_percent}%).
                  </small>
                </div>
              ) : (
                <small>Bạn đang ở hạng cao nhất của StudioHub.</small>
              )}

              {s.points_deficit > 0 && (
                <p style={{ marginTop: "0.85rem", fontWeight: 600 }}>
                  Lưu ý điều chỉnh hoàn tiền: tài khoản đang tạm âm {s.points_deficit} điểm; các đơn hoàn thành tiếp theo sẽ tự động bù trừ.
                </p>
              )}
            </div>

            <div className="surface" style={{ padding: "1.35rem" }}>
              <div style={{ display: "flex", alignItems: "center", gap: "0.5rem", marginBottom: "0.9rem" }}>
                <Sparkles size={19} />
                <h2 style={{ margin: 0 }}>Lộ trình các hạng thành viên</h2>
              </div>
              <div className="tier-benefits-list">
                {s.tiers.map((t) => (
                  <div className="tier-row" key={t.tier_code} data-active={t.tier_code === s.tier_code}>
                    <div>
                      <strong>{t.display_name}</strong>
                      <small style={{ display: "block", color: "var(--ink-soft)" }}>
                        Từ {money(t.min_spending)} chi tiêu tích lũy
                      </small>
                    </div>
                    <strong>
                      {t.discount_percent > 0 ? `Giảm ${t.discount_percent}%` : "Tích điểm"}
                    </strong>
                  </div>
                ))}
              </div>
              <p className="host-help" style={{ marginTop: "0.85rem" }}>
                Quy đổi tích điểm: mỗi {money(s.vnd_per_point)} chi tiêu hợp lệ nhận 1 điểm khi đơn hoàn thành. Ngoài ưu đãi hạng thành viên, bạn có thể nhận thêm ưu đãi khách quen riêng tại từng Studio quay lại nhiều lần.
              </p>
              <Link className="btn secondary" href="/rooms" style={{ marginTop: "0.5rem" }}>
                Khám phá phòng Studio <ArrowUpRight size={16} />
              </Link>
            </div>
          </div>

          <section className="surface" style={{ padding: "1.35rem" }}>
            <h2 style={{ marginTop: 0 }}>Lịch sử biến động điểm thưởng</h2>
            {s.transactions.length === 0 ? (
              <p>Chưa có giao dịch điểm thưởng. Điểm được ghi nhận sau khi đơn thuê hoàn thành.</p>
            ) : (
              <div className="api-table-wrap">
                <table>
                  <thead>
                    <tr>
                      <th>Thời gian</th>
                      <th>Loại giao dịch</th>
                      <th>Đơn thuê</th>
                      <th>Biến động</th>
                      <th>Số dư sau GD</th>
                      <th>Chi tiết</th>
                    </tr>
                  </thead>
                  <tbody>
                    {s.transactions.map((tx) => (
                      <tr key={tx.transaction_id}>
                        <td>{formatApiTime(tx.created_at)}</td>
                        <td>{loyaltyTransactionLabels[tx.transaction_type] ?? tx.transaction_type}</td>
                        <td>{tx.booking_code ?? "—"}</td>
                        <td><strong>{tx.points_delta > 0 ? `+${tx.points_delta}` : tx.points_delta} điểm</strong></td>
                        <td>{tx.balance_after} điểm</td>
                        <td>{tx.description}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        </>
      )}
    </div>
  );
}
