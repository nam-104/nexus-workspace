# Nexus Workspace - Architecture Review (viết 30/10/2026, rà lại 26/11/2026 ở Gate P1-16)

**Phạm vi:** Toàn bộ workspace: tài liệu kiến trúc, blueprint, kế hoạch phase, guidelines UI/UX, schema, migration, code backend và frontend.  
**Hiện trạng (26/11/2026):** Phase 1 đã làm xong P1-00 đến P1-15; P1-16 (Gate) đang đóng. Các mục 3 và 6 là ghi chép của lần review ngày 30/10, lúc chưa có mã; mỗi mục có dòng **Đã xong** kèm cách kiểm tra. Mục 7 là kết quả rà lại ở Gate. Mục 1 và 2 giữ để biết lịch sử.

---

## 1. Bức tranh tổng thể

Từ ngày 30/10 đến 26/11/2026 dự án đi từ thiết kế sang một nền tảng chạy được, có test.

| Thành phần | Trạng thái (18/12/2026) |
| :--- | :--- |
| Tài liệu kiến trúc, blueprint, kế hoạch phase, UI/UX guidelines | Đã viết; kế hoạch và tiến độ cập nhật theo từng task ([docs/plan/README.md](../plan/README.md)) |
| Schema CSDL và migration | Chạy được; `SchemaMatchesReferenceTest` giữ [schema_core_identity.sql](../database/schema_core_identity.sql) khớp migration |
| Backend (Laravel, 6 module: Identity, Tenant, Authorization, Organization, HRM, Audit) | Phase 1 xong (Gate đóng 01/12/2026, `v0.1.0`); Phase 2 xong P2-01 đến P2-11 (phòng ban, vị trí, nhân viên có cột mã hoá, team và scope `TEAM`, mời và chấp nhận, liên kết thành viên–nhân viên, nghỉ việc tự động, import/export CSV, đình chỉ); P2-12 (Gate) đang làm. Ranh giới module do Deptrac và test kiến trúc kiểm |
| Frontend (Vue 3) | Xong P1-13 đến P1-15 và P2-09 đến P2-11 (phòng ban và sơ đồ, nhân viên và team, thành viên và lời mời); có e2e Playwright (giả lập và backend thật), kiểm axe |
| Kiểm thử | Backend 1934 test (CI run 50216796100), Vitest 1435, e2e giả lập 842 đạt, e2e thật 727 đạt, Firefox 90, WebKit 89 |
| CI | Backend, frontend, e2e giả lập, e2e backend thật, Firefox, WebKit, Compose; các job Infection (phân quyền, `app/Shared`, nhân viên) chỉ chạy tay; lỗi Billing đã hết từ 01/12/2026 |

--- | :--- |
| Tài liệu kiến trúc (`nexus_workspace_architecture.md`) | Đã viết, nhất quán |
| Architecture Blueprint (`architecture-blueprint.md`) | Đã viết, chi tiết |
| Kế hoạch phase (`docs/plan/`) | Đã viết, 7 phase, 84 task |
| Quy tắc và chiến lược test (`00-nguyen-tac-va-kiem-thu.md`) | Đã viết |
| UI/UX Guidelines (`ui-guidelines.md`) | Đã viết |
| Database Schema (`schema_core_identity.sql`) | Đã viết, chưa chạy thử |
| Migration (`2026_10_30_000001_...php`) | Đã viết, chưa chạy thử — thiếu `CHECK` (xem mục 3.3) |
| Code PHP Shared (4 file `MultiTenancy/`) | Đã viết, chưa chạy thử |
| Laravel Skeleton, Module code, Test | Chưa có |

---

## 2. Các phát hiện đã được xử lý (khép lại)

Tất cả 11 phát hiện từ phiên review trước đã được ghi nhận và phản ánh trong code hiện tại.

| # | Phát hiện | Trạng thái |
| :-: | :--- | :-: |
| 1 | Composite PK `(tenant_id, id)` xung đột Eloquent | Đã sửa: `id UUID PRIMARY KEY` + `UNIQUE (tenant_id, id)` |
| 2 | `SET LOCAL` ngoài transaction + SQL Injection qua header | Đã sửa: `DB::transaction` + `set_config(?, true)` + validate UUID |
| 3 | Tin hoàn toàn `X-Tenant-ID` (Tenant Spoofing / IDOR) | Đã sửa: kiểm tra tenant `ACTIVE` + membership `ACTIVE` |
| 4 | Cột `domain_or_slug` không tồn tại trong schema | Đã sửa: đổi sang `slug` |
| 5 | `TenantScope` fail-open khi thiếu tenant context | Đã sửa: ném `TenantContextNotFoundException` |
| 6 | Thiếu `deleted_at` ở bảng HR | Đã sửa: thêm `softDeletesTz()` cho `departments`, `employees`, `tenant_users` |
| 7 | Unique mã nghiệp vụ xung đột với soft delete | Đã sửa: Partial unique index `WHERE deleted_at IS NULL` |
| 8 | `tenant_id` có thể bị sửa sau khi tạo | Đã sửa: hook `updating` trong `BelongsToTenant` |
| 9 | Không thể liệt kê tenant của user trước khi có context | Đã sửa: hàm `list_user_tenants(uuid)` `SECURITY DEFINER` — đã viết, chưa chạy, cần provisioning owner (xem mục 3.4) |
| 10 | Code PHP lẫn trong `docs/` | Đã sửa: chuyển vào `backend/app/Shared/`, `backend/database/` |
| 11 | Migration dùng `timestamps()` không timezone, thiếu composite FK | Đã sửa: `timestampsTz()`, đủ 5 composite FK |

---

## 3. Phát hiện từ lần review ngày 30/10/2026

**Cả bốn phát hiện đã khép lại** (kiểm lại 26/11/2026); mỗi mục có dòng **Đã xong** ở cuối.

### 3.1. `IdentifyTenant` đọc `DB::table` — vi phạm ranh giới `Shared`, đã biết

**Vị trí:** [`IdentifyTenant.php` dòng 51–56, 86, 94–97](file:///d:/Projects/Mine/saas/backend/app/Shared/MultiTenancy/Middleware/IdentifyTenant.php#L51-L56)

`Shared` không được biết cấu trúc bảng của module Tenant. Blueprint dòng 199 đã ghi nhận đây là vi phạm đã biết, lên kế hoạch gỡ ở P1-05 (khai báo `TenantResolver`/`MembershipVerifier` trong `Shared\Contracts`, module Tenant cài đặt và bind). P1-01 sẽ ghi exception tạm thời vào Deptrac, xóa sau khi P1-05 xong.

**Trạng thái:** Vi phạm đã biết và có kế hoạch — theo dõi đến P1-05.

**Đã xong:** `IdentifyTenant` dùng `TenantResolver` và `MembershipVerifier` từ `Shared\Contracts`, không còn `DB::table`; `deptrac.yaml` không còn exception tạm cho nó.

---

### 3.2. Migration thiếu `CHECK` cho cột trạng thái — cần sửa ở P1-03

**Vị trí:** [`migration` dòng 15–125](file:///d:/Projects/Mine/saas/backend/database/migrations/2026_10_30_000001_create_core_identity_tables.php#L15)

File SQL có đầy đủ `CHECK` cho các cột `status` và `data_scope`; migration chưa có. Khi chạy `migrate:fresh`, các ràng buộc đó không tồn tại và test P1-03 sẽ fail ở bước kiểm tra `CHECK`. Đây không phải phát hiện mới — P1-03 bước 2 đã ghi việc thêm `CHECK`. Nhắc ở đây để không bị bỏ qua khi bắt đầu P1-03.

Cách sửa (thêm sau phần tạo bảng, trước phần RLS):
```php
DB::statement("ALTER TABLE tenants ADD CONSTRAINT chk_tenants_status CHECK (status IN ('ACTIVE', 'SUSPENDED', 'PENDING', 'EXPIRED'))");
DB::statement("ALTER TABLE users ADD CONSTRAINT chk_users_status CHECK (status IN ('ACTIVE', 'INACTIVE', 'BLOCKED'))");
DB::statement("ALTER TABLE employees ADD CONSTRAINT chk_employees_status CHECK (status IN ('ACTIVE', 'LEAVE', 'TERMINATED'))");
DB::statement("ALTER TABLE tenant_users ADD CONSTRAINT chk_tenant_users_status CHECK (status IN ('INVITED', 'ACTIVE', 'SUSPENDED'))");
DB::statement("ALTER TABLE role_permissions ADD CONSTRAINT chk_rp_data_scope CHECK (data_scope IN ('OWN', 'PARTICIPANT', 'TEAM', 'DEPARTMENT', 'TENANT'))");
```

**Trạng thái:** Đã có trong kế hoạch P1-03 bước 2.

**Đã xong:** migration `2026_10_30_000001_create_core_identity_tables.php` có các `CHECK`; `SchemaMatchesReferenceTest` so migration với file SQL tham chiếu.

---

### 3.3. `list_user_tenants` — điều kiện để `nexus_owner` gán owner cho hàm

**Vị trí:** [`migration` dòng 143–156](file:///d:/Projects/Mine/saas/backend/database/migrations/2026_10_30_000001_create_core_identity_tables.php#L143)

Migration tạo hàm bằng `nexus_owner`. Để sau đó thực hiện `ALTER FUNCTION list_user_tenants(uuid) OWNER TO nexus_rls_bypass`, PostgreSQL đòi đủ hai điều kiện:
1. `nexus_owner` là thành viên của `nexus_rls_bypass` (`GRANT nexus_rls_bypass TO nexus_owner`), để có thể `SET ROLE` sang role mới.
2. `nexus_rls_bypass` (**role mới — chủ sở hữu mới**) có quyền `CREATE` trên schema `public`.

Điều kiện 2 gán nhầm cho `nexus_owner` là sai: PostgreSQL kiểm tra quyền của role sẽ trở thành owner, không phải role đang chạy lệnh. Nếu thiếu một trong hai, bước gán owner báo lỗi permission. Đã cập nhật vào P1-02 bước 3 trong `phase-1-core.md`.

**Trạng thái:** Đã cập nhật vào kế hoạch P1-02.

**Đã xong:** `docker/postgres/provision-roles.sql` cấp `nexus_rls_bypass` cho `nexus_owner` (`WITH INHERIT FALSE, SET TRUE`) và `CREATE` trên schema `public` cho `nexus_rls_bypass`; migration gán owner hàm bằng `ALTER FUNCTION ... OWNER TO nexus_rls_bypass`. Cả hai chạy được trên máy sạch (Gate 16.5-D).

---

### 3.4. Seeder và Factory phải set tenant context — không chỉ `withoutGlobalScopes()`

**Vị trí:** [`BelongsToTenant.php`](file:///d:/Projects/Mine/saas/backend/app/Shared/MultiTenancy/Concerns/BelongsToTenant.php), hook `creating`

`withoutGlobalScopes()` không đủ để tạo dữ liệu tenant trong seeder/factory vì:
- Hook `creating` trong `BelongsToTenant` vẫn đòi tenant context trong container, sẽ ném `TenantContextNotFoundException` nếu thiếu.
- RLS với `FORCE ROW LEVEL SECURITY` chặn `INSERT` khi chưa set `app.current_tenant_id`, kể cả khi chạy bằng role owner của bảng.

Hai cách đúng:
1. **Cách thông thường (seeder và factory dùng cho test):** set context cho từng tenant trong vòng lặp, **bên trong transaction** (`set_config(..., true)` chỉ sống trong transaction; ở chế độ autocommit của `db:seed` nó mất ngay và `INSERT` bị RLS chặn; test dùng `RefreshDatabase` đã nằm sẵn trong transaction nên không lộ lỗi này, cần thêm test chạy seeder ngoài transaction):
   ```php
   foreach ($tenants as $tenant) {
       try {
           DB::transaction(function () use ($tenant) {
               app()->instance('current_tenant_id', $tenant->id);
               DB::statement("SELECT set_config('app.current_tenant_id', ?, true)", [$tenant->id]);
               // tạo dữ liệu của tenant này
           });
       } finally {
           app()->forgetInstance('current_tenant_id');
       }
   }
   ```
2. **Cách bypass RLS (chỉ dùng khi thật sự cần — seeder nền tảng, không dùng cho test cách ly):** kết nối qua `pgsql_admin` (role `nexus_rls_bypass`) — bỏ qua được RLS nhưng hook `creating` vẫn cần context trong container, nên vẫn phải set container.

**Trạng thái:** Đã cập nhật vào kế hoạch P1-04.

**Đã xong:** `DemoDataSeeder` tạo dữ liệu của từng workspace trong `TenantContext::run()`, đặt context cho container và RLS trong một transaction nên chạy được cả bằng `db:seed` ngoài transaction.

---

## 4. Blueprint và Plan nhất quán

`architecture-blueprint.md` và `docs/plan/phase-1-core.md` khớp nhau tốt:
- Bảng sở hữu module (Identity, Tenant, Authorization, Organization, HRM...) nhất quán.
- Thứ tự task P1-00 → P1-16 theo đúng phụ thuộc.
- P1-05 đã lập kế hoạch gỡ vi phạm ranh giới của `IdentifyTenant`.
- P1-03 đã dự liệu thêm `CHECK`, gán owner cho `list_user_tenants`.
- `00-nguyen-tac-va-kiem-thu.md` định nghĩa đủ các loại test và script alias.

Namespace `App\Shared\MultiTenancy\...` đã khớp blueprint. Quan hệ `tenant()` đã được gỡ khỏi `BelongsToTenant` đúng nguyên tắc `Shared` không biết module.

---

## 5. Cấu trúc thư mục hiện tại

```text
saas/
├── AGENTS.md
├── backend/
│   ├── app/
│   │   └── Shared/
│   │       └── MultiTenancy/
│   │           ├── Concerns/BelongsToTenant.php
│   │           ├── Exceptions/TenantContextNotFoundException.php
│   │           ├── Middleware/IdentifyTenant.php
│   │           └── Scopes/TenantScope.php
│   └── database/
│       └── migrations/
│           └── 2026_10_30_000001_create_core_identity_tables.php
└── docs/
    ├── architecture/
    │   ├── architecture-blueprint.md          ← Căn cứ kiến trúc code
    │   ├── architecture_review.md             ← File này
    │   └── nexus_workspace_architecture.md    ← Đặc tả sản phẩm & multi-tenancy
    ├── database/
    │   └── schema_core_identity.sql
    ├── plan/
    │   ├── README.md                          ← Bảng tiến độ tổng quan
    │   ├── 00-nguyen-tac-va-kiem-thu.md
    │   ├── phase-1-core.md                    ← 17 task, chi tiết nhất
    │   ├── phase-2-organization.md
    │   ├── phase-3-work-management.md
    │   ├── phase-4-attendance.md
    │   ├── phase-5-billing.md
    │   ├── phase-6-payroll-recruitment-analytics.md
    │   └── phase-7-deployment.md
    └── ui-ux/
        └── ui-guidelines.md
```

---

## 6. Việc cần nhớ theo task (ghi chép 30/10/2026, **đã xong hết**)

P1-01 đến P1-09 đều đã làm xong và có test; bảng giữ lại làm lịch sử. Xác minh: `IdentifyTenant` và Deptrac (P1-01, P1-05), `provision-roles.sql` (P1-02), `CHECK` trong migration (P1-03), `DemoDataSeeder` (P1-04), migration `2026_11_02_000001_add_tenant_to_personal_access_tokens.php` (P1-09).

| Task | Việc cần nhớ |
| :--- | :--- |
| P1-01 | Deptrac: ghi exception tạm cho `IdentifyTenant` đọc `DB::table`, kèm comment rõ task gỡ (P1-05). |
| P1-02 | Script provisioning: `GRANT nexus_rls_bypass TO nexus_owner`; đảm bảo `nexus_rls_bypass` (role mới — chủ sở hữu mới của hàm) có `CREATE` trên schema `public`. PostgreSQL kiểm tra quyền của role sẽ trở thành owner, không phải role đang chạy lệnh. |
| P1-03 | Thêm 5 `CHECK` constraint vào migration; diff schema sau migration với `schema_core_identity.sql`. |
| P1-04 | Seeder/Factory phải set cả container và `set_config` cho từng tenant; không dùng `withoutGlobalScopes()` một mình. |
| P1-05 | Gỡ vi phạm ranh giới: `IdentifyTenant` dùng `TenantResolver`/`MembershipVerifier` từ `Shared\Contracts`; xóa exception Deptrac tạm của P1-01. |
| P1-09 | Thêm cột `tenant_id` vào `personal_access_tokens` (Sanctum), `IdentifyTenant` kiểm tra token khớp tenant. |

---

## 7. Rà lại ở Gate P1-16 (26/11/2026)

Bằng chứng đầy đủ ở [docs/evidence/P1-16/index.md](../evidence/P1-16/index.md).

- **Cách ly workspace:** route sweep (mọi route có tham số tài nguyên gọi bằng id của workspace khác đều 404, dữ liệu bên kia không đổi), 63 ca tấn công qua HTTP (giả `X-Tenant-ID`, id vai trò của nơi khác, SQL injection, mass assignment), và k6 với 20 workspace đọc song song qua PgBouncer: hơn một triệu dòng đối chiếu, không dòng nào lẫn workspace.
- **Mutation:** Infection `app/Shared` 83%, lớp phân quyền 77%, đều trên sàn 70%.
- **Hiệu năng (nexus_perf, 100 workspace, workspace lớn 5.000 thành viên, 10.000 nhân viên, hơn 200.000 dòng audit):** các danh sách trả về trong 7 đến 47 ms kể cả trang sâu; ngoại lệ là tìm kiếm và lọc vai trò của `/members` (100 đến 630 ms) vì truyền danh sách id giữa hai module, không phải thiếu chỉ mục. Đã ghi vào [backlog](../plan/backlog.md), làm thành task riêng sau Gate.
- **Nền tảng:** `failed_jobs` là bảng không RLS, `nexus_app` chỉ INSERT (người vận hành đọc và chạy lại qua `pgsql_admin`); token Bearer bị từ chối được đếm theo IP (60 mỗi phút, 429 khi vượt).
- **Máy sạch:** dựng từ volume trắng theo README, lint, backend, frontend và e2e đều đạt; lần chạy này tìm ra một test phụ thuộc thứ tự (đã sửa).
- **Còn mở:** (1) `/members` tìm kiếm và lọc vai trò; (2) CI từ `ad04cfa` chưa có số do Billing; (3) Firefox/WebKit và job e2e với backend thật trên CI (16.5-B, 16.5-C).
