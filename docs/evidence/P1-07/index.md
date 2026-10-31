# Bằng chứng P1-07 - Xác thực Web (Sanctum SPA)

Trạng thái: **đang làm**. Xong cục bộ, chờ CI: 07.1 (nền: Sanctum, Argon2id, header bảo mật, CORS), 07.2 (đăng nhập, đăng xuất, `/me`, giới hạn tần suất, chặn tài khoản). Chưa làm: 07.3 (quên và đặt lại mật khẩu), OpenAPI.

## Quyết định đã chốt với user

- **Một origin cho SPA, cookie không chia sẻ giữa các subdomain** (`SESSION_DOMAIN=null`, không `.nexus.vn`); tenant chọn bằng header `X-Tenant-ID` mỗi request (đăng nhập là toàn cục).
- Dev: SPA `http://localhost:5173` hoặc `http://app.nexus.local:5173`, API `:8000`. Prod dự kiến: SPA `app.nexus.vn`, API `api.nexus.vn` (cùng site nên cookie `SameSite=Lax` dùng được). Mọi giá trị qua biến môi trường: `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS` (liệt kê từng host, không wildcard), `CORS_ALLOWED_ORIGINS`, `SESSION_DOMAIN`, `SESSION_SECURE_COOKIE`.
- Chưa tạo bảng `personal_access_tokens` (Sanctum v4 chỉ *cho phép xuất bản* migration, không tự nạp): để P1-08/P1-09, nơi thêm cột `tenant_id`.
- Session lưu ở Redis (`SESSION_DRIVER=redis` trong `.env.example`); test dùng driver `array` của PHPUnit.

## P1-07.1 - Nền (cục bộ; chờ CI)

| Hạng mục | Kết quả | Test |
| :--- | :--- | :--- |
| Header bảo mật trên mọi phản hồi, kể cả 404/401/405 và ngoài `/api` | Đạt: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`; không ghi đè header route đã đặt; `Strict-Transport-Security` chỉ qua HTTPS | `SecurityBaselineTest` |
| CORS theo allowlist, có cookie, không wildcard | Đạt: preflight từ origin SPA trả đúng origin (không `*`), `Allow-Credentials: true`, cho phép `X-Tenant-ID`; origin lạ, khác cổng, hậu tố, `null` không được gì; `X-Request-ID` được lộ cho trình duyệt | `SecurityBaselineTest` |
| Argon2id mặc định | Đạt: driver `argon2id`, hash của model là Argon2id, hash bcrypt bị nhận là cần băm lại; chi phí production (`memory 65536`, `time 4`) nằm trong cấu hình, test dùng chi phí nhỏ qua biến môi trường | `SecurityBaselineTest` |

## P1-07.2 - Đăng nhập, đăng xuất, `/me` (cục bộ; chờ CI)

Thiết kế: use case `AuthenticateUser` (module Identity, `Application/Auth`), `LoginThrottle` (hạ tầng), `ActiveEloquentUserProvider` (provider của guard: chỉ nạp user `ACTIVE` ở **mọi request**), `AuthController` (mỏng), `LoginRequest`, `UserResource`. Đăng nhập cookie chỉ dành cho origin stateful; client khác (script, mobile) nhận 403 `stateful_origin_required` (token ở P1-08).

Test ở `tests/Auth/CookieLoginTest.php` (31 test) đi qua HTTP thật, kèm **cookie thật** (mã hóa), CSRF thật và session thật.

| Yêu cầu | Kết quả |
| :--- | :--- |
| Đăng nhập đúng, không trả `password_hash` | Đạt (không có khóa nào chứa "password" trong JSON, không có chuỗi `$argon2`); `Cache-Control: no-store` |
| Cookie phiên `HttpOnly`, `SameSite=Lax`, path `/`, không `Domain`; `Secure` khi cấu hình | Đạt |
| Đổi session id khi đăng nhập | Đạt: id cũ không dẫn tới phiên đã đăng nhập |
| Đăng xuất hủy phiên | Đạt: 204, `/me` thành 401, cookie lúc đã đăng nhập không dùng lại được, **bản ghi session bị xóa khỏi kho** |
| Thiếu hoặc sai CSRF bị từ chối | Đạt: 419 cho đăng nhập và đăng xuất khi thiếu/sai token; đúng token thì qua. (Laravel bỏ qua kiểm tra CSRF khi môi trường là `testing`; test bật lại bằng cách đổi môi trường) |
| Giới hạn tần suất | Đạt: sai quá ngưỡng cho một cặp (tài khoản, địa chỉ) thì 429 kèm `Retry-After`, kể cả khi sau đó gửi đúng mật khẩu; giới hạn riêng theo địa chỉ khi thử nhiều tài khoản; thành công xóa bộ đếm; **người ở địa chỉ khác không khóa được tài khoản của nạn nhân** |
| Không lộ email có tồn tại hay không | Đạt: sai mật khẩu và email không tồn tại trả cùng mã và cùng nội dung; email không tồn tại vẫn tốn một lần kiểm tra mật khẩu (đếm bằng hasher bọc) nên thời gian tương đương |
| Tài khoản `BLOCKED`/`INACTIVE` | Đạt: đúng mật khẩu thì 403 `account_disabled`, sai mật khẩu thì vẫn `invalid_credentials` (không thành cách dò trạng thái); phiên đang mở bị từ chối ở request kế tiếp (401), cả `/me` lẫn `ping-tenant` |
| Hash cũ, hash khác thuật toán | Đạt: Argon2id với tham số cũ được băm lại khi đăng nhập thành công; hash bcrypt bị coi là sai mật khẩu, không gây lỗi 500 |
| Kiểm tra chéo: `IdentifyTenant` nhận đúng user từ phiên cookie | Đạt: `ping-tenant` với cookie + `X-Tenant-ID` trả 200, tenant lạ 403, user bị khóa 401 |
| Validate input | Đạt: thiếu trường, email sai, mảng, mật khẩu quá 1024 ký tự đều 422 |

Tổng cục bộ: `composer lint` sạch; `pest` **331 test, 1329 assertion đạt**, 0 bỏ qua (trước đó 285); nhóm `auth` 39, `sec` 214, `tenant` 192; `composer audit` sạch (Sanctum v4.3.3, MIT).

### Làm hỏng có chủ đích (7 + 16 phép)

07.1: bỏ middleware header, ghi đè header route, HSTS qua HTTP, CORS wildcard, CORS không cookie, driver bcrypt, không lộ request id: **7/7 bị bắt**. 07.2: **14/16 bị bắt**; hai phép không bị bắt là **biến thể tương đương**: bỏ `session()->regenerate()` tường minh (guard `login()` đã tự đổi id; giữ lệnh gọi làm lớp bảo vệ thứ hai), và (ban đầu) bỏ `session()->invalidate()` khi đăng xuất, vì guard đã xóa dấu đăng nhập trong cùng phiên; sau khi thêm kiểm tra "bản ghi session bị xóa khỏi kho" phép này **bị bắt**.

### Lỗi và bài học (đa số là của chính test)

1. **Test ban đầu "đạt giả" vì hai lỗi của harness Laravel**: (a) yêu cầu JSON mặc định **không gửi cookie** trừ khi gọi `withCredentials()`; (b) kho session của ứng dụng test là **một đối tượng dùng chung** giữa các request nên giá trị của request trước còn lại cho request sau, che mất lỗi (một test "id cũ trả 200" lộ ra điều này). Helper `Http::send` giờ bật credentials và xóa dữ liệu session đã nạp trước mỗi request (kho session vẫn giữ nguyên để cookie tìm thấy phiên).
2. `Hash::partialMock()` không dùng được với `HashManager` (thiếu container); thay bằng lớp `CountingHasher` kế thừa `HashManager` và đếm lần `check`.
3. Giá trị cookie nên truyền lại **nguyên dạng đã mã hóa** (`withUnencryptedCookies`); `Cache-Control` thực tế là `no-store, private` nên kiểm tra bằng `toContain`.
4. Sanctum v4 không còn `ignoreMigrations()` (migration chỉ để xuất bản), nên không cần và không có lệnh đó.

### Điều chưa kiểm chứng

- CI chưa chạy cho 07.1 và 07.2.
- Email lưu và tra cứu theo chữ thường nhưng cột `email` chỉ có ràng buộc duy nhất phân biệt hoa thường: khi làm luồng tạo user phải chuẩn hóa email về chữ thường (và nên thêm chỉ mục duy nhất trên `lower(email)`).
- `AuthenticateSession` (hủy phiên khác khi đổi mật khẩu) chưa gắn: sẽ làm ở 07.3 cùng đặt lại mật khẩu.
- Cookie `Secure` mới chỉ kiểm tra bằng cấu hình `session.secure` + HTTPS giả lập, chưa chạy sau proxy TLS thật (cần `trustProxies` khi triển khai, Phase 7).
- Chưa thử với trình duyệt thật (cookie `SameSite` giữa `app.nexus.local` và `api.nexus.local`); sẽ kiểm ở P1-14 cùng frontend.
