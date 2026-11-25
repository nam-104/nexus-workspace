# Bằng chứng P1-16 - Gate Phase 1

Gate chia 5 bước (user duyệt 25/11/2026): 16.1 nhóm test và route sweep; 16.2 kịch bản tấn công thủ công; 16.3 Infection; 16.4 hiệu năng (kèm `failed_jobs` và `GET /members`); 16.5 matrix trình duyệt, job CI e2e thật, máy sạch, rà tài liệu, đóng gate. Firefox và WebKit chạy ở CI Linux, không chạy ở máy Windows công ty; khoá lạc quan cho vai trò ở lại backlog.

## 16.1 Nhóm test và route sweep chéo tenant (25/11/2026, push e3a96c1, CI xanh run 45572924824: backend 951, các job còn lại xanh)

- **Mười nhóm test đều có test** (chạy từng nhóm, số test): smoke 10, arch 53, db 153, rls 34, tenant 401, sec 431, auth 433, rbac 265, scope 86, contract 18. Các script `test:*` không còn `--do-not-fail-on-empty-test-suite`: một nhóm rỗng giờ làm script thoát mã 1 (đã thử với nhóm không tồn tại). `PhpunitConfigTest` có thêm ca canh: đủ 10 script `test:<nhóm>` trong `composer.json` và không script nào mang cờ đó (làm hỏng thử: thêm lại cờ cho `test:sec` thì ca đỏ).
- **Route sweep (`tests/Auth/CrossTenantRouteSweepTest.php`, thẻ `sec` và `tenant`):** chủ sở hữu workspace A gọi mọi route có tham số resource với id của workspace B (vai trò, thành viên, token tích hợp, token thiết bị của người khác). Mỗi ca phải trả **404** (không 403, để không xác nhận id có tồn tại), nội dung trả về không chứa tên vai trò của B, và **ảnh chụp toàn bộ dòng của B** (`roles`, `role_permissions`, `user_roles`, `tenant_users`, `personal_access_tokens`) không đổi sau lời gọi. 8 route, 8 ca.
- **Ca đầy đủ:** danh sách route lấy từ router (`api/v1/*` có `{`), phải khớp đúng danh sách ca: thêm route resource mới mà chưa có ca thì test đỏ, ca của route đã bỏ cũng đỏ. Route `/admin/tenants` không có tham số resource nên nằm ngoài (do `PlatformAdminTest` canh).
- **Làm hỏng có chủ đích:** (1) đổi workspace B thành chính workspace của người gọi (tài nguyên của mình) thì 7/8 ca đỏ (ca còn lại, token thiết bị của người khác trong cùng tài khoản khác, vẫn đúng là 404 vì thuộc người khác); (2) bỏ một ca khỏi bảng thì ca đầy đủ đỏ; (3) thêm lại cờ vào `test:sec` thì ca canh script đỏ.
- **Lưu ý đã biết:** 404 ở đây do cả route binding (`TenantScope`) lẫn RLS; bỏ một lớp thì lớp kia vẫn chặn, nên sweep không phân biệt được hai lớp, chỉ chứng minh kết quả cuối. Hai lớp riêng đã có test ở `tests/Schema` (RLS) và `tests/Tenancy`.
- **Số cục bộ:** backend **951 đạt** (941 + 9 ca sweep + 1 ca canh script; 4596 assertion); Pint, PHPStan (`--memory-limit=1G`), Deptrac sạch.

## 16.2 Kịch bản tấn công qua HTTP (25/11/2026, push 6940a4d, CI xanh run 45575268976)

`tests/Auth/AttackScenariosTest.php` (thẻ `sec`; 43 ca): người đã đăng nhập, chủ sở hữu workspace A, tấn công workspace B của người khác (có vai trò, thành viên, token tích hợp riêng; tên vai trò và token đặt là một chuỗi nhận diện, test kiểm chuỗi đó không bao giờ xuất hiện trong phản hồi).

| Kịch bản | Cách thử | Kết quả mong đợi (đã kiểm) |
| :-- | :-- | :-- |
| Giả mạo tenant | `X-Tenant-ID` của B với token của người không thuộc B, trên 7 route đọc dữ liệu tenant; rồi 3 lệnh ghi (tạo vai trò, tạo token, đổi vai trò thành viên của B) | 403 `not_a_member`, không lộ dữ liệu; số dòng của 7 bảng (tenants, roles, role_permissions, user_roles, tenant_users, personal_access_tokens, users) không đổi |
| IDOR | Route sweep ở 16.1 (id của B trên mọi route có tham số); thêm: gửi id vai trò của B trong body `PUT /members/{user}/roles` | 404 hoặc 422, không gán, vai trò của B không bị gắn thêm người |
| SQL injection qua header | `X-Tenant-ID` là `' OR '1'='1`, `...; DROP TABLE roles;--`, `UNION SELECT`, đuôi chú thích `--`, danh sách | 400, không chạm dữ liệu |
| SQL injection qua tham số danh sách | 5 chuỗi tấn công nhân với `search`, `sort`, `filter[code]`, `page` và `per_page`, `action` và `from` của audit-logs (25 địa chỉ) | 200 hoặc 422, không bao giờ 5xx; không lộ dòng nào; số dòng 7 bảng không đổi; tìm kiếm bằng chuỗi SQL ra rỗng |
| Mass assignment | Tạo vai trò kèm `id`, `tenant_id` của B, `is_system: true`; sửa vai trò kèm `code`, `is_system`, `tenant_id`; tạo token kèm `is_owner`, `tenant_id` | Tạo vai trò: giữ nguyên workspace của người gọi, id do server sinh, không phải vai trò hệ thống, không có dòng nào ở B. Sửa: `code` và `is_system` bị **từ chối 422** (không chỉ bỏ qua), `tenant_id` bị bỏ qua. Người không phải chủ sở hữu tạo token: 403 và quyền sở hữu không đổi |
| Token chéo tenant | Token tích hợp của một workspace dùng ở workspace khác: `token_tenant_mismatch` (có sẵn ở `IntegrationTokenTest`, không lặp lại); token thiết bị chỉ dùng được ở workspace mà người đó là thành viên (`BearerTokenTest`) | Đã có test, không thêm |
| Brute force đăng nhập | Có sẵn ở `CookieLoginTest` và `BearerTokenTest`: 429 kèm `Retry-After` sau 5 lần sai cho một tài khoản từ một địa chỉ (mật khẩu đúng cũng bị chặn), địa chỉ khác không bị ảnh hưởng, 30 lần cho một địa chỉ dù đổi tài khoản | Đã có test, không thêm |

- **Làm hỏng có chủ đích: 4/4 bị bắt.** Bỏ kiểm tra thành viên ở `IdentifyTenant`; cho phép sửa `code` của vai trò; cho phép sửa `is_system`; nối chuỗi tìm kiếm thẳng vào SQL (`whereRaw`). Mã nguồn đã được hoàn nguyên sau mỗi lần.
- **Phát hiện (không phải lỗi mới, đã nằm trong ghi chú P1-09, chưa sửa):** đoán token không bị giới hạn tốc độ: 80 lời gọi liên tiếp với một token sai đều trả 401, không 429. Bí mật token là 40 ký tự ngẫu nhiên kèm UUID nên đoán trúng là không khả thi; rủi ro còn lại là gây tải và nhiễu log. Đề xuất đưa vào backlog (rate limit theo địa chỉ cho lời gọi xác thực thất bại) và quyết ở 16.4 cùng các đo tải.
- **Không thể tự động hoá:** kiểm tra thủ công bằng công cụ ngoài (Burp, ZAP) chưa làm; các ca ở trên là kịch bản lập trình, chạy lại được ở CI.
- **Số cục bộ:** backend **994 đạt** (951 + 43; 4752 assertion); Pint, PHPStan (`--memory-limit=1G`), Deptrac sạch.

## 16.3 Infection cho `app/Shared` và lớp phân quyền (25/11/2026, chuẩn bị xong cục bộ, chưa commit, chưa đo)

- **Lớp phân quyền (đã có từ P1-10):** job `mutation.yml` chạy mỗi đêm ở CI. Lần đêm 25/11/2026 (run 45537102156): **Covered MSI 77%**, 587 mutant bị test bắt; ngưỡng 70 nên đạt, và trước đó 79% (11/11). Điểm giảm nhẹ vì mã Authorization tăng thêm ở P1-15; chưa phân tích từng mutant lọt mới. **Vấn đề thời gian:** các đêm gần đây chạy 1h09, 1h26, 1h51, 1h46, 1h51 trên giới hạn 120 phút, nên mình nâng giới hạn lên 180 phút để một đêm chậm không làm job đỏ giả.
- **`app/Shared` chưa từng có điểm Infection** (51 file, khoảng 2.400 dòng). Thêm `backend/infection.shared.json5` (chỉ `app/Shared`, không giới hạn nhóm test vì mã Shared được mọi nhóm gọi; Infection chọn test theo độ phủ, một luồng vì dùng chung một PostgreSQL, cùng cầu nối Pest) và `.github/workflows/mutation-shared.yml` (tay, mỗi đêm lệch giờ với job kia, và một lần khi hai file đổi; ngưỡng `--min-msi=70` và `--min-covered-msi=70`; giới hạn 240 phút vì chưa biết thời gian thật; log lưu thành artifact `infection-shared`).
- **Chưa đo được ở máy này:** máy Windows không có PCOV (bị chặn), nên Infection chỉ chạy ở CI Linux. Điểm đầu tiên của `app/Shared` sẽ có sau lần chạy đầu ở CI (tự chạy khi đẩy các file này lên). Nếu dưới 70, bước tiếp theo là đọc danh sách mutant lọt trong artifact và bổ sung test, hoặc ghi lý do nếu là mutant tương đương.
- **Số đo và kết luận** sẽ ghi ở đây sau khi có kết quả CI.
