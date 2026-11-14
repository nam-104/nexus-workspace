# Kế hoạch P1-12 · Tạo tenant, super-admin tối thiểu, module Audit

Trạng thái: **xong** (12.1 đến 12.4b, CI xanh 18fa1c3, 887 test). Nằm trong [phase-1-core.md](phase-1-core.md); phụ thuộc P1-10 (xong).

## 1. Đã chốt với user (12/11/2026)

1. **Super-admin:** bảng `platform_admins (user_id)` của module Tenant, chỉ thêm/bớt bằng lệnh artisan (không API nào cấp). Route `/admin/*` qua `auth:sanctum` + `human` + middleware super-admin, không qua `tenant`. MFA để P5-07: **rủi ro đang chấp nhận**.
2. **Tạo tenant:** chỉ super-admin, `POST /admin/tenants` {name, slug, owner_email, owner_name}. Email đã có tài khoản thì gắn làm owner; chưa có thì tạo user và gửi link đặt mật khẩu qua luồng quên mật khẩu (P1-07). Super-admin không đặt, không thấy mật khẩu của ai. Tự đăng ký để Phase 5.
3. **`pgsql_admin` (BYPASSRLS) thu hẹp:** tạo tenant dùng role ứng dụng trong `TenantContext::run(<tenant mới>)`; `pgsql_admin` chỉ cho việc đọc chéo tenant (`GET /admin/tenants`); test kiến trúc cấm dùng nó ngoài lớp admin của module Tenant.
4. **`audit_logs` bất biến:** `REVOKE UPDATE, DELETE, TRUNCATE` khỏi `nexus_app` và `nexus_rls_bypass` + trigger chặn `UPDATE`/`DELETE`/`TRUNCATE` (cả chủ bảng). Ghi trong cùng transaction với thao tác. Dọn theo thời hạn lưu giữ: chia bảng theo tháng và gỡ phân vùng ở P7 (thời hạn chưa chốt).
5. **Phạm vi ghi:** tạo tenant; tạo/sửa/xoá role, đổi quyền của role; gán role; cấp/thu hồi token tích hợp và token thiết bị; khoá đăng nhập vì sai nhiều lần (`Lockout`). Chưa: đọc dữ liệu Confidential (Phase 2), impersonation (P5-07). Có `GET /audit-logs` tối thiểu (`permission:audit.view`, `human`, `tenant`, `ListQuery`).

**RLS của `audit_logs` (lưu ý của user):** tách hai chính sách. `SELECT`: `tenant_id = <tenant hiện tại>` (không có nhánh `tenant_id IS NULL`, nếu không mọi tenant thấy sự kiện khoá đăng nhập của người khác). `INSERT`: `tenant_id IS NOT DISTINCT FROM <tenant hiện tại>` (sự kiện không thuộc tenant chỉ ghi được khi không có tenant context; trong request tenant không ghi được `NULL` hay tenant khác). Không có chính sách `UPDATE`/`DELETE`.

## 2. Các bước

| Bước | Nội dung | Kiểm tra |
| :-- | :-- | :-- |
| 12.1 | Module Audit: bảng `audit_logs` (RLS hai chính sách, thu hồi quyền, trigger), `Shared\Contracts\AuditLogger` + cài đặt ghi bằng kết nối hiện tại (cùng transaction), che giá trị bí mật; Deptrac | không sửa/xoá/truncate được bằng `nexus_app`, `nexus_rls_bypass`, chủ bảng; RLS đọc và ghi đúng hai luật; transaction huỷ thì không còn bản ghi; không lộ mật khẩu/token |
| 12.2 | Ghi audit cho các thao tác ở mục 1.5 (Authorization, Identity, Tenant) | mỗi thao tác một bản ghi đúng `action`, `resource`, giá trị cũ/mới; thao tác lỗi không ghi; khoá đăng nhập ghi không kèm tenant |
| 12.3 | `GET /audit-logs` (OpenAPI) | chỉ người có `audit.view`; chỉ dòng của tenant; lọc/sắp xếp/phân trang; token tích hợp 403 |
| 12.4a | Bảng `platform_admins` (ứng dụng chỉ đọc; thêm/bớt bằng lệnh artisan `platform-admin:grant`/`:revoke` qua vai trò super-admin, có ghi audit); middleware `platform.admin` (404 cho người khác); `GET /admin/tenants` qua `pgsql_admin` (`ListQuery`); luật kiến trúc: `pgsql_admin` chỉ được nêu trong `Tenant/Infrastructure/Admin/` | người thường, owner, token tích hợp 404; chưa đăng nhập 401; danh sách, lọc, sắp xếp, phân trang; số truy vấn không đổi; lệnh grant/revoke (lặp lại, email lạ, tài khoản không ACTIVE); ứng dụng không ghi được bảng |
| 12.4b | `POST /admin/tenants` (slug: định dạng 3-40 ký tự, không `--`, dành riêng, trùng 409; owner mới/cũ; một transaction; `owner` không vào `user_roles`, chỉ `tenant_users.is_owner`; gọi `Identity`/`Authorization` qua contract); mail mời (72 giờ) hoặc thông báo cho owner có sẵn, gửi sau commit | lỗi giữa chừng không để lại gì và không gửi mail; owner đặt mật khẩu và đăng nhập được ngay (điều kiện "Xong") |

Mỗi bước: lint + toàn bộ test hai cấu hình, làm hỏng có chủ đích, bằng chứng ở `docs/evidence/P1-12/`, hỏi user trước khi commit, so số test CI với máy local. Bảng mới thêm vào `docs/database/schema_core_identity.sql` (`SchemaMatchesReferenceTest`).

## 3. Rủi ro đã thấy

- Có `RETURNING` khi chèn dòng không thuộc tenant thì chính sách `SELECT` chặn: ghi bằng `insert` không trả về.
- Kết nối `pgsql_admin` lỡ dùng trong request tenant: luật kiến trúc + test.
- Sự kiện ghi trong transaction nhưng thao tác dùng kết nối khác (ví dụ `pgsql_admin`): bản ghi audit phải đi cùng kết nối của thao tác.
