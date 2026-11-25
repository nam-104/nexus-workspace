# Nexus Workspace - Truy cập (a11y)

Chuẩn: WCAG 2.1 mức A và AA. Mục tiêu đo được: **axe không có lỗi `serious` hay `critical`** trên mỗi màn hình, ở chế độ sáng và tối, trên desktop và điện thoại. File này ghi cách kiểm, những gì đã được bảo đảm ở tầng component, và **các lỗi axe đã bắt được thật** để không lặp lại. Danh sách a11y của từng component ở `component-catalog.md`.

## 1. Cách kiểm

- **axe trong e2e**: `AxeBuilder` với các tag `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa`; chỉ `critical` và `serious` làm hỏng test. Mỗi màn hình mới có một ca axe cho cả sáng và tối ở desktop và mobile (bên cạnh spec của màn hình, hoặc trong `pages.spec.ts` cho trang khung giữa).
- Chạy axe **sau** khi màn hình đã vào đúng trạng thái cần kiểm (dữ liệu đã tải, hộp thoại đã mở), không kiểm trang đang tải rồi kết luận cho cả màn.
- Phải kiểm riêng các trạng thái **ít gặp**: bảng rỗng, bảng đang tải, trạng thái lỗi, chế độ sửa, hộp thoại mở. Các lỗi thật ở mục 4 đều chỉ lộ ra ở trạng thái như vậy.
- Test tìm phần tử **theo vai trò và tên** (`getByRole`, `getByLabel`), không theo class. Nếu một điều khiển không tìm được theo tên thì người dùng trình đọc màn hình cũng không tìm được.
- Tên khớp theo chuỗi con: khi hai điều khiển có tên lồng nhau ("Admin" và "Quản trị viên"), dùng `exact: true`.
- axe không thay được người xem: kiểm bàn phím bằng tay (mục 3) cho mọi điều khiển mới.

## 2. Đã bảo đảm ở tầng component

| Vấn đề | Cách làm |
| :-- | :-- |
| Điều hướng | Skip link là phần tử Tab đầu tiên và **chuyển tiêu điểm** vào `main#main-content`; `header`, `nav` (có `aria-label`), `main` |
| Tiêu điểm nhìn thấy | Lớp `focus-ring` trên mọi điều khiển |
| Nút chỉ có icon | `aria-label` có **tên đối tượng** ("Thu hồi token Đồng bộ ERP"), kèm tooltip |
| Nhóm công tắc | `fieldset` và `legend`, mỗi công tắc có nhãn; gợi ý và lỗi nối bằng `aria-describedby` |
| Lỗi form | Dưới trường, có chữ (không chỉ màu); lỗi chung của form là `role="alert"` |
| Trạng thái | Không chỉ màu: `BaseStatus` có **icon và chữ**; huy hiệu như "Sắp hết hạn", "Đã hết hạn" luôn có chữ |
| Thông báo | Toast thành công/thông tin là `role="status"`; cảnh báo/lỗi là `role="alert"`; dải ngoại tuyến là `role="status"` |
| Hộp thoại | Giữ tiêu điểm bên trong, đóng bằng Escape (trừ hộp thoại **không được phép đóng**, mục dưới) |
| Xác nhận phá huỷ | `alertdialog`; nút Huỷ nhận tiêu điểm đầu tiên khi `danger` |
| Bảng | `<caption class="sr-only">` là tên bảng, cột `rowHeader` là `th scope="row"`, đang tải thì `aria-busy` |
| Chuyển động | `prefers-reduced-motion: reduce` đặt `transition-duration: 0s` |

### Hộp thoại không đóng được
Màn token vừa tạo (bí mật chỉ hiện một lần) là trường hợp duy nhất: `BaseDialog` với `dismissible=false` chặn Escape, bấm nền và **bỏ hẳn** nút đóng khỏi DOM. Người dùng bàn phím vẫn thoát được bằng nút "Tôi đã lưu token", nên không có bẫy tiêu điểm.

## 3. Kiểm bằng tay với bàn phím

Mỗi màn hình mới phải qua được:

1. Tab từ đầu trang: skip link, topbar, menu, rồi nội dung theo thứ tự đọc.
2. Mọi điều khiển tới được bằng Tab và thao tác được bằng Enter hoặc Space; tiêu điểm luôn nhìn thấy.
3. Mở hộp thoại: tiêu điểm nằm trong, Escape đóng (trừ ca trên), tiêu điểm trở về nơi mở.
4. Vùng cuộn có nội dung bấm được thì tới được bằng bàn phím; vùng cuộn **không có** gì để focus phải có điểm dừng (mục 4).

## 4. Lỗi axe đã gặp thật và cách sửa

| Lỗi | Nguyên nhân | Cách sửa |
| :-- | :-- | :-- |
| `scrollable-region-focusable` trên `BaseTable` | Bảng nhiều cột, **rỗng hoặc đang tải**, ở 375 px: có vùng cuộn ngang mà bên trong không có gì focus được | Vùng cuộn nhận `tabindex=0`, `role=region`, `aria-label` là tên bảng, **chỉ khi** không có hàng và không có nút Thử lại |
| `color-contrast` khi hover nút | Nút `bg-primary/90`: hạ độ đục làm màu nền nhạt đi và chữ mất tương phản | Làm **đậm** màu khi hover bằng `color-mix(in srgb, var(--primary), black 10%)`, không dùng độ đục |
| Nút bị bắt giữa lúc đổi màu, và số đo lấy ngay sau một thay đổi vẫn thấy kích thước cũ (hai lần CI đỏ ở 15.1 và lúc đóng P1-14) | Quy tắc reduced-motion chỉ **rút ngắn** chuyển tiếp xuống `0.01ms`: chuyển tiếp vẫn bắt đầu, nên phép đo ngay sau đó (axe, test) thấy trạng thái cũ | `transition-duration: 0s` và `transition-delay: 0s` (tắt hẳn); animation giữ `0.01ms` để mã chờ sự kiện kết thúc vẫn nghe được |

Bài học chung: **lỗi a11y thường nằm ở trạng thái hiếm** (rỗng, tải, hover, lúc mới mở). Một màn đạt axe ở trạng thái "đủ dữ liệu" chưa đạt gì cả.

## 5. Màu và tương phản

- Chữ và nền luôn lấy từ **token** (`text-content`, `bg-surface`, `text-warning-ink` trên `bg-warning-soft`), không viết cứng màu; các cặp đó đã được kiểm đạt tương phản ở cả sáng và tối.
- Tương phản phải đạt ở **cả hai chế độ**; mỗi ca axe chạy cả sáng và tối.
- Màu không bao giờ là tín hiệu duy nhất: trạng thái có chữ (và icon với `BaseStatus`), lỗi có chữ giải thích.

## 6. Còn thiếu

- Trình đọc màn hình thật (NVDA, VoiceOver, TalkBack): mới kiểm bằng axe và cấu trúc, chưa nghe thật. Cổng P1-16.
- Phóng to 200% và chỉ chữ (text-only zoom): chưa có ca kiểm tự động.
