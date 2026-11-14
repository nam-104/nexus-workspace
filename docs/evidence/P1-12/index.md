# Bằng chứng P1-12 - Tạo tenant, super-admin tối thiểu, module Audit

Trạng thái: **xong**. Bước 12.1 xong: CI xanh ở bd664fc (819 test, đúng bằng máy local). Bước 12.2 xong: CI xanh ở 743148f (826 test, đúng bằng máy local). Bước 12.3 xong: CI xanh ở a0657d0 (842 test, đúng bằng máy local). Bước 12.4a xong: CI xanh ở d65e0ff (854 test, đúng bằng máy local). Bước 12.4b xong: CI xanh ở 18fa1c3 (887 test, đúng bằng máy local). **P1-12 Xong.** Kế hoạch và quyết định: [p1-12-tenant-admin-audit-ke-hoach.md](../../plan/p1-12-tenant-admin-audit-ke-hoach.md).

## Bước 12.1 - Module Audit: bảng `audit_logs` chỉ thêm, `AuditLogger`

### Thay đổi

- Migration `2026_11_12_000001_create_audit_logs_table` (và `docs/database/schema_core_identity.sql`): bảng `audit_logs` (`tenant_id` có thể rỗng, `actor_id` không khoá ngoại để giữ lịch sử khi người bị xoá, `old_values`/`new_values` JSONB, `ip_address` INET, `user_agent` tối đa 1000 ký tự); ba chỉ mục (tenant + thời gian, tenant + hành động, người làm).
- RLS bật và ép (`FORCE`) với hai chính sách tách rời theo lưu ý của user: đọc `tenant_id = <tenant hiện tại>` (dòng không thuộc tenant không ai đọc được qua ứng dụng); ghi `tenant_id IS NOT DISTINCT FROM <tenant hiện tại>`. Không có chính sách sửa/xoá.
- `REVOKE UPDATE, DELETE, TRUNCATE` khỏi `nexus_app` và `nexus_rls_bypass`; hàm `audit_logs_append_only()` + trigger dòng (`UPDATE`, `DELETE`) và trigger câu lệnh (`TRUNCATE`) báo lỗi `42501` cho mọi người, kể cả chủ bảng.
- `Shared\Contracts\AuditLogger` + `Audit\Infrastructure\Services\DatabaseAuditLogger` (module Audit mới, có trong Deptrac): ghi bằng kết nối được chỉ định (mặc định là kết nối thường) để đi cùng transaction của thao tác; tenant lấy từ `TenantContext`, người làm từ request (token tích hợp: không có người làm), IP và trình duyệt từ request; khoá chứa `password`, `token`, `secret` (cả lồng nhau) ghi là `[hidden]`; chèn không `RETURNING` (dòng không thuộc tenant không đọc lại được dưới RLS).
- `tests/Schema/AuditLogTest.php` (10 test). Hai test cũ phải sửa: `RowLevelSecurityTest` (danh sách bảng có `tenant_id` thêm `audit_logs`, có test riêng) và `PermissionSyncTest` (lùi migration về trước migration catalog bằng số bước tính theo tên file, thay vì đúng 1 bước).

### Kiểm tra (cục bộ)

`composer lint` sạch (Deptrac 0 vi phạm với module Audit); `pest` **819 test, 3807 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 810).

### Làm hỏng có chủ đích (12 phép; 12 bị bắt)

Chính sách đọc thêm `tenant_id IS NULL OR`; chính sách ghi `WITH CHECK (true)`; không thu hồi quyền; bỏ trigger dòng; bỏ trigger `TRUNCATE`; bỏ `FORCE ROW LEVEL SECURITY`; logger không ghi tenant; không bao giờ ghi người làm; coi mọi người gọi là người làm (token tích hợp); không che bí mật; không che bí mật lồng nhau; luôn dùng kết nối mặc định.

### Phát hiện

- **Chủ bảng:** với `FORCE ROW LEVEL SECURITY` và không có chính sách sửa/xoá, `UPDATE`/`DELETE` của chủ bảng không chạm dòng nào (0 dòng, không báo lỗi), nên trigger không có dịp chạy. Chủ bảng có thể tắt RLS; khi đó trigger chặn (`42501`). Test kiểm cả hai.
- Gắn `request` vào container làm auth manager thay bộ đọc người dùng của request: trong test phải gắn trước rồi mới đặt bộ đọc.
- JSONB tự sắp lại thứ tự khoá: so sánh không theo thứ tự.

### Chưa kiểm chứng

- ~~CI (số test phải là 819)~~: đã xanh ở bd664fc, 819 test.
- Thời hạn lưu giữ và chia bảng theo tháng: P7.

## Bước 12.2 - Ghi audit cho các thao tác nhạy cảm

### Thay đổi

| Hành động | Nơi ghi | Tài nguyên | Giá trị |
| :-- | :-- | :-- | :-- |
| `role.created` | `ManageRoles::create` (trong transaction có khoá tư vấn) | role | mới: `name`, `code` |
| `role.renamed` | `ManageRoles::rename` (nay trong transaction) | role | cũ/mới: `name` |
| `role.permissions_replaced` | `ManageRoles::replacePermissions` | role | cũ/mới: `permissions` (mã => scope, theo thứ tự mã) |
| `role.deleted` | `ManageRoles::delete` | role | cũ: `name`, `code` |
| `member.roles_replaced` | `AssignRoles::replace` | user | cũ/mới: `roles` (mã role, theo thứ tự) |
| `integration_token.created` / `.revoked` | `IssueIntegrationToken`, `ManageIntegrationTokens::revoke` (nay trong transaction) | personal_access_token | mới: `name`, `abilities`, `expires_at`; cũ: `name` |
| `device_token.created` / `.revoked` | `IssueMobileToken`, `ManageTokens::revoke` (nay trong transaction) | personal_access_token | `user_id`, `name` (thiết bị); không có tenant |
| `auth.lockout` | `LoginThrottle::hit`, một lần khi chạm giới hạn | — | `email` + `limit: per_account_and_ip`, hoặc chỉ `limit: per_ip`; không có tenant, không có người làm |

- Ghi trong cùng transaction với thao tác: thao tác lỗi (409, 403, 422) không để lại bản ghi. Không bao giờ ghi bí mật của token (test tìm chuỗi bí mật trong `new_values`).
- `tests/Auth/AuditTrailTest.php` (7 test): vòng đời role, gán role, thao tác bị từ chối không ghi gì, token tích hợp, token thiết bị, khoá đăng nhập theo cặp (email, IP) và theo IP.

### Kiểm tra (cục bộ)

`composer lint` sạch; `pest` **826 test, 3902 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 819).

### Làm hỏng có chủ đích (15 phép; 14 bị bắt, 1 tương đương)

Bỏ từng lệnh ghi (role tạo, đổi tên, đổi quyền, xoá; gán role; token tích hợp cấp, thu hồi; token thiết bị cấp, thu hồi; khoá theo cặp; khoá theo IP); lấy "trước" sau khi đã đổi quyền; đảo trước/sau của gán role; ghi `role.created` trước khi kiểm mã trùng.

- **Tương đương:** ghi khoá đăng nhập ở mọi lần thử từ giới hạn trở đi (`>=` thay `===`): lần thử bị từ chối dừng ở `ensureNotLimited()` trước khi tới `hit()`, nên bộ đếm không bao giờ vượt giới hạn.
- Phép "bỏ ghi khoá theo IP" chỉ bị bắt sau khi thêm test khoá theo IP (30 email khác nhau từ một địa chỉ).

### Quyết định nhỏ khi làm

- Khoá theo cặp ghi `email` (để biết tài khoản nào bị dò); khoá theo IP không ghi email nào. Bộ đếm của `LoginThrottle` vẫn chỉ giữ băm, không giữ email.
- Sự kiện không thuộc tenant (token thiết bị, khoá đăng nhập) không đọc được qua `GET /audit-logs` của tenant nào (chính sách đọc của 12.1); xem được qua kết nối super-admin.

### Chưa kiểm chứng

- CI (số test phải là 826).
- Đọc dữ liệu Confidential, impersonation, tạo tenant: Phase 2, P5-07, bước 12.4.

## Bước 12.3 - `GET /audit-logs`

### Thay đổi

- `GET /api/v1/audit-logs` (module Audit: `AuditLog` model chỉ đọc có `BelongsToTenant`, `AuditLogResource`, `AuditLogController`, `routes.php`; middleware `auth:sanctum`, `human`, `tenant`, `permission:audit.view`). Quyền `audit.view` đã có trong danh mục (bật/tắt, nên scope khác `TENANT` bị từ chối 422 khi gán).
- Chỉ trả dòng của tenant hiện tại (model + RLS); dòng không thuộc tenant (token thiết bị, khoá đăng nhập) không ai thấy qua API. Đọc nhật ký không ghi nhật ký.
- Lọc: `filter[action]`, `filter[actor_id]` (UUID, kiểm trước để không gây lỗi 500 của PostgreSQL), `filter[resource_type]`, `filter[resource_id]`, `from` / `to` (cả hai đầu được tính; `to` chỉ có ngày nghĩa là hết ngày đó; `to` không được trước `from`). Sắp xếp `created_at` (mặc định `-created_at`, đồng hạng theo `id`), `page`, `per_page` (mặc định 20, tối đa 100).
- Trả đủ: `id, action, actor_id, resource_type, resource_id, old_values, new_values, ip_address, user_agent, created_at`; người làm chỉ có `actor_id` (module Audit không phụ thuộc Identity; client tra tên qua danh sách thành viên). `ip_address`, `user_agent` trả cho mọi người có `audit.view` vì phục vụ điều tra.
- `tests/Auth/AuditLogListTest.php` (16 test): quyền (đủ quyền, thành viên thường 403, không đăng nhập 401, token tích hợp có `*` vẫn 403); chỉ tenant này; từng bộ lọc và tổ hợp; lọc thời gian hai đầu; thứ tự, phân trang không chồng lấn kể cả khi đồng thời điểm; 422 cho giá trị sai; `per_page` chặn ở 100; số truy vấn không đổi khi log lớn lên; đọc không ghi; chuỗi bí mật của token không có trong phản hồi; model tự thu hẹp theo tenant.

### Kiểm tra (cục bộ)

`composer lint` sạch; `pest` **842 test, 4005 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 826).

### Làm hỏng có chủ đích (14 phép; 12 bị bắt ngay, 1 bắt sau khi thêm test, 1 tương đương)

Bỏ `permission:audit.view`; bỏ lọc `actor_id`, `from`; `from`/`to` loại trừ đầu mút; `to` chỉ ngày hiểu là đầu ngày; bỏ kiểm UUID; cho `to` trước `from`; thứ tự mặc định tăng dần; mở rộng danh sách sắp xếp; ẩn `new_values`, `ip_address`; bỏ `BelongsToTenant` khỏi model.

- **Bắt sau khi thêm test:** bỏ `BelongsToTenant` (RLS vẫn giữ tenant nên test hành vi không thấy khác): thêm test kiểm câu truy vấn của model có điều kiện tenant.
- **Tương đương:** bỏ middleware `human`: `RequirePermission` đã từ chối người gọi không phải người (403), nên kết quả không đổi. Giữ lại cho nhất quán với `/employees` và vì `/admin/*` bắt buộc.

### Chưa kiểm chứng

- ~~CI (số test phải khớp máy local)~~: đã xanh ở a0657d0, 842 test.

## Bước 12.4a - Super-admin, `GET /admin/tenants`

### Thay đổi

- Migration `2026_11_12_000002_create_platform_admins_table` (và `docs/database/schema_core_identity.sql`): `platform_admins (user_id PK, created_at)`, xoá theo tài khoản (`ON DELETE CASCADE`); không có RLS (như `tenants`, `users`). `REVOKE INSERT, UPDATE, DELETE, TRUNCATE` khỏi `nexus_app`: request của ứng dụng chỉ đọc được bảng, nên request bị chiếm quyền cũng không tự phong mình làm quản trị.
- `php artisan platform-admin:grant {email}` / `platform-admin:revoke {email}` (module Tenant, `Presentation/Console`): chạy bằng vai trò super-admin qua `Tenant/Infrastructure/Admin/PlatformAdmins`, mỗi thay đổi ghi audit (`platform_admin.granted`/`.revoked`, không tenant, trong cùng transaction). Chỉ nhận tài khoản có sẵn và `ACTIVE`; email không phân biệt hoa thường; lặp lại không ghi thêm. Tra tài khoản qua contract mới `Shared\Contracts\UserDirectory` (Identity cài đặt), Tenant không đọc bảng của Identity.
- Middleware `platform.admin` (`RequirePlatformAdmin`): ngoài quản trị viên (kể cả owner của workspace và token tích hợp có `*`) đều nhận **404**, không phải 403; chưa đăng nhập 401. Route `/admin/*` chạy qua `auth:sanctum`, `platform.admin`, `human`, không qua `tenant`.
- `GET /api/v1/admin/tenants` (`AdminTenantQuery` đọc bằng `pgsql_admin`): `id, name, slug, status, plan_code, member_count` (thành viên chưa xoá), `created_at`; lọc `filter[status]`, `filter[plan_code]`; sắp xếp `name`, `slug`, `created_at` (mặc định `-created_at`); phân trang.
- Luật kiến trúc `tests/Architecture/AdminConnectionRulesTest.php`: `pgsql_admin` và `DB_ADMIN_` chỉ được nêu trong `app/Modules/Tenant/Infrastructure/Admin/` (và `config/`), không có trong `routes/`.
- `tests/Auth/PlatformAdminTest.php` (10 test) và `AdminConnectionRulesTest` (2 test).

### Kiểm tra (cục bộ)

`composer lint` sạch; `pest` **854 test, 4068 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 842).

### Làm hỏng có chủ đích (21 phép; 18 bị bắt ngay, 3 bắt sau khi bổ sung test)

Middleware cho mọi người qua, bỏ kiểm quản trị, cho token tích hợp qua, trả 403; route thiếu `platform.admin` hoặc `human`; đếm cả thành viên đã xoá; thứ tự mặc định tăng dần; bỏ lọc `plan_code`; mở rộng danh sách sắp xếp; danh sách đọc bằng kết nối thường; thiếu audit khi grant, revoke; audit mỗi lần grant dù đã là quản trị; grant không ghi; revoke không xoá; grant nhận tài khoản không ACTIVE; không hạ chữ thường email; ứng dụng được ghi bảng; bỏ `ON DELETE CASCADE`; nêu `pgsql_admin` ngoài lớp admin.

- **Bắt sau khi bổ sung test:** thứ tự mặc định, lọc `plan_code`, mở rộng danh sách sắp xếp (trước đó test chỉ dùng `status` và `created_at` gần nhau).
- Phép "route thiếu `human`" chỉ bị bắt nhờ test duyệt route: `platform.admin` đã chặn người không phải người, nên `human` là lớp phòng thủ thêm (giữ theo yêu cầu của user).

### Quyết định nhỏ khi làm

- Lệnh artisan chạy ngoài request nên bản ghi audit không có người làm; địa chỉ IP ghi là của tiến trình dòng lệnh, không có ý nghĩa.
- Lệnh `revoke` chưa chặn việc gỡ quản trị viên cuối cùng: có thể thêm lại bằng `grant`.

### Chưa kiểm chứng

- ~~CI (số test phải là 854)~~: đã xanh ở d65e0ff, 854 test.
- ~~`POST /admin/tenants` và luồng owner đặt mật khẩu~~: bước 12.4b, bên dưới.

## Bước 12.4b - `POST /admin/tenants`, mời owner, đăng nhập end-to-end

### Thay đổi

- `POST /api/v1/admin/tenants` {`name`, `slug`, `owner_email`, `owner_name`} (cùng nhóm route `/admin`, chỉ quản trị viên, 404 cho người khác). Use case `Tenant\Application\Tenants\CreateTenant`: một transaction trong `TenantContext::run(<tenant mới>)` bằng vai trò ứng dụng (`nexus_app`), gồm: tenant, role hệ thống (Owner, Admin, Member), tài khoản owner (có sẵn hoặc mới), `tenant_users` (`ACTIVE`, `is_owner = true`) và bản ghi audit `tenant.created` (thuộc tenant mới, người làm là quản trị viên). Lỗi ở bất kỳ bước nào thì không còn gì lại.
- **Owner chỉ là cờ `is_owner`**, không có dòng nào trong `user_roles` (đúng quyết định của P1-10).
- **Owner mới:** tài khoản `ACTIVE` với mật khẩu ngẫu nhiên 64 ký tự hex không ai biết (chưa đăng nhập được); mail mời có link đặt mật khẩu, hạn **72 giờ** (`auth.password_reset.owner_invitation_hours`, biến môi trường `OWNER_INVITATION_HOURS`), dùng chung kho token và endpoint `POST /auth/reset-password` của luồng quên mật khẩu (hạn thường vẫn 30 phút). **Owner có sẵn:** chỉ gắn quyền owner và gửi mail thông báo, không kèm link, không đổi mật khẩu. Tài khoản có sẵn nhưng không `ACTIVE`: 422 `owner_not_active`.
- Mail gửi **sau khi transaction đã commit** (và sau phản hồi, bằng `defer`): tạo lỗi thì không có mail và không có token.
- Slug: 3 đến 40 ký tự, chữ thường, số và dấu gạch ngang đơn, không ở hai đầu (`ReservedSlugs::PATTERN`); danh sách dành riêng (`admin, api, app, assets, auth, billing, blog, cdn, dashboard, docs, health, help, internal, login, mail, nexus, platform, register, root, signup, smtp, static, status, support, system, test, webhooks, www`) bị 422; trùng slug 409 `slug_taken`. Tên và tên owner không chứa ký tự điều khiển (chúng vào tiêu đề và nội dung mail).
- Ranh giới module: Tenant gọi sang Identity và Authorization chỉ qua `Shared\Contracts\UserDirectory` (thêm `register`), `OwnerInvitations` (mới, Identity cài đặt: token + mail) và `RoleProvisioner` (mới, Authorization cài đặt). `PasswordResetTokens::issue` nhận thêm thời hạn tuỳ chọn.
- `tests/Auth/CreateTenantTest.php` (33 test kể cả tập dữ liệu): luồng end-to-end qua HTTP thật (tạo, lấy token từ mail, đặt mật khẩu, đăng nhập, gọi `/roles` và `/audit-logs` của tenant mới với `X-Tenant-ID`), owner có sẵn, tài khoản không `ACTIVE`, slug trùng, mười sáu slug hợp lệ/không hợp lệ, thân yêu cầu sai, lỗi giữa chừng không để lại gì và không có mail, hạn 72 giờ (24 giờ được, ngay trước 72 giờ được, sau 72 giờ không), người không phải quản trị 404 và không tạo gì, header tenant bị bỏ qua.

### Kiểm tra (cục bộ)

`composer lint` sạch; `pest` **887 test, 4292 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 854).

### Làm hỏng có chủ đích (25 phép; 24 bị bắt ngay, 1 bắt sau khi bổ sung test)

Bỏ kiểm trùng slug; bỏ tạo role; cờ owner tắt; membership không `ACTIVE`; nhận tài khoản không `ACTIVE`; luôn tạo tài khoản mới; bỏ audit; mail mời thay cho thông báo và ngược lại; bỏ `TenantContext::run`; danh sách dành riêng rỗng hoặc thiếu `www`; slug cho phép `--`, dài 41 ký tự, ngắn 2 ký tự; tên cho phép ký tự điều khiển; bỏ kiểm email; thiếu route; email không hạ chữ thường; tài khoản mới `INACTIVE`; mật khẩu đoán được; hạn mời bị bỏ qua hoặc cố định 24 giờ; tham số hạn của token bị bỏ qua.

- **Bắt sau khi bổ sung test:** ghi `owner_is_new` luôn là `true` trong audit (test cho owner có sẵn chưa kiểm bản ghi audit).

### Quyết định nhỏ khi làm

- Hai yêu cầu đồng thời tạo cùng một slug: kiểm trùng trước giao dịch không chặn được, ràng buộc `UNIQUE` của bảng chặn (một yêu cầu thành công, một lỗi 500 thay vì 409). Chưa xử lý riêng vì cần quản trị viên cùng lúc tạo cùng slug; dữ liệu vẫn nhất quán.
- Link trong mail mời dùng đúng đường dẫn đặt lại mật khẩu của giao diện (`/reset-password?token=...&email=...`); màn hình đó thuộc P1-15 và chưa có.
- Hạn mời không có trần trong tiện ích: chỉ cấu hình bằng biến môi trường.

### Chưa kiểm chứng

- ~~CI (số test phải là 887)~~: đã xanh ở 18fa1c3, 887 test. P1-12 đạt "Xong" (tạo tenant end-to-end bằng API và owner đăng nhập được).
