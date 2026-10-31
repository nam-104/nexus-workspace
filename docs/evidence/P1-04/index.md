# Bằng chứng P1-04 - Model, factory, trait

Trạng thái: **kiểm tra cục bộ đạt; chờ CI chạy thật**.

## Kiểm tra theo yêu cầu của task (cục bộ, PostgreSQL 18; ứng dụng chạy bằng `nexus_app`)

| Yêu cầu | Kết quả | Test |
| :--- | :--- | :--- |
| Quan hệ trả đúng dữ liệu | Đạt: `Tenant` ↔ `TenantUser`, cây `Department` (cha, con); cast `joined_date`, `is_owner`; đọc quan hệ khi thiếu tenant context thì báo lỗi (fail-closed) | `ModelRelationsTest` |
| `creating` tự gán tenant, ném `TenantContextNotFoundException` khi thiếu | Đạt cho cả 4 model có tenant (`Department`, `Employee`, `Role`, `TenantUser`) | `ModelTenantBindingTest` |
| `updating` cấm đổi `tenant_id` | Đạt (`DomainException`) | `ModelTenantBindingTest` |
| `TenantScope` fail-closed | Đạt cho cả 4 model | `ModelTenantBindingTest` |
| Mass assignment không ghi đè `tenant_id` | Đạt; `status`, `is_owner`, `is_system`, `id` cũng không nhận qua mass assignment; `forceFill` sang tenant khác vẫn bị RLS chặn | `ModelTenantBindingTest`, `UserModelTest` |
| `withoutGlobalScopes` + RLS vẫn không lộ dữ liệu | Đạt: trong tenant A bỏ scope vẫn chỉ thấy dữ liệu A; không có context thì 0 dòng | `ModelTenantBindingTest` |
| Seeder và factory đặt context trong transaction; seeder chạy **ngoài** transaction | Đạt: `db:seed` ở chế độ autocommit tạo 3 tenant (mỗi tenant 5 phòng ban, 15 nhân viên, 3 vai trò, 1 chủ sở hữu); không để lại context; tenant tách biệt | `SeederTest`, `TenantContextTest`, `FactoriesTest` |
| `User` đăng nhập bằng `password_hash` | Đạt: lưu băm (không lưu mật khẩu), `Auth::validate` đúng/sai/không tồn tại, không bao giờ serialize `password_hash`, không có `remember_token` | `UserModelTest` (nhóm `auth`, trước đó còn rỗng) |
| Chốt cách sinh UUID | **UUIDv7 ở cả hai phía**; test chứng minh khoá do ứng dụng và do CSDL sinh đều là phiên bản 7, tăng theo thời gian; không còn cột nào mặc định bằng hàm `uuid-ossp` | `PrimaryKeyTest` |
| Kiểm tra chéo: `db`, `rls` (P1-03) vẫn xanh | Đạt | toàn bộ |
| Kiểm tra chéo: factory không vi phạm FK composite và `CHECK` | Đạt: dựng cả tenant, 20 bản ghi mỗi loại cùng lúc, các trạng thái vòng đời hợp lệ | `FactoriesTest` |
| Kiểm tra chéo: Deptrac không báo model import chéo module | Đạt: 0 vi phạm; thêm quy tắc kiến trúc "model phải nằm ở `Modules/<Module>/Infrastructure/Persistence/Models`" | `CodeRulesTest` |

Tổng cục bộ: `composer lint` sạch (Pint, PHPStan mức 8, Deptrac 0 vi phạm); `composer test:all` **122 test, 364 assertion đạt**: `tenant` 36, `rls` 19, `sec` 44, `db` 58, `auth` 5, `arch` 11, `smoke` 10.

## Test có bắt được lỗi thật không (làm hỏng có chủ đích rồi khôi phục)

| Làm hỏng | Test bắt được |
| :--- | :--- |
| `Employee` không còn dùng `BelongsToTenant` | Test kiến trúc "mọi model phải gắn tenant", test fail-closed, test "khai báo tenant guard" |
| `TenantContext::run()` chạy không bọc transaction | `TenantContextTest`, `SeederTest` (lỗi), `FactoriesTest` |
| `tenant_id` nằm trong `$fillable` của `Department` | Test kiến trúc "không đưa tenant_id vào $fillable" và test mass assignment |
| Một model đặt ngoài `Infrastructure/Persistence/Models` | Test kiến trúc vị trí model |

Sau khi khôi phục, các file giống hệt bản gốc (so hash) và toàn bộ test đạt.

## Thay đổi đáng chú ý

- `Shared/MultiTenancy/TenantContext`: `run($tenantId, $callback, $connection)` đặt tenant cho container và PostgreSQL (`set_config(..., true)`) trong một transaction; từ chối UUID sai định dạng; từ chối đổi tenant khi đang chạy trong tenant khác; cho phép lồng cùng tenant. P1-05 sẽ dùng lại trong `IdentifyTenant`.
- Dựng khung module `Organization` và `HRM` (như 3 module trước) và thêm vào `deptrac.yaml`.
- `config/auth.php` trỏ tới `User` của module Identity; bỏ khoản bỏ qua lỗi PHPStan tạm của `IdentifyTenant`.
- Migration và file SQL tham chiếu: khoá chính `DEFAULT uuidv7()`, bỏ `CREATE EXTENSION uuid-ossp`.

## Lỗi và bài học khi làm task

1. Test "không còn phụ thuộc `uuid-ossp`" ban đầu kiểm tra sự có mặt của extension nên thất bại vì database cục bộ còn sót extension từ các lần chạy cũ (trên CI sạch thì đạt): test phụ thuộc môi trường. Đổi sang kiểm catalog "không cột nào mặc định bằng hàm `uuid_generate_*`" và gỡ extension cũ khỏi database cục bộ.
2. PHPStan mức 8 không hiểu kiểu của giá trị trong dataset Pest (`string` thay vì `class-string`); thu hẹp bằng hàm `modelClass()` dùng `is_a(..., true)` thay vì chú thích kiểu hoặc `assert`.
3. Hai chú thích `@param` trên một dòng không được PHPStan đọc; mỗi `@param` phải một dòng riêng, và chú thích đặt trước closure truyền vào `it()` không có tác dụng.

## Điều chưa kiểm chứng

- CI chưa chạy cho thay đổi này (migration đổi sang `uuidv7()`, test `tests/Schema` mới, factory và seeder).
- Hiệu năng của UUIDv7 so với UUIDv4 chưa đo; đo ở Gate P2 trên bộ dữ liệu lớn như kế hoạch.
