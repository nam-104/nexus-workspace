# Bằng chứng P1-09 - Token tích hợp gắn tenant (External API)

Trạng thái: **Xong** (CI xanh ở 60f66b7: 472 test, 1996 assertion, đúng bằng số test cục bộ; độ phủ `app/Shared` 97,3%; `IntegrationTokenTest` và `PersonalAccessTokenRlsTest` đều chạy; `composer audit` sạch).

## Quyết định đã chốt với user

- **Ai là Owner/Admin:** tạm dùng `tenant_users.is_owner`, đóng gói trong `Gate::define('manage-integration-tokens')`. Khi có RBAC (P1-10) chỉ đổi quy tắc trong Gate, không đụng controller hay use case. Hiện **chưa có khái niệm Admin**, chỉ Owner.
- **RLS cho bảng token:** chính sách `tenant_id IS NULL OR tenant_id = <tenant hiện tại>` (token mobile không có tenant, token tích hợp chỉ thấy trong tenant của nó) **cộng** hàm `SECURITY DEFINER` `find_personal_access_token(hash)` do `nexus_rls_bypass` sở hữu để Sanctum tra token *trước khi* có tenant (cùng mô hình `list_user_tenants`). Không dùng chính sách "mở khi chưa có context", vì nó lộ token tích hợp của mọi tenant cho mọi truy vấn không có context.
- **Abilities ban đầu:** `*`, `workspace:read`, `departments:read`, `employees:read` (danh sách cố định ở `config/sanctum.php`, mục `integration`).
- **Vòng đời:** token tích hợp **thuộc về tenant**, không thuộc người tạo: chủ sở hữu (`tokenable`) là chính tenant (bí danh `tenant`), nên người tạo rời workspace hay bị khóa thì token vẫn chạy, miễn tenant còn `ACTIVE`. `created_by_user_id` chỉ để biết ai tạo.

## Thay đổi

- Migration `2026_11_02_000001_add_tenant_to_personal_access_tokens` (có `down()`), đồng bộ `docs/database/schema_core_identity.sql`: cột `tenant_id` (FK `tenants`, `ON DELETE CASCADE`) và `created_by_user_id` (FK `users`, `ON DELETE SET NULL`), ràng buộc `chk_personal_access_tokens_owner` (token người dùng không có tenant; token tenant có `tokenable_id = tenant_id`), 2 chỉ mục, RLS `ENABLE` + `FORCE` + chính sách, hàm `find_personal_access_token`. Bảng được thêm vào danh sách bảng tenant của `RowLevelSecurityTest`.
- `PersonalAccessToken::findToken` tra qua hàm (kèm kiểm tra id khớp); `Tenant` dùng `HasApiTokens`; callback hợp lệ của Sanctum: token người dùng cần user `ACTIVE`, token tích hợp cần tenant `ACTIVE` và đúng tenant của nó.
- `IdentifyTenant`: token tích hợp chỉ dùng được trong tenant của nó (tenant khác: 403 `token_tenant_mismatch` **trước khi hỏi CSDL**, cả khi tenant đó không tồn tại hay bị khóa); có thể bỏ `X-Tenant-ID`; không cần membership; ghi `last_used_at` bằng một UPDATE có điều kiện (tối đa mỗi phút) trong context của tenant.
- Middleware `human` (`RequireHumanUser`): route của người (`/me`, `/workspaces`, `/auth/*`, `/integration-tokens`) trả **403** cho token tích hợp. Alias `abilities`/`ability` của Sanctum; `ping-tenant` yêu cầu `workspace:read`.
- Module Tenant: `IssueIntegrationToken`, `ManageIntegrationTokens`, `IntegrationTokenController`, `IssueIntegrationTokenRequest`; endpoints `POST/GET /api/v1/integration-tokens`, `DELETE /api/v1/integration-tokens/{token}` (cần `X-Tenant-ID` và chủ sở hữu workspace).

## Kiểm tra theo yêu cầu của task (cục bộ, PostgreSQL 18)

Test ở `tests/Auth/IntegrationTokenTest.php` (48 test) và `tests/Schema/PersonalAccessTokenRlsTest.php` (10 test).

| Yêu cầu | Kết quả |
| :--- | :--- |
| Token gắn tenant A dùng cho tenant B trả 403 (kể cả đổi header) | Đạt: header, subdomain; cùng một câu trả lời cho workspace khác, không tồn tại, bị khóa (không lộ tenant nào có thật); header sai định dạng thì 400 |
| `abilities` giới hạn chặn đúng thao tác | Đạt: `*` và `workspace:read` qua; `employees:read` bị 403; ability "giống tên" (`workspace:read:all`, `workspace:*`) không được coi là quyền cần thiết |
| Token hết hạn hoặc thu hồi trả 401 | Đạt; secret sai, id sai cũng 401; tenant `SUSPENDED`/`EXPIRED` thì token 401 |
| Token không lộ lại sau lần tạo | Đạt: chỉ băm trong CSDL, danh sách không có secret hay băm, `Cache-Control: no-store` |
| Chỉ Owner/Admin cấp được | Đạt (Owner): thành viên thường, owner của workspace khác, người không thuộc workspace nào, owner bị đình chỉ đều 403 và không tạo được gì |
| Migration có `down()` | Đạt (`MigrationLifecycleTest`) |
| Người tạo rời hoặc bị khóa thì token vẫn chạy | Đạt (xóa mềm membership, đổi `status` thành `BLOCKED`) |
| Token tích hợp không dùng được route của người | Đạt: 8 route đều 403, không lộ dữ liệu người dùng |
| Token tích hợp chỉ đọc dữ liệu của tenant mình | Đạt (route thử đọc `departments` qua RLS thật) |
| Ghi nhận lần dùng cuối | Đạt: ghi trong tenant, không ghi lại trong vòng một phút |
| Giới hạn | Đạt: tối đa 50 token mỗi workspace (409), không ảnh hưởng workspace khác; `tenant_id` trong body bị bỏ qua |
| Validate | Đạt: 11 dạng sai (thiếu/không rõ ability, trùng, tên dài hoặc có ký tự điều khiển, số ngày 0 hay quá 730...) đều 422 và không tạo gì |
| RLS ở mức CSDL | Đạt: không context thì không thấy token tích hợp nào nhưng vẫn thấy token mobile; trong tenant A chỉ thấy token của A; không ghi, sửa, xóa, hay chuyển token sang tenant khác (42501); hàm tra token trả đúng một dòng với băm đúng, rỗng với secret thô, chuỗi rỗng hay `%`; hàm do `nexus_rls_bypass` sở hữu, `SECURITY DEFINER`, chỉ `nexus_app` chạy được; 4 kiểu token sai chủ sở hữu bị `CHECK` chặn (23514); xóa tenant xóa token, xóa người tạo chỉ làm rỗng `created_by_user_id` |
| Kiểm tra chéo: token mobile ở nhiều tenant, luồng web, `tenant`, `db`, `rls` | Đạt: toàn bộ test cũ vẫn xanh |
| Bảng "client x xác thực x tenant" | Đạt: Web (cookie), Mobile (Bearer, `X-Tenant-ID`), External (Bearer gắn tenant) đều có test |
| Hợp đồng OpenAPI | Đạt: 12 test `contract`, kể cả các mã 201/403/409/422/200/204/404/401 của 3 endpoint mới |

Tổng cục bộ: `composer lint` sạch; `pest` **472 test, 1995 assertion đạt** với cả cấu hình mặc định và cấu hình CI, 0 bỏ qua (trước đó 413); nhóm `auth` 161, `sec` 333, `tenant` 249, `contract` 12, `db` 68, `rls` 24; `composer audit` sạch; không để sót file tạm.

## Làm hỏng có chủ đích (14 phép; 12 bị bắt, 2 tương đương)

Bỏ so khớp tenant của token (3 test), bỏ so khớp subdomain (1), token tích hợp đòi membership (14), không ghi lần dùng (1), bỏ quy tắc owner khỏi Gate (1), tenant lấy từ body (1), bỏ giới hạn (1), lưu token dạng rõ (26), token chạy khi tenant bị khóa (2), tra token bỏ qua id (1), không kiểm danh sách ability (1), route của người mở cho token tích hợp (8). **Tương đương:** (a) `revoke` bỏ lọc theo tenant: RLS đã ẩn token của tenant khác nên kết quả vẫn đúng, hai lớp chồng nhau là chủ ý; (b) chấp nhận token có `tokenable_id` khác `tenant_id`: ràng buộc `CHECK` của CSDL không cho tồn tại.

## Lỗi và bài học

1. **Test dùng chung ứng dụng giữa các request làm lộ lỗi harness thứ hai:** middleware xác thực biến guard `sanctum` thành guard mặc định và nó **tồn tại qua request tiếp theo** trong một test (config thay đổi); `actingAs()` ở request sau đặt người dùng thẳng lên guard `sanctum`, bỏ qua bước Sanctum gắn token tạm, nên `abilities` báo 401 cho người thứ hai. Không phải lỗi của ứng dụng (mỗi request thật là một tiến trình mới); helper test giờ đặt lại guard mặc định về `web` trước mỗi request.
2. **Sanctum ghi `last_used_at` trước khi có tenant**: câu UPDATE của nó không tìm thấy dòng nào (RLS) nhưng thuộc tính trong bộ nhớ đã được đặt, nên nếu dựa vào thuộc tính để quyết định ghi lại thì không bao giờ ghi. Đổi sang một UPDATE có điều kiện trong context tenant, không tin thuộc tính.
3. Test kiến trúc về tệp báo nhầm một **tên phương thức** `touch()` là hàm `touch` của PHP; đổi tên phương thức thành `recordUse`.
4. Ca "ability giống tên" không tạo được qua API (không nằm trong danh sách cho phép) nên test ghi dòng trực tiếp vào CSDL; test hợp đồng và test kiểm tra `expectDocumented` được nới để `details` là khóa tùy chọn của lỗi 422.

## Điều chưa kiểm chứng

- Chưa có khái niệm Admin (chỉ Owner) cho tới P1-10; Gate là điểm duy nhất cần đổi.
- Mới có `workspace:read` ở một route (thăm dò) để kiểm tra abilities; `departments:read` và `employees:read` chưa gắn với route thật nào (chưa có module nghiệp vụ), sẽ gắn ở P1-11 và các phase sau.
- Chưa có giới hạn tần suất riêng cho token tích hợp (theo token hay theo tenant); nên làm trước khi mở ra bên ngoài.
- Chưa job dọn token tích hợp hết hạn (chỉ lọc khi dùng).
- Ghi `last_used_at` thêm một UPDATE mỗi phút mỗi token; chưa đo.
