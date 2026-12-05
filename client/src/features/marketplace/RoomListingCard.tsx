"use client";

import Link from "next/link";
import type { ReactNode } from "react";
import { Heart, Scale } from "lucide-react";
import { useCustomerDiscovery } from "./CustomerDiscoveryContext";

export type RoomListingCardModel = {
  href: string;
  image: ReactNode;
  title: string;
  studio: string;
  district: string;
  type: string;
  details: string;
  rating?: { average: number; count: number };
  amenities: string[];
  price: string;
  priceContext?: string;
  badge?: string;
};

  export function RoomListingCard({
    room,
    roomId,
    className = "",
  }: {
    room: RoomListingCardModel;
    roomId?: number;
    className?: string;
  }) {
    const { isFavorite, toggleFavorite, isCompared, toggleCompare } = useCustomerDiscovery();
    const saved = roomId != null ? isFavorite(roomId) : false;
    const compared = roomId != null ? isCompared(roomId) : false;

    return (
      <article className={`room-listing-card ${className}`}>
        <div className="room-listing-image">
          <Link href={room.href} className="room-listing-media-link" aria-label={room.title}>
            {room.image}
          </Link>
          {room.badge && <span className="room-listing-badge">{room.badge}</span>}
          {roomId != null && (
            <div className="room-listing-actions">
              <button
                type="button"
                className={`room-action-btn${saved ? " is-active" : ""}`}
                aria-pressed={saved}
                aria-label={saved ? `Bỏ lưu ${room.title}` : `Lưu ${room.title}`}
                title={saved ? "Bỏ lưu yêu thích" : "Lưu phòng yêu thích"}
                onClick={() => void toggleFavorite(roomId)}
              >
                <Heart size={15} fill={saved ? "currentColor" : "none"} />
              </button>
              <button
                type="button"
                className={`room-action-btn${compared ? " is-active" : ""}`}
                aria-pressed={compared}
                aria-label={compared ? `Bỏ so sánh ${room.title}` : `So sánh ${room.title}`}
                title={compared ? "Đang chọn để so sánh" : "Thêm vào so sánh"}
                onClick={() =>
                  toggleCompare(roomId, {
                    name: room.title,
                    studio: room.studio,
                  })
                }
              >
                <Scale size={15} />
                <span>{compared ? "Đã chọn" : "So sánh"}</span>
              </button>
            </div>
          )}
        </div>
        <Link href={room.href} className="room-listing-copy">
          <p className="room-listing-location">
            {room.studio} · {room.district}
          </p>
          <h3>{room.title}</h3>
          {room.rating && room.rating.count > 0 && (
            <p
              className="room-listing-rating"
              aria-label={`${room.rating.average.toFixed(1)} trên 5 sao, ${room.rating.count} đánh giá`}
            >
              <span aria-hidden="true">★</span> {room.rating.average.toFixed(1)}{" "}
              <small>({room.rating.count} đánh giá)</small>
            </p>
          )}
          <p className="room-listing-meta">
            {room.type} · {room.details}
          </p>
          {room.amenities.length > 0 && (
            <ul className="room-listing-amenities" aria-label="Tiện ích nổi bật">
              {room.amenities.slice(0, 3).map((amenity, index) => (
                <li key={`${amenity}-${index}`}>{amenity}</li>
              ))}
            </ul>
          )}
          <div className="room-listing-price">
            <strong>{room.price}</strong>
            {room.priceContext && <small>{room.priceContext}</small>}
            <span aria-hidden="true">Xem phòng →</span>
          </div>
        </Link>
      </article>
    );
  }

  export function RoomListingSkeleton({ compact = false }: { compact?: boolean }) {
    return (
      <div className={`room-listing-skeleton ${compact ? "compact" : ""}`} aria-hidden="true">
        <span />
        <div>
          <i />
          <b />
          <i />
          <i />
        </div>
      </div>
    );
  }
