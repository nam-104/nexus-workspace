# Bằng chứng P1-10 - RBAC

Trạng thái: **đang làm** (bước 10.1 xong cục bộ, chờ CI). Kế hoạch và quyết định: [p1-10-rbac-ke-hoach.md](../../plan/p1-10-rbac-ke-hoach.md).

## Bước 10.1 - Danh sách quyền (catalog) và model bảng nối

### Thay đổi

- `Authorization\Domain\PermissionCatalog`: 27 permission theo mục 4 của kế hoạch. Mỗi permission (`PermissionDefinition`) có mã `<đối tượng>.<hành động>`, cờ có `data_scope` hay không (chỉ `department.*`, `employee.*`; các quyền còn lại chỉ có hoặc không, lưu scope `TENANT`), và quyền mặc định cho Admin/Member. Owner không bao giờ được liệt kê (suy ra từ `is_owner`). Định nghĩa sai (mã sai dạng, quá dài, liệt kê Owner, role lạ, scope không cho phép) bị từ chối ngay khi nạp.
- Mặc định: Admin có mọi quyền ở scope `TENANT`; Member chỉ có quyền xem: `workspace.view`, `member.view` và `department.view`, `employee.view`, ba quyền xem nhạy cảm ở scope `OWN` (hồ sơ, lương, hợp đồng của chính mình).
- `Shared\Contracts\DataScope` (enum `OWN` < `PARTICIPANT` < `TEAM` < `DEPARTMENT` < `TENANT`, `widest()`, `covers()`), để các module nghiệp vụ và `PermissionChecker` (10.3) dùng chung.
- `SyncPermissions` + lệnh `authorization:sync-permissions`: chép catalog vào bảng `permissions`, chạy lại không đổi gì (không ghi lại dòng nào). Mã rời catalog được đánh dấu `deprecated_at` (giữ dòng và các role đang có nó), quay lại thì bỏ đánh dấu với cùng id. Từ chối catalog rỗng. Khóa bảng trong lúc đồng bộ để hai lần deploy không chen nhau. Kết quả trả danh sách quyền **mới**, để 10.2 cấp mặc định cho Admin/Member có sẵn.
- Tự đồng bộ sau mỗi lần migrate chạy tiến (listener `MigrationsEnded`), không chạy khi rollback hay `--pretend`. **Lưu ý deploy:** khi chỉ đổi catalog mà không có migration mới, chạy thêm `php artisan authorization:sync-permissions`.
- Migration `2026_11_04_000001_prepare_permissions_catalog` (có `down()`), đồng bộ `docs/database/schema_core_identity.sql`: cột `permissions.deprecated_at`; **thu quyền ghi bảng `permissions` của `nexus_app`** (chỉ đọc). Bảng là danh sách chung của mọi tenant, nên lỗi hay injection trong code tenant không thể tự tạo quyền mới. Việc đồng bộ chạy bằng kết nối migration.
- Model: `Role::permissions()` (pivot `RolePermission` có `tenant_id` lấy từ context, `data_scope` kiểu `DataScope`), `Role::assignments()`, `UserRole` (khóa ghép `tenant_id, user_id, role_id`, xóa đúng một dòng), `Permission::active()`.
- `FactoriesTest`: tạo permission bằng kết nối nền tảng (ứng dụng không còn quyền ghi) và đếm thêm số quyền của catalog.

### Kiểm tra (cục bộ, PostgreSQL 18)

| Yêu cầu | Kết quả |
| :--- | :--- |
| Catalog khớp bảng sau migrate | Đạt (module, mô tả, không quyền nào bị đánh dấu) |
| Đồng bộ chạy lại không đổi gì | Đạt (`xmin` của mọi dòng không đổi) |
| Permission bị xóa khỏi catalog xử lý rõ | Đạt: đánh dấu, giữ dòng và quyền đã gán cho role; quay lại cùng id; dòng lạ không từ catalog cũng bị đánh dấu |
| Quyền mới, đổi mô tả | Đạt (báo `created` / `updated`, id giữ nguyên) |
| Ứng dụng không ghi được bảng `permissions` | Đạt: INSERT/UPDATE/DELETE/TRUNCATE và đồng bộ bằng kết nối ứng dụng đều 42501 |
| Lệnh và listener | Đạt: lệnh báo thay đổi, chạy lại báo "up to date"; listener chạy khi migrate tiến, không chạy khi rollback/`--pretend`/thiếu cột |
| Model bảng nối, RLS | Đạt: `tenant_id` lấy từ context (không lấy từ input), tenant B không thấy grant của A, xóa role của một người không đụng dòng khác |
| Catalog | Đạt: đúng 27 mã, chỉ quyền nghiệp vụ có scope, Admin đủ quyền, Member chỉ quyền xem, 13 dạng định nghĩa sai bị từ chối |

Tổng cục bộ: `composer lint` sạch; `pest` **510 test, 2215 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 472, thêm 38).

### Làm hỏng có chủ đích (20 phép, bắt 20)

Xóa thay vì đánh dấu, quay lại mà vẫn đánh dấu, luôn ghi lại dòng, bỏ qua đổi mô tả, bỏ chặn catalog rỗng, bỏ khóa bảng, để ứng dụng ghi được bảng, listener chạy khi `--pretend`, chạy khi rollback, không đăng ký listener, bỏ kiểm cột, regex nhận `*`, cho mọi scope, cho liệt kê Owner, quyền bật/tắt có scope, Member được sửa nhân viên, `widest()` lấy phần tử đầu, `UserRole` xóa bỏ qua `user_id`, pivot thiếu `tenant_id`, `active()` hiện quyền đã đánh dấu.

**Lưu ý:** "bỏ khóa bảng" bị bắt gián tiếp (lệnh `LOCK` là chỗ kết nối ứng dụng bị từ chối khi đồng bộ); hai lần đồng bộ chạy song song thật chưa có test.
