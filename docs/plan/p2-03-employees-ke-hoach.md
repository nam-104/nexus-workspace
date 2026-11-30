# Kế hoạch P2-03 · API nhân viên (dữ liệu nhạy cảm)

> Trạng thái: **đã làm xong local (30/11/2026)**, chờ CI và Infection; xem [bằng chứng](../evidence/P2-03/index.md), mục "Điều cần biết" cho các điểm lệch so với bản thiết kế này (quyền mặc định của Admin/Member thực tế đã đổi; 403 thay vì 422 cho phòng ban không với tới; `EmailNormalizer` phải tạo mới). User đã chốt 4 điểm ở mục 7 và 5 điểm bổ sung (30/11/2026). Các điểm mình tự quyết ghi là "(mình quyết)"; các điểm user bổ sung ghi là "(user bổ sung)".

## 1. Mục tiêu và phạm vi

Hiện chỉ có `GET /employees` (phẳng, phân trang, lọc theo scope `employee.view`) và `EmployeeResource` chưa có trường nhạy cảm. P2-03 thêm phần ghi nhân viên, các cột nhạy cảm được mã hoá, và lớp bảo vệ trường (đọc, ghi, audit). Là nền cho P2-04 đến P2-08 và P2-10.

- **Làm:** CRUD nhân viên + đổi trạng thái; gán phòng ban và vị trí (kiểm chưa xoá mềm, không bị race với xoá); lõi mã hoá `Shared/Security/Encryption` (khoá tách khỏi `APP_KEY`, ciphertext có số phiên bản khoá); blind index HMAC cho CCCD; trường nhạy cảm qua `GuardedResource`; 403 khi ghi trường nhạy cảm thiếu quyền; audit đọc và ghi dữ liệu Confidential; tìm kiếm, lọc, phân trang; cập nhật bảng ánh xạ ở `security-policy.md` và `schema_core_identity.sql`.
- **Không làm:** xoay khoá và lệnh mã hoá lại dữ liệu cũ (P6-01; ở đây chỉ làm đúng cấu trúc để xoay được và test "bản mã phiên bản cũ vẫn giải mã được"); nhập/xuất CSV (P2-08); mời thành viên và liên kết tài khoản (P2-05, P2-06); cắt quyền truy cập của tài khoản khi nghỉ việc (P2-07); giao diện (P2-10); lương theo kỳ, bảng lương (Phase 6); tìm gần đúng trên cột mã hoá (chính sách cấm).

## 2. Hiện trạng đã đọc

- `GuardedResource::toArray()` là `final`, bỏ hẳn trường khi `SensitiveDataAccess::allows()` trả false; quyền hẹp (`OWN`, `DEPARTMENT`) chỉ hiện trên bản ghi scope với tới, bản ghi không phải `ScopedRecord` chỉ hiện với `TENANT`. `allows()` nhận mã quyền bất kỳ trong catalog nên dùng được cho cả quyền `.update`.
- Catalog đã có 10 quyền `employee.*` (`view/create/update/delete`, và `salary|contract|personal_data` x `view|update`), mỗi quyền có `data_scope`.
- `employees` đã có `department_id`, `position_id` (composite FK), `status` (`ACTIVE/LEAVE/TERMINATED`), chỉ mục mã nhân viên duy nhất trong số chưa xoá mềm. **Chưa có** chỉ mục duy nhất cho email; chưa có cột nhạy cảm; `Shared/Security` chưa tồn tại.
- Mẫu ghi của module Organization (P2-01/02): `ManageX` trong `Application/`, `DB::transaction`, `AuditLogger::record` cùng transaction, `BusinessException` (422 luật nghiệp vụ, 409 xung đột, 403 ngoài scope, 404 không có), khoá tư vấn `departments:<tenant>` cho mọi thao tác đổi cấu trúc cây.

## 3. Endpoint

| Endpoint | Quyền | Ghi chú |
| :--- | :--- | :--- |
| `GET /employees` | `employee.view` | Có sẵn. Thêm `position_id`, trường nhạy cảm theo quyền, `filter[position_id]`, `filter[q]` (tên, mã, email; `ILIKE` đã escape `%` `_`), `filter[national_id]` (khớp đúng, xem 4.3). |
| `GET /employees/{id}` | `employee.view` | 404 nếu không có; 403 nếu ngoài scope (theo thứ tự đã chốt ở P2-01). |
| `POST /employees` | `employee.create` | Body: `employee_code`, `full_name`, `email`, `phone?`, `joined_date?`, `department_id?`, `position_id?` + nhóm nhạy cảm (4.4). |
| `PATCH /employees/{id}` | `employee.update` | Trường vắng = giữ nguyên; `null` = xoá giá trị (chỉ với trường cho phép null). Không ghi/audit khi không đổi gì. |
| `POST /employees/{id}/status` | `employee.update` | Body `status` + `reason?`. Audit `employee.status_changed`. Không đụng tới tài khoản/thành viên (mình quyết; xem 7.4). |
| `DELETE /employees/{id}` | `employee.delete` | Xoá mềm. 409 `employee_linked_to_member` khi còn `tenant_users.employee_id` trỏ tới (mình quyết: tránh con trỏ treo vào dòng đã xoá). Mã nhân viên và CCCD được dùng lại sau khi xoá. |

Phản hồi 200/201 trả `EmployeeResource` (trường nhạy cảm cũng theo quyền người gọi, kể cả sau khi vừa ghi).

## 4. Thiết kế kỹ thuật

### 4.1 Cột nhạy cảm (user chốt ở 7.1)

| Nhóm quyền | Trường API | Cột | Dạng lưu |
| :--- | :--- | :--- | :--- |
| `employee.salary.*` | `salary` = `{"amount": 15000000, "currency": "VND"}` (user bổ sung, theo `AGENTS.md`: tiền là số nguyên đơn vị nhỏ nhất + tiền tệ) | `salary` | mã hoá (JSON) |
| `employee.contract.*` | `contract` (`type`, `start_date`, `end_date`) | `contract` | mã hoá (JSON) |
| `employee.personal_data.*` | `national_id` (CCCD/CMND) | `national_id` + `national_id_index` | mã hoá + blind index |
| | `date_of_birth`, `address`, `bank_account` | cùng tên | mã hoá |

Mọi cột mã hoá là `TEXT`, cho phép `NULL`. `email`, `phone` giữ rõ (Internal) theo chính sách. Không tách `bank_name` lúc này (user chốt).

`salary`: `amount` là số nguyên >= 0 (VND không có đơn vị nhỏ hơn đồng nên đơn vị nhỏ nhất là 1 đồng), `currency` là mã ISO-4217 gồm 3 chữ hoa, mặc định `"VND"` khi bỏ trống; cả hai kiểm ở bước 422. Gửi chuỗi số thay vì số nguyên là 422, để Phase 6 không phải đổi hợp đồng API. `null` xoá giá trị lương.

### 4.2 Mã hoá: `Shared/Security/Encryption`

- **Thuật toán (mình quyết):** AEAD XChaCha20-Poly1305 của libsodium (có sẵn trong PHP, không thêm thư viện), khoá 32 byte. Dữ liệu bổ sung của AEAD (AAD) = nhãn mục đích `employees.<cột>`: bản mã chép từ cột này sang cột khác (vd. `bank_account` thành `salary`) không giải mã được. Không gắn AAD với id dòng (id chưa có lúc gán thuộc tính) nên **không chống** việc hoán đổi bản mã giữa hai dòng cùng cột; việc đó cần quyền ghi trực tiếp vào DB, đã có RLS và audit chặn lớp trên (ghi ở mục 6).
- **Vì sao không dùng `Encrypter` của Laravel với khoá riêng:** không có AAD, và bọc JSON/base64 dài hơn; cần phiên bản khoá vẫn phải tự thêm. Đã so, loại.
- **Định dạng bản mã:** `v<n>:<base64(nonce || ciphertext)>`; `n` là phiên bản khoá. Giải mã đọc `n` rồi lấy đúng khoá; phiên bản không có trong cấu hình thì ném lỗi rõ ràng, không đoán.
- **Khoá:** `config/security.php`, đọc từ env `DATA_KEY_V1`, `DATA_KEY_V2`... (base64, 32 byte) và `DATA_KEY_CURRENT=1`. **Không bao giờ rơi về `APP_KEY`**; thiếu khoá hiện hành thì mọi thao tác mã hoá/giải mã ném lỗi (fail closed), app vẫn chạy các route không đụng cột này. Khoá không nằm trong repo; `.env.example` chỉ có chỗ trống và lệnh sinh khoá.
- **Cast:** `EncryptedAttribute` (cast tuỳ biến, tham số nhãn cột). `null` giữ `null`; chuỗi rỗng không mã hoá (lưu `NULL`); giá trị không phải chuỗi chuyển qua chuỗi/JSON ở tầng model, không ở cast.
- **Test khoá:** vòng khứ hồi; bản mã khác nhau mỗi lần (nonce ngẫu nhiên); sửa một byte thì giải mã lỗi; sai nhãn cột thì lỗi; bản mã `v1` vẫn giải mã được khi hiện hành là `v2`; thiếu khoá thì lỗi; không dùng `APP_KEY` (đổi `APP_KEY` không làm hỏng giải mã).

### 4.3 Blind index cho CCCD

- **Đầu vào HMAC (mình quyết):** `HMAC-SHA256(khoá_index, "nexus:blind:employees.national_id" ‖ tenant_id ‖ giá_trị_đã_chuẩn_hoá)`, mỗi phần nối theo kiểu có độ dài đi trước (tránh nhập nhằng ranh giới phần).
  - **Có gắn `tenant_id`:** cùng một CCCD ở hai workspace cho hai chỉ mục khác nhau, nên người đọc được DB (DBA, bản sao lưu) không đối chiếu chéo workspace để biết một người làm ở nhiều nơi. Duy nhất theo workspace vẫn đúng vì tìm và ràng buộc luôn nằm trong một tenant. Nhãn miền (`employees.national_id`) để các chỉ mục sau này không va nhau.
  - **Khoá HMAC riêng, độc lập với khoá dữ liệu** (`BLIND_INDEX_KEY_V1`, `BLIND_INDEX_KEY_CURRENT`), không dẫn xuất từ khoá dữ liệu: lộ một khoá không kéo theo khoá kia, và xoay khoá mã hoá không buộc dựng lại chỉ mục (chỉ xoay chỉ mục thì phải dựng lại, vì chỉ mục phải ổn định để tìm). Khớp dòng "khoá HMAC riêng" của chính sách. CCCD là số 12 chữ số có cấu trúc, không gian đoán nhỏ, nên **khoá HMAC phải bí mật** thì đối thủ có bản dump DB mới không dò được.
  - Lưu `national_id_index` dạng `v<n>:<hex>`; tìm kiếm tính chỉ mục cho mọi phiên bản đang cấu hình và dùng `IN (...)`, nên đang xoay khoá vẫn tìm được dòng cũ.
- **Chuẩn hoá trước khi băm (mình quyết):** bỏ khoảng trắng, dấu chấm, gạch ngang; chỉ nhận **9 chữ số (CMND) hoặc 12 chữ số (CCCD)**, còn lại 422 `validation_failed` (hộ chiếu chưa hỗ trợ, ghi ở 7.3). Chuẩn hoá chạy một chỗ duy nhất (`NationalIdNormalizer`), dùng chung cho lưu, ràng buộc và tìm kiếm, nên không có đường lệch nhau. Giá trị lưu trong cột mã hoá là bản đã chuẩn hoá.
- **Duy nhất:** chỉ mục duy nhất một phần `(tenant_id, national_id_index) WHERE deleted_at IS NULL AND national_id_index IS NOT NULL`; trùng thì 409 `national_id_taken`, thông báo **không** nói trùng với ai. Người chỉ có `employee.create` mà không có `personal_data.update` thì không gửi được CCCD (403), nên 409 này chỉ lộ cho người đã được quyền ghi trường đó (ghi ở mục 6).
- **Tìm:** `filter[national_id]=...` chuẩn hoá rồi so chỉ mục; **cần `employee.personal_data.view`**, thiếu thì 403 chứ không lặng lẽ bỏ qua (cùng nguyên tắc với ghi).
  - **Hai scope cùng áp (user bổ sung):** khi có `filter[national_id]`, truy vấn bị thu hẹp theo scope của `employee.view` **và** thêm `DataScopeFilter::apply(..., 'employee.personal_data.view', ...)`. Nếu không, người có `employee.view` ở `TENANT` nhưng `personal_data.view` ở `DEPARTMENT` vẫn thấy một dòng ngoài phòng ban của mình trong kết quả, và chỉ sự có mặt của dòng đó đã xác nhận người đó mang CCCD vừa tìm dù trường bị ẩn. Test: người gọi hai scope lệch nhau tìm CCCD của nhân viên phòng khác nhận danh sách rỗng, giống hệt khi CCCD không tồn tại.

### 4.4 Ghi: 403 quyền trường so với 422 dữ liệu (đề xuất thứ tự kiểm tra)

Nguyên tắc: **quyết định 403 chỉ dựa vào có hay không có khoá đó trong body**, không dựa vào giá trị; làm **trước** kiểm tra dữ liệu (422). Nhờ vậy người không có quyền không bao giờ nhận được 422 mô tả định dạng của trường họ không được chạm, không có trường nào bị bỏ lặng lẽ, và không thể dùng 422 so với 200 để dò.

1. Quyền của route (`employee.create` / `employee.update`) thiếu: **403**.
2. `PATCH`/`DELETE`/`status` với `{id}` không tồn tại, đã xoá mềm hoặc của workspace khác: **404**, luôn trước hết (như P2-01).
3. Nhân viên có nhưng ngoài scope của `employee.update` (hoặc `delete`): **403**.
4. **Quyền trường:** với mỗi khoá nhạy cảm có mặt trong body (kể cả `null`, rỗng, sai kiểu), người gọi phải có quyền `.update` của nhóm đó với tới bản ghi (`SensitiveDataAccess::allows`). Thiếu bất kỳ khoá nào: **403 `forbidden`** cho cả request, không ghi gì, `details.fields` liệt kê tên khoá họ đã gửi (không lộ gì mới). Khi `create` chưa có bản ghi: dựng bản ghi chưa lưu với `department_id` từ body để kiểm scope; scope hẹp mà thiếu hoặc sai `department_id` thì coi như không với tới (fail closed, 403).
   - **`PATCH` đổi `department_id` kèm khoá nhạy cảm (user bổ sung):** quyền `.update` của nhóm đó phải với tới **cả bản ghi hiện tại lẫn bản ghi sau khi chuyển** (`department_id` đích). Nếu chỉ kiểm bản ghi cũ, người scope `DEPARTMENT` chuyển nhân viên sang phòng ngoài scope rồi ghi lương trong cùng request; nếu chỉ kiểm đích, họ ghi lương của nhân viên phòng khác rồi chuyển về phòng mình. Test hai chiều.
5. Kiểm tra dữ liệu: **422** `validation_failed` (kiểu, độ dài, CCCD 9/12 số, ngày hợp lệ, `status` thuộc tập).
6. `department_id` / `position_id` không tồn tại, đã xoá mềm hoặc của workspace khác: **422** `department_not_found` / `position_not_found` (cùng kiểu `department_parent_not_found` của P2-01). Phòng ban đích ngoài scope `employee.create`/`employee.update` (trước hoặc sau khi chuyển): **403**.
7. Xung đột: **409** `employee_code_taken`, `employee_email_taken`, `national_id_taken`.

Trường không có trong danh sách (`status`, `user_id`, `tenant_id`, `id`...) bị bỏ qua như mọi API Laravel (không có trong `$fillable`); `status` chỉ đổi qua endpoint riêng.

### 4.5 Đọc: `EmployeeResource` và audit đọc

- `guardedFields()` khai báo: `salary` → `employee.salary.view`; `contract` → `employee.contract.view`; `national_id`, `date_of_birth`, `address`, `bank_account` → `employee.personal_data.view`. Bản ghi là `ScopedRecord` (đã có) nên quyền scope hẹp hoạt động đúng; test kiến trúc hiện có sẽ đỏ nếu thiếu khai báo.
- **Audit đọc (mình quyết, mở rộng theo user bổ sung):** mỗi response **thực sự tiết lộ** ít nhất một trường nhạy cảm ghi **một** dòng `employee.confidential_read`, **trên mọi endpoint trả `EmployeeResource`**: `GET` danh sách, `GET {id}`, và cả `POST`, `PATCH`, `POST status` (vì chúng cũng trả bản rõ). `resource_type=employee`, `resource_id` khi là một bản ghi, `new_values = {fields: [tên trường], employee_ids: [...], count}` (tối đa 100 id vì `per_page` ≤ 100). Không có bản ghi nào lộ trường nhạy cảm thì không ghi (tránh làm đầy log). **Không bao giờ ghi giá trị.** Dòng này tách khỏi dòng audit ghi (4.5 dưới) vì một cái nói "ai thấy", cái kia nói "ai đổi".
- **Phải ghi trước khi trả response (user bổ sung):** `GuardedResource` chỉ thu thập (vào `$request->attributes`) trường nào thực sự được giữ lại cho bản ghi nào; controller gọi `ConfidentialReadAudit::flush($request)` **sau khi mọi resource đã dựng xong và trước khi `return`**, nên chỉ có một dòng cho cả trang và không có đường nào trả dữ liệu mà chưa ghi. Toàn bộ nằm trong transaction của request (`IdentifyTenant` chạy `$next` trong `TenantContext::run` và biến phản hồi 5xx thành rollback), nên ghi audit lỗi thì request 500 và không dữ liệu nào đến người gọi (fail closed). Thêm test kiến trúc: controller trả `EmployeeResource` mà không gọi `flush` thì đỏ; test hành vi: làm `AuditLogger` ném lỗi thì `GET`, `POST`, `PATCH` đều 500 và thân phản hồi không chứa trường nhạy cảm.
- "Trường nào thực sự lộ" do `GuardedResource` quyết (thêm một điểm móc báo cáo, không đổi hành vi hiện có), để một chỗ duy nhất quyết định và audit không thể lệch với response.
- **Audit ghi:** `employee.created/updated/deleted/status_changed`; trường thường ghi cũ/mới rõ; **trường nhạy cảm chỉ ghi tên trường với giá trị `[redacted]`** (không băm: lương, CCCD ít giá trị nên băm vẫn dò được).

### 4.6 Gán phòng ban/vị trí và race với xoá (P2-01/P2-02 đã giao lại cho task này)

- Hai contract mới ở `Shared\Contracts`, Organization cài: `DepartmentRegistry::isLive(id)`, `PositionRegistry::isLive(id)` (HRM không chạm model Organization).
- **Phòng ban:** khi `department_id` đổi thì lấy cùng khoá tư vấn `departments:<tenant>` mà xoá/chuyển phòng ban đang lấy, rồi mới kiểm `isLive` và ghi. Khoá chỉ lấy khi `department_id` thật sự đổi.
- **Vị trí:** `ManagePositions` chưa có khoá. Gán dùng `SELECT ... FOR SHARE` trên dòng vị trí rồi kiểm `deleted_at`; **sửa `ManagePositions::delete`** để `FOR UPDATE` dòng đó trước khi gọi `isHeld`. Hai bên nối tiếp nhau: xoá trước thì gán thấy đã xoá, gán trước thì xoá chờ rồi thấy có người giữ. Cần test đồng thời cả hai thứ tự (hai kết nối thật).
- Mở rộng `EloquentDepartmentOccupancy`/`EloquentPositionOccupancy` không cần đổi (đã đếm nhân viên chưa xoá).
- **Xoá nhân viên và `tenant_users` (user bổ sung):** HRM không đọc bảng `tenant_users` (ranh giới Deptrac). Thêm contract `Shared\Contracts\EmployeeMembership::isLinked(employeeId): bool`, **module Tenant cài** (cùng kiểu `DepartmentOccupancy`/`PositionOccupancy`); `DELETE` gọi nó trong transaction và trả 409 `employee_linked_to_member`. Test: nhân viên có thành viên trỏ tới thì không xoá được; thành viên đã rời/không trỏ nữa thì xoá được (mình quyết: "còn trỏ" = còn dòng `tenant_users.employee_id` = id, bất kể trạng thái).

### 4.7 Email, mã, tìm kiếm

- **Email duy nhất trong workspace** trong số nhân viên chưa xoá, không phân biệt hoa thường: migration thêm chỉ mục duy nhất một phần trên `(tenant_id, lower(email))` (mình quyết; `schema_core_identity.sql` cập nhật). Chuẩn hoá bằng `EmailNormalizer` (cắt khoảng trắng + chữ thường) trước khi so. Lớp này **chưa có trong code** (mới chỉ có trong `docs/architecture/shared-foundation.md`), nên P2-03 tạo ở `Shared/Support/Normalizers`; P2-05 dùng lại.
- **Tìm `filter[q]`:** `ILIKE` đã escape trên `full_name`, `employee_code`, `email` (mình quyết, **chưa** dùng trigram vì `pg_trgm` nằm ở nhánh `members-search` chưa merge). Đo trên `nexus_perf` (10.000 nhân viên ở workspace lớn); nếu chậm thì thêm chỉ mục GIN ở bước sau khi nhánh đó vào `main`.
- Phân trang và `COUNT()` đúng theo scope (đã có ở `ListQuery`).

### 4.8 Dữ liệu và vai trò mặc định

- Một migration: các cột mới, chỉ mục duy nhất (email, CCCD), `schema_core_identity.sql`, bảng ánh xạ ở `security-policy.md` mục 1, mục "Ghi" của mục 2 (ghi rõ 403 theo khoá có mặt, thứ tự kiểm tra). RLS của `employees` đã có, không đổi.
- Đọc `RoleSeeding`/vai trò hệ thống ở P1-12 để rà quyền `employee.*` mặc định (mục "kiểm tra chéo" của task); đề xuất ở 7.2.
- `perf:seed`, `e2e:seed`, `EmployeeFactory` vẫn chạy (cột mới cho phép `NULL`); thêm test.

## 5. Các bước (mỗi bước một commit local, chạy bộ test liên quan; tách thêm commit khi cần)

1. **Lõi mã hoá + blind index:** `Shared/Security/Encryption` (keyring, cast, `BlindIndex`, `NationalIdNormalizer`), `config/security.php`, `.env.example`, khoá thử cho test và CI (khoá giả rõ ràng, không phải khoá thật), test đơn vị (4.2, 4.3), Deptrac vẫn sạch.
2. **Migration + model + tài liệu dữ liệu:** cột, chỉ mục, casts trên `Employee`, `schema_core_identity.sql`, `security-policy.md` mục 1; test "đọc thẳng DB không thấy bản rõ" cho từng cột và test kiến trúc "mọi cột `Confidential` của `employees` đều dùng cast mã hoá".
3. **Contract đăng ký phòng ban/vị trí/thành viên + khoá:** `DepartmentRegistry`, `PositionRegistry` (Organization cài), `EmployeeMembership` (Tenant cài), `FOR UPDATE` ở `ManagePositions::delete`, test đồng thời.
4. **`ManageEmployees` (create/update/status/delete) + trình bảo vệ trường (4.4) + audit ghi:** test từng nhánh thứ tự kiểm tra; làm hỏng có chủ đích để chứng minh test bắt lỗi.
5. **Controller, Request, route, `EmployeeResource` (trường nhạy cảm) + audit đọc (4.5) trên mọi endpoint trả resource:** scope `OWN/DEPARTMENT/TENANT` x nhóm quyền; token tích hợp không bao giờ thấy; test `AuditLogger` lỗi thì 500 không lộ dữ liệu.
6. **Danh sách: `filter[q]`, `filter[position_id]`, `filter[national_id]` (hai scope cùng áp); vai trò mặc định (không cấp quyền nhạy cảm cho vai trò hệ thống ngoài Chủ sở hữu, rà `RoleSeeding`); test hợp đồng OpenAPI; Infection ≥ 70% cho `app/Shared/Security` và trình bảo vệ trường (cấu hình riêng như phân quyền); `docs/evidence/P2-03/index.md`; cập nhật `phase-2-organization.md`** (đánh "Xong" chỉ khi CI xanh và số test khớp local, nếu chưa có CI thì ghi "xong local, chờ CI").

Nhánh `feature/p2-03-employees` tách từ `feature/p2-02-positions`; chỉ tạo khi user cho phép.

## 6. Rủi ro và điều cần theo dõi

- **Mất khoá = mất dữ liệu.** Không có đường khôi phục bản mã khi mất `DATA_KEY_*`. Cần ghi vào runbook (Phase 7) việc lưu khoá tách khỏi bản sao lưu DB; ở dev, đổi khoá thì dữ liệu mẫu cũ không đọc được (dựng lại bằng seed).
- **CI/e2e thật** cần biến khoá. Dùng khoá thử giả, đặt trong cấu hình test/CI; không đưa khoá thật vào repo. Phải thêm vào cả job backend, e2e thật và `scripts/dev-up.ps1`/`check-env.ps1` (kiểm có khoá), nếu không backend dev dừng ở lần ghi nhạy cảm đầu tiên.
- **Dò CCCD qua 409:** người có quyền ghi `personal_data` có thể thử CCCD để biết "có người trùng trong workspace" kể cả ngoài scope xem. Chấp nhận (chỉ người đã được ghi trường đó; thông báo không nêu ai); ghi lại.
- **Hoán đổi bản mã giữa hai dòng cùng cột** không bị AEAD chặn (4.2); cần quyền ghi DB. Chặn ở lớp trên: role ứng dụng bị RLS, audit bất biến.
- **Audit đọc làm chậm danh sách:** một dòng mỗi request, nhưng `employee_ids` tới 100 phần tử; đo trên `nexus_perf`.
- **`filter[q]` `ILIKE`** chưa có trigram; đo, nhớ ghi số liệu vào bằng chứng.
- **Email duy nhất mới:** dữ liệu đã có (dev, `perf:seed`) trùng email thì migration thất bại; kiểm trước, `perf:seed` phải sinh email khác nhau trong cùng workspace.
- **Đổi `GuardedResource`** là thay đổi ở `Shared`: toàn bộ resource dùng nó chạy lại test; thêm điểm móc phải không đổi hành vi hiện có.

## 7. Đã chốt với user (30/11/2026)

1. **Bộ cột nhạy cảm:** `salary`, `contract`, `national_id`, `date_of_birth`, `address`, `bank_account`; không tách `bank_name`. `salary` theo dạng có cấu trúc (4.1).
2. **Quyền nhạy cảm cho vai trò hệ thống:** không vai trò hệ thống nào có `employee.salary|contract|personal_data.*` ngoài Chủ sở hữu (`is_owner`); chủ workspace cấp thủ công khi cần.
3. **CCCD:** duy nhất trong workspace (409 `national_id_taken`), chỉ nhận 9 hoặc 12 chữ số.
4. **Nghỉ việc:** `TERMINATED` chỉ đổi trạng thái + audit. Thu hồi truy cập tài khoản thuộc **P2-07 (Offboarding tự động)**.

Năm điểm bổ sung đã đưa vào: định dạng `salary` (4.1), hai scope cùng áp cho `filter[national_id]` (4.3), kiểm quyền cả bản ghi cũ lẫn phòng ban đích khi `PATCH` (4.4), contract `EmployeeMembership` (4.6), audit đọc trên mọi endpoint trả resource và ghi trước khi trả response (4.5).
