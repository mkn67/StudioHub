"use client";
import { Presence, SharedPhoto, useContentMotion, useHomepageCategoryMotion } from "./motion/system";
import { GalleryImage } from "./motion/gallery-image";
import Image from "@/components/image";
import { useState, useTransition } from "react";
import Link from "./motion/navigation-link";
import { useRouter, useSearchParams } from "next/navigation";
import {
  ArrowRight,
  ArrowUpRight,
  Search,
  SlidersHorizontal,
  MapPin,
  Maximize,
  ChevronLeft,
  ChevronRight,
} from "lucide-react";
import { useStore } from "./store";
import { RoomCard, Modal, PageHeading, Empty, PrintArtwork } from "./ui";
import { BookingWizard } from "./wizard";
import { effectivePricingPlans } from "@/domain/featured-pricing";
import { RoomEditorialContent } from "@/features/pricing/components/RoomEditorialContent";
import { money, localDate, atDate } from "@/domain/models";
import { backendEnabled } from "@/services/api/client";
import { useApiSession } from "./api-session";
import { useResource } from "@/services/api/use-resource";
import type { ApiRoom, RecommendedRoom } from "@/services/api/contracts";
import { unitLabels, bookingLabels } from "@/services/api/contracts";
import { ApiImage } from "@/features/marketplace/backend-pages";
import { ApiMessage } from "./api-ui";
import { RoomListingCard, RoomListingSkeleton } from "@/features/marketplace/RoomListingCard";
import { RoomSearchAutocomplete } from "@/features/marketplace/RoomSearchAutocomplete";
import { LocationAutocomplete } from "@/features/marketplace/LocationAutocomplete";
import {
  roomRate,
  studioFor,
  HOUR,
  activeStatuses,
  overlaps,
} from "@/domain/engine";

const categoryPhotos: Record<string, string> = {
  "Cyclorama Studio": "/images/cyclorama-2.jpg",
  "Lookbook & Fashion": "/images/daylight-2.jpg",
  "Concept & Set Design": "/images/loft-2.jpg",
  "Green Screen & VFX": "/images/cyclorama.jpg",
  "Acoustic Soundstage": "/images/sound-2.jpg",
  "Podcast & Livestream Hub": "/images/sound.jpg",
  "Livestream & E-commerce": "/images/daylight.jpg",
  "Music Recording Studio": "/images/sound-2.jpg",
  "Workshop & Event Studio": "/images/loft.jpg",
};

function categoryPhoto(category: string): string {
  return categoryPhotos[category] ?? "/images/daylight-2.jpg";
}

export function Home() {
  const apiSession = useApiSession();
  const isCustomer = backendEnabled && apiSession.user?.role === "customer";
  const catalog = useResource<{ space_type_id: number; name: string; description?: string | null; category?: string | null }[]>(backendEnabled ? "/api/space-types" : null);
  const featured = useResource<{ items: ApiRoom[] }>(backendEnabled ? "/api/rooms?limit=3" : null);
  const recommended = useResource<{ items: RecommendedRoom[] }>(
    backendEnabled
      ? isCustomer
        ? "/api/customer/recommendations?limit=6"
        : "/api/rooms/recommendations?limit=6"
      : null
  );
  const featuredIds = new Set((featured.data?.items ?? []).map(item => item.room_id));
  const distinctRecommendations = (recommended.data?.items ?? [])
    .filter(item => isCustomer || !featuredIds.has(item.room_id))
    .slice(0, 3);
  const previousBookings = useResource<{ items: RecommendedRoom[] }>(
    isCustomer ? "/api/customer/previously-booked-rooms?limit=3" : null
  );
  const { state } = useStore(),
    router = useRouter();
  const [location, setLocation] = useState(""),
    [district, setDistrict] = useState(""),
    [category, setCategory] = useState(""),
    [date, setDate] = useState("");
  const categoryCopy: Record<string, string> = {
    "Cyclorama Studio": "Chụp ảnh sản phẩm, chân dung và quảng cáo trên phông vô cực liền mạch, dễ đổi màu bằng ánh sáng.",
    "Lookbook & Fashion": "Chụp lookbook, thời trang và thương mại với không gian thay đồ, makeup và ánh sáng linh hoạt.",
    "Podcast & Livestream Hub": "Ghi podcast, talkshow và livestream nhiều người với micro, bàn talkshow và cách âm.",
    "Concept & Set Design": "Chụp ảnh hoặc quay video trong bối cảnh dựng sẵn như Hàn Quốc, vintage hay industrial.",
    "Green Screen & VFX": "Quay quảng cáo, phim và nội dung cần tách nền để xử lý kỹ xảo hậu kỳ.",
    "Acoustic Soundstage": "Ghi hình, thu lời thoại và cảnh trong nhà trong phim trường được xử lý cách âm.",
    "Workshop & Event Studio": "Tổ chức workshop, lớp học, giới thiệu sản phẩm và sự kiện nhỏ với bố trí linh hoạt.",
    "Livestream & E-commerce": "Livestream bán hàng với mạng LAN riêng, ánh sáng liên tục và khu trưng bày sản phẩm.",
    "Music Recording Studio": "Thu giọng hát, nhạc cụ, lồng tiếng và sản xuất nhạc với booth, micro và loa kiểm âm.",
  };
  const categories = backendEnabled
    ? (catalog.data ?? []).map(t => ({ id: String(t.space_type_id), category: t.name, group: t.category || "Không gian khác", description: t.description || categoryCopy[t.name] }))
    : state.types.map(t => ({ ...t, group: "Không gian sáng tạo", description: categoryCopy[t.category] || "Không gian chuyên dụng cho hoạt động sáng tạo và sản xuất nội dung." }));
  const categoryGroups = categories.reduce((groups, type) => groups.set(type.group, [...(groups.get(type.group) ?? []), type]), new Map<string, typeof categories>());
  const preferredGroups = ["Visual & Photo Studio", "Video & Film Production", "Livestream & Broadcast", "Audio & Event"];
  const groupTitles: Record<string, string> = {
    "Visual & Photo Studio": "Chụp ảnh & thời trang",
    "Video & Film Production": "Quay phim & hậu kỳ",
    "Livestream & Broadcast": "Podcast & phát trực tiếp",
    "Audio & Event": "Thu âm & sự kiện",
  };
  const orderedGroups = [...preferredGroups.filter(group => categoryGroups.has(group)), ...Array.from(categoryGroups.keys()).filter(group => !preferredGroups.includes(group))];
  const categoryMotion = useHomepageCategoryMotion(categories.map(type => type.id).join("|"));
  const [searchPending, startSearch] = useTransition();
  return (
    <>
      <section className="hero home-hero" aria-labelledby="home-title">
        <Image
          width={1500}
          height={1000}
          className="hero-photo"
          src="/images/cyclorama-2.jpg"
          sizes="100vw"
          alt="Studio trắng thoáng sáng với cửa sổ lớn và ánh sáng tự nhiên"
          fetchPriority="high"
          loading="eager"
        />
        <div className="hero-shade" />
        <div className="hero-inner">
          <div className="hero-editorial">
          <span className="hero-kicker">Đặt không gian quay chụp · TP. Hồ Chí Minh</span>
          <h1 className="riso-headline" id="home-title">
                  <span className="motion-line"><span className="motion-line-text">Đúng phòng bạn cần.</span></span>
                  <span className="hero-emphasis motion-line"><span className="motion-line-text">Rõ lịch, rõ giá.</span></span>
          </h1>
          <p>
            Xem diện tích, thiết bị đi kèm, lịch trống thực tế và đặt giữ chỗ theo giờ hoặc theo buổi.
          </p>
          </div>
          <form
            className={`hero-search${backendEnabled ? " hero-search--live" : ""}`}
            aria-busy={searchPending}
            onSubmit={(e) => {
              e.preventDefault();
              const p = new URLSearchParams();
              if (location) p.set(backendEnabled ? "keyword" : "location", location);
              if (district && backendEnabled) p.set("district", district);
              if (category) p.set(backendEnabled ? "space_type_id" : "category", category);
              if (date && !backendEnabled) p.set("date", date);
              startSearch(() => router.push("/rooms?" + p.toString()));
            }}
          >
            <label>
              <span>Studio / Phòng</span>
              {backendEnabled ? <RoomSearchAutocomplete value={location} onChange={setLocation} types={catalog.data ?? []} placeholder={'Thử "lookbook", "podcast"...'}/> : <select
                value={location}
                onChange={(e) => setLocation(e.target.value)}
              >
                <option value="">Bạn muốn sáng tạo ở đâu?</option>
                <option>Thảo Điền</option>
              </select>}
            </label>
            <label>
              <span>Không gian</span>
              <select
                value={category}
                onChange={(e) => setCategory(e.target.value)}
              >
                <option value="">Mọi loại Studio</option>
                {categories.map((t) => (
                  <option key={t.id} value={backendEnabled ? t.id : t.category}>
                    {t.category}
                  </option>
                ))}
              </select>
            </label>
            {backendEnabled ? <div className="hero-search-location">
              <label htmlFor="home-district-input">Khu vực</label>
              <LocationAutocomplete id="home-district-input" name="district" value={district} onChange={setDistrict} placeholder="Ví dụ: Quận 3, Thảo Điền" ariaLabel="Chọn khu vực tìm Studio"/>
            </div> : <label>
              <span>Ngày thuê</span>
              <input
                aria-label="Ngày thuê"
                type="date"
                min={localDate(state.now)}
                value={date}
                onChange={(e) => setDate(e.target.value)}
              />
            </label>}
            <button className="btn" type="submit" disabled={searchPending}>
              <Search size={18} />
              {searchPending ? "Đang tìm…" : "Tìm Studio"}
            </button>
          </form>
        </div>
        <div className="hero-caption">
          <span>Studio sáng tạo · TP. Hồ Chí Minh</span>
        </div>
      </section>
      <section className="section container home-categories" aria-labelledby="home-categories-title">
        <div className="section-head">
          <div>
            <h2 id="home-categories-title">Các loại Studio phổ biến</h2>
          </div>
          <p className="muted">
            Từ những khung hình đầu tiên đến bản thu cuối cùng.
            <br />
            Chọn không gian theo cách bạn sáng tạo.
          </p>
        </div>
        <div className="space-category-groups" ref={categoryMotion}>
          {orderedGroups.map(group => {
            const types = categoryGroups.get(group) ?? [];
            return <section className="space-category-group" data-tone={Math.max(0, preferredGroups.indexOf(group)) % 4} key={group}>
            <h3><span>{groupTitles[group] ?? group}</span><small>{types.length.toString().padStart(2, "0")} loại không gian</small></h3>
            <div className="categories home-category-grid">
              {types.map(type => <Link className="home-category-card" key={type.id} href={backendEnabled ? `/rooms?space_type_id=${type.id}` : `/rooms?category=${encodeURIComponent(type.category)}`}>
                <span className="home-category-image-wrap">
                  <Image
                    className="category-photo"
                    src={categoryPhoto(type.category)}
                    alt=""
                    width={640}
                    height={420}
                    loading="lazy"
                    sizes="(max-width: 640px) 50vw, (max-width: 1000px) 33vw, 25vw"
                  />
                </span>
                <span className="home-category-copy">
                  <span className="home-category-title">{type.category}<ArrowUpRight size={18}/></span>
                  <small>{type.description}</small>
                </span>
              </Link>)}
            </div>
          </section>;
          })}
        </div>
      </section>
      <section className="section container">
        <div className="section-head">
          <div>
            <h2>Không gian nổi bật</h2>
            <p className="muted">
              {backendEnabled ? "Xem giá, tiện ích và chọn phòng phù hợp với buổi sáng tạo của bạn." : "Những phòng Studio trong bộ dữ liệu minh họa."}
            </p>
          </div>
          <Link className="text-link" href="/rooms">
            Khám phá tất cả <ArrowRight size={18} />
          </Link>
        </div>
        <div className="featured-grid home-featured-grid">
          {backendEnabled ? <>
            {featured.loading && Array.from({ length: 3 }, (_, index) => <RoomListingSkeleton compact key={index}/>)}
            {featured.error && <div className="room-listing-error"><ApiMessage error={featured.error || catalog.error}/><button className="btn secondary" type="button" onClick={featured.reload}>Thử tải lại</button></div>}
            {featured.data?.items.map(room => <RoomListingCard key={room.room_id} roomId={room.room_id} room={{
              href: `/rooms/${room.room_id}`, image: <ApiImage src={room.thumbnail_url} alt={room.name}/>, title: room.name,
              studio: room.studio.name, district: room.studio.district, type: room.primary_space_type?.name ?? "Studio sáng tạo",
              details: `${room.area} m² · Tối đa ${room.capacity} người`,
              ...(room.review_summary && room.review_summary.review_count > 0 ? { rating: { average: room.review_summary.average_rating, count: room.review_summary.review_count } } : {}),
              amenities: (room.amenities ?? []).map(item => item.name),
              price: room.display_rate ? `${money(room.display_rate.unit_price)} / ${unitLabels[room.display_rate.rate_unit] ?? room.display_rate.rate_unit}` : "Xem bảng giá",
              priceContext: room.display_rate?.rate_unit === "session" && room.display_rate.unit_minutes ? `${room.display_rate.unit_minutes / 60} giờ mỗi buổi` : undefined,
            }} />)}
            {featured.data && !featured.data.items.length && <p>Chưa có phòng đang mở cho thuê.</p>}
          </> : state.rooms.filter((_, i) => [0, 2, 4].includes(i)).map(room => {
            const type = state.types.find(item => item.id === room.typeId);
            const studio = state.studios.find(item => item.id === type?.studioId);
            const plans = effectivePricingPlans(state, room.id);
            const selectedPlan = room.featuredPricing ? plans.find(plan => plan.plan === room.featuredPricing?.plan) : undefined;
            const rate = selectedPlan ?? plans.find(plan => plan.kind === "hourly") ?? plans[0];
            return <RoomListingCard key={room.id} className="demo-room" room={{
              href: `/rooms/${room.id}`, image: <SharedPhoto name={`room-${room.id}`}><Image width={1400} height={1000} src={room.images[0]} alt={`${room.name}, ảnh minh họa`} loading="lazy"/></SharedPhoto>,
              title: room.name, studio: studio?.name ?? "Studio minh họa", district: studio?.district ?? "TP. Hồ Chí Minh",
              type: type?.category ?? "Không gian sáng tạo", details: `${room.area} m² · Tối đa ${room.capacity} người`,
              amenities: room.amenities, price: rate ? `${money(rate.amount)} ${rate.unit}` : "Xem bảng giá",
              priceContext: rate?.kind === "duration" ? rate.duration : rate?.kind === "session" ? rate.duration : undefined,
              badge: `Demo · ${room.code}`,
            }} />;
          })}
        </div>
      </section>
      {backendEnabled && previousBookings.data && previousBookings.data.items.length > 0 && (
        <section className="section container" aria-labelledby="home-previous-bookings">
          <div className="section-head">
            <div>
              <h2 id="home-previous-bookings">Không gian bạn từng đặt</h2>
              <p className="muted">Mở lại nhanh phòng quen để kiểm tra lịch trống và đặt tiếp.</p>
            </div>
            <Link className="text-link" href="/favorites">
              Phòng đã lưu &amp; lịch sử <ArrowRight size={18} />
            </Link>
          </div>
          <div className="featured-grid home-featured-grid">
            {previousBookings.data.items.map(room => <RoomListingCard key={`prev-${room.room_id}`} roomId={room.room_id} room={{
              href: `/rooms/${room.room_id}`, image: <ApiImage src={room.thumbnail_url} alt={room.name}/>, title: room.name,
              studio: room.studio.name, district: room.studio.district, type: room.primary_space_type?.name ?? "Studio sáng tạo",
              details: `${room.area} m² · Tối đa ${room.capacity} người`,
              ...(room.review_summary && room.review_summary.review_count > 0 ? { rating: { average: room.review_summary.average_rating, count: room.review_summary.review_count } } : {}),
              amenities: (room.amenities ?? []).map(item => item.name),
              price: room.display_rate ? `${money(room.display_rate.unit_price)} / ${unitLabels[room.display_rate.rate_unit] ?? room.display_rate.rate_unit}` : "Xem bảng giá",
              badge: room.booking_history?.bookings_count ? `Đã đặt ${room.booking_history.bookings_count} lần · ${bookingLabels[room.booking_history.last_booking_status ?? ""] ?? "Đã thuê"}` : undefined,
            }} />)}
          </div>
        </section>
      )}
      {backendEnabled && distinctRecommendations.length > 0 && (
        <section className="section container" aria-labelledby="home-recommended-title">
          <div className="section-head">
            <div>
              <h2 id="home-recommended-title">{isCustomer ? "Gợi ý dành riêng cho bạn" : "Phòng gợi ý sẵn sàng"}</h2>
              <p className="muted">{isCustomer ? "Dựa trên nhu cầu, phòng bạn quan tâm và đánh giá thực tế." : "Thêm những không gian đang mở đặt lịch và được đánh giá cao tại StudioHub."}</p>
            </div>
            <Link className="text-link" href="/rooms">
              Xem thêm phòng <ArrowRight size={18} />
            </Link>
          </div>
          <div className="featured-grid home-featured-grid">
            {distinctRecommendations.map(room => <RoomListingCard key={`rec-${room.room_id}`} roomId={room.room_id} room={{
              href: `/rooms/${room.room_id}`, image: <ApiImage src={room.thumbnail_url} alt={room.name}/>, title: room.name,
              studio: room.studio.name, district: room.studio.district, type: room.primary_space_type?.name ?? "Studio sáng tạo",
              details: `${room.area} m² · Tối đa ${room.capacity} người`,
              ...(room.review_summary && room.review_summary.review_count > 0 ? { rating: { average: room.review_summary.average_rating, count: room.review_summary.review_count } } : {}),
              amenities: (room.amenities ?? []).map(item => item.name),
              price: room.display_rate ? `${money(room.display_rate.unit_price)} / ${unitLabels[room.display_rate.rate_unit] ?? room.display_rate.rate_unit}` : "Xem bảng giá",
              badge: room.recommendation_reasons?.[0],
            }} />)}
          </div>
        </section>
      )}
      <section className="how-section">
        <div className="container how-grid">
          <div className="home-campus">
            <Image
              src="/images/uit-campus.png"
              alt="Cổng trường và tòa nhà Trường Đại học Công nghệ Thông tin, Đại học Quốc gia TP. Hồ Chí Minh"
              width={1293}
              height={854}
              sizes="(max-width: 640px) calc(100vw - 40px), 44vw"
            />
          </div>
          <div>
            {[
              [
                "Chọn đúng không gian",
                "Xem ảnh, tiện ích và thông tin của từng phòng thực tế.",
              ],
              [
                "Chọn lịch và thiết bị",
                "Thông tin rõ ràng, hỗ trợ giải đáp nhanh chóng.",
              ],
              [
                "Đặt cọc, nhận xác nhận",
                "Thanh toán cọc nhanh chóng và an toàn.",
              ],
            ].map(([title, text], i) => (
              <div className="how-row" key={title}>
                <span className="mono">0{i + 1}</span>
                <div>
                  <h3>{title}</h3>
                  <p className="muted">{text}</p>
                </div>
              </div>
            ))}
          </div>
        </div>
      </section>
      <section className="host-cta container">
        <PrintArtwork />
        <div>
          <h2>
            <span className="motion-line"><span className="motion-line-text">Không gian của bạn.</span></span>
            <span className="motion-line"><span className="motion-line-text">Cảm hứng của nhiều người.</span></span>
          </h2>
          <p className="muted">
            Đưa Studio của bạn đến với cộng đồng sáng tạo.
          </p>
          <Link href="/register/host" className="btn">
            Trở thành đối tác <ArrowUpRight size={18} />
          </Link>
        </div>
        <div className="partner-media"><span className="partner-image-wipe" aria-hidden="true"/><Image
          width={1400}
          height={1000}
          src="/images/cyclorama.jpg"
          alt="Không gian Studio rộng với cửa sổ lớn"
          loading="lazy"
        /></div>
      </section>
    </>
  );
}
type Filters = {
  location: string;
  category: string;
  date: string;
  start: number;
  hours: number;
  price: number;
  area: number;
  capacity: number;
  amenity: string;
};
export function SearchRooms() {
  const { state } = useStore(),
    params = useSearchParams();
  const defaults: Filters = {
    location: params.get("location") ?? "",
    category: params.get("category") ?? "",
    date: params.get("date") ?? "",
    start: 9,
    hours: 2,
    price: 600000,
    area: 0,
    capacity: 0,
    amenity: "",
  };
  const [filters, setFilters] = useState(defaults),
    [sort, setSort] = useState("recommended"),
    [page, setPage] = useState(1),
    [mobile, setMobile] = useState(false);
  const f = filters;
  const update = (key: keyof Filters, value: string | number) => {
    setFilters({ ...filters, [key]: value });
    setPage(1);
  };
  const rooms = state.rooms
    .filter((r) => {
      const t = state.types.find((t) => t.id === r.typeId),
        st = studioFor(state, r.id);
      if (!r.active || !st?.active) return false;
      if (
        f.location &&
        !st.district.toLowerCase().includes(f.location.toLowerCase())
      )
        return false;
      if (f.category && t?.category !== f.category) return false;
      if (
        roomRate(state, r.id) > f.price ||
        r.area < f.area ||
        r.capacity < f.capacity ||
        (f.amenity && !r.amenities.includes(f.amenity))
      )
        return false;
      if (f.date) {
        const start = atDate(f.date, f.start),
          end = start + f.hours * HOUR;
        if (
          start < state.now ||
          end <= start ||
          f.start < st.policy.openHour ||
          f.start + f.hours > st.policy.closeHour ||
          state.bookings.some(
            (b) =>
              b.roomId === r.id &&
              activeStatuses.includes(b.status) &&
              overlaps({ start, end }, b),
          ) ||
          (state.availability ?? []).some(b => b.roomId === r.id && overlaps({ start, end }, b))
        )
          return false;
      }
      return true;
    })
    .sort((a, b) =>
      sort === "price-up"
        ? roomRate(state, a.id) - roomRate(state, b.id)
        : sort === "price-down"
          ? roomRate(state, b.id) - roomRate(state, a.id)
          : sort === "area"
            ? b.area - a.area
            : a.code.localeCompare(b.code),
    );
  const resultsRef = useContentMotion(`${page}|${sort}|${JSON.stringify(f)}|${rooms.map(r=>r.id).join()}`);
  const filterContent = (
    <>
      <div className="filter-heading">
        <h3>Bộ lọc</h3>
        <button
          className="text-button"
          onClick={() => {
            setFilters({
              location: "",
              category: "",
              date: "",
              start: 9,
              hours: 2,
              price: 600000,
              area: 0,
              capacity: 0,
              amenity: "",
            });
            setPage(1);
          }}
        >
          Xóa tất cả
        </button>
      </div>
      <label>
        Địa điểm
        <select
          value={f.location}
          onChange={(e) => update("location", e.target.value)}
        >
          <option value="">Tất cả địa điểm</option>
          <option>Thảo Điền</option>
        </select>
      </label>
      <label>
        Loại không gian
        <select
          value={f.category}
          onChange={(e) => update("category", e.target.value)}
        >
          <option value="">Tất cả không gian</option>
          {state.types.map((t) => (
            <option key={t.id} value={t.category}>
              {t.category}
            </option>
          ))}
        </select>
      </label>
      <fieldset>
        <legend>Thời gian thuê</legend>
        <label>
          Ngày
          <input
            type="date"
            min={localDate(state.now)}
            value={f.date}
            onChange={(e) => update("date", e.target.value)}
          />
        </label>
        <div className="form-grid">
          <label>
            Bắt đầu
            <select
              value={f.start}
              onChange={(e) => update("start", +e.target.value)}
            >
              {Array.from({ length: 14 }, (_, i) => i + 8).map((h) => (
                <option key={h} value={h}>
                  {h}:00
                </option>
              ))}
            </select>
          </label>
          <label>
            Số giờ
            <input
              type="number"
              min="1"
              max="10"
              value={f.hours}
              onChange={(e) => update("hours", +e.target.value)}
            />
          </label>
        </div>
      </fieldset>
      <label>
        Giá tối đa / giờ <strong className="mono">{money(f.price)}</strong>
        <input
          type="range"
          min="200000"
          max="600000"
          step="50000"
          value={f.price}
          onChange={(e) => update("price", +e.target.value)}
        />
      </label>
      <div className="form-grid">
        <label>
          Diện tích từ
          <select
            value={f.area}
            onChange={(e) => update("area", +e.target.value)}
          >
            <option value="0">Bất kỳ</option>
            {[40, 60, 80].map((a) => (
              <option key={a} value={a}>
                {a} m²
              </option>
            ))}
          </select>
        </label>
        <label>
          Sức chứa từ
          <input
            type="number"
            min="0"
            max="20"
            value={f.capacity}
            onChange={(e) => update("capacity", +e.target.value)}
          />
        </label>
      </div>
      <label>
        Tiện ích
        <select
          value={f.amenity}
          onChange={(e) => update("amenity", e.target.value)}
        >
          <option value="">Tất cả tiện ích</option>
          {["Ánh sáng tự nhiên", "Cách âm", "Phòng thay đồ", "Wi-Fi"].map(
            (x) => (
              <option key={x}>{x}</option>
            ),
          )}
        </select>
      </label>
    </>
  );
  return (
    <div className="container search-page">
      <div className="breadcrumbs">
        <Link href="/">Trang chủ</Link>
        <span>/</span>Khám phá Studio
      </div>
      <PageHeading
        title="Không gian cho lần sáng tạo tiếp theo."
        description="Chọn chính xác căn phòng phù hợp với bạn."
      />
      <div className="search-layout">
        <aside className="filters">{filterContent}</aside>
        <section>
          <div className="results-toolbar">
            <span>
              <strong>{rooms.length}</strong> phòng phù hợp{" "}
              <span className="muted">· Dữ liệu minh họa</span>
            </span>
            <button
              className="btn secondary mobile-filter"
              onClick={() => setMobile(true)}
            >
              <SlidersHorizontal size={16} />
              Bộ lọc
            </button>
            <label className="sort-label">
              <span className="sr-only">Sắp xếp</span>
              <select
                value={sort}
                onChange={(e) => {
                  setSort(e.target.value);
                  setPage(1);
                }}
              >
                <option value="recommended">Theo mã phòng</option>
                <option value="price-up">Giá tăng dần</option>
                <option value="price-down">Giá giảm dần</option>
                <option value="area">Diện tích lớn nhất</option>
              </select>
            </label>
          </div>
          {(f.category || f.location || f.date || f.amenity) && (
            <div className="active-filters">
              {(["category", "location", "date", "amenity"] as const)
                .filter((k) => f[k])
                .map((k) => (
                  <button key={k} onClick={() => update(k, "")}>
                    {f[k]} ×
                  </button>
                ))}
            </div>
          )}
          <div ref={resultsRef} className="results-list">
            {rooms.slice((page - 1) * 4, page * 4).map((room) => (
              <RoomCard key={room.id} room={room} />
            ))}
          </div>
          {!rooms.length && (
            <Empty
              title="Chưa tìm thấy phòng phù hợp"
              text="Thử thay đổi thời gian hoặc nới rộng bộ lọc để xem thêm không gian."
            />
          )}
          {rooms.length > 4 && (
            <nav className="pagination" aria-label="Phân trang">
              {Array.from({ length: Math.ceil(rooms.length / 4) }, (_, i) => (
                <button
                  aria-current={page === i + 1 ? "page" : undefined}
                  className={`btn ${page === i + 1 ? "" : "secondary"}`}
                  key={i}
                  onClick={() => {
                    setPage(i + 1);
                    window.scrollTo({ top: 0, behavior: "instant" });
                  }}
                >
                  {i + 1}
                </button>
              ))}
            </nav>
          )}
        </section>
      </div>
      <Presence>{mobile && (
        <Modal sheet title="Bộ lọc tìm kiếm" onClose={() => setMobile(false)}>
          <div className="mobile-filter-content">
            {filterContent}
            <button className="btn full" onClick={() => setMobile(false)}>
              Xem {rooms.length} phòng
            </button>
          </div>
        </Modal>
      )}</Presence>
    </div>
  );
}
export function RoomDetail({ id }: { id: string }) {
  const { state } = useStore(),
    params = useSearchParams();
  const room = state.rooms.find((r) => r.id === id),
    [wizard, setWizard] = useState(params.get("book") === "1"),
    [lightbox, setLightbox] = useState<number | null>(null);
  if (!room)
    return (
      <Empty
        title="Không tìm thấy phòng"
        text="Phòng có thể đã ngừng hiển thị. Hãy chọn một phòng khác."
        href="/rooms"
      />
    );
  const st = studioFor(state, id)!,
    type = state.types.find((t) => t.id === room.typeId)!;
  const displayRates = effectivePricingPlans(state, id);
  const displayRate = displayRates.find(rate => rate.kind === "hourly") ?? displayRates[0];
  return (
    <div className="container detail-page">
      <div className="breadcrumbs">
        <Link href="/">Trang chủ</Link>
        <span>/</span>
        <Link href="/rooms">Khám phá Studio</Link>
        <span>/</span>
        {room.code}
      </div>
      <div className="detail-heading">
        <div>
          <h1>
            {room.name} <span className="muted">/ {room.code}</span>
          </h1>
          <p className="muted">
            <MapPin size={15} />
            {st.address}
          </p>
        </div>
        <span className="tag">{type.category}</span>
      </div>
      <div className="mosaic">
        {room.images.map((src, i) => (
          <button
            key={i}
            onClick={() => setLightbox(i)}
            aria-label={`Mở ảnh ${i + 1}`}
          >
            <SharedPhoto name={i === 0 ? `room-${room.id}` : `room-${room.id}-gallery-${i}`}><Image
              width={1400}
              height={1000}
              src={src}
              alt={`Ảnh minh họa ${room.name}, góc ${i + 1}`}
            /></SharedPhoto>
            {i === 2 && (
              <span>
                Xem bộ ảnh <Maximize size={15} />
              </span>
            )}
          </button>
        ))}
      </div>
      <div className="detail-layout">
        <RoomEditorialContent state={state} roomId={id} />
        <aside className="booking-card">
          <div className="price-large">
            {displayRate ? money(displayRate.amount) : "Chưa có giá"}
            <small>{displayRate?.unit}</small>
          </div>
          <p className="muted">
            Phòng {room.code} · {room.area} m² · {room.capacity} người
          </p>
          <div className="line-item">
            <span>Đặt cọc</span>
            <strong>{st.policy.depositPercent}% tổng giá</strong>
          </div>
          <div className="line-item">
            <span>Thời hạn thanh toán</span>
            <strong>{st.policy.paymentMinutes} phút</strong>
          </div>
          <button
            className="btn full"
            disabled={!room.active || !displayRate}
            onClick={() => setWizard(true)}
          >
            Chọn lịch thuê <ArrowRight size={18} />
          </button>
          <small>Chưa có khoản tiền nào được thu. Đây là bản mô phỏng.</small>
          <hr />
          <p className="small-text">
            Chọn ngày để kiểm tra phòng và thiết bị. Chủ Studio phản hồi trong 2
            giờ sau khi nhận cọc.
          </p>
        </aside>
      </div>
      <div className="mobile-booking-bar">
        <div>
          <strong>{displayRate ? money(displayRate.amount) : "Chưa có giá"}</strong>
          <small>{displayRate?.unit} · {room.code}</small>
        </div>
        <button
          className="btn"
          disabled={!room.active || !displayRate}
          onClick={() => setWizard(true)}
        >
          Chọn lịch thuê
        </button>
      </div>
      <Presence>{wizard && <BookingWizard room={room} onClose={() => setWizard(false)} />}</Presence>{" "}
      <Presence>{lightbox !== null && (
        <Modal
          wide
          title={`${room.name} · Ảnh minh họa ${lightbox + 1}/${room.images.length}`}
          onClose={() => setLightbox(null)}
        >
          <div className="lightbox">
            <GalleryImage
              src={room.images[lightbox]}
              alt={`Góc chụp ${lightbox + 1} minh họa`}
            />
            <div className="actions">
              <button
                className="btn secondary"
                onClick={() =>
                  setLightbox(
                    (lightbox + room.images.length - 1) % room.images.length,
                  )
                }
              >
                <ChevronLeft size={16} />
                Ảnh trước
              </button>
              <button
                className="btn secondary"
                onClick={() => setLightbox((lightbox + 1) % room.images.length)}
              >
                Ảnh tiếp
                <ChevronRight size={16} />
              </button>
            </div>
          </div>
        </Modal>
      )}</Presence>
    </div>
  );
}
