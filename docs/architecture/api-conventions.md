# Nexus Workspace - Quy ước API

Áp dụng cho mọi endpoint của `backend/`. Chốt ở task P1-01; phần mã hỗ trợ phân trang và whitelist viết ở P1-10 (endpoint danh sách đầu tiên). Liên quan: [performance-guidelines.md](performance-guidelines.md), [tenant-isolation.md](../security/tenant-isolation.md), [security-policy.md](../security/security-policy.md).

## 1. Cơ bản

- Tiền tố `/api/v1`. Route của mỗi module nằm ở `app/Modules/<Module>/Presentation/Http/routes.php` và được nạp tự động dưới tiền tố này.
- Mọi phản hồi là JSON (kể cả lỗi và 404 của route lạ).
- Mỗi phản hồi của nhóm `api` có header `X-Request-ID` (id do client gửi chỉ được giữ nếu 8-64 ký tự `A-Za-z0-9._-`, nếu không thì sinh UUID); id này và `tenant_id` nằm trong mọi dòng log của request.
- Tenant: header `X-Tenant-ID` hoặc subdomain của `BASE_DOMAIN` (một nhãn duy nhất trước tên miền gốc; header sai định dạng không rơi về subdomain), chỉ là **yêu cầu chọn workspace**; quyền luôn kiểm tra lại mỗi request. Không nhận `tenant_id` từ body hay query.
- Dữ liệu trả về **có cấu trúc** (xem [shared-foundation.md](shared-foundation.md) mục 5): thời điểm ở UTC ISO 8601, tiền là số nguyên đơn vị nhỏ nhất kèm mã tiền tệ. Chỉ trả dữ liệu qua API Resource, không trả thẳng Model.

- Xác thực web: cookie phiên của Sanctum. SPA gọi `GET /sanctum/csrf-cookie`, rồi `POST /api/v1/auth/login` (`email`, `password`) với header `X-XSRF-TOKEN` lấy từ cookie `XSRF-TOKEN`; `POST /api/v1/auth/logout`; `GET /api/v1/me`; `GET /api/v1/me/permissions` (cần `X-Tenant-ID`, mọi thành viên `ACTIVE`, không cần permission) trả `{ "data": { "permissions": { "role.view": "TENANT" }, "is_owner": false } }` để client ẩn hiện nút và menu (không cấp quyền, mỗi endpoint vẫn kiểm lại; `permissions` luôn là đối tượng). Đăng nhập cookie chỉ dành cho origin nằm trong `SANCTUM_STATEFUL_DOMAINS`; client khác nhận 403 `stateful_origin_required` (dùng token, P1-08). Mọi lỗi đăng nhập sai (email không tồn tại hoặc sai mật khẩu) trả cùng 422 `invalid_credentials`; tài khoản bị khóa trả 403 `account_disabled` chỉ sau khi đúng mật khẩu; quá giới hạn trả 429 kèm `Retry-After`; thiếu hoặc sai CSRF trả 419.

- Quên và đặt lại mật khẩu (không cần đăng nhập): `POST /api/v1/auth/forgot-password` (`email`) luôn trả 202 dù email có tài khoản hay không (mail gửi sau phản hồi, link `FRONTEND_URL/reset-password?token=...&email=...` có hạn 30 phút); `POST /api/v1/auth/reset-password` (`email`, `token`, `password` tối thiểu 12 ký tự, `password_confirmation`) trả 204; mọi trường hợp token sai trả cùng 422 `invalid_reset_token`; token dùng một lần; đổi mật khẩu hủy các phiên khác.

- Xác thực mobile (token Bearer): `POST /api/v1/auth/tokens` (`email`, `password`, `device_name`) trả 201 kèm `token` (chỉ hiện đúng một lần, dạng `id|secret`), hết hạn sau 30 ngày; gửi `Authorization: Bearer <token>` và chọn workspace bằng `X-Tenant-ID` ở mỗi request. `GET /api/v1/auth/tokens` liệt kê thiết bị của mình (không có secret), `DELETE /api/v1/auth/tokens/{token}` thu hồi (token của người khác trả 404), `POST /api/v1/auth/logout` thu hồi token đang dùng. Một thiết bị một token (đăng nhập lại thay token cũ); tối đa 20 thiết bị mỗi tài khoản (409 `token_limit_reached`). `GET /api/v1/workspaces` liệt kê workspace của người dùng (cookie hoặc Bearer, không cần `X-Tenant-ID`); `id` của workspace là giá trị cho `X-Tenant-ID`.

- Token tích hợp (hệ thống ngoài, External API): chủ workspace tạo bằng `POST /api/v1/integration-tokens` (cần `X-Tenant-ID`, `name`, `abilities` lấy từ danh sách cố định `*`, `workspace:read`, `departments:read`, `employees:read`, `expires_in_days` tùy chọn, mặc định 365, tối đa 730) và nhận `token` đúng một lần; `GET` liệt kê, `DELETE /api/v1/integration-tokens/{token}` thu hồi. Token thuộc về workspace (không phụ thuộc người tạo), chỉ dùng được trong workspace đó (`X-Tenant-ID` có thể bỏ; tenant khác trả 403 `token_tenant_mismatch`), chỉ làm được việc nằm trong `abilities` của nó (thiếu thì 403), và **không** dùng được các route của người (`/me`, `/workspaces`, `/auth/*`, `/integration-tokens`: 403). Tối đa 50 token mỗi workspace (409 `integration_token_limit_reached`).

## 2. Định dạng lỗi thống nhất

```json
{ "error": { "code": "validation_failed", "message": "The given data was invalid.", "details": { "fields": { "email": ["Required."] } } } }
```

`code` là chuỗi `snake_case` ổn định để frontend dựa vào (không dựa vào `message`). `details` chỉ có khi cần.

| HTTP | `code` | Khi nào |
| :-: | :--- | :--- |
| 422 | `validation_failed` | Dữ liệu không hợp lệ; `details.fields` liệt kê từng trường |
| 400 | `tenant_not_identified` | Thiếu, sai định dạng, không tồn tại hoặc không `ACTIVE` ở `X-Tenant-ID`/subdomain (một câu trả lời cho mọi trường hợp, không lộ tenant nào tồn tại) |
| 401 | `unauthenticated` | Chưa đăng nhập hoặc token hết hạn |
| 403 | `not_a_member` | Đã đăng nhập nhưng không phải thành viên `ACTIVE` của tenant được yêu cầu |
| 403 | `forbidden` | Có tenant nhưng thiếu permission hoặc ngoài data scope |
| 404 | `not_found` | Không có resource, **hoặc resource của tenant khác** (không lộ sự tồn tại) |
| 405 | `method_not_allowed` | Sai phương thức HTTP |
| 429 | `too_many_requests` | Vượt giới hạn tần suất |
| 409 / 422 / 403 | mã nghiệp vụ riêng, ví dụ `seat_limit_reached` | Vi phạm quy tắc nghiệp vụ, xem mục 3 |
| 500 | `server_error` | Lỗi không lường trước; ngoài chế độ debug không lộ thông điệp nội bộ |

Triển khai: `App\Shared\Exceptions\ApiErrorRenderer` (đăng ký ở `bootstrap/app.php`). Test: `tests/Feature/ApiErrorFormatTest.php`.

## 3. Lỗi nghiệp vụ

Quy tắc nghiệp vụ bị vi phạm thì UseCase ném `App\Shared\Exceptions\BusinessException` với mã lỗi riêng:

```php
throw new BusinessException('seat_limit_reached', 'No seats left.', 409, ['limit' => 10]);
```

Chỉ cho phép 3 mã HTTP: **422** (quy tắc không thỏa), **409** (xung đột với trạng thái hiện tại), **403** (không được phép theo nghiệp vụ). Ném trong UseCase, không ném trong Controller. Phân biệt với validation request (kiểu, độ dài, bắt buộc) nằm ở FormRequest.

Mã lỗi nghiệp vụ mới được ghi vào OpenAPI của endpoint tương ứng.

## 4. Danh sách và phân trang

```json
{ "data": [], "meta": { "current_page": 1, "per_page": 20, "total": 150 } }
```

- `per_page` mặc định 20, **tối đa 100** (vượt thì cắt về 100).
- Danh sách tăng liên tục (activity, thông báo, audit) ưu tiên cursor pagination; khi không cần tổng thì dùng `simplePaginate`/cursor để tránh `COUNT()` đắt. Cursor dùng `ListQuery::paginateByCursor`: mới nhất trước, `?cursor=` lấy từ `meta.next_cursor` (null là hết), `meta` chỉ có `per_page` và `next_cursor`; cursor sai, `sort` và `page` trả 422.
- Lọc và sắp xếp: `?filter[status]=ACTIVE&sort=-created_at`. Mỗi tài nguyên khai báo **whitelist** cột được lọc/sắp xếp; cột ngoài whitelist trả **422** `validation_failed` (không âm thầm bỏ qua).
- Tìm theo một phần chữ: tham số riêng `?search=binh` (tối đa 100 ký tự, không phân biệt hoa thường; `%` và `_` là chữ thường, không phải ký tự đại diện), không dùng `filter[...]` vì `filter` chỉ là so sánh bằng. Tài nguyên nào hỗ trợ thì ghi trong tài liệu của endpoint; kết hợp được với `filter` và `sort`.

## 5. Tài liệu OpenAPI

- Công cụ: Scribe (`knuckleswtf/scribe`). Cấu hình `backend/config/scribe.php`: route `api/v1/*`, xuất tĩnh vào `backend/public/docs/` (không commit, là sản phẩm build).
- Sinh: `php artisan scribe:generate`; đặc tả ở `public/docs/openapi.yaml`.
- Từ P1-07, test hợp đồng (thẻ `contract`) đối chiếu phản hồi với đặc tả này; frontend dùng chung đặc tả để không lệch.
