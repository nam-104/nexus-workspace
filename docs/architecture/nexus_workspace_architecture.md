# Nexus Workspace - Technical Architecture & System Specification

## 1. Product Overview
**Nexus Workspace** is an enterprise-grade, Multi-tenant Software-as-a-Service (SaaS) Business Management Platform combining Human Resource Management (HRM), Work & Project Management, and SaaS Platform Administration.

---

## 2. Architectural Paradigm: Modular Monolith
To combine high development velocity with clear domain boundaries, Nexus Workspace is structured as a **Modular Monolith** using **PHP (Laravel Framework)** and **PostgreSQL**.

The code structure (feature-based modules, layers inside each module, dependency rules, request flow, naming, coding rules) is defined in [architecture-blueprint.md](architecture-blueprint.md). Summary:

```text
backend/app/
├── Shared/                             # Cross-cutting kernel, depends on no module
│   └── MultiTenancy/                   # TenantScope, IdentifyTenant, BelongsToTenant, tenant context
└── Modules/                            # Isolated business modules, talk via public Contracts/Events only
    ├── Identity/                       # Users, authentication, tokens
    ├── Tenant/                         # Tenants, membership (tenant_users), invitations, platform audit
    ├── Authorization/                  # Roles, permissions, DataScopeEvaluator
    ├── Organization/                   # Departments, positions, teams
    ├── HRM/                            # Employees (later: Attendance, Payroll, Recruitment modules)
    ├── Project/                        # Workspaces, projects, tasks, labels, sprints
    ├── Work/                           # Kanban, comments, activity, attachments
    ├── Notification/
    └── Subscription/                   # Plans, limits, billing, feature flags
```

---

## 3. Database Architecture & Multi-Tenancy Isolation
Data isolation is enforced at two distinct system levels:

1. **Application Layer Isolation (Laravel Global Scopes)**:
   - Every tenant-owned database table contains a mandatory `tenant_id` column.
   - All Eloquent models use the `BelongsToTenant` trait, which automatically injects `WHERE tenant_id = :current_tenant_id` into queries and populates `tenant_id` on model creation.

2. **Database Engine Isolation (PostgreSQL Row-Level Security - RLS)**:
   - Row-Level Security (RLS) is enabled on **ALL** tables containing a `tenant_id` column with `FORCE ROW LEVEL SECURITY`.
   - Policy definition: `USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)` (chưa set context thì không trả dòng nào, không lỗi).
  - Bảng `tenants`, `users`, `permissions` là bảng global, không bật RLS.
   - The application connects using a **non-owner, non-superuser** database role to prevent accidental RLS bypass.
   - Tenant context is set via `SELECT set_config('app.current_tenant_id', ?, true)` (parameter-bound, `is_local = true` == `SET LOCAL`) inside a transaction that wraps the whole request, ensuring compatibility with connection poolers (PgBouncer, Laravel Octane). Never use a session-level setting.
   - Tenant-owned tables use `id UUID PRIMARY KEY` plus `UNIQUE (tenant_id, id)`, so Eloquent keeps a single-column key while composite foreign keys `(tenant_id, x_id)` still block cross-tenant references.

### Đăng nhập & liệt kê tenant của user (trước khi có tenant context)
- `tenant_users` có RLS nên khi chưa set `app.current_tenant_id`, truy vấn "user thuộc những tenant nào" trả về rỗng.
- Giải pháp: hàm PostgreSQL `list_user_tenants(user_id)` (`SECURITY DEFINER`, đã có trong schema) chỉ trả `tenant_id`, `name`, `slug`, trạng thái tenant/membership, `is_owner`. Tương tự, tra cứu token tích hợp (`find_personal_access_token`) và tra cứu lời mời công khai theo SHA-256 của token (`find_invitation_by_token`, chỉ trả `id`, `tenant_id`, `expires_at`, `accepted_at`, `revoked_at`) dùng hàm `SECURITY DEFINER` hẹp để biết bản ghi thuộc tenant nào rồi chạy phần còn lại dưới RLS của tenant đó. Không nới policy RLS.
- Vì `FORCE ROW LEVEL SECURITY` áp dụng cả cho owner, hàm này **phải thuộc sở hữu của một role có `BYPASSRLS`**, role ứng dụng chỉ được `EXECUTE`.
- `IdentifyTenant` chạy sau bước xác thực: kiểm tra tenant `ACTIVE`, kiểm tra user là thành viên `ACTIVE` của tenant (trong transaction đã set context), sai thì trả `403`. Không tin `X-Tenant-ID` một mình.

### Tenant Resolution & Context Propagation
- **HTTP Requests**: `IdentifyTenant` middleware resolves the tenant from Subdomain or `X-Tenant` header and validates against user authorization.
- **Background Jobs & Events**: Queue payloads store `tenant_id` and restore `TenantContext` & PostgreSQL session variable before execution.
- **Cache & Storage Namespacing**: Keys and paths always lead with `t:{tenant_id}:...`.
- **Composite Indexes & Foreign Keys**: Unique constraints and foreign keys incorporate `tenant_id` (e.g. `UNIQUE (tenant_id, employee_code)`, `FK (tenant_id, department_id)`).

---

## 4. Core Entity Separation & Lifecycle: User, TenantUser & Employee

- **`User`**: System authentication identity (email, password hash). Global across all tenants.
- **`Employee`**: Internal HR profile (full name, position, department, contract, payroll data). Tenant-specific.
- **`TenantUser`**: Membership record linking a `User` to a `Tenant` with:
  - `status`: `invited`, `active`, `suspended`
  - `employee_id` (nullable link to HR profile)
  - Assigned roles within the tenant.

> **Quy ước trạng thái**: giá trị lưu DB viết HOA (`INVITED`, `ACTIVE`, `SUSPENDED`, `TERMINATED`); tên chữ thường trong tài liệu chỉ để đọc.
> **Nguồn liên kết User–Employee**: `tenant_users.employee_id` là nguồn chính. `employees.user_id` chỉ là cột tham chiếu ngược, phải được đồng bộ trong cùng transaction khi gán/gỡ liên kết.
> **Liên kết một-một (P2-06)**: hai chỉ mục duy nhất một phần (chỉ tính dòng chưa xoá mềm) chặn hai thành viên cùng một nhân viên và hai nhân viên cùng một user trong một workspace; hai bên luôn là cùng một tập cặp `(user_id, employee_id)`. Mọi luồng khoá dòng `tenant_users` trước, dòng `employees` sau; xoá nhân viên khoá dòng nhân viên rồi mới hỏi các thành viên, nên gán và xoá cùng một nhân viên chờ nhau. Thành viên bị xoá mềm tự nhả nhân viên, thành viên khôi phục quay lại ở trạng thái chưa liên kết (`TenantUserObserver`).

> **Import / export nhân viên (P2-08)**: `POST /employees/imports` nhận một file CSV UTF-8 (tối đa 10.000 dòng, 10 MB), kiểm nội dung thật rồi lưu tạm theo `tenants/{tenant}/_tmp/imports/` và trả `202`; job `ImportEmployees` (`TenantScopedJob`) kiểm **cả file trước khi ghi** (luật `EmployeeRules` dùng chung với API, trùng mã/email/CCCD theo lô, phòng ban và vị trí theo mã, scope `employee.create` từng dòng) và chỉ ghi, theo lô 500 trong một transaction, khi không dòng nào lỗi; một dòng audit `employee.imported` thay cho từng nhân viên; báo cáo lỗi giữ 500 mục đầu, không chứa giá trị ô; file xoá trong mọi trường hợp; mỗi workspace một import tại một thời điểm (import kẹt quá 30 phút tự kết thúc `timed_out`). Cần `employee.import` + `employee.create`; cột nhạy cảm cần thêm `employee.*.update`, thiếu thì `403` cho cả file. `GET /employees/export` cần `employee.export` + `employee.view`: đúng tập trong scope với bộ lọc của danh sách, cột nhạy cảm chỉ khi người xuất giữ quyền xem và từng dòng chỉ điền khi scope phủ tới nhân viên đó; trần 10.000 dòng (`422 export_too_large`); ô có thể bị bảng tính chạy như công thức được thêm `'`; audit `employee.exported` và `employee.confidential_read` được ghi trước khi trả file, audit lỗi thì không có file. Import chỉ tạo mới.

### Member Lifecycle Rules
- **Authentication (Laravel Sanctum)**: User logs in globally. Web SPA uses Sanctum cookie/CSRF; mobile uses a Bearer token; both pick the tenant per request (`X-Tenant-ID` or subdomain), so switching workspace needs no new token. The header is only a request to select a tenant: membership in `tenant_users` is verified on every request, so removing a user from a tenant blocks the next request even if the token is still valid. External API integrations use Bearer tokens bound to one tenant (`personal_access_tokens.tenant_id`) with limited abilities. All tokens expire and can be revoked.
- **Invitation (P2-05)**: Creates a `TenantUser` in `INVITED` state (creating a global `User` with `password_set_at = NULL` if the email has no account yet; `full_name` is used only then and responses are identical so callers cannot enumerate accounts) and an `invitations` row storing only the SHA-256 of a 32-byte one-time token (`expires_at` = 7 days, max 100 unexpired open invitations per workspace under an advisory lock). Roles named on invite require `role.assign` + `RoleChangeGuard`, are held in `invitation_roles` (no `user_roles` until accepted, so revoking leaves nothing behind), and are re-verified as `invited_by` on accept (any role the inviter can no longer grant is skipped and audited via `invitation.roles_skipped`). Mail is sent after commit through `SendInvitationMail` (`TenantScopedJob`, `ShouldBeEncrypted`). Public `inspect`/`accept` return identical `404` for all invalid/expired/used/revoked tokens, reveal workspace name only after accept, and set initial password atomically via `UPDATE users ... WHERE password_set_at IS NULL` so an existing password can never be overwritten.
- **Linking a member to an employee (P2-06)**: `PUT`/`DELETE /api/v1/members/{user}/employee` (`member.update`; linking also needs `employee.view` over the employee, and an employee outside the caller's scope answers like one that does not exist). A member has at most one employee and an employee at most one member; both columns are written in one transaction through `EmployeeAccountLink` (HRM) and the Tenant module never touches `employees`. An invitation may ask (`link_employee_by_email`) to be linked to the employee with the same email when accepted; that is checked again at accept time as the inviter (`DataScopeFilter::coversForUser`), and when it cannot be done the invitation is accepted anyway and the reason is audited (`invitation.employee_link_skipped`).
- **Offboarding (P2-07)**: setting an Employee to `TERMINATED` (`ManageEmployees::changeStatus`, in one transaction, through `MemberOffboarding`) suspends the linked `TenantUser` (`tenant_users.suspension_reason = EMPLOYEE_TERMINATED`) and revokes the integration tokens that member made in this workspace (`created_by_user_id`; other people's tokens stay). `IdentifyTenant` already checks that the member is `ACTIVE` on every request, so the next request of the same phone or cookie session answers `403 not_a_member` in that workspace and works as before in the others: device tokens and sessions belong to the `User`, so they are never revoked. Coming back (from `TERMINATED` to `ACTIVE` or `LEAVE`) reactivates a member who was suspended by the offboarding and nobody else; revoked tokens are not restored. `LEAVE` suspends no one. The owner of the workspace cannot be offboarded (`409 owner_cannot_be_offboarded`, nothing changes). Locks are taken member first, employee second, with the link read again after the employee is locked and the change started again (at most 3 times, then `409 employee_status_conflict`) if it moved in between.

---

## 5. Fine-Grained Authorization: RBAC + Data Scope

Permissions are atomic (e.g., `task.view`, `employee.update`) combined with **5 Data Scopes**:

| Data Scope | Scope Description |
| :--- | :--- |
| **`OWN`** | Access records created by or directly assigned to the user (`created_by` / `assignee_id`). |
| **`PARTICIPANT`** | Access records within projects/workspaces where the user is an explicit member. |
| **`TEAM`** | Access records belonging to members of the user's assigned team(s). |
| **`DEPARTMENT`** | Access records belonging to the user's department **and its child departments**. |
| **`TENANT`** | Access workspace-wide records across the entire tenant. |

### Scope Evaluation Engine
- `DataScopeEvaluator` builds **Eloquent Query Constraints** dynamically rather than running post-query memory checks. This ensures correct pagination, accurate `COUNT()` queries, and zero N+1 overhead.
- When a user possesses multiple roles with differing scopes for a single permission, the **UNION (broadest scope)** is applied.

---

## 6. Platform Administration & Security
- **Super-Admin Access**: Uses a dedicated database connection with a role that has `BYPASSRLS` (bắt buộc, vì `FORCE ROW LEVEL SECURITY` áp dụng cả cho owner). Super-admin endpoints are segregated from tenant routes.
- **Immutable Audit Logging**: Captures actor, action, tenant, IP address, and payload for all sensitive actions and impersonation sessions.
- **Data Encryption**: Sensitive HR attributes (salary, national ID, contract details) encrypted at rest using AES-256.

---

## 7. Roadmap & Phase Alignment
- **Phase 1 (Core)**: Tenant Resolver, Auth, RBAC + Data Scope (`PARTICIPANT` included), RLS setup, Tenant-aware Cache/Queue.
- **Phase 2 (Org)**: Department tree, Employee profiles, TenantUser lifecycle.
- **Phase 3 (MVP Target)**: Project, Workspace, Task, Kanban, Discussion & Activity logs.
- **Lưu ý scope**: `TEAM` đã có bảng `teams`/`team_members` và đã cài ở Phase 2 (P2-04). `PARTICIPANT` đã cài ở Phase 3 (P3-01): người dùng chạm tới các workspace dự án (`workspaces`) mà họ là thành viên còn hoạt động (`workspace_members`, nối qua `tenant_users`, chỉ tính membership `ACTIVE` chưa xoá mềm và workspace chưa xoá); bảng không có cột workspace thì `PARTICIPANT` cho tập rỗng kèm cảnh báo log. Project (P3-02) có cột `project` riêng: bảng có cột này chỉ lọc theo project (project mình là thành viên còn hoạt động, cộng mọi project của workspace mình là `OWNER` còn hoạt động), không bao giờ theo workspace, để thành viên thường của workspace không thấy mọi project. Task (P3-03) dùng cột project; riêng với task, `OWN` là task mình tạo hoặc được giao, chỉ trong các project mình chạm tới.
- **Phase 4 - 7**: Attendance, Subscriptions & Billing, Payroll, Deployment Optimization.

---

## 8. Bổ sung (gộp từ bản v1)

### Quan hệ thực thể
```text
User 1 ──< TenantUser >── 1 Tenant
                │
                └── 0..1 Employee (tenant-specific HR record)
TenantUser >──< Role (per tenant) ──< Permission (+ Data Scope)
```
Lợi ích tách User / Employee / TenantUser: tạo hồ sơ HR trước khi có tài khoản, tài khoản hệ thống không cần hồ sơ HR, một user thuộc nhiều tenant.

### Quy tắc bổ sung về tenant & phiên
- `IdentifyTenant`: tenant lấy từ subdomain/header phải khớp tenant mà token được phép truy cập, sai thì trả `403`.
- Scheduled command và event listener không đi qua middleware: lặp qua từng tenant một cách tường minh, set context trước khi chạy.
- `SET LOCAL` trong transaction (hoặc reset khi trả connection về pool) để không rò tenant sang request sau.
- Offboarding chỉ suspend `TenantUser` của tenant đó; `User` và các membership khác giữ nguyên.
- Cache, storage, broadcast channel đều có prefix tenant ngay từ đầu.

### Ngữ nghĩa Data Scope
- Thứ tự rộng dần: `OWN` < `PARTICIPANT` < `TEAM` < `DEPARTMENT` < `TENANT`; nhiều role cùng permission thì lấy hợp (rộng nhất).
- Một team thuộc đúng một department; department là cây (có parent). User có thể thuộc nhiều team/department, scope được tính trên tất cả.
- Chủ sở hữu bản ghi được xác định qua employee: `TEAM`/`DEPARTMENT` so team/department của chủ bản ghi với của user hiện tại.
- Cài đặt ở P1-11 (`DataScopeFilter`, `docs/plan/p1-11-data-scope-ke-hoach.md`): người dùng là nhân viên qua `tenant_users.employee_id`; schema hiện có **một** phòng ban mỗi nhân viên (`employees.department_id`), nên "nhiều department" ở trên chưa có. Với bảng nhân viên, `OWN` là hồ sơ của chính mình; với bảng không thuộc nhân viên (phòng ban), `OWN` là phòng ban của mình. Chưa gắn nhân viên, hoặc chưa có phòng ban (với `DEPARTMENT`), thì không thấy gì. `PARTICIPANT` chưa cài: gặp thì lỗi máy chủ, không trả rỗng và không mở rộng.
- `TEAM` cài ở P2-04 (`docs/evidence/P2-04/index.md`): bảng `teams` (thuộc đúng một phòng ban, không đổi phòng ban sau khi tạo) và `team_members`; một nhân viên ở nhiều team, kể cả team của phòng ban khác. Với bảng nhân viên, `TEAM` là hồ sơ của chính mình **cộng** hồ sơ của mọi người cùng team với mình (không bao giờ ít hơn `OWN`, người chưa vào team nào vẫn thấy hồ sơ mình); với bảng `teams`, `TEAM` là các team mình đang ở. Team đã xoá mềm và nhân viên đã xoá mềm không tính. Đổi thành viên có hiệu lực ngay (không cache qua request). Bảng không thuộc nhân viên và không phải team (phòng ban) không lọc được theo `TEAM`: API role không cho gán, nếu dữ liệu bị sửa tay thì kết quả rỗng kèm cảnh báo trong log, không lỗi 500.
- **Giới hạn đã chốt khi gộp nhiều role:** thứ tự rộng dần là tuyến tính (`OWN` < `PARTICIPANT` < `TEAM` < `DEPARTMENT` < `TENANT`), nên người có cùng quyền ở `TEAM` (role này) và `DEPARTMENT` (role kia) chỉ được `DEPARTMENT`. Nếu họ ở team của một phòng ban nằm ngoài cây phòng ban của mình thì **không** thấy thêm bản ghi của team đó. Gộp thật sự (hợp hai tập) cần đổi `PermissionChecker::scope` trả nhiều scope; chưa làm vì chưa có nhu cầu.
- Quyền theo team: `team.view`, `team.update`, `team.manage_members` nhận `TEAM`, `DEPARTMENT`, `TENANT`; `team.create`, `team.delete` nhận `DEPARTMENT`, `TENANT` (tạo team dựa vào phòng ban; xoá chỉ khi team không còn ai). Không quyền nào nhận `OWN` (team không có chủ, `OWN` sẽ rơi về "mọi team của phòng ban mình" và rộng hơn `TEAM`). Với `employee.*` thêm `TEAM` vào danh sách scope cho phép. `department.*` vẫn chỉ `OWN`/`DEPARTMENT`/`TENANT`.
- Tập "cùng team" của người gọi lấy bằng một câu lệnh và giữ trên request (`ScopeReach`), nên kiểm từng dòng của một danh sách không tốn thêm truy vấn; với team rất lớn (hàng nghìn người) tập này nằm trong bộ nhớ của request.
- Ví dụ: Team Leader có `task.view` (TEAM) và `employee.view` (DEPARTMENT).

### SaaSAdmin
- Super-admin là tài khoản cấp nền tảng, tách khỏi role của tenant; kết nối riêng không bao giờ truy cập được từ route tenant.
- Plan, subscription, giới hạn (user, storage) định nghĩa sớm trong schema để middleware enforce sau.

### Cross-cutting
- Audit log và soft delete cho dữ liệu HR/công việc (`deleted_at` trên `departments`, `employees`, `tenant_users`; unique theo mã nghiệp vụ là partial index `WHERE deleted_at IS NULL`).
- **Giữ transaction ngắn:** `IdentifyTenant` bọc cả request trong một transaction, nên mọi I/O ngoài (gửi mail, webhook, thanh toán, upload S3, gọi API bên thứ ba) phải đẩy qua queue job (job mang theo `tenant_id`), không gọi đồng bộ trong request để tránh giữ connection quá lâu.
- **Test cách ly tenant:** test RLS phải chạy bằng role ứng dụng (non-owner, không `BYPASSRLS`); chạy bằng role owner thì test luôn pass nhưng không chứng minh gì. Cần thêm test: user ngoài tenant gửi `X-Tenant-ID` của tenant khác phải nhận `403`.
- `TenantScope` fail-closed (thiếu tenant context thì ném `TenantContextNotFoundException`); `BelongsToTenant` ném cùng exception khi tạo bản ghi mà không có tenant context và cấm sửa `tenant_id` sau khi tạo. Command, seeder, queue job phải set context tường minh.
- Module chỉ giao tiếp qua interface/event, không import model của module khác (kiểm bằng CI, vd. Deptrac).
- Test cách ly tenant: tenant A không đọc/ghi được dữ liệu tenant B ở cả mức Eloquent và SQL thô (RLS).
- Realtime (WebSocket) và file storage namespace theo tenant; xuất/xoá dữ liệu theo tenant.
