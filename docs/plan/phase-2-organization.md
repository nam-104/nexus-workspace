# Phase 2 - Organization (12 task)

Mục tiêu: cây phòng ban, vị trí, hồ sơ nhân viên, team (mở khoá scope `TEAM`), vòng đời thành viên (mời, chấp nhận, đình chỉ, nghỉ việc), cùng giao diện quản lý. Điều kiện bắt đầu: đã qua Gate Phase 1. Quy tắc chung và danh sách bắt buộc khi thêm bảng/endpoint/màn hình: [00-nguyen-tac-va-kiem-thu.md](00-nguyen-tac-va-kiem-thu.md) (mục 6).

## Tiến độ

| Task | Tên | Phụ thuộc | Trạng thái | Bằng chứng |
| :-: | :--- | :--- | :-: | :--- |
| P2-01 | API phòng ban (cây) | Gate P1 | Xong | [bằng chứng](../evidence/P2-01/index.md) (vào `main` 01/12/2026, CI xanh) |
| P2-02 | Vị trí (positions) | P2-01 | Xong | [bằng chứng](../evidence/P2-02/index.md) (vào `main` 01/12/2026, CI xanh) |
| P2-03 | API nhân viên | P2-01, P2-02 | Xong | [bằng chứng](../evidence/P2-03/index.md) (vào `main` 01/12/2026, CI xanh, Infection Covered MSI 82%) |
| P2-04 | Team và scope `TEAM` | P2-03 | Xong | [bằng chứng](../evidence/P2-04/index.md) (vào `main` 02/12/2026, CI run 46837167349 xanh) |
| P2-05 | Mời và chấp nhận thành viên | P2-03 | Xong | [bằng chứng](../evidence/P2-05/index.md) (vào `main` 14/12/2026; CI xanh run 49449472922 sau khi nâng Composer) |
| P2-06 | Liên kết User - Employee | P2-05 | Xong | [kế hoạch](p2-06-user-employee-link-ke-hoach.md); [bằng chứng](../evidence/P2-06/index.md) (vào `main` 16/12/2026, CI xanh run 49714597794) |
| P2-07 | Offboarding tự động | P2-06 | Xong | [kế hoạch](p2-07-offboarding-ke-hoach.md); [bằng chứng](../evidence/P2-07/index.md) (vào `main` 16/12/2026, CI xanh run 49759460046) |
| P2-08 | Import / export nhân viên (CSV) | P2-03 | Xong | [kế hoạch](p2-08-employee-csv-ke-hoach.md); [bằng chứng](../evidence/P2-08/index.md) (đã merge vào `main`, CI xanh) |
| P2-09 | Giao diện phòng ban và sơ đồ tổ chức | P2-01, P2-02 | Xong | [bằng chứng](../evidence/P2-09/index.md) (vào `main` 02/12/2026, CI xanh) |
| P2-10 | Giao diện nhân viên và team | P2-03, P2-04, P2-08 | Xong | [bằng chứng](../evidence/P2-10/index.md) (vào `main` 17/12/2026, CI run 50015708080 xanh) |
| P2-11 | Giao diện mời và quản lý thành viên | P2-05, P2-06, P2-07 | Xong | [bằng chứng](../evidence/P2-11/index.md) (vào `main` 18/12/2026, CI run 50216796100 xanh sau một lần chạy lại job real backend) |
| P2-12 | Gate Phase 2 | tất cả | Xong | [bằng chứng](../evidence/P2-12/index.md) (đóng 21/12/2026; CI run `50721176731` xanh: Pest 1947, e2e thật 727, độ phủ `app/Shared` 97,7%; tag `v0.2.0` chờ phép) |

---

### P2-01 · API phòng ban (cây) — `Xong`
- **Phụ thuộc:** Gate Phase 1.
- **Việc làm:** CRUD phòng ban; chuyển phòng ban sang cha mới (chặn tạo vòng); xoá mềm (chặn khi còn phòng ban con hoặc nhân viên, hoặc có luồng chuyển); endpoint trả cả cây; tối ưu truy vấn con cháu (recursive CTE trên `parent_id`, đã chốt ở P1-11; dùng chung hàm truy vấn con cháu với `DataScopeEvaluator`, không viết lại); permission `department.*`.
- **Kiểm tra task:** tạo/sửa/xoá đúng; chuyển cha tạo vòng bị từ chối (kể cả chuyển vào chính con cháu); mã trùng bị chặn, mã đã xoá mềm tạo lại được; cây nhiều tầng trả đúng thứ tự; số query cố định khi cây lớn.
- **Kiểm tra chéo:** `scope` (P1-11): scope `DEPARTMENT` vẫn đúng sau khi chuyển cây; `rls`, `tenant`, `rbac`; danh sách bắt buộc mục 6.
- **Xong khi:** thẻ `db`, `rls`, `scope` xanh; OpenAPI đã cập nhật.

### P2-02 · Vị trí (positions) — `Xong`
- **Phụ thuộc:** P2-01.
- **Việc làm:** bảng `positions` (tenant, tên, mã, cấp bậc), CRUD, gán vị trí cho nhân viên (cột `position_id` với composite FK); permission `position.*`.
- **Kiểm tra task:** CRUD, mã duy nhất theo tenant (partial unique), xoá chặn khi còn nhân viên dùng; composite FK từ chối vị trí của tenant khác.
- **Kiểm tra chéo:** migration mới không làm hỏng `employees` và factory (P1-04); `db`, `rls`.
- **Xong khi:** danh sách bắt buộc mục 6 đạt cho bảng mới.

### P2-03 · API nhân viên — `Xong`
- **Phụ thuộc:** P2-01, P2-02.
- **Từ P2-02:** khi gán `position_id` cho nhân viên phải kiểm vị trí chưa xoá mềm; vị trí chỉ xoá được khi không còn nhân viên giữ (`PositionOccupancy::isHeld`). Cột `employees.position_id` đã có (nullable, composite FK), chưa có API gán.
- **Từ P2-01:** khi gán nhân viên vào phòng ban phải kiểm phòng ban chưa xoá mềm (khoá ngoại không tự chặn); phòng ban đã xoá mềm chỉ khi không còn nhân viên chưa xoá (`DepartmentOccupancy::hasEmployees`).
- **Việc làm:** CRUD nhân viên (mã, họ tên, email, điện thoại, phòng ban, vị trí, ngày vào); trạng thái `ACTIVE/LEAVE/TERMINATED`; mã hoá cột nhạy cảm (số CCCD, lương, hợp đồng, tài khoản ngân hàng) bằng cast mã hoá ở `Shared/Security/Encryption` (khoá dữ liệu tách khỏi `APP_KEY`, ciphertext có số phiên bản khoá; blind index HMAC cho cột cần tìm đúng giá trị như CCCD; `email`, `phone` giữ rõ vì thuộc mức Internal); cập nhật bảng ánh xạ dữ liệu ở security-policy; tìm kiếm, lọc, phân trang; áp `DataScopeEvaluator` (`OWN`, `DEPARTMENT`, `TENANT`); permission `employee.view/create/update/delete` và permission riêng cho trường nhạy cảm (`employee.salary.*`, `employee.contract.*`, `employee.personal_data.*`); thiếu permission thì response không chứa trường đó (Resource kế thừa `GuardedResource` của P1-10); body gửi trường nhạy cảm mà thiếu quyền `.update` tương ứng thì trả **403 `forbidden`** cho cả request, không lặng lẽ bỏ qua trường đó; ghi audit khi đọc/ghi dữ liệu Confidential.
- **Kiểm tra task:** CRUD; mỗi scope trả đúng tập nhân viên; cột nhạy cảm lưu dạng mã hoá trong DB (đọc thẳng DB không thấy bản rõ) và chỉ role có quyền mới thấy bản rõ qua API; email trùng trong tenant xử lý đúng; phân trang và `COUNT()` đúng theo scope.
- **Kiểm tra chéo:** `scope`, `rbac` (role mặc định ở P1-12 cần có quyền `employee.*` hợp lý), `rls`, `tenant`; API tạo tenant (P1-12) không bị hỏng.
- **Xong khi:** Infection cho phần mã hoá và phân quyền trường ≥ 70%.
- **Tình trạng (02/12/2026):** mọi bước làm xong và đạt trên máy local (backend 1352 test qua; 43 phép làm hỏng có chủ đích đều bị bắt); Infection chạy ở CI (`mutation-employees.yml`, run 46623142842) đạt ngưỡng 70, Covered Code MSI 82%. Chi tiết, các điểm lệch so với thiết kế (đặc biệt: quyền mặc định của Admin và Member **đã đổi**) và đo `filter[q]` ở [bằng chứng](../evidence/P2-03/index.md).

### P2-04 · Team và scope `TEAM` — `Xong`
- **Phụ thuộc:** P2-03.
- **Việc làm:** bảng `teams` (thuộc đúng một phòng ban) và `team_members` (composite FK); CRUD; cài `TEAM` trong `DataScopeEvaluator` thay cho phần "chưa hỗ trợ" ở P1-11; user thuộc nhiều team; permission `team.*`.
- **Kiểm tra task:** scope `TEAM` trả đúng bản ghi của thành viên cùng team; user nhiều team lấy hợp; đổi team thì quyền xem đổi ngay; hợp nhiều role có `TEAM` và `DEPARTMENT` lấy rộng nhất; team phải thuộc phòng ban cùng tenant.
- **Kiểm tra chéo:** test "chưa hỗ trợ `TEAM`" ở P1-11 phải được cập nhật; `scope` toàn bộ; ma trận Data Scope trong tài liệu kiến trúc khớp; `rls`.
- **Xong khi:** thẻ `scope` bao phủ `OWN/TEAM/DEPARTMENT/TENANT`; còn `PARTICIPANT` chờ Phase 3.
- **Tình trạng (03/12/2026):** mọi bước làm xong, đạt trên máy local và CI `main` (run 46837167349) xanh. Điểm lệch so với mô tả trên: gộp nhiều role là **tuyến tính** ("rộng nhất" theo thứ tự `OWN` < `TEAM` < `DEPARTMENT` < `TENANT`), không hợp hai tập; không quyền `team.*` nào nhận `OWN`; không đổi phòng ban của team sau khi tạo; chưa có vai trò trưởng nhóm. Chi tiết, giới hạn và bảng làm hỏng có chủ đích ở [bằng chứng](../evidence/P2-04/index.md).

### P2-05 · Mời và chấp nhận thành viên — `Xong`
- **Phụ thuộc:** P2-03.
- **Việc làm:** tạo `TenantUser` ở trạng thái `INVITED` kèm lời mời có token một lần và hạn dùng (sinh bằng `Shared/Security/Token` từ nguồn ngẫu nhiên của framework, **chỉ lưu bản băm**; chuẩn hoá email qua `EmailNormalizer`); gửi mail (queue, có `tenant_id`); chấp nhận lời mời (user mới đăng ký hoặc user đã có tài khoản); thu hồi và gửi lại lời mời; gán role ngay khi mời.
- **Kiểm tra task:** mời đúng/trùng/email đã là thành viên; lời mời hết hạn hoặc đã dùng bị từ chối; token lời mời không đoán được và chỉ dùng một lần; user mời vào hai tenant dùng được cả hai; mail được xếp hàng với đúng tenant; không lộ thông tin tenant cho người chưa chấp nhận quá mức cần thiết.
- **Kiểm tra chéo:** `auth` (user mới đăng nhập được), `rbac` (role gán khi mời), `tenant` (job mail), `rls` cho bảng lời mời.
- **Xong khi:** luồng mời đến chấp nhận chạy end-to-end bằng API.
- **Tình trạng (14/12/2026):** mọi bước (5.1–5.5) đã làm xong, đạt trên máy local (backend 1621/1621 test, 8283 assertion; 79 phép làm hỏng có chủ đích trên 5 bước) và đã vào `main` (`bb9f1b9`). CI run `49249264105` dừng ở `composer audit --locked` do 39 advisory mới công bố (02–14/12/2026) trên 7 gói phụ thuộc; đã nâng bản vá Composer ở `608560b` (0 advisory, Pest 1621/1621) và CI `main` run `49449472922` xanh toàn bộ (`Backend`, `Frontend e2e (real backend)`), nên P2-05 đóng `Xong` ngày 15/12/2026. Thêm cột `users.password_set_at` (đặt mật khẩu lần đầu nguyên tử khi `NULL`, backfill `= created_at` cho tài khoản cũ), bảng `invitations` và `invitation_roles` (RLS FORCE, composite FK, hàm `find_invitation_by_token` `SECURITY DEFINER`), `Shared/Security/Token`, 4 endpoint quản trị (`member.invite`, kèm `role.assign` khi gắn role) và 2 endpoint công khai (`inspect`, `accept`, trả cùng 404 cho mọi token không hợp lệ, kiểm lại quyền gán role lúc chấp nhận), job gửi mail `SendInvitationMail` (`TenantScopedJob`, `ShouldBeEncrypted`, `afterCommit`) và giới hạn tốc độ hai tầng. Tự liên kết nhân viên theo email để P2-06, giao diện để P2-11. Chi tiết ở [bằng chứng](../evidence/P2-05/index.md).

### P2-06 · Liên kết User - Employee — `Xong` (kế hoạch chi tiết: [p2-06-user-employee-link-ke-hoach.md](p2-06-user-employee-link-ke-hoach.md))
- **Phụ thuộc:** P2-05.
- **Việc làm:** gán/gỡ liên kết giữa `TenantUser` và `Employee` (nguồn chính `tenant_users.employee_id`, đồng bộ `employees.user_id` trong cùng transaction); một nhân viên chỉ liên kết một thành viên; hỗ trợ tạo hồ sơ nhân viên trước khi có tài khoản.
- **Kiểm tra task:** liên kết/gỡ đúng và hai cột luôn nhất quán (test bất biến); không liên kết hai lần; liên kết chéo tenant bị composite FK chặn; gỡ liên kết không xoá User.
- **Kiểm tra chéo:** `scope` `OWN` dùng liên kết này để biết "của tôi"; P2-05 (chấp nhận lời mời tự liên kết khi khớp email nếu chọn); `db`.
- **Xong khi:** test bất biến hai chiều xanh.
- **Tình trạng (16/12/2026):** bốn bước 6.1–6.4 xong, đạt trên máy local (Pest 1694/1694, Pint, PHPStan, Deptrac, Vitest 1116/1116, `vue-tsc`) và đã vào `main` (`84564ba`); CI run `49714597794` xanh toàn bộ (Backend, Frontend, e2e thật, e2e, webkit, firefox), nên P2-06 đóng `Xong` ngày 16/12/2026. Hai chỉ mục duy nhất một phần chặn trùng ở hai chiều và migration đồng bộ dữ liệu cũ (dừng nếu gặp ca phải đoán); `PUT`/`DELETE /api/v1/members/{user}/employee`; `GET /members` trả `employee_id`; lời mời có `link_employee_by_email`, tự liên kết theo email lúc chấp nhận và kiểm lại quyền của người mời (`DataScopeFilter::coversForUser`), không đủ điều kiện thì vẫn chấp nhận và ghi lý do vào audit. Giao diện ở P2-11, đình chỉ tự động ở P2-07. Chi tiết ở [bằng chứng](../evidence/P2-06/index.md).

### P2-07 · Offboarding tự động — `Xong` (kế hoạch chi tiết: [p2-07-offboarding-ke-hoach.md](p2-07-offboarding-ke-hoach.md))
- **Phụ thuộc:** P2-06.
- **Việc làm:** khi nhân viên chuyển `TERMINATED`: `TenantUser` liên kết chuyển `SUSPENDED`, thu hồi token gắn tenant đó, đóng phiên liên quan; giữ nguyên `User` và các tenant khác; ghi audit log; hoàn tác khi phục hồi nhân viên (quy tắc rõ ràng).
- **Kiểm tra task:** sau offboarding request kế tiếp với cùng token trả 403 ở tenant đó, vẫn dùng được ở tenant khác; token External gắn tenant bị thu hồi; phục hồi hoạt động đúng; mọi bước nằm trong một transaction.
- **Kiểm tra chéo:** `auth` (P1-08/P1-09), `tenant`, audit log (P1-12), `rbac`.
- **Xong khi:** kịch bản "nghỉ việc" có test end-to-end.
- **Tình trạng (16/12/2026):** ba bước 7.1–7.3 xong, đạt trên máy local (Pest 1723/1723, Pint, PHPStan, Deptrac) và đã vào `main` (`98a01dc`); CI run `49759460046` xanh (Backend, Frontend e2e thật; các job frontend khác bỏ qua vì không đổi `frontend/`), nên P2-07 đóng `Xong` ngày 16/12/2026. Nhân viên sang `TERMINATED` thì thành viên liên kết bị đình chỉ (`suspension_reason = EMPLOYEE_TERMINATED`) và token tích hợp do họ tạo bị thu hồi, trong cùng transaction của `changeStatus` qua hợp đồng `MemberOffboarding`; token thiết bị và phiên cookie không bị đụng (thuộc `User`), `IdentifyTenant` trả `403 not_a_member` ngay ở workspace đó và các workspace khác chạy như cũ; quay lại thì chỉ bật lại đúng loại đình chỉ do nghỉ việc; chủ sở hữu không offboard được (`409 owner_cannot_be_offboarded`). Giới hạn: chưa có endpoint đổi trạng thái thành viên bằng tay nên thành viên bị đình chỉ mà đã gỡ liên kết phải chờ P2-11 để kích hoạt lại. Chi tiết ở [bằng chứng](../evidence/P2-07/index.md).

### P2-08 · Import / export nhân viên (CSV) — `Xong` (kế hoạch chi tiết: [p2-08-employee-csv-ke-hoach.md](p2-08-employee-csv-ke-hoach.md))
- **Phụ thuộc:** P2-03.
- **Việc làm:** import CSV chạy nền (queue, có `tenant_id`), kiểm tra từng dòng, báo cáo lỗi theo dòng, chế độ thử (dry-run); export có áp scope và quyền xem trường nhạy cảm; giới hạn kích thước.
- **Kiểm tra task:** file đúng, file lỗi từng dòng, file lớn, mã hoá ký tự (UTF-8, BOM), trùng mã; import không ghi đè dữ liệu tenant khác; export chỉ chứa dữ liệu trong scope của người xuất; chống CSV injection (ô bắt đầu bằng `=`, `+`, `-`, `@`).
- **Kiểm tra chéo:** `scope`, `rbac`, `tenant` (job), hiệu năng (đếm query khi import lớn).
- **Xong khi:** import 10.000 dòng chạy ổn định trong ngưỡng đã đặt.
- **Tình trạng (17/12/2026):** bốn bước 8.1–8.4 xong, đạt trên máy local (Pest 1915/1915, Pint, PHPStan, Deptrac, Vitest 1116/1116, `vue-tsc`), đã merge vào `main` (fast-forward, đầu nhánh `d41722e`). CI: run `49968254264` (frontend xanh; `Backend` đỏ ở `composer audit` do 27 advisory mới trên 7 gói, không liên quan code P2-08) và run `49974378439` sau khi cập nhật `composer.lock` (`a17a252`): `Backend` và `Frontend e2e (real backend)` xanh, `composer audit` sạch, Pest 1915 passed (10162 assertions) khớp máy local; nên P2-08 là `Xong`. `POST /employees/imports` (202, job nền, kiểm cả file trước khi ghi, một dòng lỗi thì không ghi gì, báo cáo không chứa giá trị ô), `GET /employees/imports/{import}`, `GET /employees/export` (đúng scope, cột nhạy cảm theo quyền và theo từng dòng, chống công thức, trần 10.000, audit ghi trước khi trả file); quyền `employee.import` và `employee.export`. Đo: import 10.000 dòng 133 truy vấn, 7,5 s; export 10.000 dòng 68 truy vấn, 0,92 s. Giới hạn: import chỉ tạo mới, chỉ UTF-8, giao diện ở P2-10. Chi tiết ở [bằng chứng](../evidence/P2-08/index.md).

### P2-09 · Giao diện phòng ban và sơ đồ tổ chức — `Xong`
- **Phụ thuộc:** P2-01, P2-02.
- **Việc làm:** màn cây phòng ban (mở/đóng, tìm kiếm), tạo/sửa/chuyển/xoá, sơ đồ tổ chức, quản lý vị trí; ẩn nút theo permission.
- **Kiểm tra task:** ảnh đủ trạng thái (cây sâu, rỗng, lỗi chuyển vòng, 403) ở 4 khung; E2E tạo, chuyển, xoá; thao tác bàn phím trên cây; axe.
- **Kiểm tra chéo:** UI khớp API P2-01/P2-02 (bao gồm thông báo lỗi chuyển vòng); hiển thị đúng theo scope `DEPARTMENT` của người dùng; khung app và component từ P1-13.
- **Xong khi:** ảnh được xem và đạt checklist; `docs/evidence/P2-09/`.

### P2-10 · Giao diện nhân viên và team — `Xong`
- **Phụ thuộc:** P2-03, P2-04, P2-08.
- **Việc làm:** danh sách nhân viên (lọc, tìm kiếm, phân trang), chi tiết và form (kèm trường nhạy cảm theo quyền), quản lý team, import/export với tiến trình và báo cáo lỗi.
- **Kiểm tra task:** ảnh đủ trạng thái (danh sách dài, chữ dài, rỗng, lỗi import, 403) ở 4 khung; trên 375px bảng có cách cuộn hợp lý; E2E CRUD, import, export; trường nhạy cảm không hiện khi thiếu quyền.
- **Kiểm tra chéo:** thử bằng 3 role/scope khác nhau (`OWN`, `TEAM`/`DEPARTMENT`, `TENANT`) và xác nhận UI khớp API; F5 giữ bộ lọc.
- **Xong khi:** `docs/evidence/P2-10/` đầy đủ, ảnh đã được xem.
- **Tình trạng (17/12/2026):** bốn bước 10.1–10.4 xong, đạt trên máy local (Vitest 1351/1351 ở 68 file, ESLint, Stylelint, `vue-tsc`; e2e giả lập 841 đạt, 590 bỏ qua, 1 flake đạt khi chạy riêng; e2e thật với backend: 18 ca luồng đạt ở desktop và mobile, trong đó ba phạm vi `OWN`, `DEPARTMENT`, `TENANT`, thiếu quyền nhạy cảm thì không có giá trị trong DOM và trong câu trả lời, F5 giữ bộ lọc, import `dry_run` và `commit`, export; axe 0 vi phạm nghiêm trọng, 114 ảnh ở 4 khung sáng và tối, đã mở xem một phần). E2E thật tìm ra một lỗi bố cục mà jsdom không thấy (hộp xác nhận bị che bởi hộp thoại mở nó), đã sửa. Đã ff-merge vào `main` từ nhánh `feature/p2-10-employee-ui` (nhánh giữ đến khi CI xanh, CI chạy cả job `Frontend e2e (real backend)`), CI run `50015708080` xanh toàn bộ (Vitest 1351, e2e giả lập 842 đạt, e2e thật 519 đạt, firefox 90, webkit 89; run `50011969925` đỏ ở type-check, đã sửa), nên P2-10 là `Xong`. Giới hạn chính: tên thành viên team tra theo danh sách nhân viên (mục backlog), chưa có `en.json`, chưa thử cảm ứng thật. Chi tiết ở [bằng chứng](../evidence/P2-10/index.md).

### P2-11 · Giao diện mời và quản lý thành viên — `Xong`
- **Phụ thuộc:** P2-05, P2-06, P2-07.
- **Việc làm:** màn mời (nhiều email), danh sách lời mời, gửi lại/thu hồi, trang chấp nhận lời mời, đình chỉ/khôi phục thành viên, liên kết với nhân viên, hiển thị trạng thái nghỉ việc.
- **Kiểm tra task:** ảnh đủ trạng thái (lời mời hết hạn, đã dùng, thành công, 403); E2E luồng mời từ admin đến người nhận chấp nhận (mailpit) và đăng nhập; đình chỉ thì người đó thấy 403 ngay.
- **Kiểm tra chéo:** khớp P2-05/P2-07 ở backend; màn Thành viên ở P1-15 vẫn đúng với trạng thái mới.
- **Xong khi:** `docs/evidence/P2-11/` đầy đủ.
- **Tình trạng (18/12/2026):** bốn bước 11.1–11.4 xong, đạt trên máy local (Pest 1934/1934, Pint, PHPStan, Deptrac; Vitest 1435/1435 ở 72 file, ESLint, Stylelint, `vue-tsc`; e2e thật với backend: 14 ca luồng đạt ở desktop và mobile, gồm mời từ màn hình rồi đọc link từ Mailpit, đặt mật khẩu, đăng nhập; lời mời hết hạn, đã dùng, thu hồi, sai token, sai tài khoản; đình chỉ thì yêu cầu kế tiếp trả `403 not_a_member` ngay và kích hoạt lại thì vào lại được; liên kết nhân viên, trạng thái "Do nghỉ việc", chặn kích hoạt lại khi nhân viên còn `TERMINATED`, gỡ liên kết rồi kích hoạt lại; axe 0 vi phạm nghiêm trọng, 108 ảnh ở 4 khung sáng và tối, đã mở xem 10 ảnh). Làm hỏng có chủ đích 38 phép, 34 bị bắt ngay, 4 sống sót rồi đã bổ sung test. Thêm `POST /members/{user}/suspend` và `reactivate` (`member.update`; chủ sở hữu và chính mình không đình chỉ được, kích hoạt lại bị chặn khi nhân viên liên kết còn `TERMINATED`), tab Lời mời, hộp mời tối đa 20 người mỗi lần (gửi lần lượt, báo từng địa chỉ), trang công khai `/accept-invitation`, lệnh `e2e:expire-invitation`; CI phải đặt `INVITATION_PUBLIC_PER_IP` và `INVITATION_SEND_PER_MINUTE` ở bước khởi động backend (đã thêm vào `ci.yml`). Đã ff-merge vào `main` từ nhánh `feature/p2-11-member-ui` (đầu `fb33375`), CI run `50216796100` xanh toàn bộ (Pest 1934, Vitest 1435, e2e giả lập 842 đạt, e2e thật 727 đạt, firefox 90, webkit 89), nên P2-11 là `Xong` ngày 18/12/2026. Lượt đầu job `Frontend e2e (real backend)` đỏ ở `p2-10.spec.ts:344` (khung mobile, hết giờ chờ ô Email trong `cleanUp`) và xanh khi chạy lại đúng job; **việc cho P2-12:** làm cứng `cleanUp` của `p2-10.spec.ts` (`goto('about:blank')` trước `clearCookies()`). Giới hạn: Admin đình chỉ được Admin khác (backlog), chưa có `en.json`, chưa thử cảm ứng thật. Chi tiết ở [bằng chứng](../evidence/P2-11/index.md).

### P2-12 · Gate Phase 2 — `Xong` (21/12/2026)
- **Phụ thuộc:** tất cả task Phase 2.
- **Việc làm:** chạy `all` (gồm toàn bộ test Phase 1); Infection cho phần mới; kiểm danh sách mục 6 cho mọi bảng/endpoint/màn hình mới; kịch bản bảo mật thủ công (IDOR qua id nhân viên/team, xuất dữ liệu ngoài scope, lời mời bị đoán token, đọc cột mã hoá); k6 với 10.000 nhân viên và cây phòng ban sâu; cập nhật tài liệu, OpenAPI, bảng tiến độ.
- **Kiểm tra task:** không có hồi quy Phase 1; `EXPLAIN` các truy vấn scope trên dữ liệu lớn dùng index.
- **Kiểm tra chéo:** dựng từ máy sạch và chạy lại toàn bộ.
- **Xong khi:** báo cáo `docs/evidence/P2-12/`; tag `v0.2.0` (khi bạn cho phép).
- **Tình trạng (21/12/2026):** báo cáo đã có, Gate đóng. Máy sạch: Pest 1947, Vitest 1435, Chromium 842, Firefox 100, WebKit 99, e2e thật 727. CI run `50721176731` (`3786608`) xanh cho Backend và e2e thật; các job frontend được bỏ qua theo bộ lọc `changes` vì frontend không đổi từ `faf9b98` (run `50262465683` xanh đủ). Infection 4 bộ 77,83 đến 86,99% nhưng `import` và `employees` có nhiều mutant Skipped (chưa được kiểm). Còn lại: tag `v0.2.0` chờ phép; backlog `TEAM` Seq Scan, Admin đình chỉ Admin khác, `npm audit`.
