# Phase 7 - Triển khai và vận hành (10 task)

Mục tiêu: đưa hệ thống lên môi trường thật an toàn, quan sát được, khôi phục được, chịu tải được. Điều kiện bắt đầu: đã qua Gate Phase 6. Một số task nền (P7-01, P7-02) nên bắt đầu sớm hơn nếu cần môi trường thử cho các phase trước; khi đó ghi rõ trong bảng tiến độ. Quy tắc chung: [00-nguyen-tac-va-kiem-thu.md](00-nguyen-tac-va-kiem-thu.md).

## Tiến độ

| Task | Tên | Phụ thuộc | Trạng thái | Bằng chứng |
| :-: | :--- | :--- | :-: | :--- |
| P7-01 | Đóng gói container và hạ tầng dạng mã (**bản tối thiểu làm sớm: xong trước P3-15**; phần còn lại hoàn thiện ở Phase 7) | Gate P2 (bản tối thiểu) | Chưa làm | |
| P7-02 | CI/CD và các môi trường (**bản tối thiểu làm sớm: xong trước P3-15**) | P7-01 | Chưa làm | |
| P7-03 | Giám sát, log, cảnh báo | P7-02 | Chưa làm | |
| P7-04 | Tối ưu hiệu năng và cache | P7-02 | Chưa làm | |
| P7-05 | Sao lưu, khôi phục, diễn tập thảm hoạ | P7-02 | Chưa làm | |
| P7-06 | Gia cố bảo mật | P7-02 | Chưa làm | |
| P7-07 | Kiểm thử tải và độ bền | P7-03, P7-04 | Chưa làm | |
| P7-08 | Vòng đời dữ liệu tenant (xuất, xoá) | P7-05 | Chưa làm | |
| P7-09 | Tài liệu vận hành và phát hành | P7-03, P7-05, P7-06, P7-08 | Chưa làm | |
| P7-10 | Gate Phase 7 (phát hành) | tất cả | Chưa làm | |

---

### P7-01 · Đóng gói container và hạ tầng dạng mã — `Chưa làm`
- **Phụ thuộc:** Gate Phase 6.
- **Việc làm:** Dockerfile cho backend (php-fpm/Octane), worker queue, scheduler, realtime, frontend (tĩnh qua CDN/nginx); cấu hình PgBouncer, Redis, PostgreSQL có provisioning role (P1-02); hạ tầng dạng mã (IaC) cho môi trường thử và thật; quản lý bí mật.
- **Kiểm tra task:** dựng cả hệ thống từ trắng bằng một quy trình; image build lặp lại ra kết quả giống nhau; không có bí mật trong image/repo; healthcheck từng thành phần; ứng dụng chạy bằng role `nexus_app` (không phải owner) trên môi trường mới.
- **Kiểm tra chéo:** chạy bộ `smoke`, `rls`, `tenant` **trên môi trường vừa dựng** (không chỉ trên máy dev); Octane/worker sống lâu không rò tenant (P1-05, P1-06).
- **Xong khi:** môi trường thử chạy được toàn bộ luồng chính.

### P7-02 · CI/CD và các môi trường — `Chưa làm`
- **Phụ thuộc:** P7-01.
- **Việc làm:** pipeline build, test (`all`), quét bảo mật phụ thuộc, triển khai tự động lên thử, duyệt tay lên thật; chiến lược migration an toàn (không khoá bảng lâu, tương thích ngược, có kế hoạch quay lại); môi trường dev/thử/thật tách biệt dữ liệu.
- **Kiểm tra task:** pipeline chạy từ commit đến triển khai thử; migration chạy trên bản sao dữ liệu lớn trong thời gian cho phép; triển khai lại và quay lại bản trước thành công; thất bại giữa chừng không để hệ thống nửa vời.
- **Kiểm tra chéo:** migration mới của mọi phase vẫn chạy trên dữ liệu thật mô phỏng; smoke sau triển khai tự động.
- **Xong khi:** một lần triển khai và một lần quay lại có ghi lại bằng chứng.

### P7-03 · Giám sát, log, cảnh báo — `Chưa làm`
- **Phụ thuộc:** P7-02.
- **Việc làm:** log có cấu trúc kèm `tenant_id` và `request_id` (không ghi dữ liệu nhạy cảm); số đo (độ trễ, lỗi, hàng đợi, kết nối DB, dung lượng); theo dõi lỗi; tracing; cảnh báo có ngưỡng và người nhận; trang trạng thái.
- **Kiểm tra task:** gây lỗi có chủ đích (DB chậm, queue đầy, 500 hàng loạt) và xác nhận cảnh báo bắn đúng, đúng người; log không chứa mật khẩu, token, lương, số CCCD (test quét log); truy vết một request xuyên suốt các thành phần.
- **Kiểm tra chéo:** mọi module trước đều xuất log chuẩn và có `tenant_id`; không có dữ liệu nhạy cảm của Phase 6 trong log.
- **Xong khi:** bảng sự cố giả lập x cảnh báo nhận được đầy đủ.

### P7-04 · Tối ưu hiệu năng và cache — `Chưa làm`
- **Phụ thuộc:** P7-02.
- **Việc làm:** đo và tối ưu truy vấn chậm (`EXPLAIN`, `pg_stat_statements`), index còn thiếu, cache nhiều lớp có tiền tố tenant, tối ưu các truy vấn có RLS và scope, hàng đợi và worker, nén/CDN cho frontend, tối ưu bundle.
- **Kiểm tra task:** trước/sau tối ưu có số đo cụ thể (không tối ưu theo cảm tính); không còn N+1 trên các endpoint chính; cache vô hiệu đúng, không trả dữ liệu cũ hay lẫn tenant; điểm hiệu năng frontend đạt ngưỡng đã đặt.
- **Kiểm tra chéo:** chạy lại `tenant`, `rls`, `scope` sau mọi thay đổi cache và index; kết quả API không đổi (so sánh trước/sau).
- **Xong khi:** báo cáo số đo trước/sau.

### P7-05 · Sao lưu, khôi phục, diễn tập thảm hoạ — `Chưa làm`
- **Phụ thuộc:** P7-02.
- **Việc làm:** sao lưu tự động (full và liên tục/PITR), mã hoá bản sao lưu, lưu ở vùng khác, khôi phục theo tenant và toàn hệ thống, định nghĩa RPO/RTO, diễn tập thảm hoạ.
- **Kiểm tra task:** khôi phục thật từ bản sao lưu sang môi trường trống và chạy `smoke`; khôi phục về thời điểm cụ thể (PITR); đo RTO/RPO thực tế và so với mục tiêu; dữ liệu mã hoá (Phase 2, 6) đọc được sau khôi phục với khoá đúng; bản sao lưu không đọc được nếu không có khoá.
- **Kiểm tra chéo:** role, RLS, hàm `list_user_tenants` sau khôi phục vẫn đúng (chạy `rls`); khôi phục không đưa lại dữ liệu đã bị xoá theo yêu cầu (P7-08).
- **Xong khi:** một buổi diễn tập có biên bản và số đo.

### P7-06 · Gia cố bảo mật — `Chưa làm`
- **Phụ thuộc:** P7-02.
- **Việc làm:** header bảo mật (CSP, HSTS...), TLS, CORS chặt, quản lý bí mật và xoay khoá, quét phụ thuộc và image, giới hạn tần suất toàn cục, WAF nếu có, rà soát quyền hạ tầng, kiểm thử xâm nhập (nội bộ theo checklist, hoặc bên ngoài nếu có).
- **Kiểm tra task:** quét tự động (phụ thuộc, image, header) không còn mức cao/nghiêm trọng; checklist OWASP ASVS/Top 10 áp cho API và SPA, mỗi mục có bằng chứng; thử xoay khoá và bí mật mà hệ thống vẫn chạy; kịch bản tấn công tenant (spoofing, IDOR, SQLi, XSS, CSRF, SSRF qua upload/webhook) đều thất bại.
- **Kiểm tra chéo:** chạy lại `auth`, `tenant`, `rls`, `rbac`; CSP không làm vỡ giao diện (chạy `e2e` và `visual`); CORS không làm hỏng Sanctum SPA (P1-07).
- **Xong khi:** báo cáo bảo mật với các phát hiện và trạng thái xử lý.

### P7-07 · Kiểm thử tải và độ bền — `Chưa làm`
- **Phụ thuộc:** P7-03, P7-04.
- **Việc làm:** kịch bản k6 mô phỏng nhiều tenant, nhiều người dùng đồng thời (đăng nhập, danh sách, Kanban, chấm công đầu giờ, chạy bảng lương, realtime); kiểm thử độ bền kéo dài (soak), đột biến tải (spike), một tenant "ồn ào" ảnh hưởng tenant khác (noisy neighbor).
- **Kiểm tra task:** đạt ngưỡng độ trễ và tỉ lệ lỗi đã đặt; không rò hay lẫn dữ liệu tenant dưới tải (kiểm tra tính nhất quán sau thử nghiệm); không rò kết nối/bộ nhớ trong soak; một tenant tải nặng không làm tenant khác vượt ngưỡng; hệ thống phục hồi sau spike.
- **Kiểm tra chéo:** cảnh báo (P7-03) bắn đúng khi vượt ngưỡng; giới hạn tần suất và giới hạn gói (P5-03) hoạt động đúng dưới tải.
- **Xong khi:** báo cáo tải kèm biểu đồ và kết luận công suất.

### P7-08 · Vòng đời dữ liệu tenant (xuất, xoá) — `Chưa làm`
- **Phụ thuộc:** P7-05.
- **Việc làm:** xuất toàn bộ dữ liệu của một tenant (định dạng mở), xoá tenant (xoá mềm có thời gian chờ rồi xoá vĩnh viễn: DB, file, cache, bản sao lưu theo chính sách), xoá theo yêu cầu cá nhân (người dùng/ứng viên), chính sách lưu giữ.
- **Kiểm tra task:** xuất đủ dữ liệu mọi module và không chứa dữ liệu tenant khác; xoá vĩnh viễn không còn dấu vết ở bảng, file, cache, tìm kiếm; không ảnh hưởng tenant khác; khôi phục trong thời gian chờ hoạt động; mọi bước có audit.
- **Kiểm tra chéo:** quét toàn bộ bảng có `tenant_id` (danh sách lấy từ catalog, không hard-code) để chắc không bỏ sót bảng nào, kể cả bảng thêm ở các phase sau; sao lưu (P7-05) tôn trọng yêu cầu xoá.
- **Xong khi:** test "không còn dòng nào mang `tenant_id` đã xoá" xanh.

### P7-09 · Tài liệu vận hành và phát hành — `Chưa làm`
- **Phụ thuộc:** P7-03, P7-05, P7-06, P7-08.
- **Việc làm:** runbook (triển khai, quay lại, sự cố thường gặp, khôi phục, xoay khoá, thêm tenant, xử lý tenant bị khoá); tài liệu kiến trúc và API bản cuối; hướng dẫn người dùng; changelog; quy trình phát hành và hỗ trợ.
- **Kiểm tra task:** một người chưa từng làm dự án (hoặc mình đóng vai người mới) làm theo runbook thành công các thao tác chính; mọi liên kết và lệnh trong tài liệu chạy được; tài liệu khớp code (đối chiếu OpenAPI, schema).
- **Kiểm tra chéo:** đối chiếu `docs/architecture/` và `docs/database/` với trạng thái thật của hệ thống sau 7 phase.
- **Xong khi:** runbook được diễn tập một lần có biên bản.

### P7-10 · Gate Phase 7 (phát hành) — `Chưa làm`
- **Phụ thuộc:** tất cả task Phase 7.
- **Việc làm:** chạy `all` toàn dự án trên môi trường thử giống môi trường thật; chạy lại toàn bộ kịch bản bảo mật và tải; kiểm thử chấp nhận với bạn; checklist phát hành (backup mới nhất, cảnh báo bật, kế hoạch quay lại, người trực); phát hành có kiểm soát (ví dụ một nhóm tenant nhỏ trước).
- **Kiểm tra task:** không hồi quy ở bất kỳ phase nào; mọi bảng, endpoint, màn hình, tác vụ nền của cả dự án đạt danh sách mục 6.
- **Kiểm tra chéo:** dựng từ trắng và chạy lại toàn bộ.
- **Xong khi:** báo cáo `docs/evidence/P7-10/`; tag `v1.0.0` (khi bạn cho phép).
