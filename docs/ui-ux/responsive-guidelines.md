# Nexus Workspace - Hướng dẫn responsive

Rút ra từ các màn hình P1-13 đến P1-15, đã chụp và kiểm ở bốn khung. Bảng tổng quát (sidebar, bảng, form, dialog) ở `ui-guidelines.md` mục 10; file này ghi **cách đã làm và lỗi đã gặp**.

## 1. Bốn khung kiểm

| Khung | Rộng | Dùng để |
| :-- | :-: | :-- |
| mobile | 375 | Khung hẹp nhất phải dùng được; không cuộn ngang trang |
| tablet | 768 | Điểm giữa: sidebar vẫn là drawer, form đã có thể hai cột |
| desktop | 1280 | Khung chính; sidebar cố định |
| wide | 1920 | Nội dung không giãn vô tận |

Ảnh sáng chụp đủ bốn khung, ảnh tối ở 375 và 1280. Sidebar chuyển thành drawer **dưới 1024 px**, nên 768 vẫn là drawer.

## 2. Một quy tắc đo được: không cuộn ngang trang

Ở mọi khung, `document.documentElement.scrollWidth` không vượt `window.innerWidth`. Các e2e của token và cài đặt kiểm đúng điều này. Vùng cuộn ngang **có chủ đích** (bảng nhiều cột) nằm **trong khung của nó**, không kéo cả trang.

## 3. Cách xử lý từng thành phần

### Menu
Dưới 1024 px menu nằm trong drawer. Test và người dùng phải **mở menu trước** khi tìm mục; test dùng nút "Mở menu" nếu nút đang hiện.

### Bảng nhiều cột
Bảng cuộn ngang trong khung của nó (`BaseTable`), không đổi sang thẻ. Hệ quả cần nhớ: khi bảng **rỗng hoặc đang tải** trên điện thoại, vùng cuộn không có gì focus được, và axe báo `scrollable-region-focusable`. Vì vậy vùng cuộn nhận một điểm dừng bàn phím (`tabindex=0`, `role=region`, `aria-label` là tên bảng) đúng khi không có hàng. Bảng toàn chữ không có điều khiển trong hàng vẫn có nguy cơ tương tự; màn nào thêm kiểu bảng đó phải chạy axe ở 375 px.

### Ma trận nhiều lựa chọn (quyền của vai trò)
Không dùng bảng ma trận cuộn ngang. Mỗi quyền là **một khối**: mã và mô tả ở trên, điều khiển (công tắc hoặc ô chọn phạm vi) ở dưới trên điện thoại; từ `sm` trở lên hai phần nằm cùng hàng (`flex-col` rồi `sm:flex-row`). Ô chọn phạm vi chiếm đủ bề rộng trên điện thoại, cố định `w-52` từ `sm`.

### Thanh lọc
Xếp **cột** trên điện thoại, một hàng từ khung rộng hơn.

### Hộp thoại
Nội dung dài cuộn **trong hộp thoại**. Ở 375 px nút gửi của form dài có thể nằm dưới đáy khung nhìn và phải cuộn trong hộp thoại mới tới (đã ghi nhận ở form tạo token); chụp ảnh hộp thoại ở khung nhìn, không chụp cả trang.

### Thanh hành động dính đáy
Dùng khi người dùng sửa một trang dài và nút Lưu không được trôi khỏi tầm mắt (`sticky bottom-0`). Trên điện thoại thanh **tràn mép** (`-mx-4`) để ăn khớp lề trang, từ `sm` trở lên thành thẻ bo góc. Nội dung thanh xuống dòng (`flex-wrap`) khi hẹp. Ảnh chụp thanh dính cũng phải chụp ở khung nhìn, vì ảnh cả trang đặt thanh ở giữa trang.

### Chuỗi dài không có điểm ngắt
Token, mã, slug, id, email: `font-mono break-all` (hoặc `break-words` cho tên), và cha trực tiếp có `min-w-0` để flex không chống lại việc ngắt dòng. Token tạo xong dài 60 đến 80 ký tự phải nằm gọn ở 375 px.

### Danh sách thông tin (nhãn - giá trị)
Dùng `<dl>`: một cột xếp chồng trên điện thoại, lưới `sm:grid-cols-[10rem_1fr]` từ `sm`. Chiều rộng cột nhãn cố định để các giá trị thẳng hàng.

### Dải trạng thái ngoại tuyến
`sticky top-0`, nằm trên cùng của mọi khung (kể cả khung giữa), chữ tự xuống dòng; nội dung bên dưới giữ nguyên.

## 4. Cách làm một màn hình mới

1. Dựng ở 375 px **trước**, rồi mở rộng.
2. Chạy e2e giả lập ở cả bốn khung; thêm ca kiểm `scrollWidth` cho trang có bảng, chuỗi dài hay thanh dính.
3. **Mở ảnh ra xem** ở 375 và 1280 (sáng và tối) trước khi coi là xong; test xanh chưa chứng minh hộp thoại không cắt mất nút.
4. Nếu điều khiển của màn hình nằm ngoài khung nhìn ở 375 px, ghi vào evidence để người sau không tưởng là lỗi.

## 5. Chưa kiểm được

- Máy thật (cảm ứng, bàn phím ảo che hộp thoại, thanh địa chỉ co giãn): mới kiểm bằng Chromium giả lập khung. Việc này nằm ở cổng P1-16.
- Firefox và WebKit: cùng cổng P1-16.
