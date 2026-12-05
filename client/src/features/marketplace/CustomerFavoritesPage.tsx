"use client";

import Link from "next/link";
import { Heart, History, Sparkles } from "lucide-react";
import { useApiSession } from "@/components/api-session";
import { ApiMessage } from "@/components/api-ui";
import { Empty } from "@/components/ui";
import { money } from "@/domain/models";
import { useResource } from "@/services/api/use-resource";
import {
  bookingLabels,
  unitLabels,
  type CustomerFavoritesResponse,
  type RecommendedRoom,
} from "@/services/api/contracts";
import { ApiImage } from "./ApiImage";
import { RoomListingCard, RoomListingSkeleton } from "./RoomListingCard";

export function CustomerFavoritesPage() {
  const session = useApiSession();
  const isCustomer = session.user?.role === "customer";

  const favorites = useResource<CustomerFavoritesResponse>(
    isCustomer ? "/api/customer/favorites" : null
  );
  const previousBookings = useResource<{ items: RecommendedRoom[] }>(
    isCustomer ? "/api/customer/previously-booked-rooms?limit=6" : null
  );
  const recommendations = useResource<{ items: RecommendedRoom[] }>(
    isCustomer ? "/api/customer/recommendations?limit=6" : null
  );

  if (!session.ready) {
    return (
      <div className="container account-page">
        <ApiMessage loading />
      </div>
    );
  }

  if (!isCustomer) {
    return (
      <div className="container account-page">
        <Empty
          title="Phòng đã lưu & Lịch sử thuê lại"
          text="Đăng nhập bằng tài khoản khách hàng để lưu những không gian Studio yêu thích và xem gợi ý phù hợp với bạn."
          href="/login?returnTo=/favorites"
          label="Đăng nhập"
        />
      </div>
    );
  }

  const renderCard = (room: RecommendedRoom, badge?: string) => (
    <RoomListingCard
      key={`${badge ?? "fav"}-${room.room_id}`}
      roomId={room.room_id}
      room={{
        href: `/rooms/${room.room_id}`,
        image: <ApiImage src={room.thumbnail_url} alt={room.name} />,
        title: room.name,
        studio: room.studio.name,
        district: room.studio.district,
        type: room.primary_space_type?.name || "Studio sáng tạo",
        details: `${room.area} m² · Tối đa ${room.capacity} người`,
        ...(room.review_summary && room.review_summary.review_count > 0
          ? {
              rating: {
                average: room.review_summary.average_rating,
                count: room.review_summary.review_count,
              },
            }
          : {}),
        amenities: (room.amenities ?? []).map((a) => a.name),
        price: room.display_rate
          ? `${money(room.display_rate.unit_price)} / ${unitLabels[room.display_rate.rate_unit] ?? room.display_rate.rate_unit}`
          : "Xem bảng giá",
        badge,
      }}
    />
  );

  return (
    <div className="container account-page favorites-page">
      <header className="explore-heading">
        <h1>Phòng đã lưu &amp; Đặt lại nhanh</h1>
        <p>
          Quản lý những không gian bạn đã đánh dấu, đặt lại phòng quen và xem gợi ý từ lịch sử thuê Studio của bạn.
        </p>
      </header>

      <section className="favorites-section" aria-labelledby="saved-rooms-title">
        <div className="section-head">
          <h2 id="saved-rooms-title">
            <Heart size={20} style={{ verticalAlign: "middle", marginRight: 8 }} />
            Danh sách phòng đã lưu ({favorites.data?.total ?? 0})
          </h2>
          <Link className="text-link" href="/rooms">
            Tìm thêm không gian
          </Link>
        </div>
        <ApiMessage error={favorites.error} />
        {favorites.loading ? (
          <div className="featured-grid">
            {Array.from({ length: 3 }, (_, idx) => (
              <RoomListingSkeleton compact key={idx} />
            ))}
          </div>
        ) : favorites.data?.items.length ? (
          <div className="featured-grid">{favorites.data.items.map((room) => renderCard(room))}</div>
        ) : (
          <div className="explore-empty">
            <p>Bạn chưa lưu phòng Studio nào. Nhấn biểu tượng trái tim trên mỗi phòng để lưu lại.</p>
            <Link className="btn secondary" href="/rooms">
              Khám phá Studio ngay
            </Link>
          </div>
        )}
      </section>

      <section className="favorites-section" aria-labelledby="previous-rooms-title" style={{ marginTop: "3rem" }}>
        <div className="section-head">
          <h2 id="previous-rooms-title">
            <History size={20} style={{ verticalAlign: "middle", marginRight: 8 }} />
            Không gian bạn từng đặt
          </h2>
          <Link className="text-link" href="/my-bookings">
            Xem tất cả đơn thuê
          </Link>
        </div>
        <ApiMessage error={previousBookings.error} />
        {previousBookings.data?.items.length ? (
          <div className="featured-grid">
            {previousBookings.data.items.map((room) =>
              renderCard(
                room,
                room.booking_history?.bookings_count
                  ? `Đã đặt ${room.booking_history.bookings_count} lần · ${
                      bookingLabels[room.booking_history.last_booking_status ?? ""] ?? "Đã thuê"
                    }`
                  : undefined
              )
            )}
          </div>
        ) : (
          !previousBookings.loading && (
            <p className="muted">Khi bạn đặt thuê Studio, các phòng từng sử dụng sẽ xuất hiện tại đây để đặt lại nhanh hơn.</p>
          )
        )}
      </section>

      <section className="favorites-section" aria-labelledby="personalized-rooms-title" style={{ marginTop: "3rem" }}>
        <div className="section-head">
          <h2 id="personalized-rooms-title">
            <Sparkles size={20} style={{ verticalAlign: "middle", marginRight: 8 }} />
            Gợi ý dành riêng cho bạn
          </h2>
        </div>
        <ApiMessage error={recommendations.error} />
        {recommendations.data?.items.length ? (
          <div className="featured-grid">
            {recommendations.data.items.map((room) =>
              renderCard(room, room.recommendation_reasons?.[0])
            )}
          </div>
        ) : null}
      </section>
    </div>
  );
}
