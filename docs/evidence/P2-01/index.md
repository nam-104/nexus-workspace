# Bằng chứng P2-01 · API phòng ban (cây)

Trạng thái: **Xong (02/12/2026).** Làm xong local 27/11/2026; đã vào `main` ngày 01/12/2026 (nhánh `feature/p2-01-departments` đã xoá). CI `main` xanh: run 46609480446 (01/12/2026) và run 46794604579 (02/12/2026, `e04e5c7`). Thiết kế: [p2-01-departments-ke-hoach.md](../../plan/p2-01-departments-ke-hoach.md); các bước: [p2-01-departments-trien-khai.md](../../plan/p2-01-departments-trien-khai.md).

## Làm gì

- `POST /departments` (tạo, gốc chỉ cho scope `TENANT`), `PATCH /departments/{id}` (sửa `name` và/hoặc `code`), `POST /departments/{id}/move` (chuyển cha, `parent_id` bắt buộc có mặt, `null` = lên gốc), `DELETE /departments/{id}` (xoá mềm, chỉ khi rỗng), `GET /departments/tree` (cây lồng nhau, không phân trang, nút gốc ảo cho scope hẹp).
- Use case `ManageDepartments` (create, rename, move, delete). Mọi thay đổi cấu trúc (create, move, delete) lấy `pg_advisory_xact_lock(hashtext('departments:<tenant>'))` trước khi đọc gì; `rename` không lấy khoá. Chống vòng bằng `DepartmentTree::subtreeIds` có sẵn.
- `DepartmentAccess` kiểm scope ở lớp trình bày: `forCreate`, `forNode`, `forMove` (cả nguồn lẫn đích, quyền `department.update`).
- `DataScopeFilter::coversTenant` (mới, hợp đồng `Shared`): true khi người gọi có quyền ở scope `TENANT`.
- Hợp đồng `Shared\Contracts\DepartmentOccupancy::hasEmployees` (mới, HRM cài) để Organization hỏi "còn nhân viên chưa xoá không" mà không đọc bảng `employees` (Deptrac và `ModuleBoundariesTest` cấm). **Kế hoạch chưa ghi mục này; thêm trong Task 5.**
- Không có migration. Audit: `department.created|updated|moved|deleted` trong cùng transaction.
- Thứ tự kiểm tra: 404 nút (trước cả validation) → 403 nút ngoài scope → 422 cha không có → 403 cha ngoài scope → luật nghiệp vụ (vòng 422; mã trùng, còn con, còn nhân viên 409).

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Auth/DepartmentWriteTest.php` (mới) | tạo, sửa, chuyển, xoá: scope, 404/403/422/409, đầu vào xấu, mass assignment, cùng mã ở workspace khác, scope hẹp đổi theo sau khi chuyển | 51 |
| `tests/Auth/DepartmentTreeTest.php` (mới) | cây đầy đủ, gốc ảo theo scope, ẩn nút đã xoá mềm, danh sách rỗng, 403/401, số query cố định khi cây lớn | 8 |
| `tests/Auth/DepartmentConcurrencyTest.php` (mới) | giữ khoá ở kết nối thứ hai: `create`/`move`/`delete` chờ và lỗi `55P03`, `rename` đi qua; không chờ khoá của workspace khác; A→B rồi B→A bị chặn | 3 |
| `tests/Schema/DataScopeTest.php` | `coversTenant` (TENANT, DEPARTMENT, OWN, không quyền, chủ sở hữu, token tích hợp, không có workspace) và không bao giờ true khi `covers` bỏ sót | +4 |
| `tests/Auth/CrossTenantRouteSweepTest.php` | thêm `PATCH`, `POST .../move`, `DELETE` vào quét chéo tenant (404, dòng bên kia không đổi); thêm `departments` vào bảng chụp | +3 |
| `tests/Auth/AuditTrailTest.php` | vòng đời phòng ban (đúng người làm, tenant, loại, old/new); thao tác lỗi không để lại dòng audit | +2 |
| `tests/Auth/AttackScenariosTest.php` | SQL trong `name`/`code`/`parent_id`; tenant giả cho thao tác ghi; `tenant_id`/`id`/`deleted_at` trong body bị bỏ qua | +5 |
| `tests/Contract/ApiContractTest.php` | `answers the department endpoints as documented`: mọi endpoint mới, mọi status đã khai, so trường của dòng với OpenAPI | +1 |

Bộ đầy đủ `vendor/bin/pest`: **1112 test qua, 5411 assertion**. Pint (`--test`), PHPStan (`--memory-limit=1G`), Deptrac: sạch (0 lỗi, 0 vi phạm).

### Làm hỏng có chủ đích (mỗi lần phải đỏ, rồi khôi phục)

| Bỏ gì | Ca đỏ |
| :-- | :-- |
| kiểm `covers` của cha trong `forMove`/`forCreate` | `refuses a parent outside the scope` (tạo), `needs both the department and the new parent…` (chuyển) |
| kiểm `subtreeIds` trong `move` | 4 ca `refuses to move a department under itself or any descendant` |
| `forNode` trong `update` | `answers 403 for a department outside the scope` |
| kiểm nhân viên trong `delete` | `refuses to delete a department with employees…` |
| `scope->apply` trong `tree` | 4 ca của `DepartmentTreeTest` |
| khoá trong `move`, trong `delete`, trong `create` (từng cái) | `makes create, move and delete wait for the workspace lock…` đỏ cả ba lần |
| ghi audit `department.moved` | `records the life of a department…` |
| thêm trường thừa `tenant_id` vào `DepartmentResource` | `answers the department endpoints as documented` |

## Hiệu năng

Máy local, `nexus_perf`, workspace `perf-001` (1.365 phòng ban, sâu 6 tầng), sau `VACUUM ANALYZE departments`. Kịch bản đo gọi thẳng action của controller và use case, người gọi là chủ sở hữu (scope `TENANT`), 25 lần (bỏ lần đầu làm nóng), kịch bản nằm ở scratchpad của phiên (không commit).

| Thao tác | Kết quả |
| :-- | :-- |
| `GET /departments/tree` (toàn bộ cây, 201 KiB JSON) | trung vị 53,5 ms, p95 56,4 ms, tối đa 57,6 ms (n=24) |
| `create` (khoá + kiểm + insert + audit), dưới nút sâu nhất | trung vị 5,8 ms, p95 7,2 ms, tối đa 21,3 ms (n=20) |
| `move` (khoá + kiểm vòng trên cây con + update + audit) | trung vị 6,6 ms, p95 7,5 ms, tối đa 8,9 ms (n=20) |
| chỉ lấy khoá rồi commit | trung vị 1,4 ms, p95 1,7 ms |

Hiểu: thời gian giữ khoá của một lần `create` hoặc `move` là cỡ vài ms (cả use case chạy trong một transaction), nên hai thay đổi cấu trúc cùng workspace xếp hàng nhau trong cỡ chục ms, không đáng kể so với tần suất sửa cây thực tế. Số đo này là một người gọi, không phải tải song song. Số query của `/tree` không đổi khi cây lớn (test `reads with a constant number of queries…`).

Kịch bản đo để lại 40 dòng audit `department.created|moved` trong `nexus_perf` (bảng `audit_logs` chỉ ghi thêm, `nexus_rls_bypass` không có quyền xoá); các phòng ban đo thử đã xoá, còn lại 1.365.

## Ghi chú cho P2-03 và các bước sau

- **P2-03 (API nhân viên):** phải kiểm phòng ban chưa xoá mềm khi gán nhân viên vào phòng ban; ràng buộc khoá ngoại không tự chặn phòng ban đã xoá mềm.
- Phần cây không có thao tác "sắp xếp thủ công giữa các nút cùng cấp" và không khôi phục phòng ban đã xoá (đã ghi ở mục "Không làm" của kế hoạch).
- **Chưa thử:** hai request HTTP chạy song song thật. Khoá được chứng minh bằng việc giữ sẵn khoá ở kết nối khác và đòi `create`/`move`/`delete` phải chờ; chưa có bài kiểm tải hai request cùng lúc.
- Lịch sử: hai commit đầu của nhánh (Task 2, 3) để `CrossTenantRouteSweepTest` đỏ do thiếu ca quét; commit Task 4 thêm ca và từ đó trở đi mọi commit đều xanh. Tip nhánh xanh.
