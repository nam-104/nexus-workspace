# Nexus Workspace - UI/UX Guidelines và quy ước code frontend

Áp dụng cho mọi màn hình của `frontend/`. Mục tiêu: các module (HRM, Project, Task, Settings, Attendance, Payroll...) trông và hoạt động như **một** ứng dụng. Thống nhất cả **hành vi** (search, filter, phân trang, xác nhận xoá, thông báo), không chỉ thống nhất component.

Quy tắc ngắn cho AI coding agent nằm ở [AGENTS.md](../../AGENTS.md) (root repo). Quy trình kiểm thử giao diện và ảnh chụp nằm ở [docs/plan/00-nguyen-tac-va-kiem-thu.md](../plan/00-nguyen-tac-va-kiem-thu.md). Danh mục component sẽ được lập ở task P1-13 (`component-catalog.md`).

Stack frontend: **Vue 3 + TypeScript (strict) + Vite + Tailwind + Pinia + Vue Router**, icon **Lucide** (`lucide-vue-next`).

---

## 1. Nguyên tắc thiết kế

Phong cách: Modern Enterprise SaaS, gọn, tối giản, chuyên nghiệp; ưu tiên khả năng đọc và thao tác nhanh; không lạm dụng màu, viền, bóng đổ.

1. **Consistency:** chức năng giống nhau thì hiển thị giống nhau.
2. **Reusability:** dùng lại component chung, không sao chép.
3. **Predictability:** người dùng không phải học lại cách thao tác ở từng module.
4. **Accessibility:** dùng được bằng bàn phím, trình đọc màn hình, có trạng thái focus rõ.
5. **Responsive:** tốt trên desktop, tablet, mobile (không chỉ thu nhỏ giao diện desktop).

---

## 2. Hành động và nút

### 2.1. Icon-only

Thao tác phổ biến trong bảng và khu vực nhiều hành động dùng icon thay chữ.

| Hành động | Icon Lucide | | Hành động | Icon Lucide |
| :--- | :--- | :-: | :--- | :--- |
| Xem | `eye` | | Lọc | `filter` |
| Sửa | `pencil` | | Sắp xếp | `arrow-up-down` |
| Xoá | `trash-2` | | Xuất | `download` |
| Thêm | `plus` | | Nhập | `upload` |
| Tìm kiếm | `search` | | Làm mới | `refresh-cw` |
| Thêm tuỳ chọn | `ellipsis` | | Cài đặt | `settings` |
| Sao chép | `copy` | | Đóng | `x` |
| Tải xuống | `download` | | Duyệt / Từ chối | `check` / `x-circle` |

Quy định bắt buộc cho icon-only button:
- Có **tooltip** và **accessible name** (`aria-label`).
- Vùng bấm tối thiểu **36 × 36 px**, ưu tiên 40 × 40 px.
- Dùng một bộ icon duy nhất (Lucide); **không dùng emoji hay ký tự** thay icon.
- Hành động nguy hiểm (Xoá) phải qua hộp xác nhận.
- Không dùng icon-only cho hành động ít gặp hoặc khó hiểu (dùng chữ).

Ngoại lệ: hành động chính như Tạo nhân viên, Tạo project, Lưu, Gửi dùng **icon kèm chữ**.

### 2.2. Biến thể nút

| Biến thể | Dùng cho |
| :--- | :--- |
| Primary | Hành động chính; tối đa **một** nút nổi bật trong một khu vực |
| Secondary | Hành động phụ (Huỷ, Quay lại) |
| Danger | Xoá, huỷ, thao tác phá huỷ dữ liệu |
| Ghost / Icon | Hành động trong bảng, thanh công cụ |

Trạng thái: `disabled` phải nhìn rõ là không khả dụng; `loading` phải chặn gửi nhiều lần.

---

## 3. Layout

Mọi trang sau đăng nhập dùng layout chung:

```text
┌──────────────────────────────────────────────────────┐
│ TOPBAR   Logo   Workspace Switcher   Search  Bell Avatar │
├──────────────┬───────────────────────────────────────┤
│ SIDEBAR      │ Breadcrumb                            │
│              │ Page Title                    Actions │
│ Dashboard    │ Main Content                          │
│ Organization │                                       │
│ HRM ...      │                                       │
└──────────────┴───────────────────────────────────────┘
```

| Thành phần | Quy chuẩn |
| :--- | :--- |
| Sidebar mở / thu gọn | 256 px / 72 px |
| Topbar | 64 px |
| Padding trang | 24 px |
| Bo góc card | 10 - 12 px |
| Chiều cao input | 40 px |
| Chiều cao nút | 36 - 40 px |
| Chiều cao dòng bảng | 52 - 56 px |

Sidebar phải có: mở/thu gọn, trạng thái đang chọn, menu lồng nhau, ẩn module theo **permission và gói đăng ký** (feature flag), nhớ trạng thái thu gọn, dạng drawer trên mobile.

---

## 4. Bảng và danh sách

Cấu trúc mọi trang danh sách:

```text
Page Header   (Tiêu đề, mô tả, hành động chính)
Toolbar       (Tìm kiếm, Bộ lọc, Sắp xếp, Xuất)
Data Table    (Checkbox, Thông tin chính, Trạng thái, Ngày tạo, Hành động)
Pagination
```

- Tìm kiếm ở trên bảng; bộ lọc dùng dropdown/popover; sắp xếp theo từng cột phù hợp.
- Checkbox hỗ trợ hành động hàng loạt; cột hành động **căn phải**.
- Không quá nhiều cột; không nhồi mọi thông tin vào một bảng (chi tiết để ở trang/drawer chi tiết).
- Phân trang thống nhất ở mọi module; **bộ lọc, sắp xếp, trang giữ trong URL** để F5 và chia sẻ link không mất ngữ cảnh.
- Đủ trạng thái loading, empty, error.

---

## 5. Form

- Nhãn luôn nằm **trên** input; trường bắt buộc có `*`.
- Lỗi hiển thị ngay dưới trường; **không chỉ dùng màu đỏ** để báo lỗi (kèm icon và chữ).
- Placeholder chỉ là ví dụ, không thay nhãn.
- Form dài chia section; **không xoá dữ liệu đã nhập khi validation lỗi**; có trạng thái loading khi gửi và chặn gửi trùng.

---

## 6. Modal, Drawer, xác nhận

| Tình huống | Thành phần |
| :--- | :--- |
| Tạo nhanh | Modal |
| Sửa nhanh | Modal hoặc Drawer |
| Xem chi tiết | Drawer hoặc trang chi tiết |
| Form nhiều trường / nhiều bước | Trang riêng |
| Xác nhận xoá | Confirmation Dialog |
| Bộ lọc phức tạp | Popover / Drawer |

Không dùng modal cho mọi thao tác. Ví dụ: xem nhân viên là trang chi tiết; sửa nhân viên là drawer; xoá nhân viên là hộp xác nhận.

---

## 7. Màu sắc và chữ

Màu thương hiệu (đã chốt ở token, giá trị và tương phản xem [design-system.md](design-system.md)): Primary `#2563EB`, Navy `#0F172A`, Success `#16A34A`, Warning `#B45309` (đậm hơn đề xuất ban đầu `#D97706` để đủ tương phản), Danger `#DC2626`, Neutral `#64748B`.

Chữ: font **Inter**; tiêu đề 600 - 700; nội dung 400 - 500; chữ thường và bảng 13 - 14 px; tiêu đề trang 22 - 24 px.

- Màu dùng qua **biến CSS (design token)**, hỗ trợ **Light và Dark**; không viết cứng màu trong component.
- **Một trạng thái nghiệp vụ có đúng một màu** ở mọi module (ví dụ `ACTIVE`, `SUSPENDED`, `INVITED`, `TERMINATED`); khai báo một lần trong `BaseStatus`.
- Màu đủ tương phản (WCAG AA); không dùng màu là cách duy nhất truyền đạt ý nghĩa.

---

## 8. Cấu trúc component dùng chung

```text
frontend/src/
├── app/
│   ├── layouts/         AppLayout.vue, AuthLayout.vue, PlatformLayout.vue
│   └── router/
├── components/
│   ├── ui/              BaseButton, BaseIconButton, BaseInput, BaseSelect,
│   │                    BaseDialog, BaseDrawer, BaseTooltip, BaseBadge, BaseDropdown
│   ├── data-display/    BaseTable, BasePagination, BaseAvatar, BaseStatus, BaseEmptyState
│   └── feedback/        ConfirmDialog, LoadingOverlay, ToastContainer
├── modules/             hrm/, project/, task/, organization/, settings/ ...
│   └── <module>/        components/, pages/, composables/, services/
├── composables/         useAuth, useTenant, usePermission, useToast
├── services/            client API dùng chung
├── types/
└── styles/              tokens.css, theme.css, global.css
```

Nguyên tắc:
- Component dùng chung **không chứa nghiệp vụ** (`BaseButton` không biết HRM; `BaseTable` không phụ thuộc API Employee).
- Component dùng chung **không import ngược từ module**; module tự quản lý nghiệp vụ của mình.
- **Không gọi API trực tiếp** trong component UI dùng chung; tách `services/` và composable.
- Không sao chép component chỉ để đổi vài thuộc tính; ưu tiên bổ sung props/slots có kiểm soát.
- Không thêm thư viện UI mới khi chưa được duyệt.

---

## 9. Các trạng thái UI bắt buộc

Mỗi màn hình phải có đủ: **Loading** (skeleton hoặc chữ "Đang tải..."), **Empty** (có hướng dẫn và nút hành động), **Error** (có nút thử lại), **Success** (toast). Ngoài ra: 403 (không có quyền), 404, mất mạng.

---

## 10. Responsive

| Thành phần | Desktop | Mobile |
| :--- | :--- | :--- |
| Sidebar | Cố định | Drawer |
| Bảng | Bảng đầy đủ | Dạng thẻ/danh sách hoặc cuộn ngang có chủ đích |
| Form | 2 cột | 1 cột |
| Dialog | Modal giữa màn | Toàn màn hình hoặc bottom sheet |
| Toolbar | Một hàng | Xuống dòng / thu gọn |
| Kanban | Nhiều cột | Vuốt ngang |
| Dashboard | Lưới | Một cột |

Khung kiểm thử: 375, 768, 1280, 1920 px. Không cuộn ngang ở 375 px (trừ vùng cuộn có chủ đích).

---

## 11. Quy tắc cứng (bị chặn bằng lint hoặc test)

1. Không dùng `window.alert()` / `window.confirm()` / `window.prompt()`; dùng Toast và ConfirmDialog.
2. Không viết cứng màu (hex, rgb, tên màu) trong component; dùng token.
3. Không dùng emoji hay ký tự làm icon.
4. Icon-only button phải có `aria-label` và tooltip.
5. Không gọi API trong component UI dùng chung.
6. Ẩn nút theo quyền ở frontend chỉ để tiện dùng; **backend vẫn kiểm tra quyền**.
7. Chữ hiển thị đi qua i18n, không viết cứng trong template.
8. TypeScript strict, không dùng `any` nếu không có lý do ghi chú.

Cách cưỡng chế (cấu hình ở P1-13): ESLint (`vue/*`, `vuejs-accessibility`, rule cấm `alert/confirm`, rule cấm import ngược module), Stylelint (cấm màu viết cứng ngoài `styles/`), test quét emoji trong `src/`, `vue-tsc --noEmit`.

---

## 12. Trước khi coi một task UI là xong

- [ ] Đủ trạng thái loading, empty, error, success (và 403/404 nếu liên quan).
- [ ] Ẩn/hiện theo permission đúng với từng role; backend vẫn chặn khi gọi thẳng API.
- [ ] Responsive ở 4 khung; không cuộn ngang ở 375 px.
- [ ] Dùng được bằng bàn phím, focus nhìn thấy, axe không lỗi serious/critical.
- [ ] Có cả chế độ sáng và tối, không có màu viết cứng.
- [ ] Ảnh chụp đã được xem bằng mắt và lưu ở `docs/evidence/<mã-task>/`.
- [ ] `lint`, `vue-tsc`, Vitest, Playwright đều xanh.

---

## 13. Bộ tài liệu UI/UX sẽ có

Các file dưới đây được tạo dần, gắn với task trong kế hoạch:

| File | Khi nào | Task |
| :--- | :--- | :-: |
| `ui-guidelines.md` (file này) | Đã có | - |
| `design-system.md` (token, màu, chữ, khoảng cách) | Cùng nền tảng giao diện | P1-13 |
| `component-catalog.md` (props, slots, trạng thái, ảnh từng component) | Cùng nền tảng giao diện, cập nhật mỗi khi thêm component | P1-13 trở đi |
| `interaction-patterns.md` (search, filter, phân trang, xoá, thông báo) | Đã có (rút từ các màn P1-15) | P1-15 |
| `responsive-guidelines.md`, `accessibility.md` | Đã có (rút từ các màn P1-13 đến P1-15) | P1-15 |
