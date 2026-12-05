import { AssistantMarkdown } from "./AssistantMarkdown";
import { Phone, Mail } from "lucide-react";
import Link from "next/link";
import { safeHelpdeskHref, type HelpdeskMessage } from "../types/helpdesk.types";
import styles from "../styles/helpdesk.module.css";

export function ChatMessage({ message, confirmTicket, pending = false }: { message: HelpdeskMessage; confirmTicket?: (id: string) => Promise<void>; pending?: boolean }) {
  const response = message.response;
  return <article className={`${styles.message} ${message.role === "user" ? styles.userMessage : styles.assistantMessage}`}>
    <span className={styles.speaker}>{message.role === "user" ? "Bạn" : response?.operatorMessage ? "Nhân viên hỗ trợ" : "StudioHub AI"}</span>
    {message.role === "assistant" ? <div className={styles.markdown}><AssistantMarkdown text={message.text} /></div> : <p>{message.text}</p>}
    {response?.contactFallback && <div className={styles.contactFallback}>
      {response.contactFallback.studioName && <strong>{response.contactFallback.studioName}</strong>}
      {response.contactFallback.publicPhone && <a href={"tel:" + response.contactFallback.publicPhone}><Phone size={14} aria-hidden="true" /> Điện thoại: {response.contactFallback.publicPhone}</a>}
      {response.contactFallback.publicEmail && <a href={"mailto:" + encodeURIComponent(response.contactFallback.publicEmail)}><Mail size={14} aria-hidden="true" /> Email: {response.contactFallback.publicEmail}</a>}
      {response.contactFallback.roomId && <Link href={"/rooms/" + response.contactFallback.roomId}>Xem trang chi tiết phòng</Link>}
    </div>}
    {response?.ticketProposal && <div className={styles.card}>
      <strong>Xem lại trước khi gửi</strong>
      <p>{response.ticketProposal.description}</p>
      <small>Đích đề xuất: {response.ticketProposal.suggestedDestination === "relevant_host_unverified" ? "Host liên quan, chưa xác minh" : response.ticketProposal.suggestedDestination === "authorized_escalation" ? "Bộ phận xử lý tranh chấp" : "StudioHub Support"}. Chưa có ticket được lưu.</small>
      <button type="button" className={styles.actionLink} disabled={pending || !confirmTicket} onClick={() => void confirmTicket?.(response.ticketProposal!.id)}>Xác nhận tạo phiếu hỗ trợ</button>
    </div>}
    {response?.sources?.length ? <ul className={styles.sources} aria-label="Tài liệu tham chiếu">
      {response.sources.map((source, index) => <li key={index}>
        {source.href && safeHelpdeskHref(source.href) ? <a href={safeHelpdeskHref(source.href)} target="_blank" rel="noopener noreferrer">{source.title}</a> : <span>{source.title}</span>}
        {source.reference && <small>{source.reference}</small>}
      </li>)}
    </ul> : null}
    {response?.cards?.map((card, index) => {
      if (card.kind === "room" && /^[1-9]\d*$/.test(card.roomId)) {
        const meta = [card.studioName, card.district, card.capacity ? `${card.capacity} người` : null].filter(Boolean).join(" · ");
        return (
          <Link className={`${styles.card} ${styles.roomCard}`} href={`/rooms/${card.roomId}`} key={index}>
            {/* eslint-disable-next-line @next/next/no-img-element */}
            {card.imageUrl && <img src={card.imageUrl} alt={card.title} className={styles.roomCardThumb} />}
            <strong>{card.title}</strong>
            {meta && <small className={styles.roomCardMeta}>{meta}</small>}
            <p>{card.description}</p>
            <span className={styles.roomCardAction}>Mở trang chi tiết phòng <span aria-hidden="true">→</span></span>
          </Link>
        );
      }
      if (card.kind === "booking_draft") {
        const draftHref = safeHelpdeskHref(card.deepLink);
        return (
          <div className={`${styles.card} ${styles.draftCard}`} key={index}>
            <strong>{card.title}</strong>
            <dl>
              <dt>Thời gian</dt>
              <dd>{card.startTime} → {card.endTime} · {card.partySize} người</dd>
              <dt>Tạm tính / Tiền cọc</dt>
              <dd>{card.estimatedTotal.toLocaleString("vi-VN")} ₫ / Cọc {card.depositAmount.toLocaleString("vi-VN")} ₫</dd>
              {card.benefitLabel && <><dt>Ưu đãi</dt><dd>{card.benefitLabel}</dd></>}
            </dl>
            <small className={styles.draftNotice}>{card.availabilityNotice}</small>
            {draftHref && (
              <Link className={styles.draftCta} href={draftHref}>
                Tiếp tục đặt phòng <span aria-hidden="true">→</span>
              </Link>
            )}
          </div>
        );
      }
      return (
        <div className={styles.card} key={index}>
          <strong>{card.title}</strong>
          {card.kind === "availability" && <p>{card.description}<br />Kiểm tra lúc: {card.checkedAt}</p>}
          {card.kind === "booking" && <dl><dt>Đơn thuê</dt><dd>{card.bookingStatus}</dd><dt>Thanh toán</dt><dd>{card.paymentStatus}</dd><dt>Hoàn cọc</dt><dd>{card.refundStatus}</dd></dl>}
          {card.kind === "ticket" && <p>{card.ticketId} · {card.status}</p>}
        </div>
      );
    })}
    {response?.links?.map((link, index) => {
      const href = safeHelpdeskHref(link.href);
      return href ? <Link className={styles.actionLink} key={index} href={href}>{link.label} <span aria-hidden="true">↗</span></Link> : null;
    })}
    {message.createdAt && <time className={styles.time} dateTime={message.createdAt}>{new Date(message.createdAt).toLocaleTimeString("vi-VN", { hour: "2-digit", minute: "2-digit" })}</time>}
  </article>;
}
