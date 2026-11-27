# P2-01 API phòng ban: kế hoạch triển khai

> **Cho người thực hiện:** làm từng task theo thứ tự, theo TDD (test đỏ trước, rồi mới code). Các ô `- [ ]` để đánh dấu tiến độ. Quy tắc của dự án thắng mọi mặc định: chỉ commit khi user cho phép từng lần, commit nhỏ, không `Co-Authored-By`, sau khi user confirm phải phản biện ngắn trước khi code ([AGENTS.md](../../AGENTS.md)).

**Mục tiêu:** thêm phần ghi (tạo, sửa tên/mã, chuyển cha, xoá mềm) và endpoint cây cho phòng ban, theo scope `department.*`, không bao giờ tạo vòng dù có request đồng thời.

**Kiến trúc:** use case `ManageDepartments` (mẫu `ManageRoles`) trong module Organization; mọi thao tác đổi cấu trúc lấy `pg_advisory_xact_lock(hashtext('departments:<tenant>'))` rồi mới kiểm và ghi; kiểm scope ở lớp trình bày bằng `DataScopeFilter` (thêm `coversTenant`); chống vòng bằng `DepartmentTree::subtreeIds` có sẵn; không có migration.

**Công nghệ:** Laravel 13, PostgreSQL 18 (RLS), Pest, Scribe (OpenAPI), Pint, PHPStan, Deptrac.

**Thiết kế đã duyệt:** [p2-01-departments-ke-hoach.md](p2-01-departments-ke-hoach.md) (đọc cùng tài liệu này; mục 2 là các điều user đã chốt).

## Ràng buộc chung

- Làm trên nhánh `feature/p2-01-departments` (từ `main`); chưa merge trước khi Gate P1-16 đóng và tag `v0.1.0`.
- Mã lỗi: 404 nút `{id}` không có/đã xoá mềm/của workspace khác (luôn trước hết); 403 `forbidden` ngoài scope; 422 cha không hợp lệ (`department_parent_not_found`), vòng (`department_cycle`), dữ liệu sai (`validation_failed`); 409 `department_code_taken`, `department_has_children`, `department_has_employees`. Thứ tự: 404, 403, 422 cha, 403 cha ngoài scope, rồi luật nghiệp vụ.
- `code`: `^[A-Z0-9][A-Z0-9_-]{0,49}$`; `name`: bắt buộc, chuỗi, tối đa 255, không ký tự điều khiển (`^[^\x00-\x1F\x7F]+$`); `parent_id`: UUID hoặc `null`.
- `POST /departments/{id}/move` luôn trả 200 kèm nút (cả khi cha không đổi: không ghi audit).
- Mọi thao tác ghi gọi `AuditLogger::record` trong cùng transaction: `department.created`, `department.updated`, `department.moved`, `department.deleted` (loại tài nguyên `department`).
- Ranh giới module: Organization không gọi vào Authorization/Identity trực tiếp, chỉ qua `App\Shared\Contracts`. Lỗi nghiệp vụ ném `App\Shared\Exceptions\BusinessException(errorCode, message, status, details)`.
- Chạy sau mỗi task: `vendor/bin/pint --test`, `vendor/bin/phpstan analyse --memory-limit=1G --no-progress`, `vendor/bin/deptrac analyse --no-progress`, và nhóm test liên quan. Test cần `scripts\dev-up.ps1` nếu Postgres chết.

## Review Focus (đầu vào dễ làm hỏng mà đặc tả không nói thẳng)

1. `parent_id` là chuỗi không phải UUID hoặc là mảng: 422 `validation_failed`, không phải 500.
2. `move` mà thiếu hẳn khoá `parent_id` trong body: 422 (không được hiểu thành "lên gốc").
3. `PATCH` không có `name` lẫn `code`, hoặc `code` viết thường: 422.
4. Cha mới là chính nút, hoặc cha là con cháu sâu nhiều tầng: 422 `department_cycle`; chuyển nút vào cha đã xoá mềm: 422.
5. Tạo lại mã của phòng ban đã xoá mềm: được; trùng mã với phòng ban đang sống ở workspace khác: được.

Mỗi dòng có test ở task sở hữu mã tương ứng (đánh dấu **[RF n]**).

## Cấu trúc file

| File | Việc |
| :-- | :-- |
| `app/Shared/Contracts/DataScopeFilter.php` (sửa) | thêm `coversTenant` |
| `app/Modules/Authorization/Infrastructure/Services/DataScopeEvaluator.php` (sửa) | cài `coversTenant` |
| `app/Modules/Organization/Application/Departments/ManageDepartments.php` (mới) | use case |
| `app/Modules/Organization/Application/Departments/DepartmentAccess.php` (mới) | kiểm scope và phân giải cha cho controller |
| `app/Modules/Organization/Presentation/Http/Requests/{Store,Update,Move}DepartmentRequest.php` (mới) | kiểm dữ liệu vào, `bodyParameters()` cho Scribe |
| `app/Modules/Organization/Presentation/Http/Controllers/DepartmentController.php` (sửa) | `store`, `update`, `move`, `destroy`, `tree` |
| `app/Modules/Organization/Presentation/Http/Resources/DepartmentTreeResource.php` (mới) | nút cây |
| `app/Modules/Organization/Presentation/Http/routes.php` (sửa) | route mới, `tree` đặt trước `{department}` |
| `backend/tests/Auth/DepartmentWriteTest.php` (mới) | test API ghi |
| `backend/tests/Auth/DepartmentTreeTest.php` (mới) | test cây |
| `backend/tests/Auth/DepartmentConcurrencyTest.php` (mới) | test khoá |
| `backend/tests/Schema/DataScopeTest.php`, `backend/tests/Auth/CrossTenantRouteSweepTest.php`, `AuditTrailTest.php`, `AttackScenariosTest.php`, `Contract/ApiContractTest.php` (sửa) | ca cho route và endpoint mới |

---

### Task 1: `DataScopeFilter::coversTenant`

**Files:** sửa `app/Shared/Contracts/DataScopeFilter.php`, `app/Modules/Authorization/Infrastructure/Services/DataScopeEvaluator.php`; test `tests/Schema/DataScopeTest.php`.

**Interfaces:**
- Produces: `DataScopeFilter::coversTenant(Request $request, string $permission): bool`. True khi người gọi giữ quyền với scope `TENANT` (chủ sở hữu luôn true); false cho `DEPARTMENT`, `OWN`, không có quyền, token tích hợp, thiếu người gọi hoặc tenant. Cùng điều kiện "không chạm tới gì" như `covers`.

- [ ] **Bước 1: viết test đỏ** trong `DataScopeTest.php`, tên `it('says who reaches the whole workspace with a permission')` với bảng: TENANT → true, DEPARTMENT → false, OWN → false, người không có quyền → false, chủ sở hữu → true, token tích hợp → false.
- [ ] **Bước 2:** chạy `vendor/bin/pest tests/Schema/DataScopeTest.php --filter "whole workspace"`; mong đợi FAIL (phương thức chưa có).
- [ ] **Bước 3:** thêm phương thức vào interface (kèm docblock cùng giọng với `covers`) và cài trong `DataScopeEvaluator` bằng cách dùng `reach()` đã có, không đọc lại bảng quyền.
- [ ] **Bước 4:** thêm test thuộc tính một chiều: `coversTenant` true thì `covers` true cho mọi nút của `ScopeFixtures::world()` (khớp ba đường). Chạy cả `DataScopeTest.php` và `ScopedListsTest.php`; mong đợi PASS.
- [ ] **Bước 5:** commit (khi user cho phép): `feat(authz): add DataScopeFilter::coversTenant`.

---

### Task 2: Tạo phòng ban (`POST /departments`)

**Files:** tạo `ManageDepartments.php` (chỉ `create` ở task này), `DepartmentAccess.php`, `StoreDepartmentRequest.php`; sửa controller và `routes.php`; test `tests/Auth/DepartmentWriteTest.php`.

**Interfaces:**
- Consumes: `DataScopeFilter::covers/coversTenant` (Task 1), `Department` model (`$fillable = name, code, parent_id`), `AuditLogger`.
- Produces:
  - `ManageDepartments::create(string $name, string $code, ?string $parentId): Department`. Trong transaction: lấy khoá `departments:<tenant>` (như `ManageRoles::create`), nạp cha (nếu có) và nếu không có hoặc đã xoá mềm thì `BusinessException('department_parent_not_found', ..., 422)`, kiểm mã trùng trong số chưa xoá: `BusinessException('department_code_taken', ..., 409)`, tạo, bắt `QueryException` mã `23505` thành cùng lỗi 409, ghi audit `department.created` (newValues: `name`, `code`, `parent_id`).
  - `DepartmentAccess::forCreate(Request $request, ?string $parentId): void`: `parentId === null` thì cần `coversTenant($request, 'department.create')` hoặc ném 403; ngược lại nạp cha (`Department::query()->find`): không có thì 422 `department_parent_not_found`; có nhưng `covers($request, 'department.create', $parent)` false thì 403.
  - Route `POST /departments` (middleware `permission:department.create`), controller `store(StoreDepartmentRequest, DepartmentAccess, ManageDepartments): JsonResponse` trả 201 `DepartmentResource`.

- [ ] **Bước 1: viết test đỏ** (`DepartmentWriteTest.php`, dùng `ScopeFixtures::world()`, `ScopeFixtures::person`, `ScopeFixtures::token`, `Tests\Support\Http`; nhóm `auth`, `tenant`):
  - `creates a root department for a person with department.create at TENANT`: 201, trường `id,parent_id,name,code,created_at`, `parent_id` null, có dòng `audit_logs` action `department.created`.
  - `creates a child under any department at TENANT`, và `creates a child inside the subtree for DEPARTMENT scope` (người ở `SALES` tạo dưới `NORTH`: 201).
  - `refuses a root department to DEPARTMENT and OWN scope`: 403 `forbidden`; `refuses a parent outside the scope`: người ở `SALES` tạo dưới `SUPPORT`: 403.
  - `answers 422 department_parent_not_found for a missing, soft-deleted or foreign parent` (UUID ngẫu nhiên, phòng ban đã `deleted_at`, phòng ban của workspace khác).
  - `answers 409 department_code_taken for a live code, and lets a soft-deleted code be reused` và `allows the same code in another workspace`. **[RF 5]**
  - `refuses bad input with validation_failed`: thiếu `name`, `code` viết thường, `code` 51 ký tự, `parent_id` là `"abc"` hoặc `["x"]`. **[RF 1, 3]**
  - Người không có `department.create`: 403; không đăng nhập: 401; token tích hợp: 403.
- [ ] **Bước 2:** chạy `vendor/bin/pest tests/Auth/DepartmentWriteTest.php`; mong đợi FAIL (route chưa có, 404/405).
- [ ] **Bước 3:** cài `StoreDepartmentRequest` (luật ở "Ràng buộc chung"; `parent_id` `['nullable','uuid']`; `bodyParameters()` như `StoreRoleRequest`), `DepartmentAccess::forCreate`, `ManageDepartments::create`, `store` (kèm `@response` Scribe cho 201, 401, 403, 409, 422), route. 403 do kiểm scope dùng cùng ngoại lệ mà middleware `permission` dùng, để body là `error.code = forbidden`.
- [ ] **Bước 4:** chạy test, Pint, PHPStan, Deptrac; mong đợi PASS. Làm hỏng có chủ đích: bỏ kiểm `covers` của cha rồi chạy lại, ca "parent outside the scope" phải đỏ; khôi phục.
- [ ] **Bước 5:** commit: `feat(organization): create departments with scope checks`.

---

### Task 3: Sửa tên và mã (`PATCH /departments/{department}`)

**Files:** sửa `ManageDepartments.php`, `DepartmentAccess.php`, controller, routes; tạo `UpdateDepartmentRequest.php`; test thêm vào `DepartmentWriteTest.php`.

**Interfaces:**
- Consumes: Task 2.
- Produces:
  - `ManageDepartments::rename(Department $department, ?string $name, ?string $code): Department`. Không lấy khoá cây. Trong transaction ghi các trường đổi; mã trùng với phòng ban sống khác: 409 `department_code_taken` (bắt `23505` làm lưới cuối); ghi audit `department.updated` (old/new chỉ các trường đổi), không ghi gì nếu không có gì đổi.
  - `DepartmentAccess::forNode(Request $request, string $permission, Department $department): void` (ném 403 nếu `covers` false), dùng lại ở Task 4 và 5.
  - Route `PATCH /departments/{department}` (`whereUuid('department')`, `permission:department.update`), `update(UpdateDepartmentRequest, Department, ...): JsonResponse` trả 200 `DepartmentResource`. Route model binding qua `Department` (có `TenantScope` và `SoftDeletes`) cho 404.

- [ ] **Bước 1: viết test đỏ:** `renames a department and changes its code` (200, audit `department.updated` có old/new); `answers 404 for an unknown, soft-deleted or foreign department` (không phải 403, không phải 422); `answers 403 for a department outside the scope` (người ở `SALES` sửa `SUPPORT`); `answers 409 when the new code belongs to another live department` và `lets a department keep its own code`; **[RF 3]** `answers 422 with neither name nor code, and for a lowercase code`; PATCH không đổi gì (cùng name, cùng code) không ghi audit.
- [ ] **Bước 2:** chạy, mong đợi FAIL.
- [ ] **Bước 3:** cài các mục ở Interfaces; `update` có `@response` 200, 401, 403, 404, 409, 422.
- [ ] **Bước 4:** chạy test và lint, mong đợi PASS; làm hỏng có chủ đích: bỏ `forNode` thì ca 403 đỏ.
- [ ] **Bước 5:** commit: `feat(organization): rename departments and change their code`.

---

### Task 4: Chuyển cha (`POST /departments/{department}/move`)

**Files:** sửa `ManageDepartments.php`, `DepartmentAccess.php`, controller, routes; tạo `MoveDepartmentRequest.php`; test thêm vào `DepartmentWriteTest.php`.

**Interfaces:**
- Consumes: Task 2 và 3; `App\Shared\Contracts\DepartmentTree::subtreeIds(string $id): list<string>`.
- Produces:
  - `ManageDepartments::move(Department $department, ?string $parentId): Department`. Trong transaction: lấy khoá cây; nạp lại nút (đã bị xoá trong lúc chờ khoá thì 404 `ModelNotFoundException`); nếu `parentId` bằng cha hiện tại trả luôn nút, không ghi gì; nạp cha (không có/đã xoá: 422 `department_parent_not_found`); nếu `subtreeIds($department->id)` chứa `parentId` thì `BusinessException('department_cycle', ..., 422)`; cập nhật `parent_id`; audit `department.moved` (old/new `parent_id`).
  - `DepartmentAccess::forMove(Request $request, Department $department, ?string $parentId): void`: `forNode(..., 'department.update', $department)`; rồi giống `forCreate` cho cha đích với quyền `department.update` (đích null cần `coversTenant`).
  - Route `POST /departments/{department}/move`, `move(MoveDepartmentRequest, Department, ...)` trả 200 `DepartmentResource`. `MoveDepartmentRequest`: `parent_id` `['present','nullable','uuid']`.

- [ ] **Bước 1: viết test đỏ:** `moves a department under a new parent` (200, cây con đi theo: con cháu vẫn dưới nút); `moves a department to the root at TENANT`; `answers 200 and writes no audit entry when the parent does not change`; **[RF 4]** `refuses to move a department under itself or any descendant` (chính nó, con trực tiếp, `FIELD` là cháu sâu 3 tầng: 422 `department_cycle`, cây không đổi); `answers 422 for a soft-deleted, missing or foreign new parent`; **[RF 2]** `answers 422 when parent_id is missing from the body`; scope `DEPARTMENT` của người làm việc ở `SALES` (phạm vi: `SALES`, `NORTH`, `FIELD`): chuyển `FIELD` sang `SALES` thì 200; chuyển `FIELD` sang `SUPPORT` thì 403 (đích ngoài phạm vi); chuyển `SUPPORT` sang `NORTH` thì 403 (nguồn ngoài phạm vi); chuyển `NORTH` lên gốc thì 403; và sau khi một người có scope `TENANT` chuyển `NORTH` sang `SUPPORT`, `GET /departments` của người ở `SALES` không còn `NORTH` và `FIELD` (**kiểm chéo scope P1-11**).
- [ ] **Bước 2:** chạy, mong đợi FAIL.
- [ ] **Bước 3:** cài các mục ở Interfaces; `@response` 200, 401, 403, 404, 422 (hai ví dụ: `department_cycle`, `department_parent_not_found`).
- [ ] **Bước 4:** chạy test, lint, mong đợi PASS; làm hỏng có chủ đích: bỏ kiểm `subtreeIds` thì ca vòng đỏ; bỏ `forMove` phía đích thì ca "đích ngoài phạm vi" đỏ.
- [ ] **Bước 5:** commit: `feat(organization): move departments with cycle and scope checks`.

---

### Task 5: Xoá mềm (`DELETE /departments/{department}`)

**Files:** sửa `ManageDepartments.php`, controller, routes; test thêm vào `DepartmentWriteTest.php`.

**Interfaces:**
- Consumes: Task 2 đến 4.
- Produces: `App\Shared\Contracts\DepartmentOccupancy::hasEmployees(string $departmentId): bool` (HRM cài bằng `EloquentDepartmentOccupancy`, nhân viên đã xoá mềm không tính; để Organization không đọc bảng `employees` trực tiếp, ranh giới module), và `ManageDepartments::delete(Department $department): void`: lấy khoá cây; nạp lại nút; còn phòng ban con chưa xoá thì `BusinessException('department_has_children', ..., 409)`; còn nhân viên chưa xoá (`employees` có `department_id` = nút, `deleted_at` null) thì `department_has_employees` 409; soft delete; audit `department.deleted` (oldValues `name`, `code`, `parent_id`). Route `DELETE /departments/{department}` (`permission:department.delete`), `destroy` trả 204 qua `forNode(..., 'department.delete', ...)`.

- [ ] **Bước 1: viết test đỏ:** `deletes an empty department softly and frees its code` (204, dòng còn trong bảng với `deleted_at`, tạo lại mã được, biến mất khỏi `GET /departments` và `/tree`); `refuses to delete a department with live children` (409 `department_has_children`) và `lets it go once the children are deleted`; `refuses to delete a department with employees` (409 `department_has_employees`; chèn nhân viên bằng `Fx::employee`), nhân viên đã xoá mềm thì không chặn; 403 ngoài scope; 404 cho nút đã xoá.
- [ ] **Bước 2:** chạy, mong đợi FAIL.
- [ ] **Bước 3:** cài; `@response` 204, 401, 403, 404, 409 (hai ví dụ).
- [ ] **Bước 4:** chạy, lint, mong đợi PASS; làm hỏng có chủ đích: bỏ kiểm nhân viên thì ca tương ứng đỏ.
- [ ] **Bước 5:** commit: `feat(organization): soft delete departments that are empty`.

---

### Task 6: Cây (`GET /departments/tree`)

**Files:** sửa controller, routes; tạo `DepartmentTreeResource.php`; test `tests/Auth/DepartmentTreeTest.php`.

**Interfaces:**
- Consumes: `DataScopeFilter::apply`, `ScopeColumns::departments()` (như `index`).
- Produces: `DepartmentController::tree(Request, DataScopeFilter): JsonResponse` (route `GET /departments/tree`, `permission:department.view`, khai báo **trước** các route `{department}`). Một truy vấn `Department::query()` đã áp scope, sắp theo `name` rồi `id`; dựng cây trong PHP; nút gốc là nút có `parent_id` null **hoặc có cha không nằm trong tập đã lấy**. Trả `{"data": [ {id, parent_id, name, code, children: [...]} ]}`, không có `meta`.

- [ ] **Bước 1: viết test đỏ:** `returns the whole tree for TENANT scope, siblings by name` (cây `HQ > (SALES > (NORTH > FIELD), SUPPORT)` lồng đúng, `SALES` trước `SUPPORT`); `makes the highest visible department a root for narrower scopes` (DEPARTMENT ở `SALES`: gốc `SALES`, `parent_id` vẫn là id của `HQ`; OWN: một nút không con); `hides a soft-deleted department` (chỉ kiểm nút đã xoá mềm biến mất; không kiểm nút con của nó vì `DELETE` đã chặn xoá cha khi còn con sống, nên không có trạng thái đó để cây ẩn); `returns an empty list for someone with no department`; `reads with a constant number of queries however big the tree is` (cùng mẫu `MemberListTest`: đóng băng đồng hồ, so danh sách câu SQL khi thêm 30 nút).
- [ ] **Bước 2:** chạy, mong đợi FAIL.
- [ ] **Bước 3:** cài; `@response` 200, 401, 403.
- [ ] **Bước 4:** chạy, lint, mong đợi PASS.
- [ ] **Bước 5:** commit: `feat(organization): add GET /departments/tree`.

---

### Task 7: Đồng thời và bảo mật

**Files:** tạo `tests/Auth/DepartmentConcurrencyTest.php`; sửa `CrossTenantRouteSweepTest.php`, `AuditTrailTest.php`, `AttackScenariosTest.php`, `PermissionRouteTest.php` nếu nó liệt kê route theo quyền.

**Interfaces:** Consumes: Task 2 đến 6. Produces: chỉ test.

- [ ] **Bước 1: viết test đỏ** `DepartmentConcurrencyTest.php` (nhóm `auth`, `tenant`, `sec`): mở một kết nối thứ hai (`DB::connectUsing('lock_holder', config('database.connections.pgsql_admin'))` hoặc tương đương), `BEGIN` rồi `SELECT pg_advisory_xact_lock(hashtext('departments:'||<tenant>))`; trên kết nối chính đặt `SET lock_timeout = '300ms'` rồi gọi `ManageDepartments::create` (có cha), `move`, `delete` trong ngữ cảnh tenant (`Tests\Support\TenantRun::as`): mỗi lần mong đợi `QueryException` với SQLSTATE `55P03` (chứng minh chúng chờ đúng khoá đó); `rename` thì chạy bình thường (không lấy khoá); sau `COMMIT` ở kết nối kia, lời gọi `move` chạy được. Dọn dẹp bắt buộc trong khối `finally`: `ROLLBACK`/đóng kết nối `lock_holder` và `SET lock_timeout = 0` trên kết nối chính, để test đỏ giữa chừng không làm treo khoá hay ảnh hưởng các test sau. Thêm ca `refuses A under B and B under A one after the other` (hai lệnh `move` nối tiếp: lệnh thứ hai 422 `department_cycle`).
- [ ] **Bước 2:** sweep chéo tenant: thêm `'department'` vào `ids` của `sweepWorld()` (phòng ban của workspace kia), thêm `departments` vào `SWEEP_TABLES`, thêm ba ca `PATCH api/v1/departments/{department}`, `POST api/v1/departments/{department}/move`, `DELETE api/v1/departments/{department}` vào `sweepCases()` (body hợp lệ nếu nút là của người gọi); chạy, mong đợi 404 và dòng bên kia không đổi.
- [ ] **Bước 3:** `AuditTrailTest.php`: một ca cho mỗi action `department.created|updated|moved|deleted` (người thực hiện, `resource_type = department`, đúng old/new). `AttackScenariosTest.php`: tiêm SQL qua `name`, `code`, `parent_id`; `X-Tenant-ID` của workspace khác kèm id phòng ban của workspace này: 404; mass assignment (`tenant_id`, `id`, `deleted_at` trong body bị bỏ qua).
- [ ] **Bước 4:** chạy `vendor/bin/pest --group=sec --group=tenant --group=rls`; mong đợi PASS. Làm hỏng có chủ đích: bỏ dòng lấy khoá khỏi `move` thì ca `55P03` đỏ.
- [ ] **Bước 5:** commit: `test(organization): cover concurrency, cross-tenant and audit for departments`.

---

### Task 8: Hợp đồng, đo hiệu năng, tài liệu, đóng task

**Files:** sửa `tests/Contract/ApiContractTest.php`; tạo `docs/evidence/P2-01/index.md`; sửa `docs/plan/phase-2-organization.md` (cả dòng P2-01 và mục P2-03), `docs/plan/p2-01-departments-ke-hoach.md`, và tài liệu kiến trúc nếu có nhắc API phòng ban.

- [ ] **Bước 1: ca hợp đồng đỏ:** trong `ApiContractTest.php` thêm `it('answers the department endpoints as documented')`: mỗi endpoint mới (`POST /departments`, `PATCH`, `POST .../move`, `DELETE`, `GET /departments/tree`) gọi bằng `expectDocumented` ở các status đã khai (201/200/204, 401, 403, 404, 409, 422); so trường của dòng bằng `itemFields($response->json('data'))` với `OpenApiSpec::dataFields(...)`; riêng `tree` so trường của nút gốc. Chạy `vendor/bin/pest --group=contract`; mong đợi đỏ nếu thiếu `@response`, rồi bổ sung cho đến khi PASS. Chạy lại ca `documents exactly the routes the API has` (OpenAPI phải sinh lại: `php artisan scribe:generate` theo cách dự án đang làm, xem README backend).
- [ ] **Bước 2:** làm hỏng có chủ đích cho hợp đồng: thêm một trường thừa vào `DepartmentResource` rồi chạy `--group=contract`, phải đỏ; khôi phục.
- [ ] **Bước 3:** đo trên `nexus_perf` (chạy `VACUUM ANALYZE` trước): `GET /departments/tree` trên workspace `perf-001` (1.365 phòng ban), `move` và `create` có khoá (thời gian giữ khoá), bằng kịch bản đo trong scratchpad gọi trực tiếp use case (không cần `PERF_USER_PASSWORD`). Ghi số vào `docs/evidence/P2-01/index.md` cùng số test và lệnh đã chạy.
- [ ] **Bước 4:** chạy bộ đầy đủ `vendor/bin/pest`, Pint, PHPStan, Deptrac; mong đợi toàn bộ PASS, ghi số test mới.
- [ ] **Bước 5:** cập nhật `phase-2-organization.md` (P2-01 thành `Xong` khi CI xanh, bằng chứng, và dòng cho P2-03: "kiểm phòng ban chưa xoá khi gán nhân viên"), đổi trạng thái trong `p2-01-departments-ke-hoach.md`, rồi commit: `docs: close P2-01 evidence` (đánh dấu "Xong" chỉ khi CI xanh và số test khớp máy local; nếu CI chưa chạy được thì ghi "xong local, chờ CI").

---

## Tự rà soát

- **Phủ đặc tả:** mục 2 chốt 1 (scope B: Task 2, 3, 4, 5; `coversTenant`: Task 1), chốt 2 (khoá: Task 2, 4, 5, 7), chốt 3 (move riêng: Task 4), chốt 4 (xoá rỗng: Task 5), chốt 5 (sửa name/code: Task 3), chốt 6 (cha xoá mềm: Task 2, 4); endpoint cây và gốc ảo: Task 6; thứ tự 404 → 403 → 422: Task 3, 4; audit: Task 2 đến 5 và 7; OpenAPI và hợp đồng: Task 8; không migration: ghi ở Kiến trúc.
- **Nhất quán tên:** `ManageDepartments::{create, rename, move, delete}`, `DepartmentAccess::{forCreate, forNode, forMove}`, `DataScopeFilter::coversTenant` dùng giống nhau ở mọi task.
- **Tỷ lệ:** mỗi task chỉ chốt chữ ký, quy tắc và test; thân hàm để người làm tự viết.
