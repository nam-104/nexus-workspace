# Nexus Workspace

SaaS quản lý doanh nghiệp đa tenant (nhân sự, công việc, quản trị nền tảng). Laravel + PostgreSQL (RLS) ở `backend/`, Vue 3 ở `frontend/`.

Tài liệu: [kế hoạch xây dựng](docs/plan/README.md), [kiến trúc](docs/architecture/architecture-blueprint.md), [bảo mật](docs/security/security-policy.md), [UI/UX](docs/ui-ux/ui-guidelines.md). Quy tắc cho AI agent: [AGENTS.md](AGENTS.md).

## Yêu cầu môi trường dev (Windows)

| Thành phần | Phiên bản đã dùng | Ghi chú |
| :--- | :--- | :--- |
| PHP | 8.5.12 (NTS) | `winget install PHP.PHP.NTS.8.5`; cần `php.ini` bật `pdo_pgsql`, `pgsql`, `mbstring`, `openssl`, `intl` (ICU từ 74), `sodium`, `zip`, `curl`, `fileinfo`, `gd` và đặt `curl.cainfo`, `openssl.cafile` (xem Xử lý sự cố) |
| Composer | 2.11.1 | Tải `composer.phar` từ getcomposer.org, kiểm SHA-256 |
| Node.js | 24.x | |
| Docker Engine + Compose | 29.9.2 / 5.6.1 | Chạy **trong WSL2 (Ubuntu)**, không dùng Docker Desktop |
| PostgreSQL / Redis / Mailpit / Reverb | 18 / 8 / mới nhất / 1.15 | Chạy bằng Docker Compose |

Docker Engine trong WSL2 (một lần): `wsl --install --no-distribution` (cần quyền admin, khởi động lại máy), `wsl --install -d Ubuntu --no-launch`, rồi cài `docker-ce`, `docker-compose-plugin` từ kho apt chính thức của Docker trong Ubuntu, bật systemd trong `/etc/wsl.conf` (`[boot] systemd=true`). Để gọi `docker` từ terminal Windows, tạo `docker.cmd` có nội dung `wsl -d Ubuntu -u root -e docker %*` trong một thư mục nằm trong PATH. Đặt `vmIdleTimeout=86400000` trong `%USERPROFILE%\.wslconfig` (mục `[wsl2]`) để WSL không tự tắt khi rảnh.

## Dựng và dùng môi trường

```powershell
powershell -File scripts\dev-up.ps1     # sinh mật khẩu (.env, backend\.env), bật PostgreSQL, tạo role CSDL, bật PgBouncer, Redis, Mailpit, Reverb
powershell -File scripts\check-env.ps1  # kiểm tra toàn bộ môi trường
powershell -File scripts\dev-down.ps1   # tắt (thêm -Volumes để xoá dữ liệu PostgreSQL)
```

Lần đầu `dev-up` tự tạo `.env` từ `.env.example` và sinh mật khẩu ngẫu nhiên (không commit `.env`). Nếu `backend\.env` vừa được tạo, chạy `php artisan key:generate` trong `backend/`. Role và quyền CSDL: [docs/database/provisioning.md](docs/database/provisioning.md).

| Dịch vụ | Địa chỉ trên máy | Ghi chú |
| :--- | :--- | :--- |
| PostgreSQL 18 | `127.0.0.1:5432` | Có sẵn `uuidv7()`. Database `nexus` và `nexus_test`; ứng dụng dùng role `nexus_app`, không phải superuser |
| PgBouncer | `127.0.0.1:6432` | Transaction mode, chỉ nhận 3 role ứng dụng (không nhận superuser); dùng để test tenant không rò qua connection pool |
| Redis | `127.0.0.1:6379` | Không lưu đĩa (chỉ cho dev) |
| Mailpit | SMTP `127.0.0.1:1025`, giao diện `http://127.0.0.1:8025` | Hộp thư giả cho mail dev |
| Reverb (WebSocket) | `127.0.0.1:8080` | Cần `backend\vendor`; sửa mã backend liên quan thì `docker compose restart reverb`. Không dùng Docker: `php artisan reverb:start`. Backend chỉ phát qua đây khi `BROADCAST_CONNECTION=reverb` |

Tất cả chỉ mở trên `127.0.0.1`. Mật khẩu nằm trong `.env`.

## Backend (`backend/`)

Laravel 13 (PHP 8.5), Pest 5, Larastan (mức 8), Deptrac, Infection, Scribe. Chạy trong `backend/`:

```powershell
composer install
copy .env.example .env; php artisan key:generate   # đặt DB_PASSWORD trong .env
composer lint            # Pint + PHPStan + Deptrac
composer test:smoke      # bộ nhanh, chạy sau mọi thay đổi
composer test:arch       # ranh giới module (Pest arch + Deptrac)
composer test:all        # toàn bộ test (nhóm db, rls, tenant... cần PostgreSQL, xem docker-compose)
composer fix             # Pint tự sửa định dạng
composer migrate         # chạy migration bằng role nexus_owner (--database=pgsql_migrate)
php artisan scribe:generate   # sinh tài liệu OpenAPI vào public/docs (không commit)
```

Các nhóm test (`test:db`, `test:rls`, `test:tenant`, `test:sec`, `test:auth`, `test:rbac`, `test:scope`, `test:contract`, `test:realtime`) và ý nghĩa của chúng: [docs/plan/00-nguyen-tac-va-kiem-thu.md](docs/plan/00-nguyen-tac-va-kiem-thu.md). Quy ước API: [docs/architecture/api-conventions.md](docs/architecture/api-conventions.md). CI: [.github/workflows/ci.yml](.github/workflows/ci.yml).

## Xử lý sự cố

- **Container dừng sau một lúc không dùng:** WSL tự tắt khi rảnh. Kiểm tra `vmIdleTimeout` trong `.wslconfig`, rồi chạy lại `scripts\dev-up.ps1`.
- **Composer: `unable to get local issuer certificate`:** PHP chưa có kho chứng chỉ gốc. Xuất chứng chỉ gốc của Windows ra một file `.pem` và trỏ `curl.cainfo`, `openssl.cafile` trong `php.ini` tới file đó.
- **Avast chặn `php.exe` hoặc file `.php` (`IDP.Generic`, Behavior Shield):** thường là cảnh báo nhầm với bản PHP không có chữ ký. Thêm ngoại lệ cho thư mục dự án nếu chính sách máy cho phép.
