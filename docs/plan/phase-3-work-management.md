# Phase 3 - Work Management, MVP (16 task)

Mục tiêu: workspace, project, task, Kanban, sprint, thảo luận, activity log, file đính kèm, realtime, thông báo; mở khoá scope `PARTICIPANT`. Đây là mốc MVP. Điều kiện bắt đầu: đã qua Gate Phase 2. Quy tắc chung: [00-nguyen-tac-va-kiem-thu.md](00-nguyen-tac-va-kiem-thu.md).

## Tiến độ

| Task | Tên | Phụ thuộc | Trạng thái | Bằng chứng |
| :-: | :--- | :--- | :-: | :--- |
| P3-01 | Workspace và thành viên (scope `PARTICIPANT`) | Gate P2 | Xong | [bằng chứng](../evidence/P3-01/index.md) (vào `main` 22/12/2026, CI run 50960315464 xanh) |
| P3-02 | Project | P3-01 | Xong | [bằng chứng](../evidence/P3-02/index.md) (vào `main` 22/12/2026, CI run 51021450538 xanh) |
| P3-03 | Task | P3-02 | Xong | [bằng chứng](../evidence/P3-03/index.md) (vào `main` 24/12/2026, CI run 51493710960 xanh, Infection MSI 96,23%) |
| P3-04 | API Kanban (cột, sắp xếp, di chuyển) | P3-03 | Xong | [bằng chứng](../evidence/P3-04/index.md) (vào `main` 24/12/2026, CI run 51509468989 xanh) |
| P3-05 | Sprint | P3-03 | Xong | [bằng chứng](../evidence/P3-05/index.md) |
| P3-06 | Thảo luận và bình luận | P3-03 | Xong | [bằng chứng](../evidence/P3-06/index.md) (vào `main` 25/12/2026, CI run 51708877448 xanh) |
| P3-07 | Activity log | P3-03, P3-06 | Xong | [bằng chứng](../evidence/P3-07/index.md) (vào `main` 25/12/2026, CI run 51727262888 xanh) |
| P3-08 | File đính kèm | P3-03 | Xong | [bằng chứng](../evidence/P3-08/index.md) (vào `main` 28/12/2026, CI run 52256065949 xanh) |
| P3-09 | Realtime (WebSocket) theo tenant | P3-04, P3-06 | Xong | [bằng chứng](../evidence/P3-09/index.md) (vào `main` 30/12/2026, CI run 52673034782 xanh) |
| P3-10 | Thông báo | P3-06, P3-09 | Xong | [bằng chứng](../evidence/P3-10/index.md) (vào `main` 30/12/2026, CI run 52701859451 xanh) |
| P3-11 | Giao diện workspace và project | P3-01, P3-02 | Xong | [bằng chứng](../evidence/P3-11/index.md) (vào `main` 30/12/2026, CI run 52723190723 xanh) |
| P3-12 | Giao diện danh sách công việc, Kanban và Sprint | P3-04, P3-05 | Xong | [bằng chứng](../evidence/P3-12/index.md) (vào `main` 31/12/2026, CI run 52924190224 xanh) |
| P3-16 | Nhập công việc từ Excel (làm ngay sau P3-12) | P3-12 | Chưa làm | |
| P3-13 | Giao diện chi tiết task, thảo luận, activity, file | P3-06, P3-07, P3-08 | Chưa làm | |
| P3-14 | Giao diện realtime và thông báo | P3-09, P3-10 | Chưa làm | |
| P3-15 | Gate Phase 3 (MVP) | tất cả | Chưa làm | |

---

### P3-01 · Workspace và thành viên (scope `PARTICIPANT`) — `Xong`
- **Phụ thuộc:** Gate Phase 2.
- **Việc làm:** bảng `workspaces` và `workspace_members` (composite FK tới `tenant_users`/`employees`); CRUD; vai trò trong workspace (owner/member/viewer); cài scope `PARTICIPANT` trong `DataScopeEvaluator`; permission `workspace.*`.
- **Kiểm tra task:** thêm/gỡ thành viên; scope `PARTICIPANT` chỉ thấy bản ghi trong workspace mình là thành viên; gỡ thành viên thì mất quyền ngay; không thêm thành viên không thuộc tenant.
- **Kiểm tra chéo:** `scope` bao phủ đủ 5 scope; hợp scope `PARTICIPANT` với `TEAM`/`DEPARTMENT`; test "chưa hỗ trợ `PARTICIPANT`" ở P1-11 cập nhật; `rls`, `tenant`.
- **Xong khi:** thẻ `scope` xanh cho đủ 5 scope.
- **Tình trạng (22/12/2026):** mọi bước làm xong, đạt trên máy local và CI `main` (run 50960315464 cho backend, Pest 2041; run 50952699050 cho các job frontend, Vitest 1435) xanh. Điểm lệch so với mô tả trên (user đã duyệt): thành viên nối tới `tenant_users` (cột `tenant_user_id`), không tới `employees`; quyền tên `project_workspace.*` vì `workspace.view/update` đã là quyền hồ sơ tenant; API ở `/api/v1/project-workspaces` vì `GET /api/v1/workspaces` đã liệt kê các tenant của người đăng nhập; bảng và module vẫn tên `workspaces` / `Project`. Chi tiết, giới hạn và bảng làm hỏng có chủ đích ở [bằng chứng](../evidence/P3-01/index.md).

### P3-02 · Project — `Xong`
- **Phụ thuộc:** P3-01.
- **Việc làm:** bảng `projects` (thuộc workspace), CRUD, trạng thái (lên kế hoạch, đang chạy, tạm dừng, hoàn thành, lưu trữ), thành viên project, mã project theo tenant; permission `project.*`.
- **Kiểm tra task:** CRUD, chuyển trạng thái hợp lệ/không hợp lệ, lưu trữ và khôi phục, mã trùng, scope `PARTICIPANT` theo project, phân trang.
- **Kiểm tra chéo:** danh sách bắt buộc mục 6; `scope`, `rbac`, `rls`; thành viên project phải là thành viên workspace (P3-01).
- **Xong khi:** thẻ `db`, `rls`, `scope` xanh.
- **Tình trạng (22/12/2026):** mọi bước làm xong, đạt trên máy local và CI `main` (run 51021450538: Pest 2197, Vitest 1435) xanh. Chốt với user: `PARTICIPANT` = project mình là thành viên cộng mọi project của workspace mình là `OWNER`; vai trò `MANAGER`/`MEMBER`/`VIEWER`, không chặn manager cuối; `project.create` là quyền dữ liệu (`OWNER`/`MEMBER` của workspace); trạng thái `PLANNED`→`ACTIVE`, `ACTIVE`↔`ON_HOLD`, `ACTIVE`↔`COMPLETED`, lưu trữ từ mọi trạng thái và khôi phục về trạng thái cũ, project lưu trữ chỉ đọc; mã duy nhất theo tenant và bất biến; rời workspace thì rời mọi project của nó; không xoá được workspace còn project; route phẳng `/api/v1/projects`. Chi tiết, giới hạn và bảng làm hỏng có chủ đích ở [bằng chứng](../evidence/P3-02/index.md).

### P3-03 · Task — `Xong`
- **Phụ thuộc:** P3-02.
- **Việc làm:** bảng `tasks` (project, tiêu đề, mô tả, người được giao, người tạo, ưu tiên, hạn, trạng thái, nhãn); CRUD; task con; gán/đổi người được giao; lọc, tìm kiếm, phân trang; scope `OWN` dùng `created_by`/`assignee_id`; permission `task.*`.
- **Kiểm tra task:** mỗi scope trả đúng tập task; người được giao phải là thành viên project; task con không tạo vòng; số query cố định khi liệt kê; tìm kiếm không lộ task ngoài scope.
- **Kiểm tra chéo:** `scope` (5 scope với dữ liệu task thật); `rbac`; `tenant`; `EXPLAIN` truy vấn danh sách có index.
- **Xong khi:** Infection cho phần lọc quyền ≥ 70%.
- **Tình trạng (24/12/2026):** mọi bước làm xong, đạt trên máy local và CI `main` (run 51493710960: Pest 2393, Vitest 1435) xanh; Infection (run 51493725209) MSI 96,23%. Luật đã chốt với user, giới hạn và bảng làm hỏng có chủ đích ở [bằng chứng](../evidence/P3-03/index.md).

### P3-04 · API Kanban (cột, sắp xếp, di chuyển) — `Xong`
- **Phụ thuộc:** P3-03.
- **Việc làm:** cột/trạng thái tuỳ chỉnh theo project; thứ tự task (**chốt dùng số nguyên thưa**: `position` cách nhau 1024, chèn vào giữa lấy trung bình, khi hết khoảng trống thì đánh số lại cả cột trong một transaction có khoá; không dùng số thực vì sai số, không dùng chuỗi phân số vì khó sắp xếp và kiểm thử); API di chuyển task giữa cột và đổi thứ tự; chống ghi đè khi hai người di chuyển cùng lúc (khoá lạc quan).
- **Kiểm tra task:** di chuyển trong cột và giữa cột; thứ tự ổn định sau nhiều lần di chuyển; hai yêu cầu đồng thời không làm mất hay trùng thứ tự; di chuyển vào cột của project khác bị từ chối; xoá cột có task xử lý rõ.
- **Kiểm tra chéo:** `tenant` và `scope` (không di chuyển task ngoài scope); activity log (P3-07) sẽ ghi các thao tác này nên giữ điểm móc sự kiện.
- **Xong khi:** test đồng thời xanh lặp lại nhiều lần không flaky.
- **Tình trạng (24/12/2026):** mọi bước làm xong và đạt trên máy local, test đồng thời xanh 20/20 lần lặp; CI `main` (run 51509468989: Pest 2498) xanh. Luật đã chốt với user, giới hạn và điều P3-07, P3-12 cần biết ở [bằng chứng](../evidence/P3-04/index.md).

### P3-05 · Sprint — `Xong`
- **Phụ thuộc:** P3-03.
- **Việc làm:** bảng `sprints` (project, tên, ngày bắt đầu/kết thúc, mục tiêu, trạng thái); gán task vào sprint; bắt đầu/đóng sprint; chuyển task chưa xong sang sprint kế; thống kê cơ bản (burndown dữ liệu).
- **Kiểm tra task:** chỉ một sprint đang chạy mỗi project; đóng sprint chuyển task đúng; ngày không chồng lấp; số liệu burndown khớp tính tay trên dữ liệu mẫu.
- **Kiểm tra chéo:** `db`, `rls`; Kanban (P3-04) hiển thị task theo sprint không bị lệch thứ tự.
- **Xong khi:** danh sách bắt buộc mục 6 đạt.
- **Tình trạng (25/12/2026):** mọi bước làm xong, burndown khớp bảng tính tay, đạt trên máy local và CI `main` (run 51700872347: Pest 2690) xanh sau hai lần sửa lỗi tên múi giờ cũ. Luật đã chốt với user, giới hạn và điều P3-07, P3-12 cần biết ở [bằng chứng](../evidence/P3-05/index.md).

### P3-06 · Thảo luận và bình luận — `Xong`
- **Phụ thuộc:** P3-03.
- **Việc làm:** bảng `comments` (gắn task/project), trả lời theo luồng, nhắc tên (`@`), sửa/xoá (xoá mềm), định dạng an toàn (chống XSS): **chọn một thư viện làm sạch HTML đã kiểm chứng và ghi quyết định** (không tự viết bộ lọc), đặt ở `Shared/Security/Sanitization`, phân trang.
- **Kiểm tra task:** tạo/sửa/xoá; chỉ tác giả hoặc người có quyền sửa/xoá; nội dung chứa script bị làm sạch; nhắc tên chỉ nhận thành viên cùng tenant; không đọc được bình luận của task ngoài scope.
- **Kiểm tra chéo:** `scope`, `rls`, bảo mật (XSS qua API và qua hiển thị ở FE, kiểm lại ở P3-13).
- **Xong khi:** test XSS với bộ payload chuẩn xanh.
- **Tình trạng (25/12/2026):** mọi bước làm xong, CI `main` (run 51708877448: Pest 3167) xanh. Luật đã chốt với user, giới hạn và điều P3-07, P3-10, P3-13 cần biết ở [bằng chứng](../evidence/P3-06/index.md).

### P3-07 · Activity log — `Xong`
- **Phụ thuộc:** P3-03, P3-06.
- **Việc làm:** bảng `activities` bất biến ghi các sự kiện (tạo/sửa/di chuyển/gán/bình luận), lưu giá trị cũ/mới; ghi qua sự kiện, không chặn request; API xem theo task/project; áp scope.
- **Kiểm tra task:** mỗi thao tác chính sinh đúng bản ghi; không sửa/xoá được log; không ghi dữ liệu nhạy cảm; xem log chỉ trong scope; ghi lỗi không làm hỏng thao tác chính.
- **Kiểm tra chéo:** mọi thao tác ở P3-02 đến P3-06 đều sinh log (test theo bảng thao tác x sự kiện); `rls`; hiệu năng khi log lớn (index theo project/thời gian).
- **Xong khi:** bảng thao tác x sự kiện đầy đủ, không thiếu ô nào.
- **Tình trạng (25/12/2026):** mọi bước làm xong, CI `main` (run 51727262888: Pest 3262, e2e với backend thật 167) xanh. Luật đã chốt với user, giới hạn và điều P3-09, P3-10, P3-13 cần biết ở [bằng chứng](../evidence/P3-07/index.md).

### P3-08 · File đính kèm — `Xong`
- **Phụ thuộc:** P3-03.
- **Việc làm:** upload/download file theo task/bình luận; lưu theo đường dẫn có tiền tố tenant; kiểm tra loại file và dung lượng; URL tải có chữ ký và hạn; quét/giới hạn loại nguy hiểm; xoá theo tenant.
- **Kiểm tra task:** upload hợp lệ/quá dung lượng/loại bị cấm/tên file độc hại (`../`); tenant B không tải được file tenant A kể cả đoán đường dẫn; URL hết hạn bị từ chối; file không hiện nếu task ngoài scope.
- **Kiểm tra chéo:** `tenant` (storage, P1-06); `scope`; giới hạn dung lượng sẽ được Phase 5 enforce nên giữ điểm móc đo dung lượng theo tenant.
- **Xong khi:** thẻ `tenant` bao phủ file đính kèm.
- **Tình trạng (28/12/2026):** mọi bước làm xong, CI `main` (run 52256065949: Pest 3388, e2e với backend thật 167) xanh. Luật đã chốt với user, giới hạn và điều P3-09, P3-10, P3-13 cần biết ở [bằng chứng](../evidence/P3-08/index.md).

### P3-09 · Realtime (WebSocket) theo tenant — `Xong`
- **Phụ thuộc:** P3-04, P3-06.
- **Việc làm:** dựng máy chủ realtime (Laravel Reverb hoặc tương đương); kênh riêng tư theo tenant/project; xác thực kênh bằng cùng cơ chế auth và kiểm tra membership; phát sự kiện khi task thay đổi/bình luận mới.
- **Kiểm tra task:** user đúng đăng ký được kênh; user tenant khác hoặc không thuộc project bị từ chối; bị gỡ khỏi project thì ngắt kênh; sự kiện chỉ đến đúng người; tải nhiều kết nối.
- **Kiểm tra chéo:** `auth` (cookie và Bearer đều xác thực được kênh); `tenant` (tên kênh có tiền tố tenant); `scope`.
- **Xong khi:** không có sự kiện lọt sang tenant khác trong test đồng thời.
- **Tình trạng (30/12/2026):** mọi bước làm xong, CI `main` (run 52673034782: Pest 3505, e2e với backend thật 167) xanh. Luật đã chốt với user, số đo tải, giới hạn và điều P3-10, P3-14 cần biết ở [bằng chứng](../evidence/P3-09/index.md).

### P3-10 · Thông báo — `Xong`
- **Phụ thuộc:** P3-06, P3-09.
- **Việc làm:** thông báo trong app và email (được giao task, bị nhắc tên, task đến hạn); trạng thái đã đọc; cài đặt nhận thông báo theo người dùng; gom nhóm email; **giới hạn số người nhắc trong một bình luận** (ví dụ tối đa 20 đến 50; P3-06 chưa giới hạn, user chốt 25/12/2026) để không bị lạm dụng gửi thông báo hàng loạt.
- **Kiểm tra task:** đúng người nhận, đúng nội dung, không gửi cho người ngoài scope; đánh dấu đã đọc; tôn trọng cài đặt; job mang `tenant_id`; không gửi trùng khi job chạy lại.
- **Kiểm tra chéo:** `tenant` (job), `scope`; realtime (P3-09) cập nhật số thông báo.
- **Xong khi:** test idempotent cho job thông báo xanh.
- **Tình trạng (30/12/2026):** 10.1 xong (bảng `notifications`, `notification_preferences`; tối đa 20 người nhắc trong một bình luận). 10.2 xong (thông báo khi giao task và nhắc tên, ghi trong transaction của thao tác; realtime sau commit). 10.3 xong (API danh sách, số chưa đọc, đánh dấu đã đọc, cài đặt; lọc quyền trong truy vấn). 10.4 xong (email gom nhóm sau 10 phút, đánh dấu trước rồi mới gửi, kiểm lại quyền và cài đặt lúc gửi; lệnh `notifications:remind-due-tasks`). Link trong email là `/projects/{id}/tasks/{id}?tenant={id}` và `/projects/{id}?tenant={id}`: P3-11, P3-13, P3-14 phải mở được. 10.5 xong (nhiều tenant, worker và máy chủ thư thật, ca tấn công). CI `main` (run 52701859451: Pest 3675, e2e với backend thật 167) xanh. Kết quả, giới hạn và điều task sau cần biết ở [bằng chứng](../evidence/P3-10/index.md).

### P3-11 · Giao diện workspace và project — `Xong`
- **Phụ thuộc:** P3-01, P3-02.
- **Việc làm:** danh sách và chi tiết workspace, thành viên workspace, danh sách project (lọc, trạng thái), tạo/sửa project, lưu trữ.
- **Kiểm tra task:** ảnh đủ trạng thái (rỗng, nhiều project, lỗi, 403) ở 4 khung; E2E tạo workspace và project, mời thành viên; axe.
- **Kiểm tra chéo:** khớp API P3-01/P3-02; hiển thị đúng theo scope `PARTICIPANT`; khung app P1-13.
- **Xong khi:** `docs/evidence/P3-11/`.
- **Tình trạng (30/12/2026):** 11.1 xong (backend cho giao diện: `abilities` trên không gian dự án và dự án theo đúng luật của endpoint; `full_name` của thành viên, không có email; `filter[q]` theo mã và tên; `filter[archived]`; `GET /project-workspaces/{id}/member-candidates` chỉ trả id và họ tên, tìm theo tên, dùng quyền `project_workspace.manage_members`). 11.2 xong (`?tenant=` xử lý một chỗ ở router guard: chuyển workspace trước khi tải dữ liệu, giữ qua đăng nhập, xoá khỏi URL; không vào được thì trang 403 có lời giải thích riêng; route và nhóm menu "Dự án", trang tạm; link task chuyển về trang dự án tới P3-13). 11.3 xong (màn không gian dự án: danh sách, tạo, sửa, xoá, trang chi tiết với tab dự án và thành viên; thêm người, đổi vai trò, đưa ra, tự rời; tìm, sắp xếp, trang và tab trên URL; lời giải thích cho từng mã lỗi). 11.4 xong (`GET /projects/{id}/member-candidates`; màn dự án: danh sách có lọc theo không gian và trạng thái, tạo, sửa, đổi trạng thái, lưu trữ, khôi phục, xoá, thành viên; component thành viên dùng chung với không gian). 11.5 xong (E2E với backend thật gồm bốn ca `?tenant=`, axe, ảnh 375/768/1280/1920). CI `main` xanh (Pest 3710 ở run 52719104313; phần còn lại, gồm e2e với backend thật 187, ở run 52723190723). Kết quả và giới hạn ở [bằng chứng](../evidence/P3-11/index.md).

### P3-12 · Giao diện danh sách công việc, Kanban và Sprint — `Xong`
- **Phụ thuộc:** P3-04, P3-05.
- **Việc làm:** trang dự án có bốn tab **Danh sách, Bảng, Sprint, Thành viên**, mở dự án thì vào **Danh sách**; danh sách công việc dạng bảng (tìm, lọc, sắp xếp, phân trang); bảng Kanban kéo thả (chuột, cảm ứng, bàn phím), cột tuỳ chỉnh, thẻ task gọn; lập, chạy, đóng sprint và burndown.
- **Luật giao diện:**
  - Danh sách và Bảng dùng chung bộ lọc (tìm, sprint, trạng thái, người làm, ưu tiên), đổi tab không mất bộ lọc. Bộ lọc, sắp xếp và trang nằm trên URL.
  - Danh sách tái dùng `BaseTable`, `BasePagination`, `BaseStatus`. Các cột: mã, công việc, trạng thái, ưu tiên, người làm, hạn, sprint.
  - Tạo nhanh task chỉ nhập tiêu đề; task vào cuối cột `TODO` đầu tiên (luật P3-04), đang xem một sprint thì vào sprint đó.
  - Bấm vào task chưa mở gì cho tới P3-13. Menu của thẻ và của dòng có "Chuyển tới cột" và "Đổi sprint", cũng là cách thay cho kéo thả.
  - Bảng lúc đầu hiện sprint đang chạy nếu có, không thì mọi task.
  - Người khác kéo thì bảng chưa tự đổi (P3-14).
- **Kỹ thuật:** `GET /projects/{id}/board` trả các cột, tổng số thẻ và 50 thẻ đầu mỗi cột (không kèm mô tả), cuộn thì tải thêm. Kéo thả bằng `@dnd-kit/vue` (MIT), ghim đúng phiên bản và bọc trong một component; thử chuột, cảm ứng, bàn phím và 200+ thẻ trước, không đạt thì báo user trước khi đổi. Burndown tự vẽ bằng SVG, kèm bảng số cho trình đọc màn hình.
- **Các bước:**

| Bước | Việc |
| :-: | :--- |
| 12.1 | Backend: API đọc bảng; `abilities` và tên người làm trên task, dùng cho cả danh sách và thẻ, không N+1 |
| 12.2 | Khung tab, bộ lọc chung trên URL, tab Danh sách, tạo nhanh task |
| 12.3 | Tab Bảng: xem, tải thêm, kéo thả, hoàn tác khi lỗi, quản lý cột |
| 12.4 | Tab Sprint và burndown |
| 12.5 | E2E với backend thật, đo 200+ thẻ, axe, ảnh 4 khung và từng bước kéo, bằng chứng |

- **Kiểm tra task:** danh sách lọc, sắp xếp, đổi trang đúng và giữ sau khi tải lại trang; E2E kéo thả giữa cột và trong cột, **chụp ảnh từng bước** (trước, đang kéo, sau); cảm ứng ở 375px; kéo bằng bàn phím; thất bại khi mạng lỗi thì thẻ quay về chỗ cũ và có thông báo; nhiều task (200+) vẫn mượt; ảnh ở 4 khung.
- **Kiểm tra chéo:** thứ tự sau kéo khớp dữ liệu API (P3-04); đổi trạng thái ở một tab thì tab kia đúng theo; hai trình duyệt cùng kéo (P3-09) không làm lệch thứ tự; quyền chỉ xem và dự án đã lưu trữ thì không kéo, không sửa được; link có sẵn tới tab Thành viên vẫn mở đúng.
- **Xong khi:** `docs/evidence/P3-12/` kèm ảnh các bước kéo thả.
- **Tình trạng (31/12/2026):** 12.1 đến 12.5 làm xong và đạt trên máy local (Vitest 1722, luồng P3-12 và hồi quy P3-11 với backend thật xanh, bảng 240 thẻ kéo mượt). CI `main` (run 52924190224) xanh. Quyết định, số đo, giới hạn và điều P3-13, P3-14 cần biết ở [bằng chứng](../evidence/P3-12/index.md).

### P3-16 · Nhập công việc từ Excel — `Chưa làm`
Làm ngay sau P3-12, trước P3-13; đánh số 16 để không đổi số các task đã được nhắc tới. User duyệt phạm vi và bố cục ngày 30/12/2026.
- **Phụ thuộc:** P3-12 (tab Danh sách); tái dùng hạ tầng nhập nhân viên (P2-08).
- **Việc làm:** nút "Nhập từ Excel" ở tab Danh sách, ba bước: tải file mẫu `.xlsx`, tải file lên để **xem trước** (chưa ghi gì), xác nhận rồi mới tạo.
- **Luật đã chốt:**
  - Tám cột: tiêu đề (bắt buộc), mô tả, ưu tiên, người làm, hạn, sprint, nhãn, công việc cha.
  - Chỉ tạo mới, không sửa task đã có. **Có một dòng lỗi thì không tạo task nào.** Lỗi báo theo dòng, cột và lý do.
  - Cột người làm điền **email**, chỉ đối chiếu trong thành viên đang hoạt động của chính dự án đó.
  - Email không tồn tại, thuộc tenant khác, hoặc có trong workspace nhưng chưa ở dự án đều nhận **cùng một lỗi** "Người này chưa ở trong dự án", để bước xem trước không dùng để dò email được. Mã lỗi và nội dung trả về cũng phải giống hệt nhau.
  - Kiểm lại toàn bộ dữ liệu và quyền lúc ghi, không tin kết quả xem trước.
- **Chốt khi lập kế hoạch chi tiết:** thư viện đọc và ghi `.xlsx` (miễn phí, kiểm giấy phép trước); giới hạn số dòng và dung lượng; cách ghi nhiều nhãn; nhãn hoặc sprint chưa có thì báo lỗi hay tạo mới; công việc cha có được là một dòng khác trong file không; có gửi thông báo giao task cho từng dòng không.
- **Kiểm tra task:** từng loại lỗi dòng; file lớn chạm giới hạn; file hỏng, sai loại, zip nén quá mức, XML có thực thể ngoài, ô công thức; bấm xác nhận hai lần không tạo trùng; hai người nhập cùng lúc không trùng mã task.
- **Kiểm tra chéo:** `tenant`, `rls`, `scope`; dò email bằng bước xem trước phải thất bại; dự án đã lưu trữ và người không có `task.create` bị từ chối; sinh đúng activity (P3-07); ảnh 4 khung, axe, E2E với backend thật.
- **Xong khi:** `docs/evidence/P3-16/`.

### P3-13 · Giao diện chi tiết task, thảo luận, activity, file — `Chưa làm`
- **Phụ thuộc:** P3-06, P3-07, P3-08.
- **Việc làm:** ngăn/trang chi tiết task (sửa tại chỗ, người được giao, hạn, nhãn), thảo luận (trả lời, nhắc tên), dòng activity, tải file kèm (kéo thả, tiến trình).
- **Kiểm tra task:** ảnh đủ trạng thái (nhiều bình luận, bình luận dài, lỗi upload, file lớn, rỗng) ở 4 khung; E2E sửa task, bình luận, upload, nhắc tên; payload XSS hiển thị an toàn; chữ dài không tràn.
- **Kiểm tra chéo:** hành động trên UI sinh đúng activity (P3-07); quyền sửa/xoá khớp backend; hiển thị đúng khi task ngoài scope (404/403).
- **Xong khi:** `docs/evidence/P3-13/`.

### P3-14 · Giao diện realtime và thông báo — `Chưa làm`
- **Phụ thuộc:** P3-09, P3-10.
- **Việc làm:** kết nối realtime, cập nhật Kanban/bình luận trực tiếp, chuông thông báo, danh sách thông báo, cài đặt thông báo, xử lý mất kết nối và kết nối lại.
- **Kiểm tra task:** E2E hai trình duyệt: người A di chuyển task, người B thấy cập nhật (chụp ảnh cả hai); mất mạng rồi có lại thì đồng bộ; thông báo đúng người; không có sự kiện của tenant khác dù mở hai tab hai tenant.
- **Kiểm tra chéo:** khớp P3-09/P3-10; hiệu năng khi nhiều sự kiện dồn dập; ảnh ở 4 khung.
- **Xong khi:** `docs/evidence/P3-14/`.

### P3-15 · Gate Phase 3 (MVP) — `Chưa làm`
- **Phụ thuộc:** tất cả task Phase 3, và **môi trường thử chạy được** (bản tối thiểu của P7-01 và P7-02: dựng container, triển khai tự động lên thử) vì Gate có bước kiểm thử chấp nhận trên môi trường thử. Hai task này được kéo sớm, xem [phase-7-deployment.md](phase-7-deployment.md).
- **Việc làm:** chạy `all` (gồm Phase 1 và 2); Infection cho phần mới; kiểm mục 6 cho mọi bảng/endpoint/màn hình; E2E hành trình đầy đủ (đăng ký tenant, mời người, tạo project, task, kéo thả, bình luận, thông báo); kịch bản bảo mật (IDOR qua id task/project/file, kênh realtime chéo tenant, XSS, upload độc hại); k6 nhiều tenant, nhiều người dùng đồng thời kèm realtime; kiểm thử chấp nhận với bạn trên môi trường thử; cập nhật tài liệu.
- **Kiểm tra task:** không hồi quy Phase 1 và 2; tất cả scope hoạt động trên dữ liệu thật của Phase 3.
- **Kiểm tra chéo:** dựng từ máy sạch.
- **Xong khi:** báo cáo `docs/evidence/P3-15/`; tag `v0.3.0` MVP (khi bạn cho phép).
