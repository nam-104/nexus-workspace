# Kế hoạch P1-14 · Màn hình đăng nhập và workspace

Trạng thái: **đang làm** (14.1 xong, CI xanh 8cdcd2b; 14.2 xong, push 7d31017; 14.3 xong, push 06deb7c; 14.4 xong local, chưa commit). Nằm trong [phase-1-core.md](phase-1-core.md); phụ thuộc P1-07, P1-08, P1-13 (xong). Quy chuẩn: [ui-guidelines.md](../ui-ux/ui-guidelines.md), [AGENTS.md](../../AGENTS.md).

## 1. Đã chốt với user (19/11/2026)

1. **Không có màn đăng ký** (backend chưa có endpoint, plan không có; người dùng vào bằng lời mời hoặc do quản trị tạo tenant ở P1-12).
2. **Workspace hiện tại lưu bằng `sessionStorage`** (mỗi tab một workspace, F5 giữ nguyên, tab mới rỗng thì tự vào nếu chỉ có một workspace, nhiều thì sang `/workspaces`).
3. **Chia bước 14.1 đến 14.4** như mục 2; 14.4 chạy backend thật cục bộ trước, đưa vào CI sau.

Chốt kỹ thuật kèm theo:
- `safeRedirect` (đã có ở `app/router/redirect.ts`) giữ nguyên: bắt đầu bằng `/`, cấm `//`, ký tự `\` và ký tự điều khiển, ngược lại về `/`.
- Chống dò tài khoản: đăng nhập sai email hay sai mật khẩu đều hiện cùng một thông báo (backend trả `invalid_credentials`); quên mật khẩu luôn báo "nếu email tồn tại thì đã gửi".
- Đặt lại mật khẩu đọc `token` và `email` từ query (khớp link thư); thiếu một trong hai thì báo lỗi ngay kèm nút về Quên mật khẩu.
- Chọn workspace: chỉ workspace `ACTIVE` mà thành viên `ACTIVE` mới bấm được; còn lại hiện mờ kèm huy hiệu lý do.

## 2. Các bước

| Bước | Nội dung | Kiểm tra |
| :-- | :-- | :-- |
| 14.1 | Màn Đăng nhập: hiện/ẩn mật khẩu, lỗi 422 (validation và `invalid_credentials`), 403 `account_disabled`, 429 đếm ngược theo `Retry-After`, đang gửi; sau khi vào thì tới `safeRedirect`; guard `guest` đã có | Vitest mọi trạng thái; làm hỏng có chủ đích (bỏ `safeRedirect`, bỏ chặn gửi hai lần); ảnh 4 khung |
| 14.2 | Quên mật khẩu và Đặt lại mật khẩu | Vitest; thiếu token/email; ảnh 4 khung |
| 14.3 | Chọn workspace (một, nhiều, rỗng, bị khoá), đổi workspace ở topbar, đăng xuất, tổng quan trống có hướng dẫn, 403 khi bị gỡ khỏi workspace | Vitest; ảnh các trạng thái |
| 14.4 | E2E backend thật (đăng nhập, chọn, đổi, đăng xuất; phiên hết hạn về đúng trang cũ; F5; hai tab hai tenant; bị gỡ quyền), axe, đối chiếu OpenAPI, ảnh 4 khung | chạy cục bộ trước, vào CI sau |

Mỗi bước: lint, type-check, test, kiểm tra vi phạm có chủ đích, bằng chứng ở `docs/evidence/P1-14/`, hỏi user trước khi commit, so số test CI với local.
