"use client";

import { useEffect, useRef } from "react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { Scale, X, ArrowRight } from "lucide-react";
import { useCustomerDiscovery, MAX_COMPARE_ROOMS } from "./CustomerDiscoveryContext";

export function RoomComparisonBar() {
  const pathname = usePathname();
  const { compareIds, compareMeta, removeCompare, clearCompare, compareNotice, clearCompareNotice } =
    useCustomerDiscovery();
  const hiddenByRoute = Boolean(pathname?.startsWith("/compare") || pathname?.startsWith("/host") || pathname?.startsWith("/admin"));
  const visible = !hiddenByRoute && (compareIds.length > 0 || Boolean(compareNotice));
  const barRef = useRef<HTMLElement | null>(null);

  useEffect(() => {
    const root = document.documentElement;
    if (!visible) {
      delete root.dataset.compareBar;
      root.style.removeProperty("--compare-bar-clear");
      return;
    }
    root.dataset.compareBar = "true";
    const syncClearance = () => {
      const el = barRef.current;
      if (!el) return;
      const rect = el.getBoundingClientRect();
      const clearance = Math.max(96, Math.ceil(window.innerHeight - rect.top + 12));
      root.style.setProperty("--compare-bar-clear", `${clearance}px`);
    };
    syncClearance();
    const ro = typeof ResizeObserver !== "undefined" && barRef.current ? new ResizeObserver(syncClearance) : null;
    if (ro && barRef.current) ro.observe(barRef.current);
    window.addEventListener("resize", syncClearance);
    return () => {
      ro?.disconnect();
      window.removeEventListener("resize", syncClearance);
      delete root.dataset.compareBar;
      root.style.removeProperty("--compare-bar-clear");
    };
  }, [visible, compareIds.length, compareNotice]);

  if (!visible) {
    return null;
  }

  const compareHref = `/compare?ids=${compareIds.join(",")}`;

  return (
    <aside ref={barRef} className="compare-floating-bar" aria-label="Thanh so sánh phòng Studio">
      {compareNotice && (
        <div className="compare-floating-notice" role="status">
          <span>{compareNotice}</span>
          <button type="button" aria-label="Đóng thông báo" onClick={clearCompareNotice}>
            <X size={14} />
          </button>
        </div>
      )}
      {compareIds.length > 0 && (
        <div className="compare-floating-inner">
          <div className="compare-floating-summary">
            <Scale size={18} aria-hidden="true" />
            <strong>
              So sánh ({compareIds.length}/{MAX_COMPARE_ROOMS})
            </strong>
          </div>
          <ul className="compare-floating-pills">
            {compareIds.map((id) => {
              const meta = compareMeta[id];
              return (
                <li key={id}>
                  <span>{meta?.name ?? `Phòng #${id}`}</span>
                  <button
                    type="button"
                    aria-label={`Bỏ ${meta?.name ?? `Phòng #${id}`} khỏi so sánh`}
                    onClick={() => removeCompare(id)}
                  >
                    <X size={13} />
                  </button>
                </li>
              );
            })}
          </ul>
          <div className="compare-floating-actions">
            <button type="button" className="compare-clear-btn" onClick={clearCompare}>
              Xóa hết
            </button>
            <Link className="btn" href={compareHref}>
              So sánh ngay <ArrowRight size={16} />
            </Link>
          </div>
        </div>
      )}
    </aside>
  );
}
