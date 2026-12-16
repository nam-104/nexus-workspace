# Bằng chứng P2-07 · Offboarding tự động

Trạng thái: **Xong (16/12/2026).** Đã fast-forward merge vào `main` ở `98a01dc`; CI `main` run **`49759460046`** xanh (Backend, Frontend e2e thật; các job frontend khác bỏ qua vì không đổi `frontend/`). Làm trên nhánh `feature/p2-07-offboarding` (tách từ `main` `f73779c`), ba bước theo [kế hoạch](../../plan/p2-07-offboarding-ke-hoach.md): 7.1 `cbe11cc` (cột lý do đình chỉ, hợp đồng `MemberOffboarding`, hợp đồng `PermissionCache`), 7.2 `871bca4` (nối vào `ManageEmployees::changeStatus`), 7.3 (kiểm thử hợp đồng, bảo mật, ma trận quyền và tài liệu, commit cuối của nhánh). Mỗi bước đạt toàn bộ Pest và lint trên máy local trước khi commit; CI chạy một lượt khi nhánh được merge vào `main`.

## Làm gì

- **CSDL** (`2026_12_16_000001_add_suspension_reason_to_tenant_users.php`, khớp `docs/database/schema_core_identity.sql`): `tenant_users.suspension_reason VARCHAR(30) NULL`, CHECK chỉ cho lý do khi `status = 'SUSPENDED'` và lý do là `EMPLOYEE_TERMINATED`. `NULL` nghĩa là "không do offboarding quyết định" (mọi đình chỉ đang có và mọi đình chỉ tay sau này).
- **`Shared` mới**:
  - `Contracts/MemberOffboarding` (Tenant cài ở `EloquentMemberOffboarding`): `lockMemberOf`, `linkedMemberId`, `suspend`, `reinstate`.
  - `Contracts/PermissionCache` (Authorization cài ở `PermissionCacheInvalidation`): `invalidateTenant()`, báo sau khi commit.
- **`suspend`** (nhân viên nghỉ việc):
  - Thành viên liên kết là chủ sở hữu thì ném `409 owner_cannot_be_offboarded`.
  - Thu hồi các token tích hợp do chính người đó tạo trong workspace (`ManageIntegrationTokens::revokeCreatedBy`, mỗi token audit `integration_token.revoked` kèm `reason: creator_left`), kể cả khi thành viên đã bị đình chỉ sẵn.
  - Nếu thành viên đang `ACTIVE` thì chuyển `SUSPENDED` kèm `EMPLOYEE_TERMINATED`, audit `member.suspended` (có `revoked_count`), vô hiệu cache quyền của workspace. Thành viên đã `SUSPENDED` giữ nguyên trạng thái và lý do.
- **`reinstate`** (nhân viên quay lại): chỉ bật lại thành viên đang `SUSPENDED` với lý do `EMPLOYEE_TERMINATED`, audit `member.reinstated`, vô hiệu cache quyền. Token đã thu hồi không sống lại; đình chỉ vì lý do khác giữ nguyên.
- **`ManageEmployees::changeStatus`** (HRM, một transaction): chỉ chuyển **sang** `TERMINATED` mới đình chỉ; chỉ chuyển **từ** `TERMINATED` sang `ACTIVE` hoặc `LEAVE` mới bật lại; `ACTIVE` ↔ `LEAVE` và trạng thái trùng không đụng tới ai và không ghi audit. Thứ tự khoá: thành viên trước (`lockMemberOf`), rồi hàng nhân viên, rồi đọc lại liên kết; nếu liên kết vừa đổi thì rollback và làm lại tối đa 3 lần, quá số đó trả `409 employee_status_conflict`. Nếu `suspend` ném `409` (chủ sở hữu), cả transaction rollback: trạng thái nhân viên, audit `employee.status_changed`, thành viên và token đều không đổi.
- **Không đụng tới**: `User`, token thiết bị, phiên cookie, các workspace khác. Token thiết bị và phiên thuộc về `User`; `IdentifyTenant` kiểm thành viên `ACTIVE` ở mỗi request nên workspace bị đình chỉ trả `403 not_a_member` ngay ở request kế tiếp còn workspace khác chạy như cũ.
- **Tài liệu API**: docblock `@response 409` (`owner_cannot_be_offboarded`, `employee_status_conflict`) và mô tả offboarding ở `EmployeeController::status`; câu "it keeps working if you leave" ở `IntegrationTokenController::store` đổi cho khớp hành vi mới.

## Điều lệch hoặc giới hạn cần nhớ

- **Mã `409 employee_status_conflict`** không có trong bản kế hoạch gốc: cần cho khe giữa lúc khoá thành viên và lúc khoá nhân viên (xem kế hoạch mục 7).
- **Thành viên đã bị đình chỉ sẵn vẫn bị thu token** nhưng giữ nguyên trạng thái và lý do, nên khi nhân viên quay lại họ không được bật.
- **Khoá audit `revoked_count`**: `AuditLogger` che mọi khoá có chữ "token".
- **Giới hạn hiện tại về đình chỉ tay**: chưa có endpoint đổi trạng thái thành viên bằng tay (P2-11), nên `suspension_reason = NULL` hiện chỉ gặp ở dữ liệu cũ hoặc đặt trực tiếp; quy tắc "đình chỉ vì lý do khác không bị tự bật lại" đã có test nhưng chưa có luồng thật tạo ra loại đình chỉ đó.
- **Gỡ liên kết khi nhân viên đang `TERMINATED`** (`DELETE /members/{user}/employee` của P2-06 cho phép): thành viên vẫn `SUSPENDED` kèm lý do `EMPLOYEE_TERMINATED` và không còn nhân viên nào để kéo họ trở lại; chỉ quản trị viên kích hoạt lại được, và luồng đó thuộc P2-11. Đã có test.
- **Chủ sở hữu**: không offboard được; muốn cho nghỉ việc phải gỡ liên kết trước (hoặc chuyển quyền sở hữu, chưa có).
- **Lớp phòng thủ dư đã ghi nhận khi làm hỏng có chủ đích**: đình chỉ thành viên của cùng một người ở workspace khác bị chặn bởi RLS nên một phép làm hỏng cố ý quét mọi `tenant_users` của người đó không đổi kết quả; ranh giới workspace ở đây giữ bằng RLS và `TenantScope`, không bằng điều kiện trong mã.
- **Chưa làm**: giao diện (P2-11); chưa thử trên dữ liệu thật của một workspace đang chạy.

## Kiểm danh sách bắt buộc (mục 6 `00-nguyen-tac-va-kiem-thu.md`)

- **`Shared/` mới**: `MemberOffboarding` (Tenant → HRM) và `PermissionCache` (Tenant → Authorization) là hợp đồng, không có module nào đọc bảng của module khác; Deptrac và arch test 0 vi phạm; đã cập nhật [shared-foundation.md](../../architecture/shared-foundation.md).
- **Cột mới** `tenant_users.suspension_reason`: nằm trong bảng đã có `tenant_id`, RLS `FORCE`; có CHECK; migration có `down()` và `MigrationLifecycleTest` vẫn xanh.
- **Endpoint mới**: không có route mới; endpoint đã có `POST /employees/{employee}/status` đổi hành vi, nên `ApiContractTest` kiểm cả ca `409` và `itemFields`, `RbacMatrixTest` kiểm quyền và scope, `AttackScenariosTest` kiểm ranh giới workspace.
- **Tác vụ nền mới**: không có.

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Auth/MemberOffboardingTest.php` (mới) | Hợp đồng: đình chỉ và audit; chỉ thu đúng token (không của người khác, không token không có người tạo, không của workspace khác, không token thiết bị); chủ sở hữu bị từ chối và không đổi gì; không liên kết hoặc thành viên đã xoá thì không làm gì; đình chỉ tay giữ nguyên nhưng vẫn thu token; bật lại đúng loại đình chỉ và token không sống lại; cache quyền đổi sau commit và không đổi khi rollback; `lockMemberOf` khoá thật còn `linkedMemberId` không; CHECK của CSDL | 11 |
| `tests/Auth/EmployeeOffboardingTest.php` (mới) | Kịch bản nghỉ việc qua HTTP với một người ở hai workspace (cùng token thiết bị 403 `not_a_member` ở workspace này và 200 ở workspace kia; token tích hợp người đó tạo 401, token của người khác và ở workspace khác còn chạy; phục hồi vào lại được, token đã thu vẫn 401); `LEAVE` không đình chỉ; trạng thái trùng; chủ sở hữu bị từ chối và mọi thứ không đổi; gỡ liên kết khi đã nghỉ; đình chỉ tay; nhân viên không liên kết; không đủ quyền; rollback khi một bước lỗi; thứ tự khoá (thành viên trước, nhân viên sau); chờ khoá hàng thành viên và hàng nhân viên (`FOR KEY SHARE`); vòng thử lại và `409 employee_status_conflict` | 13 |
| `tests/Contract/ApiContractTest.php` | `POST /employees/{employee}/status`: ca nghỉ việc có thành viên liên kết (kèm `itemFields`), ca `409 owner_cannot_be_offboarded` (đòi đúng 409 và tài liệu nêu mã đó), ca ngoài scope | (mở rộng) |
| `tests/Auth/AttackScenariosTest.php` | `X-Tenant-ID` giả và id nhân viên của workspace khác không offboard được ai; nghỉ việc ở A không chạm membership và token của cùng người ở B; SQL ở `status` và `reason`, id và workspace trong body không được đọc | +3 |
| `tests/Auth/RbacMatrixTest.php` | Đổi trạng thái cần `employee.update` (owner, admin, vai trò có quyền: 200; member, không vai trò, chỉ `employee.view`, chỉ `member.update`, scope hẹp không có nhân viên: 403), token tích hợp 403, ẩn danh 401, thành viên chỉ bị đình chỉ khi cuộc gọi được phép; scope `DEPARTMENT` chỉ chạm nhân viên trong phòng và dưới phòng | +2 |

**Kết quả:** backend `vendor/bin/pest` **1723 test đạt, 9174 assertion** (cơ sở trước P2-07 là 1694); Pint (`--test`), PHPStan (level 8, 0 lỗi), Deptrac (0 vi phạm) sạch. Không chạm `frontend/` nên Vitest và `vue-tsc` không đổi.

### Làm hỏng có chủ đích (mỗi lần phải đỏ, rồi khôi phục)

- **Bước 7.1 (14 phép, 14 bị bắt):** đình chỉ không ghi lý do; thu token của mọi người; bỏ kiểm chủ sở hữu; bật lại mọi đình chỉ; bỏ vô hiệu cache ở `suspend` và ở `reinstate`; `lockMemberOf` không khoá; ghi đè đình chỉ không phải của mình; không thu token khi thành viên đã bị đình chỉ; bỏ audit đình chỉ; bỏ audit thu hồi token; CHECK của CSDL nới (hai kiểu); `invalidateTenant` bump nhầm cache toàn cục.
- **Bước 7.2 (11 phép, 11 bị bắt):** không đình chỉ; không bật lại; `LEAVE` cũng đình chỉ; không khoá thành viên trước; khoá nhân viên trước thành viên; không đọc lại liên kết; chỉ một lần thử; ghi lại trạng thái trùng; nuốt lỗi của bước đình chỉ (hai kiểu: mọi `RuntimeException` và riêng `BusinessException` của chủ sở hữu); bỏ transaction quanh thay đổi. Hai phép đầu tiên của tôi vô hiệu vì viết sai (thiếu `\` trước `RuntimeException`; `DB::commit()` không có nghĩa với transaction lồng), đã bỏ phép vô nghĩa và viết lại phép nuốt lỗi.
- **Bước 7.3 (7 phép, 6 bị bắt, 1 là lớp dư):**
  - Bị bắt: route trạng thái không có `permission`; route đòi `employee.view` thay vì `employee.update`; bỏ kiểm scope trong `ChangeEmployeeStatusRequest` (2 test đỏ); thu token của mọi người trong workspace; offboard cả chủ sở hữu; bỏ `@response 409` của chủ sở hữu khỏi tài liệu.
  - Hai phép cuối lần đầu sống sót ở ba file kiểm thử của bước này: `expectDocumented` chỉ so hình dạng nên 200 hay 409 đều qua, và tài liệu vẫn còn một ví dụ 409 khác. Đã siết `ApiContractTest` (đòi đúng 409, mã `owner_cannot_be_offboarded`, và tài liệu của endpoint phải nêu mã đó) rồi cả hai bị bắt.
  - Lớp dư: đình chỉ mọi `tenant_users` của người đó bằng quét toàn bảng không đổi kết quả vì RLS chỉ cho thấy workspace hiện tại (xem "Điều lệch").

## Việc còn lại

- Giao diện quản lý thành viên và kích hoạt lại thành viên bằng tay: P2-11.
