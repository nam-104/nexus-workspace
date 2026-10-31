# Bằng chứng P1-02 - Provisioning role và quyền CSDL

Trạng thái: **Xong** (kiểm tra cục bộ đạt và CI xanh). Tài liệu: [docs/database/provisioning.md](../../database/provisioning.md).

## Kết quả CI (GitHub Actions, Linux)

- Commit `c51e3af`: job Backend xanh (provision role, lint, smoke, arch, 44 test gồm 3 test pooler chạy thật qua service PgBouncer và các test canh gác role); job Docker Compose config **đỏ** vì job này chưa truyền `PGBOUNCER_AUTH_PASSWORD` mà compose giờ yêu cầu.
- Commit `f07cdac` (sửa job compose): [lần chạy 41166925649](https://github.com/nam-104/nexus-workspace/actions/runs/41166925649) **xanh toàn bộ**: Backend (47s), Docker Compose config, Frontend.
- Provision trên Linux dùng `scripts/provision-db.sh` với PostgreSQL 18 và PgBouncer làm service; `NEXUS_REQUIRE_POOL=1` nên test pooler không thể bị bỏ qua.

## Kiểm tra theo yêu cầu của task (cục bộ, PostgreSQL 18 + PgBouncer 1.26 trong WSL2)

| Yêu cầu | Kết quả |
| :--- | :--- |
| Script chạy lặp nhiều lần không lỗi (idempotent) | Đạt: `provision-db.ps1` chạy 3 lần, `provision-db.sh` (bản CI, chạy trong container Linux) 2 lần, đều thoát 0 |
| `nexus_app` không `DROP`/`ALTER` được bảng, không tắt được RLS | Đạt: `drop`, `alter ... add column`, `disable row level security`, `no force row level security`, `truncate`, `create table` đều bị từ chối với SQLSTATE `42501`; đọc/ghi dòng thì được |
| Test canh gác **đạt** với `nexus_app` | Đạt |
| Test canh gác **thất bại** khi đổi sang `nexus_owner` | Đã thử: thất bại (`Expected 'nexus_app', actual 'nexus_owner'`); tương tự với `nexus_rls_bypass`. Khi trả lại `nexus_app` thì đạt |
| `nexus_owner` thực hiện được `ALTER FUNCTION ... OWNER TO nexus_rls_bypass` | Đạt (test `RoleGuardTest`); catalog xác nhận `nexus_owner` thuộc `nexus_rls_bypass` với `inherit=false, set=true`, và `nexus_rls_bypass` có `CREATE` trên `public` |
| Kiểm tra chéo: PgBouncer dùng đúng 3 role | Đạt: `PoolerRolesTest` (cả ba role, cùng thuộc tính như kết nối trực tiếp, chạy với `NEXUS_REQUIRE_POOL=1` nên không bị bỏ qua); role lạ qua pooler bị từ chối |
| Kiểm tra chéo: `composer test:smoke` vẫn xanh | Đạt: 10 test |

Bộ kiểm tra tổng cục bộ: `composer lint` (Pint, PHPStan mức 8, Deptrac) đạt; `composer test:all` 44 test, 91 assertion đạt (10 test thuộc nhóm `db`); `scripts\check-env.ps1` 12/12 mục đạt, gồm "Role CSDL đúng thiết kế" và kết nối qua PgBouncer bằng `nexus_app`.

Thuộc tính role (từ `pg_roles`): `nexus_app` (không superuser, không `BYPASSRLS`), `nexus_owner` (không superuser, không `BYPASSRLS`, sở hữu database và schema `public`), `nexus_rls_bypass` (`BYPASSRLS`, không superuser), `pgbouncer_auth` (chỉ đăng nhập). Không role nào là superuser.

## Lỗi tìm ra khi làm task (đã sửa, ghi lại để rút kinh nghiệm)

1. **Quyền mặc định áp sai database.** `ALTER DEFAULT PRIVILEGES ... REVOKE EXECUTE ... FROM PUBLIC` nằm trước `\connect` nên áp dụng cho database `postgres` thay vì `nexus`/`nexus_test` (quyền mặc định là theo từng database). Test "hàm mới chưa thực thi được cho tới khi được cấp" phát hiện; đã chuyển lệnh vào phần sau `\connect`.
2. **`scripts\ensure-env.ps1` làm file `.env` phình theo cấp số nhân** (backend\.env lên tới 1,9 GB). Nguyên nhân: `Get-Content` trong Windows PowerShell 5.1 đọc UTF-8 không BOM như ANSI nên chú thích tiếng Việt bị hỏng, mỗi lần ghi lại lại nhân lên. Sửa bằng cách đọc UTF-8 tường minh (`[IO.File]::ReadAllLines`); đã kiểm chứng trên bản sao: 4 lần chạy liên tiếp, kích thước không đổi, chú thích tiếng Việt và mật khẩu giữ nguyên.
3. Kiểm tra thông điệp lỗi bằng chuỗi (`permission denied`) không ổn định (PostgreSQL báo `must be owner of table` cho `DROP`); đổi sang kiểm SQLSTATE `42501`.
4. Một lần sửa file bằng PowerShell làm mất một dòng trong `Set-EnvValue` (dấu phẩy ưu tiên cao hơn `+`); phát hiện nhờ kiểm tra kích thước file sau khi chạy.

5. Job compose trên CI đỏ lần đầu vì thiếu biến mới (xem mục CI). Khi thử cục bộ, biến môi trường đặt trong Windows **không** tự sang WSL nơi `docker compose` chạy; phải truyền qua `WSLENV`. Ban đầu phép thử cục bộ vì thế không phân biệt được trường hợp lỗi với trường hợp đạt.

## Điều chưa kiểm chứng

- **Môi trường thật:** việc có cấp được `BYPASSRLS` tuỳ nhà cung cấp CSDL, cần xử lý trước khi lên môi trường thật (ghi trong provisioning.md).
