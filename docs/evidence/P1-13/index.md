# Bằng chứng P1-13 · Nền tảng giao diện

Trạng thái: **đang làm**. Bước 13.1 xong cục bộ (chờ commit và CI). Kế hoạch và quyết định: [p1-13-frontend-foundation-ke-hoach.md](../../plan/p1-13-frontend-foundation-ke-hoach.md).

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
- Test chặn bằng palette Tailwind tự động để bước 13.2 (khi hoàn thiện theme).

### Còn lưu ý

- `npm audit` (cả dev): 12 cảnh báo mức vừa nằm toàn ở công cụ phát triển (chuỗi `glob`/`minimatch`/`js-beautify` qua `@intlify/eslint-plugin-vue-i18n`, `typescript-eslint`, `@vue/test-utils`), không vào bản build. Cách sửa duy nhất là hạ cấp plugin i18n xuống 2.0.0 (thay đổi phá vỡ), nên không áp dụng; theo dõi bản vá.

### Chưa kiểm chứng

- CI job `Frontend` trên Ubuntu (npm ci, lint, type-check, test:unit đều phải xanh; số test phải là 32).
