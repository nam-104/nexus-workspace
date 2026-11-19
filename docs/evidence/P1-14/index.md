# Bằng chứng P1-14 · Màn hình đăng nhập và workspace

## 14.1 Màn Đăng nhập (19/11/2026, chưa commit)

- **Làm gì:** `LoginPage.vue` (hiện/ẩn mật khẩu, kiểm tra trống, `invalid_credentials` một thông báo chung, `account_disabled`, lỗi 422 theo trường, 429 khoá form và đếm ngược `Retry-After`, chặn gửi hai lần), `BaseInput` thêm slot `suffix`, route `/login` dùng trang thật, `safeRedirect` sau khi vào.
- **Sửa kèm (phát hiện nhờ axe):** `ToastItem` đặt `role` lên `<li>` làm `<ol>` vi phạm axe `list` (serious) mỗi khi có toast; chuyển `role` vào khối chữ bên trong.
- **Test:** 789 Vitest (12 ca LoginPage, 2 ca slot, ca toast cập nhật); `lint`, `type-check` sạch; axe `/login` sáng/tối ở desktop và mobile không lỗi nghiêm trọng; e2e `login.spec.ts` sinh 36 ảnh.
- **Làm hỏng có chủ đích (4/4 bị bắt):** bỏ `safeRedirect` (3 ca đỏ), bỏ chặn gửi hai lần (2), trả `error.message` thay thông báo chung (1), đếm ngược về 0 (1).
- **Ảnh:** `screenshots/login/{default,validation,password-shown,wrong-password,sending,locked}-{sáng|tối}-{375,768,1280,1920}.png` (tối chỉ 375 và 1280). Đã xem: wrong-password 375 sáng, locked 1280 tối, validation 768 sáng.
- **429:** `setupHttp` bỏ thông báo nổi khi đang ở trang đăng nhập (form có khung đếm ngược riêng), thêm 1 ca test (789 Vitest, 52 e2e).
- **Còn lại:** nút khoá khi chờ 429 ở chế độ tối chữ mờ (kiểu disabled chung); `useTenant` vẫn dùng `localStorage`, đổi sang `sessionStorage` ở 14.3; E2E backend thật ở 14.4.
