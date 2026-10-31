# Bằng chứng P1-07 - Xác thực Web (Sanctum SPA)

Trạng thái: **chờ kiểm tra**. 07.1 và 07.2 đã push (CI xanh, xem mục dưới); 07.3 (quên và đặt lại mật khẩu) và hợp đồng OpenAPI xong cục bộ, chờ CI.

## Quyết định đã chốt với user

- **Một origin cho SPA, cookie không chia sẻ giữa các subdomain** (`SESSION_DOMAIN=null`, không `.nexus.vn`); tenant chọn bằng header `X-Tenant-ID` mỗi request (đăng nhập là toàn cục).
- Dev: SPA `http://localhost:5173` hoặc `http://app.nexus.local:5173`, API `:8000`. Prod dự kiến: SPA `app.nexus.vn`, API `api.nexus.vn` (cùng site nên cookie `SameSite=Lax` dùng được). Mọi giá trị qua biến môi trường: `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS` (liệt kê từng host, không wildcard), `CORS_ALLOWED_ORIGINS`, `SESSION_DOMAIN`, `SESSION_SECURE_COOKIE`.
- Chưa tạo bảng `personal_access_tokens` (Sanctum v4 chỉ *cho phép xuất bản* migration, không tự nạp): để P1-08/P1-09, nơi thêm cột `tenant_id`.
- Session lưu ở Redis (`SESSION_DRIVER=redis` trong `.env.example`); test dùng driver `array` của PHPUnit.

## P1-07.1 - Nền (CI xanh ở 66faa3d)

| Hạng mục | Kết quả | Test |
| :--- | :--- | :--- |
| Header bảo mật trên mọi phản hồi, kể cả 404/401/405 và ngoài `/api` | Đạt: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`; không ghi đè header route đã đặt; `Strict-Transport-Security` chỉ qua HTTPS | `SecurityBaselineTest` |
| CORS theo allowlist, có cookie, không wildcard | Đạt: preflight từ origin SPA trả đúng origin (không `*`), `Allow-Credentials: true`, cho phép `X-Tenant-ID`; origin lạ, khác cổng, hậu tố, `null` không được gì; `X-Request-ID` được lộ cho trình duyệt | `SecurityBaselineTest` |
| Argon2id mặc định | Đạt: driver `argon2id`, hash của model là Argon2id, hash bcrypt bị nhận là cần băm lại; chi phí production (`memory 65536`, `time 4`) nằm trong cấu hình, test dùng chi phí nhỏ qua biến môi trường | `SecurityBaselineTest` |

## P1-07.2 - Đăng nhập, đăng xuất, `/me` (CI xanh ở 66faa3d)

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

- Email lưu và tra cứu theo chữ thường nhưng cột `email` chỉ có ràng buộc duy nhất phân biệt hoa thường: khi làm luồng tạo user phải chuẩn hóa email về chữ thường (và nên thêm chỉ mục duy nhất trên `lower(email)`).
- `AuthenticateSession` (hủy phiên khác khi đổi mật khẩu) chưa gắn: sẽ làm ở 07.3 cùng đặt lại mật khẩu.
- Cookie `Secure` mới chỉ kiểm tra bằng cấu hình `session.secure` + HTTPS giả lập, chưa chạy sau proxy TLS thật (cần `trustProxies` khi triển khai, Phase 7).
- Chưa thử với trình duyệt thật (cookie `SameSite` giữa `app.nexus.local` và `api.nexus.local`); sẽ kiểm ở P1-14 cùng frontend.

## CI của 07.1 + 07.2 (read từ log) và một lỗi cấu hình CI của chính mình

Hai commit đầu (887e32e, a0f8dd8) đã push; lần chạy CI đầu **xanh nhưng chỉ chạy 300 test**, trong khi cục bộ là 331. Nguyên nhân: bước "All tests with coverage" của CI dùng `phpunit.coverage.xml`, mà file này **thiếu suite `Auth`**, nên `tests/Auth` chạy ở máy dev nhưng **không chạy ở CI**. Đã sửa ở commit 66faa3d (thêm suite) kèm test kiến trúc `PhpunitConfigTest` (hai cấu hình phải cùng danh sách suite, và mỗi thư mục trong `tests/` phải có suite); sau đó CI chạy **333 test** (có `CookieLoginTest`), độ phủ `app/Shared` 97,6%. Bài học: so sánh **số lượng test** cục bộ với CI, không chỉ nhìn màu.

## P1-07.3 - Quên và đặt lại mật khẩu (cục bộ; chờ CI)

Thiết kế: use case `RequestPasswordReset` và `ResetPassword` (module Identity), `PasswordResetTokens` (token lưu ở `GlobalCache`, chỉ giữ **băm SHA-256**, TTL 30 phút, một token hợp lệ mỗi user, dùng một lần), `PasswordResetThrottle`, `PasswordResetController`. Không thêm bảng, không đụng schema.

Test ở `tests/Auth/PasswordResetTest.php` (28 test) với mailer `array` thật và cache thật.

| Yêu cầu | Kết quả |
| :--- | :--- |
| Quên mật khẩu: luôn 202, không lộ email có tồn tại | Đạt: email có và không có tài khoản trả cùng mã và cùng nội dung; không gửi mail cho email lạ, tài khoản `BLOCKED`/`INACTIVE`; mail gửi **sau khi phản hồi** (`defer`) nên thời gian không khác |
| Mail | Đạt: một mail tới đúng địa chỉ, link `FRONTEND_URL/reset-password?token=...&email=...`, ghi rõ thời hạn |
| Giới hạn | Đạt: một địa chỉ hỏi quá nhiều thì 429 kèm `Retry-After`; cùng một email từ cùng một nơi quá ngưỡng thì **vẫn trả 202 nhưng không gửi thêm mail** (không thành cách dò tài khoản); thử token quá nhiều cũng 429 |
| Đặt lại | Đạt: mật khẩu mới là Argon2id, đăng nhập được bằng mật khẩu mới, không còn bằng mật khẩu cũ; **không tự đăng nhập**; token dùng được một lần |
| Mọi cách token sai cho cùng một câu trả lời | Đạt: token sai, sai định dạng, viết hoa, token của tài khoản khác, email không tồn tại, hết hạn (31 phút), tài khoản bị khóa sau khi xin: đều 422 `invalid_reset_token`; lần thử sai **không làm hỏng** token đúng |
| Hết hạn | Đạt: 29 phút còn dùng được, 31 phút thì không |
| Token không lưu dạng rõ | Đạt: kho cache chỉ chứa `pwd_reset:<sha256>`, không chứa token |
| Xin token mới thay token cũ | Đạt |
| Đặt lại hủy các phiên khác | Đạt: phiên đang mở của user đó bị 401 ở request kế tiếp (middleware `AuthenticateSession` của Sanctum so băm mật khẩu), phiên của người khác không bị ảnh hưởng |
| Kiểm tra mật khẩu mới trước khi dùng token | Đạt: quá ngắn (< 12), xác nhận khác nhau, quá dài (> 1024) đều 422 `validation_failed` và token **không bị tiêu** |
| CSRF | Đạt: từ origin SPA thiếu token thì 419; client khác (không phải SPA, không có session) gọi được |

## Hợp đồng OpenAPI (thẻ `contract`)

Scribe sinh `public/docs/openapi.yaml` từ mã (không commit). `@group`, mô tả và `@response` đặt trong docblock của controller; `bodyParameters()` trong FormRequest; không gọi endpoint khi sinh tài liệu (đã bỏ `ResponseCalls`); route thăm dò `ping-tenant` loại khỏi tài liệu. Test ở `tests/Contract/ApiContractTest.php` (9 test, nhóm `contract`, đây là lần đầu nhóm này có test):

| Kiểm tra | Kết quả |
| :--- | :--- |
| Tài liệu và router có cùng tập route | Đạt |
| Mọi operation có nhóm, mô tả, ít nhất một câu trả lời (route mới thiếu docblock rơi vào nhóm mặc định, bị bắt) | Đạt |
| Trường bắt buộc trong tài liệu được server thực sự ép (thiếu thì 422 kèm đúng trường) | Đạt |
| Phản hồi thật có đúng **hình dạng** đã tài liệu hóa, mỗi mã trạng thái được dùng đều đã được ghi: đăng nhập 200/403/422/429, `/me` 200/401, đăng xuất 204/401, quên mật khẩu 202/429, đặt lại 204/422/429 | Đạt |
| Mọi lỗi 4xx trong tài liệu theo hình `{error: {code, message}}` | Đạt |

Hợp đồng tìm ra một lỗi thật: tài liệu **không liệt kê `password_confirmation`** là trường bắt buộc khi đặt lại mật khẩu (Scribe bỏ qua trường của luật `confirmed`). Đã đổi sang trường tường minh (`password_confirmation` có luật `required|same:password`).

Chưa có trong hợp đồng: `GET /sanctum/csrf-cookie` (route của Sanctum, không có docblock; mô tả ở `api-conventions.md`).

Tổng cục bộ: `composer lint` sạch; `pest` **370 test, 1498 assertion đạt** với cả hai cấu hình (mặc định và CI), 0 bỏ qua (trước đó 333); nhóm `auth` 70, `sec` 240, `tenant` 192, `contract` 9; `composer audit` sạch.

### Làm hỏng có chủ đích (13 + 6 phép)

07.3: **12/13 bị bắt**; phép không bị bắt (bỏ kiểm tra hình dạng token) là biến thể tương đương vì token sai hình dạng cũng không tìm thấy trong cache, kiểm tra chỉ để từ chối rẻ. Hợp đồng: bỏ một trường khỏi ví dụ tài liệu, tài nguyên bỏ một trường, bỏ tài liệu một mã 429, đổi hình lỗi chung, thêm route chưa có docblock: **bị bắt cả năm**; hai phép "bỏ `required` khỏi luật" **không bị** bắt ở nhóm `contract` vì tài liệu sinh từ chính các luật nên luôn nhất quán (hành vi được test riêng ở `CookieLoginTest`, nơi phép đó bị bắt).

### Lỗi và bài học

1. **CI xanh nhưng bỏ sót cả một thư mục test** (xem đầu file).
2. Test kiến trúc về cache báo nhầm vào một **comment** có chữ "cache (" (một số mẫu vẫn quét mã nguồn chưa bỏ comment); đã chuyển mọi mẫu sang đọc mã sau khi bỏ comment.
3. Mẫu phép làm hỏng "không bị bắt" lần đầu của hợp đồng (tài liệu nhất quán với luật) cho thấy cách đúng là kiểm tra **hành vi thật** (thiếu trường thì 422) thay vì so tài liệu với luật sinh ra nó.
4. Helper test cho mail gom vào `Mailbox`; kiểm tra bằng `method_exists` thay vì lớp cụ thể để PHPStan không báo.

### Điều chưa kiểm chứng

- CI chưa chạy cho 07.3 và hợp đồng.
- Mail chưa thử với mailpit thật (test dùng mailer `array`); cấu hình SMTP dev đã có sẵn.
- Thời gian phản hồi của `forgot-password` giữa email có và không có tài khoản chưa đo (mail gửi sau phản hồi, nhưng vẫn có một lần ghi cache khi có tài khoản).
- Phần còn lại của tiêu chí "Xong khi": thẻ `auth` cho luồng web đã có; việc đánh dấu P1-07 "Xong" chờ CI xanh.
