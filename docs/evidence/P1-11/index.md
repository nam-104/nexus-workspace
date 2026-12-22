# Bằng chứng P1-11 - DataScopeEvaluator

Trạng thái: **xong** (12/11/2026). Bước 11.1 xong: CI xanh ở c18e875 (740 test, đúng bằng máy local). Bước 11.2 xong: CI xanh ở 281c940 (767 test, đúng bằng máy local). Bước 11.3 xong: CI xanh ở 703e0a6 (799 test, đúng bằng máy local). Bước 11.4 xong: CI xanh ở ee55394 (810 test, đúng bằng máy local). Kế hoạch và quyết định: [p1-11-data-scope-ke-hoach.md](../../plan/p1-11-data-scope-ke-hoach.md).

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

- ~~CI (số test phải là 767)~~: đã xanh ở 281c940, 767 test.
- `EXPLAIN` của `whereInSubtree` trên dữ liệu lớn: bước 11.3 (có endpoint danh sách) và P2-12.
- `OWN`/`DEPARTMENT` chưa nối vào `SensitiveDataAccess` (bước 11.4); chưa có endpoint dùng bộ lọc (bước 11.3).

## Bước 11.3 - GET /departments và GET /employees

### Thay đổi

- `DepartmentController`, `EmployeeController` (module Organization, HRM; route `permission:department.view` / `permission:employee.view` sau `human`): danh sách theo `DataScopeFilter` (cột `ScopeColumns::departments()` / `employees()`), `ListQuery` và `ListResponse`. `filter[...]` luôn là AND với scope nên chỉ thu hẹp, không mở rộng. Bộ lọc id kiểm UUID trước (422), nếu không Postgres báo lỗi kiểu `uuid` và trả 500.
- Bảng cột cho phép: nhân viên sắp xếp `full_name`, `employee_code`, `joined_date`, `created_at` (mặc định `full_name`), lọc `department_id` (đúng phòng ban đó, không kèm phòng ban con), `status`; phòng ban sắp xếp `name`, `code`, `created_at` (mặc định `name`), lọc `parent_id`, `code`. `per_page` quá 100 bị kẹp xuống 100 (hành vi của `ListQuery`), `per_page=0` là 422.
- `EmployeeResource` kế thừa `GuardedResource` với danh sách trường nhạy cảm **rỗng** (bảng `employees` chưa có lương, hợp đồng, dữ liệu cá nhân: thêm ở Phase 2 và 6; mỗi trường thêm vào `fields()` và `guardedFields()` kèm quyền của nó, test kiến trúc của 10.6 canh); `user_id` không bao giờ hiện; `email` và `phone` là liên hệ công việc, không nhạy cảm. `DepartmentResource`: `id`, `parent_id`, `name`, `code`, `created_at`.
- `@response` cho OpenAPI (200, 401, 403, hai kiểu 422) ở cả hai endpoint; hợp đồng OpenAPI kiểm 200, 422 (sort lạ), 403, 401 cho cả hai.
- Thiết lập dùng chung đưa ra `tests/Support/ScopeFixtures.php` và bộ dữ liệu `tests/Datasets/ScopeReach.php` (14 ca viết tay của 11.2 dùng lại cho danh sách qua HTTP); `PhpunitConfigTest` coi `Datasets` là thư mục hỗ trợ.
- `tests/Auth/ScopedListsTest.php` (31 test): 14 ca scope x hai danh sách qua HTTP (tổng số `meta.total` đúng); chỉ hiện đúng trường, không `user_id`; không bao giờ có hàng của tenant khác; filter chỉ thu hẹp (phòng ban ngoài scope cho rỗng, không cho nhân viên của nó); sắp xếp, phân trang và đếm trong scope (27 trong scope trên 32 nhân viên); từ chối sort và filter không có, filter không phải UUID, `per_page=0`; cùng số câu SQL cho 1 hàng và 40 hàng; người có quyền, người không có (403), token tích hợp (403), người lạ (401); `TEAM` trả 500 `server_error`; mỗi endpoint hỏi quyền của chính nó; phòng ban xoá mềm.

### Kiểm tra (cục bộ)

`composer lint` sạch; `pest` **799 test, 3721 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 767).

### Làm hỏng có chủ đích (17 phép; 16 bị bắt, 1 tương đương)

Bỏ bộ lọc scope (hai endpoint); hỏi scope của quyền kia (hai endpoint); cột của bảng khác; cho sắp xếp theo `email`; cho lọc theo `email`; bỏ kiểm UUID (hai bộ lọc); mặc định sắp xếp `created_at`; bỏ middleware `permission` (hai route); hỏi quyền sai ở route nhân viên; resource hiện `user_id`; resource đặt `department_id` là null; resource bỏ `parent_id`.

- **Tương đương:** bỏ middleware `human` khỏi route nhân viên: `permission:` đã chặn token tích hợp (nhiều lớp, như 10.7).
- **Phép hỏi quyền sai ở route nhân viên** lúc đầu sống sót vì mọi người thử đều có cả hai quyền xem; thêm test "mỗi danh sách hỏi quyền của chính nó" (người chỉ có `employee.view`, người chỉ có `department.view`) thì bị bắt.

### Đo `EXPLAIN (ANALYZE, BUFFERS)` (tenant lớn: 10.000 nhân viên, cây 6 tầng, 3.906 phòng ban, 5 tenant nhiễu 2.000 nhân viên)

Script đo là test tạm thời, đã xoá, không commit; kết quả thô lưu ở scratchpad. Người gọi qua HTTP trong tiến trình test (gồm đăng nhập token, quyền, giao diện JSON), PostgreSQL 18 trên máy dev.

| Scope và trang | Số hàng trong scope | Thời gian PostgreSQL (danh sách / đếm) | Request qua HTTP, trung vị |
| :-- | --: | --: | --: |
| `DEPARTMENT` ở gốc, `/employees` | 10.001 | 6,5 / 8,1 ms | 26 ms |
| `DEPARTMENT` ở gốc, `/employees` trang 100, `sort=-joined_date` | 10.001 | 8,5 / 9,9 ms | 25 ms |
| `DEPARTMENT` ở gốc, `/departments` | 3.906 | 5,4 / 5,5 ms | 20 ms |
| `DEPARTMENT` ở tầng 3 (31 phòng ban), `/employees` | 404 | 1,5 / 1,5 ms | 16 ms |
| `DEPARTMENT` ở lá, `/employees` | 2 | 1,2 / 1,2 ms | 13 ms |
| `OWN`, `/employees` | 1 | 0,01 / 0,02 ms | 10 ms |
| `TENANT`, `/employees` | 10.005 | 3,0 / 3,0 ms | 16 ms |

- Phía phòng ban, CTE dùng `idx_departments_tenant_parent` (và `departments_pkey` cho gốc); phía nhân viên PostgreSQL chọn quét tuần tự hoặc `idx_employees_tenant_department` theo chi phí (ở 10.000 hàng cả hai đều vài ms). Mục tiêu khởi điểm "API đọc P95 dưới 300 ms" đạt với biên rất rộng ở trường hợp xấu nhất; chưa phải ngưỡng chính thức (P7-07).
- **Phát hiện: thiếu thống kê thì rất chậm.** Ngay sau khi nạp hàng loạt, **trước khi có `ANALYZE`**, trường hợp gốc mất 800 ms đến 1,3 s: PostgreSQL đoán CTE đệ quy trả khoảng 10 hàng, nối bằng nested loop (2,5 triệu hàng bị loại bởi bộ lọc nối). Có thống kê thì 6,5 ms. Dạng `in (subquery)` và `= any(array(subquery))` đều như nhau khi có thống kê (6,2 so với 4,6 ms) nên giữ dạng đơn giản hơn; thử `any(array())` rồi bỏ. Hệ quả vận hành: chạy `ANALYZE employees, departments` sau mỗi lần nhập dữ liệu hàng loạt (autovacuum sẽ làm sau, nhưng có một khoảng chậm); ghi vào runbook khi có (P7). Không cần closure table ở mức này; nếu về sau đo xấu với dữ liệu thật thì là một quyết định riêng như plan đã nói.
- Bài học đo đạc: `ANALYZE` chạy bằng vai trò `nexus_rls_bypass` (không phải chủ bảng) bị bỏ qua im lặng (`reltuples = -1`); phải chạy bằng `nexus_owner` (`pgsql_migrate`).

### Chưa kiểm chứng

- ~~CI (số test phải là 799)~~: đã xanh ở 703e0a6, 799 test.
- Đo trên dữ liệu thật và trên staging: chỉ có số đo ở máy dev, một tenant lớn.
- `OWN`/`DEPARTMENT` chưa nối vào `SensitiveDataAccess` (bước 11.4).

## Bước 11.4 - Trường nhạy cảm theo scope hẹp

### Thay đổi

- `ScopedSensitiveDataAccess`: quyền không có thì ẩn; `TENANT` thì hiện; `OWN`/`DEPARTMENT` hỏi `DataScopeFilter::covers()` khi bản ghi là `ScopedRecord`. Bản ghi không cho biết là của ai (mảng, đối tượng khác) chỉ hiện với `TENANT`. Scope chưa cài (`TEAM`, `PARTICIPANT`) làm request lỗi 500, như danh sách.
- `tests/Support/Resources/ScopedEmployeeResource.php`: resource thử trên dòng `employees` thật (bảng chưa có cột lương, hợp đồng, CCCD nên giá trị cố định; test nhìn dòng nào có trường).
- `tests/Auth/ScopedSensitiveFieldsTest.php` (11 test): 7 ca (OWN, DEPARTMENT hai tầng, TENANT, không nhân viên, không phòng ban, OWN không phòng ban vẫn thấy dòng của mình); mỗi trường theo quyền và scope riêng; role Member có sẵn thấy lương, hợp đồng, dữ liệu cá nhân của chính mình và của không ai khác; `PARTICIPANT` trả 500; cùng số câu SQL cho 7 và 47 dòng.
- Test 10.6 (`SensitiveFieldsTest`) giữ nguyên kết quả: bản ghi của nó là mảng nên scope hẹp vẫn ẩn; đổi tên hai ca và comment cho đúng lý do.
- Tài liệu: `security-policy.md` (luật đọc), `nexus_workspace_architecture.md` (cách cài đặt ngữ nghĩa Data Scope ở P1-11: một phòng ban mỗi nhân viên, nghĩa của `OWN` cho phòng ban, không gắn nhân viên thì không thấy gì).

### Kiểm tra (cục bộ)

`composer lint` sạch; `pest` **810 test, 3770 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 799).

### Làm hỏng có chủ đích (6 phép; 5 bị bắt, 1 tương đương)

Scope hẹp hiện trên mọi dòng; scope hẹp luôn ẩn (hành vi của 10.6); hiện trên bản ghi không cho biết là của ai; hỏi `covers()` về quyền khác; bỏ lối tắt `TENANT` (bản ghi mảng mất trường).

- **Tương đương:** bỏ lối tắt "không có quyền thì ẩn": `covers()` cũng trả không cho người không có quyền.

### Đối chiếu với tài liệu kiến trúc

Bảng Data Scope ở `nexus_workspace_architecture.md` mục 5 khớp ở `DEPARTMENT` (phòng ban của mình và các phòng ban con), `TENANT`, thứ tự rộng dần và gộp nhiều role. Khác: tài liệu nói một người có thể thuộc nhiều phòng ban, schema hiện chỉ có một (`employees.department_id`); `OWN` của tài liệu là `created_by`/`assignee_id` cho bản ghi nghiệp vụ, với nhân viên và phòng ban thì P1-11 chốt là hồ sơ của mình và phòng ban của mình. Đã ghi vào tài liệu kiến trúc.

### Chưa kiểm chứng

- ~~CI (số test phải là 810)~~: đã xanh ở ee55394, 810 test.
- Đo trên dữ liệu thật và staging (chỉ có số đo máy dev ở 11.3).
- Nhiều phòng ban cho một người, `TEAM`, `PARTICIPANT`: chưa có trong schema (Phase 2, 3). *(Cập nhật 22/12/2026: `TEAM` cài ở P2-04, `PARTICIPANT` ở P3-01, và `UnsupportedDataScopeException` đã xoá.)*
