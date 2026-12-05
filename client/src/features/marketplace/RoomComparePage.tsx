"use client";

import Link from "next/link";
import { useSearchParams, useRouter } from "next/navigation";
import { ArrowLeft, Heart, Scale, Trash2 } from "lucide-react";
import { ApiMessage } from "@/components/api-ui";
import { Empty } from "@/components/ui";
import { money } from "@/domain/models";
import { useResource } from "@/services/api/use-resource";
import { unitLabels, type CompareRoomsResponse } from "@/services/api/contracts";
import { ApiImage } from "./ApiImage";
import { useCustomerDiscovery, normalizeCompareIds } from "./CustomerDiscoveryContext";

export function RoomComparePage() {
  const params = useSearchParams();
  const router = useRouter();
  const { compareIds, removeCompare, clearCompare, isFavorite, toggleFavorite } =
    useCustomerDiscovery();

  const paramIds = useMemoIds(params.get("ids"), compareIds);
  const requestPath =
    paramIds.length > 0 ? `/api/rooms/compare?ids=${encodeURIComponent(paramIds.join(","))}` : null;
  const compare = useResource<CompareRoomsResponse>(requestPath);

  const items = compare.data?.items ?? [];

  const handleRemove = (roomId: number) => {
    removeCompare(roomId);
    const next = paramIds.filter((id) => id !== roomId);
    router.replace(next.length ? `/compare?ids=${next.join(",")}` : "/compare");
  };

  return (
    <div className="container account-page compare-page">
      <div className="compare-header">
        <div>
          <Link className="text-link" href="/rooms">
            <ArrowLeft size={16} /> Quay lại danh sách phòng
          </Link>
          <h1>So sánh phòng Studio</h1>
          <p className="muted">
            Đối chiếu trực tiếp diện tích, sức chứa, bảng giá, tiện ích, thiết bị và quy định đặt phòng.
          </p>
        </div>
        {paramIds.length > 0 && (
          <button
            type="button"
            className="btn secondary"
            onClick={() => {
              clearCompare();
              router.replace("/compare");
            }}
          >
            <Trash2 size={16} /> Xóa danh sách so sánh
          </button>
        )}
      </div>

      {paramIds.length === 0 ? (
        <Empty
          title="Chưa có phòng nào để so sánh"
          text="Chọn nút So sánh trên thẻ phòng ở trang Khám phá để đặt tối đa 4 không gian cạnh nhau."
          href="/rooms"
          label="Khám phá phòng Studio"
        />
      ) : (
        <>
          <ApiMessage loading={compare.loading} error={compare.error} />
          {compare.data?.unavailable_ids?.length ? (
            <p className="note" role="status">
              Một số phòng không còn mở cho thuê nên đã được ẩn khỏi bảng so sánh (ID:{" "}
              {compare.data.unavailable_ids.join(", ")}).
            </p>
          ) : null}

          {items.length > 0 && (
            <div className="compare-table-wrap surface">
              <table className="compare-table">
                <thead>
                  <tr>
                    <th scope="col">Tiêu chí</th>
                    {items.map((room) => (
                      <th scope="col" key={room.room_id}>
                        <div className="compare-room-colhead">
                          <Link href={`/rooms/${room.room_id}`} className="compare-room-thumb">
                            <ApiImage src={room.thumbnail_url} alt={room.name} />
                          </Link>
                          <Link href={`/rooms/${room.room_id}`} className="compare-room-title">
                            {room.name}
                          </Link>
                          <small>
                            {room.studio.name} · {room.studio.district}
                          </small>
                          <div className="compare-room-head-actions">
                            <button
                              type="button"
                              className={`card-icon-btn${isFavorite(room.room_id) ? " is-active" : ""}`}
                              aria-pressed={isFavorite(room.room_id)}
                              onClick={() => void toggleFavorite(room.room_id)}
                            >
                              <Heart size={14} /> {isFavorite(room.room_id) ? "Đã lưu" : "Lưu"}
                            </button>
                            <button
                              type="button"
                              className="card-icon-btn"
                              onClick={() => handleRemove(room.room_id)}
                            >
                              Bỏ
                            </button>
                          </div>
                        </div>
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  <tr>
                    <th scope="row">Loại không gian</th>
                    {items.map((room) => (
                      <td key={room.room_id}>
                        {room.primary_space_type?.name ||
                          room.space_types?.map((t) => t.name).join(", ") ||
                          "Studio sáng tạo"}
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">Khu vực</th>
                    {items.map((room) => (
                      <td key={room.room_id}>
                        {[room.studio.district, room.studio.city].filter(Boolean).join(", ")}
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">Diện tích &amp; Trần</th>
                    {items.map((room) => (
                      <td key={room.room_id}>
                        <strong>{room.area} m²</strong>
                        {room.ceiling_height ? ` · Trần ${room.ceiling_height}m` : ""}
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">Sức chứa tối đa</th>
                    {items.map((room) => (
                      <td key={room.room_id}>
                        <strong>{room.capacity} người</strong>
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">Bảng giá thuê</th>
                    {items.map((room) => (
                      <td key={room.room_id}>
                        {room.rates?.length ? (
                          <ul className="compare-list">
                            {room.rates.map((r) => (
                              <li key={r.rate_id}>
                                <strong>{money(r.unit_price)}</strong> /{" "}
                                {unitLabels[r.rate_unit] ?? r.rate_unit} (tối thiểu{" "}
                                {r.minimum_units})
                              </li>
                            ))}
                          </ul>
                        ) : room.display_rate ? (
                          <strong>
                            {money(room.display_rate.unit_price)} /{" "}
                            {unitLabels[room.display_rate.rate_unit] ?? room.display_rate.rate_unit}
                          </strong>
                        ) : (
                          "Liên hệ Studio"
                        )}
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">Đánh giá khách thuê</th>
                    {items.map((room) => (
                      <td key={room.room_id}>
                        {room.review_summary && room.review_summary.review_count > 0 ? (
                          <span>
                            ★ {room.review_summary.average_rating.toFixed(1)} (
                            {room.review_summary.review_count} đánh giá)
                          </span>
                        ) : (
                          <span className="muted">Chưa có đánh giá</span>
                        )}
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">Tiện ích sẵn có</th>
                    {items.map((room) => (
                      <td key={room.room_id}>
                        {room.amenities?.length ? (
                          <ul className="compare-list">
                            {room.amenities.map((a) => (
                              <li key={a.amenity_id}>{a.name}</li>
                            ))}
                          </ul>
                        ) : (
                          <span className="muted">Cơ bản</span>
                        )}
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">Thiết bị cho thuê tại Studio</th>
                    {items.map((room) => (
                      <td key={room.room_id}>
                        {room.equipments?.length ? (
                          <ul className="compare-list">
                            {room.equipments.slice(0, 5).map((eq) => (
                              <li key={eq.equipment_id}>
                                {eq.name} ({money(eq.unit_price)}/
                                {unitLabels[eq.pricing_unit] ?? eq.pricing_unit})
                              </li>
                            ))}
                          </ul>
                        ) : (
                          <span className="muted">Không có thiết bị thuê thêm</span>
                        )}
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">Chính sách đặt &amp; Hủy</th>
                    {items.map((room) => (
                      <td key={room.room_id}>
                        {room.policy ? (
                          <ul className="compare-list">
                            <li>
                              Giờ mở cửa: {String(room.policy.open_hour).padStart(2, "0")}:00–
                              {String(room.policy.close_hour).padStart(2, "0")}:00
                            </li>
                            <li>Đặt cọc: {room.policy.deposit_percent}%</li>
                            <li>Hủy miễn/hỗ trợ: trước {room.policy.cancel_hours} giờ</li>
                            <li>Đổi lịch: trước {room.policy.change_hours ?? room.policy.cancel_hours} giờ</li>
                          </ul>
                        ) : (
                          "Theo chính sách Studio"
                        )}
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">Thao tác</th>
                    {items.map((room) => (
                      <td key={room.room_id}>
                        <div className="actions">
                          <Link className="btn" href={`/rooms/${room.room_id}/book`}>
                            Đặt phòng này
                          </Link>
                        </div>
                      </td>
                    ))}
                  </tr>
                </tbody>
              </table>
            </div>
          )}
        </>
      )}

      {items.length > 0 && items.length < 2 && (
        <p className="muted" style={{ marginTop: "1rem" }}>
          <Scale size={15} style={{ verticalAlign: "middle", marginRight: 6 }} />
          Chọn thêm ít nhất 1 phòng khác ở <Link href="/rooms">trang Khám phá</Link> để đối chiếu trực tiếp.
        </p>
      )}
    </div>
  );
}

function useMemoIds(rawIds: string | null, contextIds: number[]): number[] {
  if (rawIds && rawIds.trim()) {
    return normalizeCompareIds(rawIds.split(",").map((v) => Number(v.trim())));
  }
  return contextIds;
}
