# Phase 6 - Payroll, Recruitment, Analytics (10 task)

Mục tiêu: bảng lương, tuyển dụng, phân tích. Điều kiện bắt đầu: đã qua Gate Phase 5. Phase này dùng dữ liệu của Employee (Phase 2) và Attendance (Phase 4), có dữ liệu nhạy cảm nhất hệ thống. Quy tắc chung: [00-nguyen-tac-va-kiem-thu.md](00-nguyen-tac-va-kiem-thu.md).

## Tiến độ

| Task | Tên | Phụ thuộc | Trạng thái | Bằng chứng |
| :-: | :--- | :--- | :-: | :--- |
| P6-01 | Cơ cấu lương và dữ liệu lương mã hoá | Gate P5 | Chưa làm | |
| P6-02 | Kỳ lương và engine tính lương | P6-01 | Chưa làm | |
| P6-03 | Phiếu lương và xuất file | P6-02 | Chưa làm | |
| P6-04 | Tuyển dụng (tin, ứng viên, quy trình) | Gate P5 | Chưa làm | |
| P6-05 | Mô hình dữ liệu tổng hợp cho phân tích | Gate P5 | Chưa làm | |
| P6-06 | API dashboard phân tích | P6-05 | Chưa làm | |
| P6-07 | Giao diện lương | P6-02, P6-03 | Chưa làm | |
| P6-08 | Giao diện tuyển dụng | P6-04 | Chưa làm | |
| P6-09 | Giao diện phân tích | P6-06 | Chưa làm | |
| P6-10 | Gate Phase 6 | tất cả | Chưa làm | |

P6-01, P6-04 và P6-05 độc lập nhau, có thể làm song song.

---

### P6-01 · Cơ cấu lương và dữ liệu lương mã hoá — `Chưa làm`
- **Phụ thuộc:** Gate Phase 5.
- **Việc làm:** bảng cơ cấu lương (lương cơ bản, phụ cấp, khấu trừ, bảo hiểm, thuế) theo nhân viên và hiệu lực theo thời gian; cột tiền mã hoá; quyền xem/sửa riêng (`employee.salary.view`, `employee.salary.update`, cùng quy ước với Phase 1 và 2); dùng cast mã hoá và phiên bản khoá đã có ở `Shared/Security/Encryption`; lịch sử thay đổi lương; mọi truy cập đọc ghi vào audit.
- **Kiểm tra task:** dữ liệu lưu dạng mã hoá (đọc thẳng DB không thấy số); chỉ role có quyền thấy; thay đổi lương có hiệu lực theo ngày và giữ lịch sử; đọc lương của người khác ngoài scope bị từ chối và có log.
- **Kiểm tra chéo:** `scope`, `rbac`, `rls`; xoay khoá mã hoá (key rotation) không làm mất dữ liệu cũ; sao lưu và khôi phục dữ liệu mã hoá hoạt động.
- **Xong khi:** Infection cho phần phân quyền lương ≥ 70%.

### P6-02 · Kỳ lương và engine tính lương — `Chưa làm`
- **Phụ thuộc:** P6-01.
- **Việc làm:** kỳ lương (mở, tính, duyệt, chi trả, đóng); engine tính từ công thực tế (Phase 4), phép, làm thêm, phụ cấp, khấu trừ, bảo hiểm, thuế; công thức cấu hình được; chạy nền; tính lại và khoá kỳ.
- **Kiểm tra task:** bộ dữ liệu mẫu có **kết quả tính tay đối chiếu từng đồng**; ca biên (vào giữa tháng, nghỉ không lương, nghỉ việc giữa kỳ, làm thêm ngày lễ, làm tròn); tính lại cho kết quả giống nhau (idempotent); kỳ đã khoá không sửa được; test thuộc tính (tổng thực lĩnh = thu nhập - khấu trừ).
- **Kiểm tra chéo:** dữ liệu công từ P4-03 đổi thì kỳ chưa khoá phản ánh đúng, kỳ đã khoá không đổi; nhân viên offboarding (P2-07) tính đúng; hiệu năng với 1.000 nhân viên; `tenant` (job).
- **Xong khi:** đối chiếu tính tay khớp 100% trên bộ dữ liệu mẫu.

### P6-03 · Phiếu lương và xuất file — `Chưa làm`
- **Phụ thuộc:** P6-02.
- **Việc làm:** phiếu lương từng người (xem, tải PDF, gửi mail bảo mật), bảng lương tổng hợp, xuất Excel, xác nhận đã nhận.
- **Kiểm tra task:** nhân viên chỉ xem phiếu của mình; PDF đúng nội dung và định dạng tiền; file Excel không chứa công thức độc hại; liên kết tải có hạn; mail không chứa số liệu thô nếu cấu hình bảo mật.
- **Kiểm tra chéo:** số trên phiếu = số trong engine (P6-02); `scope` `OWN`; audit ghi mọi lần xem/tải.
- **Xong khi:** đối soát tổng phiếu = bảng lương tổng hợp.

### P6-04 · Tuyển dụng (tin, ứng viên, quy trình) — `Chưa làm`
- **Phụ thuộc:** Gate Phase 5.
- **Việc làm:** tin tuyển dụng, ứng viên (CV đính kèm), quy trình theo giai đoạn (kéo thả), lịch phỏng vấn, đánh giá, chuyển ứng viên đạt thành hồ sơ nhân viên (liên kết P2-03); trang ứng tuyển công khai có chống spam.
- **Kiểm tra task:** CRUD; chuyển giai đoạn; trang công khai không lộ dữ liệu nội bộ và không thể ghi sang tenant khác; chống spam/giới hạn tần suất; CV theo tenant (P3-08); chuyển thành nhân viên tạo hồ sơ đúng và không trùng mã.
- **Kiểm tra chéo:** `rls` và `tenant` cho endpoint công khai (không có user đăng nhập nên tenant lấy từ tin tuyển dụng, kiểm tra không thể giả); giới hạn gói (P5-03) áp cho số tin/ứng viên; dữ liệu cá nhân ứng viên có thể xoá theo yêu cầu.
- **Xong khi:** kịch bản từ ứng tuyển công khai đến nhân viên chính thức chạy end-to-end.

### P6-05 · Mô hình dữ liệu tổng hợp cho phân tích — `Chưa làm`
- **Phụ thuộc:** Gate Phase 5.
- **Việc làm:** bảng/view tổng hợp theo ngày và theo tenant (nhân sự, chấm công, tiến độ công việc, tuyển dụng); lịch cập nhật nền; kế hoạch làm mới và truy vấn dạng chỉ-đọc; RLS áp cho mọi bảng tổng hợp.
- **Kiểm tra task:** số liệu tổng hợp = tính trực tiếp từ bảng gốc (test đối soát trên dữ liệu mẫu); cập nhật tăng dần chạy lại không nhân đôi số; tenant A không thấy số của B.
- **Kiểm tra chéo:** mọi bảng tổng hợp đạt danh sách mục 6; dữ liệu nguồn đổi (sửa/xoá mềm) thì tổng hợp đổi đúng.
- **Xong khi:** thẻ `rls` và `tenant` bao phủ bảng tổng hợp.

### P6-06 · API dashboard phân tích — `Chưa làm`
- **Phụ thuộc:** P6-05.
- **Việc làm:** API chỉ số (headcount, tỉ lệ nghỉ việc, tỉ lệ đi muộn, tiến độ project, phễu tuyển dụng), lọc theo thời gian/phòng ban, áp scope, cache có tiền tố tenant, xuất báo cáo.
- **Kiểm tra task:** số liệu đối soát với dữ liệu gốc; lọc theo `DEPARTMENT` chỉ ra số của phòng đó và con cháu; người không có quyền không thấy chỉ số nhạy cảm (lương, nghỉ việc); cache vô hiệu đúng khi dữ liệu đổi.
- **Kiểm tra chéo:** `scope`, `rbac`, `tenant` (cache); hiệu năng truy vấn trên dữ liệu lớn (EXPLAIN, k6).
- **Xong khi:** thời gian phản hồi trong ngưỡng đã đặt trên dữ liệu 100.000 bản ghi.

### P6-07 · Giao diện lương — `Chưa làm`
- **Phụ thuộc:** P6-02, P6-03.
- **Việc làm:** cấu hình lương, kỳ lương và tiến trình tính, bảng lương tổng hợp, phiếu lương cá nhân, xuất file; che số tiền mặc định với màn hình nhạy cảm (bấm để hiện).
- **Kiểm tra task:** ảnh đủ trạng thái (đang tính, lỗi tính, kỳ đã khoá, không có quyền, số lớn) ở 4 khung; E2E từ mở kỳ đến duyệt và xem phiếu bằng hai tài khoản; số tiền định dạng đúng; che/hiện số.
- **Kiểm tra chéo:** số trên UI khớp API và PDF; không có dữ liệu lương lọt vào log, URL hay local storage.
- **Xong khi:** `docs/evidence/P6-07/`.

### P6-08 · Giao diện tuyển dụng — `Chưa làm`
- **Phụ thuộc:** P6-04.
- **Việc làm:** quản lý tin, bảng ứng viên theo giai đoạn (kéo thả), hồ sơ ứng viên, lịch phỏng vấn, trang ứng tuyển công khai.
- **Kiểm tra task:** ảnh đủ trạng thái (nhiều ứng viên, rỗng, lỗi upload CV, tin hết hạn) ở 4 khung; E2E ứng tuyển công khai đến duyệt đến chuyển nhân viên; kéo thả có ảnh từng bước; trang công khai chạy tốt trên mobile.
- **Kiểm tra chéo:** khớp API P6-04; tái dùng component Kanban (P3-12) không làm hỏng Kanban công việc.
- **Xong khi:** `docs/evidence/P6-08/`.

### P6-09 · Giao diện phân tích — `Chưa làm`
- **Phụ thuộc:** P6-06.
- **Việc làm:** dashboard biểu đồ và chỉ số (theo hướng dẫn trực quan hoá dữ liệu của dự án), bộ lọc thời gian/phòng ban, xuất báo cáo; chế độ sáng/tối nếu có.
- **Kiểm tra task:** ảnh đủ trạng thái (nhiều dữ liệu, rỗng, đang tải, lỗi, không đủ quyền) ở 4 khung; biểu đồ đọc được ở 375px; màu đủ tương phản và phân biệt được; số trên biểu đồ khớp API; axe.
- **Kiểm tra chéo:** thử bằng 3 role/scope và xác nhận biểu đồ khớp phạm vi quyền.
- **Xong khi:** `docs/evidence/P6-09/`.

### P6-10 · Gate Phase 6 — `Chưa làm`
- **Phụ thuộc:** tất cả task Phase 6.
- **Việc làm:** chạy `all` (Phase 1 đến 5); Infection phần lương và quyền; kiểm mục 6; kịch bản bảo mật (đọc lương người khác, IDOR phiếu lương, trang công khai ghi chéo tenant, rò dữ liệu qua dashboard); chạy bảng lương thử cho 1.000 nhân viên với đối chiếu; k6; cập nhật tài liệu.
- **Kiểm tra task:** không hồi quy; dữ liệu nhạy cảm không xuất hiện ở log, cache, cookie, URL.
- **Kiểm tra chéo:** dựng từ máy sạch; khôi phục từ sao lưu thử vẫn đọc được dữ liệu mã hoá.
- **Xong khi:** báo cáo `docs/evidence/P6-10/`; tag `v0.6.0` (khi bạn cho phép).
