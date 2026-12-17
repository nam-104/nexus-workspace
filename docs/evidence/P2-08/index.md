# Bằng chứng P2-08 · Import / export nhân viên (CSV)

Trạng thái: **Xong (17/12/2026).** Làm trên nhánh `feature/p2-08-employee-csv`, bốn bước theo [kế hoạch](../../plan/p2-08-employee-csv-ke-hoach.md): 8.1 `09aed8d` (nền tảng CSV), 8.2 `44ce49d` (import), 8.3 `c68dc2d` (export), 8.4 `d41722e` (kiểm thử hợp đồng, bảo mật, ma trận quyền, hiệu năng và tài liệu). Mỗi bước đạt toàn bộ Pest và lint trên máy local trước khi commit; đã merge fast-forward vào `main`.

CI trên `main`:
- Run `49968254264` (`d41722e`): các job frontend xanh; `Backend` đỏ ở `composer audit --locked` do 27 advisory mới trên 7 gói Composer, không liên quan code P2-08.
- Run `49974378439` (`a17a252`, `chore(deps)` cập nhật `composer.lock`, `composer.json` giữ nguyên, không gói nào bị lùi phiên bản): `Backend` và `Frontend e2e (real backend)` xanh; `composer audit` báo "No security vulnerability advisories found"; Pest 1915 passed (10162 assertions), khớp máy local.

## Làm gì

- **Nền tảng (8.1)**
  - `Shared\Support\Csv`:
    - `CsvReader` kiểm nội dung thật (UTF-8 có hoặc không BOM; từ chối byte null, file nhị phân, UTF-16, Latin-1), đọc bằng `SplTempFileObject(-1)` vì `StorageRulesTest` cấm `fopen`.
    - `CsvWriter` ghi UTF-8 kèm BOM, phân cách dấu phẩy, hết dòng `CRLF`, `escape: ''`.
    - `CsvCell` thêm dấu `'` trước ô bắt đầu bằng `=`, `+`, `-`, `@`, tab, CR hoặc LF (số giữ nguyên).
  - `config/imports.php` (10 MB, 10.000 dòng, 500 lỗi, lô 500, trần export 10.000, `IMPORT_STALE_AFTER_MINUTES`).
  - `TenantStorage::deleteTemporary`; `DepartmentRegistry` và `PositionRegistry` thêm `idsByCodes`, `codesByIds`, `liveIdsUnderLock`; `AuditLogger::record(..., actorId)`.
  - Bảng `import_jobs` (RLS `FORCE`, một import `PENDING`/`RUNNING` mỗi workspace, báo cáo tối đa 500 mục).
- **Import (8.2):**
  - `POST /employees/imports` (multipart, `commit` hoặc `dry_run`, trả `202`) và `GET /employees/imports/{import}`; job nền `ImportEmployees` (`TenantScopedJob`).
  - Cả file được kiểm trước khi ghi (`EmployeeImportChecker`: luật dùng chung `Domain\EmployeeRules`, trùng mã/email/CCCD trong file và với CSDL theo lô `WHERE IN`, phòng ban và vị trí theo mã, scope `employee.create` từng dòng). Có lỗi ở bất kỳ dòng nào thì không ghi gì.
  - Ghi theo lô 500 trong một transaction, mã hoá và blind index như model (`EmployeeBulkWriter`), một dòng audit `employee.imported` (số dòng, tên các nhóm cột nhạy cảm, không giá trị).
  - Báo cáo lỗi giữ 500 mục đầu theo thứ tự file, không chứa giá trị ô.
  - File tạm tên UUID, xoá trong mọi trường hợp; import kẹt quá `IMPORT_STALE_AFTER_MINUTES` tự bị kết thúc `timed_out`.
  - Quyền `employee.import` + `employee.create`; file có cột nhạy cảm mà thiếu `employee.*.update` thì `403 import_columns_forbidden` cho cả file.
- **Export (8.3):**
  - `GET /employees/export`, đúng tập trong scope `employee.view` với bộ lọc, tìm kiếm và sắp xếp của danh sách (`EmployeeSearch::listing()` dùng chung, `ListQuery::apply`), không phân trang.
  - Cột là cột import đọc lại được. Cột nhạy cảm chỉ có khi người xuất giữ quyền xem nhóm đó, và từng dòng chỉ điền khi scope của quyền phủ tới nhân viên của dòng (ô còn lại để trống).
  - Đếm trước, quá `EXPORT_MAX_ROWS` (10.000) thì `422 export_too_large`.
  - File dựng hoàn toàn trong bộ nhớ (`CsvWriter::toString`), audit `employee.exported` (số dòng, cột, tên bộ lọc không kèm giá trị) và `employee.confidential_read` (tên trường, id nhân viên, không giá trị) được ghi **trước** khi trả file; audit lỗi thì `500`, không có dữ liệu. Có `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, `Content-Disposition: attachment`.
  - Quyền `employee.export` + `employee.view`.
- **Phân quyền:** hai quyền on/off `employee.import`, `employee.export` (Admin có, Member không; 38 quyền, Admin 32). Nhãn tiếng Việt `employee_import`, `employee_export` đã có trong `frontend/src/locales/vi.json` từ 8.2.
- **Tài liệu API:** docblock Scribe cho ba endpoint (`@group Employee import`, `Employee export`), có đủ các mã lỗi.

## Điều lệch hoặc giới hạn cần nhớ

- **Hai lỗi do review ở 8.2, đã sửa trước khi commit:**
  - Khoá mảng PHP biến `"1001"` thành `int`, làm `whereIn('employee_code', ...)` bind số nguyên vào cột `varchar` (đã ép `strval`, có test mã thuần số).
  - `ImportJobs::finish()` có thể ghi đè một import vừa sang `SUCCEEDED` (đã giới hạn câu `UPDATE` theo `PENDING`/`RUNNING`, `abandon()` chỉ xoá file khi update chạm một dòng). Lỗi này là race giữa hai câu lệnh, chưa có test riêng vì phải chèn đúng khoảnh khắc.
- **Export chỉ trả CSV**, tài liệu OpenAPI ghi `text/plain` (Scribe không có kiểu `text/csv`); header thật là `text/csv; charset=UTF-8`. `ApiContractTest` so trạng thái và kiểu tệp thay vì hình dạng JSON.
- **Audit đọc nhạy cảm của export liệt kê id từng nhân viên** (tối đa 10.000 id, khoảng 400 KB mỗi mục) để biết ai bị lộ; chấp nhận vì trần 10.000 dòng.
- **Import chỉ tạo mới**: không cập nhật theo mã, không import phòng ban/vị trí, không Excel, không export nền (đã chốt 16/12).
- **Bộ quét của máy** (Avast) xoá một file giả "webshell PHP" khỏi thư mục tạm lúc viết test tấn công, làm upload lỗi `500`; không né bộ quét, đã thay ca đó bằng file Excel đổi đuôi `.csv`.
- **Chưa làm**: giao diện (P2-10); chưa thử trên file Excel thật xuất sang CSV UTF-8 hay dữ liệu thật của một workspace đang chạy.

## Kiểm danh sách bắt buộc (mục 6 `00-nguyen-tac-va-kiem-thu.md`)

- **`Shared/` mới**: `Support/Csv` (hai nơi dùng: import và export), mở rộng hai registry, `AuditLogger::actorId`, `TenantStorage::deleteTemporary`; Deptrac và arch test 0 vi phạm; đã cập nhật [shared-foundation.md](../../architecture/shared-foundation.md).
- **Bảng mới** `import_jobs`: có `tenant_id` (khoá ngoại tới `tenants`), `UNIQUE (tenant_id, id)`, RLS `FORCE` kèm policy theo `app.current_tenant_id`, hai chỉ mục dẫn đầu bằng `tenant_id` (một duy nhất một phần cho import đang mở), sáu ràng buộc CHECK; migration có `down()`.
- **Endpoint mới** (3): `ApiContractTest` kiểm trạng thái và hình dạng từng ca (kèm `409 import_in_progress`, `403 import_columns_forbidden`, `422 export_too_large`), `CrossTenantRouteSweepTest` có ca cho `GET /employees/imports/{import}`, `RbacMatrixTest` kiểm cặp quyền trên route thật, `AttackScenariosTest` kiểm ranh giới workspace.
- **Tác vụ nền mới**: `ImportEmployees` (`TenantScopedJob`, khôi phục tenant cho cả `failed()`, file xoá trong `finally`, import kẹt tự kết thúc).

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Auth/EmployeeImportTest.php` | File đúng và thử; mọi loại lỗi dòng; 500 lỗi đầu; scope và quyền cột nhạy cảm; file không phải import; giới hạn; một import mỗi workspace; import kẹt; rollback; hook `failed()`; chéo workspace; lô; công thức giữ nguyên; thứ tự lỗi; mã thuần số; 10.000 dòng | 61 |
| `tests/Auth/EmployeeExportTest.php` (mới) | Tập đúng scope và bộ lọc; cột nhạy cảm theo quyền và theo từng dòng; chống công thức (5 kiểu); trần; header; audit trước khi trả (fail-closed); quyền; token tích hợp; lô; 10.000 dòng | 23 |
| `tests/Contract/ApiContractTest.php` | Ba endpoint: `POST /employees/imports` (202, 401, 403 hai kiểu, 409, 422 ba kiểu), `GET /employees/imports/{import}` (200, 401, 403, 404), `GET /employees/export` (200 là CSV, 401, 403, 422) | +1 |
| `tests/Auth/AttackScenariosTest.php` | `X-Tenant-ID` giả cho import, export, xem import; id import của workspace khác; export không lộ nhân viên workspace khác (6 kiểu bộ lọc và SQL); công thức trong tên và số điện thoại; nhồi cột nhạy cảm không có `.update` (4 kiểu); file không phải UTF-8 hay nhị phân (6 kiểu); phòng ban của workspace khác | +19 |
| `tests/Auth/RbacMatrixTest.php` | Cặp quyền trên route thật cho 11 loại người; token tích hợp 403 và ẩn danh 401 | +12 |

**Kết quả:** backend `vendor/bin/pest` **1915 test đạt, 10162 assertion** (cơ sở trước P2-08 là 1723); Pint, PHPStan (level 8, 0 lỗi), Deptrac (0 vi phạm) sạch; frontend Vitest **1116/1116** và `vue-tsc` (`npm run type-check`) sạch (frontend không đổi từ 8.2).

### Số đo (máy local, PostgreSQL 18 qua PgBouncer)

| Việc | Số truy vấn | Thời gian | Ghi chú |
| :-- | :-: | :-: | :-- |
| Import 10.000 dòng (`salary`, `national_id`, phòng ban, vị trí), một transaction | 133 | 7,5 s | `EmployeeImportTest`, ngưỡng 300 truy vấn, 90 s |
| Export 10.000 nhân viên (cột nhạy cảm có quyền) | 68 | 0,92 s | `EmployeeExportTest`, file 599 KB, ngưỡng 100 truy vấn, 30 s |

Không có truy vấn theo từng nhân viên: import kiểm và ghi theo lô 500, export đọc theo lô 500 và tra mã phòng ban/vị trí một lần mỗi lô.

### Làm hỏng có chủ đích (mỗi lần phải đỏ, rồi khôi phục)

- **Bước 8.1 (47 phép, 46 bị bắt, 1 không quan sát được):** 45 phép bị bắt ngay; 1 phép lúc đầu sống sót, bổ sung test rồi bị bắt; 1 phép (ngưỡng bộ nhớ của `SplTempFileObject`) không quan sát được từ bên ngoài nên không có test nào bắt. Danh sách từng phép nằm ở phiên làm 8.1, không chép lại ở đây.
- **Bước 8.2 (38 phép, 38 bị bắt):** kết quả ghi lại ở phiên 8.2; danh sách từng phép không còn trong bản ghi này. Lỗi thật tìm thấy khi review (mã thuần số, ghi đè trạng thái) nằm ở mục "Điều lệch".
- **Bước 8.3 (8 phép, 7 bị bắt, 1 là lớp dư):**
  - Bị bắt: bỏ kiểm quyền theo từng dòng (lương của người ngoài scope hiện ra); bỏ scope `employee.view`; bỏ trần; bỏ audit; cho mọi người cột nhạy cảm; bỏ chống công thức; export cả nhân viên đã xoá.
  - Lớp dư: bỏ middleware `employee.view` ở route không đổi kết quả vì `ExportEmployees` tự kiểm `employee.view` và `employee.export` lần nữa.
- **Bước 8.4 (8 phép, 5 bị bắt, 3 là lớp dư):**
  - Bị bắt: đọc import không cần quyền (6 ca đỏ); import không cần `employee.create` (2 ca); cột nhạy cảm không cần `.update` (4 ca); bỏ chống công thức (1 ca tấn công); bỏ mã `409` khỏi tài liệu (ca hợp đồng).
  - Lớp dư (kết quả không đổi vì có lớp thứ hai): bỏ `employee.export` ở route (service tự kiểm); bỏ middleware `human` (token tích hợp vẫn bị lớp quyền từ chối, không qua được `permission:`); bỏ `TenantScope` khỏi truy vấn export (RLS của CSDL vẫn chặn nhân viên workspace khác).

## Việc còn lại

- Giao diện nhân viên và team, có import/export: P2-10.
- CI đã xanh và số test khớp máy local (xem đầu tài liệu); P2-08 đóng.
