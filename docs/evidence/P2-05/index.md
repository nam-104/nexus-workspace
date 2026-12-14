# Bằng chứng P2-05 · Mời và chấp nhận thành viên

Trạng thái: **Xong local, chờ CI Backend qua `composer audit` (14/12/2026).** Đã fast-forward merge vào `main` ở `bb9f1b9`. CI `main` run **`49249264105`**: `Frontend e2e (real backend)` **xanh** (9m26s), nhưng job `Backend` dừng sớm ở bước `composer audit --locked` do 39 advisory bảo mật mới công bố trong giai đoạn 02–14/12/2026 trên 7 gói (`laravel/framework`, `predis/predis`, `nesbot/carbon`, `guzzlehttp/guzzle`, `league/commonmark`, `laravel/pint`, `colinodell/json5`). Nhánh `feature/p2-05-invitations` (tách từ `main` `e02e01c`) gồm 5 bước: 5.1 `ed0b9ae` (bảng `invitations`, `invitation_roles`, hàm `find_invitation_by_token`, `users.password_set_at`, `Shared\Security\Token`), 5.2 `27b3a78` (API quản lý lời mời: mời, liệt kê, gửi lại, thu hồi; `RoleAssignmentGuard`), 5.3 `8d2af5f` (API công khai `inspect` và `accept`, kiểm lại quyền gán role lúc chấp nhận), 5.4 `684942f` (`SendInvitationMail` qua queue có mã hoá payload và giới hạn tốc độ hai tầng), và 5.5 `bb9f1b9` (kiểm thử hợp đồng OpenAPI, kịch bản tấn công, ma trận RBAC, tài liệu và bằng chứng).

## Làm gì

- **CSDL & hàm tra cứu công khai** (`2026_12_03_000001_create_invitations_tables.php`, khớp `docs/database/schema_core_identity.sql`):
  - `users.password_set_at TIMESTAMPTZ NULL`: phân biệt tài khoản đã tự chọn mật khẩu với tài khoản tạo sẵn cho lời mời (`UserDirectory::register` để `NULL`, `ResetPassword` và factory đặt `now()`). Backfill `= created_at` cho mọi tài khoản có sẵn (hướng an toàn: không bao giờ để ghi đè mật khẩu thật).
  - `invitations`: `tenant_id NOT NULL`, `UNIQUE (tenant_id, id)`, composite FK tới `tenant_users`, `token_hash` duy nhất và có CHECK định dạng SHA-256 hex 64 ký tự, `email` bắt buộc chữ thường, CHECK không vừa `accepted_at` vừa `revoked_at`, partial unique `uq_invitations_open` (`(tenant_id, tenant_user_id) WHERE accepted_at IS NULL AND revoked_at IS NULL`), RLS `FORCE`.
  - `invitation_roles`: lưu các role dự kiến gán lúc mời (composite FK tới `invitations` và `roles` với `ON DELETE CASCADE`, RLS `FORCE`). Không tạo `user_roles` khi mời nên thu hồi hoặc hết hạn không để sót quyền và không chặn xoá role.
  - Hàm `find_invitation_by_token(p_hash VARCHAR)` (`SECURITY DEFINER`, chủ sở hữu `nexus_rls_bypass`, `SET search_path = public, pg_temp`, chỉ cấp `EXECUTE` cho `nexus_app`): chỉ nhận SHA-256 hex 64 ký tự và chỉ trả 5 cột (`id`, `tenant_id`, `expires_at`, `accepted_at`, `revoked_at`) để xác định workspace trước khi chạy dưới RLS.
- **Thành phần `Shared` mới**:
  - `App\Shared\Security\Token`: sinh token ngẫu nhiên 32 byte (`random_bytes(32)` → 64 ký tự hex), `hash()` (SHA-256), `isWellFormed()` (neo `\z`), `equals()` (`hash_equals`).
  - `App\Shared\Contracts\RoleAssignmentGuard` (Authorization cài qua `GuardedRoleAssignments`): kiểm tra danh sách role thuộc workspace, kiểm luật `RoleChangeGuard::assertMayAssign` lúc mời, và cấp role lúc chấp nhận (`giveInvited`).
- **API quản lý lời mời** (module Tenant, yêu cầu người dùng thật và quyền `member.invite`):
  - `GET /api/v1/invitations`: lọc `filter[status]` (`open`, `expired`, `accepted`, `revoked`), sắp theo `created_at`, `expires_at`, `email` (mặc định `-created_at`), phân trang qua `ListQuery`.
  - `POST /api/v1/invitations` (`email`, `full_name`, `role_ids` tuỳ chọn): chuẩn hoá email qua `EmailNormalizer`; nếu chưa có tài khoản thì tạo với `password_set_at = NULL`, nếu đã có thì bỏ qua `full_name` nhưng trả phản hồi giống hệt nhau (chống dò tài khoản); tạo `TenantUser` `INVITED`; nếu có `role_ids` thì đòi thêm `role.assign` và kiểm `RoleChangeGuard`. Hạn mức `INVITATION_MAX_OPEN` (100) chỉ đếm lời mời còn hạn (`expires_at > now()`); mời lại người có lời mời đã hết hạn sẽ thu hồi bản cũ (`invitation.replaced`) và tạo bản mới dưới cùng khoá cố vấn `pg_advisory_xact_lock` theo workspace.
  - `POST /api/v1/invitations/{invitation}/resend`: sinh token mới và hạn mới (7 ngày mặc định), vô hiệu link cũ; nếu lời mời trước đó đã hết hạn thì kiểm lại hạn mức 100 lời mời mở.
  - `DELETE /api/v1/invitations/{invitation}`: thu hồi lời mời mở hoặc đã hết hạn và xoá mềm `TenantUser` đang `INVITED`.
- **API công khai xem & chấp nhận lời mời** (không cần đăng nhập, không cần `X-Tenant-ID`, giới hạn 30 lần/phút/IP qua `InvitationThrottle` với khoá băm IP):
  - `POST /api/v1/invitations/inspect` (`token`): chỉ trả `{needs_password, expires_at}`, không lộ tên workspace hay email.
  - `POST /api/v1/invitations/accept` (`token`, kèm `password` + `password_confirmation` khi `needs_password = true`): đọc lại lời mời bằng `SELECT ... FOR UPDATE` dưới RLS của tenant; mọi token sai/hết hạn/đã dùng/đã thu hồi trả cùng một `404 not_found`; đặt mật khẩu lần đầu nguyên tử bằng `UPDATE users ... WHERE password_set_at IS NULL` (`422 invitation_password_not_needed` nếu tài khoản đã có mật khẩu mà vẫn gửi `password`); nếu đang đăng nhập tài khoản khác thì chặn `422 invitation_wrong_account`, nếu dùng token tích hợp thì chặn `403`; chuyển `INVITED` → `ACTIVE`, chạy lại `RoleAssignmentGuard::giveInvited` với tư cách `invited_by` (role nào người mời không còn quyền gán sẽ bị bỏ qua và ghi audit `invitation.roles_skipped`); chỉ trả `{tenant_id, name, slug}` sau khi chấp nhận và không tự đăng nhập.
- **Mail nền & giới hạn tốc độ gửi** (`SendInvitationMail`, `InvitationSendThrottle`):
  - `SendInvitationMail` triển khai `TenantScopedJob`, `ShouldQueue`, `ShouldBeEncrypted`, tham số `$token` gắn `#[SensitiveParameter]`, chạy sau khi transaction commit (`DB::afterCommit` + `afterCommit()`). Worker đọc lại lời mời dưới ngữ cảnh tenant do queue hook khôi phục và chỉ gửi nếu lời mời còn `open` và `token_hash` khớp; link mail chỉ mang `?token=...`.
  - `InvitationSendThrottle` chạy ở controller (sau khi đã xác thực, kiểm membership và kiểm `member.invite` nên không đếm request 401/403), dùng khoá mang tiền tố tenant `t:{tenant_id}:invitation:...`: tối đa 20 lần/phút mỗi người trong mỗi workspace cho `invite` + `resend`, và tối đa 3 lần/60 phút cho mỗi lời mời khi `resend`.

## Điều lệch hoặc giới hạn cần nhớ

- **Backfill `users.password_set_at = created_at`**: không thể phân biệt mật khẩu ngẫu nhiên của owner được mời trước đây với mật khẩu thật nên chọn hướng an toàn (không bao giờ cho phép ghi đè mật khẩu thật qua luồng accept; owner cũ chưa đặt mật khẩu vẫn dùng luồng quên mật khẩu như trước).
- **Chưa refactor `PasswordResetTokens` sang `Shared\Security\Token`** để tránh chạm vào luồng đặt lại mật khẩu đã ổn định từ Phase 1.
- **Tự liên kết `Employee` khi khớp email lúc chấp nhận lời mời** ("nếu chọn") thuộc phạm vi P2-06; **giao diện mời và chấp nhận** thuộc P2-11.
- **Mã lỗi 404 công khai**: dùng mã chuẩn `not_found` của hệ thống (không tách `invitation_not_found`) để đồng nhất với `ApiErrorRenderer` và `BusinessException`.
- **Các lớp phòng thủ dư đã ghi nhận khi làm hỏng có chủ đích**:
  - `REVOKE ALL ON FUNCTION find_invitation_by_token FROM PUBLIC` trong migration là tường minh: CSDL đã tắt default privileges cho `PUBLIC` từ P1-02 nên bỏ dòng `REVOKE` thì ACL vẫn không mở cho `PUBLIC`.
  - `Token::isWellFormed()` trong `AcceptInvitation` trước khi gọi hàm CSDL là phòng thủ sớm: hàm `find_invitation_by_token` tự kiểm định dạng SHA-256 64 ký tự hex nên bỏ kiểm ở PHP vẫn trả cùng `404`.
  - Bỏ riêng một lớp `afterCommit` (`DB::afterCommit` ở use case hoặc `$this->afterCommit()` trên job) không làm rò mail khi rollback vì lớp còn lại vẫn giữ (và kết nối Redis mặc định cũng bật `after_commit`; test rollback tắt cờ của kết nối để kiểm thực chất hai lớp của ứng dụng).

## Kiểm danh sách bắt buộc (mục 6 `00-nguyen-tac-va-kiem-thu.md`)

- **`Shared/` mới**: `Shared\Security\Token` có 18 unit test thuần (`TokenTest`), dùng `random_bytes` và `hash_equals` chuẩn của PHP; `RoleAssignmentGuard` là contract giao tiếp Tenant → Authorization; Deptrac & arch test 0 vi phạm; đã cập nhật `shared-foundation.md`.
- **Bảng mới có `tenant_id`** (`invitations`, `invitation_roles`): có `tenant_id NOT NULL`, composite FK trong cùng tenant, RLS bật + `FORCE`, model dùng `BelongsToTenant`, partial unique cho lời mời mở, index bắt đầu bằng `tenant_id`, migration có `down()` xoá bảng/cột/hàm sạch, khớp `schema_core_identity.sql`, cột `invitations.token_hash` đã ghi vào bảng phân loại dữ liệu ở `security-policy.md`.
- **Endpoint mới**: 2 route có `{invitation}` có mặt trong `CrossTenantRouteSweepTest` (trả 404 chéo tenant); không nhận `tenant_id` hay trường hệ thống từ client (`AttackScenariosTest` kiểm); lọc và sắp xếp của `GET /invitations` qua whitelist (`ListQuery`), `per_page` tối đa 100; kiểm `member.invite` (+ `role.assign`), chặn integration token (403); có đầy đủ docblock OpenAPI và ca kiểm trong `ApiContractTest` (gồm cả `429` và so trường từng dòng `itemFields`).
- **Tác vụ nền mới** (`SendInvitationMail`): triển khai `TenantScopedJob` + `ShouldBeEncrypted`, từ chối dispatch ngoài tenant context, khôi phục và dọn sạch context sau khi chạy trên worker dùng lại tiến trình, idempotent khi lời mời đã đóng hoặc đã đổi token.

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Unit/Security/TokenTest.php` (mới) | `Shared\Security\Token`: độ dài, entropy từng vị trí byte trên 3.000 mẫu, SHA-256, `isWellFormed` (kể cả newline cuối chuỗi), `equals` | 18 |
| `tests/Schema/InvitationSchemaTest.php` (mới) | Ràng buộc bảng `invitations` & `invitation_roles`, composite FK chéo tenant, partial unique lời mời mở, CHECK hash/email/trạng thái, RLS `FORCE`, hàm `find_invitation_by_token` | 14 |
| `tests/Auth/PasswordSetAtTest.php` (mới) | `users.password_set_at` qua `register`, `ResetPassword`, `chooseInitialPassword` nguyên tử không ghi đè mật khẩu đã chọn | 6 |
| `tests/Auth/InvitationApiTest.php` (mới) | Mời (tài khoản mới/đã có, không lộ sự tồn tại tài khoản, chuẩn hoá email, lời mời hết hạn được thay thế), liệt kê/lọc/sắp/phân trang, gửi lại, thu hồi, hạn mức 100 lời mời còn hạn, quyền `member.invite` + `role.assign` + `RoleChangeGuard`, audit | 39 |
| `tests/Auth/InvitationConcurrencyTest.php` (mới) | Khoá cố vấn theo workspace giữ đúng hạn mức và trạng thái khi gửi đồng thời | 2 |
| `tests/Auth/InvitationAcceptTest.php` (mới) | `inspect` và `accept`: 11 loại token không hợp lệ trả cùng 404, đặt mật khẩu lần đầu và đua `FOR UPDATE`, chặn gửi thừa/thiếu mật khẩu, chặn đăng nhập nhầm tài khoản và token tích hợp, throttle theo IP, kiểm lại role lúc chấp nhận khi người mời bị đình chỉ/rời workspace/mất quyền hoặc role phình quyền (`invitation.roles_skipped`) | 38 |
| `tests/Auth/InvitationMailTest.php` (mới) | Mail chứa đúng link chỉ có token, gửi lại vô hiệu link cũ, `SendInvitationMail` (`TenantScopedJob`, `ShouldBeEncrypted`, `afterCommit`), payload/log không lộ token kể cả khi SMTP lỗi, worker chạy nhiều workspace không lẫn context, rollback không đẩy job, giới hạn tốc độ 20/phút/người và 3 lần/60 phút/lời mời (không đếm 401/403) | 18 |
| `tests/Schema/RowLevelSecurityTest.php`, `MigrationLifecycleTest.php` | Thêm `invitations`, `invitation_roles` vào kiểm RLS và vòng đời `migrate:fresh` / rollback | (cập nhật) |
| `tests/Auth/CrossTenantRouteSweepTest.php` | Quét chéo tenant cho `POST /invitations/{invitation}/resend` và `DELETE /invitations/{invitation}` (trả 404, không đổi dữ liệu) | +2 |
| `tests/Auth/AttackScenariosTest.php` | SQL injection trên trường lời mời, forged `X-Tenant-ID`, gọi trực tiếp `find_invitation_by_token`, gán role của workspace khác, mass assignment khi tạo và khi chấp nhận lời mời | +8 |
| `tests/Auth/RbacMatrixTest.php` | Ma trận quyền trên 4 endpoint quản lý lời mời (`member.invite`, `member.invite` + `role.assign` khi có `role_ids`, từ chối integration token 403 và anonymous 401) | +1 |
| `tests/Contract/ApiContractTest.php` | Trường bắt buộc của `inspect`/`accept` và đối chiếu toàn bộ 6 endpoint lời mời (mọi mã trạng thái 200/201/204/401/403/404/409/422/429 và trường từng dòng danh sách) với OpenAPI | +3 |

**Kết quả:** backend `vendor/bin/pest` **1621/1621 test đạt, 8283 assertion** (554 s); Pint (`--test`), PHPStan (level 8, 0 lỗi), Deptrac (0 vi phạm) đều sạch. Khi viết `ApiContractTest` ở bước 5.5 đã phát hiện và bổ sung tài liệu `@response 422` cho tham số `sort` còn thiếu trên `GET /api/v1/invitations`, đồng thời đổi tiền tố khoá `InvitationSendThrottle` sang `t:{tenant_id}:invitation:...` theo chuẩn `AGENTS.md`.

### Làm hỏng có chủ đích (mỗi lần phải đỏ, rồi khôi phục)

- **Bước 5.1 (16 phép, 15 bị bắt):** bỏ RLS `FORCE`, composite FK, partial unique, CHECK `token_hash`/email/trạng thái, giảm nguồn ngẫu nhiên `Token` xuống 16 byte, đổi chủ hàm `SECURITY DEFINER`, bỏ `password_set_at IS NULL`... đều đỏ; riêng bỏ `REVOKE ... FROM PUBLIC` là phòng thủ dư do default privileges của CSDL đã chặn sẵn.
- **Bước 5.2 (23 phép, 23 bị bắt):** bỏ kiểm `member.invite`, bỏ kiểm `role.assign` khi có `role_ids`, bỏ `RoleChangeGuard`, bỏ khoá cố vấn workspace, đếm cả lời mời hết hạn vào hạn mức, bỏ chuẩn hoá email ở use case, bỏ thu hồi lời mời hết hạn khi mời lại, trả `token_hash` ra response... đều đỏ.
- **Bước 5.3 (24 phép, 22 bị bắt):** bỏ `FOR UPDATE`, cho ghi đè mật khẩu khi `password_set_at IS NOT NULL`, lộ tên workspace ở `inspect`, bỏ kiểm tài khoản đang đăng nhập khác người được mời, cho phép integration token chấp nhận, bỏ kiểm lại quyền gán role lúc chấp nhận, bỏ throttle IP... đều đỏ; 2 phép còn lại là phòng thủ dư (`Token::isWellFormed` trước hàm DB và nhánh đua mật khẩu song song sau `FOR UPDATE`).
- **Bước 5.4 (12 phép, 12 bị bắt):** bỏ `ShouldBeEncrypted`, bỏ kiểm trạng thái `open` hoặc `token_hash` trong worker, bỏ cả hai lớp `afterCommit`, bỏ giới hạn 20/phút/người hoặc 3 lần/60 phút/lời mời, đếm cả request chưa qua phân quyền... đều đỏ.
- **Bước 5.5 (4 phép trên bộ kiểm hợp đồng/bảo mật mới, 4 bị bắt):**
  - Bỏ `@response 422` của `sort` ở `InvitationController::index` → `ApiContractTest` đỏ.
  - Bỏ trường `role_ids` khỏi `InvitationResource` → `ApiContractTest` (`itemFields`) đỏ.
  - Đổi middleware nhóm `/invitations` từ `permission:member.invite` sang `permission:member.view` → `RbacMatrixTest` đỏ (13 ô lệch).
  - Bỏ kiểm `unknownIds` cho `role_ids` ở `ManageInvitations::invite` → composite FK CSDL chặn ghi chéo tenant và `AttackScenariosTest` đỏ.

## Việc còn lại

- Nâng bản vá Composer cho 7 gói có advisory mới để job `Backend` trên CI xanh, sau đó đổi trạng thái P2-05 từ `Xong local, chờ CI` sang `Xong`.
- Tự liên kết `User` – `Employee` khi khớp email (nếu chọn): P2-06.
- Màn hình quản lý lời mời và trang chấp nhận lời mời: P2-11.
