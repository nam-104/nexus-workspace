# Bằng chứng P2-06 · Liên kết User - Employee

Trạng thái: **Xong (16/12/2026).** Đã fast-forward merge vào `main` ở `84564ba`; CI `main` run **`49714597794`** xanh toàn bộ (Backend, Frontend, e2e thật, e2e, webkit, firefox). Làm trên nhánh `feature/p2-06-user-employee-link` (tách từ `main` `d8642cd`), bốn bước theo [kế hoạch](../../plan/p2-06-user-employee-link-ke-hoach.md): 6.1 `d9076ff` (ràng buộc CSDL), 6.2 `823e758` (gán/gỡ hai chiều), 6.3 `22d4a66` (API và liên kết theo email khi chấp nhận lời mời), 6.4 (kiểm thử hợp đồng, bảo mật, ma trận quyền và tài liệu, commit cuối của nhánh). Mỗi bước đạt toàn bộ Pest và lint trên máy local trước khi commit; CI chạy một lượt khi nhánh được merge vào `main`.

## Làm gì

- **CSDL** (`2026_12_15_000001_add_user_employee_link_constraints.php`, khớp `docs/database/schema_core_identity.sql`):
  - Hai chỉ mục duy nhất một phần chỉ tính dòng chưa xoá mềm: `uq_tenant_users_employee (tenant_id, employee_id)` và `uq_employees_user (tenant_id, user_id)`. Cột mới `invitations.link_employee_by_email BOOLEAN NOT NULL DEFAULT FALSE`.
  - Trước khi tạo chỉ mục, migration đồng bộ dữ liệu cũ bằng quyền `nexus_rls_bypass` (FORCE RLS cũng ràng buộc chủ bảng): `employees.user_id` được ghi lại từ liên kết còn sống của `tenant_users`, con trỏ không còn thành viên sống thì xoá. Ba ca không quyết được nếu không đoán thì migration **dừng và in `tenant/id` các dòng đó** (tối đa 20): hai thành viên sống cùng một nhân viên; thành viên sống nối với nhân viên đã xoá mềm; nhân viên trỏ sang user khác với thành viên nối tới nó.
  - `TenantUser::$fillable` bỏ `employee_id`: chỉ luồng gán/gỡ được ghi cột này.
- **`Shared` mới**:
  - `Contracts/EmployeeAccountLink` (HRM cài ở `EloquentEmployeeAccountLink`) và DTO `EmployeeLinkTarget` (cài `ScopedRecord` để kiểm data scope): `lockForLinking`, `lockMatchingEmail`, `assignUser`, `clearUser`.
  - `DataScopeFilter::coversForUser(userId, permission, record)` (Authorization cài trong `DataScopeEvaluator`, dùng chung `reaches()` với `covers()`): hỏi scope của một người khi không có `Request` của họ, dùng ở route công khai chấp nhận lời mời.
- **Khoá và thứ tự khoá**: mọi luồng khoá **dòng thành viên trước, dòng nhân viên sau**. `ManageEmployees::delete()` khoá dòng nhân viên rồi mới hỏi `EmployeeMembership::isLinked()`, nên gán và xoá cùng một nhân viên chờ nhau thay vì chéo nhau, và không có chu trình chờ.
- **Use case** `ManageMemberEmployeeLink` (module Tenant): `link()` và `unlink()`, đủ mã lỗi mục 4.3 của kế hoạch; nhân viên ngoài scope `employee.view` của người gán trả cùng `422 employee_not_found` như nhân viên không tồn tại; người không giữ `employee.view` ở bất kỳ scope nào bị `403`; bắt `23505` từ hai chỉ mục làm lớp phòng thủ cuối; ghi audit `member.employee_linked`, `member.employee_unlinked`.
- **Xoá và khôi phục thành viên** (`TenantUserObserver`): sự kiện `deleted` dọn `employees.user_id` trong cùng transaction (chạy sau khi dòng thành viên đã cập nhật nên giữ đúng thứ tự khoá); sự kiện `restoring` đặt `employee_id = null` khi dòng đang bị xoá mềm, để thành viên quay lại ở trạng thái chưa liên kết. Dòng đã xoá giữ con trỏ làm dấu vết. Lệnh `E2eRevokeMembershipCommand` đổi từ xoá bằng query sang xoá từng dòng trong transaction, vì xoá bằng query bỏ qua sự kiện model.
- **API** (module Tenant):
  - `PUT /api/v1/members/{user}/employee` (`employee_id`): `member.update`, thêm `employee.view` phủ tới nhân viên; `200 {user_id, employee_id}`.
  - `DELETE /api/v1/members/{user}/employee`: `member.update`; `204`; mọi trạng thái thành viên và nhân viên đều gỡ được; không xoá `User`, không xoá `Employee`.
  - `{user}` là `id` của thành viên trong danh sách (user id). Thứ tự lỗi: 401, 403, 404 (không phải thành viên sống của workspace, kể cả thành viên của workspace khác), 422 kiểm body, rồi các mã nghiệp vụ. Thành viên không tồn tại luôn ra 404, không lộ qua 422.
  - `GET /api/v1/members` trả thêm `employee_id` (chỉ id).
- **Lời mời**: `POST /api/v1/invitations` nhận `link_employee_by_email` (mặc định `false`); đòi thêm `member.update` và `employee.view`, thiếu thì 403; cờ được lưu, trả trong `InvitationResource`, ghi vào audit và giữ nguyên khi gửi lại. Khi chấp nhận, `AcceptInvitation` tìm nhân viên theo email (chữ thường) và kiểm lại ngay lúc đó: người mời còn giữ `member.update`, nhân viên chưa nghỉ và chưa gắn ai, người mời còn `employee.view` phủ tới nhân viên (qua `coversForUser`). Thiếu điều kiện nào thì **vẫn chấp nhận lời mời**, không gắn, ghi `invitation.employee_link_skipped` kèm `reason` (`no_matching_employee`, `employee_terminated`, `employee_already_linked`, `inviter_cannot_link`, `inviter_cannot_reach_employee`).
- **Frontend**: kiểu `Member` thêm `employee_id: string | null`; fixture Vitest cập nhật. Chưa có giao diện quản lý liên kết (P2-11).

## Điều lệch hoặc giới hạn cần nhớ

- **Dọn chiều ngược bằng observer, không gọi tay**: kế hoạch ghi "dọn khi xoá mềm `TenantUser`" ở tầng ứng dụng; đã đặt thành observer để mọi đường xoá qua model (kể cả của P2-07 và P2-11 sau này) đều tự dọn. Giới hạn: xoá bằng query builder bỏ qua sự kiện model nên không được dùng; ghi ở docblock của observer.
- **Lỗ hổng `restore()` đã vá trước khi commit 6.2**: nếu chỉ dọn lúc xoá, khôi phục dòng đã xoá sẽ làm sống lại `employee_id` cũ trong khi `employees.user_id` đang `NULL`, nhân viên có thể đã bị xoá hoặc gắn người khác (vỡ bất biến hoặc nổ `23505`). `restoring` chỉ tác động khi dòng thực sự đang bị xoá mềm; `restore()` trên dòng chưa từng xoá không đổi gì.
- **`DELETE` trả 204** (như các `DELETE` khác của API), `PUT` trả `{user_id, employee_id}` thay vì `MemberResource` (kế hoạch cho phép cả hai).
- **Kiểm body sau khi tìm thành viên** (404 trước 422): `FormRequest` sẽ kiểm body trước, nên controller dùng `Request::validate` sau khi tìm thành viên.
- **Fixture phải theo bất biến hai chiều**: `SchemaFixtures::membership()` đồng bộ `employees.user_id`; thêm `SchemaFixtures::releaseEmployee()`, `SchemaFixtures::rollbackFrom()` (không viết cứng số bước rollback) và tham số `takeOver` của `ScopeFixtures::person()` cho các test tạo người mới mỗi vòng; vài chỗ test gán trùng một nhân viên cho nhiều người đã đổi sang không có nhân viên hoặc nhân viên khác. `LargeDataset` (`perf:seed`) ghi cả hai chiều.
- **Các lớp phòng thủ dư đã ghi nhận khi làm hỏng có chủ đích** (bỏ riêng một lớp không đổi kết quả):
  - Middleware `human` trên hai route mới: `permission:member.update` đã từ chối token tích hợp (403) nên `human` là lớp thứ hai, giữ cho đồng nhất với các route khác.
  - Bắt `23505` ở `link()` đổi thành 409 cùng mã với kiểm trước, nên bỏ kiểm `employee_already_linked` bằng tay không đổi kết quả nhìn từ ngoài.
  - `FormRequest` của `POST/PATCH /employees` chỉ cho qua các trường được phép nên `user_id` trong body không tới được model; riêng `Employee::$fillable` không chứa `user_id` được giữ bằng một test đơn vị (xem bảng làm hỏng).
- **Chưa làm**: giao diện quản lý liên kết và màn hình mời (P2-11); tự đình chỉ thành viên khi nhân viên nghỉ việc (P2-07).

## Kiểm danh sách bắt buộc (mục 6 `00-nguyen-tac-va-kiem-thu.md`)

- **`Shared/` mới**: `EmployeeAccountLink` và `EmployeeLinkTarget` là hợp đồng Tenant → HRM, `coversForUser` mở rộng hợp đồng Authorization đã có; Deptrac và arch test 0 vi phạm; đã cập nhật [shared-foundation.md](../../architecture/shared-foundation.md).
- **Bảng và cột mới**: không có bảng mới; hai chỉ mục duy nhất đều bắt đầu bằng `tenant_id`; cột `invitations.link_employee_by_email` nằm trong bảng đã có RLS `FORCE`.
- **Endpoint mới**: hai route có `{user}` có mặt trong `CrossTenantRouteSweepTest` (404 chéo tenant, không đổi dữ liệu); `AttackScenariosTest` kiểm id nhân viên của workspace khác, SQL, `X-Tenant-ID` giả và gán lén `employee_id`/`user_id`; `RbacMatrixTest` kiểm ma trận quyền; `ApiContractTest` kiểm mọi mã trạng thái.
- **Tác vụ nền mới**: không có.

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Schema/UserEmployeeLinkSchemaTest.php` (mới) | Chặn trùng hai chiều và cho gán lại sau khi xoá mềm; composite FK chéo workspace; cột mới mặc định `false`; migration đồng bộ dữ liệu cũ và dừng ở ba ca không quyết được; `$fillable` của `TenantUser` và `Employee` | 10 |
| `tests/Auth/MemberEmployeeLinkTest.php` (mới) | Use case: từng nhánh thành công và lỗi, scope hẹp, `403` khi không có `employee.view`; xoá và khôi phục thành viên; chuỗi ngẫu nhiên 240 bước (gán, gỡ, xoá/khôi phục/vào lại thành viên, xoá nhân viên, cho nghỉ, phục hồi, tuyển mới) với bất biến hai chiều kiểm sau **mỗi** bước; tranh chấp khoá bằng kết nối thứ hai (`FOR KEY SHARE`) | 15 |
| `tests/Auth/MemberEmployeeLinkApiTest.php` (mới) | HTTP: 200/204, 401, 403 (kể cả token tích hợp), 404 trước 422, từng mã 409/422, nhân viên ngoài scope cùng body với nhân viên không tồn tại, audit, `OWN`/`DEPARTMENT`/`TEAM` có hiệu lực khi gán và mất khi gỡ, `employee_id` trong `GET /members` | 15 |
| `tests/Auth/InvitationAcceptTest.php` | Liên kết theo email lúc chấp nhận: gắn thành công, không cờ thì không gắn, 10 ca bỏ qua có lý do, người mời phạm vi `DEPARTMENT` | +13 |
| `tests/Auth/InvitationApiTest.php` | Cờ `link_employee_by_email`: mặc định, lưu và giữ khi gửi lại, 403 khi thiếu quyền, 422 khi sai kiểu | +7 |
| `tests/Auth/CrossTenantRouteSweepTest.php` | Hai route mới trả 404 chéo tenant và không đổi dữ liệu | +2 |
| `tests/Auth/AttackScenariosTest.php` | Nhân viên của workspace khác (422 `employee_not_found`, cùng body với nhân viên không tồn tại), thành viên của workspace khác (404), SQL ở `employee_id` và `{user}`, `X-Tenant-ID` giả trên `PUT`/`DELETE`, gán lén `employee_id`/`user_id`/`tenant_id` qua body lời mời, nhân viên (tạo/sửa) và chấp nhận lời mời | +8 |
| `tests/Auth/RbacMatrixTest.php` | `PUT` cần đồng thời `member.update` và `employee.view`, `DELETE` chỉ cần `member.update`, token tích hợp 403, ẩn danh 401; lời mời có cờ cần thêm `member.update` và `employee.view` | +2 |
| `tests/Contract/ApiContractTest.php` | Mọi mã trạng thái và `itemFields` của `PUT`/`DELETE /members/{user}/employee`, cộng ca 403 của `POST /invitations` có cờ | +1 |
| `tests/Auth/MemberListTest.php`, `InvitationApiTest.php` | Danh sách trường bắt buộc thêm `employee_id` và `link_employee_by_email` | (cập nhật) |
| `tests/Auth/DataScopeTest.php`, `TeamScopeTest.php`, `DepartmentTreeTest.php`, `ScopedListsTest.php`, `Contract/ApiContractTest.php`, `FactoriesTest.php`, `PerfSeedCommandTest.php`, `InvitationSchemaTest.php` | Theo bất biến mới (xem mục "Điều lệch"); `PerfSeedCommandTest` kiểm `perf:seed` ghi hai chiều | (cập nhật) |

**Kết quả:** backend `vendor/bin/pest` **1694 test đạt, 9000 assertion** (cơ sở trước P2-06 là 1621); Pint (`--test`), PHPStan (level 8, 0 lỗi), Deptrac (0 vi phạm) sạch; Vitest 1116/1116 và `vue-tsc` sạch.

### Làm hỏng có chủ đích (mỗi lần phải đỏ, rồi khôi phục)

- **Bước 6.1 (9 phép, 9 bị bắt):** bỏ từng chỉ mục duy nhất; chỉ mục không loại dòng xoá mềm; bỏ đồng bộ chiều nhân viên; bỏ dọn con trỏ mồ côi; bỏ chặn ba ca không quyết được; đổi mặc định cột mới; trả `employee_id` vào `$fillable`; bỏ ghi hai chiều ở `LargeDataset`.
- **Bước 6.2 (15 phép, 15 bị bắt):**
  - Bỏ đăng ký observer, observer không làm gì, bỏ `restoring`, `restoring` xoá cả liên kết của dòng đang sống.
  - Bỏ khoá hàng nhân viên ở `ManageEmployees::delete`; đọc thành viên hoặc nhân viên không khoá; bỏ ghi hoặc gỡ chiều nhân viên.
  - Bỏ kiểm scope, bỏ kiểm `employee.view`, cho phép nhân viên đã nghỉ, thành viên `INVITED`, gán lần hai, gỡ khi chưa liên kết.
  - Lần đầu hai phép về khoá hàng nhân viên sống sót vì test giữ `FOR UPDATE` làm `UPDATE` phía sau cũng tự chờ; đổi sang giữ `FOR KEY SHARE` thì bị bắt.
- **Bước 6.3 (13 phép, 13 bị bắt):** gắn dù không có cờ; bỏ kiểm `member.update` của người mời; bỏ kiểm scope của người mời; gắn nhân viên đã nghỉ hoặc đã gắn; bỏ audit bỏ qua; bỏ ghi chiều nhân viên; `coversForUser` luôn đúng; bỏ kiểm quyền khi mời; quên lưu cờ; kiểm body trước khi tìm thành viên; route thiếu `member.update`; giấu cờ trong `InvitationResource`.
- **Bước 6.4 (9 phép, 8 bị bắt, 1 là lớp dư):**
  - Bị bắt ngay: `PUT` không hỏi `employee.view`; route không có `permission`; `employee_id` không cần là uuid (5 test đỏ); mời không kiểm quyền cho cờ; mời chỉ hỏi `member.update`; thành viên không có ra 409 thay vì 404.
  - `TenantUser::$fillable` nhận `employee_id`: không đỏ ở ba file kiểm thử của bước này nhưng bị `UserEmployeeLinkSchemaTest` bắt.
  - `Employee::$fillable` nhận `user_id`: lần đầu không test nào bắt (chỉ `FormRequest` chặn), đã thêm test đơn vị vào `UserEmployeeLinkSchemaTest` rồi bị bắt.
  - Lớp dư: bỏ `human` trên route (vì `permission:` đã từ chối token tích hợp), đã ghi ở mục "Điều lệch".

## Việc còn lại

- Giao diện quản lý liên kết và màn hình mời: P2-11.
- Tự đình chỉ thành viên khi nhân viên nghỉ việc: P2-07 (cần liên kết này).
- Chưa thử migration trên dữ liệu thật của một workspace đang chạy: chỉ thử trên CSDL test với ba ca bị chặn và ca đồng bộ.
