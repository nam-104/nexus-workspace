# Bằng chứng P1-12 - Tạo tenant, super-admin tối thiểu, module Audit

Trạng thái: **đang làm**. Bước 12.1 xong cục bộ (chờ commit và CI). Kế hoạch và quyết định: [p1-12-tenant-admin-audit-ke-hoach.md](../../plan/p1-12-tenant-admin-audit-ke-hoach.md).

## Bước 12.1 - Module Audit: bảng `audit_logs` chỉ thêm, `AuditLogger`

### Thay đổi

- Migration `2026_11_12_000001_create_audit_logs_table` (và `docs/database/schema_core_identity.sql`): bảng `audit_logs` (`tenant_id` có thể rỗng, `actor_id` không khoá ngoại để giữ lịch sử khi người bị xoá, `old_values`/`new_values` JSONB, `ip_address` INET, `user_agent` tối đa 1000 ký tự); ba chỉ mục (tenant + thời gian, tenant + hành động, người làm).
- RLS bật và ép (`FORCE`) với hai chính sách tách rời theo lưu ý của user: đọc `tenant_id = <tenant hiện tại>` (dòng không thuộc tenant không ai đọc được qua ứng dụng); ghi `tenant_id IS NOT DISTINCT FROM <tenant hiện tại>`. Không có chính sách sửa/xoá.
- `REVOKE UPDATE, DELETE, TRUNCATE` khỏi `nexus_app` và `nexus_rls_bypass`; hàm `audit_logs_append_only()` + trigger dòng (`UPDATE`, `DELETE`) và trigger câu lệnh (`TRUNCATE`) báo lỗi `42501` cho mọi người, kể cả chủ bảng.
- `Shared\Contracts\AuditLogger` + `Audit\Infrastructure\Services\DatabaseAuditLogger` (module Audit mới, có trong Deptrac): ghi bằng kết nối được chỉ định (mặc định là kết nối thường) để đi cùng transaction của thao tác; tenant lấy từ `TenantContext`, người làm từ request (token tích hợp: không có người làm), IP và trình duyệt từ request; khoá chứa `password`, `token`, `secret` (cả lồng nhau) ghi là `[hidden]`; chèn không `RETURNING` (dòng không thuộc tenant không đọc lại được dưới RLS).
- `tests/Schema/AuditLogTest.php` (10 test). Hai test cũ phải sửa: `RowLevelSecurityTest` (danh sách bảng có `tenant_id` thêm `audit_logs`, có test riêng) và `PermissionSyncTest` (lùi migration về trước migration catalog bằng số bước tính theo tên file, thay vì đúng 1 bước).

### Kiểm tra (cục bộ)

`composer lint` sạch (Deptrac 0 vi phạm với module Audit); `pest` **819 test, 3807 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 810).

### Làm hỏng có chủ đích (12 phép; 12 bị bắt)

Chính sách đọc thêm `tenant_id IS NULL OR`; chính sách ghi `WITH CHECK (true)`; không thu hồi quyền; bỏ trigger dòng; bỏ trigger `TRUNCATE`; bỏ `FORCE ROW LEVEL SECURITY`; logger không ghi tenant; không bao giờ ghi người làm; coi mọi người gọi là người làm (token tích hợp); không che bí mật; không che bí mật lồng nhau; luôn dùng kết nối mặc định.

### Phát hiện

- **Chủ bảng:** với `FORCE ROW LEVEL SECURITY` và không có chính sách sửa/xoá, `UPDATE`/`DELETE` của chủ bảng không chạm dòng nào (0 dòng, không báo lỗi), nên trigger không có dịp chạy. Chủ bảng có thể tắt RLS; khi đó trigger chặn (`42501`). Test kiểm cả hai.
- Gắn `request` vào container làm auth manager thay bộ đọc người dùng của request: trong test phải gắn trước rồi mới đặt bộ đọc.
- JSONB tự sắp lại thứ tự khoá: so sánh không theo thứ tự.

### Chưa kiểm chứng

- CI (số test phải là 819).
- Thời hạn lưu giữ và chia bảng theo tháng: P7.
