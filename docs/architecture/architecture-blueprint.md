# Nexus Workspace - Architecture Blueprint

Bản chốt kiến trúc code cho toàn dự án. Bổ sung cho [nexus_workspace_architecture.md](nexus_workspace_architecture.md) (sản phẩm, multi-tenancy, phân quyền) và là căn cứ cho [docs/plan/](../plan/README.md). Quy tắc ngắn cho AI agent nằm ở [AGENTS.md](../../AGENTS.md).

## 1. Quyết định

**Modular Monolith + Feature-based Modules + Layered Architecture.**

- Modular Monolith: chia nghiệp vụ thành module độc lập, một ứng dụng triển khai một khối. Chưa tách microservice.
- Feature-based: code theo chức năng nghiệp vụ, không gom mọi Controller vào một chỗ, mọi Model vào một chỗ.
- Layered trong từng module: Presentation, Application, Domain, Infrastructure. MVC chỉ còn ở tầng Presentation.
- Không áp dụng Clean Architecture "sách giáo khoa". Dùng Laravel đúng thế mạnh (Eloquent, Container, Events, Queue, Policies, Middleware) nhưng đặt trong các module có ranh giới rõ.

| Kiến trúc | Đánh giá cho Nexus |
| :--- | :--- |
| MVC truyền thống | Dễ bắt đầu nhưng dễ phình to |
| Layered thuần | Tốt nhưng dễ phụ thuộc chéo |
| Clean Architecture đầy đủ | Rất tốt nhưng dễ over-engineering |
| **Modular Monolith** | **Rất phù hợp (chọn)** |
| Microservices | Chưa cần ở giai đoạn đầu |

## 2. Cấu trúc repository

Cấu trúc và quy tắc chi tiết của `Shared/` (phân loại Helper, Service, Formatter, Normalizer, Value Object, bản đồ thành phần theo task) ở [shared-foundation.md](shared-foundation.md).

```text
saas/
├── backend/                       # Laravel API
│   ├── app/
│   │   ├── Modules/               # Module nghiệp vụ (mục 3)
│   │   ├── Shared/                # Dùng chung, không phụ thuộc module nào
│   │   │   ├── Contracts/         # Interface để module giao tiếp ngược chiều (vd. LimitChecker)
│   │   │   ├── Exceptions/  Events/
│   │   │   ├── MultiTenancy/      # Context, IdentifyTenant, TenantScope, BelongsToTenant
│   │   │   └── ...                # Support, Security, Data, Infrastructure, Database, Observability:
│   │   │                          # chỉ tạo khi cần, xem shared-foundation.md
│   │   └── Providers/
│   ├── bootstrap/  config/  routes/  storage/
│   ├── database/                  # migrations (tập trung, đặt theo thứ tự phụ thuộc), factories, seeders
│   ├── tests/                     # Unit, Feature, Integration, Architecture
│   ├── deptrac.yaml
│   └── composer.json  artisan
├── frontend/                      # Vue 3 SPA (xem docs/ui-ux/ui-guidelines.md)
├── docs/                          # architecture, database, plan, ui-ux, evidence
├── docker/  docker-compose.yml
├── AGENTS.md
└── README.md
```

Migration giữ **tập trung** ở `backend/database/migrations` (không rải theo module) để thứ tự tạo bảng và composite FK xuyên module luôn đúng; tên file có tiền tố module nếu cần (`..._identity_create_users_table`).

## 3. Các module và quyền sở hữu dữ liệu

Mỗi bảng thuộc **đúng một** module; chỉ module đó ghi vào bảng của mình.

| Module | Sở hữu | Phase |
| :--- | :--- | :-: |
| **Identity** | `users`, token (Sanctum), đăng nhập/đăng xuất, đặt lại mật khẩu | 1 |
| **Tenant** | `tenants`, `tenant_users` (membership), lời mời, tạo tenant, thao tác super-admin | 1, 2 |
| **Audit** | `audit_logs` bất biến (nền tảng và theo tenant), ghi qua `Shared\Contracts\AuditLogger`, API xem log theo quyền, chính sách lưu giữ | 1 |
| **Authorization** | `roles`, `permissions`, `role_permissions`, `user_roles`, `DataScopeEvaluator` | 1 |
| **Organization** | `departments`, `positions`, `teams`, `team_members` | 2 |
| **HRM** | `employees`, liên kết User - Employee, offboarding | 2 |
| **Project** | `workspaces`, `workspace_members`, `projects`, `project_members`, `project_columns`, `tasks`, `project_labels`, `task_labels`, `sprints`, `sprint_task_events` | 3 |
| **Work** | `comments`, `comment_mentions`, `activities`, `attachments` (file đính kèm) | 3 |
| **Notification** | `realtime_channel_keys` (mã trong tên kênh realtime); `notifications`, `notification_preferences` (P3-10) | 3 |
| **Subscription** | `plans`, `plan_limits`, `subscriptions`, hoá đơn, thanh toán, feature flag | 5 |
| Attendance, Payroll, Recruitment, Analytics | thêm khi tới phase tương ứng (4, 6) | 4, 6 |

Ghi chú cho `tasks` (P3-03): nằm ở Project, không ở Work như bản đầu, vì task lấy số và khoá trên hàng `projects`, kiểm vai trò trong project, và rời project phải bỏ giao task trong cùng transaction. Cột Kanban (`project_columns`, P3-04) cũng ở Project: kéo thẻ là sửa `tasks` dưới khoá của hàng `projects`.

Ghi chú cho `tenant_users.employee_id` (bảng của Tenant, trỏ tới `employees` của HRM): chỉ là khoá ngoại ở mức CSDL để bảo toàn dữ liệu; ở mức code, việc liên kết do HRM thực hiện qua contract của Tenant (`MembershipCommand`), không import model của nhau.

## 4. Cấu trúc bên trong một module

```text
HRM/
├── Contracts/                 # Bề mặt công khai: interface + DTO cho module khác dùng
├── Events/                    # Domain event công khai (EmployeeCreated...)
├── Domain/                    # Quy tắc nghiệp vụ cốt lõi: Entities, Enums, Exceptions
├── Application/               # UseCases, Commands, Queries, DTOs, Services
├── Infrastructure/
│   ├── Persistence/           # Models (Eloquent), Repositories, Mappers
│   └── Providers/             # ModuleServiceProvider: bind contract, nạp route, đăng ký listener
└── Presentation/
    ├── Http/                  # Controllers, Requests, Resources, routes.php
    └── Policies/
```

| Layer | Nhiệm vụ |
| :--- | :--- |
| Presentation | Nhận HTTP, validate hình dạng dữ liệu, gọi UseCase, trả response |
| Application | Điều phối nghiệp vụ, quản lý transaction, gọi contract của module khác |
| Domain | Quy tắc nghiệp vụ cốt lõi, không biết HTTP hay framework nếu có thể |
| Infrastructure | Eloquent, Redis, S3, dịch vụ ngoài |

**Không bắt buộc đủ mọi thư mục.** Module CRUD đơn giản được bỏ `Domain/Entities`, Mapper, Repository khi chưa cần. Mỗi module ghi mức độ của mình ở đầu `README.md` của module (Standard hoặc Rich) để agent biết mức cấu trúc cần dùng. Eloquent Model nằm ở `Infrastructure/Persistence/Models`, chỉ chứa quan hệ, scope, cast; **không nhồi nghiệp vụ vào Model**.

## 5. Quy tắc phụ thuộc giữa các module

Phần quan trọng nhất để dự án sống lâu.

1. Module chỉ được dùng **bề mặt công khai** của module khác: `Modules\<X>\Contracts\*` và `Modules\<X>\Events\*`. Cấm import `Application`, `Domain`, `Infrastructure`, `Presentation` của module khác (đặc biệt cấm Model và Repository).
2. `Shared` **không** phụ thuộc module nào. Khi `Shared` cần một khả năng của module, khai báo interface trong `Shared\Contracts` và để module cài đặt (vd. `LimitChecker` do Subscription cài, các module khác gọi qua interface, nên không tạo vòng).
3. Không có phụ thuộc vòng giữa các module. Muốn thông báo ngược chiều thì dùng Domain Event.
4. Truy cập dữ liệu module khác qua contract trả DTO:

   ```php
   interface EmployeeQuery
   {
       public function findById(string $tenantId, string $employeeId): ?EmployeeData;
   }
   ```

5. Khoá ngoại ở mức CSDL xuyên module được phép (để bảo toàn dữ liệu và chặn tham chiếu chéo tenant); điều này **không** cho phép code truy cập chéo.

Chiều phụ thuộc cho phép (từ trên xuống, không ngược lại): `Identity`, `Tenant` → `Authorization` → `Organization` → `HRM` → `Project` → `Work` → `Notification`. `Audit` và `Subscription` đứng ngoài chuỗi và chỉ tác động qua `Shared\Contracts` (`AuditLogger`, `LimitChecker`). Tiêu chuẩn bảo mật và hiệu năng đi kèm: [security-policy.md](../security/security-policy.md), [tenant-isolation.md](../security/tenant-isolation.md), [performance-guidelines.md](performance-guidelines.md). Danh sách này được mã hoá trong `deptrac.yaml` và đổi bằng quyết định có chủ đích, không đổi tuỳ tiện.

## 6. Luồng xử lý request

```text
HTTP /api/v1/employees
  → Xác thực (Sanctum)
  → IdentifyTenant (xác định tenant, kiểm tra membership, mở transaction, set context RLS)
  → Middleware permission
  → FormRequest (validate hình dạng dữ liệu)
  → Controller (mỏng: nhận request, gọi UseCase, trả Resource)
  → UseCase
        kiểm tra quyền (Policy), kiểm tra giới hạn gói (LimitChecker),
        kiểm tra quy tắc nghiệp vụ (Department/Team/Position hợp lệ...),
        ghi dữ liệu (Eloquent hoặc Repository), phát Domain Event
  → Resource → JSON
```

- **Validation request** (kiểu, độ dài, bắt buộc) ở `FormRequest`. **Validation nghiệp vụ** (trùng mã, vượt giới hạn, trạng thái không cho phép) ở UseCase, ném exception nghiệp vụ có mã lỗi.
- **Transaction:** `IdentifyTenant` bọc cả request trong một transaction để set context RLS. UseCase dùng `DB::transaction()` khi có nhiều thao tác ghi (chạy như savepoint lồng trong transaction của request). Event và job phải `afterCommit`. Không gọi I/O ngoài (mail, webhook, thanh toán, upload) trong transaction; đẩy qua queue job mang `tenant_id`.
- **Tenant isolation:** mọi truy vấn nghiệp vụ đi qua model có `BelongsToTenant` và RLS; truy vấn thô phải có `tenant_id` hoặc chạy sau khi set context.

## 7. Repository: dùng có chọn lọc

Không tạo Repository cho mọi Model chỉ để bọc `Model::find()`. Dùng Eloquent trực tiếp trong UseCase hoặc Query handler khi truy vấn đơn giản.

Dùng Repository khi: có truy vấn nghiệp vụ phức tạp; cần nhiều cách truy xuất; cần kiểm soát transaction; có logic tenant và data scope phức tạp; cần cô lập persistence khỏi nghiệp vụ cốt lõi.

Không tạo `BaseService`, `BaseRepository`, Generic CRUD framework, interface hay DTO khi chưa có lý do thực tế. Tách trách nhiệm là mục tiêu, Repository không phải mục tiêu.

## 8. Quy ước đặt tên

| Loại | Quy ước | Ví dụ |
| :--- | :--- | :--- |
| Module | PascalCase, số ít hoặc danh từ nghiệp vụ | `HRM`, `Authorization` |
| UseCase | Động từ + đối tượng + `UseCase`, phương thức `handle()` | `CreateEmployeeUseCase` |
| Query handler | Động từ + đối tượng + `Query` | `ListEmployeesQuery` |
| FormRequest | Hành động + `Request` | `CreateEmployeeRequest` |
| Resource | Đối tượng + `Resource` | `EmployeeResource` |
| Controller | Số nhiều + `Controller`, chỉ gọi UseCase | `EmployeeController` |
| Contract công khai | Mô tả khả năng, không có tiền tố `I` | `EmployeeQuery` |
| DTO | Đối tượng + `Data` | `EmployeeData` |
| Domain Event | Quá khứ | `EmployeeCreated`, `EmployeeDeactivated` |
| Policy | Đối tượng + `Policy` | `EmployeePolicy` |
| Bảng CSDL | `snake_case` số nhiều, cột `tenant_id` luôn có ở bảng của tenant | `employees` |
| Permission | `<đối tượng>.<hành động>` | `employee.view`, `task.create` |
| Route | `/api/v1/<tài-nguyên-số-nhiều>` kebab-case | `/api/v1/team-members` |
| Test | Phản chiếu cấu trúc code, tên mô tả hành vi | `CreateEmployeeUseCaseTest` |

## 9. Quy tắc code (đưa vào AGENTS.md)

1. Không viết nghiệp vụ trong Controller.
2. Controller không gọi Model của module khác.
3. Mỗi module sở hữu dữ liệu và nghiệp vụ của mình.
4. Module giao tiếp qua Public Contracts, Application Service hoặc Domain Events.
5. Không tạo Repository, Interface, DTO khi chưa có lý do thực tế.
6. Không có phụ thuộc vòng giữa module.
7. Mọi truy vấn dữ liệu nghiệp vụ phải đảm bảo tenant isolation.
8. Transaction quản lý ở UseCase khi nghiệp vụ gồm nhiều thao tác ghi.
9. Phân biệt validation request và validation nghiệp vụ.
10. Không tạo `BaseService`, `BaseRepository`, Generic CRUD quá sớm.
11. Test ranh giới module, quyền truy cập và tenant isolation.
12. Không nhồi nghiệp vụ vào Eloquent Model.

## 10. Cưỡng chế bằng công cụ

| Rule | Cách kiểm |
| :--- | :--- |
| Module không import nội bộ module khác; `Shared` không import module; không vòng | Deptrac (`deptrac.yaml`) và Pest Architecture tests trong `tests/Architecture` |
| Controller không chứa truy vấn/`DB::` và không gọi Model | Pest arch test |
| `Presentation` không bị `Application`/`Domain` phụ thuộc ngược | Deptrac |
| Mọi Model có `tenant_id` dùng `BelongsToTenant` | Pest arch test quét model |
| Mọi bảng có `tenant_id` đã bật RLS | Test CSDL lấy danh sách từ catalog |
| Không có `BaseService`/`BaseRepository` | Pest arch test |

Các kiểm tra này chạy trong `composer lint` và CI (thẻ `arch`), một vi phạm làm CI đỏ.

## 11. Frontend

Cùng tinh thần feature-based: `frontend/src/modules/<module>/` phản chiếu module backend (components, pages, composables, services), component dùng chung ở `components/`, không import ngược từ module. Chi tiết ở [ui-guidelines.md](../ui-ux/ui-guidelines.md).

## 12. Hiện trạng code so với blueprint

| Thành phần | Vị trí hiện tại | Ghi chú |
| :--- | :--- | :--- |
| `TenantScope`, `BelongsToTenant`, `IdentifyTenant`, `TenantContextNotFoundException` | `backend/app/Shared/MultiTenancy/...` | Namespace `App\Shared\MultiTenancy\...` |
| `IdentifyTenant` đọc `tenants`/`tenant_users` bằng `DB::table` | đã đổi (P1-05) | Gọi interface trong `Shared\Contracts` (`TenantResolver`, `MembershipVerifier`) do module Tenant cài đặt, để `Shared` không dính module |
| Quan hệ `tenant()` trong `BelongsToTenant` | đã gỡ | `Shared` không được biết model của module; từng model tự khai báo quan hệ tới `Tenant` qua contract hoặc quan hệ ở module Tenant |
| Migration lõi | `backend/database/migrations/` | Một file, sẽ tách theo module khi thêm bảng |
| Module nào cũng chưa có code | - | Tạo dần theo [docs/plan/](../plan/README.md) |
