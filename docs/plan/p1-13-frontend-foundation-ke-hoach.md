# Kế hoạch P1-13 · Nền tảng giao diện

Trạng thái: **hoàn thành 17/11** (13.1 đến 13.4 xong, CI xanh; 13.4 xong, CI xanh; 13.5 và 13.5b xong, CI xanh; 13.6 xong, CI xanh 03ed929; 13.7 xong, CI xanh aba71e7; 13.8 xong, CI xanh c491d85). Nằm trong [phase-1-core.md](phase-1-core.md); phụ thuộc P1-01 (xong). Quy chuẩn: [ui-guidelines.md](../ui-ux/ui-guidelines.md), [AGENTS.md](../../AGENTS.md).

## 1. Đã chốt với user (14/11/2026)

1. **Thư viện:** duyệt `reka-ui` (headless: focus trap, ARIA, ESC, định vị cho Dialog, Dropdown, Tooltip, Select; không mang giao diện riêng). Còn lại theo plan: `vue`, `vue-router`, `pinia`, `@tanstack/vue-query`, `lucide-vue-next`, `tailwindcss`, `vue-i18n`; công cụ: `vitest`, `@vue/test-utils`, `@playwright/test`, `@axe-core/playwright`, `eslint` (+ `vuejs-accessibility`, `@intlify/eslint-plugin-vue-i18n`), `stylelint`, `vue-tsc`; **bổ sung 14/11:** `@fontsource-variable/inter` (font Inter tự host, giấy phép OFL-1.1, không dùng CDN). Thêm gói ngoài danh sách phải hỏi lại. Ghim phiên bản, commit `package-lock.json`, CI dùng `npm ci`, ghi `npm audit` vào bằng chứng.
2. **Tailwind v4**, token là CSS variable nối qua `@theme`; **tắt bảng màu mặc định** (không có `bg-red-500`), chỉ có màu ngữ nghĩa (`bg-surface`, `text-danger`...). Stylelint cấm màu cứng (hex/rgb/hsl) ngoài `styles/`.
3. **`usePermission`:** phương án A, thêm `GET /api/v1/me/permissions` ở backend (mã quyền + scope trong workspace hiện tại + `is_owner`) ở đầu bước 13.6.
4. **Gói (plan) của menu:** khai báo sẵn kiểu `plan` trong cấu hình menu nhưng chưa chặn (Phase 5); chỉ lọc theo `permission`.
5. **Playwright:** thử Chromium của Playwright trước; nếu bị chặn trên máy công ty thì hỏi user trước khi dùng `channel: 'msedge'`; không né kiểm soát của máy.
6. **Ảnh bằng chứng:** 4 khung (375, 768, 1280, 1920) ở chế độ sáng + 2 khung (375, 1280) ở chế độ tối, mở xem từng ảnh theo checklist mục 7 của ui-guidelines. Chưa bật `toHaveScreenshot` (ảnh chuẩn Windows và Linux khác nhau; để task Gate).
7. **i18n:** chỉ tiếng Việt (`locales/vi.json`); `no-raw-text` áp dụng cả playground.
8. **Playground** sau cờ `VITE_PLAYGROUND=true`, loại khỏi bản build production.
9. **Dev server:** Vite proxy `/api` về backend (cùng origin cho cookie và CSRF).

Chốt thêm cho 13.2 (14/11): màu thương hiệu Primary `#2563EB` theo ui-guidelines mục 7; công tắc giao diện (component) để 13.3 trở đi, 13.2 chỉ có `useTheme`; layout (topbar, sidebar) là biến `--topbar-height`... dùng trực tiếp, không đưa vào `@theme`; chỉ khai báo token cho thứ đã làm (token của component thêm cùng component).

Chốt thêm cho 13.3 (14/11): trang xem trước `/playground` làm sớm, tối giản, ở bước 13.3 (bước 13.8 thêm Playwright, axe, catalog); `BaseStatus` chỉ nhận `variant`, bảng ánh xạ trạng thái nghiệp vụ ở `src/types/status.ts`; giữ `:focus-visible` toàn cục làm mức nền cộng tiện ích `focus-ring`; token riêng của component chỉ khi giá trị khác nhau giữa sáng và tối hoặc dùng nhiều nơi (hover dùng độ trong suốt); `BaseSelect` chỉ chọn đơn, tìm kiếm là `BaseCombobox` sau; `vue-i18n` và `vi.json` dựng sớm ở 13.3 để playground tuân `no-raw-text`.

Chốt thêm cho 13.4 (14/11): `useToast` và store toast làm ở 13.4 (không chờ 13.6; 13.6 chỉ nối vào client API); sửa `BaseTabs` `overflow-y-hidden` ở đầu 13.4; viền `border-line` cho mọi lớp nổi; `useConfirm()` không để Promise treo (câu hỏi mới, đổi trang, host bị gỡ đều trả lời "không"); `BaseDrawer` có hướng trái và phải; `LoadingOverlay` bám bo góc (`rounded-[inherit]`); toast `z-60` trên hộp thoại `z-50`.

Chốt thêm cho 13.5 (16/11): không dùng `@tanstack/vue-table`; `BaseTable` có sẵn `selectable` + `v-model:selected` (cột checkbox, chọn tất cả theo trang), thanh thao tác hàng loạt để module tự đặt; điện thoại chỉ cuộn ngang trong khung (dạng thẻ do module quyết); số dòng 10/20/50/100, mặc định 20, tối đa 100 như API; Back/Forward cập nhật bảng; cột hành động căn phải. Điều chỉnh khi làm: không có trạng thái "bỏ sắp xếp" (API đọc `sort` rỗng là mặc định), vòng bấm là tăng, giảm, về `defaultSort`.

Chốt thêm 13.5b (16/11, theo yêu cầu của user): kích hoạt sớm Playwright và axe từ 13.8 để ảnh bằng chứng tự sinh vào `docs/evidence/P1-13/screenshots/playground/` (cả trang và `parts/`; quy ước: `docs/evidence/<task>/screenshots/<trang hoặc tính năng>/`, không để ảnh phẳng ở gốc `screenshots/`); gói ghim phiên bản; Chromium tải được nên không dùng `msedge`; `npm run test:e2e`. 13.8 còn lại: thêm e2e vào CI, quét axe cho các trang module, `component-catalog.md`, xem hết ảnh theo checklist.

Chốt thêm cho 13.7 (16/11): `PlatformLayout` làm đủ khung (huy hiệu "Quản trị hệ thống", viền cảnh báo, không chọn workspace) nhưng chưa gắn route nào; menu là tệp tĩnh `app/navigation/menu.ts` (`{ key, labelKey, icon, to, permission?, plan?, children? }`, kiểu `plan` khai báo chưa dùng), lọc bằng `canAny`, nhóm không còn mục con nào thì ẩn, quyền chưa tải thì mục có `permission` ẩn; **bỏ bottom nav**, mobile chỉ dùng Drawer trái qua nút menu ở topbar (ui-guidelines mục 10); thanh bên lưu `localStorage` `nexus.sidebar`, tự thu gọn 1024 đến 1279px, mở từ 1280px; topbar có nút thanh bên, tên sản phẩm, chọn workspace, giao diện, menu người dùng (chưa có chuông và tìm kiếm vì chưa có API); breadcrumb và tiêu đề lấy từ `route.meta` (`titleKey`, `breadcrumb`), trang truyền prop để ghi đè tên động; skip link, `<header>`, `<nav aria-label>`, `<main id="main-content">`, `aria-expanded` trên nút thanh bên. Khung của trang chọn bằng `meta.layout` ở `App.vue` (không dùng route cha: route cha có đường dẫn rỗng khớp luôn `/`).

Chốt thêm cho 13.6 (16/11): `GET /me/permissions` trả `{ permissions, is_owner }`, không có `permission:` middleware; `Retry-After` được lộ qua CORS; cookie phiên, không giữ token trong JS; CSRF tự lấy và thử lại đúng một lần sau 419; `bootstrap()` hỏi `/me` một lần, 401 đầu tiên không chuyển trang và không báo; quyền mặc định từ chối, xoá đồng bộ khi đổi workspace; không đưa cờ platform admin vào `/me` (giữ ranh giới module, layout nền tảng ở 13.7 dựa vào quyền truy cập `/admin/*`); màn hình đăng nhập và chọn workspace để P1-14 (13.6 chỉ có route khung và guard); test đối chiếu mã quyền với catalog để dành đến khi module nghiệp vụ dùng `usePermission`.

Quyết định kèm theo: P1-12 đánh dấu "Xong" được gộp vào commit đầu của P1-13.

## 2. Các bước

| Bước | Nội dung | Kiểm tra |
| :-- | :-- | :-- |
| 13.1 | Khởi tạo `frontend/` (Vue 3, TS strict, Vite, Tailwind v4, Pinia, Vue Router, Vue Query), cấu trúc thư mục mục 8; ESLint, Stylelint, `vue-tsc`, Vitest; bật job CI Frontend | `npm run lint`, `type-check`, `test:unit` xanh; mẫu vi phạm cố ý (màu cứng, `alert/confirm/prompt`, import ngược từ module, chữ cứng trong template, emoji, `BaseIconButton` thiếu `aria-label`) đều bị chặn |
| 13.2 | `tokens.css`, `theme.css`, sáng/tối (theo hệ thống + công tắc, lưu localStorage, không nháy khi tải), `design-system.md` | không còn màu cứng ngoài `styles/`; tương phản đạt; test đổi theme |
| 13.3 | Component nền nhóm form/hiển thị: Button, IconButton, Input, Select, Tooltip, Badge, Status, Avatar, Skeleton, Tabs | Vitest mọi trạng thái (mặc định, hover/focus, disabled, loading, lỗi); IconButton thiếu `aria-label` fail |
| 13.4 | Overlay/phản hồi: Dialog, Drawer, Dropdown, ConfirmDialog, Toast, LoadingOverlay, EmptyState | focus trap, ESC, trả focus; `ConfirmDialog` thay hẳn `confirm()` |
| 13.5 | Table và Pagination (lọc, sắp xếp, trang lưu trên URL) | trạng thái trên URL khôi phục khi tải lại; hiển thị ổn trên 375px |
| 13.6 | `GET /me/permissions` (backend); client API (401/403/429, `X-Tenant-ID`, CSRF, định dạng lỗi và phân trang của P1-01); `useAuth/useTenant/usePermission/useToast`; i18n vi | test backend cho endpoint mới; test client với từng mã lỗi |
| 13.7 | `AppLayout`, `AuthLayout`, `PlatformLayout`: topbar 64px, sidebar 256/72px, breadcrumb, page header, drawer mobile (không có bottom nav, xem chốt 13.7); menu lọc theo permission | sidebar mở/thu gọn/drawer; menu ẩn đúng theo quyền |
| 13.8 | Playground, Playwright 4 khung sáng/tối, axe, `component-catalog.md`, bằng chứng | ảnh theo mục 1.6, xem từng ảnh; axe không lỗi nghiêm trọng |

Mỗi bước: lint, test, kiểm tra vi phạm có chủ đích, bằng chứng ở `docs/evidence/P1-13/`, hỏi user trước khi commit, so kết quả CI với local. Bước 13.6 có phần backend: thêm `composer lint` và Pest hai cấu hình.

## 3. Rủi ro đã thấy

- Chuỗi cung ứng npm: chỉ thêm gói trong danh sách đã duyệt, ghim phiên bản, `npm audit`.
- Playwright tải trình duyệt có thể bị chặn (xem mục 1.5).
- Ảnh bằng chứng nhiều: giới hạn theo mục 1.6.
- Cấu hình Tailwind v4 tắt palette phải kiểm chứng bằng một test: dùng `bg-red-500` thì build/lint phải lỗi.
