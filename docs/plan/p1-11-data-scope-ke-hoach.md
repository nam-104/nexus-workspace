# Kế hoạch P1-11 · DataScopeEvaluator

Trạng thái: **xong** (12/11/2026; 11.1 c18e875, 11.2 281c940, 11.3 703e0a6, 11.4 ee55394, CI xanh 810 test).

## 1. Đã chốt với user (11/11/2026)

1. **Ranh giới module:** contract ở `Shared\Contracts`, Organization và HRM cài; Authorization chỉ dùng interface (Deptrac cấm phụ thuộc module khác). Phase 2 và 3 cắm `TEAM`, `PARTICIPANT` ở cùng chỗ.
2. **`OWN`:** `employee` = hồ sơ của chính mình (`tenant_users.employee_id`); `department` = phòng ban mình đang thuộc. Người dùng chưa gắn nhân viên, hoặc nhân viên chưa có phòng ban: **rỗng** (đóng mặc định), không báo lỗi.
3. **Endpoint áp dụng thử:** `GET /departments`, `GET /employees` thật, chỉ đọc, dùng `ListQuery` (10.4a) và `GuardedResource` (10.6), có OpenAPI; không làm phần ghi (Phase 2).
4. **Scope chưa cài (`TEAM`, `PARTICIPANT`):** ném `UnsupportedDataScopeException` (HTTP 500, mã riêng); không trả rỗng âm thầm, không mở rộng quyền. *(Cập nhật 22/12/2026: `TEAM` cài ở P2-04, `PARTICIPANT` ở P3-01; exception đã xoá ở P3-01. Bảng không áp được scope thì rỗng kèm cảnh báo log, xem `docs/evidence/P3-01/index.md`.)*

Tự xử lý: recursive CTE làm subquery gắn vào truy vấn Eloquent (không kéo id về PHP); ghi nhớ trong một request, không cache qua request (đổi phòng ban không bắn sự kiện RBAC); `tenant_users.employee_id` là nguồn sự thật, `employees.user_id` chỉ là liên kết ngược.

## 2. Thiết kế

Contract mới ở `Shared\Contracts` (mỗi cái một module cài):

| Contract | Việc | Module cài |
| :-- | :-- | :-- |
| `MemberEmployee` | `employeeIdOf(tenantId, userId): ?string`: nhân viên của thành viên ACTIVE (chưa xoá mềm), nếu không thì `null` | Tenant (sở hữu `tenant_users`) |
| `EmployeePlacement` | `departmentIdOf(employeeId): ?string`: phòng ban của nhân viên chưa xoá mềm, nếu không `null` (không đọc bảng `departments`: phòng ban đã xoá mềm bị `DepartmentTree` loại) | HRM (sở hữu `employees`) |
| `DepartmentTree` | `whereInSubtree(query, column, departmentId)`: lọc `column` theo phòng ban đó và mọi phòng ban con bằng một subquery đệ quy (recursive CTE trên `parent_id`, `UNION` nên vòng lặp tự dừng, bỏ nút xoá mềm và nhánh dưới nó; id không đi qua PHP) | Organization |
| `DataScopeFilter` | `apply(query, caller, permission, ScopeColumns)`; `covers(caller, permission, ScopedRecord)` | Authorization |

`ScopeColumns` (giá trị): cột nhân viên (`employees.id`, hoặc `null`) và cột phòng ban (`employees.department_id`, `departments.id`). `ScopedRecord` (interface của model): `scopeEmployeeId()`, `scopeDepartmentId()`. Đường lọc (truy vấn) và đường kiểm từng bản ghi là hai đường khác nhau nên phải có test thuộc tính so hai đường với cách tính ngây thơ trong bộ nhớ.

Ghi nhận khi làm 11.2: `DEPARTMENT` của người chưa có phòng ban cho tập rỗng, kể cả hồ sơ của chính họ (theo "đóng mặc định" đã chốt; nếu muốn người đó luôn thấy hồ sơ mình thì đây là một quyết định riêng). Mã `data_scope_unsupported` nằm trong message và log của `UnsupportedDataScopeException`; phản hồi HTTP vẫn là 500 `server_error` chung.

Luật của evaluator: không có quyền thì rỗng (`whereRaw('false')`); `TENANT` không lọc; `DEPARTMENT` lọc theo `DepartmentTree` của phòng ban người đó (không có phòng ban thì rỗng); `OWN` theo mục 1.2; `TEAM`/`PARTICIPANT` ném `UnsupportedDataScopeException`. Gộp nhiều role: đã có ở `RolePermissionChecker` (scope rộng nhất; thứ tự tuyến tính, phải xem lại khi `TEAM`/`PARTICIPANT` vào).

## 3. Các bước

| Bước | Nội dung | Kiểm tra |
| :-- | :-- | :-- |
| 11.1 | Ba contract nền (`MemberEmployee`, `EmployeePlacement`, `DepartmentTree`) và ba cài đặt (Tenant, HRM, Organization); luật Deptrac và test kiến trúc vẫn xanh | thành viên có/không nhân viên, không ACTIVE, xoá mềm; phòng ban của nhân viên; cây nhiều tầng; vòng lặp tự dừng; nhánh xoá mềm bị bỏ; không rò sang tenant khác; số query cố định |
| 11.2 | `DataScopeFilter` + `DataScopeEvaluator` (lọc truy vấn và kiểm bản ghi), `UnsupportedDataScopeException`, nhóm test `scope` | từng scope trên cây nhiều tầng; không quyền thì rỗng; chưa gắn nhân viên/phòng ban thì rỗng; `TEAM`/`PARTICIPANT` ném lỗi; test thuộc tính so hai đường với cách tính ngây thơ |
| 11.3 | `GET /departments`, `GET /employees` (`ListQuery`, `GuardedResource`, OpenAPI); đưa hai quyền xem vào ma trận | phân trang và `COUNT()` đúng theo scope; số query cố định; `EXPLAIN` dùng index; 401/403, token tích hợp 403; hợp đồng OpenAPI |
| 11.4 | Nối `SensitiveDataAccess` vào evaluator (trường nhạy cảm hiện cho scope hẹp khi bản ghi trong scope); cập nhật test 10.6; tài liệu, bằng chứng (kèm số đo Infection 78,64%, 475/604 của lần chạy fa09128) | trường nhạy cảm theo `OWN`/`DEPARTMENT`; danh sách không N+1; làm hỏng có chủ đích; CI khớp số test |

Mỗi bước: lint + toàn bộ test hai cấu hình, làm hỏng có chủ đích, bằng chứng ở `docs/evidence/P1-11/`, hỏi user trước khi commit, so số test CI với máy local.

## 4. Rủi ro đã thấy

- Hai đường (lọc truy vấn / kiểm bản ghi) lệch nhau: test thuộc tính.
- N+1 khi kiểm từng hàng trong danh sách: tập id nạp một lần mỗi request.
- Ngữ nghĩa `OWN` của `department` là quy ước mới (phòng ban của mình): ghi vào bằng chứng và tài liệu kiến trúc.
- Cache scope qua request sẽ lỗi thời khi đổi phòng ban: chỉ ghi nhớ trong một request.
