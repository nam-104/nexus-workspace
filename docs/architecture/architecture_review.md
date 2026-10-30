# Nexus Workspace - Architecture & Schema Review

**Phạm vi:** tài liệu kiến trúc, database schema, migration và code nguyên mẫu (middleware, scope, trait).  
**Hệ thống:** Nexus Workspace (Multi-Tenant SaaS, Laravel + PostgreSQL).  
**Ngày:** 30/10/2026. Trạng thái bên dưới phản ánh code sau khi đã xử lý các phát hiện.

---

## 1. Điểm mạnh giữ nguyên

- **Tách `User` - `TenantUser` - `Employee`:** một tài khoản vào nhiều tenant, tạo hồ sơ HR trước khi có tài khoản, cho nghỉ việc chỉ suspend membership của tenant đó.
- **Cách ly hai lớp:** Eloquent global scope + PostgreSQL RLS với `FORCE ROW LEVEL SECURITY`; policy dùng `NULLIF(current_setting('app.current_tenant_id', true), '')::uuid` nên thiếu context thì không trả dòng nào.
- **RBAC + 5 Data Scope** (`OWN` < `PARTICIPANT` < `TEAM` < `DEPARTMENT` < `TENANT`), đánh giá bằng query constraint thay vì lọc trong bộ nhớ.
- **Modular Monolith** phù hợp giai đoạn MVP đến scale.

---

## 2. Phát hiện và cách xử lý

| # | Mức | Phát hiện | Xử lý | Trạng thái |
| :-: | :-: | :--- | :--- | :-: |
| 1 | Cao | `PRIMARY KEY (tenant_id, id)` khiến FK, route binding và `find()` kém tự nhiên với Eloquent (vẫn chạy được nếu đặt `$primaryKey = 'id'`, nhưng không đáng đánh đổi). | `id UUID PRIMARY KEY` + `UNIQUE (tenant_id, id)`; composite FK vẫn trỏ vào unique này. | Đã sửa |
| 2 | Cao | `SET LOCAL` ngoài transaction không có tác dụng; `$tenantId` từ header bị ghép thẳng vào SQL (injection). | Validate UUID; bọc request trong `DB::transaction`; `set_config('app.current_tenant_id', ?, true)`. Không dùng `is_local = false` vì tenant rò sang request sau khi dùng PgBouncer/Octane. | Đã sửa |
| 3 | Cao | Middleware tin hoàn toàn `X-Tenant-ID`: không kiểm tra user có thuộc tenant, không kiểm tra tenant `ACTIVE` khi đi bằng header (tenant spoofing). | Yêu cầu đã xác thực, tenant phải `ACTIVE`, user phải là thành viên `ACTIVE` (`tenant_users`), sai thì `403`. | Đã sửa |
| 4 | Trung bình | Middleware dùng cột `domain_or_slug`, schema là `slug`. | Đổi thành `slug`. | Đã sửa |
| 5 | Trung bình | `TenantScope` bỏ qua điều kiện khi thiếu tenant (fail-open). | Ném `TenantContextNotFoundException` (fail-closed). | Đã sửa |
| 6 | Trung bình | Thiếu `deleted_at` dù tài liệu yêu cầu soft delete. | Thêm `deleted_at` cho `departments`, `employees`, `tenant_users`. | Đã sửa |
| 7 | Trung bình | Soft delete va chạm với unique mã nghiệp vụ (không tạo lại được mã đã xoá mềm). | Partial unique index `WHERE deleted_at IS NULL` cho `departments.code`, `employees.employee_code`, `tenant_users(tenant_id, user_id)`. | Đã sửa |
| 8 | Trung bình | `tenant_id` có thể bị sửa sau khi tạo. | Hook `updating` trong `BelongsToTenant` cấm đổi `tenant_id`. | Đã sửa |
| 9 | Trung bình | Chưa có cách liệt kê tenant của user trước khi có context (RLS trả rỗng). | Hàm `list_user_tenants(uuid)` `SECURITY DEFINER`. Phải thuộc role `BYPASSRLS` vì `FORCE RLS` áp dụng cả cho owner. | Đã thêm; cần gán owner/grant khi provisioning |
| 10 | Thấp | Code PHP và migration nằm lẫn trong `docs/`. | Tách vào `app/`, `database/`, `docs/`. | Đã sửa |
| 11 | Thấp | Migration dùng `timestamps()` (không timezone) và thiếu FK kép so với SQL. | `timestampsTz()`, đủ 5 composite FK. | Đã sửa |

---

## 3. Còn lại / lưu ý khi triển khai

- **Provisioning DB:** `ALTER FUNCTION list_user_tenants(uuid) OWNER TO <role_bypassrls>;` và `GRANT EXECUTE ... TO <role_app>;` (đã ghi chú trong SQL, migration không tự làm).
- **Role ứng dụng** phải là non-owner, non-superuser, không có `BYPASSRLS`.
- **Command, seeder, queue job** không đi qua middleware nên phải set `current_tenant_id` (container và PostgreSQL) tường minh, nếu không `TenantScope` sẽ ném exception.
- **Nhánh subdomain** trong `IdentifyTenant` (`count($parts) >= 3`) là cách tách đơn giản, cần thay bằng cấu hình base domain khi lên môi trường thật.
- **`CHECK` cho cột trạng thái** có trong SQL nhưng migration chưa có (thêm bằng `DB::statement` nếu cần).
- **Chưa có** bảng cho scope `TEAM` (teams/team_members) và `PARTICIPANT` (project members), dự kiến Phase 2/3.
- **Chưa chạy thử** migration trên PostgreSQL và chưa có test cách ly tenant.

---

## 4. Cấu trúc thư mục hiện tại

```text
saas/
├── app/
│   └── Core/
│       ├── MultiTenancy/
│       │   ├── Exceptions/TenantContextNotFoundException.php
│       │   ├── Middleware/IdentifyTenant.php
│       │   └── Scopes/TenantScope.php
│       └── Traits/BelongsToTenant.php
├── database/
│   └── migrations/2026_10_30_000001_create_core_identity_tables.php
└── docs/
    ├── architecture/
    │   ├── nexus_workspace_architecture.md
    │   └── architecture_review.md
    └── database/
        └── schema_core_identity.sql
```
