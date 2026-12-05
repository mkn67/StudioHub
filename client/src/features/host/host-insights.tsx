"use client";

import { useRef, useState } from "react";
import Link from "next/link";
import { Sparkles, MessageSquarePlus, Send, BarChart3, Lightbulb, AlertTriangle, TrendingUp } from "lucide-react";
import { apiRequest, ApiError } from "@/services/api/client";
import { useResource } from "@/services/api/use-resource";
import { sqlVietnamTime } from "@/services/api/contracts";
import { queryPath, records, text } from "@/services/api/management";
import { hostMoney, reportingPreset, formatComparisonDelta } from "./host-presentation";
import { HostPageHeader, HostPanel, HostKpi, HostResourceState, HostEmptyState } from "./host-ui";

type InsightRoomMetric = {
  room_id: number;
  room_name: string;
  studio_name: string;
  bookings: number;
  completed_bookings: number;
  cancelled_bookings: number;
  host_realized_revenue: number;
  occupancy_rate: number;
};

type InsightSummaryData = {
  insufficient_data: boolean;
  summary_message: string;
  scope: { label: string; studio_id: number | null };
  period: { from: string; to: string; days: number };
  revenue_summary: {
    successful_payments: number;
    successful_refunds: number;
    net_customer_payments: number;
    host_realized_revenue: number;
    pending_settlement: number;
    available_balance: number;
  };
  booking_summary: {
    total: number;
    completed: number;
    cancelled: number;
    cancellation_rate: number | null;
    average_booking_value: number;
  };
  occupancy: {
    status: "available" | "unavailable";
    rate: number | null;
    used_hours: number;
    capacity_hours: number;
    active_rooms: number;
  };
  comparison: {
    realized_change_pct: number | null;
    bookings_change_pct: number | null;
  };
  room_performance: InsightRoomMetric[];
  cancellation_summary: {
    cancelled_bookings: number;
    total_bookings: number;
    cancellation_rate: number | null;
    successful_refunds: number;
  };
  repeat_customers: {
    unique_customers: number;
    returning_customers: number;
    repeat_rate_percent: number | null;
  };
  verified_observations: string[];
  possible_explanations: string[];
  suggested_actions: string[];
  advisory_notice?: string;
};

type InsightMessage = {
  id: string;
  role: "user" | "assistant";
  content: string;
  tools_called?: string[];
  period?: { from: string; to: string };
  refused?: boolean;
};

type ConversationResponse = {
  conversation_id: string;
  messages: {
    message_id: number;
    role: "user" | "assistant";
    content: string;
    metadata?: { tools_called?: string[]; period?: { from: string; to: string }; refused?: boolean } | null;
  }[];
};

type AskResponse = {
  conversation_id: string;
  answer: string;
  refused: boolean;
  tools_called: string[];
  period: { from: string; to: string };
  ai_mode: string;
};

const SUGGESTED_QUESTIONS = [
  "Doanh thu tháng này của tôi là bao nhiêu?",
  "Phòng nào đem lại doanh thu cao nhất?",
  "So sánh doanh thu tháng này với tháng trước.",
  "Tại sao doanh thu tuần này giảm?",
  "Khung giờ nào ít khách đặt nhất?",
  "Tỷ lệ hủy phòng tháng này là bao nhiêu?",
  "Khách hàng có thường xuyên quay lại không?",
  "Tôi nên cải thiện hoạt động kinh doanh như thế nào?",
];

export function HostInsightsPage() {
  const today = sqlVietnamTime(new Date()).slice(0, 10);
  const [preset, setPreset] = useState<"today" | "7" | "30" | "month" | "last_month">("month");
  const [studioId, setStudioId] = useState("");
  const range = reportingPreset(preset, today);

  const studiosRes = useResource<Record<string, unknown>[]>("/api/studios/mine", records);
  const summaryRes = useResource<InsightSummaryData>(
    queryPath("/api/host/insights/summary", {
      from: range.from,
      to: range.to,
      studio_id: studioId || undefined,
    })
  );

  const [conversationId, setConversationId] = useState<string>("");
  const [messages, setMessages] = useState<InsightMessage[]>([]);
  const [draft, setDraft] = useState("");
  const [sending, setSending] = useState(false);
  const [chatError, setChatError] = useState("");
  const msgSeqRef = useRef(0);

  function resetChatContext() {
    setConversationId("");
    setMessages([]);
    setChatError("");
  }

  async function startNewConversation() {
    if (sending) return;
    resetChatContext();
  }

  async function ensureConversation(): Promise<string> {
    if (conversationId) return conversationId;
    const created = await apiRequest<ConversationResponse>("/api/host/insights/conversations", {
      method: "POST",
      body: {
        from: range.from,
        to: range.to,
        ...(studioId ? { studio_id: Number(studioId) } : {}),
      },
    });
    setConversationId(created.conversation_id);
    return created.conversation_id;
  }

  async function submitQuestion(textQuestion: string) {
    const clean = textQuestion.trim();
    if (!clean || sending) return;
    setSending(true);
    setChatError("");
    const userMsg: InsightMessage = { id: `u-${++msgSeqRef.current}`, role: "user", content: clean };
    setMessages(prev => [...prev, userMsg]);
    setDraft("");

    try {
      const convId = await ensureConversation();
      const res = await apiRequest<AskResponse>(`/api/host/insights/conversations/${encodeURIComponent(convId)}/messages`, {
        method: "POST",
        body: {
          question: clean,
          ...(studioId ? { studio_id: Number(studioId) } : {}),
        },
      });
      setMessages(prev => [
        ...prev,
        {
          id: `a-${++msgSeqRef.current}`,
          role: "assistant",
          content: res.answer,
          tools_called: res.tools_called,
          period: res.period,
          refused: res.refused,
        },
      ]);
    } catch (error) {
      setChatError(error instanceof ApiError ? error.message : "Chưa nhận được phản hồi từ trợ lý phân tích.");
    } finally {
      setSending(false);
    }
  }

  const data = summaryRes.data;
  const maxRoomRevenue = Math.max(1, ...(data?.room_performance ?? []).map(r => r.host_realized_revenue));

  return <>
    <HostPageHeader
      title="Phân tích thông minh"
      description="Giải thích số liệu kinh doanh từ sổ cái thực tế và hỏi đáp báo cáo bằng tiếng Việt."
      action={<Link className="btn secondary" href="/host/reports"><BarChart3 size={17}/>Báo cáo chi tiết &amp; In A4</Link>}
    />

    <div className="host-report-toolbar">
      <div className="host-segmented" role="group" aria-label="Kỳ phân tích">
        {[
          ["today", "Hôm nay"],
          ["7", "7 ngày gần đây"],
          ["30", "30 ngày gần đây"],
          ["month", "Tháng này"],
          ["last_month", "Tháng trước"],
        ].map(([value, label]) => (
          <button
            key={value}
            type="button"
            aria-pressed={preset === value}
            onClick={() => {
              setPreset(value as typeof preset);
              resetChatContext();
            }}
          >
            {label}
          </button>
        ))}
      </div>

      <label>Phạm vi Studio
        <select
          aria-label="Chọn Studio phân tích"
          value={studioId}
          onChange={e => {
            setStudioId(e.target.value);
            resetChatContext();
          }}
        >
          <option value="">Tất cả Studio của tôi</option>
          {(studiosRes.data ?? []).map(s => (
            <option key={text(s.studio_id)} value={text(s.studio_id)}>{text(s.name)}</option>
          ))}
        </select>
      </label>
    </div>

    <HostResourceState resource={summaryRes}/>

    {data && <>
      <p className="host-period-label">
        <strong>Phạm vi:</strong> {data.scope.label} · Từ {data.period.from} đến trước {data.period.to} ({data.period.days} ngày)
      </p>

      <div className="host-kpi-grid">
        <HostKpi
          label="Doanh thu Host thực nhận"
          value={hostMoney(data.revenue_summary.host_realized_revenue)}
          icon={<TrendingUp size={22}/>}
          tone="mint"
          detail={formatComparisonDelta(data.comparison.realized_change_pct)}
        />
        <HostKpi
          label="Đơn đặt / Hoàn thành"
          value={`${data.booking_summary.total} / ${data.booking_summary.completed}`}
          icon={<BarChart3 size={22}/>}
          tone="blue"
          detail={`Hủy: ${data.booking_summary.cancelled} (${data.booking_summary.cancellation_rate === null ? "—" : `${data.booking_summary.cancellation_rate}%`})`}
        />
        <HostKpi
          label="Công suất sử dụng"
          value={data.occupancy.status === "available" && data.occupancy.rate !== null ? `${data.occupancy.rate}%` : "Chưa khả dụng"}
          icon={<Sparkles size={22}/>}
          tone="cyan"
          detail={`${data.occupancy.used_hours} / ${data.occupancy.capacity_hours} giờ (${data.occupancy.active_rooms} phòng)`}
        />
        <HostKpi
          label="Khách hàng quay lại"
          value={data.repeat_customers.repeat_rate_percent !== null ? `${data.repeat_customers.repeat_rate_percent}%` : "—"}
          icon={<Lightbulb size={22}/>}
          tone="yellow"
          detail={`${data.repeat_customers.returning_customers} / ${data.repeat_customers.unique_customers} khách trong kỳ`}
        />
      </div>

      <div className="host-overview-grid">
        <HostPanel title="Nhận định từ dữ liệu thực tế" description="Phân biệt rõ số liệu đã xác minh và gợi ý tham khảo (không tự động chỉnh giá hoặc chính sách).">
          {data.insufficient_data ? (
            <HostEmptyState title={data.summary_message} description="Khi có thêm đơn đặt hoặc thanh toán trong kỳ, trợ lý sẽ tổng hợp nhận định chi tiết tại đây."/>
          ) : (
            <div className="host-insight-blocks">
              <div>
                <h3>Số liệu quan sát được</h3>
                <ul>{data.verified_observations.map((item, idx) => <li key={idx}>{item}</li>)}</ul>
              </div>
              {!!data.possible_explanations.length && (
                <div>
                  <h3>Giải thích khả dĩ từ dữ liệu</h3>
                  <ul>{data.possible_explanations.map((item, idx) => <li key={idx}>{item}</li>)}</ul>
                </div>
              )}
              <div>
                <h3>Gợi ý hành động (tham khảo)</h3>
                <ul>{data.suggested_actions.map((item, idx) => <li key={idx}>{item}</li>)}</ul>
              </div>
              {data.advisory_notice && (
                <p className="host-insight-disclaimer"><AlertTriangle size={15}/> {data.advisory_notice}</p>
              )}
            </div>
          )}
        </HostPanel>

        <HostPanel title="Đóng góp doanh thu theo phòng" description="Tỷ trọng doanh thu thực nhận Host giữa các phòng thuộc phạm vi đang chọn.">
          {data.room_performance.length === 0 ? (
            <HostEmptyState title="Chưa có phòng trong phạm vi" description="Chọn Studio khác để xem hiệu suất từng phòng."/>
          ) : (
            <div className="host-insight-bars">
              {data.room_performance.slice(0, 8).map(room => {
                const widthPct = room.host_realized_revenue > 0 ? Math.max(4, Math.round((room.host_realized_revenue / maxRoomRevenue) * 100)) : 0;
                return (
                  <div className="host-insight-bar-row" key={room.room_id}>
                    <div className="host-insight-bar-head">
                      <span><strong>{room.room_name}</strong> · {room.studio_name}</span>
                      <span>{hostMoney(room.host_realized_revenue)} ({room.bookings} đơn · {room.occupancy_rate}%)</span>
                    </div>
                    <div className="host-insight-bar-track">
                      <span style={{ width: `${widthPct}%` }}/>
                    </div>
                  </div>
                );
              })}
            </div>
          )}
        </HostPanel>
      </div>

      <HostPanel
        title="Hỏi đáp trợ lý phân tích báo cáo"
        description="Đặt câu hỏi tự nhiên bằng tiếng Việt; mọi con số được truy xuất trực tiếp từ công cụ phân tích chỉ đọc thuộc quyền Host của bạn."
        action={
          <button type="button" className="btn secondary" onClick={() => void startNewConversation()} disabled={sending}>
            <MessageSquarePlus size={16}/>Cuộc trò chuyện mới
          </button>
        }
      >
        <div className="host-insight-suggestions" role="group" aria-label="Câu hỏi gợi ý">
          {SUGGESTED_QUESTIONS.map(q => (
            <button key={q} type="button" className="host-insight-chip" disabled={sending} onClick={() => void submitQuestion(q)}>
              {q}
            </button>
          ))}
        </div>

        <div className="host-insight-thread" role="log" aria-label="Hội thoại phân tích thông minh">
          {messages.length === 0 ? (
            <p className="host-insight-placeholder">
              Chọn một câu hỏi gợi ý ở trên hoặc nhập câu hỏi riêng của bạn (ví dụ: “Doanh thu tháng này của tôi là bao nhiêu?”, “Phòng nào đem lại doanh thu cao nhất?”).
            </p>
          ) : (
            messages.map(msg => (
              <article key={msg.id} className={`host-insight-msg ${msg.role === "user" ? "is-user" : "is-assistant"}`}>
                <div className="host-insight-msg-meta">
                  <strong>{msg.role === "user" ? "Bạn" : "Trợ lý Phân tích StudioHub"}</strong>
                  {msg.period && <small>Kỳ {msg.period.from} – trước {msg.period.to}</small>}
                </div>
                <p style={{ whiteSpace: "pre-wrap" }}>{msg.content}</p>
                {!!msg.tools_called?.length && (
                  <small className="host-insight-tools">Nguồn dữ liệu: {msg.tools_called.join(", ")}</small>
                )}
              </article>
            ))
          )}
          {sending && <p className="host-insight-loading">Đang tổng hợp số liệu từ sổ cái và báo cáo…</p>}
        </div>

        {chatError && <p className="host-form-error" role="alert">{chatError}</p>}

        <form
          className="host-insight-composer"
          onSubmit={e => {
            e.preventDefault();
            void submitQuestion(draft);
          }}
        >
          <input
            aria-label="Câu hỏi phân tích báo cáo"
            placeholder="Nhập câu hỏi về doanh thu, công suất, tỷ lệ hủy hoặc khách quay lại…"
            value={draft}
            disabled={sending}
            onChange={e => setDraft(e.target.value)}
            maxLength={1000}
          />
          <button type="submit" className="btn" disabled={sending || !draft.trim()}>
            <Send size={16}/>{sending ? "Đang phân tích…" : "Hỏi trợ lý"}
          </button>
        </form>
      </HostPanel>
    </>}
  </>;
}
