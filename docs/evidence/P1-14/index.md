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
