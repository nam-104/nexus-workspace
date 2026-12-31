# Design system

Nguồn sự thật cho màu, chữ, khoảng cách và chế độ sáng/tối của giao diện Nexus. Quy tắc dùng (bố cục, bảng, form, modal...) nằm ở [ui-guidelines.md](ui-guidelines.md); tài liệu này là **giá trị token và cách dùng**. Token riêng cho component chỉ thêm khi giá trị **khác nhau giữa sáng và tối mà không suy ra được** hoặc được dùng ở nhiều nơi (ví dụ `--danger-contrast`); trạng thái hover của nút chính làm tối màu nền 10% (`hover:bg-[color-mix(in_srgb,var(--primary),black_10%)]`), không có token riêng; không dùng độ trong suốt vì trộn với nền trắng làm chữ trắng xuống dưới tương phản 4.5 (axe bắt khi chuột nằm trên nút). Giá trị thật nằm ở `frontend/src/styles/tokens.css` (màu và kích thước) và `theme.css` (ánh xạ sang Tailwind); bảng dưới được sinh từ đúng hai tệp đó.

## 1. Nguyên tắc

- **Chỉ dùng token.** Màu viết cứng chỉ được phép trong `src/styles/`. ESLint chặn class kiểu bảng màu (`bg-red-500`) và giá trị tuỳ ý (`bg-[#fff]`); Stylelint chặn hex, tên màu và `rgb()/hsl()` ngoài `styles/`.
- **Tailwind chỉ biết token.** Bảng màu, thang chữ, bo góc và đổ bóng mặc định của Tailwind đã bị gỡ (`theme.css`), nên `bg-red-500`, `text-2xl`, `rounded-3xl`, `shadow-2xl` không sinh CSS (test `tests/tokens/tailwind-palette.test.ts`). Khoảng cách giữ bước 4px của Tailwind (`p-1` = 4px).
- **Hai chế độ bắt buộc.** Mỗi token có giá trị sáng và tối; hai bộ phải đủ cùng một danh sách (test).
- **Tương phản WCAG AA** được kiểm bằng test cho mọi cặp có chữ hoặc ranh giới điều khiển ở cả hai chế độ (mục 3).
- **Không dùng màu là cách duy nhất** truyền đạt ý nghĩa: trạng thái luôn kèm biểu tượng hoặc chữ.
- **Chỉ có token cho thứ đã làm.** Token riêng của component (nền input, hover của nút...) được thêm cùng component ở bước 13.3 trở đi.

## 2. Token màu

| Token | Class Tailwind | Sáng | Tối | Dùng cho |
| :-- | :-- | :-- | :-- | :-- |
| `--surface` | `bg-surface` | `#fff` | `#0f172a` | Nền trang |
| `--surface-raised` | `bg-surface-raised` | `#fff` | `#1e293b` | Nền thẻ, popover, dialog (nổi lên trên nền trang) |
| `--surface-muted` | `bg-surface-muted` | `#f1f5f9` | `#0b1220` | Nền vùng phụ, hàng xen kẽ, ô bị khoá |
| `--text` | `text-content` | `#0f172a` | `#f1f5f9` | Chữ chính |
| `--text-muted` | `text-content-muted` | `#475569` | `#94a3b8` | Chữ phụ, mô tả, nhãn thứ cấp |
| `--border` | `border-line` | `#e2e8f0` | `#334155` | Đường kẻ trang trí (bảng, thẻ, ngăn cách), không dùng để xác định ranh giới điều khiển |
| `--border-strong` | `border-line-strong` | `#64748b` | `#8190a6` | Viền ô nhập, checkbox, nút viền (cần đạt 3:1) |
| `--primary` | `bg-primary / text-primary` | `#2563eb` | `#60a5fa` | Màu thương hiệu: nút chính, liên kết, mục đang chọn |
| `--primary-contrast` | `text-primary-contrast` | `#fff` | `#0f172a` | Chữ trên nền primary |
| `--danger-contrast` | `text-danger-contrast` | `#fff` | `#0f172a` | Chữ trên nền danger (nút nguy hiểm); đổi theo chế độ vì danger tối là màu sáng |
| `--success` | `border-success / text-success` | `#16a34a` | `#22c55e` | Viền và biểu tượng của trạng thái thành công |
| `--success-soft` | `bg-success-soft` | `#f0fdf4` | `#052e16` | Nền nhạt của thành công |
| `--success-ink` | `text-success-ink` | `#166534` | `#86efac` | Chữ trên nền nhạt của thành công |
| `--warning` | `border-warning / text-warning` | `#b45309` | `#f59e0b` | Viền và biểu tượng của cảnh báo |
| `--warning-soft` | `bg-warning-soft` | `#fffbeb` | `#451a03` | Nền nhạt của cảnh báo |
| `--warning-ink` | `text-warning-ink` | `#92400e` | `#fcd34d` | Chữ trên nền nhạt của cảnh báo |
| `--danger` | `border-danger / text-danger` | `#dc2626` | `#f87171` | Viền và biểu tượng của lỗi, thao tác nguy hiểm |
| `--danger-soft` | `bg-danger-soft` | `#fef2f2` | `#450a0a` | Nền nhạt của lỗi |
| `--danger-ink` | `text-danger-ink` | `#991b1b` | `#fca5a5` | Chữ trên nền nhạt của lỗi |
| `--info` | `border-info / text-info` | `#2563eb` | `#60a5fa` | Viền và biểu tượng của thông tin |
| `--info-soft` | `bg-info-soft` | `#eff6ff` | `#172554` | Nền nhạt của thông tin |
| `--info-ink` | `text-info-ink` | `#1e40af` | `#93c5fd` | Chữ trên nền nhạt của thông tin |
| `--focus` | `ring-focus / outline-focus` | `#2563eb` | `#93c5fd` | Vòng focus bàn phím |
| `--overlay` | `bg-overlay` | `#0f172a99` | `#000000b3` | Lớp phủ sau dialog và drawer (có độ trong suốt) |

Màu thương hiệu: Primary `#2563EB` (xanh dương, blue-600) theo ui-guidelines mục 7; ở chế độ tối dùng `#60A5FA` để đủ tương phản trên nền navy `#0F172A`. Neutral của ui-guidelines (`#64748B`) là `--border-strong` sáng. Warning sáng là `#B45309` (amber-700) thay vì `#D97706` đề xuất ban đầu: `#D97706` chỉ đạt 3,19:1 trên trắng và không đạt 3:1 trên `--surface-muted`.

**Một trạng thái nghiệp vụ một màu:** ánh xạ trạng thái (ví dụ `ACTIVE` thành success, `SUSPENDED` thành warning, `INVITED` thành info, `TERMINATED` thành danger) được khai báo một lần trong `BaseStatus` (bước 13.3), dùng bốn nhóm trên.

## 3. Tương phản (WCAG AA)

Ngưỡng: chữ thường 4,5:1; biểu tượng, viền điều khiển, vòng focus 3:1. Số liệu tính từ `tokens.css`, kiểm bằng `tests/tokens/contrast.test.ts`.

| Cặp | Ngưỡng | Sáng | Tối |
| :-- | :-- | :-- | :-- |
| `--text` trên `--surface` | 4,5:1 | 17.85:1 | 16.30:1 |
| `--text` trên `--surface-raised` | 4,5:1 | 17.85:1 | 13.35:1 |
| `--text` trên `--surface-muted` | 4,5:1 | 16.30:1 | 17.09:1 |
| `--text-muted` trên `--surface` | 4,5:1 | 7.58:1 | 6.96:1 |
| `--text-muted` trên `--surface-muted` | 4,5:1 | 6.92:1 | 7.30:1 |
| `--primary` trên `--surface` (liên kết) | 4,5:1 | 5.17:1 | 7.02:1 |
| `--primary-contrast` trên `--primary` (nút chính) | 4,5:1 | 5.17:1 | 7.02:1 |
| `--danger-contrast` trên `--danger` (nút nguy hiểm) | 4,5:1 | 4.83:1 | 6.45:1 |
| `--border-strong` trên `--surface` | 3:1 | 4.76:1 | 5.50:1 |
| `--border-strong` trên `--surface-raised` | 3:1 | 4.76:1 | 4.51:1 |
| `--focus` trên `--surface` | 3:1 | 5.17:1 | 9.90:1 |
| `--success-ink` trên `--success-soft` | 4,5:1 | 6.81:1 | 10.62:1 |
| `--success-ink` trên `--surface` | 4,5:1 | 7.13:1 | 12.71:1 |
| `--success` trên `--surface` (viền, biểu tượng) | 3:1 | 3.30:1 | 7.83:1 |
| `--warning-ink` trên `--warning-soft` | 4,5:1 | 6.84:1 | 10.39:1 |
| `--warning-ink` trên `--surface` | 4,5:1 | 7.09:1 | 12.38:1 |
| `--warning` trên `--surface` (viền, biểu tượng) | 3:1 | 5.02:1 | 8.31:1 |
| `--danger-ink` trên `--danger-soft` | 4,5:1 | 7.60:1 | 8.51:1 |
| `--danger-ink` trên `--surface` | 4,5:1 | 8.31:1 | 9.41:1 |
| `--danger` trên `--surface` (viền, biểu tượng) | 3:1 | 4.83:1 | 6.45:1 |
| `--info-ink` trên `--info-soft` | 4,5:1 | 8.01:1 | 8.15:1 |
| `--info-ink` trên `--surface` | 4,5:1 | 8.72:1 | 9.90:1 |
| `--info` trên `--surface` (viền, biểu tượng) | 3:1 | 5.17:1 | 7.02:1 |

## 4. Chữ

- Font **Inter** (biến thể, tự host qua `@fontsource-variable/inter`, có bộ ký tự tiếng Việt; giấy phép OFL-1.1). Dự phòng: font hệ thống. Lớp `font-sans` (mặc định của trang), `font-mono`.
- Tiêu đề 600 đến 700, nội dung 400 đến 500.

| Class | Cỡ | Dòng | Dùng cho |
| :-- | :-- | :-- | :-- |
| `text-xs` | 12px | 16px | chú thích, nhãn nhỏ, badge |
| `text-sm` | 13px | 20px | bảng và danh sách dày |
| `text-base` | 14px | 22px | nội dung, form (mặc định) |
| `text-lg` | 16px | 24px | tiêu đề phần |
| `text-xl` | 18px | 28px | tiêu đề thẻ, dialog |
| `text-title` | 24px | 32px | tiêu đề trang |

## 5. Khoảng cách, bo góc, đổ bóng, kích thước layout

- **Khoảng cách:** bội số của 4px (`p-1`=4, `p-2`=8, `p-3`=12, `p-4`=16, `p-6`=24, `p-8`=32). Không dùng giá trị tuỳ ý (`p-[13px]`).
- **Bo góc:** `rounded-sm` 4px, `rounded-md` 6px (ô nhập, nút), `rounded-lg` 8px (thẻ), `rounded-xl` 12px (dialog), `rounded-full`.
- **Đổ bóng:** `shadow-sm` (thẻ), `shadow-md` (dropdown, popover), `shadow-lg` (dialog, drawer). Giá trị riêng cho chế độ tối (nặng hơn vì nền tối).
- **Điểm gãy:** mặc định Tailwind (`sm` 640, `md` 768, `lg` 1024, `xl` 1280); thiết kế kiểm ở 375, 768, 1280, 1920.
- **Layout** (dùng trực tiếp bằng `var(--...)` trong layout, bước 13.7; không ánh xạ sang Tailwind): `--topbar-height` 64px, `--sidebar-width` 256px, `--sidebar-width-collapsed` 72px.

## 6. Focus bàn phím

- `global.css` giữ một quy tắc `:focus-visible` toàn cục (viền 2px màu `--focus`, cách 2px) làm **mức nền**: mọi phần tử tương tác, kể cả thẻ `<a>`, `<button>` hay `<input>` chưa bọc component, đều thấy được focus.
- Component dùng tiện ích `focus-ring` (cùng giao diện) để chỉ định rõ, đặc biệt với phần tử của `reka-ui` có thể bị đổi `outline`. Component tinh chỉnh bằng cách ghi đè với độ ưu tiên cao hơn, **không xoá quy tắc nền**.

## 7. Chế độ sáng, tối

- Ba lựa chọn: **sáng**, **tối**, **theo hệ thống** (mặc định). Lựa chọn lưu ở `localStorage` khoá `nexus.theme`.
- Thuộc tính `data-theme` trên `<html>` quyết định bộ token. `public/theme-init.js` đặt nó **trước khi trình duyệt vẽ** nên không bị nháy sai chế độ; là tệp cùng nguồn (không dùng script nội tuyến) để còn bật được Content-Security-Policy chặt.
- `useTheme()` (`src/composables/useTheme.ts`) trả `mode`, `resolved`, `setMode`; `initTheme()` gọi một lần ở `main.ts`, theo dõi thay đổi của hệ thống khi đang ở "theo hệ thống". Công tắc giao diện là component (bước 13.3/13.7), chưa có ở bước này.
- Test giữ `theme-init.js` và `useTheme` khớp nhau (cùng khoá, cùng kết quả cho các tổ hợp lưu trữ và hệ thống).

## 8. Cách thêm hoặc đổi token

1. Thêm vào **cả hai** khối của `tokens.css`; thêm ánh xạ ở `theme.css` nếu cần class Tailwind.
2. Nếu token mang chữ hoặc ranh giới điều khiển, thêm cặp tương phản vào `tests/tokens/contrast.test.ts`.
3. Cập nhật bảng ở tài liệu này (sinh lại từ `tokens.css`).


## 9. Lớp nổi (overlay)

- **Thứ tự lớp (`z-index`):** trang < vùng phủ cục bộ (`LoadingOverlay`, `z-10`) < hộp thoại, ngăn kéo, menu, popover, tooltip (`z-50`) < thông báo nổi (`ToastContainer`, `z-60`). Thông báo luôn nằm trên hộp thoại để lỗi phát sinh trong hộp thoại không bị che.
- **Viền cho mọi lớp nổi:** `border border-line` cùng `shadow-md` hoặc `shadow-lg`. Ở chế độ tối bóng đổ gần như không thấy trên nền navy, viền mới là thứ tách lớp nổi khỏi nền.
- **Lớp phủ sau hộp thoại:** `bg-overlay`. Vùng phủ cục bộ dùng `bg-surface/70` và `rounded-[inherit]` để bám bo góc của khung chứa.
- **Hành vi chung (do `reka-ui` đảm nhận):** giữ focus trong hộp, Escape đóng, trả focus về phần tử đã mở, khoá cuộn nền, `aria-labelledby` trỏ tới tiêu đề.
- **Hộp xác nhận** (`ConfirmDialog`, `useConfirm()`): thay hoàn toàn `window.confirm()`. Là `alertdialog`, focus rơi vào nút Huỷ, Escape huỷ, bấm nền **không** đóng. Câu hỏi bị trả lời "không" khi có câu hỏi mới, khi đổi trang hoặc khi `ConfirmHost` bị gỡ, nên Promise không bao giờ treo.
- **Thông báo nổi** (`useToast()`): thành công và thông tin đọc lịch sự (`status`), cảnh báo và lỗi đọc ngay (`alert`); tự đóng sau 4 giây (cảnh báo 6, lỗi 8), `duration: 0` thì giữ đến khi đóng tay; tạm dừng khi trỏ chuột hoặc focus bàn phím vào; tối đa 5 thông báo.


## 10. Bảng và phân trang

- **`BaseTable` không tự lấy dữ liệu:** nhận `columns`, `rows`, `loading`, `error`, `sort`; trang cha lấy dữ liệu (vue-query) và truyền xuống. Bảng là thẻ `<table>` thật: `<caption>` ẩn mang tên bảng, tiêu đề cột `scope="col"`, ô nêu tên dòng (`rowHeader`) là `<th scope="row">`.
- **Thứ tự trạng thái:** khung chờ (lần tải đầu, chưa có dòng) > lỗi (kèm nút Thử lại) > trống (chữ tuỳ chỉnh, slot `empty-action`) > dòng. Tải lại khi đã có dòng thì giữ dòng và phủ `LoadingOverlay`. Tiêu đề cột luôn hiện.
- **Sắp xếp:** cột `sortable` có nút thật trong tiêu đề, `aria-sort` đúng, icon mũi tên (ẩn khỏi trình đọc). Một lần bấm: tăng, rồi giảm, rồi về thứ tự mặc định (`defaultSort`, phải khớp mặc định của API vì API đọc `sort` rỗng là "mặc định"). Nếu thứ tự mặc định chính là trạng thái sắp tới thì đảo chiều thay vì đứng yên. Bấm một cột thay cả chuỗi sắp xếp bằng cột đó.
- **Chọn dòng:** `selectable` thêm cột checkbox, `v-model:selected` là danh sách khoá dòng. Ô chọn tất cả chỉ tác động các dòng của trang đang xem, giữ phần đã chọn ở trang khác; ô này ở trạng thái lưng chừng khi chọn một phần. Thanh thao tác hàng loạt do từng module tự đặt phía trên bảng.
- **Điện thoại:** bảng cuộn ngang trong khung riêng, không làm trang cuộn ngang. Cột `sticky` (chỉ cột đầu) đứng yên với nền riêng, vạch ngăn và rộng tối đa `max-w-40` ở màn hẹp; khi có cột checkbox thì cả hai cùng cố định. Dạng thẻ do từng module quyết.
- **Cột hành động:** `align: 'right'`, `hideLabel: true` (tiêu đề chỉ dành cho trình đọc), nội dung là `BaseIconButton` qua slot `cell-actions`.
- **`BasePagination`:** đọc `current_page`, `per_page`, `total` của API (`{ data, meta }`), không tự đếm. Có "Hiển thị x–y trên N", Trước/Sau (nút khoá ở đầu và cuối), "Trang a / b" đọc lịch sự và chọn số dòng mỗi trang 10, 20, 50, 100 (mặc định 20, tối đa 100 như API).
- **`useTableQuery()`:** trang, số dòng, sắp xếp và bộ lọc nằm trên URL theo đúng tên của API (`page`, `per_page`, `sort=-created_at,name`, `filter[status]=ACTIVE`) nên nút Back, F5 và đường dẫn chia sẻ giữ nguyên ngữ cảnh. Giá trị thiếu hoặc sai (`page=abc`, `per_page=15`, cột sắp xếp lạ) rơi về mặc định, không báo lỗi. Đổi bộ lọc, sắp xếp hay số dòng thì về trang 1. Từ khoá tìm kiếm (`search`, tự cắt khoảng trắng, `setSearch`) cũng nằm trên URL và về trang 1 khi đổi; trang tự đặt độ trễ khi gõ (thành viên: 300 ms). Giá trị mặc định không ghi lên URL; khoá không thuộc bảng (như `tab`, hay bộ lọc ngoài danh sách `filterable`) được giữ, kể cả khi đặt lại. `apiParams` trả đủ tham số để gửi API.
