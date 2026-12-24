# Provisioning role và quyền CSDL

Ứng dụng không bao giờ chạy bằng superuser hay chủ sở hữu bảng, vì như vậy Row-Level Security (RLS) bị bỏ qua. Tài liệu này mô tả các role, cách tạo chúng ở môi trường mới, và cách kiểm tra. Liên quan: [tenant-isolation.md](../security/tenant-isolation.md), [schema_core_identity.sql](schema_core_identity.sql).

## 1. Các role

| Role | Dùng cho | Quyền chính |
| :--- | :--- | :--- |
| `nexus_owner` | Chạy migration (`php artisan migrate --database=pgsql_migrate`) | Sở hữu database, schema `public` và mọi bảng. **Không** dùng cho ứng dụng đang chạy. Không superuser, không `BYPASSRLS` |
| `nexus_app` | Ứng dụng (kết nối `pgsql`) | `SELECT/INSERT/UPDATE/DELETE` trên bảng, `USAGE/SELECT` trên sequence, `EXECUTE` chỉ trên hàm được cấp riêng. Không sở hữu gì, không `BYPASSRLS`, không tạo được đối tượng, không `DROP`/`ALTER`/`TRUNCATE`, không tắt được RLS |
| `nexus_rls_bypass` | Super-admin (kết nối `pgsql_admin`) và chủ sở hữu hàm `SECURITY DEFINER` như `list_user_tenants` | `BYPASSRLS`; DML như `nexus_app`; có `CREATE` trên schema `public` để làm chủ hàm. Không superuser. Chỉ dùng ở đường super-admin, không bao giờ từ route tenant |
| `pgbouncer_auth` | PgBouncer tra mật khẩu | Chỉ gọi được `pgbouncer.get_auth()`, hàm này chỉ trả băm mật khẩu của 3 role trên (không trả của superuser) |

`nexus_owner` là thành viên của `nexus_rls_bypass` với `INHERIT FALSE, SET TRUE`: đủ để `SET ROLE` khi migration chạy `ALTER FUNCTION ... OWNER TO nexus_rls_bypass`, nhưng không tự thừa hưởng quyền của role đó. PostgreSQL đòi hai điều kiện để đổi chủ hàm: người chạy `SET ROLE` được sang role mới, và role mới có `CREATE` trên schema chứa hàm (đã cấp ở bước provisioning).

Hàm do `nexus_owner` tạo **không** thực thi được bởi `PUBLIC`: mỗi hàm phải được `GRANT EXECUTE` rõ ràng cho `nexus_app` (làm ở migration, task P1-03).

## 2. Ba kết nối Laravel

Cấu hình trong `backend/config/database.php`, thông tin trong `backend/.env`:

| Kết nối | Role | Dùng khi |
| :--- | :--- | :--- |
| `pgsql` (mặc định) | `nexus_app` | Mọi request và job của ứng dụng |
| `pgsql_migrate` | `nexus_owner` | `composer migrate` (`php artisan migrate --database=pgsql_migrate`) |
| `pgsql_admin` | `nexus_rls_bypass` | Đường super-admin; test |
| `pgsql_pooled` | `nexus_app` qua PgBouncer (cổng `DB_POOL_PORT`) | Kiểm thử cách ly tenant qua connection pool |

`DB_URL` cố ý không được đọc, để một URL không thể đổi role.

## 3. Cách chạy

**Máy dev (Windows, docker compose):**

```powershell
powershell -File scripts\dev-up.ps1        # sinh mật khẩu, bật postgres, provision, bật các dịch vụ còn lại
# hoặc riêng phần provisioning (postgres đang chạy):
powershell -File scripts\provision-db.ps1
```

`scripts\ensure-env.ps1` sinh mật khẩu ngẫu nhiên cho các biến còn trống trong `.env` gốc (`NEXUS_OWNER_PASSWORD`, `NEXUS_APP_PASSWORD`, `NEXUS_ADMIN_PASSWORD`, `PGBOUNCER_AUTH_PASSWORD`) và đồng bộ vào `backend/.env`. Chạy lại không đổi mật khẩu đã có. Sau lần đầu cần `php artisan key:generate` trong `backend/` nếu `backend/.env` mới được tạo.

**CI và máy Linux:** `scripts/provision-db.sh` với các biến `PGHOST`, `PGPORT`, `PGUSER`, `PGPASSWORD` (superuser) và 4 biến mật khẩu ở trên (xem `.github/workflows/ci.yml`).

**Môi trường thật:** chạy cùng file `docker/postgres/provision-roles.sql` bằng tài khoản superuser/admin của nhà cung cấp, với mật khẩu lấy từ kho bí mật, cho từng database. Nếu nhà cung cấp không cho `BYPASSRLS`, role `nexus_rls_bypass` phải được cấp theo cách của họ, và việc này phải được xử lý trước khi lên môi trường thật.

Script SQL **idempotent**: chạy lại bất cứ lúc nào để đặt lại mật khẩu và quyền mặc định. Nó **không đụng tới quyền trên bảng đã có**: quyền đó do default privileges cấp lúc tạo bảng, rồi migration thu bớt ở vài bảng. Trước 24/12/2026 script cấp lại DML trên mọi bảng nên làm mất các lần thu đó; database nào từng chạy bản cũ sau khi migrate thì phải thu lại (`migrate:fresh`, hoặc chạy lại các lệnh `REVOKE` trong migration bằng `nexus_owner`). Khôi phục từ bản sao lưu phải giữ cả quyền (không dùng `--no-privileges`). Mật khẩu đi qua stdin của `psql`, không bao giờ nằm trong tham số dòng lệnh.

## 4. PgBouncer

PgBouncer không giữ mật khẩu superuser. Nó đăng nhập bằng `pgbouncer_auth` và gọi `pgbouncer.get_auth($1)` để lấy băm mật khẩu của `nexus_owner`, `nexus_app`, `nexus_rls_bypass`, rồi xác thực khách theo SCRAM. Hệ quả: **superuser không đăng nhập được qua PgBouncer**, chỉ ba role ứng dụng. Chế độ pool là `transaction` (cần cho thiết kế `set_config(..., true)` theo transaction), có `max_prepared_statements = 100`. **Vẫn phải bật `PDO::ATTR_EMULATE_PREPARES` khi ứng dụng đi qua PgBouncer** (kết nối `pgsql_pooled` luôn bật; với `pgsql` đặt `DB_EMULATE_PREPARES=true` khi `DB_PORT` trỏ tới pooler): driver PDO gửi `DEALLOCATE pdo_stmt_N` bằng câu lệnh thường, PgBouncer không theo dõi tên đó nên PostgreSQL báo lỗi và **hủy cả transaction** (mất tenant context). Phát hiện ở P1-05 bằng test qua pooler.

## 5. Kiểm tra

- `powershell -File scripts\check-env.ps1`: có mục "Role CSDL đúng thiết kế" và kết nối qua PgBouncer bằng `nexus_app`.
- `composer test:db` (trong `backend/`): `RoleGuardTest` và `PoolerRolesTest`.
  - Ứng dụng chạy bằng `nexus_app`, không superuser/owner/`BYPASSRLS`; test **thất bại** nếu đổi kết nối ứng dụng sang `nexus_owner` hoặc `nexus_rls_bypass`.
  - `nexus_app` đọc/ghi được dòng nhưng không `DROP`/`ALTER`/`TRUNCATE`/tắt RLS/tạo bảng (mã lỗi `42501`).
  - Hàm mới chưa thực thi được cho tới khi được cấp.
  - Chạy lại script không trả lại quyền nào migration đã thu (`ProvisioningRerunTest`).
  - `nexus_owner` đổi được chủ hàm sang `nexus_rls_bypass`.
  - Qua PgBouncer, mỗi role vẫn đúng và có cùng thuộc tính như kết nối trực tiếp.
- Đặt `NEXUS_REQUIRE_POOL=1` (CI làm vậy) để test pooler **thất bại** thay vì bỏ qua khi PgBouncer không chạy.

## 6. Lưu ý cho các task sau

- **P1-03 (đã làm):** migration tạo `list_user_tenants`, `GRANT EXECUTE ... TO nexus_app` rồi `ALTER FUNCTION ... OWNER TO nexus_rls_bypass` (cấp quyền trước, đổi chủ sau, vì sau khi đổi chủ `nexus_owner` không còn quyền cấp), và thu hồi quyền của `nexus_app`/`nexus_rls_bypass` trên bảng `migrations`. Vì `migrate:fresh` không chạy `down()`, bản hàm cũ (thuộc `nexus_rls_bypass`) được xoá bằng `SET LOCAL ROLE nexus_rls_bypass` trước khi tạo lại. Migration báo lỗi có hướng dẫn nếu role chưa được provision.
- Test cần schema nằm ở `backend/tests/Schema/` (lớp cơ sở `SchemaTestCase`, mỗi test bắt đầu bằng `migrate:fresh` qua `nexus_owner`, dữ liệu được tạo bằng kết nối `nexus_rls_bypass` và đọc lại bằng `nexus_app`).
- Khi thêm bảng, không cần cấp quyền thủ công: default privileges của `nexus_owner` lo cho `nexus_app` và `nexus_rls_bypass`.
- Seeder và factory chạy bằng `nexus_app` vẫn phải đặt tenant context trong transaction (xem P1-04).

## 7. Bảng chỉ cho ứng dụng thêm dòng: `failed_jobs`

Job thất bại của mọi workspace (hoặc của không workspace nào, như thư đặt lại mật khẩu) vào **một** bảng nền tảng không có RLS, kèm cả payload. Vì vậy `nexus_app` chỉ có `INSERT` (migration `REVOKE SELECT, UPDATE, DELETE, TRUNCATE`): worker ghi được lỗi nhưng mã chạy theo request không đọc được payload của workspace khác. Xem, chạy lại và xoá do người vận hành làm bằng vai trò super-admin: `QUEUE_FAILED_CONNECTION=pgsql_admin php artisan queue:failed` (cũng `queue:retry`, `queue:flush`). Trường hợp này khác `platform_admins` (ứng dụng chỉ đọc): ở đây ứng dụng chỉ ghi. Test: `tests/Feature/Queue/FailedJobsTableTest.php`.
