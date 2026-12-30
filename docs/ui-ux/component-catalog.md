# Danh mục component

Phạm vi: API của các component dùng chung ở `frontend/src/components/` và khung giao diện ở `frontend/src/app/layouts/`. File này **không** nhắc lại token màu, cỡ chữ, khoảng cách (xem [design-system.md](design-system.md)) hay nguyên tắc UX (xem [ui-guidelines.md](ui-guidelines.md)). Cập nhật file này trong cùng commit khi thêm hoặc đổi component.

Xem trực tiếp: chạy `VITE_PLAYGROUND=true npm run dev` rồi mở `/playground` (component) và `/playground/layout/dashboard` (khung; thêm `?variant=platform` cho khung quản trị hệ thống). Ảnh sinh tự động bởi `npm run test:e2e`, lưu ở `docs/evidence/P1-13/screenshots/`:

| Ảnh | Nội dung |
| --- | --- |
| `playground/playground-{375,768,1280,1920}-light.png`, `playground-{375,1280}-dark.png` | Toàn bộ component trong trang Playground |
| `playground/parts/playground-<khung>-<sáng/tối>-<n>.png` | Cùng trang, cắt làm hai phần để xem rõ |
| `layout/layout-<khung>-<sáng/tối>.png`, `layout-collapsed-*`, `layout-drawer-*`, `layout-platform-*` | Khung giao diện: sidebar mở, thu gọn, drawer, quản trị hệ thống |

## Quy ước chung

- Mọi chữ hiển thị đi qua `t()` (vue-i18n, chỉ tiếng Việt). ESLint cấm chữ trần trong template. Component nhận nhãn qua prop (`label`, `closeLabel`...), không tự chứa chữ, trừ các chuỗi cố định dưới `common.*`.
- Màu chỉ dùng token ngữ nghĩa (`bg-surface`, `text-content`, `border-line`...). ESLint cấm màu cố định.
- `src/components` không được import `@/services/*`: component chỉ nhận dữ liệu qua props và phát sự kiện.
- Biến thể trạng thái (thành công, cảnh báo, lỗi) luôn có **biểu tượng hoặc chữ đi kèm màu**, không dựa vào màu đơn thuần.
- Các thành phần có lớp phủ (Dialog, Drawer, Dropdown, Tooltip, Select) dựa trên `reka-ui`: đã có sẵn khoá tiêu điểm, Escape, trả tiêu điểm về nút mở.
- Biểu tượng dùng `lucide-vue-next`. Nút chỉ có biểu tượng phải có `aria-label`.

## Quy tắc cho màn hình mới

1. Dùng component trong danh mục này trước khi viết mới. Cần biến thể mới thì thêm vào component, không sao chép.
2. Mỗi màn hình mới phải có **một ca axe** (mẫu: `frontend/tests/e2e/pages.spec.ts`), chạy ở khung `desktop` và `mobile`, cả sáng và tối, không có vi phạm `serious`/`critical`.
3. Mỗi màn hình mới có ảnh bằng chứng theo quy ước `docs/evidence/<task>/screenshots/<trang hoặc tính năng>/` và phải được xem từng ảnh.
4. Danh sách dùng `useTableQuery` để giữ trang, cỡ trang, sắp xếp, bộ lọc trong URL.

---

## Biểu mẫu và hành động (`components/ui/`)

### BaseButton

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `variant` | `primary` \| `secondary` \| `danger` \| `ghost` | `primary` |
| `size` | `sm` \| `md` \| `lg` | `md` |
| `type` | `button` \| `submit` \| `reset` | `button` |
| `loading` | boolean | `false` |
| `disabled` | boolean | `false` |
| `iconOnly` | boolean | `false` |

Slot: mặc định (nhãn, biểu tượng). Sự kiện: `click` (thuộc tính gốc). Trạng thái: hover, focus-visible, disabled, loading. `loading` cũng làm nút vô hiệu (thuộc tính `disabled` gốc), nên không bấm được và không vào được bằng Tab: một biểu mẫu không gửi hai lần.

### BaseIconButton

Nút chỉ có biểu tượng, luôn kèm tooltip lấy từ `aria-label`.

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `icon` | `Component` (bắt buộc) | |
| `variant` | như BaseButton | `ghost` |
| `size` | như BaseButton | `md` |
| `type` | như BaseButton | `button` |
| `loading`, `disabled` | boolean | `false` |
| `tooltip` | boolean | `true` |

`aria-label` là thuộc tính bắt buộc (không phải prop). Đặt `:tooltip="false"` khi nút nằm trong lớp phủ vừa mở (nút đóng của Dialog/Drawer): nếu không tooltip sẽ nhận phím Escape đầu tiên và lớp phủ không đóng ngay.

### BaseInput

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `label` | string (bắt buộc) | |
| `modelValue` | string | `''` |
| `type` | `text` \| `email` \| `password` \| `search` \| `tel` \| `url` \| `number` | `text` |
| `placeholder`, `hint`, `error` | string | |
| `required`, `disabled`, `readonly` | boolean | `false` |

Sự kiện: `update:modelValue`. Nhãn luôn hiện (không dùng placeholder thay nhãn). `error` và `hint` được nối vào `aria-describedby`, lỗi đứng trước. Thuộc tính khác (`name`, `autocomplete`...) đi thẳng vào thẻ `input`.

### BaseTextarea

Văn bản nhiều dòng. Nhãn, `hint`, `error`, `aria-describedby` và cách chuyển thuộc tính khác giống BaseInput.

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `label` | string (bắt buộc) | |
| `modelValue` | string | `''` |
| `rows` | number | `4` |
| `placeholder`, `hint`, `error` | string | |
| `required`, `disabled` | boolean | `false` |

Sự kiện: `update:modelValue`. Người dùng kéo được chiều cao, không kéo được chiều ngang.

### BaseSelect

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `label` | string (bắt buộc) | |
| `options` | `{ value, label, disabled? }[]` | |
| `modelValue` | string | |
| `placeholder`, `hint`, `error` | string | |
| `required`, `disabled` | boolean | `false` |
| `hideLabel` | boolean | `false` |

`hideLabel` đưa nhãn ra khỏi màn hình nhưng vẫn giữ cho trình đọc màn hình (`sr-only`): dùng cho hàng mà chữ bên cạnh đã gọi tên trường (ma trận quyền).

Sự kiện: `update:modelValue` (chỉ phát khi giá trị là chuỗi). Điều hướng bằng bàn phím theo `reka-ui` Select. Quy ước `aria-describedby` giống BaseInput.

### BaseSwitch

Công tắc bật/tắt: thực chất là `<input type="checkbox" role="switch">` nên Space bật/tắt và trình đọc màn hình đọc "bật" hoặc "tắt".

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `label` | string (bắt buộc) | |
| `modelValue` | boolean | `false` |
| `hint` | string | |
| `hideLabel` | boolean | `false` |
| `disabled` | boolean | `false` |

`hideLabel` như ở BaseSelect (nhãn vẫn có cho trình đọc màn hình). Sự kiện: `update:modelValue` (boolean). Tiêu điểm hiện bằng viền quanh rãnh công tắc.

### BaseTabs

| Prop | Kiểu |
| --- | --- |
| `items` | `{ value, label, disabled? }[]` |
| `modelValue` | string |
| `label` | string (tên của nhóm tab, bắt buộc) |

Slot có tên theo `value` của từng tab (nội dung panel). Sự kiện: `update:modelValue`. Phím mũi tên chuyển tab, bỏ qua tab `disabled`.

### BaseDropdown

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `items` | `{ value, label, icon?, danger?, disabled? }[]` | |
| `align` | `start` \| `center` \| `end` | |

Slot mặc định: nút mở (phần tử kích hoạt). Sự kiện: `select(value)`. Mục `danger` hiển thị màu nguy hiểm kèm nhãn. Menu có thể mở bằng Enter/Space/mũi tên xuống. Menu **không modal** (P2-09): menu modal ẩn cả trang khỏi công nghệ hỗ trợ trong khi nút kích hoạt, nằm trong trang, vẫn giữ focus (axe `aria-hidden-focus`), và khoá trang khi mở hộp thoại từ một mục. Menu vẫn đóng bằng Escape, bấm ra ngoài và bàn phím. Khi mở hộp thoại từ một mục, nút kích hoạt bị gỡ cùng menu nên hộp thoại không trả được focus: trang tự trả focus về chỗ cũ (xem `DepartmentsPage`).

### BaseTooltip

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `text` | string | |
| `side` | `top` \| `right` \| `bottom` \| `left` | `top` |
| `delay` | number (ms) | `300` |
| `disabled` | boolean | `false` |

Slot: phần tử được chú thích. Mở khi hover **và khi focus** bàn phím. Không đặt thông tin thiết yếu chỉ trong tooltip.

### BaseBadge

`variant`: `neutral` \| `primary` \| `success` \| `warning` \| `danger` \| `info` (mặc định `neutral`). Slot mặc định: nội dung. Dùng cho nhãn đếm hoặc phân loại, không dùng thay trạng thái (xem BaseStatus).

### BaseSkeleton

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `shape` | `text` \| `block` \| `circle` | `text` |
| `width`, `height` | chuỗi CSS | |

Khung chờ tải (`animate-pulse`), ẩn khỏi trình đọc màn hình (`aria-hidden`). Chưa có xử lý riêng cho chế độ giảm chuyển động.

## Lớp phủ (`components/ui/`)

### BaseDialog

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `open` | boolean | |
| `title` | string | |
| `description` | string | |
| `closeLabel` | string (bắt buộc) | |
| `size` | `sm` \| `md` \| `lg` | `md` |
| `closeOnOverlay` | boolean | `true` |
| `dismissible` | boolean | `true` |

Slot: mặc định (thân), `footer`. Sự kiện: `update:open`. Escape đóng, tiêu điểm trả về nút mở. Dùng `v-model:open`. `dismissible` false tắt cả Escape, bấm ra ngoài và nút đóng, cho hộp thoại đang giữ thứ không hiện lại được (token vừa tạo): nội dung tự đóng bằng nút của nó.

### BaseDrawer

Như BaseDialog nhưng không có `size`/`closeOnOverlay`; có `side`: `left` \| `right` (mặc định `right`). Slot: mặc định, `footer`. Sự kiện: `update:open`. Khung giao diện dùng bản `left` làm menu trên điện thoại.

## Hiển thị dữ liệu (`components/data-display/`)

### BaseTable

Bảng có sắp xếp, chọn dòng, trạng thái tải/lỗi/rỗng. Generic theo kiểu dòng.

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `label` | string (tên bảng, bắt buộc) | |
| `columns` | `TableColumn[]` (`key`, `label`, `sortable?`, `align?`, `sticky?`, `rowHeader?`, `hideLabel?`) | |
| `rows` | `Row[]` | |
| `rowKey` | string | `id` |
| `loading` | boolean | `false` |
| `error` | string \| null | `null` |
| `sort` | string (`field` tăng, `-field` giảm) | `''` |
| `defaultSort` | string | `''` |
| `selectable` | boolean | `false` |
| `selected` | string[] (khoá dòng) | `[]` |
| `rowLabel` | `(row) => string` (nhãn ô chọn) | |
| `emptyTitle`, `emptyDescription` | string | |

Khi không có hàng nào và không có nút Thử lại (trạng thái rỗng hoặc đang tải), vùng cuộn ngang của bảng tự nhận một điểm dừng bàn phím (`tabindex=0`, `role=region`, `aria-label` là `label`), để người dùng bàn phím cuộn được trên màn hẹp.

Slot: `cell-<key>` (`row`, `value`), `empty-action`. Sự kiện: `update:sort`, `update:selected`, `retry`. Thứ tự trạng thái: có dữ liệu thì hiện dòng (đang tải lại thì phủ LoadingOverlay); chưa có dữ liệu: đang tải → khung chờ 5 dòng; lỗi → thông báo kèm nút thử lại; rỗng → EmptyState. Cột đánh dấu `sticky` và cột chọn được ghim khi cuộn ngang. Ô tiêu đề cột sắp xếp được có `aria-sort`.

### BasePagination

| Prop | Kiểu | Mặc định |
| --- | --- | --- |
| `page`, `perPage`, `total` | number | |
| `perPageOptions` | `readonly number[]` | `[10, 20, 50, 100]` |

Sự kiện: `update:page`, `update:perPage`. Hiển thị "từ–đến / tổng". Ô chọn số dòng tự ghi "20 / trang"; nhãn "Số dòng mỗi trang" chỉ dành cho trình đọc màn hình. Ở điện thoại, ô chọn nằm bên trái, nút chuyển trang bên phải. `useTableQuery.setPerPage`, `setSort` và đổi bộ lọc đều đưa về trang 1.

### BaseStatus

`variant`: `success` \| `warning` \| `danger` \| `info` \| `neutral` (bắt buộc); `label`: string (bắt buộc). Luôn gồm biểu tượng + chữ + màu. Dùng cho trạng thái của bản ghi (đang hoạt động, bị khoá...).

### BaseAvatar

`name` (bắt buộc), `src` (mặc định `null`), `size`: `sm` \| `md` \| `lg` (mặc định `md`). Khi không có ảnh hoặc ảnh lỗi thì hiện chữ cái đầu của tên (tối đa hai).

### EmptyState

`title` (bắt buộc), `description?`, `icon?: Component`. Slot: `action`.

## Phản hồi (`components/feedback/`)

### Toast

`ToastContainer` đặt **một lần** ở `App.vue` (props `label`, `dismissLabel`). Gọi bằng `useToast()`: `success`, `error`, `warning`, `info` (`message`, `{ title?, duration? }`), `dismiss(id)`, `clear()`. Thời gian mặc định 4s (thành công, thông tin), 6s (cảnh báo), 8s (lỗi); `duration: 0` giữ đến khi đóng. Tối đa 5 toast, cái cũ nhất bị bỏ trước. Dừng đếm giờ khi di chuột hoặc tiêu điểm bàn phím nằm trong toast. `success`/`info` dùng `role="status"`, `warning`/`error` dùng `role="alert"`.

### Confirm

`ConfirmHost` đặt **một lần** ở `App.vue`. Gọi `await confirm({ title, message?, confirmLabel?, cancelLabel?, danger? })` từ `useConfirm`, trả về `true` hoặc `false`. Thay cho `window.confirm`. Escape, bấm nền, câu hỏi mới thay thế, đổi route đều trả lời `false`. `danger` đổi nút xác nhận sang màu nguy hiểm và đặt tiêu điểm lên nút Huỷ. `ConfirmDialog` là phần hiển thị (props `open`, `title`, `message?`, `confirmLabel`, `cancelLabel`, `danger?`, `loading?`; sự kiện `confirm`, `cancel`), không dùng trực tiếp trong màn hình.

### LoadingOverlay

`active` (boolean), `label` (string, đọc cho trình đọc màn hình). Slot mặc định là vùng bị phủ. Khi `active`, vùng bị `inert` (không bấm, không Tab vào được) và có `aria-busy`.

### OfflineBanner

Đặt **một lần** ở `App.vue`, không props. Dải `role="status"` dính đầu trang khi trình duyệt báo ngoại tuyến (`useOnline`, đọc `navigator.onLine` và sự kiện `online`/`offline` của cửa sổ); nội dung trang bên dưới giữ nguyên. Có mạng lại thì dải biến mất và hiện toast "Đã kết nối lại." (không hiện nếu chưa từng ngoại tuyến). Vue Query tự đọc lại dữ liệu lỗi khi có mạng. `createQueryClient` (`app/queryClient.ts`) đặt `networkMode: 'always'` cho truy vấn và mutation: ngoại tuyến vẫn gửi request và báo lỗi mạng, không để danh sách dừng ở trạng thái rỗng.

### ErrorBoundary

Đặt **một lần** ở `App.vue`, bọc khung và trang. Màn hình hỏng khi đang vẽ (setup, render, hook vòng đời) được thay bằng `ServerErrorPage` trong `AuthLayout`; chuyển trang kế tiếp thì ứng dụng trở lại. Lỗi ném trong trình xử lý sự kiện hoặc watcher không bị bắt (màn hình vẫn còn và thường có thông báo riêng). Trang `/500` (`ServerErrorPage`, mở cho mọi người) có nút "Tải lại trang" (reload) và liên kết "Về trang chủ" (tải mới hoàn toàn, vì sau sự cố không tin được state). Trang không tải được code (`router.onError`): còn mạng thì sang `/500`, mất mạng thì ở lại trang cũ và báo lỗi mạng.

## Khung giao diện (`app/layouts/`)

`App.vue` chọn khung theo `route.meta.layout`: `app`, `platform` hoặc `auth`. Trang không khai báo `layout` hiện không có khung.

| Component | Vai trò |
| --- | --- |
| `AppLayout` | Khung không gian làm việc: nối `useAuth`, `useTenant`, `usePermission`; menu lọc theo quyền |
| `PlatformLayout` | Khung quản trị hệ thống (nhãn "Quản trị hệ thống", viền cảnh báo, không chọn workspace). Chưa gắn route nào |
| `AuthLayout` | Thẻ giữa trang cho đăng nhập, quên mật khẩu, 403, 404 |
| `AppShell` | Khung hiển thị thuần: skip link, topbar 64px, sidebar 256px (thu gọn 72px) hoặc Drawer trái dưới 1024px, `<main id="main-content">`. Props: `variant`, `menu`, `user`, `workspaces?`, `currentWorkspaceId?`; sự kiện `selectWorkspace`, `logout` |
| `AppTopbar`, `AppSidebar`, `SidebarLink` | Các phần của khung |
| `WorkspaceSwitcher`, `UserMenu`, `ThemeToggle` | Thành phần của topbar |
| `PageHeader` | Tiêu đề trang + breadcrumb. Props `title?`, `description?`, `breadcrumb?`; mặc định lấy từ `route.meta.titleKey` và `route.meta.breadcrumb`. Slot `actions` |
| `AppBreadcrumb` | Props `items: { label, to? }[]`; mục cuối là `aria-current="page"` |

Menu khai báo tĩnh ở `src/app/navigation/menu.ts` (`{ key, labelKey, icon, to, permission?, plan?, children? }`). Mục có `permission` ẩn cho đến khi quyền tải xong (mặc định từ chối); nhóm không còn mục con hiện được thì ẩn. Lựa chọn sidebar lưu ở `localStorage` khoá `nexus.sidebar`; không có lựa chọn thì tự thu gọn từ 1024 đến 1279px và mở từ 1280px.

## Truy cập (a11y) đã đảm bảo ở tầng component

- Landmark: `header`, `nav` (có `aria-label`), `main#main-content`; skip link là phần tử Tab đầu tiên.
- Tiêu điểm nhìn thấy được qua lớp `focus-ring`.
- Axe (WCAG 2.1 A/AA) không có `serious`/`critical` trên Playground, các khung layout (sáng/tối, thu gọn, drawer, quản trị hệ thống) và các trang khung giữa (`/forgot-password`, `/reset-password`, 404).
