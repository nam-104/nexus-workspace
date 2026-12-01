# Phase 1 - Core (17 task)

Mục tiêu: nền tảng chạy được từ đầu đến cuối: môi trường, CSDL có RLS, tenant kernel, đăng nhập (web, mobile, token tích hợp), RBAC, Data Scope, tạo tenant, và giao diện lõi. Quy tắc chung xem [00-nguyen-tac-va-kiem-thu.md](00-nguyen-tac-va-kiem-thu.md).

Trạng thái hiện tại: đã có `schema_core_identity.sql`, migration, `IdentifyTenant`, `TenantScope`, `BelongsToTenant`, `TenantContextNotFoundException` (đều **chưa từng chạy thử**); máy chưa có PHP.

## Thứ tự và song song

```text
P1-00 ─┬─ P1-01 ─┬─ P1-03 ── P1-04 ── P1-05 ─┬─ P1-06
       │         │                           ├─ P1-07 ── P1-08 ─┬─ P1-09
       └─ P1-02 ─┘                           │                  ├─ P1-10 ─┬─ P1-11
                                             │                  │         └─ P1-12
                 P1-13 (sau P1-01, song song)│                  │
                       └──────────── P1-14 ──┴──────────────────┴─ P1-15 ── P1-16
```

---

### P1-00 · Chuẩn bị môi trường — `Chưa làm`
- **Phụ thuộc:** không.
- **Việc làm:**
  1. Cài PHP (bản mới nhất Laravel mới nhất hỗ trợ), Composer, Node LTS; kiểm tra Docker. Ghi phiên bản thực tế vào README.
  2. Viết `docker-compose.yml`: postgres, pgbouncer (transaction mode), redis, mailpit.
  3. Viết README: cách dựng, chạy, dừng môi trường.
- **Kiểm tra task:** `php -v`, `composer -V`, `node -v`, `docker compose ps` đều chạy; kết nối được postgres trực tiếp và qua pgbouncer; redis `PING` trả `PONG`; mailpit mở được.
- **Kiểm tra chéo:** không có (task đầu tiên).
- **Xong khi:** một lệnh dựng được môi trường từ máy sạch; README đủ bước; phiên bản các thành phần đã được ghi lại.

### P1-01 · Khởi tạo Laravel, công cụ chất lượng, CI — `Xong`

> **Ghi nhận khi thực hiện (31/10/2026):** Laravel 13.39, Pest 5.3, Larastan 3.13 (mức 8), Deptrac 4.7 (gói `deptrac/deptrac`; `qossmic/deptrac` 2.x đã cũ, không chạy ổn trên PHP 8.5), Infection 0.35, Scribe 5.11.
> - `skip_violations` cho `IdentifyTenant` **không cần**: nó đọc bảng bằng `DB::table`, Deptrac không thấy (không có phụ thuộc class). Vi phạm được canh bằng test `tests/Architecture/ModuleBoundariesTest.php` với danh sách ngoại lệ có ghi chú, gỡ ở P1-05.
> - Độ phủ `app/Shared` **chưa chặn `--min=90` ở CI**: `IdentifyTenant` chưa có test (cần CSDL, làm ở P1-05). `composer coverage` hiện chỉ báo cáo; P1-05 bật `--min=90`.
> - Các script `test:db|rls|tenant|sec|auth|rbac|scope|contract` từng dùng `--do-not-fail-on-empty-test-suite` vì nhóm còn rỗng; **P1-16 (16.1, 25/11/2026) đã bỏ cờ này**, mỗi nhóm có test và `PhpunitConfigTest` canh.
> - PCOV chưa cài trên máy dev (Windows), độ phủ đo ở CI (Linux).
> - CI đã chạy thật và xanh, gồm bước `composer audit --locked` (thêm sau lần chạy đầu). Bằng chứng: [docs/evidence/P1-01/index.md](../evidence/P1-01/index.md).
- **Phụ thuộc:** P1-00.
- **Việc làm:**
  1. Tạo dự án Laravel **trong `backend/`**, giữ nguyên `backend/app/Shared/MultiTenancy/...`, `backend/database/migrations/...`, `docs/` đã có (repo gồm `backend/`, `frontend/`, `docs/`, `docker/` theo [architecture-blueprint.md](../architecture/architecture-blueprint.md)).
  2. Dựng khung module: thư mục `app/Modules/<Module>/` cho Identity, Tenant, Authorization (các module khác tạo khi tới phase), mỗi module có `Contracts/`, `Events/`, `Infrastructure/Providers/ModuleServiceProvider`, `Presentation/Http/routes.php`; nạp provider và route tự động.
  3. Cấu hình Pest, Pint, Larastan, Infection; **Deptrac (`deptrac.yaml`) và Pest Architecture tests** (`tests/Architecture`) cho các rule mục 10 của blueprint (module chỉ dùng Contracts/Events của nhau, `Shared` không phụ thuộc module, không vòng, Controller mỏng, Model tenant dùng `BelongsToTenant`, cấm `Base*`, cấm `$guarded = []`, `tenant_id` không nằm trong `$fillable`, không có class `Helper`/`CommonService`/`Utils` chứa chung, Helper tĩnh không dùng facade/DB/cache; quy tắc ở [shared-foundation.md](../architecture/shared-foundation.md)). Ghi `skip_violations` tạm cho `IdentifyTenant` đọc `DB::table` (vi phạm đã biết, gỡ ở P1-05); comment trong `deptrac.yaml` ghi rõ task và lý do.
  4. Script composer: `test:smoke`, `test:arch`, `test:db`, `test:rls`, `test:tenant`, `test:sec`, `test:auth`, `test:rbac`, `test:scope`, `test:contract`, `test:all`, `lint`.
  5. Quy ước API theo [performance-guidelines.md](../architecture/performance-guidelines.md): tiền tố `/api/v1`, định dạng lỗi thống nhất, danh sách `{ "data": [], "meta": {...} }`, `per_page` mặc định 20 và tối đa 100, lọc/sắp xếp qua whitelist (cột lạ trả 422), chỉ trả dữ liệu qua API Resource; chỉ chốt quy ước ở bước này; mã helper phân trang và whitelist (`Shared/Database/Query`) viết ở P1-10, khi có endpoint danh sách đầu tiên; tài liệu OpenAPI (Scribe hoặc tương đương); quy ước lỗi nghiệp vụ (exception nghiệp vụ có mã lỗi, ánh xạ sang 422/409/403).
  6. `.env.example`; GitHub Actions (job backend với PostgreSQL, job frontend).
- **Kiểm tra task:** `composer lint` và `composer test:smoke` chạy được local và CI; CI xanh trên dự án gần trống; namespace `App\Shared\...` và `App\Modules\...` nạp được (autoload không lỗi); `composer test:arch` pass, và **fail khi cố ý vi phạm** (module A import Model của module B, `Shared` import module, Controller gọi `DB::`).
- **Kiểm tra chéo:** các file đã có (`IdentifyTenant`, `TenantScope`, `BelongsToTenant`) qua được Larastan, Pint và Deptrac; chưa có file nào bị bỏ sót hoặc đặt sai thư mục; `IdentifyTenant` đang đọc bảng bằng `DB::table` là vi phạm đã biết, ghi nhận để sửa ở P1-05.
- **Xong khi:** CI xanh; cấu trúc thư mục khớp blueprint; Deptrac và arch test có rule và chạy được.

### P1-02 · Provisioning role và quyền CSDL — `Xong`

> **Ghi nhận khi thực hiện (31/10/2026):** thêm role thứ tư `pgbouncer_auth` để PgBouncer tra mật khẩu bằng `auth_query` (trước đó PgBouncer dùng thẳng tài khoản superuser); superuser không còn đăng nhập được qua PgBouncer. Thêm kết nối `pgsql_pooled` (role app qua PgBouncer) để test pool. Mật khẩu đi qua stdin, sinh bởi `scripts/ensure-env.ps1`. CI được cập nhật (provision, service PgBouncer, `NEXUS_REQUIRE_POOL=1`). Bằng chứng và các lỗi tìm ra khi làm: [docs/evidence/P1-02/index.md](../evidence/P1-02/index.md). CI xanh ở commit `f07cdac`.
- **Phụ thuộc:** P1-00.
- **Việc làm:**
  1. Script tạo 3 role: `nexus_owner` (chạy migration), `nexus_app` (ứng dụng, không owner, không superuser, không `BYPASSRLS`), `nexus_rls_bypass` (`BYPASSRLS`, dùng cho super-admin và sở hữu `list_user_tenants`).
  2. Cấp quyền tối thiểu cho `nexus_app` (`SELECT/INSERT/UPDATE/DELETE` trên bảng, `USAGE` trên sequence nếu có, `EXECUTE` trên hàm cần thiết).
  3. **Cấp membership:** `GRANT nexus_rls_bypass TO nexus_owner` để `nexus_owner` có thể thực hiện `ALTER FUNCTION ... OWNER TO nexus_rls_bypass` khi chạy migration (P1-03). Đảm bảo `nexus_rls_bypass` (chủ sở hữu mới của hàm) có `CREATE` trên schema `public`: PostgreSQL đòi cả hai điều kiện (người chạy `SET ROLE` được sang role mới, và role mới có `CREATE` trên schema chứa hàm). Thiếu một trong hai thì bước gán owner trong migration báo lỗi permission.
  4. Cấu hình 3 kết nối Laravel tương ứng (`pgsql` cho app, `pgsql_migrate` dùng `nexus_owner`, `pgsql_admin` dùng `nexus_rls_bypass`).
  5. Viết test canh gác: fail nếu kết nối test là superuser, owner hoặc có `BYPASSRLS`.
- **Kiểm tra task:** script chạy lặp lại nhiều lần không lỗi (idempotent); `nexus_app` không `DROP`/`ALTER` được bảng, không tắt được RLS; test canh gác pass với `nexus_app` và **fail** khi cố ý đổi sang `nexus_owner`; `nexus_owner` thực hiện được `ALTER FUNCTION list_user_tenants OWNER TO nexus_rls_bypass` sau khi script chạy.
- **Kiểm tra chéo:** kết nối qua PgBouncer vẫn dùng đúng 3 role; `composer test:smoke` vẫn xanh.
- **Xong khi:** hai nhóm kết nối app và admin tách bạch; `nexus_owner` có thể gán owner hàm cho `nexus_rls_bypass`; có tài liệu cách provisioning cho môi trường mới.

### P1-03 · Migration, constraint, RLS (kèm test CSDL) — `Xong`

> **Ghi nhận khi thực hiện (31/10/2026):** migration chạy được ngay lần đầu trên PostgreSQL 18. Test CSDL nằm ở `backend/tests/Schema/` (lớp `SchemaTestCase`, mỗi test bắt đầu bằng `migrate:fresh` qua `nexus_owner`). Test catalog phát hiện thêm index khoá ngoại ngoài danh sách kế hoạch (`role_permissions(permission_id)`); test đối chiếu phát hiện lệch kiểu và default cột thời gian giữa migration và file SQL (đã thống nhất `timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP`). Đã làm hỏng có chủ đích 4 lần và test bắt được cả 4. Bằng chứng: [docs/evidence/P1-03/index.md](../evidence/P1-03/index.md). CI xanh ở commit `d369c15`.
- **Phụ thuộc:** P1-01, P1-02.
- **Việc làm:**
  1. Chạy migration hiện có bằng `nexus_owner`; sửa lỗi phát sinh khi chạy thật lần đầu.
  2. Thêm `CHECK` cho các cột trạng thái và `data_scope` vào migration (hiện chỉ có trong SQL).
  3. Gán owner cho `list_user_tenants` là `nexus_rls_bypass`, `GRANT EXECUTE` cho `nexus_app` (qua script ở P1-02).
  4. Thêm index cho **mọi cột tham chiếu khoá ngoại** (PostgreSQL không tự tạo): ví dụ `departments (tenant_id, parent_id)`, `employees (tenant_id, department_id)`, `employees (user_id)`, `tenant_users (tenant_id, employee_id)`, `user_roles (tenant_id, role_id)`, `user_roles (user_id)`; cập nhật cả SQL tham chiếu.
  5. Viết bộ test CSDL (thẻ `db`, `rls`), gồm test truy vấn catalog: mọi FK đều có index dẫn đầu bằng cột tham chiếu (test sẽ tự bắt FK thêm ở các phase sau).
- **Kiểm tra task:**
  - `migrate:fresh` và `rollback` sạch, chạy lại nhiều lần.
  - Cả 5 composite FK từ chối tham chiếu sang tenant khác.
  - Partial unique: xoá mềm rồi tạo lại cùng mã được; hai bản ghi sống cùng mã bị chặn.
  - `CHECK` từ chối giá trị trạng thái lạ.
  - RLS: không set context thì trả rỗng; set tenant A không thấy B; `INSERT`/`UPDATE` sang tenant khác bị chặn; `FORCE` có hiệu lực với owner.
  - `list_user_tenants`: đúng tenant của user, bỏ membership xoá mềm và `SUSPENDED`; `nexus_app` gọi được, role khác không.
  - Test so khớp cấu trúc: dump schema từ migration so với `docs/database/schema_core_identity.sql`.
- **Kiểm tra chéo:** quyền của `nexus_app` (P1-02) đủ để chạy các test này; test canh gác vẫn xanh.
- **Xong khi:** toàn bộ thẻ `db` và `rls` xanh trên PostgreSQL thật; migration và SQL tham chiếu không lệch.

### P1-04 · Model, factory, trait — `Xong`

> **Ghi nhận khi thực hiện (31/10/2026):** 7 model đúng module (cần dựng thêm khung module Organization và HRM), 7 factory ở `database/factories/`, `DemoDataSeeder`, và thành phần dùng chung `Shared/MultiTenancy/TenantContext` (vòng lặp đặt tenant trong transaction, có test). **UUID chốt là UUIDv7 ở cả hai phía** (xem [shared-foundation.md](../architecture/shared-foundation.md) mục 7; bỏ `uuid-ossp`, yêu cầu PostgreSQL ≥ 18). Quan hệ chéo module không khai báo (dùng cột `*_id` và contract về sau); pivot `role_permissions`, `user_roles` để P1-10. `config/auth.php` trỏ tới model `User` mới nên không còn phải bỏ qua lỗi PHPStan tạm. Làm hỏng có chủ đích 4 lần, test bắt được cả 4. Bằng chứng: [docs/evidence/P1-04/index.md](../evidence/P1-04/index.md). CI xanh (20c0f96).
- **Phụ thuộc:** P1-03.
- **Việc làm:**
  1. Model `Tenant`, `User`, `TenantUser`, `Employee`, `Department`, `Role`, `Permission` đặt đúng module theo bảng sở hữu ở blueprint: `User` ở Identity; `Tenant`, `TenantUser` ở Tenant; `Role`, `Permission` ở Authorization; `Department` ở Organization; `Employee` ở HRM. Model nằm ở `Infrastructure/Persistence/Models`, chỉ chứa quan hệ, scope, cast. Quan hệ chéo module (vd. `TenantUser` tới `Employee`) không khai báo bằng Model của module kia: dùng contract hoặc truy vấn qua Query của module sở hữu. Soft delete.
  2. Dùng `BelongsToTenant` cho các model có `tenant_id`.
  3. Factory và seeder dữ liệu test (nhiều tenant, nhiều phòng ban). **Seeder và factory phải set cả container lẫn PostgreSQL context cho từng tenant trước khi tạo bản ghi tenant-bound:** hook `creating` trong `BelongsToTenant` đòi context trong container, và `FORCE ROW LEVEL SECURITY` chặn `INSERT` khi chưa set `app.current_tenant_id` kể cả bằng role owner. Vòng lặp chuẩn, **bọc trong `DB::transaction()`** vì `set_config(..., true)` chỉ sống trong transaction (chạy `db:seed` ở chế độ autocommit thì thiết lập mất ngay sau câu lệnh và `INSERT` bị RLS chặn; test dùng `RefreshDatabase` đã nằm sẵn trong transaction nên không lộ lỗi này): `DB::transaction(fn () => { app()->instance(...); set_config(..., true); tạo dữ liệu; })` kèm `try/finally` để `app()->forgetInstance(...)`. Thêm một test chạy seeder **ngoài** transaction. Không dùng `withoutGlobalScopes()` một mình — không đủ. Kết nối `pgsql_admin` (`nexus_rls_bypass`) bỏ qua được RLS nhưng hook `creating` vẫn cần context trong container.
  4. Cho phép `User` đăng nhập (cột `password_hash` thay vì `password` mặc định của Laravel: cấu hình cho khớp).
  5. **Chốt cách sinh khoá chính UUID** (mục 7 của [shared-foundation.md](../architecture/shared-foundation.md)): UUID có thứ tự thời gian sinh ở ứng dụng thay cho `uuid_generate_v4()` ngẫu nhiên, hay giữ nguyên; ghi quyết định và, nếu đổi, cập nhật SQL tham chiếu và migration. Đo lại ở Gate P2 trên bộ dữ liệu lớn.
- **Kiểm tra task:** quan hệ trả đúng dữ liệu; `creating` tự gán tenant và ném `TenantContextNotFoundException` khi thiếu; `updating` cấm đổi `tenant_id`; `TenantScope` fail-closed; mass assignment không ghi đè `tenant_id`; `withoutGlobalScopes` kết hợp RLS vẫn không lộ dữ liệu.
- **Kiểm tra chéo:** thẻ `db` và `rls` (P1-03) vẫn xanh; factory sinh dữ liệu không vi phạm composite FK và `CHECK`; Deptrac không báo model module này import module khác.
- **Xong khi:** thẻ `tenant` xanh ở mức model; `app/Shared` phủ ≥ 90%; Larastan sạch; `test:arch` xanh (không import chéo nội bộ module).

### P1-05 · Tenant kernel (context, IdentifyTenant) — `Xong`
> **Ghi nhận khi thực hiện (31/10/2026):** `IdentifyTenant` viết lại: dùng `TenantContext::run` (một transaction bọc request, rollback khi phản hồi 5xx), `TenantResolver`/`MembershipVerifier` trong `Shared\Contracts` (module Tenant cài đặt, bind ở `ModuleServiceProvider`), không còn `DB::table`; 400 `tenant_not_identified` (một câu trả lời cho thiếu/sai/không tồn tại/không ACTIVE), 403 `not_a_member`, 401 từ middleware `auth`. Thêm `AssignRequestId` (header `X-Request-ID`, log có `request_id`, `tenant_id`), `config/tenancy.php` (`BASE_DOMAIN`), route `GET /api/v1/ping-tenant`, ưu tiên middleware để `IdentifyTenant` chạy **trước** `SubstituteBindings` (không thì route model binding chạy khi chưa có tenant), thư mục test `tests/Tenancy` (48 test). **Phát hiện qua PgBouncer:** PDO tự gửi `DEALLOCATE` cho prepared statement, PgBouncer không theo dõi nên lỗi và làm hỏng transaction (mất cả tenant context); kết nối `pgsql_pooled` dùng `ATTR_EMULATE_PREPARES`, biến `DB_EMULATE_PREPARES` cho môi trường có pooler. `composer coverage` = `--min=90` chỉ cho `app/Shared` (`phpunit.coverage.xml`), chưa đo được ở máy dev (không có PCOV), chờ CI. Bằng chứng: [docs/evidence/P1-05/index.md](../evidence/P1-05/index.md). CI xanh (a7f0be6): 170 test, độ phủ `app/Shared` 97,9% (`IdentifyTenant` 96,7%).
- **Phụ thuộc:** P1-04.
- **Việc làm:**
  1. `TenantContext` đã có từ P1-04 (`run()` đặt tenant cho container và PostgreSQL trong một transaction, có test); P1-05 dùng nó trong `IdentifyTenant` thay vì lặp lại logic.
  2. Nối `IdentifyTenant` vào nhóm route tenant, chạy sau xác thực; cấu hình base domain cho nhánh subdomain.
  3. Hoàn thiện luồng theo mục 2 của tài liệu nguyên tắc (membership mỗi request, tenant `ACTIVE`).
  4. Route mẫu `GET /api/v1/ping-tenant` để test middleware.
  5. **Gỡ vi phạm ranh giới:** `IdentifyTenant` thôi đọc `tenants`/`tenant_users` bằng `DB::table`; khai báo `TenantResolver` và `MembershipVerifier` trong `Shared\Contracts`, module Tenant cài đặt và bind trong `ModuleServiceProvider`.
- **Kiểm tra task:**
  - Header sai định dạng (cả chuỗi tấn công SQL) trả 400 mà không chạm DB.
  - Body hoặc query có `tenant_id` khác bị bỏ qua (hoặc 422), tenant vẫn lấy từ ngữ cảnh đã xác thực; resource của tenant khác trả 404 (quy ước ở [tenant-isolation.md](../security/tenant-isolation.md) mục 5).
  - Log của request có `tenant_id` và `request_id`, không chứa token hay mật khẩu.
  - Tenant không tồn tại hoặc `SUSPENDED` trả 400; user ngoài tenant 403; chưa đăng nhập 401.
  - Membership `SUSPENDED`/`INVITED`/xoá mềm đều 403.
  - Context không rò giữa hai request liên tiếp (cùng worker và qua PgBouncer).
  - Exception giữa request thì transaction rollback và container sạch.
- **Kiểm tra chéo:** `arch` xanh (`Shared` không còn phụ thuộc module); `db`, `rls`, `tenant` (mức model) xanh; `TenantScope` và `BelongsToTenant` hoạt động trong request thật; transaction bọc request không làm hỏng test dùng `RefreshDatabase`.
- **Xong khi:** thẻ `tenant` xanh kể cả qua PgBouncer; `IdentifyTenant` có test và `composer coverage` bật `--min=90` cho `app/Shared`; test `ModuleBoundariesTest` không còn ngoại lệ cho `IdentifyTenant`.

### P1-06 · Cache, queue, storage theo tenant — `Xong`
> **Ghi nhận khi thực hiện (31/10/2026):** làm theo 4 bước nhỏ, mỗi bước một commit và CI xanh: 06.1 cache (`TenantCache`/`GlobalCache`, Predis, Redis thật, khóa `t:{tenant}:v{n}:{key}`, xóa theo phiên bản, mọi mục có TTL), 06.2 storage (`TenantStorage`/`GlobalStorage`, `tenants/{tenant}/...`, chặn traversal và link, thư mục tạm riêng), 06.3 queue (hook ghi `tenant_id` vào payload, `TenantAwareCallQueuedHandler` khôi phục tenant cho job và `failed()`, `after_commit`, test cả tiến trình `queue:work` thật), 06.4 `TenantRunner` + `TenantLister` + trait `RunsForEachTenant`. CI cuối (be22dbb): 285 test, độ phủ `app/Shared` 97,3%; nhóm `tenant` 191 test, `sec` 170, `redis` 51. Bằng chứng: [docs/evidence/P1-06/index.md](../evidence/P1-06/index.md). Còn mở có chủ đích: nơi lưu job thất bại (`failed_jobs`) và chuyển `QUEUE_CONNECTION` mặc định sang Redis, ở [backlog.md](backlog.md).
- **Phụ thuộc:** P1-05.
- **Việc làm:**
  1. Tiền tố `t:{tenant_id}:` cho cache và đường dẫn storage.
  2. Queue job mang `tenant_id` và khôi phục context (container và PostgreSQL) trước khi chạy; thiếu `tenant_id` thì fail rõ ràng.
  3. Trait/middleware job dùng chung cho mọi job tenant.
  4. Command/scheduler lặp qua từng tenant, set context tường minh.
- **Kiểm tra task:** cache và file của tenant A không đọc được từ B; job chạy với đúng tenant; job thiếu `tenant_id` fail; command lặp đúng từng tenant và không rò context giữa các lần lặp; worker xử lý hai job hai tenant liên tiếp không lẫn; **job thứ hai không có `tenant_id` phải fail, không thừa hưởng context của job trước** (worker dùng lại process); helper khoá cache theo tenant (`Shared/Infrastructure/Cache`) có test không lẫn tenant.
- **Kiểm tra chéo:** `tenant` (P1-05) xanh; `smoke` xanh; Redis/queue chạy được qua Docker Compose (P1-00).
- **Xong khi:** thẻ `tenant` bao phủ cả cache, queue, storage.

### P1-07 · Xác thực Web (Sanctum SPA) — `Xong`
- **Phụ thuộc:** P1-05.
- **Việc làm:**
  1. Sanctum SPA: đăng nhập, đăng xuất, CSRF cookie; cấu hình stateful domains, CORS, cookie domain.
  2. `GET /api/v1/me`.
  3. Giới hạn tần suất đăng nhập; quên và đặt lại mật khẩu (gửi mail qua mailpit khi dev); băm mật khẩu bằng **Argon2id** (cấu hình trong `config/hashing.php`); header bảo mật cơ bản (`X-Content-Type-Options`, `Referrer-Policy`, `X-Frame-Options`), CORS allowlist.
  4. Chặn tài khoản `BLOCKED`/`INACTIVE`.
- **Kiểm tra task:** đăng nhập đúng/sai; thiếu hoặc sai CSRF bị từ chối; cookie `HttpOnly` và `SameSite` đúng; đăng xuất huỷ phiên; rate limit trả 429; không lộ email có tồn tại hay không; không trả `password_hash`.
- **Kiểm tra chéo:** `IdentifyTenant` (P1-05) nhận đúng user từ phiên cookie; `tenant` xanh; `smoke` xanh.
- **Xong khi:** thẻ `auth` xanh cho luồng web; OpenAPI mô tả các endpoint mới.

### P1-08 · Xác thực Mobile và danh sách workspace — `Xong`
- **Phụ thuộc:** P1-07.
- **Việc làm:**
  1. Cấp token Bearer có hạn, tên thiết bị; liệt kê và thu hồi token theo thiết bị.
  2. `GET /api/v1/workspaces` dùng `list_user_tenants`.
  3. Cập nhật `IdentifyTenant` để chạy với cả cookie và Bearer.
- **Kiểm tra task:** một token user dùng được ở hai tenant bằng cách đổi `X-Tenant-ID`; gỡ user khỏi một tenant thì request kế tiếp với cùng token trả 403 ở tenant đó, tenant còn lại vẫn dùng được; token hết hạn hoặc thu hồi trả 401; token user dùng `X-Tenant-ID` của tenant không thuộc về trả 403; danh sách workspace không lộ tenant khác.
- **Kiểm tra chéo:** luồng web (P1-07) vẫn xanh; `rls` xanh với `list_user_tenants` dùng thật; `tenant` xanh.
- **Xong khi:** thẻ `auth` xanh cho web và mobile; hợp đồng OpenAPI khớp.

### P1-09 · Token tích hợp gắn tenant (External API) — `Xong`
- **Phụ thuộc:** P1-08.
- **Việc làm:**
  1. Migration thêm `tenant_id` (UUID, nullable, FK) vào `personal_access_tokens`; thêm vào RLS nếu cần.
  2. API cấp, xem, thu hồi token tích hợp (chỉ Owner/Admin), chọn `abilities`, hiện token một lần duy nhất.
  3. `IdentifyTenant` kiểm tra tenant của token khớp tenant được yêu cầu.
  4. Middleware kiểm tra `abilities` cho route.
- **Kiểm tra task:** token gắn tenant A dùng cho tenant B trả 403 (kể cả đổi header); `abilities` giới hạn chặn đúng thao tác; token hết hạn hoặc thu hồi trả 401; token không lộ lại sau lần tạo; chỉ Owner/Admin cấp được; migration có `down()`.
- **Kiểm tra chéo:** `db` (migration mới không làm hỏng schema đã có), `auth` web/mobile, `tenant`; đối chiếu bảng "client x xác thực x tenant" ở tài liệu nguyên tắc, mỗi dòng đều có test.
- **Xong khi:** cả 3 loại client đều có test đạt; tài liệu kiến trúc và OpenAPI đã cập nhật.

### P1-10 · RBAC — `Xong` (kế hoạch chi tiết: [p1-10-rbac-ke-hoach.md](p1-10-rbac-ke-hoach.md), đã duyệt)
- **Phụ thuộc:** P1-08.
- **Việc làm:**
  1. Seed danh sách permission toàn cục theo module, gồm permission riêng cho dữ liệu nhạy cảm (`employee.salary.view/update`, `employee.contract.view/update`, `employee.personal_data.view/update`) theo [security-policy.md](../security/security-policy.md) mục 2.
  2. Role hệ thống cho mỗi tenant (Owner, Admin, Member) tạo khi tạo tenant; `is_system` không xoá được.
  3. API role: CRUD, gán permission kèm `data_scope`, gán role cho user.
  4. Tích hợp Gate/Policy; middleware permission cho route.
  5. Cache quyền theo user và **số phiên bản quyền**, vô hiệu ngay khi đổi role/permission/membership (không cache membership dài hạn).
- **Kiểm tra task:** ma trận role x permission test theo bảng (mỗi ô một ca) trả 200/403 đúng; role tenant A không gán được cho user tenant B; không tự nâng quyền cho chính mình; không xoá role đang dùng (hoặc xử lý rõ); không gỡ Owner cuối cùng; đổi quyền xong gọi lại thì kết quả đổi ngay (cache quyền được vô hiệu); role thiếu `employee.salary.view` thì response **không có** trường lương.
- **Kiểm tra chéo:** `auth` (3 loại token đều đi qua permission); `rls` cho `roles`, `role_permissions`, `user_roles`; `tenant` xanh.
- **Xong khi:** thẻ `rbac` xanh; Infection cho lớp phân quyền ≥ 70%.

### P1-11 · DataScopeEvaluator — `Xong` (kế hoạch chi tiết: [p1-11-data-scope-ke-hoach.md](p1-11-data-scope-ke-hoach.md))
- **Phụ thuộc:** P1-10.
- **Việc làm:**
  1. Cài `OWN`, `DEPARTMENT` (gồm phòng ban con; **chốt dùng recursive CTE trên `parent_id`** vì schema đã có sẵn, cây phòng ban nông; chỉ chuyển sang closure table nếu `EXPLAIN` ở P2-12 cho thấy không đạt ngưỡng, và khi đó là một quyết định riêng có ghi lại), `TENANT`.
  2. Khai báo interface cho `TEAM` và `PARTICIPANT` để Phase 2 và 3 cắm vào; khi chưa có triển khai thì cấu hình scope đó trả lỗi rõ ràng chứ không âm thầm bỏ qua.
  3. Hợp nhiều role lấy scope rộng nhất; trả về ràng buộc truy vấn Eloquent.
  4. Áp dụng thử vào một endpoint danh sách phòng ban/nhân viên đọc-chỉ.
  5. Nối vào `SensitiveDataAccess` (P1-10 bước 10.6): trường nhạy cảm hiện cho người có quyền ở scope hẹp (`OWN`, `DEPARTMENT`) khi bản ghi nằm trong scope đó; tới lúc này scope hẹp luôn ẩn.
- **Kiểm tra task:** từng scope trên cây phòng ban nhiều tầng; hợp nhiều role; phân trang và `COUNT()` đúng; số query cố định (không N+1); `EXPLAIN` dùng index; không quyền thì rỗng; test thuộc tính so kết quả với cách tính ngây thơ trong bộ nhớ.
- **Kiểm tra chéo:** `rbac` (data_scope trong `role_permissions`), `rls`, `tenant`; kết quả khớp bảng ma trận Data Scope trong tài liệu kiến trúc.
- **Xong khi:** thẻ `scope` xanh; interface `TEAM`/`PARTICIPANT` có test hành vi "chưa hỗ trợ".

### P1-12 · Tạo tenant, super-admin tối thiểu, module Audit — `Xong` (kế hoạch chi tiết: [p1-12-tenant-admin-audit-ke-hoach.md](p1-12-tenant-admin-audit-ke-hoach.md))
- **Phụ thuộc:** P1-10.
- **Việc làm:**
  1. Luồng tạo tenant trong một transaction: tenant, owner, `tenant_users`, role hệ thống, permission mặc định.
  2. Route super-admin tách riêng, dùng kết nối `pgsql_admin`, không với tới được từ route tenant.
  3. **Module Audit** (module riêng): bảng `audit_logs` bất biến (cấm `UPDATE`/`DELETE`, kể cả bằng role app) gồm `actor_id`, `tenant_id`, `action`, `resource_type`, `resource_id`, `old_values`, `new_values`, `ip_address`, `user_agent`, `created_at`; interface `Shared\Contracts\AuditLogger`; ghi thao tác nhạy cảm (đăng nhập thất bại hàng loạt, đổi quyền, tạo/thu hồi token, tạo tenant, impersonation); che giá trị trường nhạy cảm; permission xem riêng; chính sách lưu giữ. Theo [security-policy.md](../security/security-policy.md) mục 7.
  4. Slug: kiểm tra trùng, danh sách slug dành riêng.
- **Kiểm tra task:** tạo tenant tạo đủ dữ liệu hoặc không gì cả khi lỗi giữa chừng; slug trùng/dành riêng bị từ chối; super-admin route trả 403/404 cho user thường; audit log không sửa/xoá được; mọi thao tác nhạy cảm đều có bản ghi.
- **Kiểm tra chéo:** `rbac` (role mặc định đủ quyền), `rls` (bảng audit log), `tenant` (kết nối admin không bị dùng nhầm trong request tenant), `auth` (owner đăng nhập được ngay sau khi tạo tenant).
- **Xong khi:** tạo tenant mới end-to-end bằng API và đăng nhập được bằng owner vừa tạo.

### P1-13 · Nền tảng giao diện — `Xong` (kế hoạch chi tiết: [p1-13-frontend-foundation-ke-hoach.md](p1-13-frontend-foundation-ke-hoach.md))
- **Phụ thuộc:** P1-01 (song song được với P1-02 đến P1-12).
- **Việc làm:**
  1. Khởi tạo `frontend/` (Vue 3, TypeScript strict, Vite, Tailwind, Pinia, Vue Router, Vue Query, `lucide-vue-next`) theo cấu trúc thư mục ở mục 8 của [ui-guidelines.md](../ui-ux/ui-guidelines.md).
  2. Design token trong `styles/tokens.css`, `theme.css` (màu thương hiệu, trạng thái, chữ Inter, khoảng cách, bo góc, kích thước layout); chế độ **sáng và tối bắt buộc**; viết `docs/ui-ux/design-system.md`.
  3. Component nền theo danh sách ở ui-guidelines: `BaseButton`, `BaseIconButton` (bắt buộc tooltip và `aria-label`), `BaseInput`, `BaseSelect`, `BaseDialog`, `BaseDrawer`, `BaseTooltip`, `BaseBadge`, `BaseDropdown`, `BaseTable`, `BasePagination`, `BaseAvatar`, `BaseStatus` (một trạng thái một màu), `BaseEmptyState`, `ConfirmDialog`, `LoadingOverlay`, `ToastContainer`, Skeleton, Tabs.
  4. Layout `AppLayout`, `AuthLayout`, `PlatformLayout`: topbar 64px (logo, chọn workspace, tìm kiếm, chuông, tài khoản), sidebar 256/72px (thu gọn nhớ trạng thái, menu lồng, ẩn mục theo permission và gói), breadcrumb và page header, drawer/bottom nav trên mobile.
  5. Composable `useAuth`, `useTenant`, `usePermission`, `useToast`; client API xử lý 401/403/429, gửi `X-Tenant-ID`, CSRF; i18n tiếng Việt.
  6. Cưỡng chế quy chuẩn bằng công cụ: ESLint (rule cấm `alert/confirm/prompt`, cấm import ngược từ module, `vuejs-accessibility`), Stylelint (cấm màu viết cứng ngoài `styles/`), `@intlify/eslint-plugin-vue-i18n` (rule `no-raw-text`: cấm chữ viết cứng trong template, khớp quy tắc 7 của ui-guidelines), test quét emoji trong `src/`, `vue-tsc --noEmit`; đưa vào CI.
  7. Trang xem trước component ("playground") để chụp ảnh; viết `docs/ui-ux/component-catalog.md` (props, slots, trạng thái, ảnh từng component).
- **Kiểm tra task:** Vitest cho mọi trạng thái component (mặc định, hover/focus, disabled, loading, lỗi); `BaseIconButton` thiếu `aria-label` thì lint/test fail; `ConfirmDialog` thay hoàn toàn `confirm()`; lint cố ý vi phạm (màu viết cứng, `alert`, import ngược) bị chặn; Playwright chụp playground và khung ứng dụng ở 4 khung, cả sáng và tối; sidebar mở/thu gọn/drawer; axe không lỗi nghiêm trọng; mình xem từng ảnh theo checklist mục 7 của tài liệu nguyên tắc.
- **Kiểm tra chéo:** CI frontend xanh (P1-01); client API khớp định dạng lỗi và phân trang đã chốt ở P1-01; `AGENTS.md` và `ui-guidelines.md` khớp với những gì thực sự được cưỡng chế (rule nào chưa cưỡng chế được thì ghi rõ).
- **Xong khi:** `docs/evidence/P1-13/` có đủ ảnh và báo cáo; khung ứng dụng đạt checklist; `design-system.md` và `component-catalog.md` đã có.

### P1-14 · Màn hình đăng nhập và workspace — `Xong` (kế hoạch chi tiết: [p1-14-auth-workspace-ke-hoach.md](p1-14-auth-workspace-ke-hoach.md))
- **Phụ thuộc:** P1-07, P1-08, P1-13.
- **Việc làm:** màn Đăng nhập (hiện/ẩn mật khẩu, quên mật khẩu), Chọn workspace (một tenant tự vào, nhiều tenant chọn, rỗng, tenant bị khoá), đổi workspace ngay trên header không cần đăng nhập lại, đăng xuất, trang tổng quan trống có hướng dẫn.
- **Kiểm tra task:**
  - Ảnh chụp đủ trạng thái và 4 khung cho từng màn (mặc định, lỗi sai mật khẩu, validation, đang gửi, khoá 429, một/nhiều/không có workspace).
  - E2E: đăng nhập, chọn, đổi workspace, đăng xuất; phiên hết hạn quay về đăng nhập rồi về đúng trang cũ; F5 giữ ngữ cảnh tenant; hai tab hai tenant không lẫn dữ liệu; bị gỡ khỏi workspace đang dùng thì hiện 403 và gợi ý đổi workspace.
  - Điều hướng bằng bàn phím; axe không lỗi nghiêm trọng.
- **Kiểm tra chéo:** E2E chạy trên backend thật (không mock) nên đồng thời kiểm lại `auth` và `tenant`; hợp đồng OpenAPI khớp với dữ liệu FE dùng.
- **Xong khi:** mình đã xem toàn bộ ảnh và đối chiếu checklist; `docs/evidence/P1-14/` đầy đủ.

### P1-15 · Màn hình vai trò, thành viên, cài đặt, token, trang lỗi — `Xong` (kế hoạch chi tiết: [p1-15-roles-members-settings-ke-hoach.md](p1-15-roles-members-settings-ke-hoach.md))
- **Phụ thuộc:** P1-09, P1-10, P1-12, P1-14.
- **Việc làm:** màn Vai trò và quyền (danh sách role, ma trận permission x data scope, gán role), Thành viên (danh sách, phân trang, tìm kiếm), Cài đặt workspace, Token tích hợp (tạo, hiện một lần, thu hồi), trang lỗi 403/404/500/mất mạng.
- **Kiểm tra task:** ảnh đủ trạng thái (nhiều dữ liệu, rỗng, 403, lỗi lưu, validation, tạo token hiển thị một lần) ở 4 khung; E2E cho từng thao tác chính; không hiện nút khi thiếu permission; Vitest cho logic ẩn/hiện theo quyền.
- **Kiểm tra chéo:** quyền hiển thị trên UI khớp quyền ở backend (thử từng role: Owner, Admin, Member); thao tác UI tạo/thu hồi token khớp test `auth` (P1-09); danh sách thành viên chỉ hiện tenant hiện tại.
- **Xong khi:** ảnh được xem và đạt checklist; không lỗi a11y nghiêm trọng; `docs/evidence/P1-15/` đầy đủ; viết `interaction-patterns.md`, `responsive-guidelines.md`, `accessibility.md` từ các mẫu đã dùng thật (search, filter, phân trang, xoá, thông báo).

### P1-16 · Gate Phase 1 — `Xong` (đóng 01/12/2026, tag `v0.1.0`; CI xanh run 46571034543, bằng chứng [docs/evidence/P1-16](../evidence/P1-16/index.md))
- **Phụ thuộc:** tất cả task trên.
- **Việc làm:** chạy toàn bộ test trên matrix trình duyệt (Chromium, Firefox, WebKit); Infection cho `app/Shared` và lớp phân quyền; **route sweep truy cập chéo tenant** (mọi route có tham số resource, mục tiêu 100% bị chặn, thẻ `sec`); đo đường cơ sở hiệu năng (k6, `EXPLAIN ANALYZE` trên bộ dữ liệu lớn chuẩn ở [performance-guidelines.md](../architecture/performance-guidelines.md), ghi số đo vào bằng chứng); kịch bản tấn công thủ công (giả mạo tenant, IDOR, SQL injection qua header, mass assignment, token chéo tenant, brute force); k6 tải cơ bản nhiều tenant song song; rà tài liệu (kiến trúc, schema, OpenAPI, README) khớp code; cập nhật `architecture_review.md` và bảng tiến độ.
- **Kiểm tra task:** MSI ≥ 70% ở phần đã nêu; không lẫn dữ liệu tenant dưới tải; mọi mục ở mục 6 của tài liệu nguyên tắc đạt cho mọi bảng, endpoint, màn hình của phase.
- **Kiểm tra chéo:** chạy `all` từ máy sạch (xoá volume, dựng lại, `migrate:fresh`, seed, test) để chắc chắn kết quả không phụ thuộc trạng thái cũ.
- **Xong khi:** báo cáo `docs/evidence/P1-16/` đầy đủ; **mỗi nhóm test (`smoke`, `arch`, `db`, `rls`, `tenant`, `sec`, `auth`, `rbac`, `scope`, `contract`) có ít nhất một test** (các script `test:*` đang cho phép nhóm rỗng); gắn tag `v0.1.0` (khi bạn cho phép).
