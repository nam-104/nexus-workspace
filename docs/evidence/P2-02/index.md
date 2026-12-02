# Bằng chứng P2-02 · Vị trí (positions)

Trạng thái: **Xong (02/12/2026).** Làm xong local 27/11/2026; đã vào `main` ngày 01/12/2026 sau P2-01 (nhánh `feature/p2-02-positions` đã xoá). CI `main` xanh: run 46609480446 (01/12/2026) và run 46794604579 (02/12/2026, `e04e5c7`).

## Làm gì

- **Bảng `positions`** (migration `2026_11_27_000002_create_positions_table.php`): `id` (UUIDv7), `tenant_id` (FK `tenants`, cascade), `name`, `code`, `level` (`SMALLINT`, mặc định 1, `CHECK` 1 đến 99), `created_at`, `updated_at`, `deleted_at`. `UNIQUE (tenant_id, id)`; mã duy nhất theo tenant chỉ trong số dòng chưa xoá (`uq_positions_code`, partial); RLS bật, `FORCE`, có policy `tenant_isolation_positions`. `down()` gỡ cột, index, khoá ngoại rồi bảng.
- **`employees.position_id`**: cột **nullable** (mọi dòng nhân viên đang có vẫn hợp lệ), composite FK `(tenant_id, position_id)` tới `positions (tenant_id, id)`, index không partial `idx_employees_tenant_position (tenant_id, position_id)`. Gán vị trí qua API là việc của P2-03.
- `docs/database/schema_core_identity.sql` cập nhật (bảng, cột, FK, index, RLS), test `SchemaMatchesReferenceTest` đối chiếu từng đối tượng với migration.
- **API** (module Organization): `GET /positions` (lọc `filter[code]`, sắp theo `name`, `code`, `level`, `created_at`, phân trang), `POST /positions`, `PATCH /positions/{id}` (`name`, `code`, `level`, ít nhất một), `DELETE /positions/{id}` (xoá mềm). Không có `GET /positions/{id}` (chưa ai cần).
- **Quyền `position.view/create/update/delete`**: loại bật/tắt, không có scope dữ liệu vì vị trí không thuộc phòng ban nào. Mặc định `admin` có đủ bốn, `member` chỉ có `position.view`, chủ sở hữu có toàn bộ. Catalog từ 27 lên 31 quyền.
- **Hợp đồng `Shared\Contracts\PositionOccupancy::isHeld`** (HRM cài bằng `EloquentPositionOccupancy`; nhân viên đã xoá mềm không tính): Organization hỏi "còn nhân viên giữ vị trí này không" mà không đọc bảng `employees` (ranh giới module). Xoá vị trí đang có người giữ: 409 `position_in_use`.
- Mã trùng: 409 `position_code_taken` (kiểm trước, và nếu một writer khác chen vào thì lỗi unique `23505` được đổi thành cùng 409). Mã của vị trí đã xoá mềm và mã ở workspace khác dùng lại được. Không lấy khoá tư vấn: vị trí không có cấu trúc cây hay hạn mức cần giữ nhất quán, chỉ có chỉ mục unique.
- `level` chặt: số nguyên JSON 1 đến 99 (`integer:strict`), chuỗi `"5"`, `true`, `1.5`, mảng, 0, 100 đều 422.
- Audit `position.created|updated|deleted` trong cùng transaction; `updated` chỉ ghi các trường thật sự đổi, PATCH không đổi gì thì không ghi.
- Frontend: nhãn tiếng Việt cho nhóm `position` và bốn quyền trong `vi.json` (test `permissionLabels` đọc catalog backend và đòi nhãn cho từng quyền).

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Auth/PositionApiTest.php` (mới) | tạo, danh sách (lọc, sắp, trang, số query cố định), sửa, xoá, 404/409/422, từng quyền đúng endpoint, 401 và token tích hợp, mass assignment, tenant giả, SQL, audit, đường đua mã trùng cho create và update | 36 |
| `tests/Schema/ConstraintsTest.php` | FK `employees.position_id` từ chối vị trí của tenant khác; `positions.code` duy nhất trong số dòng chưa xoá; `level` ngoài 1..99 bị `CHECK` từ chối; nhân viên không có vị trí hợp lệ; xoá tenant kéo theo `positions` | +3 |
| `tests/Schema/RowLevelSecurityTest.php`, `MigrationLifecycleTest.php`, `SchemaMatchesReferenceTest.php`, `ForeignKeyIndexTest.php` | thêm `positions` vào các bảng được kiểm RLS, vòng đời migration; tài liệu SQL khớp migration; mọi khoá ngoại có chỉ mục dẫn đầu bằng cột đó | (các ca có sẵn) |
| `tests/Auth/CrossTenantRouteSweepTest.php` | `PATCH` và `DELETE /positions/{position}` vào quét chéo tenant (404, dòng bên kia không đổi); `positions` vào bảng chụp | +2 |
| `tests/Auth/RbacMatrixTest.php`, `tests/Feature/Authorization/PermissionCatalogTest.php` | ma trận 31 quyền (Owner và Admin 31, Member 8), mặc định của `position.*` | (sửa) |
| `tests/Contract/ApiContractTest.php` | `answers the position endpoints as documented`: mọi endpoint, mọi status đã khai, so trường của dòng với OpenAPI | +1 |

**Kết quả:** backend `vendor/bin/pest` **1154 test qua, 5742 assertion** (trước P2-02 là 1112); Pint (`--test`), PHPStan (`--memory-limit=1G`), Deptrac sạch; Vitest 1025 qua.

### Làm hỏng có chủ đích (mỗi lần phải đỏ, rồi khôi phục)

| Bỏ gì | Kết quả |
| :-- | :-- |
| thêm trường thừa `tenant_id` vào `PositionResource` | contract đỏ |
| kiểm "đang có người giữ" trong `delete` | `refuses to delete a position an employee holds…` đỏ |
| ghi audit `position.updated` | 2 ca đỏ |
| đổi quyền của route xoá sang `position.update` | `keeps each permission to its own endpoint` đỏ |
| `integer:strict` thành `integer` | 2 ca đỏ (`level as text`, `level true`) |
| ánh xạ lỗi unique `23505` thành 409 | `answers a code taken between the check and the write…` đỏ |
| bước kiểm mã trùng trước khi ghi | **vẫn xanh, có chủ đích**: chỉ mục unique cùng phép ánh xạ cho đúng kết quả 409, nên bước kiểm trước chỉ để gọn đường đi bình thường, không đổi hành vi. Mỗi lớp được kiểm riêng ở chỗ khác nhau (kiểm trước bằng ca mã trùng thường, ánh xạ bằng ca đua). |

## Danh sách bắt buộc mục 6 (bảng mới có `tenant_id`)

- [x] `tenant_id NOT NULL`, FK `tenants`, `UNIQUE (tenant_id, id)`.
- [x] Composite FK `(tenant_id, position_id)` cho tham chiếu từ `employees`.
- [x] RLS bật, `FORCE`, có policy; có test RLS (`RowLevelSecurityTest`, 7 bảng tenant giờ gồm `positions`).
- [x] `BelongsToTenant`; soft delete kèm partial unique cho mã.
- [x] Index bắt đầu bằng `tenant_id`; migration có `down()` (kiểm bằng `MigrationLifecycleTest`); `schema_core_identity.sql` đã cập nhật.
- [x] Factory (`PositionFactory`), helper test (`Fx::position`), test cách ly tenant.
- [x] Cột tham chiếu khoá ngoại có chỉ mục dẫn đầu bằng cột đó (`ForeignKeyIndexTest`). Không có cột Confidential hay Sensitive mới (tên, mã, cấp bậc là dữ liệu mức Internal), nên không phải sửa bảng ánh xạ ở security-policy.
- [x] Endpoint: qua route sweep chéo tenant; chỉ `$fillable` (`name`, `code`, `level`); lọc và sắp xếp qua whitelist, `per_page` tối đa 100; permission khai báo; validation; phân trang; số query cố định; 401/403/404/409/422.

## Ghi chú cho P2-03 và các bước sau

- **P2-03 (API nhân viên):** khi gán `position_id` cho nhân viên phải kiểm vị trí **chưa bị xoá mềm** (khoá ngoại không tự chặn vị trí đã xoá mềm); như với phòng ban.
- Chưa có màn hình cho vị trí (P2-09 và sau). Cấp bậc `level` chỉ để sắp xếp và hiển thị, chưa có quy tắc nghiệp vụ nào dựa vào nó.
- Chưa có `GET /positions/{id}`: thêm khi giao diện cần.
- **Chưa thử:** tải lớn (số vị trí của một workspace nhỏ, danh sách có chỉ mục `(tenant_id, code)` và sắp theo `name`/`level` không có chỉ mục riêng; nếu một workspace có hàng nghìn vị trí thì cân nhắc thêm chỉ mục sắp xếp).
