# Bằng chứng P1-14 · Màn hình đăng nhập và workspace

## 14.1 Màn Đăng nhập (19/11/2026, chưa commit)

- **Làm gì:** `LoginPage.vue` (hiện/ẩn mật khẩu, kiểm tra trống, `invalid_credentials` một thông báo chung, `account_disabled`, lỗi 422 theo trường, 429 khoá form và đếm ngược `Retry-After`, chặn gửi hai lần), `BaseInput` thêm slot `suffix`, route `/login` dùng trang thật, `safeRedirect` sau khi vào.
- **Sửa kèm (phát hiện nhờ axe):** `ToastItem` đặt `role` lên `<li>` làm `<ol>` vi phạm axe `list` (serious) mỗi khi có toast; chuyển `role` vào khối chữ bên trong.
- **Test:** 789 Vitest (12 ca LoginPage, 2 ca slot, ca toast cập nhật); `lint`, `type-check` sạch; axe `/login` sáng/tối ở desktop và mobile không lỗi nghiêm trọng; e2e `login.spec.ts` sinh 36 ảnh.
- **Làm hỏng có chủ đích (4/4 bị bắt):** bỏ `safeRedirect` (3 ca đỏ), bỏ chặn gửi hai lần (2), trả `error.message` thay thông báo chung (1), đếm ngược về 0 (1).
- **Ảnh:** `screenshots/login/{default,validation,password-shown,wrong-password,sending,locked}-{sáng|tối}-{375,768,1280,1920}.png` (tối chỉ 375 và 1280). Đã xem: wrong-password 375 sáng, locked 1280 tối, validation 768 sáng.
- **429:** `setupHttp` bỏ thông báo nổi khi đang ở trang đăng nhập (form có khung đếm ngược riêng), thêm 1 ca test (789 Vitest, 52 e2e).
- **Còn lại:** nút khoá khi chờ 429 ở chế độ tối chữ mờ (kiểu disabled chung); `useTenant` vẫn dùng `localStorage`, đổi sang `sessionStorage` ở 14.3; E2E backend thật ở 14.4.

## 14.2 Quên mật khẩu và Đặt lại mật khẩu (20/11/2026, chưa commit)

- **Hợp đồng đã đối chiếu với backend:** `POST /auth/forgot-password` luôn 202; `POST /auth/reset-password` trả 204, token sai/hết hạn/đã dùng đều `422 invalid_reset_token`; mật khẩu tối thiểu 12 ký tự, `password_confirmation` phải khớp; link thư `{FRONTEND_URL}/reset-password?token=...&email=...` (cả thư quên mật khẩu và thư mời owner).
- **Làm gì:** `ForgotPasswordPage` (một ô email, luôn hiện cùng một câu và không nhắc lại địa chỉ, nút Gửi lại sau 30 giây, Dùng email khác, 429 đếm ngược), `ResetPasswordPage` (đọc `token` và `email`, thiếu hoặc bị từ chối thì màn "Liên kết không dùng được" kèm nút Yêu cầu liên kết mới, kiểm tra 12 ký tự và khớp trước khi gọi, hiện/ẩn cả hai ô cùng lúc, thành công thì về `/login` kèm thông báo), `useCountdown` dùng chung (LoginPage chuyển sang dùng), `authApi.forgotPassword/resetPassword`, `setupHttp` bỏ thông báo nổi 429 ở cả 3 trang tự đếm ngược.
- **Test:** 814 Vitest (19 ca hai trang, 4 ca `useCountdown`, setupHttp thêm ca cho 3 trang); lint, type-check sạch; e2e 122 đạt/54 bỏ qua (gồm axe sáng/tối cho forgot, reset thiếu link, reset có link, login).
- **Làm hỏng có chủ đích:** 6/7 bị bắt (lộ địa chỉ email, bỏ khoảng nghỉ gửi lại, hạ ngưỡng 12 ký tự, bỏ xử lý `invalid_reset_token`, bỏ kiểm tra link, bỏ chặn gửi hai lần). Mutant thứ 7 (gửi `form.password` thay `form.confirmation`) là mutant tương đương: form chỉ gửi khi hai giá trị bằng nhau.
- **Ảnh:** `screenshots/forgot-password/{default,validation,sent,locked}` và `screenshots/reset-password/{default,validation,password-shown,sending,link-missing,token-refused,done}`, sáng ở 375/768/1280/1920, tối ở 375/1280. Đã xem: sent-dark-375, validation-light-1280, link-missing-light-768, done-dark-1280.
- **Còn lại:** khi có lỗi độ dài thì dòng gợi ý "Tối thiểu 12 ký tự" vẫn hiện bên dưới lỗi (hành vi chung của `BaseInput`); chưa thử link thư thật (14.4 với Mailpit).

## 14.3 Chọn workspace, đổi workspace, đăng xuất, 403, trang chủ trống (20/11/2026, chưa commit)

- **Làm gì:**
  - `useTenant` nhớ workspace bằng `sessionStorage` (mỗi tab một workspace, F5 giữ); khoá `nexus.tenant` cũ trong `localStorage` bị xoá một lần khi nạp module và không bao giờ được đọc.
  - `WorkspacesPage`: khung chờ, danh sách (thẻ bấm được cho workspace và thành viên `ACTIVE`; thẻ mờ kèm huy hiệu lý do cho `SUSPENDED`/`INVITED`), rỗng, tất cả đều bị khoá, lỗi kèm Thử lại, đánh dấu "Đang dùng", chỉ một workspace vào được thì tự đi tiếp, `?redirect=` qua `safeRedirect`, nút Đăng xuất, khung giải thích theo `?reason=removed|unavailable` (giá trị lạ bị bỏ qua).
  - `setupHttp`: 403 `not_a_member` đưa về `/workspaces?reason=removed`, `tenant_not_identified` về `?reason=unavailable` (thay cho trang 403 cụt, lệch nhẹ so với plan, user đã duyệt).
  - `ForbiddenPage` (`/403`, khi vẫn ở trong workspace nhưng thiếu quyền): nút Về trang chủ và Đổi không gian làm việc. `HomePage`: `EmptyState` chào theo tên workspace.
  - Đổi workspace ở topbar và đăng xuất ở `UserMenu` đã có từ 13.7, 14.3 bổ sung test và e2e.
- **Test:** 833 Vitest (21 ca `useTenant` gồm 3 ca nơi lưu, 15 ca `WorkspacesPage`/`ForbiddenPage`/`HomePage`, setupHttp kiểm `reason`); lint, type-check sạch; e2e 72 đạt/48 bỏ qua trong file mới: luồng chọn rồi đổi ở topbar, F5, hai tab hai workspace không lẫn, đăng xuất, axe sáng/tối cho 5 màn (desktop và mobile).
- **Làm hỏng có chủ đích (8/8 bị bắt):** `localStorage` thay `sessionStorage` (12 ca đỏ), thẻ khoá bấm được, bỏ `safeRedirect`, bỏ khung lý do, không kiểm giá trị `reason`, bỏ tự đi tiếp khi chỉ có một workspace, giữ khoá `localStorage` cũ, bỏ `reason=removed`.
- **Ảnh:** `screenshots/{workspaces,forbidden,home}/`: workspaces có several, loading, none, all-closed, removed, error; forbidden/default; home/empty. Sáng ở 375/768/1280/1920, tối ở 375/1280. Đã xem: several-light-375, removed-dark-1280, all-closed-light-768, home/empty-light-1280.
- **Còn lại:** mọi thứ vẫn trả lời giả (API do test chặn); chạy backend thật ở 14.4 gồm: phiên hết hạn về đúng trang cũ, bị gỡ khỏi workspace đang dùng, hai tab hai tenant với dữ liệu thật. Chưa xem hết ảnh (còn các khung 1920 và loading/error/none).

## 14.4 E2E trên backend thật (20/11/2026, chưa commit)

- **Làm gì:**
  - Backend: hai lệnh artisan chỉ chạy khi `APP_ENV` là `local` hoặc `testing` (module Tenant, `Presentation/Console`): `e2e:seed {email} {slugs*}` tạo workspace bằng đúng use case `CreateTenant` của `POST /admin/tenants` (tài khoản mới nhận thư mời, mật khẩu ngẫu nhiên không ai biết, chạy lại không đổi gì) và `e2e:revoke-membership {email} {slug}` (kết thúc tư cách thành viên). Không có mật khẩu nào được ghi ở đâu cả: bước setup của test chọn mật khẩu qua đường link trong thư Mailpit như người dùng thật.
  - Frontend: `playwright.real.config.ts` + `npm run test:e2e:real` (một worker, thứ tự cố định; dự án setup, desktop, mobile, rồi tablet và wide chỉ cho ảnh), `tests/e2e-real/` (`support.ts`, `setup.spec.ts`, `auth.spec.ts`, `password.spec.ts`, `screens.spec.ts`). Mật khẩu của lần chạy lấy từ biến môi trường `E2E_USER_PASSWORD` (tối thiểu 12 ký tự), không có giá trị mặc định.
  - Đối chiếu hợp đồng: test Pest mới trong `tests/Contract/ApiContractTest.php` đọc các trường của `User`, `Workspace`, `MyPermissions` trong `frontend/src/types/auth.ts` và so với tài liệu OpenAPI do Scribe sinh và với phản hồi thật; thêm trường vào kiểu FE mà API không có thì đỏ.
- **Ba lỗi của ứng dụng tìm ra nhờ chạy thật (đã sửa):**
  1. `GET /me/permissions` gọi với `silent: true` nên khi chọn một workspace mà server từ chối (`not_a_member`) hoặc phiên đã hết, các hook dùng chung không chạy: người dùng kẹt ở trang chủ với quyền rỗng, không báo gì. Đã bỏ `silent`; thêm `tests/services/authApi.test.ts` (đặt lại `silent: true` thì đỏ).
  2. Ứng dụng không tôn trọng `prefers-reduced-motion`: nút vừa đổi từ vô hiệu sang bật bị axe chụp giữa lúc chuyển màu, báo `color-contrast` nghiêm trọng. Đã thêm quy tắc chung trong `src/styles/global.css`.
  3. Câu "menu bên trái" trên trang chủ sai ở khung dưới 1024px (menu là ngăn kéo): đổi thành "trong menu".
- **Kết quả (desktop 1280 và mobile 375):** 1 setup + 17 luồng x 2 khung đạt (đăng nhập sai và email lạ cùng một câu; đúng mật khẩu; một workspace tự vào; khoá 429 sau 5 lần sai, đếm ngược ngay trong form, không có thông báo nổi; chọn, đổi ở topbar, đăng xuất; F5 giữ workspace; hai tab hai workspace sau F5; bị gỡ khỏi workspace đang dùng thì biến mất khỏi danh sách sau F5; workspace bị gỡ sau lưng người dùng bị server từ chối và đưa về `/workspaces?reason=removed`; phiên mất thì reload và request kế tiếp đưa về đăng nhập rồi quay lại đúng trang; `?redirect=` ra ngoài trang bị bỏ qua; thư mời, quên mật khẩu, đặt lại, liên kết dùng một lần, địa chỉ không có tài khoản không nhận thư, token bịa bị từ chối, tối thiểu 12 ký tự). Axe sáng/tối cho 10 màn ở desktop và mobile không lỗi nghiêm trọng; 60 ảnh ở `screenshots-real/` (sáng ở 375/768/1280/1920, tối ở 375/1280).
- **Làm hỏng có chủ đích trên chính e2e thật (4/4 bị bắt):** `/me/permissions` lại `silent`, `localStorage` thay `sessionStorage` (hai tab lẫn), bỏ `safeRedirect`, bỏ xử lý 401 của hook.
- **Chạy lại ở máy dev:** `scripts\dev-up.ps1`; `php artisan migrate --database=pgsql_migrate` lần đầu cho CSDL `nexus`; chạy backend với giới hạn thư nới (`PASSWORD_RESET_PER_IP=1000 PASSWORD_RESET_PER_ACCOUNT=1000 LOGIN_THROTTLE_PER_IP=1000 php artisan serve --host=127.0.0.1 --port=8000`, riêng `LOGIN_THROTTLE_PER_ACCOUNT` giữ 5 cho ca 429); `E2E_USER_PASSWORD=... npm run test:e2e:real` trong `frontend/`.
- **Còn lại:** chưa đưa vào CI (chạy ổn cục bộ rồi mới thêm job với Postgres, PgBouncer, Redis, Mailpit); chưa xem hết 60 ảnh (đã xem 4); Firefox, WebKit, điện thoại thật thuộc Gate P1-16.

## Đóng P1-14 (20/11/2026)

- **CI xanh** ở từng bước: 14.1 8cdcd2b, 14.2 7d31017, 14.3 06deb7c, 14.4 909f996 (4 job: Backend, Frontend, Frontend e2e, Docker Compose). Số test CI khớp máy local: backend 910 (4383 assertion), frontend 836 Vitest (39 file), e2e giả lập 252 đạt (184 bỏ qua theo thiết kế), e2e thật 135 đạt (chỉ chạy ở máy local).
- **Quyết định (user, 20/11):** job CI cho e2e thật (Postgres, PgBouncer, Redis, Mailpit, `php artisan serve`, Vite, Playwright) làm ở Gate P1-16; ở P1-14 e2e thật chạy cục bộ, cách chạy lại ghi ở mục 14.4.
- **Ảnh đã xem:** mỗi màn và mỗi trạng thái ít nhất một ảnh (khoảng 20 ảnh, cả sáng và tối, đủ các khung 375, 768, 1280, 1920), không phải từng ảnh một trong số khoảng 230 ảnh sinh ra. Ảnh `screenshots-real/` được sinh lại sau khi đổi câu trên trang chủ.
- **Chuyển sang Gate P1-16:** job CI e2e thật; Firefox và WebKit; thử trên điện thoại thật.
