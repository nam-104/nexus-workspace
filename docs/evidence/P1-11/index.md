# Bằng chứng P1-11 - DataScopeEvaluator

Trạng thái: **đang làm**. Bước 11.1 xong cục bộ (chờ commit và CI). Kế hoạch và quyết định: [p1-11-data-scope-ke-hoach.md](../../plan/p1-11-data-scope-ke-hoach.md).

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

- CI (số test phải là 740, `app/Shared` độ phủ).
- `EXPLAIN` của recursive CTE trên dữ liệu lớn: để ở bước 11.3 (có endpoint danh sách) và P2-12 theo plan.
