# Bằng chứng P3-03 · Task

Trạng thái: **Xong (24/12/2026).** Vào `main` bằng fast-forward ở `39e23c1`; CI `main` run **51493710960** xanh (Pest 2393 test, 13428 assertion; Vitest 1435); Infection run **51493725209** đạt MSI **96,23%** (yêu cầu ≥ 70%). Nhánh `feature/p3-03-tasks` (từ `main` ở `b37de2e`) đã xoá. Mỗi bước một commit: 3.1 `3f4e83c` (bảng), 3.2 `e4e5d5b` (scope `OWN` cho task và quyền `task.*`), 3.3 `990d045` (API task), 3.4 `483fcd0` (task con, nhãn, tự bỏ giao); bước 3.5 (kiểm chéo, dữ liệu mẫu, Infection, tài liệu, bằng chứng) là commit cuối.

## Làm gì

- **Bảng `tasks`, `project_labels`, `task_labels`** (migration `2026_12_23_000001_create_tasks_tables.php`, khớp `docs/database/schema_core_identity.sql`) và cột `projects.next_task_number`. Số task lấy từ project dưới khoá, không cấp lại; mã `<mã project>-<số>`; duy nhất theo `(tenant_id, project_id, number)`. Task con cùng project với cha (FK ghép có `project_id`). Người được giao là membership của tenant, FK `ON DELETE SET NULL (assignee_tenant_user_id)`. `task_labels` mang `project_id` nên CSDL ép nhãn và task cùng project. Cả ba bảng bật RLS FORCE.
- **Bốn quyền `task.create|view|update|delete`**, scope `[OWN, PARTICIPANT, TENANT]`; mặc định Admin `TENANT`, Member `PARTICIPANT`. `OWN` là task mình tạo hoặc được giao, chỉ trong các project mình chạm tới (`ScopedRecord::scopeOwners`, `ScopeColumns::tasks()`, `MembershipVerifier::activeMembershipId`).
- **API** (module Project, 10 route): `GET|POST /api/v1/tasks`, `GET|PATCH|DELETE /tasks/{task}`, `POST /tasks/{task}/status`; `GET|POST /api/v1/projects/{project}/labels`, `PATCH|DELETE /projects/{project}/labels/{label}`. Mã lỗi: `project_not_found`, `task_assignee_invalid`, `task_parent_invalid`, `task_label_invalid` (422); `project_archived`, `task_has_subtasks`, `project_label_name_taken` (409). Audit `task.created|updated|status_changed|deleted`, `project_label.created|updated|deleted`.
- **Luật (đã chốt với user):**
  - Dưới `TENANT`: `VIEWER` chỉ xem; `MEMBER` tạo, sửa, đổi trạng thái, giao mọi task của project nhưng chỉ xoá task mình tạo; `MANAGER` và `OWNER` của workspace làm mọi việc. Nhãn của project theo `project.view` và `project.update`; gắn nhãn vào task theo `task.update`.
  - Trạng thái `TODO`, `IN_PROGRESS`, `IN_REVIEW`, `DONE`, `CANCELLED` chuyển tự do; trùng trạng thái thì không ghi gì.
  - Chỉ giao cho `MANAGER` hoặc `MEMBER` đang hoạt động của project. Người bị hạ xuống `VIEWER` vẫn đứng tên task cũ.
  - Task con một cấp. Cha phải còn sống, cùng project, không phải task con và nằm trong tầm `task.view` của người tạo. Cha không đổi được sau khi tạo, nên không có vòng lặp.
  - `label_ids` là cả bộ nhãn (tối đa 20), chỉ nhãn của project. Xoá nhãn là xoá hẳn và gỡ khỏi mọi task.
  - Rời project hoặc rời workspace thì tự bỏ giao mọi task chưa xoá trong các project đó, kể cả project lưu trữ và đã xoá mềm; mỗi task một audit `task.updated` kèm `reason` `removed_from_project` hoặc `removed_from_workspace`.
  - Task của project lưu trữ chỉ đọc (409); task của project đã xoá mềm bị ẩn với mọi scope (404). Không xoá được task còn task con.
- **Khoá:** `workspaces` → `projects` → `tasks`. Tạo task, đổi nhãn, rời project/workspace khoá project `FOR UPDATE`; sửa, đổi trạng thái, xoá task khoá project `FOR SHARE` rồi task `FOR UPDATE`, nên các task của một project vẫn sửa song song được.
- **Dữ liệu mẫu:** `DemoDataSeeder` thêm cho mỗi tenant 5 task (`APP-1` đến `APP-4`, có một task con; `WEB-1`) và 2 nhãn.

## Danh sách bắt buộc mục 6

**Thành phần trong `Shared/`:**
- [x] Không có thành phần mới. Mở rộng ba thành phần sẵn có: `ScopeColumns::tasks()`, `ScopedRecord::scopeOwners()`, `MembershipVerifier::activeMembershipId()`; không phụ thuộc module (Deptrac). Test hành vi ở `TaskScopeTest`.

**Module:**
- [x] Đặt trong module `Project`, **lệch blueprint cũ** (xếp `tasks` vào `Work`): task khoá hàng `projects`, lấy số từ project, đọc vai trò trong project, và rời project phải bỏ giao trong cùng transaction. Đã sửa bảng sở hữu ở `architecture-blueprint.md`.
- [x] Dùng module khác chỉ qua `Shared\Contracts`; Deptrac và `ModuleBoundariesTest` xanh.
- [x] Controller mỏng; nghiệp vụ và transaction ở `ManageTasks`, `ManageLabels`, `UnassignTasks`; phạm vi và vai trò ở `TaskAccess`, `ProjectAccess`; validation request tách khỏi validation nghiệp vụ.
- [x] Không thêm Repository, DTO, Interface hay `Base*`.

**Bảng mới có `tenant_id`:**
- [x] `tasks`, `project_labels`: `tenant_id NOT NULL`, FK tới `tenants`, `UNIQUE (tenant_id, id)`. `task_labels`: `tenant_id NOT NULL`, khoá chính bắt đầu bằng `tenant_id`, tenant đi qua hai composite FK.
- [x] Composite FK cho mọi tham chiếu tới bảng tenant (`ConstraintsTest`); `created_by` tới bảng toàn cục `users`.
- [x] RLS bật, `FORCE`, có policy (`RowLevelSecurityTest`).
- [x] `BelongsToTenant` trên ba model. `tasks` xoá mềm, số duy nhất tính cả task đã xoá (không cấp lại số). Tên nhãn duy nhất trong project, không phân biệt hoa thường; nhãn xoá cứng.
- [x] Migration có `down()` (`MigrationLifecycleTest`); `schema_core_identity.sql` khớp (`SchemaMatchesReferenceTest`).
- [x] Factory `TaskFactory`, `ProjectLabelFactory` (`FactoriesTest`); seeder (`SeederTest`, kể cả người được giao phải là `MANAGER`/`MEMBER` của project). Cách ly tenant: sweep, `AttackScenariosTest`.
- [x] Mọi cột khoá ngoại có chỉ mục (`ForeignKeyIndexTest`). Không có cột Confidential hay Sensitive mới.

**Endpoint mới (10 route):**
- [x] Quét chéo tenant 8 route có tham số; `GET` và `POST /tasks` nằm trong ca header tenant giả.
- [x] Không nhận `tenant_id`, `id`, `number`, `code`, `created_by`, `assignee_tenant_user_id`, `deleted_at` từ client (`AttackScenariosTest`); `PATCH` từ chối `project_id`, `parent_task_id`, `code`, `status`.
- [x] Lọc và sắp xếp qua whitelist, `per_page` tối đa 100; mọi id trong bộ lọc được kiểm là UUID.
- [x] Permission và `data_scope` khai trong catalog; ma trận 10 route theo 9 loại người (`RbacMatrixTest`); tenant cũ nhận quyền ở scope mặc định, không cấp lại quyền đã gỡ (`TaskPermissionsRolloutTest`).
- [x] Phân trang; số câu lệnh cố định khi liệt kê, kể cả nhãn, ở cả ba scope; test 401/403/404/409/422; có trong OpenAPI và `ApiContractTest` (so trường từng dòng của hai danh sách).

**Tác vụ nền, màn hình mới:** không có (giao diện thuộc P3-12, P3-13).

## Số đo (bước 3.3, 23/12/2026)

`nexus_perf`, 100.000 task của một tenant, vai trò `nexus_app` dưới RLS:

| Truy vấn | Thời gian |
| :-- | --: |
| Tìm `filter[q]`, `TENANT` (quét cả bảng) | 44,8 ms |
| Danh sách `TENANT` / đếm | 30 ms / 21 ms |
| Tìm `filter[q]`, `PARTICIPANT` (3 project) | 10,8 ms |
| Tìm `filter[q]`, `OWN` | 0,3 ms |

`ILIKE` không `LEAKPROOF` nên dưới RLS không dùng được chỉ mục trigram; user chốt chấp nhận cho MVP và gỡ hai chỉ mục đó (backlog, rà ở P3-15). `PARTICIPANT` và `OWN` đi qua chỉ mục (`EXPLAIN` trong `TaskApiTest`).

## Điều lệch hoặc giới hạn cần nhớ

- **Chưa đo sau 3.4:** bộ lọc `filter[label_id]`, `filter[parent_task_id]` và câu lệnh đọc nhãn chưa đo trên dữ liệu lớn; rà ở P3-15.
- **Infection (CI run 51493725209, suite `tasks`):** 289 mutant: 255 bị bắt, 10 lọt, 24 bỏ qua (Skipped), 0 không có test phủ. MSI 96,23% = 255/265, không tính mutant bỏ qua; nếu coi cả 24 mutant bỏ qua là lọt thì còn 88,2%. Trong 10 mutant lọt, 5 là thiếu test cho nội dung audit khi xoá task (bổ sung ở P3-05 bước 5.1), 5 không đổi kết quả trả về.
- **Đồng thời:** `TaskConcurrencyTest` giữ khoá ở kết nối thứ hai để chứng minh ai chờ ai; không phải hai yêu cầu chạy đua thật.
- **Đổi nhãn cả bộ:** hai người sửa nhãn cùng lúc thì người sau ghi đè người trước.
- **Đình chỉ ở mức tenant không bỏ giao** (như P3-02): người đó giữ task cho tới khi rời project.
- **Bỏ giao ghi một audit cho mỗi task**, trong cùng transaction; người giữ rất nhiều task thì thao tác rời sẽ lâu hơn (chưa đo).

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Auth/TaskApiTest.php` (mới) | tạo, đánh số, giao, danh sách theo scope, tìm, lọc, sửa, trạng thái, xoá, task con, gắn nhãn, tự bỏ giao, khoá, số câu lệnh, `EXPLAIN` | 102 |
| `tests/Auth/ProjectLabelApiTest.php` (mới) | nhãn của project: CRUD, vai trò, tên trùng, lưu trữ, khoá | 24 |
| `tests/Auth/TaskConcurrencyTest.php` (mới) | 7 thao tác chờ hay chạy khi hàng project bị giữ `FOR UPDATE` / `FOR SHARE` | 2 |
| `tests/Schema/TaskScopeTest.php` (mới) | `OWN`, `PARTICIPANT`, `TENANT` trên task, bao nhau, mất quyền ngay, số câu lệnh | 13 |
| `tests/Schema/TaskPermissionsRolloutTest.php` (mới) | tenant cũ nhận bốn quyền, không cấp lại thứ đã gỡ | 2 |
| `tests/Auth/AttackScenariosTest.php` | header tenant giả, id của tenant khác, mass assignment, leo quyền ở `OWN` và `PARTICIPANT`, SQL trong trường, bộ lọc, đường dẫn | +11 |
| `tests/Auth/RbacMatrixTest.php` | bốn quyền vào ma trận (Owner 52, Admin 46, Member 19, role tuỳ biến 5); bỏ danh sách "chưa có route"; 10 route theo 9 loại người | +9 |
| `tests/Auth/CrossTenantRouteSweepTest.php` | 8 route có tham số, quét thêm ba bảng | +8 |
| `tests/Contract/ApiContractTest.php` | 10 endpoint và mọi status đã khai | +2 |
| `ConstraintsTest`, `RowLevelSecurityTest`, `FactoriesTest`, `SeederTest`, `PermissionCatalogTest`, `SystemRolesTest` | ràng buộc, RLS, factory, dữ liệu mẫu, catalog | (thêm, sửa) |

**Kết quả (24/12/2026, máy local, chạy tuần tự một tiến trình):** backend `vendor/bin/pest` **2393 test qua**, 13428 assertion (khoảng 21 phút); `composer lint` (Pint, PHPStan, Deptrac) sạch; Vitest **1435** qua (72 tệp); `npm run type-check` sạch.

## Làm hỏng có chủ đích

Mỗi lần sửa một chỗ trong mã, chạy lại test liên quan, rồi trả mã về như cũ. Bước 3.3 có 7 phép, đều bị bắt. Bước 3.4 và 3.5 (19 phép, đều bị bắt):

| Làm hỏng | Test đỏ |
| :-- | :-- |
| Bỏ giao mà không khoá task | `TaskApiTest` |
| Rời project không bỏ giao | `TaskApiTest` |
| Rời workspace không khoá project | `TaskApiTest` |
| Rời workspace bỏ sót project đã xoá mềm | `TaskApiTest` |
| Cho task con làm cha | `TaskApiTest` |
| Cho cha ở project khác | `TaskApiTest` |
| Cho cha ngoài tầm nhìn | `TaskApiTest` |
| Nhận nhãn của project khác | `TaskApiTest` |
| Đổi nhãn không đổi `updated_at` | `TaskApiTest` |
| Bỏ qua bộ lọc nhãn | `TaskApiTest` |
| Đọc nhãn từng task (N+1) | `TaskApiTest` |
| Đổi nhãn của project không khoá project | `ProjectLabelApiTest` |
| Sửa task không khoá project | `TaskConcurrencyTest` |
| Sửa task khoá project `FOR UPDATE` | `TaskConcurrencyTest` |
| `VIEWER` sửa được task | `AttackScenariosTest` |
| Lấy `status` từ thân request khi tạo | `AttackScenariosTest` |
| Route đổi trạng thái chỉ hỏi `task.view` | `RbacMatrixTest` |
| Route tạo nhãn chỉ hỏi `project.view` | `RbacMatrixTest` |
| Dữ liệu mẫu giao task cho người ngoài project | `SeederTest` |
