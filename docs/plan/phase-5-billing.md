# Phase 5 - Subscriptions & Billing (10 task)

Mục tiêu: gói dịch vụ, giới hạn sử dụng, feature flag, thanh toán, hoá đơn, và console super-admin. Điều kiện bắt đầu: đã qua Gate Phase 4. Phase này **chạm vào mọi module trước đó** (giới hạn chặn thao tác ở Phase 2 đến 4), nên kiểm tra chéo là trọng tâm. Quy tắc chung: [00-nguyen-tac-va-kiem-thu.md](00-nguyen-tac-va-kiem-thu.md).

## Tiến độ

| Task | Tên | Phụ thuộc | Trạng thái | Bằng chứng |
| :-: | :--- | :--- | :-: | :--- |
| P5-01 | Mô hình gói và giới hạn | Gate P4 | Chưa làm | |
| P5-02 | Vòng đời subscription | P5-01 | Chưa làm | |
| P5-03 | Enforce giới hạn trên các module | P5-01, P5-02 | Chưa làm | |
| P5-04 | Feature flag | P5-01 | Chưa làm | |
| P5-05 | Tích hợp cổng thanh toán và webhook | P5-02 | Chưa làm | |
| P5-06 | Hoá đơn | P5-05 | Chưa làm | |
| P5-07 | Console super-admin (tenant, gói, impersonation) | P5-02, P5-06 | Chưa làm | |
| P5-08 | Giao diện gói và thanh toán của tenant | P5-02, P5-03, P5-06 | Chưa làm | |
| P5-09 | Giao diện console super-admin | P5-07 | Chưa làm | |
| P5-10 | Gate Phase 5 | tất cả | Chưa làm | |

---

### P5-01 · Mô hình gói và giới hạn — `Chưa làm`
- **Phụ thuộc:** Gate Phase 4.
- **Việc làm:** bảng `plans` (mã, giá, chu kỳ) và `plan_limits` (số user, dung lượng, số project, tính năng); gói mặc định (`STARTER`...); cột `plan_code` của tenant đã có trở thành khoá tham chiếu thật.
- **Kiểm tra task:** CRUD gói qua super-admin; giới hạn đọc đúng theo gói; đổi giá không ảnh hưởng subscription đang chạy (lưu giá tại thời điểm mua).
- **Kiểm tra chéo:** `db` (đổi `tenants.plan_code` thành FK không làm hỏng dữ liệu và test cũ, nhất là tạo tenant ở P1-12); `rls` (bảng gói là global hay theo tenant: ghi rõ).
- **Xong khi:** migration có dữ liệu cũ vẫn chạy được (thử trên dump có dữ liệu).

### P5-02 · Vòng đời subscription — `Chưa làm`
- **Phụ thuộc:** P5-01.
- **Việc làm:** trạng thái (dùng thử, hoạt động, quá hạn, huỷ, hết hạn), đổi gói (nâng/hạ, tính tỉ lệ), gia hạn, thời gian ân hạn; lịch quét chạy nền theo tenant; ảnh hưởng tới `tenants.status`.
- **Kiểm tra task:** mọi chuyển trạng thái hợp lệ/không hợp lệ; nâng/hạ gói giữa kỳ tính đúng; hết hạn chuyển đúng trạng thái đúng giờ (đồng hồ giả); lịch quét chạy lại không xử lý hai lần.
- **Kiểm tra chéo:** tenant `SUSPENDED` bị `IdentifyTenant` (P1-05) chặn đúng; `tenant` (job lặp tenant); dữ liệu không bị xoá khi hết hạn.
- **Xong khi:** bảng chuyển trạng thái x kết quả có test cho từng ô.

### P5-03 · Enforce giới hạn trên các module — `Chưa làm`
- **Phụ thuộc:** P5-01, P5-02.
- **Việc làm:** middleware/policy kiểm giới hạn (số thành viên khi mời ở P2-05, số project ở P3-02, dung lượng file ở P3-08, số nhân viên ở P2-03...); thông báo lỗi và mã thống nhất (ví dụ 402/403 kèm mã lý do); cảnh báo khi gần ngưỡng; đo dung lượng theo tenant.
- **Kiểm tra task:** mỗi giới hạn có ca: dưới ngưỡng, đúng ngưỡng, vượt ngưỡng; hạ gói mà đang vượt giới hạn thì xử lý theo quy tắc (không xoá dữ liệu, chặn tạo mới); hai yêu cầu đồng thời ở sát ngưỡng không vượt được.
- **Kiểm tra chéo:** **chạy lại `all` các test Phase 2 đến 4** để chắc không làm hỏng luồng cũ (tenant test mặc định phải ở gói đủ lớn); mỗi điểm chặn đối chiếu với danh sách module; thông báo lỗi hiển thị đúng ở UI cũ.
- **Xong khi:** bảng giới hạn x module x ca test đầy đủ, không có ô trống.

### P5-04 · Feature flag — `Chưa làm`
- **Phụ thuộc:** P5-01.
- **Việc làm:** cờ tính năng theo gói và theo tenant (ghi đè bởi super-admin); API `GET /features`; kiểm cờ ở backend và ẩn ở frontend; ghi log thay đổi cờ.
- **Kiểm tra task:** cờ theo gói; ghi đè theo tenant; cờ tắt thì endpoint trả lỗi rõ ràng (không chỉ ẩn nút); cache cờ tenant-aware và vô hiệu đúng khi đổi.
- **Kiểm tra chéo:** `tenant` (cache), `rbac` (cờ và quyền độc lập); mọi tính năng đang có trong Phase 2 đến 4 có cờ mặc định bật.
- **Xong khi:** đổi gói làm cờ đổi ngay trên UI sau tải lại.

### P5-05 · Tích hợp cổng thanh toán và webhook — `Chưa làm`
- **Phụ thuộc:** P5-02.
- **Việc làm:** tích hợp một cổng thanh toán (chọn cổng ở đầu task, tạo tài khoản sandbox); tạo phiên thanh toán; nhận webhook có xác thực chữ ký; xử lý **idempotent**; đối soát; khoá và bí mật qua biến môi trường.
- **Kiểm tra task:** thanh toán thành công/thất bại/huỷ bằng sandbox; webhook sai chữ ký bị từ chối; webhook lặp lại hoặc đến sai thứ tự không cộng tiền hai lần; webhook không có tenant hợp lệ bị bỏ qua có log.
- **Kiểm tra chéo:** `tenant` (webhook không có tenant context nên tự resolve tenant từ dữ liệu giao dịch và set context an toàn); subscription (P5-02) đổi trạng thái đúng; không lưu dữ liệu thẻ.
- **Xong khi:** bộ test webhook xanh với payload ghi từ sandbox thật.

### P5-06 · Hoá đơn — `Chưa làm`
- **Phụ thuộc:** P5-05.
- **Việc làm:** bảng hoá đơn và dòng hoá đơn, đánh số liên tục không nhảy, sinh PDF, gửi email, lịch sử thanh toán, tiền tệ và làm tròn, thuế.
- **Kiểm tra task:** tổng tiền đúng (test thuộc tính: tổng dòng = tổng hoá đơn), số hoá đơn không trùng dưới tải song song, PDF mở được và đúng nội dung, hoá đơn không sửa sau khi phát hành.
- **Kiểm tra chéo:** khớp giao dịch thanh toán (P5-05); `rls`; `scope` (chỉ Owner/Admin xem).
- **Xong khi:** đối soát hoá đơn với giao dịch không lệch đồng nào.

### P5-07 · Console super-admin (tenant, gói, impersonation) — `Chưa làm`
- **Phụ thuộc:** P5-02, P5-06.
- **Việc làm:** API quản trị: danh sách tenant, xem/đổi gói, tạm khoá/mở, gia hạn thủ công, ghi đè cờ; **impersonation** (đóng vai user của tenant) có thời hạn, hiển thị rõ đang đóng vai, ghi audit đầy đủ; MFA cho super-admin.
- **Kiểm tra task:** mọi thao tác đều có audit; impersonation hết hạn tự thoát và không dùng được thao tác nhạy cảm (đổi mật khẩu, xoá tenant); user thường không thấy route super-admin (404/403); MFA bắt buộc.
- **Kiểm tra chéo:** `tenant` (kết nối admin không dùng được trong route tenant, và ngược lại); audit log bất biến (P1-12); `auth`.
- **Xong khi:** kịch bản tấn công leo quyền thất bại trong test.

### P5-08 · Giao diện gói và thanh toán của tenant — `Chưa làm`
- **Phụ thuộc:** P5-02, P5-03, P5-06.
- **Việc làm:** trang gói hiện tại và mức sử dụng so với giới hạn, nâng/hạ gói, thanh toán, lịch sử hoá đơn, tải PDF, cảnh báo gần ngưỡng/vượt ngưỡng ở nơi liên quan (mời thành viên, tạo project, upload).
- **Kiểm tra task:** ảnh đủ trạng thái (dùng thử, gần ngưỡng, vượt ngưỡng, quá hạn, thanh toán lỗi, hoá đơn dài) ở 4 khung; E2E nâng gói bằng sandbox; thông báo vượt giới hạn hiển thị đúng ở các màn Phase 2 đến 3.
- **Kiểm tra chéo:** số liệu trên UI khớp API; các màn cũ (mời, project, upload) hiển thị lỗi giới hạn đúng, không vỡ bố cục.
- **Xong khi:** `docs/evidence/P5-08/`.

### P5-09 · Giao diện console super-admin — `Chưa làm`
- **Phụ thuộc:** P5-07.
- **Việc làm:** danh sách tenant (lọc, tìm kiếm), chi tiết tenant, đổi gói/khoá, quản lý cờ, nhật ký audit, thanh báo "đang đóng vai" rõ ràng khi impersonation, đăng nhập MFA.
- **Kiểm tra task:** ảnh đủ trạng thái (nhiều tenant, đang đóng vai, hết hạn đóng vai, 403) ở 4 khung; E2E đóng vai rồi thoát; thanh báo luôn hiển thị trên mọi trang khi đóng vai.
- **Kiểm tra chéo:** khớp API P5-07; giao diện tenant thường không có đường vào console.
- **Xong khi:** `docs/evidence/P5-09/`.

### P5-10 · Gate Phase 5 — `Chưa làm`
- **Phụ thuộc:** tất cả task Phase 5.
- **Việc làm:** chạy `all` (Phase 1 đến 4); Infection phần billing và enforce; kịch bản bảo mật (giả mạo webhook, lách giới hạn bằng yêu cầu song song, leo quyền qua impersonation, xem hoá đơn tenant khác); thử trọn vòng đời gói bằng đồng hồ giả (dùng thử đến hết hạn đến gia hạn); k6; cập nhật tài liệu.
- **Kiểm tra task:** không hồi quy; bảng giới hạn x module vẫn đầy đủ khi có module mới.
- **Kiểm tra chéo:** dựng từ máy sạch.
- **Xong khi:** báo cáo `docs/evidence/P5-10/`; tag `v0.5.0` (khi bạn cho phép).
