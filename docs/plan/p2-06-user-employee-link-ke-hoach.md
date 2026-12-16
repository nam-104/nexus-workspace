# Kế hoạch P2-06 · Liên kết User – Employee

> Trạng thái: **Xong (16/12/2026): đã vào `main`, CI run `49714597794` xanh.** Kế hoạch đã duyệt ngày 14/12/2026 (3 điểm thiết kế ở mục 7). P2-05 đã đóng `Xong` ở `main` trước khi tách nhánh. Điều khác so với bản kế hoạch này ghi ở mục 8; bằng chứng ở [docs/evidence/P2-06/index.md](../evidence/P2-06/index.md).

## 1. Mục tiêu và phạm vi

Thiết lập và duy trì liên kết một–một trong phạm vi từng workspace giữa thành viên (`tenant_users`) và hồ sơ nhân sự (`employees`), với `tenant_users.employee_id` là nguồn chính và `employees.user_id` là cột tham chiếu ngược luôn được đồng bộ trong cùng một transaction. Liên kết này mở khoá việc áp dụng thực tế các Data Scope `OWN`, `TEAM`, `DEPARTMENT` cho người dùng thật và là điều kiện tiên quyết của **P2-07 (Offboarding tự động)** và **P2-11 (Giao diện mời & quản lý thành viên)**.

- **Làm:**
  - Ràng buộc duy nhất một–một ở tầng CSDL cho cả hai chiều (`tenant_users.employee_id` và `employees.user_id` trên các dòng chưa xoá mềm); khoá mass-assignment `employee_id` trên `TenantUser`.
  - Hợp đồng `Shared\Contracts\EmployeeAccountLink` (HRM cài đặt) để đồng bộ `employees.user_id` và khoá hàng an toàn mà không phá ranh giới module Tenant ↔ HRM.
  - API gán và gỡ liên kết trên module Tenant (`PUT` và `DELETE /api/v1/members/{user}/employee`), trả thêm `employee_id` trong `GET /api/v1/members`.
  - Tuỳ chọn `link_employee_by_email` (boolean, mặc định `false`) trên `POST /api/v1/invitations` để tự động liên kết với hồ sơ nhân viên trùng email khi người được mời chấp nhận lời mời (`POST /api/v1/invitations/accept`).
  - Bộ test bất biến hai chiều (property/invariant test qua chuỗi thao tác), test đua đồng thời (gán trùng, gán đua với xoá nhân viên), route sweep, kịch bản tấn công, hợp đồng OpenAPI và ma trận RBAC.
- **Không làm:**
  - Tự động đình chỉ `TenantUser` hoặc thu hồi token khi nhân viên chuyển sang `TERMINATED` (thuộc **P2-07**).
  - Đình chỉ / khôi phục / xoá thành viên qua API riêng và giao diện quản lý liên kết (thuộc **P2-07** / **P2-11**).

## 2. Hiện trạng đã đọc

- **CSDL ([schema_core_identity.sql](../database/schema_core_identity.sql)):**
  - `tenant_users.employee_id` đã có composite FK `fk_tenant_users_employee (tenant_id, employee_id) -> employees(tenant_id, id)` và chỉ mục thường `idx_tenant_users_tenant_employee`. **Chưa có** partial unique index chặn hai thành viên cùng trỏ tới một nhân viên.
  - `employees.user_id` đã có FK `REFERENCES users(id) ON DELETE SET NULL` và chỉ mục thường `idx_employees_user`. **Chưa có** partial unique index chặn hai nhân viên cùng workspace trỏ tới một `user_id`.
- **Model & ranh giới module:**
  - `Employee` (module HRM) đã loại `user_id` khỏi `$fillable`, nhưng `TenantUser` (module Tenant) vẫn để `'employee_id'` trong `$fillable` (chưa có nơi nào trong `app/` dùng mass-assignment cho cột này nên gỡ an toàn).
  - Đã có sẵn 2 contract đọc một chiều: `MemberEmployee::employeeIdOf(tenantId, userId)` (chỉ trả `employee_id` khi membership `ACTIVE` và chưa xoá mềm, không cache qua request) và `EmployeeMembership::isLinked(employeeId)` (HRM hỏi trước khi xoá mềm nhân viên, trả 409 `employee_linked_to_member`).
  - `ManageEmployees::delete()` hiện kiểm `isLinked()` nhưng chưa `lockForUpdate()` dòng `employees`, nên nếu gán liên kết chạy song song có thể tạo con trỏ tới nhân viên vừa xoá mềm.

## 3. Endpoint và thay đổi hợp đồng API

| Endpoint | Quyền | Ghi chú |
| :--- | :--- | :--- |
| `GET /api/v1/members` | `member.view` | Có sẵn. Thêm trường `employee_id: string \| null` vào từng phần tử của `MemberResource` (đọc thẳng từ `tenant_users.employee_id`, 0 truy vấn phụ). Cập nhật kiểu `Member` ở `frontend/src/modules/members/types.ts`. |
| `PUT /api/v1/members/{user}/employee` | `member.update` + `employee.view` (phủ tới nhân viên đích) | Body `{"employee_id": "<uuid>"}`. Gán liên kết hai chiều cho thành viên `{user}` (`user_id` của thành viên trong workspace). Trả `200` với `MemberResource` (hoặc `{user_id, employee_id}`). Audit `member.employee_linked`. |
| `DELETE /api/v1/members/{user}/employee` | `member.update` | Gỡ liên kết hai chiều của thành viên `{user}` (không xoá `User`, không xoá `Employee`). Nếu thành viên tồn tại nhưng đang không có liên kết: trả `409 member_not_linked` (hoặc xử lý rõ, xem 4.3). Audit `member.employee_unlinked`. |
| `POST /api/v1/invitations` | `member.invite` (+ `member.update` khi `link_employee_by_email = true`) | Thêm trường tuỳ chọn `link_employee_by_email` (boolean, mặc định `false`); trả thêm trường này trong `InvitationResource`. |
| `POST /api/v1/invitations/accept` | Công khai (token) | Khi `invitation.link_employee_by_email = true`, thử tự liên kết với nhân viên chưa xoá mềm, chưa `TERMINATED`, chưa gắn ai và có `lower(email) = invitation.email` nếu người mời vẫn còn đủ quyền (xem 4.4). |

## 4. Thiết kế kỹ thuật và phản biện các ca biên

### 4.1 Ràng buộc CSDL và bất biến hai chiều

- **Hai partial unique index mới:**
  - `CREATE UNIQUE INDEX uq_tenant_users_employee ON tenant_users (tenant_id, employee_id) WHERE deleted_at IS NULL AND employee_id IS NOT NULL;`
  - `CREATE UNIQUE INDEX uq_employees_user ON employees (tenant_id, user_id) WHERE deleted_at IS NULL AND user_id IS NOT NULL;`
- **Bất biến bắt buộc tại mọi thời điểm sau commit:**
  Với mọi `tenant_id`: tập các cặp `(user_id, employee_id)` từ `tenant_users WHERE deleted_at IS NULL AND employee_id IS NOT NULL` **phải trùng khít** với tập các cặp `(user_id, id)` từ `employees WHERE deleted_at IS NULL AND user_id IS NOT NULL`.
- Khi một dòng `employees` hoặc `tenant_users` bị xoá mềm:
  - Xoá mềm `Employee` đã bị chặn sẵn bởi `409 employee_linked_to_member` khi còn `TenantUser` sống trỏ tới.
  - Xoá mềm `TenantUser` (hiện tại ở `ManageInvitations::revoke`, và sau này khi gỡ thành viên) phải dọn `employees.user_id = NULL` trong cùng transaction nếu `employee_id !== null`.

### 4.2 Hợp đồng chéo module và thứ tự khoá chống deadlock / race

- Thêm `App\Shared\Contracts\EmployeeAccountLink` (do HRM cài đặt qua `EloquentEmployeeAccountLink`):
  - `lockForLinking(string $employeeId): ?EmployeeLinkTarget` — đọc dòng `employees` chưa xoá mềm trong tenant hiện tại bằng `SELECT ... FOR UPDATE`, trả DTO/mảng gồm `id`, `department_id`, `status`, `user_id` (và `ScopedRecord` hoặc thông tin để kiểm `DataScopeFilter::covers`), hoặc `null` nếu không tồn tại / đã xoá mềm.
  - `assignUser(string $employeeId, string $userId): void` — đặt `employees.user_id = $userId` (dùng `forceFill`, không qua `$fillable`).
  - `clearUser(string $employeeId, ?string $expectedUserId = null): void` — đặt `employees.user_id = NULL` (kèm điều kiện trên dòng chưa xoá mềm).
  - `lockMatchingEmailForInvite(string $email): ?EmployeeLinkTarget` — tìm nhân viên chưa xoá mềm có `lower(email) = $email` bằng `FOR UPDATE`, phục vụ tự liên kết lúc `accept`.
- **Thứ tự khoá cố định trong mọi transaction:** luôn khoá **`tenant_users` trước → `employees` sau**.
  - Ở `ManageEmployees::delete()`: bổ sung `Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail()` trước khi gọi `EmployeeMembership::isLinked()`. Vì `delete()` chỉ khoá `employees` rồi đọc `tenant_users` (không khoá `tenant_users`), không có chu trình chờ ngược chiều nên **không xảy ra deadlock**, đồng thời chặn tuyệt đối race gán liên kết vào nhân viên đang bị xoá.

### 4.3 Quy tắc nghiệp vụ và mã lỗi khi gán / gỡ thủ công (user đã chốt)

Thứ tự kiểm tra trên `PUT /api/v1/members/{user}/employee`:
1. Chưa đăng nhập: `401`; token tích hợp hoặc thiếu `member.update`: `403 forbidden`.
2. `{user}` không phải thành viên chưa xoá mềm của workspace (hoặc thuộc workspace khác): `404 not_found`.
3. Kiểm định dạng body (`employee_id` bắt buộc, kiểu UUID): `422 validation_failed`.
4. Khoá dòng `tenant_users` (`FOR UPDATE`):
   - Thành viên đang ở trạng thái `INVITED`: `409 member_not_active` (chưa chấp nhận vào workspace).
   - Thành viên đã gắn sẵn nhân viên (kể cả chính nhân viên đó hay nhân viên khác): `409 member_already_linked` (phải gỡ liên kết cũ bằng `DELETE` trước rồi mới gán nhân viên mới, tránh bấm nhầm chuyển nhầm hồ sơ nhân sự/lương).
5. Khoá dòng `employees` qua `EmployeeAccountLink::lockForLinking($employeeId)`:
   - Không thấy (không tồn tại, đã xoá mềm, hoặc thuộc workspace khác): `422 employee_not_found`.
   - Người gọi không có quyền `employee.view` phủ tới bản ghi nhân viên này (`DataScopeFilter::covers`): `403 forbidden` (người không được phép xem nhân viên ở phòng ban khác không được phép gán tài khoản vào nhân viên đó). *Lưu ý bảo mật:* nếu `employee_id` thuộc workspace khác thì RLS làm bước `lockForLinking` trả `null` → `422 employee_not_found`; để người không có quyền xem trong cùng workspace không phân biệt được "nhân viên phòng khác tồn tại" (403) với "UUID bịa" (422), nếu người gọi thậm chí không giữ `employee.view` ở bất kỳ scope nào thì trả `403` ngay từ đầu; nếu giữ `employee.view` ở scope hẹp mà mục tiêu nằm ngoài scope thì trả `422 employee_not_found` (giống hệt không tồn tại, không lộ sự tồn tại ngoài scope!).
   - Nhân viên có `status === 'TERMINATED'`: `422 employee_terminated`.
   - Nhân viên đã có `user_id !== null` (hoặc có `TenantUser` khác trỏ tới): `409 employee_already_linked`.
6. Ghi `tenant_users.employee_id = $employeeId`, `employees.user_id = $userId`, ghi audit `member.employee_linked` (`new_values: {user_id, employee_id}`). Bắt `QueryException 23505` từ hai partial unique index làm lớp phòng thủ cuối để đổi sang `409` tương ứng.

Thứ tự kiểm tra trên `DELETE /api/v1/members/{user}/employee`:
1. Chưa đăng nhập: `401`; token tích hợp hoặc thiếu `member.update`: `403`.
2. `{user}` không phải thành viên chưa xoá mềm của workspace: `404 not_found`.
3. Khoá dòng `tenant_users` (`FOR UPDATE`): nếu `employee_id === null` thì trả `409 member_not_linked`.
4. Khoá dòng `employees`, đặt `tenant_users.employee_id = null` và `employees.user_id = null`, ghi audit `member.employee_unlinked` (`old_values: {user_id, employee_id}`). Cho phép gỡ ở mọi trạng thái thành viên (`ACTIVE`, `SUSPENDED`) và mọi trạng thái nhân viên (kể cả `TERMINATED` hoặc nhân viên đã lỡ bị xoá mềm trước đây). Gỡ liên kết không xoá `User` và không đổi trạng thái thành viên.

### 4.4 Tự liên kết khi chấp nhận lời mời (kiểm lại quyền người mời lúc `accept` — chống TOCTOU)

- Khi gọi `POST /api/v1/invitations` với `link_employee_by_email: true`:
  - Ngoài `member.invite`, người mời bắt buộc phải giữ `member.update` và `employee.view` (thiếu thì `403 forbidden`).
  - Lưu `invitations.link_employee_by_email = true`.
- Khi người được mời gọi `POST /api/v1/invitations/accept`:
  - Việc chuyển `INVITED` → `ACTIVE` và cấp role diễn ra như P2-05.
  - Nếu `link_employee_by_email === true`:
    1. Kiểm lại `invited_by_user_id` tại thời điểm `accept` vẫn còn là thành viên hoạt động giữ `member.update`.
    2. Tìm nhân viên bằng `lockMatchingEmailForInvite($invitation->email)`.
    3. Nhân viên phải tồn tại, chưa `TERMINATED`, chưa gắn với ai (`user_id === null`), và người mời (`invited_by_user_id`) vẫn có `employee.view` phủ tới nhân viên đó tại thời điểm `accept` (phòng trường hợp trong lúc chờ chấp nhận, nhân viên đã chuyển sang phòng ban ngoài phạm vi của người mời).
    4. Nếu thoả đủ: gán hai chiều `tenant_users.employee_id` + `employees.user_id` và ghi audit `member.employee_linked` (`source: 'invitation'`, `invitation_id`).
    5. Nếu bất kỳ điều kiện nào không thoả (không có hồ sơ trùng email, nhân viên đã nghỉ việc, đã gắn người khác, hoặc người mời mất quyền): **không làm thất bại việc chấp nhận lời mời**, bỏ qua bước gắn và ghi audit `invitation.employee_link_skipped` kèm `reason` (cùng triết lý với `invitation.roles_skipped` của P2-05).

## 5. Các bước triển khai (khi bắt đầu làm)

| Bước | Việc | Kiểm tra |
| :-- | :--- | :--- |
| **6.1** | Migration thêm `uq_tenant_users_employee`, `uq_employees_user` và `invitations.link_employee_by_email`; cập nhật `schema_core_identity.sql`; bỏ `employee_id` khỏi `TenantUser::$fillable`. | `SchemaMatchesReferenceTest`, `MigrationLifecycleTest`, test ràng buộc 1–1 ở DB (chặn trùng khi còn sống, cho phép lại sau khi xoá mềm), test composite FK chặn liên kết chéo tenant. |
| **6.2** | Contract `EmployeeAccountLink` + cài đặt ở HRM; thêm `lockForUpdate` vào `ManageEmployees::delete()`; UseCase `ManageMemberEmployeeLink` ở module Tenant; dọn chiều ngược khi xoá mềm `TenantUser`. | Test bất biến hai chiều trên chuỗi thao tác ngẫu nhiên (tạo nhân viên trước → mời → gán → gỡ → gán người khác → xoá nhân viên); test đồng thời 2 kết nối (gán trùng 1 nhân viên, gán đua với xoá nhân viên). |
| **6.3** | Endpoint `PUT`/`DELETE /api/v1/members/{user}/employee`; thêm `employee_id` vào `MemberResource` (+ cập nhật `Member` type ở FE); nối `link_employee_by_email` vào `POST /invitations` và `POST /invitations/accept`. | Feature test đủ các nhánh 200/401/403/404/409/422, audit log, kiểm tra chéo với `DataScopeEvaluator` (`OWN`, `TEAM`, `DEPARTMENT` có hiệu lực và mất hiệu lực ngay khi gán/gỡ), kiểm tra TOCTOU lúc `accept`. |
| **6.4** | Thêm route mới vào `CrossTenantRouteSweepTest`, `AttackScenariosTest`, `ApiContractTest`, `RbacMatrixTest`; chạy Vitest FE; làm hỏng có chủ đích; viết `docs/evidence/P2-06/index.md` và cập nhật `phase-2-organization.md`. | Toàn bộ Pest, Pint, PHPStan level 8, Deptrac, Vitest xanh. |

## 6. Rủi ro và điểm đã xử lý trong thiết kế

- **Lộ sự tồn tại nhân viên ngoài scope qua mã lỗi:** người có `member.update` nhưng `employee.view` chỉ ở `DEPARTMENT` nếu nhận `403` cho nhân viên phòng khác và `422` cho UUID không tồn tại sẽ dò được UUID nào có thật. Đã xử lý ở 4.3 mục 5: mục tiêu ngoài scope trả cùng `422 employee_not_found` như không tồn tại; chỉ trả `403` khi người gọi không giữ `employee.view` ở bất kỳ scope nào.
- **TOCTOU giữa thời điểm mời và chấp nhận:** đã xử lý ở 4.4 bằng cách kiểm lại `member.update` và scope `employee.view` của `invited_by` ngay trong transaction `accept`.
- **Thay đổi shape `GET /api/v1/members`:** thêm `employee_id` sẽ làm `ApiContractTest` (so `itemFields` của `/members`) kiểm tra bắt buộc docblock `@response 200` của `MemberController::index` phải cập nhật đồng bộ.

## 7. Đã chốt với user (14/12/2026)

1. **Quyền gán/gỡ liên kết:** cả gán và gỡ đều cần `member.update`; khi gán đòi thêm người gọi có `employee.view` phủ tới nhân viên được gán.
2. **Tự liên kết khi chấp nhận lời mời:** dùng cờ tuỳ chọn `link_employee_by_email` (boolean, mặc định `false`) khi tạo lời mời (đòi người mời có `member.update` + `employee.view`); khi `accept` nếu hồ sơ khớp và hợp lệ thì tự gắn, nếu không khớp/đã gắn người khác thì vẫn cho `accept` thành công.
3. **Trạng thái khi gán thủ công:** chặn gán cho thành viên đang `INVITED` (`409 member_not_active`), chặn gán vào nhân viên `TERMINATED` (`422 employee_terminated`), muốn đổi nhân viên phải gỡ liên kết cũ trước (`409 member_already_linked` / `employee_already_linked`), và gỡ liên kết (`DELETE`) cho phép ở mọi trạng thái.

## 8. Điều khác so với kế hoạch khi triển khai (16/12/2026)

1. **Migration có bước đồng bộ dữ liệu cũ** (mục 4.1 chưa nói tới): ghi lại `employees.user_id` từ liên kết còn sống, dọn con trỏ mồ côi, và dừng có nêu rõ dòng nào ở ba ca không quyết được nếu không đoán (hai thành viên sống một nhân viên, thành viên sống nối nhân viên đã xoá, nhân viên trỏ sang user khác).
2. **Dọn chiều ngược bằng `TenantUserObserver`** thay vì gọi tay ở từng đường xoá (mục 4.1): sự kiện `deleted` nhả nhân viên, sự kiện `restoring` đặt `employee_id = null` cho dòng đang bị xoá mềm (nếu không, khôi phục làm sống lại con trỏ cũ trong khi `employees.user_id` đang `NULL`). Xoá bằng query builder bỏ qua sự kiện model nên không được dùng; `E2eRevokeMembershipCommand` đã đổi theo.
3. **`DataScopeFilter::coversForUser(userId, permission, record)`** thêm vào hợp đồng để route công khai `accept` kiểm lại scope của người mời mà không dựng `Request` giả (mục 4.4).
4. **Hợp đồng `EmployeeAccountLink`** có thêm DTO `EmployeeLinkTarget` (cài `ScopedRecord`); `lockMatchingEmailForInvite` đổi tên thành `lockMatchingEmail`.
5. **Giao diện của API**: `DELETE` trả `204`; `PUT` trả `{user_id, employee_id}`; `{user}` là user id của thành viên (đúng `id` trong danh sách); body được kiểm sau khi tìm thành viên để thành viên không có luôn ra `404` trước `422`.
6. **Lý do bỏ qua lúc chấp nhận** là năm mã: `no_matching_employee`, `employee_terminated`, `employee_already_linked`, `inviter_cannot_link` (người mời không còn là thành viên hoạt động giữ `member.update`), `inviter_cannot_reach_employee`.
7. **Fixture và dữ liệu seed** theo bất biến hai chiều (`SchemaFixtures`, `ScopeFixtures`, `LargeDataset`), và vài test gán trùng một nhân viên cho nhiều người đã sửa; `ManageEmployees::delete()` khoá hàng nhân viên như mục 4.2.
