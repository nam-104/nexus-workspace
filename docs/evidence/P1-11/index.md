# Bằng chứng P1-11 - DataScopeEvaluator

Trạng thái: **đang làm**. Bước 11.1 xong: CI xanh ở c18e875 (740 test, đúng bằng máy local). Bước 11.2 xong cục bộ (chờ commit và CI). Kế hoạch và quyết định: [p1-11-data-scope-ke-hoach.md](../../plan/p1-11-data-scope-ke-hoach.md).

## Bước 11.1 - Ba contract nền: nhân viên của người dùng, phòng ban của nhân viên, cây phòng ban

### Thay đổi

- `Shared\Contracts\MemberEmployee` (Tenant cài, `EloquentMemberEmployee`): nhân viên của thành viên ACTIVE chưa xoá mềm (`tenant_users.employee_id`); INVITED, SUSPENDED, xoá mềm, hoặc chưa gắn nhân viên đều cho `null`.
- `Shared\Contracts\EmployeePlacement` (HRM cài, `EloquentEmployeePlacement`): `employees.department_id` của nhân viên chưa xoá mềm; không đọc bảng `departments` (ranh giới module), phòng ban đã xoá mềm do `DepartmentTree` loại.
- `Shared\Contracts\DepartmentTree` (Organization cài, `RecursiveDepartmentTree`): `whereInSubtree(query, column, departmentId)` gắn một subquery đệ quy (recursive CTE trên `parent_id`) vào bất kỳ truy vấn nào có cột phòng ban; id không đi qua PHP. `UNION` (không `UNION ALL`) nên vòng lặp cha-con tự dừng; nút xoá mềm và nhánh chỉ đi qua nó bị loại; không có tenant thì `whereRaw('false')`. Chưa đặt giới hạn độ sâu: `UNION` đã chặn vòng, và cây phòng ban nông (đã chốt ở plan).
- Ba binding mới ở `ModuleServiceProvider` của Tenant, HRM, Organization.
- `tests/Schema/ScopeFoundationTest.php` (17 test, nhóm `scope`): 5 trạng thái thành viên, membership của tenant khác, phòng ban của nhân viên (có, không có, xoá mềm, id lạ), nhân viên tenant khác, 5 gốc cây (đỉnh, nhánh, tầng giữa, lá, lá anh em), nút xoá mềm, vòng lặp cha-con, id lạ / id tenant khác / không có tenant, và một câu CTE duy nhất cho mỗi lần đếm trên bảng `employees`.

### Kiểm tra (cục bộ)

`composer lint` sạch (Pint, PHPStan level 8, Deptrac 0 vi phạm); `pest` **740 test, 3225 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 723).

### Làm hỏng có chủ đích (12 phép; 10 bị bắt, 2 tương đương)

Bắt được: gốc xoá mềm vẫn vào cây; con xoá mềm vẫn vào cây; chỉ trả gốc (`d.id = t.id`); đi ngược lên cha thay vì xuống con; không có tenant mà cho qua hết; bỏ hẳn bộ lọc; thành viên mọi trạng thái; người dùng khác (`!=`); phòng ban trả về id nhân viên; thấy nhân viên đã xoá mềm.

- **Tương đương (1):** bỏ điều kiện `tenant_id` của gốc cây: RLS (kết nối ứng dụng) đã ẩn phòng ban của tenant khác nên kết quả không đổi (nhiều lớp).
- **Tương đương (2):** bỏ điều kiện `tenant_id` trong `EloquentMemberEmployee`: `TenantScope` và RLS đã thu hẹp.
- **Phép làm hỏng sai, đã bỏ:** thêm `orWhereRaw('true')` vào subquery không đổi gì (vẫn chỉ chọn id của cây); thay bằng "bỏ hẳn bộ lọc" và bị bắt (8 test đỏ). Phép bỏ điều kiện tenant ban đầu viết `? is not null` bị Postgres từ chối (3 lỗi kiểu); sửa thành `?::uuid is not null`.

### Chưa kiểm chứng

- ~~CI (số test phải là 740)~~: đã xanh ở c18e875, 740 test.
- `EXPLAIN` của recursive CTE trên dữ liệu lớn: để ở bước 11.3 (có endpoint danh sách) và P2-12 theo plan.

## Bước 11.2 - DataScopeFilter, DataScopeEvaluator, scope chưa cài, test thuộc tính

### Thay đổi

- `Shared\Contracts\DataScopeFilter` (Authorization cài, `DataScopeEvaluator`): `apply(query, request, permission, ScopeColumns)` lọc truy vấn; `covers(request, permission, ScopedRecord)` kiểm từng bản ghi. Hai đường phải cho cùng một tập.
- `ScopeColumns` (cột nhân viên, cột phòng ban của bảng; `employees()`, `departments()`), `ScopedRecord` (model `Employee`, `Department` cài: `scopeEmployeeId()`, `scopeDepartmentId()`), `UnsupportedDataScopeException` (mã `data_scope_unsupported` nằm trong message và log; phản hồi vẫn là 500 `server_error` chung, không lộ nội bộ).
- Luật: không quyền / không phải người / không có tenant thì rỗng; `TENANT` không lọc; `DEPARTMENT` = phòng ban của mình và mọi phòng ban con (không có nhân viên hoặc phòng ban thì rỗng, **kể cả hồ sơ của chính mình**: ghi nhận, chưa đổi); `OWN` = hồ sơ của mình, bảng không thuộc nhân viên thì phòng ban của mình; `TEAM`/`PARTICIPANT` ném lỗi. Bảng không có cột phòng ban mà hỏi `DEPARTMENT` là lỗi lập trình (`LogicException`).
- Kết quả của một người với một quyền chỉ tính một lần mỗi request, giữ trên request (không qua request: đổi phòng ban không bắn sự kiện RBAC); `DepartmentTree::subtreeIds()` lấy cả cây một lần cho đường kiểm từng bản ghi.
- `tests/Schema/DataScopeTest.php` (26 test, nhóm `scope`, `rbac`): 14 ca viết tay (TENANT, DEPARTMENT ở nhiều tầng, OWN, không phòng ban, không nhân viên, không quyền, quyền của module khác, mỗi quyền một scope) cho cả danh sách lẫn từng bản ghi; gộp nhiều role; **6 cây ngẫu nhiên** (12 phòng ban, một số xoá mềm, 16 nhân viên, một số xoá mềm; 3 scope x 3 người) so cả hai đường với cách duyệt ngây thơ trong bộ nhớ; `TEAM`/`PARTICIPANT` ném lỗi; không phải người, không có tenant, quyền lạ; bảng không lọc được; một lần tính mỗi request và không giữ lâu hơn.

### Kiểm tra (cục bộ)

`composer lint` sạch; `pest` **767 test, 3524 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 740).

### Làm hỏng có chủ đích (16 phép; 16 bị bắt)

TENANT lọc hết; TENANT không bao gồm bản ghi nào; OWN dùng cột phòng ban; DEPARTMENT thành so bằng (cả đường truy vấn lẫn đường bản ghi); OWN cho mọi bản ghi (hai đường); `TEAM`/`PARTICIPANT` không ném; không ghi nhớ; ghi nhớ dùng chung giữa hai quyền; không tra phòng ban của nhân viên; OWN chạy như DEPARTMENT; `Employee::scopeEmployeeId()` trả `null`; `Department::scopeEmployeeId()` trả id; bỏ kiểm "là người" và bỏ kiểm tenant (hai phép này bị bắt bằng lỗi chứ không bằng kết quả sai: id lạ làm Postgres từ chối kiểu `uuid`, nên được che nhiều lớp).

### Lỗi và bài học

- Phép làm hỏng "ghi nhớ dùng chung giữa hai quyền" chỉ bị bắt sau khi thêm ca "mỗi quyền một scope" (cùng một người, `employee.view` TENANT và `department.view` OWN trong một request).
- Test "gộp nhiều role" lúc đầu lỗi vì role gán bằng SQL thô nên cache quyền chưa bị vô hiệu: test phải gọi `bumpGlobal()` như sự kiện của API (luật ghi quyền của 10.7).
- **Test đếm truy vấn chập chờn (RoleApiTest 11/10, SensitiveFieldsTest 8/7) đã tìm ra nguyên nhân**: danh sách SQL trong thông báo lỗi (bắt được trên máy local ở cấu hình CI) cho thấy câu thừa là `update personal_access_tokens set last_used_at`. Sanctum ghi lần dùng token khi giây đã đổi; một lần gọi vắt qua ranh giới giây thì có thêm một câu. Sửa: `Carbon::setTestNow(Carbon::now())` ở đầu hai test. Kiểm chứng: thêm `sleep(2)` giữa hai lần đo thì đạt khi đồng hồ cố định và lỗi khi bỏ cố định.

### Chưa kiểm chứng

- CI (số test phải là 767).
- `EXPLAIN` của `whereInSubtree` trên dữ liệu lớn: bước 11.3 (có endpoint danh sách) và P2-12.
- `OWN`/`DEPARTMENT` chưa nối vào `SensitiveDataAccess` (bước 11.4); chưa có endpoint dùng bộ lọc (bước 11.3).
