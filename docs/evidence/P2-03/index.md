# Bằng chứng P2-03 · API nhân viên (dữ liệu nhạy cảm)

Trạng thái: **Xong (02/12/2026).** Làm xong local 30/11/2026; đã vào `main` ngày 01/12/2026 sau P2-01, P2-02 (nhánh `feature/p2-03-employees` đã xoá). CI `main` xanh: run 46609480446 (01/12/2026) và run 46794604579 (02/12/2026, `e04e5c7`). **Infection** (`mutation-employees.yml`, chạy tay trên `main`, ngưỡng `--min-msi=70` và `--min-covered-msi=70`; máy này thiếu PCOV nên chỉ chạy ở CI): run 46623142842 **đạt**, Covered Code MSI **82%** (286 mutant bị test bắt, 61 mutant có phủ nhưng lọt).

Thiết kế: [p2-03-employees-ke-hoach.md](../../plan/p2-03-employees-ke-hoach.md); kế hoạch triển khai: [p2-03-employees-trien-khai.md](../../plan/p2-03-employees-trien-khai.md).

## Làm gì

- **Lõi mã hoá `Shared/Security`:** `DataKeyring` (XChaCha20-Poly1305 của libsodium, khoá 32 byte từ `config/security.php`, **không bao giờ `APP_KEY`**, bản mã `v<phiên bản>:<base64(nonce || ciphertext)>`, nhãn cột `employees.<cột>` làm dữ liệu bổ sung nên bản mã chép sang cột khác không giải mã được), cast `EncryptedAttribute`, `BlindIndex` (HMAC-SHA256, khoá riêng, đầu vào gắn nhãn cột + `tenant_id`, mỗi phần có độ dài đứng trước), `KeySet`, `EmailNormalizer`. Thiếu khoá hoặc sai kích thước thì ném `EncryptionException` (fail closed) khi dùng; route không đụng cột này vẫn chạy.
- **Cột nhạy cảm của `employees`** (migration `2026_11_30_000001`): `salary`, `contract`, `national_id`, `date_of_birth`, `address`, `bank_account` (`TEXT`, mã hoá), `national_id_index` (`VARCHAR(80)`, blind index); chỉ mục duy nhất một phần `uq_employees_email (tenant_id, lower(email))` và `uq_employees_national_id (tenant_id, national_id_index)`, đều chỉ trong số dòng chưa xoá. `Employee::CONFIDENTIAL` liệt kê sáu cột; hook `saving` chuẩn hoá CCCD (`NationalIdNormalizer`: bỏ dấu cách, chấm, gạch; đúng 9 hoặc 12 chữ số) rồi tính chỉ mục. `schema_core_identity.sql` và `security-policy.md` (mục 1, 2) đã cập nhật.
- **Hợp đồng `Shared\Contracts`:** `DepartmentRegistry::isLiveUnderLock` (lấy khoá tư vấn `departments:<tenant>` rồi kiểm phòng ban chưa xoá mềm), `PositionRegistry::isLiveUnderLock` (`FOR SHARE`), `EmployeeMembership::isLinked` (Tenant cài, HRM không đọc `tenant_users`). `ManagePositions::delete` giờ `FOR UPDATE` dòng vị trí **trước** khi đếm người giữ, nên gán và xoá nối tiếp nhau.
- **API** (module HRM): `GET /employees` (thêm `filter[q]`, `filter[position_id]`, `filter[national_id]`), `GET /employees/{id}`, `POST /employees`, `PATCH /employees/{id}`, `POST /employees/{id}/status`, `DELETE /employees/{id}`. Use case `ManageEmployees`; `EmployeeAccess` (scope), `EmployeeFieldGuard` (403 theo khoá có mặt), `EmployeeSearch`, `ConfidentialReadAudit`.
- **403 quyền trường:** body có khoá nhạy cảm (kể cả `null`, rỗng, sai kiểu) mà thiếu quyền `.update` tương ứng thì 403 `forbidden` cho cả request, `details.fields` là tên khoá đã gửi, **trước** kiểm tra dữ liệu (422) nhờ chạy trong `authorize()` của FormRequest. Quyền phải với tới bản ghi **cả trước lẫn sau khi chuyển phòng ban**.
- **Đọc:** `EmployeeResource` bỏ hẳn trường (không để `null`) khi thiếu quyền xem; `GuardedResource::takeDisclosed` ghi lại trường nào thật sự lộ cho bản ghi nào, controller gọi `ConfidentialReadAudit::flush` **trước khi trả response**, ghi **một** dòng `employee.confidential_read` (id, tên trường, số lượng; không giá trị) cho mọi endpoint trả `EmployeeResource` (kể cả `POST`, `PATCH`, `status`). Ghi audit lỗi thì request 500, rollback, không dữ liệu nào ra ngoài.
- **Audit ghi:** `employee.created|updated|deleted|status_changed`; trường nhạy cảm chỉ ghi tên, giá trị là `[redacted]` (cả cũ và mới); `PATCH` không đổi gì và đổi sang cùng trạng thái thì không ghi.
- **Quyền mặc định:** sáu quyền `employee.salary|contract|personal_data.view/update` **không vai trò hệ thống nào giữ ngoài Chủ sở hữu** (xem "Điều cần biết").
- **Infection:** `backend/infection.employees.json5` + `.github/workflows/mutation-employees.yml` (tách khỏi `mutation.yml`; chỉ `workflow_dispatch` và một lần khi chính tệp đổi; có bốn biến khoá thử). Khoá thử cũng ở `phpunit.xml`, `ci.yml` (job backend và e2e thật), `.env.example`; `scripts/ensure-env.ps1` sinh khoá cho `backend\.env` (chỉ khi còn trống, không in ra), `scripts/check-env.ps1` kiểm có đủ.

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Unit/Security/{DataKeyring,BlindIndex}Test.php`, `tests/Feature/Security/EncryptedAttributeTest.php` | khứ hồi, nonce mới mỗi lần, sửa một byte, sai nhãn cột, bản mã `v1` đọc được khi hiện hành là `v2`, thiếu/sai khoá, đổi `APP_KEY` không ảnh hưởng, chỉ mục khác theo tenant/nhãn/giá trị, không nhập nhằng ranh giới | 29 |
| `tests/Unit/NationalIdNormalizerTest.php` | các cách viết CCCD/CMND, 11 chữ số, chữ cái, chữ số toàn góc | 12 |
| `tests/Schema/EmployeeConfidentialColumnsTest.php`, `tests/Feature/Security/ConfidentialColumnsTest.php` | đọc thẳng DB không thấy bản rõ, chỉ mục theo tenant **[RF4]**, trùng CCCD/email, dùng lại sau xoá mềm, cột nào cũng có cast riêng và có trong SQL tham chiếu | 13 |
| `tests/Auth/RegistryContractsTest.php`, `EmployeeAssignmentConcurrencyTest.php` | ba hợp đồng; giữ khoá ở kết nối thứ hai: gán chờ xoá và ngược lại, **không đếm người giữ trước khi chờ khoá** | 9 |
| `tests/Feature/Security/EmployeeFieldGuardTest.php`, `tests/Auth/ManageEmployeesTest.php` | 403 theo khoá có mặt **[RF1]**, trước/sau khi chuyển phòng ban; use case, 409, audit không lộ giá trị, no-op không audit | 30 |
| `tests/Auth/EmployeeWriteTest.php`, `EmployeeSensitiveReadTest.php`, `tests/Feature/Security/GuardedResourceDisclosureTest.php`, `tests/Architecture/EmployeeControllerAuditTest.php` | thứ tự 404, 403 scope, 403 trường, 422, 409; 20 ca dữ liệu sai **[RF2][RF5]**; ma trận quyền x nhóm; audit đọc một dòng, ghi lỗi thì 500 và rollback | 68 |
| `tests/Auth/EmployeeListTest.php` | tìm kiếm không phân biệt hoa thường, ký tự đại diện là ký tự thường **[RF3]**, lọc vị trí, không vượt scope, tra CCCD (mọi cách viết, hai scope cùng áp, câu trả lời giống hệt khi không có), xoay khoá chỉ mục | 18 |
| `tests/Contract/ApiContractTest.php` | `answers the employee write endpoints as documented`: mọi endpoint, mọi status đã khai | +1 |
| `CrossTenantRouteSweepTest`, `AttackScenariosTest`, `ScopedListsTest` | 4 route mới vào quét chéo tenant; SQL trong `filter[q]`, `filter[national_id]` và trong trường nhân viên | (sửa) |
| `RbacMatrixTest`, `PermissionCatalogTest`, `PermissionCheckerTest`, `SystemRolesTest`, `ScopedSensitiveFieldsTest`, `SensitiveFieldsTest` | ma trận mới: Owner 31, Admin 25, Member 5; mặc định sáu quyền nhạy cảm | (sửa 13 ca) |

**Kết quả:** backend `vendor/bin/pest` **1352 test qua, 6582 assertion** (trước P2-03 là 1154); Pint (`--test`), PHPStan (`--memory-limit=1G`), Deptrac sạch. Frontend không đụng tới (không có mã nào đọc dữ liệu nhân viên).

### Làm hỏng có chủ đích (mỗi lần phải đỏ, rồi khôi phục)

Tổng **43 phép làm hỏng, đều bị bắt** (một vài lần đầu lọt, đã siết test rồi làm lại):

| Nhóm | Bỏ/đổi gì |
| :-- | :-- |
| Mã hoá, chỉ mục | bỏ nhãn cột khỏi AEAD; nonce cố định; bỏ `tenant_id` khỏi chỉ mục; bỏ độ dài đứng trước; không đòi khoá hiện hành; không kiểm kích thước khoá |
| Cột, model | bỏ `tenant_id` khỏi chỉ mục CCCD; không chuẩn hoá CCCD; không xoá chỉ mục khi xoá CCCD; một cột để lộ bản rõ; unique email phân biệt hoa thường; unique CCCD không loại dòng đã xoá |
| Khoá, hợp đồng | bỏ `FOR SHARE`; bỏ `FOR UPDATE` khi xoá vị trí (**lọt lần đầu** vì câu `UPDATE` tự chờ: đã siết test bằng "chưa được đếm nhân viên trước khi chờ"); bỏ khoá cây phòng ban; đếm cả phòng ban đã xoá; đếm cả thành viên đã gỡ |
| Bảo vệ trường, use case | quyết định theo giá trị (bỏ `null`); chỉ kiểm bản ghi cũ; chỉ kiểm bản ghi sau khi chuyển; audit chứa giá trị; sửa không đổi gì vẫn ghi; xoá bỏ qua thành viên đang gắn; không kiểm phòng ban còn sống; không chuẩn hoá email; cùng trạng thái vẫn audit |
| API, audit đọc | `national_id` không khai báo là nhạy cảm; `GuardedResource` không ghi nhận; `show` và `index` không ghi audit đọc; `store` bỏ guard; `update` bỏ kiểm scope; bỏ kiểm phòng ban đích; `destroy` bỏ kiểm scope; `create` bỏ kiểm scope; `national_id` hiện theo quyền sai |
| Danh sách, quyền mặc định | không escape ký tự đại diện; tra CCCD không thu hẹp theo scope dữ liệu cá nhân, không kiểm quyền, bỏ qua workspace, chỉ thử phiên bản khoá hiện hành (**lọt lần đầu**: thêm ca xoay khoá chỉ mục); trả lại quyền mặc định cho Admin hoặc Member |

## Đo hiệu năng `filter[q]` (nexus_perf, workspace lớn 10.000 nhân viên)

`EXPLAIN (ANALYZE, BUFFERS)` bằng superuser trên `nexus_perf` sau `VACUUM ANALYZE` (bảng 12.970 dòng; số tương đối, không phải production):

| Truy vấn | Thời gian |
| :-- | --: |
| trang đầu, từ khoá hiếm (0 dòng khớp) | 5,5 ms |
| đếm, từ khoá hiếm | 5,4 ms |
| trang đầu, từ khoá phổ biến (10.000 khớp, top-N heapsort) | 6,9 ms |
| đếm, từ khoá phổ biến | 6,2 ms |
| tra CCCD qua chỉ mục (`uq_employees_national_id`, Index Scan) | 0,02 ms |

`ILIKE '%...%'` quét hết dòng của workspace (Seq Scan), nhưng với một workspace cỡ 10.000 vẫn dưới 10 ms nên **chưa thêm trigram** (`pg_trgm` nằm ở nhánh `feature/members-search` chưa merge). Nếu một workspace thật lớn hơn nhiều thì thêm chỉ mục GIN trigram sau khi nhánh đó vào `main` (ghi vào backlog).

## Danh sách bắt buộc mục 6 (cột và chỉ mục mới trên bảng có sẵn)

- [x] Không có bảng mới; `tenant_id`, `UNIQUE (tenant_id, id)`, composite FK, RLS `FORCE` của `employees` không đổi (`RowLevelSecurityTest`, `ForeignKeyIndexTest` vẫn xanh).
- [x] Hai chỉ mục duy nhất mới đều bắt đầu bằng `tenant_id` và là partial (`deleted_at IS NULL`).
- [x] Migration có `down()` (bỏ chỉ mục rồi cột), kiểm bằng `MigrationLifecycleTest`; `schema_core_identity.sql` đã cập nhật, `SchemaMatchesReferenceTest` đối chiếu từng đối tượng.
- [x] Bảng ánh xạ dữ liệu ở `security-policy.md` mục 1 đã cập nhật cho từng cột Confidential.
- [x] Test cách ly tenant: quét chéo tenant cho 4 route mới; CCCD giống nhau ở hai workspace cho hai chỉ mục khác nhau, không tìm thấy chéo workspace.

## Điều cần biết (lệch so với kế hoạch, hoặc user cần quyết)

1. **Quyền mặc định thật ra đã khác giả định.** Từ P1-10, Admin giữ đủ 31 quyền và Member xem được lương, hợp đồng, dữ liệu cá nhân **của chính mình** (OWN). Bản thiết kế ghi "không vai trò hệ thống nào có ngoài Chủ sở hữu" như thể đó là hiện trạng. P2-03 **đổi** mặc định đúng như đã duyệt: Admin còn 25 quyền, Member 5. Hệ quả: nhân viên (vai trò Member) **không còn tự xem được lương của mình** cho tới khi chủ workspace cấp vai trò riêng; 13 ca test cũ khẳng định mặc định cũ đã được sửa. Chỉ áp cho vai trò **tạo mới**: workspace đã có vai trò hệ thống giữ nguyên cấu hình (chưa có migration gỡ quyền khỏi workspace cũ, vì chưa có workspace thật).
2. **Người có phạm vi hẹp gửi `department_id` không tồn tại** nhận 403 (không phải 422 như P2-01), vì 422 sẽ cho họ biết phòng ban đó không có; người có phạm vi cả workspace vẫn nhận 422 `department_not_found`.
3. **Tạo nhân viên:** phòng ban đích phải nằm trong phạm vi `employee.create` và được kiểm **trước** dữ liệu (nhóm với 403 quyền trường); phạm vi hẹp mà thiếu `department_id` thì 403.
4. **`bank_account: ""`** (và mọi chuỗi rỗng) thành `null` nhờ middleware `ConvertEmptyStringsToNull` của Laravel, nên là xoá trường chứ không phải 422.
5. **`status` không mass-assignable** (có chủ đích); `ManageEmployees::changeStatus` dùng `forceFill`. Test bắt được lỗi này ngay lần đầu (update im lặng bỏ qua `status`).
6. **Lớp hỗ trợ test** `Tests\Support\Employees` (hằng số và helper dùng chung giữa các tệp): hàm toàn cục của Pest bị nạp theo thứ tự tệp nên chạy lẻ một tệp sẽ lỗi.
7. **`EmailNormalizer` chưa từng có trong mã** (chỉ trong `shared-foundation.md`): tạo mới ở `Shared/Support/Normalizers`; P2-05 dùng lại.
8. `NationalIdNormalizer` đặt ở `Modules/HRM/Domain` (hook của model dùng), không ở Application như kế hoạch ghi.

## Còn dở

- Chạy `mutation-employees.yml` ở CI (Run workflow) và ghi điểm vào đây; đạt >= 70% mới đánh "Xong". Nghi ngờ phải xem: `ManageEmployees` (nhiều nhánh), `EmployeeSearch`.
- CI chưa chạy cho nhánh này (quota GitHub reset 01/12); sau đó rebase lên `main` (conflict dự kiến `docs/plan/backlog.md`, `phase-2-organization.md`).
- Mất khoá `DATA_KEY_*` là mất dữ liệu đã mã hoá: cần ghi vào runbook (Phase 7) việc lưu khoá tách khỏi bản sao lưu CSDL; xoay khoá và mã hoá lại dữ liệu cũ là P6-01.
- Frontend (P2-10) chưa có.
