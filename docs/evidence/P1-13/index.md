# Bằng chứng P1-13 · Nền tảng giao diện

Trạng thái: **đang làm**. Bước 13.1 xong: CI xanh ở 316b4ca và 3acd5b2 (32 test, đúng bằng máy local). Bước 13.2 xong: CI xanh ở 6189f48 (150 test frontend, 887 backend, đúng bằng máy local). Bước 13.3 xong: CI xanh ở 6ed08be (247 test frontend, 887 backend, đúng bằng máy local); user đã xem tay giao diện. Bước 13.4 xong: CI xanh ở 0a3e065 (333 test frontend, 887 backend, đúng bằng máy local); user đã xem tay giao diện. Bước 13.5 xong: CI xanh ở 6393872 (443 test frontend, 887 backend, đúng bằng máy local); user đã xem tay bảng và phân trang. Bước 13.5b (Playwright, ảnh tự sinh, axe) xong: CI xanh ở e1036f0 (443 test frontend, 887 backend). Bước 13.6 (client API, đăng nhập, workspace, quyền, `GET /me/permissions`) xong: CI xanh ở 03ed929 (616 test frontend, 903 backend, Docker Compose config). Bước 13.7 (khung giao diện: layout, thanh trên, thanh bên, menu theo quyền) xong cục bộ (chờ commit). Kế hoạch và quyết định: [p1-13-frontend-foundation-ke-hoach.md](../../plan/p1-13-frontend-foundation-ke-hoach.md).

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

- ~~CI (job Frontend, số test phải là 150)~~: đã xanh ở 6189f48. Chưa có ảnh: ảnh bắt đầu ở bước 13.8.
- Chưa xem tay trên trình duyệt (chưa có trang nào hiển thị token ngoài trang trống); xem ở playground bước 13.8.


## Bước 13.3 - Component nền nhóm form/hiển thị, trang xem trước

### Thay đổi

- 10 component: `ui/` BaseButton, BaseIconButton, BaseInput, BaseSelect, BaseTooltip, BaseBadge, BaseSkeleton, BaseTabs; `data-display/` BaseStatus, BaseAvatar. Icon là `lucide-vue-next`, không ký tự hay emoji.
  - **BaseButton:** bốn biến thể (primary, secondary, danger, ghost), ba cỡ, `loading` (vòng quay, `aria-busy`, không bấm được nên không gửi form hai lần), `disabled`, `iconOnly` (nút vuông), mặc định `type="button"`.
  - **BaseIconButton:** `aria-label` là bắt buộc (rule lint `local/icon-button-label`; vue-tsc không ánh xạ thuộc tính `aria-*` sang prop nên không thể bắt buộc bằng kiểu) và cũng là chữ của tooltip; dùng chung `BaseButton`.
  - **BaseInput:** nhãn nằm trên và gắn với ô nhập bằng `id` sinh tự động (`useId`), dấu `*` ẩn khỏi trình đọc màn hình kèm thuộc tính `required`, lỗi ngay dưới ô kèm biểu tượng và chữ (`role="alert"`, `aria-invalid`, `aria-describedby` trỏ tới lỗi và gợi ý), `disabled`, `readonly`, thuộc tính phụ chuyển vào ô nhập.
  - **BaseSelect** (`reka-ui`): chọn đơn, nhãn, lỗi, gợi ý, tuỳ chọn bị khoá; chưa có tìm kiếm trong danh sách (sẽ là `BaseCombobox` riêng khi cần).
  - **BaseTooltip** (`reka-ui`): hiện khi trỏ hoặc focus bàn phím, ẩn khi rời, blur, Escape.
  - **BaseTabs** (`reka-ui`): tab có thể khoá, mỗi panel là slot đặt theo giá trị tab, tab list có tên.
  - **BaseStatus:** chỉ biết năm biến thể (success, warning, danger, info, neutral), mỗi biến thể một biểu tượng riêng cạnh nhãn (màu không phải tín hiệu duy nhất). **Bảng ánh xạ nghiệp vụ nằm ở `src/types/status.ts`** (ACTIVE success, INVITED/PENDING info, SUSPENDED/LEAVE warning, EXPIRED/BLOCKED/TERMINATED danger, INACTIVE neutral; trạng thái lạ là neutral), không nằm trong component (theo góp ý của user: component dùng chung không chứa nghiệp vụ). Mã trạng thái lấy từ các ràng buộc `CHECK` của CSDL; một test bảo đảm mọi mã đều có biến thể và nhãn tiếng Việt.
  - **BaseAvatar:** ảnh hoặc chữ cái đầu của từ đầu và từ cuối, ảnh lỗi thì quay về chữ cái, đổi `src` thì thử lại.
  - **BaseBadge, BaseSkeleton** (ẩn khỏi trình đọc màn hình).
- **Token mới duy nhất:** `--danger-contrast` (chữ trên nút nguy hiểm; trắng ở chế độ sáng, navy ở chế độ tối vì danger tối là màu sáng). Nút hover dùng độ trong suốt (`hover:bg-primary/90`), không thêm token (góp ý của user). Cặp tương phản mới nằm trong `contrast.test.ts` và `design-system.md`.
- **Focus:** giữ quy tắc `:focus-visible` toàn cục làm mức nền (góp ý của user), thêm tiện ích `focus-ring` cho component; ghi trong `design-system.md` mục 6.
- **Trang xem trước** `/playground` (`PlaygroundPage.vue`): hiển thị mọi biến thể và trạng thái của 10 component và công tắc ba chế độ giao diện. Chỉ có khi `VITE_PLAYGROUND=true`; mặc định bật ở máy chủ dev (`npm run dev`) và tắt ở bản build (`vite.config.ts`). Test dựng bản build thật xác nhận trang và chunk của nó **không có** trong bản build mặc định và **có** khi bật cờ.
- **i18n sớm hơn kế hoạch:** để trang xem trước tuân quy tắc `no-raw-text` (user yêu cầu áp dụng cả playground), cài `vue-i18n` (đã duyệt) và dựng sẵn `src/i18n`, `src/locales/vi.json` ở bước này; bước 13.6 mở rộng. Thêm rule `@intlify/vue-i18n/no-missing-keys` (khoá không có trong `vi.json` là lỗi lint) và `label-has-for` chấp nhận `for` gắn với `id` sinh tự động.
- Gói mới (đã duyệt): `reka-ui` 2.11.0, `vue-i18n` 11.4.20; ghim phiên bản.
- Cấu hình lint: tắt các quy tắc chỉ về bố cục thẻ/thuộc tính (`max-attributes-per-line`, `*-content-newline`, `require-default-prop`) vì dự án không có công cụ định dạng; `nesting-selector-no-missing-scoping-root` tắt cho cú pháp `@utility` của Tailwind.

### Test mới (97; tổng 247)

BaseButton 16, BaseIconButton 7, BaseInput 11, BaseSelect 11, BaseTooltip 5, BaseTabs 7, Badge/Status/trạng thái/Avatar/Skeleton 30, trang xem trước 5, bản build có/không có playground 2, thêm 1 mẫu vi phạm (khoá dịch thiếu) vào test lint và 2 cặp tương phản cho `--danger-contrast`. Mỗi component được kiểm các trạng thái mặc định, biến thể, disabled, loading, lỗi, nhãn truy cập và lớp focus.

### Kiểm tra (cục bộ)

`npm run lint`, `npm run type-check`, `npm run build` sạch; `npm run test:unit` **247 test đạt** (trước đó 150; ước lượng trước 220 đến 280). `npm audit --omit=dev`: 0 lỗ hổng.

### Làm hỏng có chủ đích (33 phép)

- **Bị bắt (29):** nút đang tải vẫn bấm được; bỏ `aria-busy`; chữ nút danger dùng token sai; bỏ lớp focus; kiểu mặc định thành `submit`; nút biểu tượng không vuông; tooltip rỗng; lỗi ô nhập không được mô tả, không `role="alert"`, mất `aria-invalid`; dấu `*` bị đọc to; nhãn không gắn với ô; select mất `aria-invalid`; tuỳ chọn khoá vẫn chọn được; tab khoá vẫn chọn được; tab list không tên; skeleton bị đọc to; biểu tượng warning trùng info; avatar không thử lại ảnh mới, lấy chữ cái từ hai, giữ ảnh lỗi; ACTIVE sai màu; thiếu LEAVE; trạng thái lạ thành danger; thiếu nhãn tiếng Việt; playground luôn có route; bản build có playground; chữ nút danger tối là trắng.
- **Không bị bắt (4), đều tương đương:** `if (!inert) emit('click')` trong `BaseButton` thừa vì nút `disabled` gốc không phát click; đã bỏ đoạn đó và để `@click` của cha chuyển thẳng vào nút (đã chạy lại bộ test). Ba phép còn lại bỏ `aria-hidden="true"` tường minh khỏi biểu tượng hoặc bỏ kiểm tra kiểu chuỗi: `lucide-vue-next` tự đặt `aria-hidden="true"` khi biểu tượng không có nhãn, và giá trị `reka-ui` luôn là chuỗi, nên kết quả không đổi; giữ nguyên mã vì rõ ý.

### Quyết định nhỏ khi làm

- vue-tsc không ánh xạ `aria-label` thành prop `ariaLabel`, nên `BaseIconButton` đọc `aria-label` từ thuộc tính chuyển vào; `BaseTabs` dùng prop `label` (rule lint chỉ áp cho nút biểu tượng).
- Test dùng `tests/setup.ts` bù `ResizeObserver`, `scrollIntoView` và pointer capture cho jsdom khi chạy `reka-ui`.
- Phím mũi tên giữa các tab do `reka-ui` quản lý; trong jsdom không điều khiển được focus cuộn, nên test chỉ kiểm tab được kích hoạt khi nhận focus; Playwright kiểm phím mũi tên thật ở bước 13.8.
- `reka-ui` Tabs không đặt `aria-controls` trên tab; panel có `aria-labelledby`. axe chạy ở 13.8 sẽ xác nhận có đủ hay không.
- Dùng `disabled` gốc của nút cho trạng thái khoá và đang tải; tooltip của nút khoá (không nhận focus) sẽ không hiện bằng bàn phím, chấp nhận ở bước này.

### Chưa kiểm chứng

- ~~CI (job Frontend, số test phải là 247)~~: đã xanh ở 6ed08be (Frontend 247, Backend 887).
- **Xem tay (14/11, do user thực hiện, ảnh do user chụp để review, chưa nằm trong repo):** user xem `/playground` ở chế độ sáng và tối, báo giao diện đạt (khoảng cách, chữ, viền, focus, lỗi); phát hiện hai mũi tên cuộn dọc cạnh hàng tab (`BaseTabs`: `overflow-x-auto` làm `overflow-y` thành `auto`), sẽ sửa bằng `overflow-y-hidden` ở đầu bước 13.4. Phần dưới là ghi chú ban đầu của phiên làm việc (không mở được trình duyệt):
- **Chưa xem tay giao diện trên trình duyệt** và chưa có ảnh: môi trường này không mở được trình duyệt, Playwright thuộc bước 13.8. Cần xem `/playground` bằng `npm run dev` ở sáng/tối, 375px và 1280px; cụ thể kiểm bóng đổ ở chế độ tối (góp ý của user), khoảng cách và focus.


## Bước 13.4 - Hộp thoại, ngăn kéo, menu, xác nhận, thông báo, vùng tải, trạng thái trống

### Thay đổi

- **Sửa lỗi 13.3:** `BaseTabs` thêm `overflow-y-hidden` (thanh cuộn dọc nhỏ cạnh hàng tab do `overflow-x-auto` kéo theo `overflow-y: auto` và gạch chân `-mb-px` cao hơn khung nửa pixel); có test.
- **Component mới:**
  - `ui/BaseDialog`, `ui/BaseDrawer` (`side` trái hoặc phải; trái cho menu điện thoại ở 13.7, phải cho chi tiết, sửa nhanh, bộ lọc), `ui/BaseDropdown` (`reka-ui`): tiêu đề là `DialogTitle` (đặt `aria-labelledby`), mô tả tuỳ chọn, nút đóng có tên truy cập truyền qua prop `closeLabel` (không chữ cứng), slot `footer`; Dialog có `closeOnOverlay` và ba cỡ.
  - `feedback/ConfirmDialog` (`alertdialog`: focus vào nút Huỷ, Escape huỷ, bấm nền **không** đóng, nút xác nhận đỏ khi `danger`, trạng thái `loading`), `feedback/ConfirmHost` (gắn một lần ở `App.vue`), `feedback/ToastContainer` + `feedback/ToastItem`, `feedback/LoadingOverlay` (bọc một vùng; nội dung bên dưới `inert`, `aria-busy`, nhãn đọc được, `rounded-[inherit]`), `data-display/EmptyState` (icon, tiêu đề, mô tả, slot hành động).
- **Composable:** `useConfirm()` (`confirm()` trả `Promise<boolean>`, thay hẳn `window.confirm()`) và `useToast()` + store (kéo từ 13.6 sang 13.4 theo quyết định của user). Câu hỏi bị trả lời "không" khi có câu hỏi mới, khi `ConfirmHost` bị gỡ và khi đổi trang (`router.afterEach(cancelPendingConfirm)` đặt ngay trong `app/router/index.ts`), nên Promise không treo (góp ý của user).
- **Thông báo:** bốn loại, thành công và thông tin là `status`, cảnh báo và lỗi là `alert`, mỗi loại có icon riêng; tự đóng sau 4 giây (cảnh báo 6, lỗi 8), `duration: 0` thì giữ đến khi đóng tay; tạm dừng khi trỏ chuột hoặc focus bàn phím vào rồi chạy tiếp với thời gian còn lại; tối đa 5 (bỏ cái cũ nhất). `ToastContainer` ở `z-60` trên hộp thoại `z-50` (góp ý của user). Dòng lint `no-static-element-interactions` được tắt có chủ đích đúng một dòng ở `ToastItem` (tay nghe chỉ để tạm dừng bộ đếm, không phải điều khiển).
- Mọi lớp nổi có `border border-line` kèm bóng đổ (góp ý của user về chế độ tối). `design-system.md` thêm mục 9 (thứ tự lớp, viền, hành vi chung, xác nhận, thông báo).
- `/playground` thêm phần hộp thoại, hai ngăn kéo, menu, hộp xác nhận (hiện kết quả), bốn loại thông báo, vùng tải bật tắt và trạng thái trống; `vi.json` thêm khoá `common.*` và `playground.*`.
- Không thêm gói mới (`reka-ui` đã cài ở 13.3).

### Test mới (86; tổng 333)

`overlays.test.ts` 37 (Dialog và Drawer dùng chung 9 ca: đóng khi chưa mở, tên theo tiêu đề, mô tả, nội dung và footer, nút đóng có tên, Escape đóng và trả focus, focus vào trong, nền, `z-50`, viền; Dialog: bấm nền, `closeOnOverlay`, ba cỡ, khoá cuộn nền; Drawer: hai hướng và mặc định; Dropdown: 8 ca), `feedback.test.ts` 48 (ConfirmDialog 10, `useConfirm` + host 11 gồm câu hỏi mới thay câu cũ, đổi trang, host bị gỡ; `useToast` 6; `ToastContainer` 15 gồm tạm dừng bằng chuột và bàn phím với đồng hồ giả; LoadingOverlay 5; EmptyState 4), 1 ca `BaseTabs`, playground cập nhật 13 tiêu đề.

### Kiểm tra (cục bộ)

`npm run lint`, `npm run type-check`, `npm run build` sạch; `npm run test:unit` **333 test đạt** (trước đó 247; ước lượng trước 330 đến 370). `npm audit --omit=dev`: 0 lỗ hổng.

### Làm hỏng có chủ đích (41 phép, 40 bị bắt)

Tabs có lại thanh cuộn dọc; Dialog bỏ qua `closeOnOverlay`, tiêu đề không phải tiêu đề, nút đóng không tên, `z-index` sai, mất viền, cỡ md sai; Drawer trái nằm bên phải, hướng mặc định sai, nút đóng không tên; Dropdown cho chọn mục khoá, phát tên thay vì giá trị, mục nguy hiểm không tô màu, mất viền; ConfirmDialog không bao giờ đỏ, Escape không huỷ, nút Huỷ dùng được khi đang tải; `useConfirm` để câu cũ treo, không xoá câu hỏi sau khi trả lời; `ConfirmHost` bị gỡ vẫn để Promise treo, nhãn Huỷ mặc định sai; toast không giới hạn, lỗi chỉ 3 giây, id trùng, chuột hoặc focus không tạm dừng, tiếp tục từ đầu thay vì thời gian còn lại, toast giữ lâu vẫn tự đóng, lỗi không đọc là `alert`, nút đóng không hoạt động, vùng nằm dưới hộp thoại, vùng không tên; LoadingOverlay không `inert`, góc lồi, không `aria-busy`, không đọc nhãn; EmptyState tiêu đề không phải heading, bỏ qua icon riêng; đổi trang không huỷ câu hỏi.

- **Bị bắt ban đầu nhưng yếu, đã bổ sung test rồi bắt:** toast dưới hộp thoại (phép đầu tiên sửa nhầm dòng chú thích; chạy lại đúng lớp), icon riêng của EmptyState (so với icon mặc định cùng họ `lucide`, đổi sang so tên `lucide-inbox` và `lucide-users`), đổi trang huỷ câu hỏi (dây nối ở `main.ts` không có test; chuyển vào `app/router/index.ts` và thêm test điều hướng thật).
- **Không bị bắt (1):** bỏ `@open-auto-focus` của ConfirmDialog (focus vào Huỷ). `reka-ui` mặc định đưa focus vào phần tử có thể focus đầu tiên, và Huỷ đang đứng trước; giữ đoạn mã tường minh để vẫn đúng khi đổi thứ tự nút.

### Quyết định nhỏ khi làm

- Trong jsdom `reka-ui` chỉ phản ứng với Escape sau lần bấm chuột đầu tiên bên trong lớp (người dùng thật luôn đã bấm hoặc gõ phím để mở); test dùng hàm hỗ trợ bấm trước rồi gửi Escape ở `window`. Playwright kiểm Escape thật ở 13.8.
- `useToast().toasts` và `useConfirm().pending` là ref chỉ đọc (trong template tự bỏ `.value`).
- `ConfirmDialog` dùng `AlertDialog` của `reka-ui`: bấm nền không đóng là hành vi của loại hộp này, chọn có chủ đích cho thao tác nguy hiểm.
- `LoadingOverlay` bọc nội dung bằng slot (không phủ lên phần tử cha tuỳ ý) để tự đặt `inert` và `aria-busy` được.

### Chưa kiểm chứng

- ~~CI (job Frontend, số test phải là 333)~~: đã xanh ở 0a3e065 (Frontend 333, Backend 887). User đã xem tay `/playground` (16/11): Tabs hết mũi tên cuộn dọc; vùng tải, trạng thái trống ổn; các lớp đang mở (hộp thoại, ngăn kéo, toast) chưa được bấm thử.
- Chưa xem tay ở trình duyệt: cần xem `/playground` (hộp thoại, hai ngăn kéo, menu, xác nhận, bốn thông báo, vùng tải, trạng thái trống) ở sáng/tối và 375px; đặc biệt viền lớp nổi ở chế độ tối, toast trên hộp thoại, bố cục ngăn kéo trên màn hẹp, và tooltip trên nút khoá.

## Bước 13.5 - Bảng và phân trang (trạng thái trên URL)

### Thay đổi

- **`data-display/BaseTable`:** thẻ `<table>` thật (caption ẩn, `scope="col"`, ô nêu tên dòng là `<th scope="row">`), không tự lấy dữ liệu. Cột khai báo bằng `TableColumn` (`src/types/table.ts`: `sortable`, `align`, `sticky`, `rowHeader`, `hideLabel`); ô tuỳ biến bằng slot `cell-<key>` với `{ row, value }`.
  - **Trạng thái:** khung chờ (5 dòng, lần tải đầu) > lỗi (dùng `EmptyState`, nút Thử lại phát `retry`) > trống (chữ tuỳ chỉnh, slot `empty-action`) > dòng; tải lại khi đã có dòng thì giữ dòng và phủ `LoadingOverlay`. Tiêu đề cột luôn hiện.
  - **Sắp xếp:** nút thật trong tiêu đề, `aria-sort`, icon ẩn khỏi trình đọc; `v-model:sort` theo cú pháp API (`-created_at,name`).
  - **Chọn dòng (theo góp ý của user, giữ cột checkbox sẵn):** `selectable` + `v-model:selected` (danh sách khoá), ô chọn tất cả chỉ tác động dòng của trang đang xem và giữ phần đã chọn ở trang khác, trạng thái lưng chừng khi chọn một phần; nhãn truy cập cho từng ô (`rowLabel`). Thanh thao tác hàng loạt để module tự đặt.
  - **Điện thoại 375px:** khung `overflow-x-auto` riêng; cột đầu `sticky` có nền riêng, vạch ngăn, `max-w-40` ở màn hẹp; khi có checkbox thì cả hai cùng cố định (`left-0` và `left-10`).
  - **Cột hành động:** `align: 'right'`, `hideLabel`, nút `BaseIconButton` qua slot.
- **`data-display/BasePagination`:** đọc `page`, `perPage`, `total` (khớp `meta` của API), "Hiển thị x–y trên N", Trước/Sau (khoá ở đầu và cuối), "Trang a / b" đọc lịch sự, chọn 10/20/50/100 dòng (khớp mặc định 20, tối đa 100 của API).
- **`composables/useTableQuery`:** trang, số dòng, sắp xếp, bộ lọc trên URL theo tên của API (`page`, `per_page`, `sort`, `filter[x]`); giá trị sai rơi về mặc định (không báo lỗi), danh sách cột và bộ lọc cho phép tuỳ chọn; đổi lọc, sắp xếp hay số dòng thì về trang 1; không ghi giá trị mặc định lên URL, giữ các khoá không thuộc bảng; `apiParams` đủ tham số để gửi API; nút Back/Forward tự cập nhật vì đọc thẳng `route.query`.
- **`utils/tableSort`:** `parseSort`, `directionOf`, `isValidSort`, `nextSort`.
- `/playground` thêm mục "Bảng và phân trang": 53 nhân viên mẫu, lọc theo trạng thái, sắp xếp, phân trang chạy thật trên URL, chọn dòng, nút đổi trạng thái (có dữ liệu, đang tải, lỗi, trống). `vi.json` thêm khoá `pagination.*`, `table.*`, `playground.table*`. `design-system.md` thêm mục 10.
- Không thêm gói mới (đã chốt không dùng `@tanstack/vue-table`).

### Quyết định nhỏ khi làm

- **Không có trạng thái "bỏ sắp xếp":** API đọc `sort` rỗng là thứ tự mặc định (Laravel đổi chuỗi rỗng thành null), nên vòng bấm là tăng, giảm, về mặc định (`defaultSort`, phải khớp mặc định của API); nếu mặc định đã là trạng thái sắp tới thì đảo chiều, để cột mặc định không bị kẹt. Đây là điều chỉnh so với đề xuất ban đầu ("tăng, giảm, bỏ").
- Bấm một cột thay cả chuỗi sắp xếp bằng cột đó; URL vẫn đọc và hiển thị được chuỗi nhiều cột (`aria-sort` ở từng cột).
- `BaseTable` và `BasePagination` dùng `vue-i18n` trực tiếp cho chữ cố định (ít prop hơn); chữ theo ngữ cảnh (tiêu đề trống, mô tả, nhãn bảng) vẫn nhận qua prop.
- Trang vượt quá số trang (URL `page=99`) để trang cha xử lý (API trả danh sách rỗng, bảng hiện trạng thái trống); chưa tự kẹp về trang cuối.
- Bốn điều kiện thừa bị bỏ sau khi làm hỏng có chủ đích cho thấy chúng không đổi kết quả: `total === 0 ? 0` trong khoảng "từ" (tổng bằng 0 thì giao diện hiện "Không có bản ghi", không dùng khoảng), `!loading` trong `showEmpty` (khung chờ đứng trước trong template), hàm chặn trang ngoài khoảng trong `BasePagination` (nút đã khoá), `field.startsWith('-')` trong `isValidSort` (danh sách cho phép đã loại).

### Test mới (110; tổng 443)

`tableSort.test.ts` 12, `useTableQuery.test.ts` 35 (đọc URL: mặc định, giá trị sai, danh sách cho phép, khoá lặp; ghi URL: về trang 1, bỏ mặc định, giữ khoá lạ, reset, Back, tải lại; `apiParams`), `BasePagination.test.ts` 15, `BaseTable.test.ts` 46 (cấu trúc, sắp xếp, chọn dòng, trạng thái, màn hẹp), `playground.test.ts` +2 (trang đầu của 53 người; trang, sắp xếp, bộ lọc nằm trên URL).

### Kiểm tra (cục bộ)

`npm run lint`, `npm run type-check`, `npm run build` sạch; `npm run test:unit` **443 test đạt** (trước đó 333; ước lượng trước 390 đến 415, vượt vì các ca `it.each` của giá trị URL sai). `npm audit --omit=dev`: 0 lỗ hổng.

### Làm hỏng có chủ đích (43 phép: 36 bị bắt ngay, 3 bắt sau khi bổ sung test, 4 là điều kiện thừa đã gỡ)

- Bị bắt ngay: `aria-sort` đảo chiều; khung chờ cả khi đã có dòng; dòng cũ nằm cạnh lỗi; `colspan` của trạng thái trống bỏ qua cột checkbox; chọn tất cả xoá cả dòng ở trang khác; lưng chừng khi đã chọn hết; ô chọn tất cả vẫn bật khi không có dòng; cột cố định đè lên cột checkbox; ô nêu tên dòng thành `td`; khung chờ bỏ qua cột checkbox; bỏ qua `defaultSort`; bỏ qua `rowLabel`; nút Thử lại không làm gì; nền cột cố định trong suốt; cột checkbox luôn cố định; dòng được chọn không đánh dấu; số trang làm tròn xuống; khoảng "từ" lệch một; khoảng "đến" vượt tổng; bỏ chặn phát lại cùng số dòng; Sau vẫn bật ở trang cuối; `page=0` được nhận; mọi số dòng được nhận; trang 1 luôn ghi lên URL; đổi số dòng, sắp xếp hay bộ lọc không về trang 1; mất khoá không thuộc bảng; gửi `sort` rỗng; bỏ qua danh sách cột và bộ lọc cho phép; trang không được chuẩn hoá; ghi cả sắp xếp mặc định; không đảo chiều ở mặc định; cột lặp được nhận; giảm không quay về mặc định.
- **Bị bỏ lọt ban đầu, đã bổ sung test rồi bắt (3):** lỗi thắng trạng thái đang tải (thêm ca thử lại giữ dòng khi đang tải), `colspan` của trạng thái lỗi bỏ qua cột checkbox, tiêu đề ẩn của cột sắp xếp được hiện ra.
- **Tương đương, đã gỡ điều kiện thừa (4):** xem "Quyết định nhỏ khi làm".

### Chưa kiểm chứng

- ~~CI (job Frontend, số test phải là 443)~~: đã xanh ở 6393872 (Frontend 443, Backend 887). User đã xem tay bảng và phân trang ở `/playground` (cột cố định, vạch ngăn, nhãn trạng thái amber, thanh phân trang).
- Chưa xem tay ở trình duyệt: cần xem mục "Bảng và phân trang" ở `/playground` (sáng/tối, 375px và 1280px): cột tên cố định khi cuộn ngang và nền của nó khi rê chuột hoặc chọn dòng, vạch ngăn cột cố định, Back/Forward và F5 giữ trang, sắp xếp, bộ lọc; ô chọn tất cả ở trạng thái lưng chừng; thanh phân trang khi bị gập dòng ở 375px.
- Bàn phím và trình đọc màn hình (nút tiêu đề cột, `aria-sort`, vòng chọn) chỉ kiểm thật ở 13.8 (Playwright, axe).

## Bước 13.5b - Playwright và ảnh bằng chứng tự sinh (làm sớm từ 13.8)

### Thay đổi

- **Gói (ghim đúng phiên bản, không `^`/`~`, đã duyệt trong kế hoạch):** `@playwright/test` 1.65.1, `@axe-core/playwright` 4.14.0 (`devDependencies`). `npx playwright install chromium` tải được bình thường trên máy này nên **không cần** `channel: 'msedge'`. `npm audit --omit=dev`: 0 lỗ hổng.
- **`playwright.config.ts`:** thư mục `tests/e2e`; bốn dự án theo khung nhìn `mobile` 375×667, `tablet` 768×1024, `desktop` 1280×800, `wide` 1920×1080; `webServer` chạy `npm run dev -- --port 5173 --strictPort` với `VITE_PLAYGROUND=true`, dùng lại server có sẵn khi không ở CI. Thêm vào `tsconfig.node.json`. Script `npm run test:e2e`.
- **`tests/e2e/playground.spec.ts` (36 ca định nghĩa, 15 chạy, 21 bỏ qua theo thiết kế):**
  - **Ảnh bằng chứng (6):** sáng ở 375, 768, 1280, 1920; tối ở 375 và 1280. Ghi vào `docs/evidence/P1-13/screenshots/playground/playground-<rộng>-<sáng|tối>.png` (cả trang) và cắt thành các phần cao 1400px ở `screenshots/playground/parts/` (ảnh cả trang rất dài nên bị thu nhỏ khi mở xem; phần cắt đọc được ở cỡ thật). Mỗi lần chụp kiểm `data-theme` của `<html>` đúng chế độ và `reducedMotion` để ảnh ổn định. Không dùng `toHaveScreenshot`.
  - **Hành vi thật (desktop, 5):** phím mũi tên chuyển thẻ (phải rồi trái, focus và `aria-selected` đi theo, nội dung thẻ đổi); Escape đóng hộp thoại, ngăn kéo phải, ngăn kéo trái **và trả focus về nút đã mở**; hộp xác nhận: focus vào Huỷ, bấm nền không đóng, Escape huỷ.
  - **axe (4):** trang `/playground` ở sáng và tối, desktop và điện thoại, thẻ WCAG 2.0/2.1 A và AA; không được có vi phạm `critical` hay `serious`.
- Hai việc kế hoạch ghi "chưa kiểm chứng" từ 13.4 nay đã kiểm bằng trình duyệt thật: Escape và trả focus của Dialog/Drawer (đạt), phím mũi tên của Tabs (đạt).

### Kiểm tra

`npm run test:e2e` **15 đạt, 21 bỏ qua** (headless, ~4 giây); `npm run lint`, `type-check`, `test:unit` (443) vẫn xanh. Chứng minh axe không chạy suông: tạm đổi màu tiêu đề `EmptyState` sang màu nền thì cả hai ca axe desktop báo `color-contrast (serious)` ở thẻ `h3`; đã hoàn lại.

### Xem ảnh (16/11, do Claude đọc từng phần)

Mới xem hai phần (điện thoại tối, phần cuối bảng và phân trang; desktop sáng, phần cuối bảng): hàng bảng, cột tên cố định có vạch ngăn, nhãn trạng thái, thanh phân trang, trạng thái trống đều ổn. Các phần còn lại chưa xem; sẽ xem theo từng bước tiếp theo và ở 13.8.

### Chưa kiểm chứng

- ~~CI của 13.5b~~: đã xanh ở e1036f0 (Frontend 443, Backend 887).
- CI chưa chạy bước e2e: job Frontend của CI chỉ chạy `lint`, `type-check`, `test:unit`. Thêm `npm run test:e2e` vào CI (cần cài Chromium và các thư viện hệ thống ở runner) để cuối 13.8.
- Ảnh ở thư mục `screenshots/playground/` được tạo lại mỗi lần chạy `test:e2e`, nên lệch dòng giữa các lần chạy nếu giao diện đổi: cần chạy lại và commit khi sửa giao diện.

## Bước 13.6 - Client API, đăng nhập, workspace, quyền (và `GET /me/permissions`)

### Backend

- **`GET /api/v1/me/permissions`** (`Modules/Authorization`, `MyPermissionsController`): middleware `auth:sanctum`, `human`, `tenant`, **không** có `permission:` (mọi thành viên `ACTIVE` đều đọc được quyền của chính mình; người ngoài nhận 403 `not_a_member` từ `tenant`). Trả `{ data: { permissions: { "<mã quyền>": "<scope>" }, is_owner } }` từ `PermissionChecker::effective()` (owner có toàn bộ catalog ở `TENANT`), sắp theo mã, `permissions` luôn là **đối tượng** (`{}` khi không có vai trò, không phải `[]`), `Cache-Control: no-store`. Có trong Scribe (`@group Permissions`) và hợp đồng OpenAPI.
- **CORS:** thêm `Retry-After` vào `exposed_headers` để trình duyệt đọc được thời gian chờ của 429 khi SPA và API khác origin.
- **Test Pest mới (16; tổng 903, trước đó 887):** `tests/Auth/MyPermissionsTest.php` (owner có đủ catalog ở TENANT và `is_owner`; admin so với member; quyền công bố khớp quyết định thật của `GET /roles` và `POST /roles` cho admin, member và không vai trò; `{}` thay vì `[]`; cộng quyền nhiều vai trò; đổi vai trò thấy ngay ở lần gọi sau; chỉ đọc theo workspace của header; người ngoài 403; thiếu workspace 400; chưa đăng nhập 401; token tích hợp 403; phiên cookie; `no-store`) và 1 ca CORS ở `SecurityBaselineTest`. `composer lint` (Pint, PHPStan, Deptrac) và nhóm `contract` xanh.

### Frontend

- **`services/http` (`createHttpClient`, mặc định `http`):** `fetch` cùng origin tới `/api/v1`, cookie phiên (không giữ token trong JS). Ghi: lấy CSRF cookie nếu chưa có (song song dùng chung một lượt), gắn `X-XSRF-TOKEN` đã giải mã; **419 thì lấy cookie mới và gửi lại đúng một lần**. Gắn `X-Tenant-ID` (trừ yêu cầu `tenantless`: đăng nhập, `/me`, `/workspaces`), `X-Request-ID`, `Accept`. Lỗi thành `ApiError { status, code, message, fields, retryAfter, requestId }` (lỗi mạng là status 0, `network_error`; 204 trả `undefined`; AbortError đi qua nguyên vẹn). Móc theo loại lỗi: 401, 403 `not_a_member`, 403 `forbidden`, 400 `tenant_not_identified`, 429, 5xx và mạng; 422 và 409 để màn hình tự xử lý; `silent` tắt móc. Vite proxy thêm `/sanctum`.
- **`services/api/auth.ts`:** `me`, `login`, `logout`, `workspaces`, `myPermissions`; kiểu ở `types/auth.ts`.
- **`useAuth`** (Pinia): `unknown`, `guest`, `authed`; `bootstrap()` hỏi `/me` đúng một lần (401 là "chưa ai đăng nhập", lỗi khác cũng về `guest`, lỗi lập trình thì ném ra), `login`, `logout` (đăng xuất cục bộ kể cả khi gọi máy chủ lỗi; quên workspace đã nhớ), `clear` (401 ở bất cứ đâu; giữ workspace đã nhớ cho cùng người quay lại).
- **`useTenant`:** danh sách workspace, chỉ cho chọn workspace `ACTIVE` mà tư cách thành viên cũng `ACTIVE`; nhớ lựa chọn ở `localStorage` (`nexus.tenant`, không phải bí mật); chỉ có một workspace thì tự chọn; lựa chọn đã nhớ mà không còn hợp lệ thì bỏ; `select`, `forget`, `reset`.
- **`usePermission`:** `can`, `scopeOf`, `covers` (DEPARTMENT phủ TEAM), `canAny`, `canAll`, `load({ force })`, `reset`. **Mặc định từ chối** (bản đồ rỗng đến khi có câu trả lời), không nhận tên có sẵn trên mọi đối tượng (`constructor`, `__proto__`); đổi workspace thì **xoá ngay (đồng bộ)** rồi đọc quyền mới, bỏ câu trả lời của workspace cũ; làm mới sau 403 giữ quyền cũ đến khi có quyền mới.
- **Router:** `meta.access` (`public`, `guest`, `user`, `tenant` là mặc định) và `meta.permission` (một mã hoặc nhiều mã, đủ một trong số đó); guard (`app/router/guards.ts`) chờ biết ai đăng nhập, workspace và quyền **trước khi** hiện trang; chuyển về `/login`, `/workspaces` hoặc `/403` kèm `redirect`; `safeRedirect` chỉ nhận đường dẫn nội bộ. Các trang khung `PlaceholderPage` cho `/login`, `/forgot-password`, `/reset-password`, `/workspaces`, `/403`, 404 (giao diện thật ở P1-14).
- **`app/setupHttp.ts`:** nối móc với phần còn lại: 401 thì xoá người dùng và về đăng nhập (bỏ qua 401 của `/me` đầu tiên và trang công khai), `not_a_member` hoặc `tenant_not_identified` thì quên workspace và về chọn, 403 thì thông báo và đọc lại quyền, 429 thì cảnh báo kèm số giây, 5xx và mạng thì báo lỗi; đổi workspace thì huỷ và xoá cache vue-query; đăng xuất thì xoá cache. `main.ts` dựng `QueryClient` chỉ thử lại lỗi 5xx.
- Không thêm gói mới. `vi.json` thêm khoá `errors.*`, `shell.*`.

### Test mới (173; tổng 616)

`http.test.ts` 51 (cơ bản, tiêu đề workspace, CSRF kể cả 419 và dùng chung, lỗi, móc, Retry-After), `useAuth.test.ts` 12, `useTenant.test.ts` 18, `usePermission.test.ts` 25 (mặc định từ chối, tên có sẵn trên đối tượng, phủ scope, đổi workspace, câu trả lời cũ), `guards.test.ts` 27, `setupHttp.test.ts` 21 (móc với mạng giả), `redirect.test.ts` 19.

### Kiểm tra (cục bộ)

- Frontend: `npm run lint`, `type-check`, `build` sạch; `test:unit` **616 đạt** (trước đó 443; ước lượng 80 đến 100, vượt vì các ca `it.each`); `test:e2e` 15 đạt; `npm audit --omit=dev` 0 lỗ hổng.
- Backend: `pest` **903 đạt**; `composer lint` và nhóm `contract` xanh.

### Làm hỏng có chủ đích (64 phép trên mã frontend)

- Bị bắt ngay (60), gồm: không lấy CSRF trước khi ghi; không gửi lại sau 419; token không giải mã; so tên cookie theo đuôi; CSRF không dùng chung; `not_a_member` đi nhầm sang `forbidden`; mọi 400 coi là workspace sai; lỗi mạng không móc; `silent` bị bỏ qua; AbortError thành lỗi mạng; `Retry-After` không kiểm; chọn workspace cũ đã đóng; tự chọn khi có nhiều; thành viên chỉ được mời vẫn "đủ điều kiện"; `select` nhận bất kỳ; tải workspace không dùng chung; tải lỗi mà trông như xong; tên có sẵn trên đối tượng được nhận; dùng câu trả lời cũ của workspace khác; làm mới khoá hết quyền; đổi workspace giữ quyền cũ; xoá không đồng bộ; scope không phủ chính nó; luôn đọc lại; tải không dùng chung; tải khi không có workspace; nuốt lỗi lập trình; không quên workspace khi đăng xuất; `bootstrap` hỏi lại; trang công khai cũng hỏi ai đăng nhập; trang đăng nhập mở cho người đã đăng nhập; khách vào được trang cần người dùng; trang `user` đi tải workspace; không tải workspace hoặc quyền; "một trong" thành "tất cả"; nhớ cả đích là trang chủ; không nhận ra phiên hết hạn hoặc workspace bị từ chối; 401 đầu tiên xoá phiên; chuyển trang công khai; `not_a_member` giữ workspace; 403 không đọc lại quyền hoặc không báo; sai chữ 429 hoặc 5xx; cache giữ khi đổi workspace; truy vấn không bị huỷ; cache xoá cả khi đăng nhập; tiêu đề workspace không bao giờ gửi; `redirect` nhận `//` hoặc dấu `\` hoặc đường dẫn tương đối hoặc mảng.
- **Bị bỏ lọt ban đầu, đã bổ sung test rồi bắt (2):** gửi token CSRF cả khi đọc (thêm ca "đọc không gửi token dù có cookie"), guard không nhận ra workspace bị từ chối giữa chừng (câu trả lời từ chối đến sau khi guard đã thấy workspace; nâng test cho đúng thứ tự).
- **Tương đương, đã gỡ điều kiện thừa (2):** `status === 'ready'` trong `can()` (bản đồ rỗng đến khi có câu trả lời nên không đổi kết quả) và lời gọi `usePermission().reset()` trong `useAuth.clear()` (đặt lại workspace đã làm kho quyền tự xoá qua theo dõi đồng bộ).
- Một phép (`user page loads workspaces`) làm vòng chuyển hướng vô hạn nên vitest treo; đã tính là bị bắt (treo là thất bại) và chương trình chạy thử được sửa để tự dừng sau 90 giây.

### Chưa kiểm chứng

- CI: **đã xanh ở 03ed929** (Frontend 616 test, 28 file; Backend 903 test, 4343 assertion; Docker Compose config), đúng bằng máy local.
- Chưa chạy với backend thật: cookie, CSRF, 419 và 429 mới thử trên mạng giả và trên test Pest từng đầu. Cần thử tay đăng nhập thật khi P1-14 có màn hình, hoặc chạy `npm run dev` cùng backend và gọi `http` từ console.
- Cookie `XSRF-TOKEN` phụ thuộc cấu hình `SESSION_DOMAIN` và `SANCTUM_STATEFUL_DOMAINS` ở môi trường triển khai: chưa kiểm.
- Chưa có màn hình thật cho `/login`, `/workspaces`, `/403` (P1-14).

## Bước 13.7 - Khung giao diện: layout, thanh trên, thanh bên, menu theo quyền

### Thay đổi

- **Chọn khung theo route:** `meta.layout` (`app`, `platform`, `auth`; không có thì trang để trần như các trang xem trước) và `App.vue` đặt trang vào khung đó; khung giữ nguyên khi chuyển giữa hai trang cùng khung nên thanh bên không bị dựng lại. Route nhóm: `/` ở `app`; `/login`, `/forgot-password`, `/reset-password`, `/workspaces`, `/403`, 404 ở `auth`. (Cách dùng route cha có đường dẫn rỗng đã bị bỏ: test route phát hiện `/` khớp luôn khung `auth`.)
- **`AppShell`** (thuần hiển thị, không biết kho): liên kết "Chuyển đến nội dung chính" ở đầu trang (chuyển focus vào `<main id="main-content" tabindex="-1">`, không để trình duyệt nhảy hash), topbar 64px (`--topbar-height`), thanh bên 256px mở và 72px thu gọn (`--sidebar-width`, `--sidebar-width-collapsed`) từ 1024px, Drawer trái dưới 1024px (đóng khi chuyển trang, Escape đóng và trả focus về nút).
- **`AppLayout`** nối `AppShell` với `useAuth`, `useTenant`, `usePermission`: menu lọc bằng `canAny`, danh sách workspace chỉ gồm workspace đủ điều kiện, đổi workspace thì chọn rồi về trang chủ (cache và quyền đã tự đổi theo `setupHttp`/`usePermission`), đăng xuất xong về `/login` kể cả khi máy chủ lỗi. **`PlatformLayout`** cùng khung, có huy hiệu "Quản trị hệ thống" và viền cảnh báo, không chọn workspace, menu riêng (`PLATFORM_MENU`, hiện rỗng); chưa gắn route. **`AuthLayout`**: thẻ giữa màn hình, công tắc giao diện, không thanh bên.
- **Menu** (`app/navigation/menu.ts`, `visibleMenu.ts`): kiểu `MenuItem { key, labelKey, icon, to?, permission?, plan?, children? }`; mục có `permission` ẩn khi chưa có quyền (kể cả lúc quyền chưa tải), nhóm ẩn khi không còn mục con nào hiện; `plan` chỉ khai báo, chưa có gì đọc (có test khoá điều đó). `isActivePath`: trang chủ chỉ khớp chính nó, mục khớp cả trang con (`/roles` khớp `/roles/12`, không khớp `/roles-archive`).
- **`AppSidebar`:** mở thì có nhãn, nhóm xổ ra (nhóm chứa trang hiện tại tự mở nhưng đóng tay được, chuyển trang thì về quy tắc đó); thu gọn thì chỉ icon, tên là `aria-label` kèm tooltip, nhóm mở menu thả. `aria-current="page"` cho trang đang xem.
- **`useSidebar`** (Pinia): `nexus.sidebar` (`open` hoặc `collapsed`); chưa có lựa chọn thì thu gọn ở 1024 đến 1279px, mở từ 1280px; nút trên topbar thu gọn thanh bên trên desktop, mở Drawer trên điện thoại; Drawer tự đóng khi cửa sổ phóng lên desktop; không có `matchMedia` thì coi như desktop.
- **Topbar:** nút thanh bên (`aria-expanded`, `aria-controls` chỉ trên desktop), tên sản phẩm, chọn workspace (một workspace thì chỉ hiện tên; workspace hiện tại bị khoá trong menu), công tắc giao diện (sáng, tối, theo hệ thống), menu người dùng (tên, email ở `title`, Đăng xuất). Chưa có chuông và tìm kiếm.
- **`PageHeader`** + **`AppBreadcrumb`:** tiêu đề và đường dẫn lấy từ `meta.titleKey` và `meta.breadcrumb` (cha có liên kết, trang hiện tại là `aria-current="page"` và không phải liên kết), trang truyền `title` hoặc `breadcrumb` để ghi đè; có chỗ cắm `actions`; trang không có cha thì không có đường dẫn.
- **Sửa lỗi ở 13.4 do e2e phát hiện:** nút "Đóng" của `BaseDialog` và `BaseDrawer` nhận focus ngay khi lớp phủ mở, tooltip của nó mở theo focus và **nuốt phím Escape đầu tiên** (phải ấn hai lần mới đóng). `BaseIconButton` và `BaseTooltip` thêm `tooltip`/`disabled`; hai nút Đóng đặt `:tooltip="false"` (vẫn có `aria-label`).
- **Trang xem trước `/playground/layout/:section?`** (sau cờ `VITE_PLAYGROUND`, `?variant=platform` cho khung nền tảng): người dùng, workspace và menu giả; ảnh bằng chứng chụp ở đây. Không gói mới; `vi.json` thêm `app`, `menu`, `layoutPreview`, `shell.*`, `theme.label`.

### Test mới (158; tổng 774)

`visibleMenu.test.ts` 21 (lọc quyền, danh sách "một trong", nhóm, `plan`, `isActivePath`), `useSidebar.test.ts` 20 (ngưỡng 1024 và 1280, lựa chọn đã nhớ, bộ nhớ bị chặn, Drawer, không có `matchMedia`), `layouts.test.ts` 76 (thanh bên mở và thu gọn, nhóm, `AppShell` desktop và điện thoại, landmark và skip link, topbar, `WorkspaceSwitcher`, `UserMenu`, `ThemeToggle`, `AppBreadcrumb`, `PageHeader`, `AuthLayout`), `appLayout.test.ts` 19 (kho thật, menu giả có quyền: lọc, theo dõi khi quyền đổi, đổi workspace, đăng xuất kể cả khi lỗi, `PlatformLayout`), `App.test.ts` 6 (khung theo `meta.layout`), `routes.test.ts` 12, cùng 4 ca ở `BaseIconButton`, `BaseTooltip`, `overlays` (nút Đóng không có tooltip). E2E: `tests/e2e/layout.spec.ts` (43 đạt, 61 bỏ qua có chủ đích theo khung nhìn): kích thước 64, 256 và 72px đo trong trình duyệt thật, lựa chọn thanh bên còn sau khi tải lại, tooltip khi rê chuột, nhóm thu gọn mở menu, Tab đầu tiên tới skip link, nhóm mở bằng bàn phím, Drawer (mở, bấm liên kết, Escape trả focus), không cuộn ngang ở cả bốn khung, axe (sáng và tối; thu gọn; Drawer mở; khung nền tảng).

### Kiểm tra (cục bộ)

- Frontend: `npm run lint`, `type-check`, `build` sạch; `test:unit` **774 đạt** (trước đó 616); `test:e2e` **58 đạt** (15 của playground và 43 của khung), 82 bỏ qua có chủ đích; `npm audit --omit=dev` 0 lỗ hổng. Chỉ chạm mã frontend; backend giữ nguyên (903).

### Làm hỏng có chủ đích (67 phép)

- Bị bắt ngay (63): bỏ lọc quyền; hiện nhóm rỗng; danh sách quyền bị cắt còn một; nhóm rỗng coi như lá; trang chủ luôn "đang xem"; so khớp tiền tố không có `/`; ngưỡng thu gọn đảo; thu gọn cả trên điện thoại; ngưỡng 1025 và 1281; không lưu lựa chọn; nút thu gọn một chiều; Drawer không đóng khi phóng to; đọc `localStorage` không kiểm giá trị; không có `matchMedia` coi như điện thoại; `closeDrawer` mở ra; nút điện thoại không đóng được; nhóm chứa trang hiện tại đóng; lựa chọn nhóm còn sau khi chuyển trang; `aria-expanded` luôn sai; nút nhóm chỉ mở; không có tooltip khi thu gọn; không mục nào "đang xem"; menu nhóm thu gọn không dẫn đi đâu; thiếu `aria-label` khi thu gọn; thiếu `aria-current`; nhãn luôn hiện; Drawer không đóng khi chuyển trang; thanh bên hiện trên điện thoại; skip link không chuyển focus; `<main>` không nhận focus; chiều rộng 256 và 72 đảo; Drawer ra bên phải; viền topbar đảo; mất huy hiệu nền tảng; `aria-expanded` của Drawer luôn sai; `aria-controls` trên điện thoại; nhãn nút sai; workspace hiện tại chọn lại được; workspace đơn vẫn có menu; nút chọn workspace thiếu chữ đọc trước; `title` không phải email; tên người dùng bị ẩn khỏi trình đọc màn hình; đăng xuất mất; tiêu đề route thắng prop; đường dẫn truyền vào bị bỏ qua; trang không cha vẫn có đường dẫn; đường dẫn thiếu trang hiện tại; mục cuối là liên kết; thiếu `aria-current` ở đường dẫn; menu `AppLayout` không lọc; đổi workspace không về trang chủ; liệt kê cả workspace bị khoá; không chuyển về đăng nhập; lỗi đăng xuất thoát ra ngoài; menu nền tảng không lọc; khung nền tảng không đánh dấu; mất công tắc giao diện ở `AuthLayout`; nút Đóng của Drawer và Dialog có tooltip; cờ `tooltip` bị bỏ qua; `disabled` của tooltip bị bỏ qua; `App.vue` không chọn khung; trang chủ sai khung.
- **Bị bỏ lọt ban đầu, đã bổ sung test rồi bắt (2):** skip link để trình duyệt tự nhảy (thêm ca kiểm tra `defaultPrevented`); `App.vue` không chọn khung (thêm `App.test.ts`).
- **Tương đương (2):** điều kiện `v-if="!isDesktop"` của Drawer thừa (Drawer không bao giờ mở trên desktop vì `useSidebar` đóng nó khi cửa sổ phóng to): đã gỡ; `aria-hidden="true"` của dấu phân cách breadcrumb thừa vì `lucide-vue-next` tự thêm (giữ lại theo quy ước chung của các icon trong mã).

### Ảnh bằng chứng

`screenshots/layout/` (15 ảnh, dựng từ `/playground/layout`): khung ở 375, 768, 1280, 1920 sáng và 375, 1280 tối; thanh bên thu gọn ở 1280 sáng, 1280 tối, 1920; Drawer mở ở 375 sáng, 375 tối, 768; khung nền tảng ở 1280 và 375; menu chọn workspace ở 1280. **Tôi đã xem:** khung 1280 sáng, Drawer 375 sáng, thanh bên thu gọn 1280 tối, khung 375 sáng, menu workspace 1280, khung nền tảng 375, Drawer 768 sáng. Ba ảnh đầu của danh sách này (khung 1280 sáng, Drawer 375 sáng, thu gọn 1280 tối) tôi xem trước khi đổi đường dẫn menu mẫu để mục "Tổng quan" không sáng nhầm ở trang con; ảnh đã sinh lại sau đó. Chưa xem: các ảnh còn lại (768 sáng, 1920, 375 tối, 1280 tối, khung nền tảng 1280, thu gọn 1280 và 1920 sáng, Drawer 375 tối).

### Chưa kiểm chứng

- CI của 13.7 (job Frontend phải là 774 test, Backend 903).
- Chưa dùng với dữ liệu thật: `AppLayout` chưa được hiển thị trong ứng dụng vì `/login` và `/workspaces` còn là trang khung (P1-14); menu thật chỉ có "Tổng quan" (mục có quyền nằm trong test bằng menu giả).
- Chưa thử tay trên điện thoại thật (vùng an toàn, bàn phím ảo, cuộn Drawer khi menu dài).
- `PlatformLayout` chưa có route; quyền truy cập khu `/admin/*` sẽ do `meta.permission` của route quyết định khi có.
- Chưa có tiêu đề tài liệu (`document.title`) theo trang và chưa đưa focus về nội dung sau khi chuyển trang: để P1-14 hoặc 13.8 nếu cần.

## Bước 13.8 - E2E trong CI, axe cho các trang hiện có, danh mục component (17/11)

**Đóng 13.7:** CI xanh ở `aba71e7` (run 43990375576): Frontend 774 test (34 tệp), Backend 903 (4343 assertion; Smoke 10, Architecture 53), Docker Compose config OK, khớp số cục bộ.

**Làm ở 13.8 (cục bộ, chưa commit):**

| Việc | Kết quả |
| --- | --- |
| `frontend/.gitignore` thêm `.vitest` | Hết tệp lạ ở `git status` |
| Job `frontend-e2e` trong `.github/workflows/ci.yml` | Chạy song song với job `frontend`; cache trình duyệt theo phiên bản `@playwright/test`; `npm run test:e2e` (4 khung); khi lỗi tải lên `frontend/test-results` và ảnh làm artifact 7 ngày; ảnh sinh ra không được commit. **Chưa chạy trên GitHub** |
| `tests/e2e/pages.spec.ts` | Axe (WCAG 2.0/2.1 A, AA; chặn `serious` và `critical`) cho `/forgot-password`, `/reset-password`, trang 404; sáng và tối; khung `desktop` và `mobile`: 12 ca |
| `docs/ui-ux/component-catalog.md` | 11 component nền, 2 lớp phủ, 5 hiển thị dữ liệu, toast, xác nhận, vùng tải, khung giao diện, quy tắc cho màn hình mới; đối chiếu props với mã nguồn |

**Phạm vi axe:** Playground (cả trang), các khung layout (mở, thu gọn, drawer, quản trị hệ thống, sáng/tối) và 3 trang khung giữa. `/403`, `/login`, `/workspaces` chưa quét: hiện là trang giữ chỗ (P1-14), và `/403` cần đăng nhập. Trang module để P1-14 trở đi; quy tắc "mỗi màn hình mới có một ca axe" nằm trong catalog.

**Chạy cục bộ:** e2e đầy đủ 70 passed, 94 skipped theo thiết kế, hai lần liên tiếp (11,7s và 11,1s), không ca nào chập chờn. Ảnh playground bị sinh lại với byte khác mỗi lần chạy, đã khôi phục bằng `git checkout`.

**Ảnh đã xem (toàn bộ ảnh layout đã xem và ghi nhận):** 768 sáng (hamburger, không sidebar, lưới 2 cột), 1920 sáng (sidebar 256px, "Tổng quan" đang chọn), 375 tối (nút thêm nằm dưới tiêu đề, thẻ xếp dọc), 1280 tối, quản trị hệ thống 1280 (viền dưới màu hổ phách, đo điểm ảnh (180,83,9), huy hiệu "Quản trị hệ thống"), thu gọn 1280 và 1920 (nhóm "Nhân sự" sáng khi đang ở `/employees`), menu workspace (mục hiện tại mờ, không chọn được). Playground 1280 tối, 375 tối, 768 sáng, 1920 sáng: đủ các nhóm component, không tràn ngang, bảng cuộn ngang ở 375. Ghi chú nhỏ: ở lớp phủ tải (375 tối) biểu tượng quay đè lên chữ phía dưới vì nền phủ trong suốt 70% (theo thiết kế).

**Thử phá có chủ đích (e2e):**

| Cách phá | Kết quả |
| --- | --- |
| Bỏ `aria-label` của nút đổi giao diện | Đỏ (`button-name`, critical) khi chạy riêng ca axe "light" |
| Bỏ `:tooltip="false"` ở `BaseDrawer` | Đỏ: "Escape closes the drawer" ở khung mobile |
| Hạ độ tương phản chữ của trang giữ chỗ | Đỏ: ca axe của `/reset-password` và 404 |
| Bỏ `:tooltip="false"` ở `BaseDialog` | Không ca e2e nào mở hộp thoại; được test đơn vị `overlays.test.ts` giữ |

Ghi chú về cách làm: lần chạy đầu của script phá "bỏ aria-label" báo xanh sai (không rõ nguyên nhân, script hay không phải mã); chạy lại trực tiếp từng ca thì đỏ như mong đợi, nên kết quả trong bảng là của lần chạy trực tiếp.

**Còn tồn (chuyển sang P1-14 trở đi):** chưa chạy với backend thật (cookie, CSRF, 419, 429); `/login` và `/workspaces` còn giữ chỗ; `PlatformLayout` chưa có route; chưa có `document.title` theo trang và chưa chuyển tiêu điểm sau điều hướng; không thử trên điện thoại thật (vùng an toàn, bàn phím ảo); trang vượt quá trang cuối chưa bị ép về cuối; job `frontend-e2e` chưa được thấy chạy trên GitHub; 12 cảnh báo `npm audit` mức vừa chỉ ở công cụ dev; chế độ giảm chuyển động chưa xử lý riêng cho khung chờ tải.

**CI của 13.8 (`c491d85`, run 44004443869, 17/11):** cả 4 job xanh. Backend 903 test (4343 assertion; Smoke 10, Architecture 53); Frontend 774 test (34 tệp); Frontend e2e 70 đạt, 94 bỏ qua, 1,4 phút trên runner (lần chạy đầu của job mới); Docker Compose config OK. Khớp số cục bộ.

## Tổng kết P1-13 - Nền tảng giao diện: hoàn thành (17/11)

| Bước | Commit (CI xanh) | Kiểm thử |
| --- | --- | --- |
| 13.1 khung `frontend/` | 316b4ca, 3acd5b2 | 32 |
| 13.2 token sáng/tối, `useTheme` | 6189f48 | 150 |
| 13.3 10 component nền, Playground | 6ed08be | 247 |
| 13.4 lớp phủ, xác nhận, toast, vùng tải | 0a3e065 | 333 |
| 13.5 bảng, phân trang, `useTableQuery` | 6393872 | 443 |
| 13.5b Playwright, axe, ảnh tự sinh | e1036f0 | e2e 15 |
| 13.6 client API, auth, workspace, quyền | 03ed929 | 616 FE, 903 BE |
| 13.7 khung giao diện, menu theo quyền | aba71e7 | 774 FE |
| 13.8 e2e trong CI, axe trang giữa, catalog | c491d85 | 774 FE, e2e 70, 903 BE |

Mục tiêu so với kết quả: design system và token (`design-system.md`), component dùng chung có catalog (`component-catalog.md`), khung giao diện và menu theo quyền, e2e 4 khung sáng/tối kèm axe không lỗi `serious`/`critical`, chạy trong CI. Còn tồn chuyển sang P1-14 trở đi: chạy với backend thật, màn hình đăng nhập và chọn workspace, route cho `PlatformLayout`, `document.title` theo trang, thử trên điện thoại thật, axe cho từng màn hình module.

