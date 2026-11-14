# Bằng chứng P1-13 · Nền tảng giao diện

Trạng thái: **đang làm**. Bước 13.1 xong: CI xanh ở 316b4ca và 3acd5b2 (32 test, đúng bằng máy local). Bước 13.2 xong cục bộ (chờ commit và CI). Kế hoạch và quyết định: [p1-13-frontend-foundation-ke-hoach.md](../../plan/p1-13-frontend-foundation-ke-hoach.md).

## Bước 13.1 - Khởi tạo `frontend/` và công cụ chặn

### Thay đổi

- `frontend/`: Vue 3.5, TypeScript strict (`noUncheckedIndexedAccess`), Vite 8, Tailwind 4, Pinia, Vue Router, Vue Query (đã gắn trong `main.ts`), alias `@/`. Cấu trúc thư mục theo mục 8 của ui-guidelines (`app/layouts|router|pages`, `components/ui|data-display|feedback`, `modules`, `composables`, `services`, `types`, `styles`). Chưa có component nào (bước 13.3 trở đi).
- Dev server: proxy `/api` về `VITE_BACKEND_URL` (mặc định `http://localhost:8000`), cùng origin cho cookie và CSRF.
- Tất cả phiên bản **ghim đúng** (`--save-exact`), `package-lock.json` được commit, CI dùng `npm ci`.
- **Thư viện:** đúng danh sách đã duyệt. Thêm vào danh sách vì là phần đi kèm bắt buộc của công cụ đã duyệt (không phải thư viện giao diện): `@vitejs/plugin-vue`, `@tailwindcss/vite`, `typescript`, `@vue/tsconfig`, `@types/node`, `jsdom` (môi trường Vitest), `@eslint/js`, `typescript-eslint`, `eslint-plugin-vue`, `vue-eslint-parser`, `globals`, `stylelint-config-standard`, `stylelint-config-html`, `postcss-html`. Chưa cài `reka-ui`, `vue-i18n`, `@playwright/test`, `@axe-core/playwright` (đến bước cần dùng).
- **Cưỡng chế bằng công cụ** (`npm run lint` = ESLint + Stylelint; `npm run type-check` = `vue-tsc` cho cả `tsconfig.app.json` và `tsconfig.node.json`; `npm run test:unit` = Vitest):
  - Cấm `alert/confirm/prompt` (`no-alert`, `no-restricted-globals`).
  - Cấm chữ viết cứng trong template (`@intlify/vue-i18n/no-raw-text`), cấm `v-html`.
  - Cấm màu viết cứng: class kiểu bảng màu Tailwind (`bg-red-500`, `hover:text-blue-600`), giá trị tuỳ ý (`bg-[#fff]`), `style` có hex/`rgb()`; Stylelint cấm hex, tên màu, `rgb/hsl/...()` ngoài `src/styles/`.
  - Code dùng chung (`components`, `composables`, `services`, `types`, `styles`) không import từ `modules`; `components` không import `services`.
  - `BaseIconButton` thiếu `aria-label` (hoặc để trống) là lỗi lint (rule nội bộ `eslint-rules/icon-button-label.js`); `vuejs-accessibility` bật mức khuyến nghị.
  - Test quét emoji trong `src/`.
  - `theme.css` tắt bảng màu mặc định (`--color-*: initial`); chỉ còn màu ngữ nghĩa. Kiểm tay: build với `bg-surface text-danger bg-red-500 text-blue-600` chỉ sinh CSS cho hai lớp đầu.
- `tests/enforcement/` (32 test): 16 mẫu vi phạm phải bị ESLint chặn, 6 mẫu hợp lệ không bị chặn, 5 mẫu Stylelint vi phạm và 2 hợp lệ, 3 test emoji. Mẫu lint chạy trên tệp ảo bằng cấu hình thật của dự án.
- CI: job `Frontend` tự bật khi có `frontend/package.json` (không đổi workflow).

### Kiểm tra (cục bộ, Node 24.16, npm 11)

`npm ci`, `npm run lint`, `npm run type-check`, `npm run test:unit` (**32 test đạt**), `npm run build` đều sạch. `npm audit --omit=dev`: 0 lỗ hổng.

### Làm hỏng có chủ đích (17 phép; 16 bị bắt ngay)

Tắt `no-alert`; tắt `no-raw-text`; tắt `no-v-html`; bảng màu bỏ `red`; bỏ nhánh hex tuỳ ý; tắt rule icon; cho phép import `services` trong `components`; chỉ ràng buộc `components` (không ràng `composables`); bỏ plugin a11y; chấp nhận `aria-label` rỗng; bỏ tên kebab-case của icon button; cho phép hex, tên màu, `rgb()`, `hsl()` ngoài `styles/`; bỏ ngoại lệ thư mục `styles/`. Thêm tay: emoji trong `src/` làm test quét emoji fail; `const n: number = 'a'` làm `type-check` fail; `alert()` trong `src/` làm `lint` fail. Phép thứ 17 (làm yếu regex emoji trong test) không khớp mẫu thay, đã thay bằng phép thử tay emoji ở trên.

### Quyết định nhỏ khi làm

- `eslint .` bỏ qua `*.json` ở gốc (plugin i18n lint cả JSON, không phải việc của `package.json`); `src/locales/*.json` vẫn được lint khi thêm ở bước 13.6.
- `vue-tsc` chạy với `-p` từng tsconfig (tsconfig gốc dạng "solution" với `files: []` sẽ không kiểm gì).
- `@intlify/vue-i18n/no-v-html` kiểm thông điệp i18n, không phải template; dùng `vue/no-v-html` ở mức lỗi.
- Test chặn bằng palette Tailwind tự động: đã làm ở bước 13.2.

### Còn lưu ý

- `npm audit` (cả dev): 12 cảnh báo mức vừa nằm toàn ở công cụ phát triển (chuỗi `glob`/`minimatch`/`js-beautify` qua `@intlify/eslint-plugin-vue-i18n`, `typescript-eslint`, `@vue/test-utils`), không vào bản build. Cách sửa duy nhất là hạ cấp plugin i18n xuống 2.0.0 (thay đổi phá vỡ), nên không áp dụng; theo dõi bản vá.

### Chưa kiểm chứng

- ~~CI job `Frontend`~~: đã xanh ở 316b4ca và 3acd5b2, 32 test.


## Bước 13.2 - Design token, chế độ sáng/tối, `design-system.md`

### Thay đổi

- `src/styles/tokens.css`: bộ token đủ dùng cho hai chế độ (nền ba cấp, chữ hai cấp, hai đường kẻ, Primary, bốn trạng thái mỗi trạng thái có `*`, `*-soft`, `*-ink`, vòng focus, lớp phủ, ba mức đổ bóng) và kích thước layout (`--topbar-height` 64px, `--sidebar-width` 256px, `--sidebar-width-collapsed` 72px). Chỉ token cho thứ đã làm; token của component thêm cùng component.
- `src/styles/theme.css`: ánh xạ sang Tailwind; gỡ bảng màu, thang chữ, bo góc, đổ bóng và font mặc định. Giữ khoảng cách bước 4px. Layout không đưa vào `@theme`.
- Chữ Inter tự host bằng `@fontsource-variable/inter` (OFL-1.1, có bộ ký tự tiếng Việt; build sinh `inter-vietnamese-wght-normal-*.woff2`). **Gói thêm theo duyệt của user (14/11).**
- Màu thương hiệu Primary `#2563EB` theo ui-guidelines mục 7. Warning sáng dùng `#B45309` thay vì `#D97706` ban đầu: `#D97706` không đạt 3:1 trên `--surface-muted`; đã sửa `ui-guidelines.md` mục 7 cho khớp.
- Chế độ sáng/tối: `public/theme-init.js` (đặt `data-theme` trước khi vẽ, tệp cùng nguồn, không script nội tuyến) và `useTheme()` / `initTheme()` (ba lựa chọn sáng, tối, theo hệ thống; lưu `localStorage` khoá `nexus.theme`; theo dõi hệ thống khi ở "theo hệ thống"; chịu được storage bị chặn). Công tắc giao diện là component, chưa có ở bước này.
- `docs/ui-ux/design-system.md`: bảng token với giá trị sáng/tối và class Tailwind, bảng tương phản, chữ, khoảng cách, bo góc, đổ bóng, layout, chế độ sáng/tối, cách thêm token. Bảng sinh từ `tokens.css`.
- `stylelint.config.js`: tắt `custom-property-empty-line-before` (tệp token nhóm biến bằng dòng trống và chú thích có chủ đích).

### Test mới (118; tổng 150)

- `tests/tokens/contrast.test.ts` (75): tỷ lệ tương phản WCAG AA của mọi cặp có chữ hoặc ranh giới điều khiển, ở cả hai chế độ (chữ thường 4,5:1; viền điều khiển, biểu tượng, vòng focus 3:1; chữ trên nền nhạt và trên nền trang cho bốn trạng thái); hai chế độ đủ cùng danh sách token; công thức tương phản đúng (21:1 và 1:1); Primary sáng khớp ui-guidelines.
- `tests/tokens/theme.test.ts` (18): `useTheme` (theo hệ thống, lựa chọn rõ ràng, lưu và khôi phục, giá trị lưu sai, theo dõi hệ thống chỉ khi ở "theo hệ thống", gỡ listener, storage bị chặn) và `public/theme-init.js` (cùng khoá, 8 tổ hợp lưu trữ x hệ thống, storage bị chặn).
- `tests/tokens/tailwind-palette.test.ts` (25): build thật trang thử với `global.css`, 16 class token phải sinh CSS, 9 class mặc định của Tailwind (`bg-red-500`, `text-blue-600`, `bg-white`, `text-2xl`, `rounded-3xl`, `shadow-2xl`...) không được sinh. Làm nốt phần hẹn ở 13.1.

### Kiểm tra (cục bộ)

`npm run lint`, `npm run type-check`, `npm run build` sạch; `npm run test:unit` **150 test đạt** (trước đó 32). `npm audit --omit=dev`: 0 lỗ hổng.

### Làm hỏng có chủ đích (22 phép, đều bị bắt)

Chữ phụ sáng quá nhạt; chữ phụ tối quá tối; viền điều khiển tối quá tối; warning sáng quá nhạt; `success-ink` tối quá tối; chữ nút primary tối là trắng; thiếu một token ở chế độ tối; Primary lệch khỏi `#2563EB`; bảng màu, thang chữ, bo góc, đổ bóng mặc định của Tailwind quay lại (4 phép); một token chưa ánh xạ; khoá lưu trữ lệch giữa `useTheme` và `theme-init.js` (hai phép); bỏ qua lựa chọn rõ ràng; nhận giá trị lưu sai; không gỡ listener; `setItem` ném lỗi khi storage bị chặn; không khôi phục lựa chọn đã lưu; `theme-init.js` bỏ qua hệ thống; `theme-init.js` nhận giá trị rác (lúc đầu lọt, đã bổ sung tổ hợp `garbage` + hệ thống tối).

### Quyết định nhỏ khi làm

- Token đổ bóng đặt tên `--elevation-*` (không phải `--shadow-*`) vì `--shadow-*` trong `@theme` là tên Tailwind; trùng tên sẽ tự tham chiếu vòng.
- `font-sans` đặt làm mặc định ở `body`; font hệ thống làm dự phòng.
- Tên font dự phòng viết chữ thường (`roboto`, `menlo`, `consolas`) theo `value-keyword-case`; tên font không phân biệt hoa thường.

### Chưa kiểm chứng

- CI (job Frontend, số test phải là 150). Chưa có ảnh: giao diện chưa có component; ảnh bắt đầu ở bước 13.3 và 13.8.
- Chưa xem tay trên trình duyệt (chưa có trang nào hiển thị token ngoài trang trống); xem ở playground bước 13.8.
