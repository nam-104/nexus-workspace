# Bằng chứng P1-03 - Migration, constraint, RLS (kèm test CSDL)

Trạng thái: **Xong** (kiểm tra cục bộ đạt và CI xanh). Đây là lần đầu migration chạy trên PostgreSQL 18 thật; nó chạy được ngay lần đầu.

## Kết quả CI (GitHub Actions, Linux)

Commit `d369c15`: [lần chạy 41168848437](https://github.com/nam-104/nexus-workspace/actions/runs/41168848437) **xanh toàn bộ** (Backend, Docker Compose config, Frontend). Trên CI: 77 test, 210 assertion đạt; cả 6 bộ `tests/Schema` (`MigrationLifecycle`, `Constraints`, `RowLevelSecurity`, `ListUserTenants`, `SchemaMatchesReference`, `ForeignKeyIndex`) chạy thật với PostgreSQL 18, migration do `nexus_owner` chạy trên service của CI.

## Kiểm tra theo yêu cầu của task (cục bộ, role `nexus_owner` chạy migration, `nexus_app` chạy ứng dụng)

| Yêu cầu | Kết quả | Test |
| :--- | :--- | :--- |
| `migrate:fresh` và `rollback` sạch, chạy lại nhiều lần | Đạt: `fresh` 3 lần liên tiếp, `rollback` xoá hết 9 bảng và hàm, `migrate` dựng lại; mỗi test trong `tests/Schema` còn tự bắt đầu bằng `migrate:fresh` | `MigrationLifecycleTest` |
| Cả 5 composite FK từ chối tham chiếu sang tenant khác | Đạt (SQLSTATE `23503`), kèm phép đối chứng cùng tenant được chấp nhận để chắc lỗi do lệch tenant | `ConstraintsTest` |
| Partial unique: xoá mềm rồi tạo lại cùng mã; hai bản ghi sống cùng mã bị chặn | Đạt cho `departments.code`, `employees.employee_code`, `tenant_users(tenant_id, user_id)`; cùng mã ở tenant khác được phép | `ConstraintsTest` |
| `CHECK` từ chối giá trị lạ | Đạt (SQLSTATE `23514`) cho 5 cột: `tenants.status`, `users.status`, `employees.status`, `tenant_users.status`, `role_permissions.data_scope`; giá trị hợp lệ được chấp nhận | `ConstraintsTest` |
| RLS: không context thì rỗng; set tenant A không thấy B; INSERT/UPDATE sang tenant khác bị chặn; FORCE có hiệu lực với owner | Đạt trên cả 6 bảng; INSERT cho tenant khác và chuyển hàng sang tenant khác bị `42501`; UPDATE/DELETE hàng tenant khác tác động 0 dòng; `nexus_owner` không context thấy 0 dòng; `nexus_rls_bypass` thấy tất cả; context hết hiệu lực sau transaction; context rỗng coi như không có, context sai định dạng báo lỗi `22P02` (không rò) | `RowLevelSecurityTest` |
| `list_user_tenants`: đúng tenant, bỏ membership xoá mềm và `SUSPENDED`; `nexus_app` gọi được, role khác không | Đạt: trả đúng `ACTIVE` và `INVITED` của user, bỏ `SUSPENDED`, đã xoá mềm và tenant của user khác; không context thì bảng thường rỗng nhưng hàm vẫn trả; `nexus_owner` bị `42501`; hàm là `SECURITY DEFINER`, thuộc `nexus_rls_bypass`, `search_path` cố định | `ListUserTenantsTest` |
| Test so khớp cấu trúc: schema từ migration so với `docs/database/schema_core_identity.sql` | Đạt: file SQL được chạy vào schema tạm rồi so từng đối tượng (bảng, cột, kiểu, default, constraint, index, RLS, policy, hàm kèm chủ sở hữu và ACL), hai chiều | `SchemaMatchesReferenceTest` |
| Chỉ mục khoá ngoại | Đạt: mọi FK có index (không partial) dẫn đầu bằng cột tham chiếu; test tự chứng minh biết bắt FK thiếu index; sẽ tự bắt FK thêm ở các phase sau | `ForeignKeyIndexTest` |
| Kiểm tra chéo: quyền của `nexus_app` đủ cho các test; test canh gác vẫn xanh | Đạt | `RoleGuardTest`, `PoolerRolesTest` |

Tổng cục bộ: `composer lint` sạch (Pint, PHPStan mức 8, Deptrac 0 vi phạm); `composer test:all` **77 test, 210 assertion đạt** (nhóm `db` 43, `rls` 10, `sec` 24).

## Test có bắt được lỗi thật không (làm hỏng có chủ đích rồi khôi phục)

| Làm hỏng | Test bắt được |
| :--- | :--- |
| File SQL tham chiếu thiếu một index | `SchemaMatchesReferenceTest` thất bại |
| Bỏ `FORCE ROW LEVEL SECURITY` ở bảng `roles` | Test "bật và force RLS trên mọi bảng có tenant_id" và `SchemaMatchesReferenceTest` thất bại |
| Bỏ composite FK của `user_roles` | `ConstraintsTest` (khoá ngoại) và `SchemaMatchesReferenceTest` thất bại |
| Bỏ index `user_roles(user_id)` ở cả migration và SQL | `ForeignKeyIndexTest` thất bại (hai file khớp nhau nên chỉ test index bắt được) |

Sau khi khôi phục, các file giống hệt bản gốc (so hash) và toàn bộ test đạt.

## Thay đổi trong migration và file SQL tham chiếu

- Thêm 5 `CHECK`, 7 index khoá ngoại (kể cả `role_permissions(permission_id)` mà kế hoạch chưa liệt kê, do test catalog phát hiện), kiểm tra role đã được provision trước khi migrate (báo lỗi có hướng dẫn).
- `list_user_tenants`: cấp quyền trước (`REVOKE ... FROM PUBLIC`, `GRANT EXECUTE ... TO nexus_app`), rồi `ALTER FUNCTION ... OWNER TO nexus_rls_bypass`. Xoá bản cũ bằng `SET LOCAL ROLE nexus_rls_bypass` vì `migrate:fresh` không chạy `down()` và chỉ chủ sở hữu mới xoá được.
- Bảng `migrations` của Laravel không còn cấp quyền cho `nexus_app` và `nexus_rls_bypass`.
- Cột thời gian: `created_at`/`updated_at` là `timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP`, `deleted_at` là `timestamptz(6)` (migration trước đây là `timestamp(0)` không default, lệch với file SQL; test so khớp phát hiện). Insert thô (seeder, hàm SQL) không còn để thời gian NULL.

## Lỗi và bài học khi làm task

1. Test đối chứng khoá ngoại ban đầu dùng chung tenant với phép thử nên trùng mã (`23505` thay vì `23503`); sửa cho phép đối chứng dùng tenant riêng.
2. Test so khớp schema tìm ra hai lệch thật giữa migration và file SQL (kiểu và default của cột thời gian) và việc hàm của extension `uuid-ossp` bị tính vào schema (đã loại).
3. PHPStan chỉ ra: trait test nạp qua `pest()->use()` bị coi là không dùng; `unprepared()` đòi chuỗi literal. Sửa bằng lớp cơ sở `SchemaTestCase` và chạy file SQL qua PDO.
4. Pest không cho gắn hai lớp test vào cùng thư mục con, nên các test cần schema nằm ở `tests/Schema/` (testsuite `Schema`) thay vì `tests/Feature/Schema/`.

## Điều chưa kiểm chứng

- `uuid_generate_v4()` vẫn đang dùng extension `uuid-ossp` (tạo được vì là extension "trusted" và `nexus_owner` là chủ database); việc chọn cách sinh khoá chính (UUID có thứ tự thời gian) để P1-04.
