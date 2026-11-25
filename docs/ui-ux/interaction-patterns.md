# Nexus Workspace - Mẫu tương tác

Các mẫu dưới đây rút ra từ những màn hình đã làm ở P1-15 (vai trò, thành viên, token tích hợp, cài đặt, trang lỗi). Mỗi mẫu nói **làm thế nào** và **chỗ nào trong code đang làm vậy**. Quy tắc chung (nút, màu, trạng thái bắt buộc) ở `ui-guidelines.md`; props của từng component ở `component-catalog.md`. Mẫu nào chưa có màn hình dùng thật thì chưa được ghi ở đây.

## 1. Danh sách có tìm kiếm, lọc, phân trang

- Trang, số dòng, sắp xếp, bộ lọc và ô tìm kiếm nằm **trong URL**, tên theo API: `?search=an&filter[role_id]=...&filter[membership_status]=ACTIVE&sort=created_at&page=2&per_page=20`. F5, nút Back và link chia sẻ giữ nguyên ngữ cảnh. Giá trị sai hoặc thiếu rơi về mặc định, không ném lỗi (`useTableQuery`).
- Ô tìm kiếm chờ **300 ms** sau lần gõ cuối rồi mới ghi vào URL; chữ tìm được cắt khoảng trắng hai đầu. Đổi bộ lọc hay ô tìm kiếm thì **về trang 1**; đổi trang, sắp xếp hay bộ lọc thì **giữ** ô tìm kiếm; nút "đặt lại" xoá cả bốn thứ.
- Danh sách nhỏ và có trần cứng (vai trò tối đa 100, token tối đa 50 mỗi workspace) không phân trang và không có thanh lọc. Chỉ dùng khi trần được backend bảo đảm.
- Cấu trúc trang: `PageHeader` (tiêu đề, mô tả, hành động chính bên phải), thanh lọc, `BaseTable`, `BasePagination`.

## 2. Bốn trạng thái của một danh sách

| Trạng thái | Hiển thị |
| :-- | :-- |
| Đang tải | Khung xương trong bảng, vùng bảng có `aria-busy` |
| Rỗng thật | `EmptyState` nói **chưa có gì** ("Chưa có thành viên nào") và, khi có quyền, nút tạo |
| Rỗng do lọc | Câu **khác** ("Không có thành viên phù hợp"), để người dùng biết bộ lọc mới là nguyên nhân |
| Lỗi | Thông báo riêng của màn hình ("Không tải được danh sách token") kèm nút **Thử lại** |

Lỗi mạng cũng hiện ở trạng thái lỗi, không bao giờ ở trạng thái rỗng: truy vấn dùng `networkMode: 'always'` (xem `app/queryClient.ts`), ngoại tuyến vẫn gửi request và nhận lỗi mạng.

## 3. Hành động trên một dòng

- Icon-only trong cột cuối, căn phải, `aria-label` **có tên đối tượng**: "Đổi vai trò của Lê Thị Hoa", "Thu hồi token Đồng bộ ERP". Trình đọc màn hình đọc ra đúng dòng nào, và test tìm theo tên đó.
- Dòng mà **quy tắc nghiệp vụ** cấm thao tác (chủ sở hữu, chính mình, người bị tạm khoá) thì nút **vẫn hiện nhưng bị khoá**, để người dùng thấy thao tác tồn tại mà không dùng được. Tên truy cập của nút bị khoá là **chính lý do khoá** ("Chủ sở hữu không đổi vai trò ở đây", "Bạn không thể tự thay đổi vai trò của chính mình"), thay cho tên thao tác, để trình đọc màn hình và tooltip nói được vì sao; test tìm nút khoá theo lý do đó. Thao tác mà **người dùng không có quyền** thì **ẩn hẳn** (nút "Tạo vai trò" không có trong DOM khi thiếu `role.create`).
- Ẩn/khoá chỉ để tiện dùng; backend luôn kiểm tra lại.

## 4. Xác nhận thao tác phá huỷ

`await confirm({ title, message, confirmLabel, danger: true })` từ `useConfirm`, trả về `true`/`false`.

- Tiêu đề **nêu tên đối tượng** ("Thu hồi token Đồng bộ ERP?"), phần mô tả nói **hậu quả** ("token ngừng dùng được ngay").
- Nút xác nhận mang **động từ** của thao tác ("Thu hồi", "Xoá vai trò"), không phải "OK". `danger` đặt tiêu điểm lên nút Huỷ.
- Escape, bấm nền, chuyển trang đều trả `false`: không có đường nào vô tình xác nhận.
- Sau khi xác nhận: thành công thì làm tươi danh sách rồi báo bằng toast; lỗi 404 (đối tượng đã mất do người khác) thì **vẫn làm tươi danh sách** và báo nhẹ bằng toast `info`, không báo lỗi.

## 5. Sửa nhanh trong hộp thoại

Dùng cho thao tác nhỏ trên một dòng (đổi vai trò, tạo vai trò, tạo token).

- Nút Lưu **khoá** cho đến khi có thay đổi thật; có `loading` khi gửi và chặn gửi trùng.
- Giữ nguyên dữ liệu đã nhập khi lỗi. Thành công thì đóng hộp thoại và hiện toast có **tên đối tượng** ("Đã cập nhật vai trò của Lê Thị Hoa").
- Nội dung tải riêng (danh sách vai trò để chọn) có trạng thái tải và lỗi **bên trong** hộp thoại, với nút Thử lại; Lưu khoá trong lúc đó.

## 6. Sửa nhiều thứ một lần: bản nháp cục bộ

Dùng cho ma trận quyền của vai trò (nhiều công tắc, lưu một lần).

- Trang đọc mặc định; bấm **Chỉnh sửa quyền** mới mở các công tắc. Thay đổi nằm trong bản nháp ở máy, chưa gửi.
- Thanh dính đáy nêu **số thay đổi** ("Đã thay đổi 3 quyền") với **Huỷ chỉnh sửa** và **Lưu thay đổi**; Lưu khoá khi chưa đổi gì. Mục đã đổi so với bản đã lưu được đánh dấu trong ma trận.
- Rời trang khi còn thay đổi chưa lưu: chuyển route hỏi "Bỏ các thay đổi chưa lưu?" với **Ở lại** / **Bỏ thay đổi**; đóng tab hay F5 dùng cảnh báo `beforeunload` của trình duyệt. Huỷ chỉnh sửa khi có thay đổi cũng hỏi.
- Hai người sửa cùng lúc: **người lưu sau thắng** (quyết định 20/11/2026; khoá lạc quan nằm trong backlog, cần backend hỗ trợ).

## 7. Lỗi nghiệp vụ do màn hình giải thích

Hook HTTP dùng chung chỉ lo những lỗi **không có nghĩa riêng**: 401 (về đăng nhập), 403 `forbidden` thuần (toast + đọc lại quyền), 429, 5xx và lỗi mạng. Lỗi có mã nghiệp vụ thì **màn hình tự giải thích**, bằng bảng mã → câu chữ đặt cạnh module (`memberErrors.ts`, `tokenErrors.ts`).

- Lỗi nằm **ngay chỗ người dùng đang làm**: khung `role="alert"` trên đầu form hoặc hộp thoại, không phải toast bay đi (ví dụ "đã đạt 50 token, hãy thu hồi bớt").
- 422 đi xuống **từng ô** theo `fields`; nếu không ô nào nhận được thì rơi về một câu chung.
- Lỗi có chi tiết (quyền vượt quá khả năng của người sửa) thì liệt kê **nhãn tiếng Việt** của từng quyền, không để mã kỹ thuật.

## 8. Quyền trên giao diện

- **Trang**: route khai báo `meta.permission`; thiếu quyền thì vào trang 403 (khung giữa, có lối về trang chủ và đổi workspace).
- **Menu**: mục ẩn cho đến khi quyền tải xong (mặc định từ chối) và ẩn nếu thiếu quyền; trang 403 không có menu nên test kiểm menu ở trang chủ.
- **Quyền đổi giữa chừng** (vai trò vừa bị sửa): 403 `forbidden` thuần làm hiện toast và đọc lại quyền, nút theo đó thay đổi.
- Thông tin phụ cần quyền riêng thì **không gọi khi thiếu quyền** thay vì gọi rồi nhận 403: tên người tạo token chỉ tra danh sách thành viên khi có `member.view`, không có thì "Không rõ".

## 9. Bí mật chỉ hiện một lần (token)

Khi server chỉ cho thấy bí mật một lần:

1. Hộp thoại có **hai bước**: form, rồi màn kết quả với cảnh báo "chỉ hiển thị một lần".
2. Màn kết quả **không đóng được** bằng Escape, bấm nền hay nút đóng (`BaseDialog` với `dismissible=false`); chỉ nút "Tôi đã lưu token" đóng được.
3. Bí mật hiện trong khung `font-mono` tự ngắt dòng, có nút **Sao chép** (icon `Copy` đổi sang `Check`). Clipboard bị từ chối hoặc không có thì **bôi đen sẵn** để chép tay và báo.
4. Bí mật **không ở đâu ngoài hộp thoại**: mutation đặt `gcTime: 0` và `reset()` ngay khi nhận kết quả, xoá khỏi state khi đóng hoặc huỷ dựng; không vào cache truy vấn, URL hay storage.

## 10. Thông báo

| Loại | Dùng cho | Ví dụ |
| :-- | :-- | :-- |
| Toast `success` | Thao tác vừa xong, có tên đối tượng | "Đã xoá vai trò Kho." |
| Toast `info` | Việc đã được làm bởi người khác | "Token Đồng bộ ERP đã được thu hồi trước đó. Danh sách đã được tải lại." |
| Toast `warning`, `error` | Điều chung cho cả trang (quá nhanh, máy chủ lỗi, mất mạng) | "Không kết nối được tới máy chủ" |
| Khung `role="alert"` tại chỗ | Lỗi của thao tác đang làm | Xem mục 7 |
| Dải `role="status"` đầu trang | Trạng thái kéo dài của cả ứng dụng | Dải ngoại tuyến |

## 11. Khi cả trang hỏng

- Màn hình hỏng lúc **vẽ** (setup, render, hook) được `ErrorBoundary` thay bằng trang "Đã có sự cố" (`/500`), có **Tải lại trang** và **Về trang chủ** (tải mới hoàn toàn, vì sau sự cố không tin được state); chuyển trang kế tiếp thì ứng dụng trở lại. Lỗi ném trong trình xử lý sự kiện hoặc watcher **không** bị bắt: màn hình vẫn còn và thường đã có thông báo riêng.
- Trang không tải được code (`router.onError`): còn mạng thì sang `/500`; mất mạng thì **ở lại trang cũ** và báo lỗi mạng, vì "máy chủ gặp sự cố" sẽ sai nguyên nhân.
- **Ngoại tuyến**: dải cố định đầu trang giữ nguyên nội dung bên dưới; có mạng lại thì dải biến mất và toast "Đã kết nối lại."; dữ liệu lỗi được Vue Query đọc lại khi có mạng. Không có trang `/offline` riêng: ứng dụng một trang không có service worker thì không phục vụ được lúc tải mới khi không có mạng.
