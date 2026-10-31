# Bằng chứng P1-05 - Tenant kernel (context, IdentifyTenant)

Trạng thái: **Xong** (kiểm tra cục bộ đạt; CI xanh ở commit a7f0be6).

## Kết quả CI (đọc từ log, run 41180861935)

| Hạng mục | Kết quả |
| :--- | :--- |
| Job Backend, Frontend, Docker Compose | Xanh |
| Pint, PHPStan mức 8, Deptrac | Đạt (0 vi phạm) |
| Test | 170 đạt, 553 assertion, 0 bỏ qua (`NEXUS_REQUIRE_POOL=1`, nên test qua PgBouncer chạy thật chứ không skip) |
| Test kiến trúc | 11 đạt, không còn ngoại lệ `IdentifyTenant` |
| Độ phủ `app/Shared` (ngưỡng `--min=90` đang chặn) | **97,9%**; `IdentifyTenant` 96,7%, `ApiErrorRenderer` 95,0%, các file còn lại 100% |
| `composer audit --locked` | Không có lỗ hổng |

## Regression case quan trọng: PDO + PgBouncer

Ghi riêng vì dễ tái xuất hiện khi thêm transaction nhiều bước. **Dấu hiệu:** lỗi `SQLSTATE[25P02] current transaction is aborted` ở truy vấn đứng ngay sau một truy vấn có tham số trong transaction, chỉ khi đi qua PgBouncer; log PostgreSQL có `prepared statement "pdo_stmt_N" does not exist` từ câu `DEALLOCATE`. **Nguyên nhân:** PDO gửi `DEALLOCATE` như câu lệnh thường, PgBouncer chỉ theo dõi prepared statement ở mức giao thức. **Quy tắc:** mọi kết nối đi qua pooler phải bật `PDO::ATTR_EMULATE_PREPARES` (`pgsql_pooled` luôn bật; `pgsql` bật bằng `DB_EMULATE_PREPARES=true`, mặc định tắt để môi trường kết nối thẳng không bị đổi hành vi). **Canh gác:** test `keeps tenants apart over many alternating requests through PgBouncer` (tắt tùy chọn thì test đỏ, đã thử). Mọi test về transaction nhiều bước sau này phải có một ca chạy qua `pgsql_pooled`.

## Kiểm tra theo yêu cầu của task (cục bộ, PostgreSQL 18; request HTTP thật qua `nexus_app`)

Test ở `backend/tests/Tenancy/TenantKernelTest.php` (48 test, nhóm `tenant`, phần lớn kèm `sec`).

| Yêu cầu | Kết quả |
| :--- | :--- |
| Header sai định dạng (cả chuỗi SQL injection) trả 400, không chạm CSDL | Đạt: 6 dạng (rỗng, không phải UUID, `' OR '1'='1' --`, câu lệnh nối `; DROP TABLE`, hậu tố, ngoặc nhọn); đếm truy vấn bằng `DB::listen` = 0 |
| `tenant_id` trong body/query bị bỏ qua | Đạt: bản ghi tạo trong tenant đã xác thực (đọc lại bằng role BYPASSRLS), tenant bị đặt trong body không có bản ghi nào |
| Resource của tenant khác trả 404 | Đạt: qua route model binding thật; thành viên của hai tenant cũng không đọc chéo được |
| Log có `tenant_id` và `request_id`, không chứa token | Đạt: dòng log trong route có cả hai; header `Authorization` gửi kèm không xuất hiện trong log; sau request không còn context |
| Tenant không tồn tại / `SUSPENDED` / `PENDING` / `EXPIRED` trả 400; user ngoài tenant 403; chưa đăng nhập 401 | Đạt; thân phản hồi của "không tồn tại" và "bị khóa" giống hệt nhau (không lộ tenant nào có thật) |
| Membership `SUSPENDED` / `INVITED` / xóa mềm đều 403; kiểm tra lại mỗi request | Đạt, gồm cả trường hợp đổi trạng thái giữa hai request |
| Context không rò giữa hai request liên tiếp, kể cả qua PgBouncer | Đạt: sau request không còn tenant ở container, ở phiên CSDL (`current_setting`) và `transactionLevel = 0`; 15 vòng xen kẽ hai tenant qua PgBouncer, mỗi vòng 4 request, không lần nào đọc nhầm |
| Exception giữa request thì rollback và container sạch | Đạt: route ghi bản ghi rồi ném lỗi, kết quả 500, 0 bản ghi, context sạch; request thành công thì commit |
| Subdomain theo `BASE_DOMAIN` | Đạt: một nhãn trước tên miền gốc, không phân biệt hoa thường; từ chối `slug.example.test.evil.com`, `slugexample.test`, `x.slug.example.test`, apex, tên miền khác, nhãn sai; không dùng khi chưa cấu hình; header thắng subdomain; header sai không rơi về subdomain; tenant khóa không resolve; resolver không bị gọi với host sai |
| Kiểm tra chéo: `arch` xanh, `Shared` không còn phụ thuộc module | Đạt: test kiến trúc bỏ ngoại lệ `IdentifyTenant`; Deptrac 0 vi phạm |
| Kiểm tra chéo: `db`, `rls`, `tenant` mức model xanh | Đạt |
| Kiểm tra chéo: `TenantScope` và `BelongsToTenant` hoạt động trong request thật | Đạt (tạo và đọc `Department` qua route) |

Tổng cục bộ: `composer lint` sạch (Pint, PHPStan mức 8, Deptrac 0 vi phạm); `pest` **170 test, 553 assertion đạt**: `smoke` 10, `arch` 11, `db` 58, `rls` 19, `tenant` 84, `sec` 79, `auth` 5.

## Test có bắt được lỗi thật không (làm hỏng có chủ đích rồi khôi phục, so hash)

| Làm hỏng | Test bắt được |
| :--- | :--- |
| Bỏ kiểm tra membership | 4 test 403 (không phải thành viên, trạng thái không ACTIVE, kiểm tra lại mỗi request, không chạy route) |
| Bỏ ưu tiên `IdentifyTenant` trước `SubstituteBindings` | 4 test (404 chéo tenant, hai tenant, không rò giữa request, qua PgBouncer) |
| Bỏ rollback khi phản hồi 5xx | test rollback |
| Không dọn log context sau request | test log |
| Không bật emulate prepares ở `pgsql_pooled` | test qua PgBouncer |
| Header sai định dạng rơi về subdomain | test không rơi về subdomain |
| Bỏ kiểm tra mẫu slug của subdomain | test "resolver không bị gọi với host sai" (ban đầu **không** có test nào bắt; thêm test này) |
| Đổi `str_ends_with` thành `str_contains` | Không test nào bắt: biến thể **tương đương**, vì kiểm tra mẫu slug vẫn loại mọi host sai. Hai lớp kiểm tra chồng nhau là chủ ý |

## Lỗi test và code tìm ra khi làm task

1. **PDO + PgBouncer làm hỏng transaction (lỗi thật, ảnh hưởng thiết kế).** Truy vấn có tham số trong transaction qua PgBouncer: driver gửi `DEALLOCATE pdo_stmt_N` như câu lệnh thường, PgBouncer (đã có `max_prepared_statements = 100`) không theo dõi nên PostgreSQL báo `prepared statement does not exist` và hủy cả transaction, nên `set_config` thành công nhưng mọi truy vấn kế tiếp lỗi `25P02`. P1-02 không thấy vì chỉ chạy `select` không tham số ngoài transaction. Cách xử lý: `PDO::ATTR_EMULATE_PREPARES` cho `pgsql_pooled`, biến `DB_EMULATE_PREPARES` cho môi trường có pooler, ghi vào `docs/database/provisioning.md`. Việc cần xác nhận ở môi trường thật: ứng dụng phải bật biến này nếu `DB_PORT` trỏ tới PgBouncer.
2. **Route model binding chạy trước `IdentifyTenant`.** Thứ tự middleware mặc định đặt `SubstituteBindings` trước middleware không có trong danh sách ưu tiên, nên binding chạy khi chưa có tenant (fail-closed làm request lỗi). Đã thêm `IdentifyTenant` vào danh sách ưu tiên trước `SubstituteBindings`; test chéo tenant bắt được nếu bỏ.
3. **Log context rò sang request sau.** `Log::flushSharedContext()` chỉ xóa bản chung, các kênh đã dựng vẫn giữ bản sao `tenant_id`/`request_id`; thêm `Log::withoutContext([...])`. Test log bắt được.
4. **`AssignRequestId` chạy sau `auth` nên lỗi 401 không có `X-Request-ID`.** Đưa vào danh sách ưu tiên trước `AuthenticatesRequests`.
5. **Controller ném lỗi không làm middleware thấy exception.** Pipeline của route biến lỗi thành phản hồi 500 thay vì ném lại, nên transaction sẽ commit. `IdentifyTenant` kiểm tra mã phản hồi ≥ 500 và rollback (`RequestRolledBackException`). Phản hồi 4xx sau khi đã ghi dữ liệu thì **không** rollback; UseCase nhiều bước phải tự dùng `DB::transaction`.
6. Test: `withHeader` của Laravel giữ header qua các request trong cùng test (một test "không rò giữa request" tưởng lỗi code hóa ra do test); helper `call()` xóa header và guard mỗi lần. Tên helper `asTenant` trùng với helper có sẵn ở test khác (PHPStan báo), đổi thành `tenantHeader`.

## Thay đổi đáng chú ý

- `Shared/Contracts/{TenantResolver,MembershipVerifier}`, cài đặt ở `Modules/Tenant/Infrastructure/Services/`, bind ở `ModuleServiceProvider`.
- `IdentifyTenant` viết lại; `Shared/Http/Middleware/AssignRequestId`; `config/tenancy.php` (`BASE_DOMAIN`); route `GET /api/v1/ping-tenant` (middleware `auth` mặc định cho tới P1-07); mã lỗi `tenant_not_identified` (400) và `not_a_member` (403) ở `docs/architecture/api-conventions.md`.
- `composer coverage` = `pest --configuration=phpunit.coverage.xml --coverage --min=90` (chỉ `app/Shared`); `coverage:all` giữ báo cáo toàn bộ.

## Điều chưa kiểm chứng

- CI chưa chạy: đặc biệt độ phủ `app/Shared` ≥ 90% (chưa đo được ở máy dev); nếu thấp hơn, bổ sung test trước khi đánh dấu Xong.
- `ping-tenant` dùng guard `web` mặc định (session); guard Sanctum thay thế ở P1-07.
- Transaction bọc request dùng savepoint nếu test chạy trong một transaction ngoài (`RefreshDatabase`): `set_config(..., true)` sống tới hết transaction ngoài. Dự án dùng `migrate:fresh` mỗi test nên chưa gặp; ghi nhận nếu sau này đổi sang `RefreshDatabase`.
