# P2-03 API nhân viên: kế hoạch triển khai

> **Trạng thái (30/11/2026): đã làm xong cả 6 task trên nhánh `feature/p2-03-employees` (commit local, chưa push); xem [bằng chứng](../evidence/P2-03/index.md).** Vài chỗ làm khác bản này, ghi ở mục "Điều cần biết" của bằng chứng (vị trí tệp test, `NationalIdNormalizer` ở `HRM/Domain`, test HTTP dồn sang Task 5, lớp hỗ trợ `Tests\Support\Employees`).
>
> **Cho người thực hiện:** làm từng task theo thứ tự, theo TDD (test đỏ trước, rồi mới code). Các ô `- [ ]` để đánh dấu tiến độ. Quy tắc của dự án thắng mọi mặc định: chỉ commit khi user cho phép từng lần, commit nhỏ, không `Co-Authored-By`, sau khi user confirm phải phản biện ngắn trước khi code ([AGENTS.md](../../AGENTS.md)).

**Mục tiêu:** thêm phần ghi nhân viên, sáu cột nhạy cảm được mã hoá (khoá tách khỏi `APP_KEY`), blind index CCCD, bảo vệ trường theo quyền khi đọc và ghi, và audit đọc/ghi dữ liệu Confidential.

**Kiến trúc:** lõi `Shared/Security` (keyring libsodium, cast mã hoá, blind index HMAC) độc lập với module; module HRM có use case `ManageEmployees` (mẫu `ManagePositions`), `EmployeeAccess` (404, scope) và `EmployeeFieldGuard` (403 theo khoá có mặt); HRM gọi Organization và Tenant chỉ qua contract mới ở `Shared\Contracts`; `GuardedResource` thu thập trường đã lộ để controller ghi một dòng audit đọc trước khi trả response.

**Công nghệ:** Laravel 13, PostgreSQL 18 (RLS), libsodium (có sẵn trong PHP), Pest, Scribe, Pint, PHPStan, Deptrac, Infection.

**Thiết kế đã duyệt:** [p2-03-employees-ke-hoach.md](p2-03-employees-ke-hoach.md) (đọc cùng tài liệu này; mục 4 là quy tắc, mục 7 là điều user đã chốt).

## Ràng buộc chung

- Nhánh `feature/p2-03-employees` tách từ `feature/p2-02-positions`; chỉ tạo khi user cho phép. Chưa merge trước khi Gate P1-16 đóng.
- Mã hoá: AEAD XChaCha20-Poly1305 (`sodium_crypto_aead_xchacha20poly1305_ietf_*`), khoá 32 byte, AAD = nhãn `employees.<cột>`; bản mã `v<n>:<base64(nonce || ciphertext)>`. Env: `DATA_KEY_V<n>` (base64 của 32 byte), `DATA_KEY_CURRENT`, `BLIND_INDEX_KEY_V<n>`, `BLIND_INDEX_KEY_CURRENT`. Không bao giờ dùng `APP_KEY`; thiếu khoá thì ném `EncryptionException` (fail closed).
- Blind index: `HMAC-SHA256(khoá, len‖"nexus:blind:employees.national_id" ‖ len‖tenant_id ‖ len‖giá_trị_chuẩn_hoá)`, mỗi `len` là độ dài 4 byte big-endian; lưu `v<n>:<hex>`.
- CCCD chuẩn hoá: bỏ khoảng trắng, `.`, `-`; chỉ nhận đúng 9 hoặc 12 chữ số.
- `salary` = `{"amount": int >= 0, "currency": "VND"}` (ISO-4217 3 chữ hoa, mặc định `VND`); `contract` = `{"type": string 1..50, "start_date": Y-m-d, "end_date": Y-m-d|null}` với `end_date >= start_date` (mình quyết).
- Thứ tự kiểm tra khi ghi (ke-hoach 4.4): quyền route 403; 404 `{id}`; scope bản ghi 403; **quyền trường 403 theo khoá có mặt (kể cả `null`) trước mọi 422**; 422 `validation_failed`; 422 `department_not_found`/`position_not_found`; 403 phòng ban đích ngoài scope; 409 `employee_code_taken`, `employee_email_taken`, `national_id_taken`, `employee_linked_to_member`. 403 quyền trường: `error.code = forbidden`, `details.fields` = khoá đã gửi.
- Audit ghi trong cùng transaction: `employee.created|updated|deleted|status_changed`, giá trị trường nhạy cảm là chuỗi `[redacted]`. Audit đọc: `employee.confidential_read` (một dòng mỗi response có lộ trường nhạy cảm, không ghi giá trị).
- Ranh giới: HRM không đọc bảng của module khác; ném lỗi nghiệp vụ bằng `App\Shared\Exceptions\BusinessException(errorCode, message, status, details)`.
- Sau mỗi task chạy: `vendor/bin/pint --test`, `vendor/bin/phpstan analyse --memory-limit=1G --no-progress`, `vendor/bin/deptrac analyse --no-progress` và các nhóm test của task. Postgres chết thì `scripts\dev-up.ps1`. Infection không chạy được trên máy này (thiếu PCOV): chỉ chạy ở CI.

## Review Focus

1. `PATCH {"salary": null}` hoặc `{"salary": "abc"}` khi thiếu `employee.salary.update`: 403, không phải 200 hay 422 **[RF1, Task 4]**.
2. CCCD `"079 201.003-456"` trùng `079201003456` thì 409; 11 chữ số hoặc có chữ cái thì 422 **[RF2, Task 4]**.
3. `filter[q]=%` hoặc `_` chỉ khớp ký tự đó, không khớp mọi dòng **[RF3, Task 6]**.
4. Cùng một CCCD ở hai workspace: cả hai tạo được, `national_id_index` khác nhau **[RF4, Task 2]**.
5. `salary.amount` âm/thập phân/chuỗi hoặc `currency` viết thường: 422; `PATCH {}` rỗng: 200, không ghi audit **[RF5, Task 4]**.

## Cấu trúc file

| File | Việc |
| :-- | :-- |
| `app/Shared/Security/Encryption/{DataKeyring,EncryptedAttribute,EncryptionException}.php` (mới) | keyring, cast, lỗi |
| `app/Shared/Security/Hashing/BlindIndex.php` (mới) | blind index |
| `app/Shared/Support/Normalizers/EmailNormalizer.php` (mới) | cắt khoảng trắng + chữ thường (chưa có trong code; P2-05 dùng lại) |
| `config/security.php`, `.env.example`, `phpunit.xml`, `.github/workflows/ci.yml`, `scripts/check-env.ps1` (sửa/mới) | khoá và biến môi trường |
| `database/migrations/2026_11_30_000001_add_confidential_columns_to_employees.php` (mới) | cột + chỉ mục duy nhất |
| `app/Modules/HRM/Infrastructure/Persistence/Models/Employee.php` (sửa) | casts, `$fillable`, hook chỉ mục |
| `app/Shared/Contracts/{DepartmentRegistry,PositionRegistry,EmployeeMembership}.php` (mới) | contract |
| `app/Modules/Organization/Infrastructure/Services/{EloquentDepartmentRegistry,EloquentPositionRegistry}.php`, `app/Modules/Tenant/Infrastructure/Services/EloquentEmployeeMembership.php` (mới), các `ModuleServiceProvider` (sửa) | cài contract |
| `app/Modules/Organization/Application/Positions/ManagePositions.php` (sửa) | `FOR UPDATE` khi xoá |
| `app/Modules/HRM/Application/Employees/{ManageEmployees,EmployeeAccess,EmployeeFieldGuard,NationalIdNormalizer,SensitiveGroup,ConfidentialReadAudit}.php` (mới) | use case và bảo vệ |
| `app/Shared/Http/Resources/GuardedResource.php` (sửa) | thu thập trường đã lộ |
| `app/Modules/HRM/Presentation/Http/{Controllers/EmployeeController.php (sửa), Requests/{Store,Update,ChangeStatus}EmployeeRequest.php (mới), Resources/EmployeeResource.php (sửa), routes.php (sửa)}` | API |
| `docs/database/schema_core_identity.sql`, `docs/security/security-policy.md`, `docs/plan/phase-2-organization.md` (sửa) | tài liệu |
| `backend/infection.employees.json5`, `.github/workflows/mutation-employees.yml` (mới) | Infection (workflow riêng, mẫu `mutation-shared.yml`, chủ yếu `workflow_dispatch`, để không kéo chạy lại job Authorization; có đủ bốn biến khoá thử) |
| `tests/Unit/Security/*`, `tests/Schema/EmployeeConfidentialColumnsTest.php`, `tests/Architecture/*`, `tests/Auth/Employee{Write,SensitiveRead,AssignmentConcurrency,List}Test.php` (mới) | test |

---

### Task 1: Lõi mã hoá và blind index

**Files:** tạo `app/Shared/Security/Encryption/*`, `app/Shared/Security/Hashing/BlindIndex.php`, `app/Shared/Support/Normalizers/EmailNormalizer.php`, `config/security.php`; sửa `.env.example`, `phpunit.xml` (khoá thử giả, không phải khoá thật), `.github/workflows/ci.yml` (job backend và e2e thật), `scripts/check-env.ps1` (kiểm có khoá); test `tests/Unit/Security/{DataKeyringTest,EncryptedAttributeTest,BlindIndexTest}.php`.

**Interfaces:**
- Produces: `DataKeyring::__construct(array $keys, int $current)` (`$keys`: phiên bản => 32 byte nhị phân), `DataKeyring::fromConfig(): self`, `encrypt(string $plain, string $purpose): string`, `decrypt(string $payload, string $purpose): string`; mọi lỗi ném `EncryptionException`.
- Produces: `EncryptedAttribute implements CastsAttributes`, dùng `EncryptedAttribute::class.':employees.salary,json'` (tham số 1 là nhãn, tham số 2 `string` mặc định hoặc `json`); `null` và `''` lưu `NULL`.
- Produces: `BlindIndex::fromConfig(): self`, `compute(string $label, string $tenantId, string $normalized): string`, `candidates(string $label, string $tenantId, string $normalized): list<string>` (một chuỗi mỗi phiên bản khoá đã cấu hình, hiện hành đứng đầu).
- Produces: `EmailNormalizer::normalize(string $email): string`.

- [ ] **Bước 1: test đỏ** `DataKeyringTest`: vòng khứ hồi; hai lần mã hoá cùng đầu vào cho hai bản mã khác nhau; bản mã bắt đầu bằng `v1:`; sửa một byte thì `decrypt` ném `EncryptionException`; giải mã với nhãn khác thì ném; keyring `[1, 2]` hiện hành 2 vẫn giải mã được bản mã `v1:`; phiên bản không có trong cấu hình thì ném; thiếu khoá hiện hành thì `fromConfig()` ném; đổi `APP_KEY` không làm hỏng giải mã. `EncryptedAttributeTest`: `null` và `''` lưu `NULL`; `json` khứ hồi mảng; giá trị lưu không chứa bản rõ. `BlindIndexTest`: cùng đầu vào cho cùng kết quả; khác `tenantId` thì khác; khác nhãn thì khác; `candidates` có mặt `compute` hiện hành và bản của phiên bản cũ; `EmailNormalizer::normalize(' Jane@Example.TEST ')` = `jane@example.test`.
- [ ] **Bước 2:** chạy `vendor/bin/pest tests/Unit/Security`; mong đợi FAIL (lớp chưa có).
- [ ] **Bước 3:** cài các lớp theo Ràng buộc chung. `config/security.php` đọc env, giải base64, kiểm đúng 32 byte; nối độ dài vào HMAC đúng định dạng.
- [ ] **Bước 4:** chạy lại `tests/Unit/Security` và `vendor/bin/deptrac analyse`; mong đợi PASS. Thêm khoá thử vào `phpunit.xml`, `ci.yml`, `.env.example` (chỗ trống + lệnh `php -r "echo base64_encode(random_bytes(32));"`).
- [ ] **Bước 5: commit** `feat(security): add data keyring, encrypted attribute cast and blind index`.

### Task 2: Cột nhạy cảm, model, tài liệu dữ liệu

**Files:** tạo migration (bảng ở trên); sửa `Employee.php`, `docs/database/schema_core_identity.sql`, `docs/security/security-policy.md` (mục 1 bảng ánh xạ; mục 2 dòng "Ghi"); test `tests/Schema/EmployeeConfidentialColumnsTest.php`, `tests/Architecture/ConfidentialColumnsTest.php`.

**Interfaces:**
- Produces: cột `salary`, `contract`, `national_id`, `date_of_birth`, `address`, `bank_account` (`TEXT NULL`), `national_id_index VARCHAR(80) NULL`; chỉ mục duy nhất một phần `uq_employees_email (tenant_id, lower(email)) WHERE deleted_at IS NULL` và `uq_employees_national_id (tenant_id, national_id_index) WHERE deleted_at IS NULL AND national_id_index IS NOT NULL`.
- Produces: `Employee::CONFIDENTIAL = ['salary' => 'json', 'contract' => 'json', 'national_id' => 'string', 'date_of_birth' => 'string', 'address' => 'string', 'bank_account' => 'string']`, casts tương ứng bằng `EncryptedAttribute`; hook `saving` đặt `national_id_index` khi `national_id` đổi, dùng `TenantContext::current()` (không có tenant thì ném); `$fillable` thêm `position_id` và sáu cột trên (không có `national_id_index`).

- [ ] **Bước 1: test đỏ** `EmployeeConfidentialColumnsTest`: ghi một nhân viên có đủ sáu trường, đọc thẳng DB bằng `Fx::db()`: không cột nào chứa bản rõ (so với giá trị đã ghi), cột bắt đầu bằng `v1:`; `$employee->salary` trả mảng gốc; [RF4] hai workspace cùng CCCD đều tạo được và `national_id_index` khác nhau; trùng CCCD trong một workspace ném lỗi 23505 `uq_employees_national_id`; xoá mềm xong dùng lại được; email trùng khác hoa thường ném 23505 `uq_employees_email`. `ConfidentialColumnsTest` (kiến trúc): mọi khoá của `Employee::CONFIDENTIAL` có cast `EncryptedAttribute` và có mặt trong `schema_core_identity.sql`. Chạy: FAIL.
- [ ] **Bước 2:** viết migration (`down()` bỏ chỉ mục rồi cột), sửa model, cập nhật `schema_core_identity.sql` và `security-policy.md`.
- [ ] **Bước 3:** chạy `vendor/bin/pest --group=schema,rls` và hai file test mới, cùng test đối chiếu migration với `schema_core_identity.sql` (nhóm `db`); mong đợi PASS. Kiểm `perf:seed` và `e2e:seed` vẫn chạy (`PerfSeedCommandTest`, `E2eCommandsTest`; `perf:seed` phải sinh email khác nhau trong một workspace).
- [ ] **Bước 4: commit** `feat(db): add encrypted confidential columns and unique email and national id to employees`.

### Task 3: Contract đăng ký, khoá khi gán, xoá vị trí

**Files:** tạo 3 contract và 3 lớp cài (bảng trên); sửa `ModuleServiceProvider` của Organization và Tenant, `ManagePositions.php`; test `tests/Auth/EmployeeAssignmentConcurrencyTest.php` (mẫu `DepartmentConcurrencyTest`), `tests/Feature/Authorization/RegistryContractsTest.php`.

**Interfaces:**
- Produces: `DepartmentRegistry::isLiveUnderLock(string $id): bool` (lấy `pg_advisory_xact_lock(hashtext('departments:<tenant>'))` rồi kiểm phòng ban chưa xoá mềm của tenant hiện tại); `PositionRegistry::isLiveUnderLock(string $id): bool` (`SELECT ... FOR SHARE` dòng vị trí rồi kiểm chưa xoá mềm); `EmployeeMembership::isLinked(string $employeeId): bool` (còn dòng `tenant_users.employee_id` trỏ tới).
- Consumes: `PositionOccupancy::isHeld` (có sẵn).

- [ ] **Bước 1: test đỏ:** `RegistryContractsTest`: phòng ban/vị trí sống → true; đã xoá mềm, của workspace khác, không tồn tại → false; `isLinked` true khi có `tenant_users` trỏ, false khi không. `EmployeeAssignmentConcurrencyTest` (hai kết nối thật): (a) giao dịch A giữ `isLiveUnderLock` + ghi nhân viên vào vị trí chưa commit, giao dịch B xoá vị trí: B chờ rồi nhận 409 `position_in_use`; (b) B xoá vị trí trước (giữ khoá), A gán sau: A thấy `false`; tương tự cho phòng ban qua `ManageDepartments::delete`. Chạy: FAIL.
- [ ] **Bước 2:** cài lớp; `ManagePositions::delete` lấy `FOR UPDATE` dòng vị trí trước `isHeld`, nếu dòng đã xoá mềm thì không làm gì.
- [ ] **Bước 3:** chạy hai file mới + `PositionApiTest`, `DepartmentConcurrencyTest`, deptrac; mong đợi PASS.
- [ ] **Bước 4: commit** `feat(org): add department and position registries, employee membership contract and lock position delete`.

### Task 4: `ManageEmployees`, bảo vệ trường, audit ghi

**Files:** tạo `ManageEmployees`, `EmployeeAccess`, `EmployeeFieldGuard`, `NationalIdNormalizer`, `SensitiveGroup` (thư mục `Application/Employees`); test `tests/Auth/EmployeeWriteTest.php` (gọi qua `Http::send` với `ScopeFixtures::person` và `::token`, như `PositionApiTest`), `tests/Unit/EmployeeFieldGuardTest.php`.

**Interfaces:**
- Produces: `enum SensitiveGroup: string { Salary = 'salary'; Contract = 'contract'; PersonalData = 'personal_data' }` với `fields(): list<string>` (`personal_data`: `national_id`, `date_of_birth`, `address`, `bank_account`), `viewPermission(): string`, `updatePermission(): string`, `static forField(string $field): ?self`.
- Produces: `NationalIdNormalizer::normalize(string $raw): ?string` (null khi không phải 9/12 chữ số).
- Produces: `EmployeeFieldGuard::assertMayWrite(Request $request, array $body, Employee $target, ?string $targetDepartmentId = null): void`: với mỗi khoá nhạy cảm có mặt (`array_key_exists`), `SensitiveDataAccess::allows($request, <nhóm>.update, $target)` và, khi `$targetDepartmentId` khác phòng ban hiện tại, cũng trên `clone $target` đã đổi `department_id`; thiếu thì ném `BusinessException('forbidden', ..., 403, ['fields' => [...]])`. Khi tạo, `$target` là `new Employee(['department_id' => ...])` chưa lưu.
- Produces: `EmployeeAccess::find(string $id): Employee` (404), `assertInScope(Request $request, string $permission, Employee $employee): void` (403), `assertDepartmentInScope(Request $request, string $permission, ?string $departmentId, ?Employee $current = null): void` (403; scope hẹp mà `null`/ngoài scope thì 403).
- Produces: `ManageEmployees::create(array $data): Employee`, `update(Employee $employee, array $data): Employee`, `changeStatus(Employee $employee, string $status, ?string $reason): Employee`, `delete(Employee $employee): void`. Dùng `DepartmentRegistry`, `PositionRegistry`, `EmployeeMembership`, `AuditLogger`; bắt 23505 theo tên chỉ mục để trả 409 đúng mã; `update` rỗng hoặc không đổi thì không ghi và không audit; `changeStatus` cùng giá trị thì không audit.

- [ ] **Bước 1: test đỏ** `EmployeeFieldGuardTest` (đơn vị, `SensitiveDataAccess` giả): khoá có mặt với giá trị `null`, `''`, `"abc"` đều bị coi là có mặt; đổi phòng ban kèm lương: quyền phải với tới **cả** bản ghi cũ và đích (hai chiều). `EmployeeWriteTest` (từng nhánh của thứ tự kiểm tra, mỗi ca khẳng định cả mã lỗi lẫn "không ghi gì vào DB"): tạo đủ trường; **[RF1]** `{"salary": null}` và `{"salary": "abc"}` không quyền: 403 `forbidden`, `details.fields` = `["salary"]`; **[RF2]** CCCD có dấu cách/chấm/gạch trùng thì 409 `national_id_taken` (thông báo không nêu ai), 11 số hoặc có chữ thì 422; **[RF5]** `salary.amount` `-1`, `1.5`, `"100"`, `currency` `vnd`: 422, `PATCH {}`: 200 và không có dòng audit; 404 trước 403 trước 422; phòng ban/vị trí đã xoá mềm hoặc của workspace khác: 422 `department_not_found`/`position_not_found`; phòng ban đích ngoài scope: 403; mã và email trùng (khác hoa thường): 409; `DELETE` nhân viên còn thành viên trỏ tới: 409 `employee_linked_to_member`, còn lại xoá mềm và dùng lại được mã; audit: dòng `employee.updated` có `salary` = `[redacted]` ở cả cũ và mới và **không** chứa số tiền thật; `status` đổi có `reason` trong audit. Chạy: FAIL.
- [ ] **Bước 2:** cài các lớp. `ManageEmployees` bọc `DB::transaction`; chỉ lấy `isLiveUnderLock` khi `department_id`/`position_id` thật sự đổi.
- [ ] **Bước 3:** chạy hai file test; mong đợi PASS. **Làm hỏng có chủ đích:** bỏ kiểm `array_key_exists` (đổi thành kiểm giá trị khác `null`), bỏ kiểm bản ghi đích, bỏ `[redacted]`; mỗi lần phải có test đỏ, rồi khôi phục.
- [ ] **Bước 4: commit** `feat(hrm): add employee write use cases with field-level permission guard`.

### Task 5: API, `EmployeeResource` nhạy cảm, audit đọc

**Files:** sửa `EmployeeController`, `EmployeeResource`, `routes.php`, `GuardedResource.php`; tạo 3 Request (có `bodyParameters()` cho Scribe), `ConfidentialReadAudit`; test `tests/Auth/EmployeeSensitiveReadTest.php`, `tests/Architecture/EmployeeControllerAuditTest.php`.

**Interfaces:**
- Produces: route `GET /employees/{id}` (`employee.view`), `POST /employees` (`employee.create`), `PATCH /employees/{id}` (`employee.update`), `POST /employees/{id}/status` (`employee.update`), `DELETE /employees/{id}` (`employee.delete`); trả `EmployeeResource` (trừ `DELETE`: 204). Request: `employee_code` `^[A-Za-z0-9][A-Za-z0-9._-]{0,49}$`, `full_name` 1..255 không ký tự điều khiển, `email` hợp lệ <= 255 (qua `EmailNormalizer`), `phone` <= 50, `joined_date` và `date_of_birth` `Y-m-d`, `address` <= 500, `bank_account` 1..50, `status` thuộc `ACTIVE|LEAVE|TERMINATED`.
- Produces: `GuardedResource::disclosed(Request $request): array` (id bản ghi => danh sách trường đã giữ lại), được `toArray()` ghi vào `$request->attributes`; hành vi hiện có không đổi.
- Produces: `ConfidentialReadAudit::flush(Request $request, ?string $resourceId = null): void` ghi một dòng `employee.confidential_read` (`new_values = {fields, employee_ids, count}`) khi `disclosed()` không rỗng, ngược lại không làm gì. Controller gọi nó sau khi dựng xong resource, trước `return`, ở mọi action trả `EmployeeResource`.
- `EmployeeResource` thêm `position_id` và, trong `guardedFields()`: `salary`, `contract` (quyền `employee.<nhóm>.view`), `national_id`, `date_of_birth`, `address`, `bank_account` (`employee.personal_data.view`).

- [ ] **Bước 1: test đỏ** `EmployeeSensitiveReadTest`: ma trận scope (`OWN`, `DEPARTMENT`, `TENANT`) x ba nhóm quyền: trường chỉ có mặt trên bản ghi scope với tới, vắng hẳn (không `null`) khi thiếu; token tích hợp không bao giờ thấy; danh sách một trang lộ trường cho nhiều nhân viên chỉ sinh **một** dòng `employee.confidential_read` với `count` và `employee_ids` đúng, không chứa giá trị; response không lộ trường thì không có dòng audit; cùng hành vi cho `GET {id}`, `POST`, `PATCH`, `POST status`; làm `AuditLogger` ném lỗi thì cả bốn đều 500 và thân phản hồi không chứa trường nhạy cảm; bản ghi vừa ghi trả lương theo quyền xem của người gọi. `EmployeeControllerAuditTest`: mọi action của `EmployeeController` trả `EmployeeResource` có gọi `ConfidentialReadAudit::flush`. Giữ `ScopedSensitiveFieldsTest` xanh. Chạy: FAIL.
- [ ] **Bước 2:** cài; controller đi theo thứ tự `EmployeeAccess` → `EmployeeFieldGuard` → validate (Request chạy **sau** guard: đặt guard ở middleware route hoặc đầu action và gọi `$request->validated()` sau đó; không dùng validation tự động của `FormRequest` trước guard) → `ManageEmployees`.
- [ ] **Bước 3:** chạy `tests/Auth/Employee*`, `ScopedSensitiveFieldsTest`, `SensitiveFieldsTest`, `CrossTenantRouteSweepTest` (route mới phải có ca, danh sách lấy từ router), `PermissionRouteTest`; mong đợi PASS.
- [ ] **Bước 4: commit** `feat(hrm): add employee API with guarded confidential fields and read audit`.

### Task 6: Danh sách, vai trò mặc định, hợp đồng, Infection, bằng chứng

**Files:** sửa `EmployeeController::index`; test `tests/Auth/EmployeeListTest.php`, `RbacMatrixTest.php`, `Contract/ApiContractTest.php`, `AuditTrailTest.php`, `AttackScenariosTest.php`; tạo `backend/infection.employees.json5`, `.github/workflows/mutation-employees.yml`, `docs/evidence/P2-03/index.md`; sửa `docs/plan/phase-2-organization.md`.

**Interfaces:**
- Produces: `filter[q]` (`ILIKE '%q%'` trên `full_name`, `employee_code`, `email`, escape `\`, `%`, `_`), `filter[position_id]` (UUID), `filter[national_id]` (chuẩn hoá rồi `IN` các `candidates`; cần `employee.personal_data.view` nếu không 403; **áp thêm** `DataScopeFilter::apply(..., 'employee.personal_data.view', ScopeColumns::employees())`).

- [ ] **Bước 1: test đỏ** `EmployeeListTest`: **[RF3]** `filter[q]=%` và `_` chỉ khớp tên chứa đúng ký tự đó; `q` khớp tên, mã, email; lọc `position_id`; phân trang và `meta.total` đúng theo scope; `filter[national_id]` tìm được qua định dạng khác nhau của cùng CCCD; không có `personal_data.view`: 403; có `employee.view` `TENANT` nhưng `personal_data.view` `DEPARTMENT`, tìm CCCD của nhân viên phòng khác: danh sách rỗng, giống hệt CCCD không tồn tại. `RbacMatrixTest`: không vai trò hệ thống nào ngoài Chủ sở hữu có `employee.salary|contract|personal_data.*`. Thêm ca cho route mới ở `ApiContractTest` (so trường từng dòng), `AuditTrailTest`, `AttackScenariosTest` (mass assignment `status`, `user_id`, `tenant_id`, `national_id_index`: bỏ qua). Chạy: FAIL.
- [ ] **Bước 2:** cài bộ lọc; đo `filter[q]` trên `nexus_perf` (workspace 10.000 nhân viên) và ghi số liệu vào bằng chứng; nếu chậm thì ghi vào backlog việc thêm trigram sau khi `members-search` vào `main`, không thêm chỉ mục lúc này.
- [ ] **Bước 3:** `infection.employees.json5` bao `app/Shared/Security` và `EmployeeFieldGuard`, `EmployeeAccess`, `NationalIdNormalizer`; tạo `.github/workflows/mutation-employees.yml` (mẫu `mutation-shared.yml`, ngưỡng 70, `workflow_dispatch` + một lần khi chính file workflow/cấu hình đổi; **không** gộp vào `mutation.yml`; khai bốn biến khoá thử `DATA_KEY_V1`, `DATA_KEY_CURRENT`, `BLIND_INDEX_KEY_V1`, `BLIND_INDEX_KEY_CURRENT`).
- [ ] **Bước 4:** chạy bộ đầy đủ (`vendor/bin/pest` tuần tự, không `--parallel`), pint, phpstan, deptrac, `composer` kiểm OpenAPI; viết `docs/evidence/P2-03/index.md` (số test, kết quả đo, các lần làm hỏng có chủ đích); cập nhật `phase-2-organization.md` P2-03 thành **"Xong local, chờ CI"** (chỉ đánh "Xong" khi CI xanh, số test khớp local và Infection >= 70% ở CI).
- [ ] **Bước 5: commit** `feat(hrm): add employee search, filters and close P2-03 evidence`.

---

## Tự rà

- **Phủ thiết kế:** 4.1 → T1, T2, T5; 4.2 → T1; 4.3 → T1, T2, T4, T6; 4.4 → T4; 4.5 → T5 (đọc), T4 (ghi); 4.6 → T3, T4; 4.7 → T2, T4, T6; 4.8 → T2, T6; mục 6 (khoá cho CI) → T1.
- **Điều đã sửa so với bản kế hoạch thiết kế:** `EmailNormalizer` **chưa có** trong code (chỉ có trong `docs/architecture/shared-foundation.md`), nên Task 1 tạo mới thay vì "dùng cái hiện có".
- **Điểm cần chú ý khi làm:** validation của `FormRequest` mặc định chạy trước controller, nên guard 403 phải chạy **trước** nó (Task 5 Bước 2); `IdentifyTenant` chạy `$next` trong transaction và biến 5xx thành rollback, nên audit đọc lỗi không để lọt dữ liệu; Infection chỉ chạy được ở CI.
