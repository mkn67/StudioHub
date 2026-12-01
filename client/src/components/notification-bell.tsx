"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { useRouter } from "next/navigation";
import { Bell } from "lucide-react";
import { apiRequest } from "@/services/api/client";
import { formatApiTime } from "@/services/api/contracts";
import styles from "./notification-bell.module.css";

type NotificationItem = {
  notification_id: number;
  type: string;
  title: string;
  body: string;
  link: string | null;
  is_read: boolean;
  created_at: string;
};

type NotificationResponse = {
  items: NotificationItem[];
  unread_count: number;
};

export function NotificationBell() {
  const router = useRouter();
  const [open, setOpen] = useState(false);
  const [data, setData] = useState<NotificationResponse>({ items: [], unread_count: 0 });
  const [busy, setBusy] = useState(false);
  const rootRef = useRef<HTMLDivElement>(null);

  const load = useCallback(async () => {
    try {
      const res = await apiRequest<NotificationResponse>("/api/notifications?limit=15");
      setData(res);
    } catch {
      // Quietly keep existing bell state when background refresh fails.
    }
  }, []);

  useEffect(() => {
    let active = true;
    const refresh = () => {
      void apiRequest<NotificationResponse>("/api/notifications?limit=15")
        .then(res => { if (active) setData(res); })
        .catch(() => {});
    };
    refresh();
    window.addEventListener("focus", refresh);
    const timer = window.setInterval(refresh, 45000);
    return () => {
      active = false;
      window.removeEventListener("focus", refresh);
      window.clearInterval(timer);
    };
  }, []);

  useEffect(() => {
    if (!open) return;
    const onOutside = (event: MouseEvent) => {
      if (rootRef.current && !rootRef.current.contains(event.target as Node)) {
        setOpen(false);
      }
    };
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") setOpen(false);
    };
    window.addEventListener("mousedown", onOutside);
    window.addEventListener("keydown", onKey);
    return () => {
      window.removeEventListener("mousedown", onOutside);
      window.removeEventListener("keydown", onKey);
    };
  }, [open]);

  async function handleSelect(item: NotificationItem) {
    if (!item.is_read) {
      try {
        const next = await apiRequest<NotificationResponse>(`/api/notifications/${item.notification_id}/read`, { method: "PATCH" });
        setData(next);
      } catch {
      }
    }
    setOpen(false);
    if (item.link && item.link.startsWith("/")) {
      router.push(item.link);
    }
  }

  async function handleReadAll() {
    if (busy || data.unread_count === 0) return;
    setBusy(true);
    try {
      const next = await apiRequest<NotificationResponse>("/api/notifications/read-all", { method: "PATCH" });
      setData(next);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className={styles.wrap} ref={rootRef}>
      <button
        type="button"
        className={styles.trigger}
        aria-label={`Thông báo${data.unread_count > 0 ? ` (${data.unread_count} chưa đọc)` : ""}`}
        aria-expanded={open}
        onClick={() => {
          const next = !open;
          setOpen(next);
          if (next) void load();
        }}
      >
        <Bell size={17} aria-hidden="true" />
        {data.unread_count > 0 && <span className={styles.badge}>{data.unread_count > 99 ? "99+" : data.unread_count}</span>}
      </button>
      {open && (
        <div className={styles.panel} role="dialog" aria-label="Danh sách thông báo">
          <div className={styles.head}>
            <strong>Thông báo</strong>
            <button type="button" className={styles.readAll} disabled={busy || data.unread_count === 0} onClick={() => void handleReadAll()}>
              Đánh dấu tất cả đã đọc
            </button>
          </div>
          {data.items.length === 0 ? (
            <p className={styles.empty}>Chưa có thông báo nào.</p>
          ) : (
            <ul className={styles.list}>
              {data.items.map(item => (
                <li key={item.notification_id}>
                  <button
                    type="button"
                    className={`${styles.item} ${item.is_read ? "" : styles.unread}`}
                    onClick={() => void handleSelect(item)}
                  >
                    <span className={styles.itemTitle}>{item.title}</span>
                    <span className={styles.itemBody}>{item.body}</span>
                    <span className={styles.itemTime}>{formatApiTime(item.created_at)}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </div>
  );
}
