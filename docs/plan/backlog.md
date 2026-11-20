# Backlog (việc đã nhận diện, chưa xếp vào task)

Mỗi mục có lý do chưa làm và thời điểm nên xem lại. Chuyển thành task khi được duyệt.

| Mục | Vì sao chưa làm | Xem lại ở |
| :--- | :--- | :-: |
| Quét bí mật trong repo (ví dụ Gitleaks) trên CI | Cần thêm một action của bên thứ ba; phải đánh giá nguồn, phiên bản và quyền truy cập trước. Hiện chỉ có `composer audit --locked` và quy tắc không commit `.env` | Task bảo mật riêng, chậm nhất ở P7-06 |
| Quét lỗ hổng cho phụ thuộc frontend (`npm audit`) | Chưa có `frontend/` | P1-13 |
| Nâng phiên bản action trong CI (`actions/checkout`, `actions/cache`, `shivammathur/setup-php`) | GitHub cảnh báo Node 20 đang bị ép lên Node 24; chưa ảnh hưởng | Khi tới P1-13 hoặc khi có cảnh báo mới |
| Nhãn `ubuntu-latest` chuyển sang Ubuntu 26 | GitHub thông báo; chưa ảnh hưởng. Cân nhắc ghim phiên bản runner | Khi CI có thay đổi lớn |
| Đo độ phủ ở máy dev (cài PCOV trên Windows) | Hệ thống chặn việc tải và nạp DLL; hiện đo độ phủ ở CI Linux | Khi cần, user quyết |
| Nơi lưu job thất bại (`failed_jobs`) khi chuyển queue sang Redis | Mặc định của Laravel là bảng `failed_jobs` (chưa có trong schema); payload chứa dữ liệu của nhiều tenant nên cần quyết định: bảng nền tảng không RLS chỉ role admin đọc được, hoặc cột `tenant_id` + RLS + provider tùy chỉnh. `.env.example` vẫn để `QUEUE_CONNECTION=sync` cho tới khi chốt | Trước khi bật queue Redis ngoài test, chậm nhất ở Gate P1-16 |
| Sửa hồ sơ workspace (tên, ...) và cài đặt workspace | P1-15 chỉ đọc: plan không nêu cài đặt nào, backend chưa có API sửa; làm màn sửa lúc này là đoán | Khi có yêu cầu cụ thể (Phase 2 trở đi) |
| `GET /members` thu hẹp bằng danh sách id khi tìm kiếm hoặc lọc vai trò | Hợp lý cho workspace hàng trăm đến vài nghìn người; lớn hơn thì cần truy vấn nối qua view hoặc bảng chỉ mục | Khi một workspace vượt vài nghìn thành viên, hoặc ở Gate P1-16 (đo hiệu năng) |
| Khoá lạc quan khi sửa quyền của vai trò (`ETag` và `If-Match`, hoặc cột phiên bản) | Hai người sửa cùng một vai trò thì người lưu sau ghi đè; FE tự tải lại trước khi lưu vẫn có khoảng hở nên cần backend; hiếm ở quy mô Phase 1 (user chốt 20/11) | Khi có nhiều quản trị viên dùng đồng thời, hoặc ở Gate P1-16 |
