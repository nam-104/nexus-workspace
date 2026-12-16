# Kế hoạch P2-08 · Import / export nhân viên (CSV)

> Trạng thái: **Đã duyệt (16/12/2026), đang triển khai.** Các điểm thiết kế đã chốt với user ở mục 6. Làm trên nhánh `feature/p2-08-employee-csv`, bốn bước, mỗi bước một commit sau khi user duyệt.

## 1. Mục tiêu và phạm vi

Nhập nhân viên từ file CSV chạy nền (có chế độ thử, báo cáo lỗi theo dòng) và xuất danh sách nhân viên ra CSV theo đúng phạm vi và quyền xem của người xuất. Một file 10.000 dòng phải chạy ổn định.

- **Làm:** hạ tầng đọc/ghi CSV an toàn; bảng theo dõi `import_jobs`; `POST /employees/imports` (multipart, `dry_run` hoặc `commit`), job nền `ImportEmployees`, `GET /employees/imports/{id}`; `GET /employees/export`; hai quyền mới `employee.import` và `employee.export`.
- **Không làm:** cập nhật nhân viên theo mã (import chỉ tạo mới); export nền kèm tải về; định dạng Excel; import phòng ban, vị trí.

## 2. Hiện trạng đã đọc

- `TenantStorage` (file theo `tenants/{tenant}/`, vùng `_tmp` có `putTemporary`, `getTemporary`, `purgeTemporary`), `TenantScopedJob` (job bắt buộc có tenant, tenant ghi vào payload khi dispatch), hàng đợi mặc định `database`.
- Không có thư viện CSV (không có `league/csv`) và không có endpoint upload nào; dùng hàm CSV của PHP.
- Luật ghi nhân viên nằm ở `EmployeeWriteRequest::employeeRules`; `ManageEmployees::create` lo kiểm tra phòng ban/vị trí còn sống, trùng mã/email, audit; `EmployeeFieldGuard` chặn cột nhạy cảm theo quyền `.update`; `EmployeeAccess` chặn tạo ngoài scope `employee.create`.
- `EmployeeSearch` + `DataScopeFilter` cho danh sách; `EmployeeResource` giấu cột nhạy cảm theo `employee.*.view`; `ConfidentialReadAudit` ghi audit đọc.
- `DatabaseAuditLogger` lấy người thực hiện từ `request()->user()`, nên job nền không có người thực hiện nếu không nói rõ.
- Mã phòng ban và vị trí đã là chữ hoa `[A-Z0-9_-]` và duy nhất trong workspace.

## 3. Thiết kế

- **Giới hạn:** mặc định **10.000 dòng và 10 MB**, cấu hình qua `IMPORT_MAX_ROWS` và `IMPORT_MAX_BYTES`; mỗi workspace một import chạy tại một thời điểm (chỉ mục duy nhất trên `import_jobs`).
- **File:** chỉ UTF-8 (có hoặc không BOM), phân cách bằng dấu phẩy, kiểm nội dung thật (không tin đuôi file, chặn byte null và file nhị phân), không ký tự thoát (`escape: ''`). Lưu tên UUID ở `TenantStorage` `_tmp/imports/`, **xoá trong `finally`** sau khi job xong dù thành công hay lỗi.
- **Cột:** `employee_code`, `full_name`, `email`, `phone`, `joined_date`, `department_code`, `position_code`, và các cột nhạy cảm `salary`, `contract_type`, `contract_start_date`, `contract_end_date`, `national_id`, `date_of_birth`, `address`, `bank_account`. Mã phòng ban và vị trí tra theo mã (viết hoa trước khi tra).
- **Nguyên tắc "tất cả hoặc không gì":** job kiểm **toàn bộ file trước khi ghi** (tra mã phòng ban/vị trí một lần; kiểm trùng `employee_code`, `email`, `national_id` trong file và với CSDL theo lô `WHERE IN`); có lỗi ở bất kỳ dòng nào thì không ghi gì vào `employees`, báo cáo giữ tối đa 500 lỗi đầu cùng tổng số lỗi và **không chứa giá trị** của ô (nhất là cột nhạy cảm).
- **Ghi:** khi `commit` và không lỗi, ghi theo lô 500 dòng trong một transaction (vẫn mã hoá và blind index đầy đủ, bắt `23505` phòng đua), **một dòng audit tóm tắt `employee.imported`** (`import_job_id`, số dòng tạo, tên các nhóm cột nhạy cảm có trong file) thay vì 10.000 dòng. Luật chuẩn hoá và kiểm tra dùng chung với API nhân viên, không có hai bộ luật.
- **Quyền:** `employee.import` và `employee.export` là on/off (Admin có, Member không).
  - Import cần `employee.import` + `employee.create`: phòng ban của từng dòng phải nằm trong scope `employee.create`; file có cột nhạy cảm thì từ chối cả file nếu người nhập thiếu quyền `.update` tương ứng phủ tới dòng đó.
  - Export cần `employee.export` + `employee.view`: đúng tập trong scope `employee.view`; từng dòng chỉ điền cột nhạy cảm khi `employee.*.view` phủ tới chính dòng đó.
- **Export:** đồng bộ, trần 10.000 dòng (đếm trước, vượt thì `422` bảo thu hẹp bộ lọc); ghi audit `employee.exported` (và audit đọc nhạy cảm nếu xuất cột nhạy cảm) **trước** khi trả dữ liệu; `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`; ô bắt đầu bằng `=`, `+`, `-`, `@`, tab hoặc xuống dòng được thêm dấu `'` đứng trước; khi nhập giữ nguyên giá trị là dữ liệu.
- **Ranh giới module:** `DepartmentRegistry` và `PositionRegistry` (Organization cài) thêm `idsByCodes`, `codesByIds` và `liveIdsUnderLock` (một câu SQL mỗi bảng, khoá một lần cho cả tập) để HRM không chạm bảng của Organization. `AuditLogger::record` nhận thêm `actorId` để job nền ghi đúng người.

## 4. Các bước triển khai

| Bước | Việc | Kiểm tra |
| :-- | :--- | :--- |
| **8.1** | Nền tảng: `CsvReader`, `CsvWriter`, `CsvCell`, `CsvLimits`; `config/imports.php`; `TenantStorage::deleteTemporary`; mở rộng hai registry; `AuditLogger` nhận `actorId`; bảng `import_jobs` (RLS, một import tại một thời điểm, báo cáo tối đa 500 mục). | Test đơn vị CSV (BOM, CRLF, nháy kép, dấu gạch ngược, dòng trống, mọi cách từ chối, ranh giới số dòng và byte, chống công thức); tra mã theo lô; khoá; chỉ mục và CHECK của `import_jobs`; làm hỏng có chủ đích. |
| **8.2** | `employee.import`; `POST /employees/imports`, job `ImportEmployees`, `GET /employees/imports/{id}`; kiểm toàn file trước khi ghi, ghi theo lô, một dòng audit tóm tắt. | File đúng, từng loại lỗi dòng, file lớn 10.000 dòng (đếm query), trùng mã trong file và với CSDL, scope và quyền cột nhạy cảm, không ghi gì khi có lỗi, file bị xoá trong mọi trường hợp, không ghi đè dữ liệu workspace khác. |
| **8.3** | `employee.export`; `GET /employees/export` theo scope và bộ lọc, quyền cột theo từng dòng, trần 10.000, audit trước khi trả. | Đúng tập trong scope, cột nhạy cảm theo từng dòng, chống công thức, tiêu đề, trần, audit fail-closed. |
| **8.4** | Kiểm thử hợp đồng, bảo mật, ma trận quyền, hiệu năng; nhãn tiếng Việt cho hai quyền; bằng chứng `docs/evidence/P2-08/`. | Toàn bộ Pest, lint, Vitest (`permissionLabels.test.ts`) xanh; bảng làm hỏng có chủ đích. |

## 5. Rủi ro đã xử lý trong thiết kế

- **90.000 truy vấn nếu gọi `ManageEmployees::create` 10.000 lần:** kiểm theo lô và ghi theo lô, một dòng audit tóm tắt.
- **Lộ lương và CCCD qua file, báo cáo, audit hoặc ổ đĩa:** file xoá trong `finally`, báo cáo không có giá trị ô, audit chỉ ghi tên nhóm cột; export lọc cột theo từng dòng.
- **CSV injection:** trung hoà khi xuất, không sửa dữ liệu khi nhập.
- **Import chạy mãi:** một import tại một thời điểm có thể kẹt nếu job chết; bước 8.2 phải có cách thu hồi import quá hạn.
- **Job nền không có người thực hiện:** `AuditLogger` nhận `actorId`.

## 6. Đã chốt với user (16/12/2026)

1. Hai quyền mới `employee.import` và `employee.export`, dạng on/off, Admin mặc định có, Member không.
2. Import chỉ tạo mới, không ghi đè; trùng mã hoặc email là lỗi của dòng đó.
3. Lỗi một dòng thì không ghi gì khi `commit`; `dry_run` luôn không ghi.
4. Cột phòng ban và vị trí dùng mã (`department_code`, `position_code`).
5. File có cột nhạy cảm mà người nhập thiếu quyền ghi tương ứng thì từ chối cả file; phòng ban ngoài scope `employee.create` thì dòng đó lỗi.
6. Export đồng bộ, trần 10.000 dòng, quá thì `422`.
7. Giới hạn import **10.000 dòng và 10 MB** (đổi từ 5.000 dòng và 5 MB để khớp tiêu chí xong), cấu hình qua `.env`; mỗi workspace một import tại một thời điểm.
8. Chỉ nhận UTF-8, dấu phẩy phân cách; mã khác (UTF-16 của Excel) bị từ chối kèm hướng dẫn.
9. Trung hoà công thức khi xuất, không sửa dữ liệu khi nhập.
10. Kèm các yêu cầu kỹ thuật: file lưu tên UUID và xoá trong `finally`; báo cáo lỗi không chứa giá trị nhạy cảm; `escape: ''` cho hàm CSV của PHP; nhãn tiếng Việt cho hai quyền trong `frontend/src/locales/vi.json`; export kiểm `COUNT` trước khi stream, ghi audit trước khi trả dữ liệu, đặt `Cache-Control: no-store` và `X-Content-Type-Options: nosniff`.
