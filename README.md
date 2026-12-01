# StudioHub — Nền tảng Đặt Thuê Studio & Thiết Bị Sáng Tạo

StudioHub là hệ thống web đặt thuê không gian studio (quay phim, chụp ảnh, thu âm, podcast, livestream) và thiết bị bổ trợ, gồm frontend **Next.js 16 + React 19**, backend REST API **PHP 8.2 + PDO**, **MySQL 8.0**, dịch vụ trợ lý **Helpdesk PHP AI** và job cron xử lý hết hạn tự động.

> Tài liệu chi tiết: [Hướng dẫn Frontend](client/README.md) · [API Reference](docs/api-reference.md) · [Hướng dẫn Compose](docs/docker-compose.md) · [Kiến trúc hệ thống](docs/development.md)

---

## 1. Tổng quan Kiến trúc (5 services)

| Thành phần | Công nghệ | Cổng (Local Compose) | Vai trò |
| :--- | :--- | :--- | :--- |
| **Frontend & BFF** | **Next.js 16**, React 19, TypeScript, CSS Modules + Tailwind CSS v4 | [`http://localhost:3000`](http://localhost:3000) | App Router, UI Khách hàng / Chủ Studio / Quản trị viên, BFF proxy (`HttpOnly` cookie session) cho API & Helpdesk |
| **Backend REST API** | **PHP 8.2**, Apache `mod_rewrite`, PDO, FastRoute, PHP-JWT | [`http://localhost:8000`](http://localhost:8000) | RESTful API phân tầng (`Controller -> Service -> Repository`), kiểm tra lịch/tồn kho đồng thời (`StockCalculator`), tính giá & hoàn tiền sandbox |
| **Database** | **MySQL 8.0** | `localhost:3307` (container `3306`) | Schema chuẩn hóa tại `server/database/schema.sql` (`21` bảng cốt lõi + các bảng mở rộng migration `009`–`012`), bảng mã `utf8mb4_unicode_ci` |
| **Helpdesk AI** | **PHP 8.2**, SQLite/MySQL store, 9Router + Knowledge RAG | [`http://localhost:8010`](http://localhost:8010) (nội bộ qua `/api/helpdesk/*`) | Trợ lý AI hỗ trợ khách khám phá phòng trống/giá (Guest) và khách hàng đã đăng nhập (tra cứu đơn, tạo phiếu hỗ trợ) |
| **Worker / Cron** | **PHP 8.2 CLI** | — | Chạy định kỳ `cron/expire_bookings.php` thu hồi các đơn `pending` quá hạn giữ chỗ |

---

## 2. Cấu trúc Thư mục Chính

```text
Project/
├── docker-compose.yml              # Điều phối 5 services: db, api, cron, helpdesk-php, client
├── .env.compose                    # Biến môi trường Compose local (sinh bởi scripts/setup-docker.mjs)
├── server/                         # Backend REST API (PHP 8.2)
│   ├── bin/                        # init.php, init-db.php, migrate.php, seed-booking-examples.php
│   ├── cron/                       # expire_bookings.php
│   ├── database/                   # schema.sql + migrations/ (nguồn schema chuẩn duy nhất)
│   ├── public/index.php            # Front controller & router
│   ├── src/
│   │   ├── Modules/                # Auth, Account, Rooms, Equipment, Booking, HostApplications, Refunds, Admin, Studios, LegalContracts
│   │   ├── Middlewares/            # AuthMiddleware, RoleMiddleware, CorsMiddleware
│   │   └── Helpers/, Core/, ...
│   └── tests/                      # Unit tests (PHPUnit) & Integration suites
├── helpdesk-php/                   # Dịch vụ Helpdesk AI độc lập
│   ├── config/                     # approval-manifest.json
│   ├── public/index.php
│   ├── src/                        # Application, Agents, Knowledge, Security, Tickets, Tools
│   └── tests/                      # run.php, harness.php, readonly-http.php
├── client/                         # Frontend Next.js 16 App Router
│   ├── src/app/                    # Routes, tokens.css, globals.css, homepage.css, marketplace-soft.css
│   ├── src/components/             # BFF session, shell, navigation
│   ├── src/features/               # marketplace, booking, customer, host, admin, helpdesk
│   └── src/services/api/           # HTTP client & typed API contracts
└── docs/                           # Tài liệu API, kiểm thử & vận hành
```

> **Ghi chú phạm vi đồ án:** Các module mở rộng bậc 2 trên backend (`ServicePackage`, `ProductionProject`, `Consumable` tại `/api/service-packages`, `/api/projects`, `/api/consumables`) được duy trì ở tầng API phục vụ mở rộng giai đoạn sau, chưa mở giao diện thao tác trực tiếp trên frontend chính.

---

## 3. Khởi chạy Nhanh (Local Compose)

### Bước 1: Tạo cấu hình local (lần đầu)

```bash
node scripts/setup-docker.mjs
```

### Bước 2: Build và khởi động stack

* **Podman Compose (Fedora / Linux):**
  ```bash
  podman-compose --env-file .env.compose up -d --build
  ```
* **Docker Compose:**
  ```bash
  docker compose --env-file .env.compose up -d --build
  ```

> ⚠️ Cấu hình local nằm riêng trong `.env.compose` (`LOCAL_*`), tách biệt với cấu hình cloud/Aiven nếu có trong `.env`.

### Bước 3: Kiểm tra trạng thái & Endpoint

```bash
podman-compose --env-file .env.compose ps
```

* **Frontend:** `http://localhost:3000`
* **API Health:** `http://localhost:8000/api/health` (`server: ok`, `database: ok`)
* **Catalog công khai:** `http://localhost:8000/api/rooms`
* **MySQL CLI (dev):**
  ```bash
  podman-compose --env-file .env.compose exec db mysql -u studio_user -pstudio_password studio_dev
  ```

---

## 4. Kiểm thử & CI Checks

| Tầng | Lệnh kiểm tra |
| :--- | :--- |
| **Backend Static Analysis** | `composer --working-dir=server install` rồi `server/vendor/bin/phpstan analyse -c server/phpstan.neon` |
| **Backend Unit Tests** | `server/vendor/bin/phpunit --bootstrap server/vendor/autoload.php server/tests/Unit` |
| **Helpdesk Tests** | `php helpdesk-php/tests/run.php` |
| **Frontend Checks** | `npm --prefix client run lint && npm --prefix client run typecheck && npm --prefix client test && npm --prefix client run build` |

---

## 5. Cập nhật Sau Chỉnh sửa

* **Backend PHP (`server/`):** Vì `api` và `cron` build code vào image (`server/docker/api.Dockerfile`), hãy chạy lại `podman-compose --env-file .env.compose up -d --build api cron` sau khi sửa code PHP.
* **Frontend (`client/`):** Compose chạy production Next.js build, chạy lại `podman-compose --env-file .env.compose up -d --build --force-recreate client` sau khi thay đổi giao diện hoặc route.
