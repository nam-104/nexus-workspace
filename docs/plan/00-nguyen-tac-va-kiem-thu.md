# Nguyên tắc làm việc và chiến lược kiểm thử

## 1. Quyết định nền tảng

| # | Hạng mục | Quyết định |
| :-: | :--- | :--- |
| A0 | Kiến trúc code | Modular Monolith + feature modules + layers, chi tiết ở [architecture-blueprint.md](../architecture/architecture-blueprint.md); repo gồm `backend/`, `frontend/`, `docs/`, `docker/` |
| A1 | Backend | Laravel bản stable mới nhất và PHP mới nhất mà bản đó hỗ trợ; kiểm tra phiên bản thực tế khi cài ở P1-00 và ghi vào README |
| A2 | CSDL | PostgreSQL 16+, RLS, PgBouncer (transaction mode), Redis |
| A3 | Xác thực | Laravel Sanctum, xem mục 2 |
| A4 | Frontend | SPA riêng trong `frontend/`: Vue 3 + TypeScript (strict) + Vite + Tailwind + Pinia + Vue Router, icon Lucide. Quy chuẩn UI/UX ở [docs/ui-ux/ui-guidelines.md](../ui-ux/ui-guidelines.md), quy tắc cho AI agent ở [AGENTS.md](../../AGENTS.md) |
| A5 | Môi trường dev | Docker Compose (postgres, pgbouncer, redis, mailpit, reverb) |
| A6 | Test backend | Pest, Larastan, Pint, Deptrac, Infection |
| A7 | Test giao diện | Playwright (E2E, ảnh chụp, visual regression), axe, Vitest |
| A8 | Ngôn ngữ UI | Tiếng Việt, chuẩn bị i18n |
| A9 | Bảo mật và hiệu năng | Tiêu chuẩn bắt buộc: [security-policy.md](../security/security-policy.md), [tenant-isolation.md](../security/tenant-isolation.md), [performance-guidelines.md](../architecture/performance-guidelines.md). Mức ưu tiên P0/P1/P2 và nơi thực hiện trong kế hoạch ở mục 8 của security-policy |

## 2. Mô hình xác thực và tenant context

Header `X-Tenant-ID` (hoặc subdomain) chỉ là **yêu cầu chọn tenant**, không phải bằng chứng có quyền. Quyền được kiểm tra lại ở mỗi request.

| Client | Xác thực | Tenant context |
| :--- | :--- | :--- |
| Web (SPA) | Sanctum SPA: cookie + CSRF | Workspace hiện tại, qua `X-Tenant-ID` hoặc subdomain |
| Mobile | Sanctum Bearer token | `X-Tenant-ID` theo từng request |
| External API | Sanctum Bearer token có `abilities` | Token gắn một tenant (`personal_access_tokens.tenant_id`) |

Luồng mỗi request: xác thực, lấy user, resolve tenant, kiểm tra `tenant_users` (`ACTIVE`, chưa xoá mềm), nếu token gắn tenant thì kiểm tra khớp, khởi tạo tenant context, kiểm tra permission, chạy nghiệp vụ.

Hệ quả: một token user dùng được nhiều tenant; gỡ user khỏi tenant thì request kế tiếp bị 403 dù token còn hạn; mọi token có hạn, thu hồi được, có `abilities`. Sanctum SPA cần cùng domain gốc (dùng subdomain theo tenant thì cấu hình cookie domain và `SANCTUM_STATEFUL_DOMAINS`).

## 3. Quy tắc cho mọi task

1. **Mỗi task** có 5 phần: Phụ thuộc, Việc làm, Kiểm tra task, Kiểm tra chéo, Xong khi.
2. **Kiểm tra task** là test riêng cho thứ vừa làm. **Kiểm tra chéo** là chạy lại các test của task khác bị ảnh hưởng và xác nhận hai bên vẫn khớp nhau (ví dụ migration vừa sửa có làm hỏng factory, policy, API đang có không).
3. Viết test cùng lúc với code. Với lỗi bảo mật, viết test thất bại trước rồi mới sửa.
4. Không báo "xong" nếu chưa chạy test thật. Phần chưa chạy được thì ghi rõ là chưa kiểm chứng.
5. Mỗi task kết thúc bằng một thư mục bằng chứng `docs/evidence/<mã-task>/` (log test, độ phủ, ảnh chụp nếu có UI).
6. Mỗi task là một nhánh `feat/<mã-task>`. **Chỉ commit/push khi bạn nói rõ.**
7. Không đưa mật khẩu, token, key vào repo; chỉ commit `.env.example`.
8. Khi một task làm thay đổi hợp đồng đã có (schema, API, middleware, giao diện), cập nhật luôn tài liệu và test của các task bị ảnh hưởng trong cùng nhánh.

## 4. Bộ test theo thẻ (tag) để kiểm tra chéo

Mỗi test gắn một hoặc nhiều thẻ. Cột "Kiểm tra chéo" của mỗi task chỉ rõ chạy thẻ nào.

| Thẻ | Phạm vi | Lệnh |
| :--- | :--- | :--- |
| `arch` | Ranh giới module và quy tắc kiến trúc (Deptrac + Pest arch) | `composer test:arch` |
| `smoke` | Bộ nhanh (dưới 2 phút) chạy sau **mọi** task: migration sạch, RLS cơ bản, đăng nhập, một request tenant | `composer test:smoke` |
| `db` | Constraint, FK, index, migration | `composer test:db` |
| `rls` | RLS bằng role `nexus_app` | `composer test:rls` |
| `tenant` | Cách ly tenant (Eloquent, cache, queue, storage, pool) | `composer test:tenant` |
| `sec` | Bảo mật: route sweep truy cập chéo tenant, IDOR, mass assignment, payload SQL injection/XSS, rate limit, không lộ trường nhạy cảm | `composer test:sec` |
| `auth` | Xác thực, token, phiên | `composer test:auth` |
| `rbac` | Permission, role | `composer test:rbac` |
| `scope` | Data Scope | `composer test:scope` |
| `contract` | Response khớp OpenAPI | `composer test:contract` |
| `e2e` | Playwright | `npm run test:e2e` |
| `visual` | So ảnh chụp | `npm run test:visual` |
| `a11y` | axe | `npm run test:a11y` |
| `all` | Tất cả | `composer test:all` và `npm run test:all` |

Quy tắc: chạy `smoke` sau mỗi task; chạy các thẻ nêu trong "Kiểm tra chéo" của task; chạy `all` ở task Gate của phase.

## 5. Các kiểu kiểm thử

| Lớp | Công cụ | Kiểm gì |
| :--- | :--- | :--- |
| Phân tích tĩnh | Pint, Larastan (mức 8+), `vue-tsc --noEmit`, ESLint | Style, kiểu |
| Kiến trúc (thẻ `arch`) | Deptrac, Pest Architecture tests | Ranh giới module (chỉ qua Contracts/Events), `Shared` không phụ thuộc module, không vòng, Controller mỏng, mọi Model tenant dùng `BelongsToTenant`, không `Base*` quá sớm |
| Unit | Pest | Logic thuần |
| Feature / API | Pest HTTP test | Endpoint, validation, mã lỗi 400/401/403/404/422/429, JSON |
| Hợp đồng API | OpenAPI + test đối chiếu | Response khớp tài liệu, FE và BE không lệch |
| CSDL / migration | Pest trên PostgreSQL thật | `migrate:fresh`, `rollback`, constraint, composite FK, partial unique, CHECK, index |
| RLS | Pest bằng role `nexus_app` | Raw SQL không lọt dữ liệu tenant khác |
| Cách ly tenant | Pest | Eloquent, raw SQL, cache, queue, storage |
| Bảo mật | Pest + kịch bản thủ công | Giả mạo tenant/IDOR, SQL injection qua header, mass assignment, đổi `tenant_id`, brute force |
| Connection pool | Pest qua PgBouncer | Tenant không rò sang request kế tiếp |
| Đồng thời | Pest song song, k6 | Nhiều tenant song song không lẫn dữ liệu |
| Hiệu năng | Đếm query, `EXPLAIN`, k6 | Không N+1, dùng index, RLS không làm plan tệ |
| Đột biến | Infection | Test thật sự bắt được lỗi (MSI ≥ 70% cho `app/Shared` và các lớp phân quyền) |
| E2E giao diện | Playwright | Luồng người dùng thật |
| Visual regression | Playwright `toHaveScreenshot` | So ảnh với ảnh chuẩn |
| Truy cập | axe-core | Không lỗi serious/critical, dùng được bằng bàn phím |
| Component | Vitest + Vue Test Utils | Mọi trạng thái của component |
| Quy chuẩn UI | ESLint (vue, vuejs-accessibility), Stylelint, test quét emoji, `vue-tsc` | Không `alert/confirm`, không màu viết cứng, không emoji làm icon, icon-only có `aria-label`, không import ngược module |

**Hai nguyên tắc cho test CSDL:** test RLS bắt buộc chạy bằng role `nexus_app` (không owner, không `BYPASSRLS`); có test canh gác làm fail ngay nếu role kết nối test là superuser, owner hoặc `BYPASSRLS`.

**Ngưỡng chung:** toàn bộ test xanh; `app/Shared` phủ ≥ 90% dòng (đo bằng PCOV, CI chạy `--min=90` mỗi PR, Gate kiểm lại), phần còn lại ≥ 80%; Larastan không lỗi; không lỗi a11y mức serious/critical.

## 6. Danh sách bắt buộc khi thêm bảng, endpoint, tác vụ mới

Mọi task từ Phase 2 trở đi phải tự kiểm theo danh sách này (ghi kết quả vào bằng chứng):

**Thành phần mới trong `Shared/`:**
- [ ] Có ít nhất hai nơi dùng hoặc lý do kiến trúc được ghi lại; thuộc đúng loại (Helper, Service, Formatter, Normalizer, Value Object...) theo [shared-foundation.md](../architecture/shared-foundation.md).
- [ ] Không phụ thuộc module nghiệp vụ; không chứa logic nghiệp vụ; không là `Helper`/`CommonService`/`Utils` chung chung.
- [ ] Có Unit test; thuật toán bảo mật dùng thư viện/cơ chế của framework, không tự viết.
- [ ] Thêm vào bản đồ thành phần ở shared-foundation (task đầu tiên cần dùng) nếu là thành phần mới.

**Module hoặc tính năng mới:**
- [ ] Đặt đúng module theo bảng sở hữu ở [architecture-blueprint.md](../architecture/architecture-blueprint.md); module mới được thêm vào bảng đó và vào `deptrac.yaml`.
- [ ] Chỉ dùng module khác qua `Contracts`/`Events`; `composer test:arch` xanh.
- [ ] Controller mỏng, nghiệp vụ ở UseCase, transaction ở UseCase, validation request tách validation nghiệp vụ.
- [ ] Không tạo Repository/Interface/DTO/`Base*` khi chưa có lý do thực tế.

**Bảng mới có `tenant_id`:**
- [ ] `tenant_id NOT NULL`, FK tới `tenants`, `UNIQUE (tenant_id, id)`.
- [ ] Composite FK `(tenant_id, x_id)` cho mọi tham chiếu tới bảng tenant khác.
- [ ] RLS bật, `FORCE`, có policy; có test RLS.
- [ ] `BelongsToTenant`; soft delete kèm partial unique nếu có khoá nghiệp vụ.
- [ ] Index bắt đầu bằng `tenant_id`; migration có `down()`; `schema_core_identity.sql` hoặc tài liệu schema được cập nhật.
- [ ] Factory, seeder, test cách ly tenant.
- [ ] Mọi cột tham chiếu khoá ngoại có index dẫn đầu bằng cột đó (test catalog); cột Confidential/Sensitive mới được ghi vào bảng ánh xạ ở [security-policy.md](../security/security-policy.md) và được mã hoá theo chính sách.

**Endpoint mới:** qua được route sweep chéo tenant (thẻ `sec`); không nhận `tenant_id` hay trường nhạy cảm từ client (chỉ `$fillable`); lọc và sắp xếp qua whitelist, `per_page` tối đa 100; permission và `data_scope` khai báo; policy; validation; phân trang; không N+1 (đếm query); test 401/403/404/422; có trong OpenAPI và test hợp đồng.

**Tác vụ nền / sự kiện mới:** mang `tenant_id`, khôi phục context trước khi chạy, thiếu `tenant_id` thì fail rõ ràng, idempotent nếu có thể chạy lại.

**Màn hình mới:** tuân [ui-guidelines.md](../ui-ux/ui-guidelines.md) (dùng lại component chung, `BaseTable`/`BasePagination`/`ConfirmDialog`/Toast, một trạng thái một màu), đủ trạng thái và 4 khung (mục 7), icon Lucide, có cả chế độ sáng/tối, không lỗi a11y nghiêm trọng, ảnh được xem bằng mắt; hoàn thành checklist mục 12 của ui-guidelines. Component mới được thêm vào `component-catalog.md`.

## 7. Quy trình kiểm thử giao diện có ảnh chụp

Playwright chạy trên Chromium (thêm Firefox, WebKit ở task Gate). Mỗi màn hình chụp ở:

| Khung | Kích thước |
| :--- | :--- |
| Mobile | 375 x 812 (không cuộn ngang) |
| Tablet | 768 x 1024 |
| Desktop | 1280 x 800 (khung chuẩn) |
| Wide | 1920 x 1080 |

Mỗi màn hình chụp đủ **trạng thái**: mặc định, đang tải (skeleton), rỗng, nhiều dữ liệu (kiểm tra tràn/cắt chữ), lỗi validation, lỗi mạng/500, 403, 404; nếu có giao diện tối thì chụp cả hai chế độ.

- Ảnh chuẩn: `frontend/tests/e2e/__screenshots__/`, đổi ảnh chuẩn phải có lý do trong commit.
- Mỗi task UI sinh `docs/evidence/<mã-task>/index.md` kèm ảnh.
- Mình **tự mở từng ảnh để xem bằng mắt** (bố cục, tràn chữ, căn lề, màu, icon) trước khi báo xong; bất thường thì sửa và chụp lại.
- Nút và hành động dùng icon thật của thư viện icon (Lucide), không dùng ký tự hay emoji.
- Dữ liệu cố định cho ảnh: seed riêng, đồng hồ cố định, tắt animation, font nhúng sẵn.

**Checklist mỗi màn hình:** 1) không cuộn ngang ở 375px; 2) vùng bấm đủ lớn trên điện thoại; 3) bảng dài có cách cuộn hợp lý; 4) thanh dưới/menu không che nội dung; 5) chữ dài không tràn, cắt `…` đúng chỗ; 6) focus nhìn thấy được, thứ tự Tab hợp lý; 7) trạng thái rỗng và lỗi có hướng dẫn; 8) form giữ dữ liệu khi lỗi; 9) tải lại (F5) không mất ngữ cảnh; 10) tương phản đủ.

## 8. Task Gate của mỗi phase

Gate gồm: chạy `all` toàn dự án (kể cả test các phase trước), Infection cho phần mới, kiểm tra danh sách ở mục 6 cho mọi bảng/endpoint/màn hình của phase, kịch bản bảo mật thủ công, đối chiếu tài liệu với code, cập nhật bảng tiến độ, gắn tag phát hành. Chưa qua Gate thì không bắt đầu phase sau.
