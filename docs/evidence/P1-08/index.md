# Bằng chứng P1-08 - Xác thực Mobile và danh sách workspace

Trạng thái: **Xong** (CI xanh ở 1e80f51: 413 test, 1706 assertion, đúng bằng số test cục bộ; độ phủ `app/Shared` 97,6%; `BearerTokenTest`, `WorkspacesTest`, `ApiContractTest` đều chạy; `composer audit` sạch).

## Quyết định đã chốt với user

- **Chưa thêm `tenant_id` vào `personal_access_tokens` ở task này, để P1-09.** Lý do: `RowLevelSecurityTest` quét mọi bảng có cột `tenant_id` và so với danh sách bảng tenant; thêm cột sớm sẽ buộc bật RLS cho bảng, trong khi token mobile thuộc về *người* (`tenant_id` rỗng) và Sanctum phải đọc được nó trước khi có tenant nào được chọn.
- Token mobile hết hạn sau **30 ngày** (`SANCTUM_EXPIRATION`, phút), không có refresh token.
- Khoá của bảng token là **UUID** (như mọi bảng), nên dùng model `PersonalAccessToken` riêng của module Identity (`HasUuids`) và bí danh `user` trong `tokenable_type` (`Relation::morphMap`), không lưu tên lớp.

## Thay đổi

- Migration `2026_10_31_000001_create_personal_access_tokens_table` (có `down()`), đồng bộ vào `docs/database/schema_core_identity.sql`. Không có khóa ngoại vì `tokenable` là đa hình; không có `tenant_id`.
- Identity: `IssueMobileToken` (dùng lại `AuthenticateUser`: giới hạn tần suất, trả lời giống nhau cho sai email/mật khẩu, chặn tài khoản khóa), `ManageTokens` (liệt kê/thu hồi, chỉ token của chính người dùng), `TokenController`, `IssueTokenRequest`, `TokenResource`, `IssuedToken`; `POST /api/v1/auth/logout` thu hồi token đang dùng nếu là Bearer.
- Callback `Sanctum::authenticateAccessTokensUsing`: token của user không `ACTIVE` bị từ chối ngay (token tới user qua quan hệ, không đi qua `ActiveEloquentUserProvider`).
- Tenant: `GET /api/v1/workspaces` (`WorkspaceQuery` gọi `list_user_tenants`).
- Endpoints: `POST /api/v1/auth/tokens`, `GET /api/v1/auth/tokens`, `DELETE /api/v1/auth/tokens/{token}`, `GET /api/v1/workspaces`; đã có docblock cho OpenAPI.

## Kiểm tra theo yêu cầu của task (cục bộ, PostgreSQL 18)

Test ở `tests/Auth/BearerTokenTest.php` (33 test) và `tests/Auth/WorkspacesTest.php` (8 test), qua HTTP thật.

| Yêu cầu | Kết quả |
| :--- | :--- |
| Cấp token có hạn, tên thiết bị; chỉ hiện một lần | Đạt: dạng `id\|secret`, chỉ lưu băm SHA-256 của secret, `Cache-Control: no-store`, hạn 29-31 ngày; danh sách không bao giờ chứa secret hay băm |
| Một token dùng được ở hai tenant bằng cách đổi `X-Tenant-ID` | Đạt |
| Gỡ user khỏi một tenant thì request kế tiếp cùng token trả 403 ở tenant đó, tenant còn lại vẫn dùng được | Đạt (xóa mềm membership giữa hai request) |
| Token hết hạn hoặc thu hồi trả 401 | Đạt: hết hạn theo `expires_at`, và token không có `expires_at` nhưng quá 30 ngày tuổi; thu hồi có hiệu lực ngay |
| Token dùng `X-Tenant-ID` của tenant không thuộc về trả 403; không có header trả 400 | Đạt |
| Danh sách workspace không lộ tenant khác | Đạt: chỉ membership của chính user; loại membership bị đình chỉ hoặc đã xóa; vẫn hiện lời mời (`INVITED`) và workspace bị khóa kèm trạng thái để client không cho chọn; header `X-Tenant-ID` bị bỏ qua; chưa đăng nhập thì 401 |
| Đăng nhập thiết bị: sai mật khẩu/email lạ cùng một câu trả lời; tài khoản khóa; giới hạn tần suất | Đạt, cùng cơ chế với đăng nhập web (429 kèm `Retry-After`) |
| Thiết bị | Đạt: đăng nhập lại trên cùng thiết bị thay token cũ; tối đa 20 thiết bị mỗi tài khoản (409 `token_limit_reached`), token hết hạn không tính |
| Thu hồi | Đạt: thu hồi thiết bị khác, token còn lại vẫn dùng; token của người khác trả 404 (không phân biệt với không tồn tại) và vẫn hoạt động; id không phải UUID trả 404; đăng xuất bằng Bearer thu hồi đúng token đó |
| Tài khoản bị khóa giữa chừng | Đạt: token dừng ngay (401) ở `/me`, `ping-tenant`, `workspaces` |
| Kiểm tra chéo: luồng web (P1-07) vẫn xanh | Đạt (toàn bộ nhóm `auth`) |
| Kiểm tra chéo: `rls`, `db` vẫn xanh với bảng mới | Đạt: schema khớp file SQL tham chiếu, `rls` 19, `db` 58 |
| Hợp đồng OpenAPI khớp | Đạt: 11 test `contract`, kể cả các mã 201/403/409/422/429/200/401/204/404 của endpoint mới |

Tổng cục bộ: `composer lint` sạch; `pest` **413 test, 1706 assertion đạt** với cả cấu hình mặc định và cấu hình CI, 0 bỏ qua (trước đó 370); nhóm `auth` 112, `sec` 278, `tenant` 201, `contract` 11; `composer audit` sạch.

## Làm hỏng có chủ đích (13 phép, 13 bị bắt)

Token của user bị khóa vẫn chạy (2 test), thu hồi bỏ qua chủ sở hữu (1), liệt kê bỏ qua chủ sở hữu (1), liệt kê gồm token hết hạn (1), không thay token cùng thiết bị (2), bỏ giới hạn thiết bị (1), token hết hạn tính vào giới hạn (1), token không tự hết hạn (1), đăng xuất không thu hồi (1), `tokenable_type` là tên lớp (1), bỏ hạn tổng (19), lộ secret trong danh sách (1), bỏ `no-store` (1).

## Lỗi và bài học

1. **Sanctum chấp nhận chuỗi secret không kèm id** (hỗ trợ dạng token cũ: tra theo băm). Test ban đầu mong 401 cho trường hợp này là sai: secret *chính là* thông tin xác thực, id chỉ để tra nhanh. Không phải lỗ hổng; đã bỏ ca đó khỏi test.
2. Khóa tài liệu OpenAPI của đường dẫn có tham số (`/auth/tokens/{token}`) có thêm khóa `parameters` không phải thao tác; helper của test đã lọc chỉ các phương thức HTTP.
3. PHPStan không thấy thuộc tính của model token Sanctum (`name`, `expires_at`): chuyển sang trả một DTO (`IssuedToken`) từ use case và khai báo `@property` trên model của dự án.

## Điều chưa kiểm chứng

- `tokenable_type` lưu bí danh `user`; token không có khóa ngoại tới `users`, nên nếu sau này có xóa user thật (hiện chỉ đổi `status`) phải xóa token cùng lúc.
- `last_used_at` được cập nhật ở mỗi request dùng token (một lần ghi); chưa đo, xem lại ở Gate nếu cần.
- Chưa có chỉ mục theo `last_used_at` hay job dọn token hết hạn (token hết hạn bị xóa khi chính user đăng nhập thiết bị mới); cân nhắc job dọn định kỳ bằng `TenantRunner`-tương-đương cho dữ liệu nền tảng.
- Chưa thử trên thiết bị mobile thật (không có ứng dụng).
