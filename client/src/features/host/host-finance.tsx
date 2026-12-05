"use client";
import { useState } from "react";
import Link from "next/link";
import { Wallet, Clock3, TrendingUp, RotateCcw, RefreshCw, ShieldCheck } from "lucide-react";
import { useResource } from "@/services/api/use-resource";
import {
  type HostFinanceSummary,
  type HostFinanceTransaction,
  type HostFinanceTransactionPage,
  type HostRefundHistoryPage,
  financeTransactionTypeLabels,
  formatApiTime,
  paymentStatusLabels,
  refundStatusLabels,
} from "@/services/api/contracts";
import { hostMoney } from "./host-presentation";
import { HostPageHeader, HostPanel, HostKpi, HostStatusBadge, HostEmptyState, HostResourceState, HostPagination } from "./host-ui";
import { Modal } from "@/components/ui";

export function HostFinancePage() {
  const [tab, setTab] = useState<"transactions" | "refunds">("transactions");
  const [txType, setTxType] = useState("");
  const [txPage, setTxPage] = useState(1);
  const [refundStatus, setRefundStatus] = useState("");
  const [refundPage, setRefundPage] = useState(1);
  const [selectedTxId, setSelectedTxId] = useState<number | null>(null);

  const summary = useResource<HostFinanceSummary>("/api/host/finance/summary");
  const transactions = useResource<HostFinanceTransactionPage>(
    `/api/host/finance/transactions?page=${txPage}&limit=15${txType ? `&transaction_type=${encodeURIComponent(txType)}` : ""}`
  );
  const refunds = useResource<HostRefundHistoryPage>(
    `/api/host/finance/refunds?page=${refundPage}&limit=15${refundStatus ? `&status=${encodeURIComponent(refundStatus)}` : ""}`
  );
  const txDetail = useResource<HostFinanceTransaction>(
    selectedTxId !== null ? `/api/host/finance/transactions/${selectedTxId}` : null
  );

  const s = summary.data;

  const reloadAll = () => {
    summary.reload();
    transactions.reload();
    refunds.reload();
  };

  return (
    <>
      <HostPageHeader
        title="Số dư & hoàn tiền (Mô phỏng)"
        description="Sổ cái tài chính mô phỏng của Host: theo dõi số dư khả dụng, khoản chờ quyết toán, doanh thu và hoàn tiền."
        action={<button className="btn secondary" onClick={reloadAll}><RefreshCw size={17}/>Làm mới</button>}
      />

      <HostResourceState resource={summary} />

      {s && (
        <>
          <div className="host-kpi-grid">
            <HostKpi
              label="Số dư khả dụng"
              value={hostMoney(s.available_balance)}
              icon={<Wallet size={23} />}
              tone={s.available_balance < 0 ? "yellow" : "mint"}
              detail="Doanh thu đã quyết toán (mô phỏng)"
            />
            <HostKpi
              label="Chờ quyết toán"
              value={hostMoney(s.pending_balance)}
              icon={<Clock3 size={23} />}
              tone="yellow"
              detail="Tiền khách đã trả chờ hoàn tất đơn"
            />
            <HostKpi
              label="Tổng doanh thu"
              value={hostMoney(s.total_revenue)}
              icon={<TrendingUp size={23} />}
              tone="blue"
              detail={`Tổng thu gộp: ${hostMoney(s.total_gross_payments)}`}
            />
            <HostKpi
              label="Tổng hoàn tiền"
              value={hostMoney(s.total_refunded)}
              icon={<RotateCcw size={23} />}
              tone="cyan"
              detail={s.reconciled ? "Sổ cái khớp 100%" : "Cần kiểm tra đối soát"}
            />
          </div>

          <HostPanel
            title="Chế độ mô phỏng tài chính & đối soát"
            description="Không thực hiện chuyển khoản hoặc rút tiền thật."
          >
            <p>
              <ShieldCheck size={16} style={{ verticalAlign: "middle", marginRight: 6 }} />
              Trạng thái đối soát sổ cái:{" "}
              <strong>{s.reconciled ? "Khớp toàn bộ giao dịch" : "Đang lệch số liệu"}</strong>
              {" · "}
              Số liệu hoàn toàn tách biệt theo từng Host.
            </p>
            <p className="host-help" style={{ marginTop: 6 }}>{s.insufficient_balance_policy}</p>
          </HostPanel>
        </>
      )}

      <div className="host-segmented" role="tablist" aria-label="Xem sổ cái hoặc hoàn tiền">
        <button
          role="tab"
          aria-selected={tab === "transactions"}
          onClick={() => setTab("transactions")}
        >
          Sổ cái giao dịch
        </button>
        <button
          role="tab"
          aria-selected={tab === "refunds"}
          onClick={() => setTab("refunds")}
        >
          Lịch sử hoàn tiền
        </button>
      </div>

      {tab === "transactions" && (
        <>
          <div className="host-toolbar">
            <label>
              Loại giao dịch
              <select value={txType} onChange={e => { setTxType(e.target.value); setTxPage(1); }}>
                <option value="">Tất cả</option>
                {Object.entries(financeTransactionTypeLabels).map(([key, label]) => (
                  <option key={key} value={key}>{label}</option>
                ))}
              </select>
            </label>
          </div>
          <HostPanel
            title="Giao dịch tài chính gần đây"
            description={transactions.data ? `${transactions.data.total_items} bút toán đã ghi sổ` : undefined}
          >
            <HostResourceState resource={transactions} />
            {transactions.data?.items.length === 0 && (
              <HostEmptyState
                title="Chưa có giao dịch tài chính"
                description="Khi khách thanh toán đơn hoặc hệ thống quyết toán/hoàn tiền, giao dịch sẽ hiển thị tại đây."
              />
            )}
            {!!transactions.data?.items.length && (
              <div className="host-table-scroll" tabIndex={0}>
                <table className="host-table">
                  <thead>
                    <tr>
                      <th>Thời gian</th>
                      <th>Loại giao dịch</th>
                      <th>Đơn thuê</th>
                      <th>Số tiền</th>
                      <th>Biến động chờ</th>
                      <th>Biến động khả dụng</th>
                      <th>Trạng thái</th>
                      <th>Chi tiết</th>
                    </tr>
                  </thead>
                  <tbody>
                    {transactions.data.items.map(tx => (
                      <tr key={tx.transaction_id}>
                        <td>{formatApiTime(tx.created_at)}</td>
                        <td>
                          <strong>{financeTransactionTypeLabels[tx.transaction_type] ?? tx.transaction_type}</strong>
                          <small>{tx.description}</small>
                        </td>
                        <td>
                          {tx.booking_id ? (
                            <Link className="host-inline-link" href={`/host/bookings/${tx.booking_id}`}>
                              {tx.booking_code ?? `#${tx.booking_id}`}
                            </Link>
                          ) : "—"}
                        </td>
                        <td className="host-number"><strong>{hostMoney(tx.amount)}</strong></td>
                        <td className="host-number">{tx.pending_delta >= 0 ? `+${hostMoney(tx.pending_delta)}` : hostMoney(tx.pending_delta)}</td>
                        <td className="host-number">{tx.available_delta >= 0 ? `+${hostMoney(tx.available_delta)}` : hostMoney(tx.available_delta)}</td>
                        <td><HostStatusBadge status={tx.status} /></td>
                        <td>
                          <button className="btn secondary" onClick={() => setSelectedTxId(tx.transaction_id)}>
                            Xem
                          </button>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </HostPanel>
          <HostPagination
            page={txPage}
            total={transactions.data?.total_pages ?? 1}
            onChange={setTxPage}
            loading={transactions.loading}
          />
        </>
      )}

      {tab === "refunds" && (
        <>
          <div className="host-toolbar">
            <label>
              Trạng thái hoàn tiền
              <select value={refundStatus} onChange={e => { setRefundStatus(e.target.value); setRefundPage(1); }}>
                <option value="">Tất cả</option>
                {Object.entries(refundStatusLabels).map(([key, label]) => (
                  <option key={key} value={key}>{label}</option>
                ))}
              </select>
            </label>
          </div>
          <HostPanel
            title="Lịch sử hoàn tiền"
            description={refunds.data ? `${refunds.data.total_items} giao dịch hoàn tiền` : undefined}
          >
            <HostResourceState resource={refunds} />
            {refunds.data?.items.length === 0 && (
              <HostEmptyState
                title="Chưa có giao dịch hoàn tiền"
                description="Các khoản hoàn tiền hủy đơn hoặc hoàn thủ công sẽ xuất hiện tại đây."
              />
            )}
            {!!refunds.data?.items.length && (
              <div className="host-table-scroll" tabIndex={0}>
                <table className="host-table">
                  <thead>
                    <tr>
                      <th>Mã hoàn tiền</th>
                      <th>Đơn thuê</th>
                      <th>Phòng</th>
                      <th>Số tiền hoàn</th>
                      <th>Loại / Lý do</th>
                      <th>Trạng thái</th>
                      <th>Thời gian</th>
                    </tr>
                  </thead>
                  <tbody>
                    {refunds.data.items.map(ref => (
                      <tr key={ref.refund_id}>
                        <td>
                          <strong>{ref.transaction_code}</strong>
                          <small>{ref.payment_transaction_code ?? ""}</small>
                        </td>
                        <td>
                          {ref.booking_id ? (
                            <Link className="host-inline-link" href={`/host/bookings/${ref.booking_id}`}>
                              {ref.booking_code ?? `#${ref.booking_id}`}
                            </Link>
                          ) : "—"}
                          {ref.booking_payment_status && (
                            <small>{paymentStatusLabels[ref.booking_payment_status] ?? ref.booking_payment_status}</small>
                          )}
                        </td>
                        <td>{ref.room_name ?? "—"}</td>
                        <td className="host-number"><strong>{hostMoney(ref.amount)}</strong></td>
                        <td>
                          <strong>{ref.refund_type === "partial" ? "Hoàn một phần" : "Hoàn toàn bộ"}</strong>
                          <small>{ref.reason}</small>
                        </td>
                        <td><HostStatusBadge status={ref.status} /></td>
                        <td>{formatApiTime(ref.created_at)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </HostPanel>
          <HostPagination
            page={refundPage}
            total={refunds.data?.total_pages ?? 1}
            onChange={setRefundPage}
            loading={refunds.loading}
          />
        </>
      )}

      {selectedTxId !== null && (
        <Modal title={`Chi tiết bút toán #${selectedTxId}`} onClose={() => setSelectedTxId(null)} className="host-dialog">
          <div className="host-panel-body">
            <HostResourceState resource={txDetail} />
            {txDetail.data && (
              <>
                <p><strong>Loại:</strong> {financeTransactionTypeLabels[txDetail.data.transaction_type] ?? txDetail.data.transaction_type}</p>
                <p><strong>Mô tả:</strong> {txDetail.data.description}</p>
                <p><strong>Số tiền:</strong> {hostMoney(txDetail.data.amount)}</p>
                <p><strong>Biến động chờ quyết toán:</strong> {hostMoney(txDetail.data.pending_delta)} (Sau GD: {hostMoney(txDetail.data.pending_balance_after)})</p>
                <p><strong>Biến động khả dụng:</strong> {hostMoney(txDetail.data.available_delta)} (Sau GD: {hostMoney(txDetail.data.available_balance_after)})</p>
                {txDetail.data.booking_code && <p><strong>Đơn thuê:</strong> {txDetail.data.booking_code}</p>}
                {txDetail.data.payment_transaction_code && <p><strong>Mã thanh toán:</strong> {txDetail.data.payment_transaction_code}</p>}
                {txDetail.data.refund_transaction_code && <p><strong>Mã hoàn tiền:</strong> {txDetail.data.refund_transaction_code}</p>}
                <p><strong>Idempotency key:</strong> <code>{txDetail.data.idempotency_key}</code></p>
                <p><strong>Thời gian:</strong> {formatApiTime(txDetail.data.created_at)}</p>
              </>
            )}
          </div>
        </Modal>
      )}
    </>
  );
}
