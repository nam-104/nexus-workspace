# Bằng chứng P1-10 - RBAC

Trạng thái: **đang làm**. Bước 10.1 xong: CI xanh ở 00f2c4e (510 test, đúng bằng máy local, độ phủ `app/Shared` 97,4%). Bước 10.2 xong cục bộ, chờ CI. Kế hoạch và quyết định: [p1-10-rbac-ke-hoach.md](../../plan/p1-10-rbac-ke-hoach.md).

## Bước 10.2 - Role hệ thống của mỗi tenant

### Thay đổi

- `ProvisionSystemRoles` (chạy trong context tenant): tạo Owner, Admin, Member (`is_system`) **nếu còn thiếu**, kèm quyền mặc định của catalog (chỉ quyền chưa bị đánh dấu ngưng dùng). Role đã có thì giữ nguyên như tenant đã chỉnh (tên, quyền, scope), nên chạy lại không hoàn tác tùy biến. Owner không có dòng quyền nào. Nếu một role tùy chỉnh đã dùng mã `owner`/`admin`/`member` thì từ chối (409 `role_code_reserved`) và không tạo gì.
- Lệnh `authorization:provision-system-roles` (`--tenant=`, `--fail-fast`): chạy cho mọi tenant `ACTIVE`, báo từng tenant "created ..." hoặc "up to date", tenant lỗi không chặn tenant khác và lệnh trả mã lỗi.
- Bất biến trên model `Role`: role hệ thống không xóa được, không đổi mã (409 `system_role_protected`); `is_system` không bao giờ đổi; mã `owner`/`admin`/`member` dành riêng cho role hệ thống (422 `role_code_reserved`); đổi tên role hệ thống thì được. Xóa tenant vẫn xóa các role của nó (cascade ở CSDL).
- `SyncPermissions`: quyền **mới** trong catalog được cấp, với scope mặc định, cho Admin/Member hệ thống của mọi tenant ngay trong transaction đồng bộ (chuyển sang role BYPASSRLS bằng `SET LOCAL ROLE`). Quyền được khôi phục không tính là mới, và quyền tenant đã bỏ không bị cấp lại; role tùy chỉnh và Owner không nhận gì.

### Kiểm tra (cục bộ)

Test ở `tests/Schema/SystemRolesTest.php` (18 test): tạo đủ ba role với quyền đúng catalog; chạy lại không đổi gì và giữ tùy biến (bỏ quyền, nới scope, đổi tên); chỉ tạo role còn thiếu; không đụng tenant khác; từ chối role tùy chỉnh trùng mã; không cấp quyền ngưng dùng; không xóa/đổi mã/đổi `is_system`; mã dành riêng khi tạo và khi đổi tên; xóa tenant vẫn xóa role; quyền mới cấp cho Admin/Member của mọi tenant đúng một lần, không cấp lại sau khi tenant bỏ; quyền khôi phục không cấp lại; lệnh chạy cho tenant `ACTIVE` (bỏ qua `SUSPENDED`), chạy lại không đổi, báo lỗi tenant hỏng mà vẫn làm tenant khác.

Tổng cục bộ: `composer lint` sạch; `pest` **528 test, 2294 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 510).

### Làm hỏng có chủ đích (17 phép; 15 bị bắt, 2 tương đương)

Cấp lại quyền cho role đã có, nhận role tùy chỉnh làm role hệ thống, Owner nhận quyền mặc định, cấp quyền ngưng dùng, sai scope mặc định, cho xóa role hệ thống, cho đổi mã, cho đổi `is_system`, bỏ kiểm mã dành riêng khi tạo, khi đổi tên, đồng bộ không cấp quyền mới, cấp cho role tùy chỉnh, cấp cả quyền khôi phục, bỏ `SET LOCAL ROLE`, lệnh nuốt lỗi. **Tương đương:** (a) bỏ transaction riêng của `ProvisionSystemRoles`: nó luôn chạy trong `TenantContext::run`, vốn đã là một transaction; giữ lại để an toàn khi được gọi ở chỗ khác; (b) đồng bộ duyệt cả Owner: catalog không cho khai báo mặc định cho Owner nên không có gì để cấp.

### Chưa kiểm chứng

- Lệnh chỉ chạy cho tenant `ACTIVE` (theo `TenantRunner`); tenant đang bị khóa sẽ thiếu role cho tới khi được mở lại và chạy lệnh. Từ P1-12, tenant mới được cấp role khi tạo.
- Chưa chặn ghi quyền vào role Owner ở mức CSDL; API ở 10.4 sẽ từ chối.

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
