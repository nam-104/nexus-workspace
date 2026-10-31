# Phase 4 - Attendance (10 task)

Mục tiêu: ca làm việc, chấm công, nghỉ phép, luồng phê duyệt nhiều cấp, báo cáo chấm công. Điều kiện bắt đầu: đã qua Gate Phase 3. Quy tắc chung: [00-nguyen-tac-va-kiem-thu.md](00-nguyen-tac-va-kiem-thu.md).

## Tiến độ

| Task | Tên | Phụ thuộc | Trạng thái | Bằng chứng |
| :-: | :--- | :--- | :-: | :--- |
| P4-01 | Ca làm, lịch làm, ngày lễ | Gate P3 | Chưa làm | |
| P4-02 | Chấm công vào/ra | P4-01 | Chưa làm | |
| P4-03 | Bản ghi chấm công và điều chỉnh | P4-02 | Chưa làm | |
| P4-04 | Loại phép và số dư phép | P4-01 | Chưa làm | |
| P4-05 | Đơn nghỉ phép | P4-04 | Chưa làm | |
| P4-06 | Engine phê duyệt nhiều cấp | P4-03, P4-05 | Chưa làm | |
| P4-07 | Báo cáo chấm công | P4-03, P4-05 | Chưa làm | |
| P4-08 | Giao diện chấm công | P4-02, P4-03 | Chưa làm | |
| P4-09 | Giao diện nghỉ phép và phê duyệt | P4-05, P4-06, P4-07 | Chưa làm | |
| P4-10 | Gate Phase 4 | tất cả | Chưa làm | |

---

### P4-01 · Ca làm, lịch làm, ngày lễ — `Chưa làm`
- **Phụ thuộc:** Gate Phase 3.
- **Việc làm:** bảng ca (giờ vào/ra, nghỉ giữa ca, ca qua đêm), lịch làm theo nhân viên/phòng ban, ngày lễ theo tenant, múi giờ theo tenant; permission `shift.*`.
- **Kiểm tra task:** ca qua đêm tính đúng; chuyển múi giờ và giờ mùa hè (nếu có) không lệch ngày; lịch chồng lấp bị từ chối; ngày lễ ảnh hưởng đúng ngày làm.
- **Kiểm tra chéo:** danh sách bắt buộc mục 6; `scope` theo `DEPARTMENT`; dữ liệu nhân viên từ Phase 2.
- **Xong khi:** test thời gian dùng đồng hồ giả (frozen time) cho mọi ca biên.

### P4-02 · Chấm công vào/ra — `Chưa làm`
- **Phụ thuộc:** P4-01.
- **Việc làm:** API chấm công vào/ra (web, mobile), kiểm tra hợp lệ (đã vào chưa ra, chấm trùng), tuỳ chọn giới hạn IP/vị trí, ghi nguồn chấm công; mất mạng chấm sau (ghi giờ phát sinh, đánh dấu).
- **Kiểm tra task:** chấm vào/ra đúng; chấm trùng và ra không có vào bị từ chối; hai yêu cầu đồng thời không tạo hai bản ghi; giờ do server quyết định, không tin giờ từ client trừ chế độ chấm bù có đánh dấu.
- **Kiểm tra chéo:** `auth` (mobile Bearer), `tenant`; nhân viên chỉ chấm cho chính mình (`OWN`) và phải có liên kết User - Employee (P2-06).
- **Xong khi:** test đồng thời không flaky.

### P4-03 · Bản ghi chấm công và điều chỉnh — `Chưa làm`
- **Phụ thuộc:** P4-02.
- **Việc làm:** tổng hợp công theo ngày (đi muộn, về sớm, thiếu, làm thêm); yêu cầu điều chỉnh có lý do; giữ lịch sử điều chỉnh (không ghi đè gốc); khoá kỳ công.
- **Kiểm tra task:** quy tắc tính công trên bộ dữ liệu mẫu có kết quả tính tay; điều chỉnh sau khi khoá kỳ bị từ chối; lịch sử đủ; làm thêm vào ngày lễ tính đúng loại.
- **Kiểm tra chéo:** khớp ca và ngày lễ (P4-01); `scope`; Phase 6 (lương) sẽ dựa trên dữ liệu này nên cố định định dạng và ghi vào tài liệu.
- **Xong khi:** bảng ca biên x kết quả mong đợi xanh toàn bộ.

### P4-04 · Loại phép và số dư phép — `Chưa làm`
- **Phụ thuộc:** P4-01.
- **Việc làm:** loại phép (có lương, không lương, ốm...), quy tắc cấp phép (theo năm, theo thâm niên, cộng dồn), số dư và sổ cái biến động số dư; chốt cuối năm.
- **Kiểm tra task:** cấp phép theo quy tắc; số dư luôn bằng tổng sổ cái; chuyển/hết hạn phép cuối năm; làm tròn theo quy tắc.
- **Kiểm tra chéo:** `db` (ràng buộc không âm nếu cấu hình không cho phép); nhân viên nghỉ việc (P2-07) thì xử lý số dư theo quy tắc rõ.
- **Xong khi:** test bất biến "số dư = tổng sổ cái" xanh, kể cả test thuộc tính.

### P4-05 · Đơn nghỉ phép — `Chưa làm`
- **Phụ thuộc:** P4-04.
- **Việc làm:** tạo/sửa/huỷ đơn, tính số ngày thực tế (bỏ ngày nghỉ, ngày lễ), kiểm tra số dư, kiểm tra trùng đơn, đính kèm; trạng thái đơn.
- **Kiểm tra task:** đơn vắt qua cuối tuần/ngày lễ; nửa ngày; thiếu số dư; trùng đơn; huỷ đơn đã duyệt hoàn lại số dư.
- **Kiểm tra chéo:** `scope` `OWN`; sổ cái (P4-04) ghi đúng khi đơn đổi trạng thái; file đính kèm theo tenant (P3-08).
- **Xong khi:** thẻ `db`, `rls`, `scope` xanh.

### P4-06 · Engine phê duyệt nhiều cấp — `Chưa làm`
- **Phụ thuộc:** P4-03, P4-05.
- **Việc làm:** quy trình phê duyệt cấu hình được (trực tiếp quản lý, trưởng phòng, HR), duyệt/từ chối/chuyển tiếp, uỷ quyền khi vắng, nhắc hạn, dùng chung cho đơn nghỉ và điều chỉnh công (và các loại khác về sau). **Bước đầu tiên của task là thiết kế schema generic** (`approval_flows`, `approval_steps`, `approval_requests` tham chiếu đối tượng cần duyệt bằng `approvable_type`/`approvable_id`, `approval_actions`), đủ tiêu chí mục 6 của tài liệu nguyên tắc, rồi mới cài đặt. P4-03 và P4-05 chỉ giữ trạng thái đơn ở mức chờ/đã duyệt/bị từ chối và gọi engine qua một interface trong `Shared\Contracts` (không tự cài luồng duyệt riêng), để khi P4-06 xong chỉ cần nối vào, không phải gỡ logic cũ.
- **Kiểm tra task:** đi đủ các cấp; từ chối giữa chừng; uỷ quyền; không tự duyệt đơn của mình; người duyệt phải thuộc phạm vi hợp lệ; hai người duyệt đồng thời cùng một đơn chỉ một người thành công.
- **Kiểm tra chéo:** `rbac` và `scope` (người duyệt thấy đúng đơn cần duyệt); thông báo (P3-10); activity/audit ghi mọi quyết định.
- **Xong khi:** Infection cho engine ≥ 70%.

### P4-07 · Báo cáo chấm công — `Chưa làm`
- **Phụ thuộc:** P4-03, P4-05.
- **Việc làm:** báo cáo theo nhân viên/phòng ban/kỳ (đi muộn, vắng, làm thêm, nghỉ phép), xuất Excel/CSV, áp scope.
- **Kiểm tra task:** số liệu khớp tính tay trên bộ dữ liệu mẫu; chỉ thấy dữ liệu trong scope; báo cáo lớn chạy nền; EXPLAIN có dùng index.
- **Kiểm tra chéo:** khớp dữ liệu P4-03 và P4-05; chống CSV injection (như P2-08); hiệu năng với 1.000 nhân viên x 12 tháng.
- **Xong khi:** số liệu báo cáo bằng tổng chi tiết (test đối soát).

### P4-08 · Giao diện chấm công — `Chưa làm`
- **Phụ thuộc:** P4-02, P4-03.
- **Việc làm:** nút chấm vào/ra nổi bật, trạng thái hôm nay, lịch tháng, yêu cầu điều chỉnh, danh sách chấm công của team (theo scope).
- **Kiểm tra task:** ảnh đủ trạng thái (chưa vào, đã vào, đã ra, lỗi, quá khứ, muộn) ở 4 khung; E2E chấm vào/ra và điều chỉnh (đồng hồ giả); mobile 375px dùng một tay được; axe.
- **Kiểm tra chéo:** hiển thị khớp bản ghi API; múi giờ hiển thị đúng với tenant.
- **Xong khi:** `docs/evidence/P4-08/`.

### P4-09 · Giao diện nghỉ phép và phê duyệt — `Chưa làm`
- **Phụ thuộc:** P4-05, P4-06, P4-07.
- **Việc làm:** tạo đơn nghỉ, số dư phép, hộp phê duyệt (duyệt/từ chối/chuyển tiếp hàng loạt), báo cáo và xuất file.
- **Kiểm tra task:** ảnh đủ trạng thái (nhiều đơn chờ, rỗng, thiếu số dư, đã duyệt/từ chối) ở 4 khung; E2E từ tạo đơn đến duyệt ở hai tài khoản; người không có quyền không thấy hộp duyệt.
- **Kiểm tra chéo:** trạng thái đơn và số dư trên UI khớp API sau mỗi thao tác; thông báo (P3-10) hiện đúng.
- **Xong khi:** `docs/evidence/P4-09/`.

### P4-10 · Gate Phase 4 — `Chưa làm`
- **Phụ thuộc:** tất cả task Phase 4.
- **Việc làm:** chạy `all` (gồm Phase 1 đến 3); Infection phần mới; kiểm mục 6; kịch bản bảo mật (chấm công hộ người khác, tự duyệt, sửa đơn đã khoá); test thời gian biên (cuối năm, giờ mùa hè, ca đêm); k6; cập nhật tài liệu và bảng tiến độ.
- **Kiểm tra task:** không hồi quy các phase trước; số liệu báo cáo đối soát được.
- **Kiểm tra chéo:** dựng từ máy sạch.
- **Xong khi:** báo cáo `docs/evidence/P4-10/`; tag `v0.4.0` (khi bạn cho phép).
