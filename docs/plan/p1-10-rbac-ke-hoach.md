# P1-10 · RBAC - Kế hoạch triển khai

Trạng thái: **kế hoạch đã duyệt, chưa làm**. Mô tả task gốc ở [phase-1-core.md](phase-1-core.md) (mục P1-10). File này chia nhỏ việc, ghi các quyết định đã chốt và rủi ro. Phụ thuộc: P1-08, P1-09 (xong).

## 1. Hiện trạng

- Đã có bảng `roles`, `permissions`, `role_permissions` (kèm `data_scope`), `user_roles` (đều có RLS, khóa ngoại kép `(tenant_id, role_id)`), model `Role`, `Permission`, factory `RoleFactory`, `PermissionFactory`.
- Chưa có: danh sách permission, role hệ thống, bảng nối ở mức model, kiểm tra quyền ở route, cache quyền.
- Đang dùng tạm `tenant_users.is_owner` làm điều kiện "Owner" (Gate `manage-integration-tokens`, P1-09). P1-10 thay bằng quyền thật chỉ bằng cách đổi quy tắc trong Gate.
- Token tích hợp (P1-09) **không đi qua RBAC**: nó dùng `abilities` của token. RBAC chỉ áp cho người (cookie và token mobile).

## 2. Nguyên tắc thiết kế

1. **Nguồn sự thật của permission là mã nguồn** (`PermissionCatalog`), đồng bộ vào bảng `permissions` bằng lệnh idempotent (chạy trong migration và là lệnh riêng khi thêm permission mới). Test bảo đảm catalog và bảng khớp nhau.
2. **Backend kiểm tra quyền ở từng request** (không dựa vào ẩn nút giao diện): middleware `permission:<mã>` và Gate cùng một quy tắc.
3. **Không cache membership dài hạn**: `IdentifyTenant` vẫn kiểm membership ở mỗi request. Chỉ cache *tập quyền đã tính* theo `(tenant, user)`, kèm số phiên bản quyền của tenant; mọi thay đổi vai trò, quyền, gán vai trò, trạng thái membership đều tăng phiên bản nên cache cũ không còn khớp ngay.
4. **Chống leo thang quyền** là yêu cầu cứng, có test riêng (mục 5).
5. Dữ liệu nhạy cảm (`employee.salary`, `employee.contract`, `employee.personal_data`) bị **cắt khỏi response** khi thiếu quyền, không chỉ trả 403 cho cả bản ghi.
6. **Owner suy ra từ `tenant_users.is_owner`**, không lưu dòng trong `user_roles`: người có cờ này có mọi permission ở scope `TENANT`. Role `Owner` trong bảng `roles` chỉ để hiển thị và định danh trên giao diện.

## 3. Các bước nhỏ (mỗi bước có test riêng, commit riêng, CI xanh rồi mới sang bước sau)

| Bước | Nội dung | Kiểm tra chính |
| :-- | :--- | :--- |
| 10.1 | `PermissionCatalog` (mã, có hỗ trợ `data_scope` hay không, role hệ thống mặc định có quyền này) + đồng bộ vào `permissions`; model bảng nối (`RolePermission`, `UserRole`); quan hệ Role-Permission-User trong module Authorization | catalog khớp bảng; đồng bộ chạy lại không đổi gì; permission bị xóa khỏi catalog xử lý rõ (đánh dấu, không xóa âm thầm); RLS `role_permissions`, `user_roles` vẫn xanh |
| 10.2 | Role hệ thống mỗi tenant (Owner, Admin, Member): use case `ProvisionSystemRoles` (P1-12 gọi khi tạo tenant) và lệnh `authorization:provision-system-roles` cho tenant có sẵn; bất biến `is_system` (không xóa, không đổi `code`); quyền mặc định chỉ cấp khi tạo role hoặc khi permission mới xuất hiện | tạo lặp lại không nhân đôi; xóa/đổi role hệ thống bị từ chối; quyền tenant đã bỏ không bị cấp lại |
| 10.3 | `PermissionChecker` (contract ở `Shared\\Contracts`, cài đặt ở Authorization), tính quyền hiệu lực của một người trong tenant (Owner theo `is_owner`; người khác hợp nhiều role, lấy `data_scope` rộng nhất), cache theo phiên bản; Gate theo catalog; middleware `permission:`; chuyển Gate `manage-integration-tokens` sang `integration_token.manage` | tính đúng khi nhiều role; Owner có cả permission mới thêm; cache bị vô hiệu ngay khi đổi vai trò, quyền, gán, membership; qua PgBouncer; số truy vấn cố định mỗi request (không N+1) |
| 10.4 | API role: `GET/POST /roles`, `GET/PATCH/DELETE /roles/{id}`, `PUT /roles/{id}/permissions` (kèm `data_scope`) | CRUD đúng quyền; role tenant khác trả 404; xóa role đang được gán trả 409 `role_in_use`; `data_scope` ngoài danh sách, hoặc gửi cho permission không hỗ trợ scope, trả 422; luật sửa role ở mục 5 |
| 10.5 | Gán role: `PUT /members/{user}/roles` (hoặc `POST/DELETE`); luật chống leo thang | xem mục 5 |
| 10.6 | Cắt trường nhạy cảm: cơ chế (lớp cha `GuardedResource` cho API Resource thay cho trait, xem bằng chứng; khai báo trường nào cần permission nào) + test kiến trúc (Resource có trường nhạy cảm phải khai báo quyền) | role thiếu `employee.salary.view` thì response **không có** trường lương (thử bằng Resource mẫu trong test, vì module Employee ở P2) |
| 10.7 | Ma trận role x permission (mỗi ô một ca), kiểm tra chéo cả 3 loại client, Infection, tài liệu, OpenAPI | xem mục 6 |

## 4. Danh sách permission

Quy ước `<đối tượng>.<hành động>`. Phase 1 chỉ gắn vào endpoint thật đã có hoặc sắp có:

- Workspace và thành viên: `workspace.view`, `workspace.update`, `member.view`, `member.invite`, `member.update`, `member.remove`.
- Vai trò: `role.view`, `role.create`, `role.update`, `role.delete`, `role.assign`.
- Token tích hợp: `integration_token.manage`.
- Chuẩn bị cho Phase 2 (khai báo ngay để P1-11 và seed role dùng): `department.view/create/update/delete`, `employee.view/create/update/delete`, và ba cặp nhạy cảm `employee.salary.view/update`, `employee.contract.view/update`, `employee.personal_data.view/update`.
- Audit (P1-12): `audit.view`.
- Workspace dự án (P3-01): `project_workspace.create` (có hoặc không), `project_workspace.view/update/delete/manage_members` (scope `PARTICIPANT` hoặc `TENANT`). Mặc định: Admin cả năm ở `TENANT`, Member bốn quyền dữ liệu ở `PARTICIPANT`, không có `create`. Tên `workspace.*` đã dùng cho hồ sơ tenant ở trên.
- Project (P3-02): `project.create/view/update/delete/manage_members`, đều là quyền dữ liệu (scope `PARTICIPANT` hoặc `TENANT`; tạo project hỏi scope trên workspace đích). Mặc định: Admin cả năm ở `TENANT`, Member cả năm ở `PARTICIPANT` (với `PARTICIPANT`, sửa và quản lý người cần `MANAGER` của project hoặc `OWNER` của workspace; tạo cần `OWNER`/`MEMBER` của workspace).
- Task (P3-03): `task.create/view/update/delete`, đều là quyền dữ liệu (scope `OWN`, `PARTICIPANT` hoặc `TENANT`). Mặc định: Admin cả bốn ở `TENANT`, Member cả bốn ở `PARTICIPANT` (dưới `TENANT`, `VIEWER` của project chỉ xem, `MEMBER` chỉ xoá task mình tạo). Giao việc, đổi trạng thái và gắn nhãn dùng `task.update`; nhãn của project dùng `project.view` và `project.update`.

**Hai quy tắc của catalog:**

1. **Chỉ quyền dữ liệu nghiệp vụ có `data_scope`** (`department.*`, `employee.*`: `OWN`, `DEPARTMENT`, `TENANT`). Quyền hệ thống và cấu hình (`workspace.*`, `member.*`, `role.*`, `integration_token.*`, `audit.*`) chỉ có hoặc không; gửi `data_scope` cho chúng trả 422.
2. **Tôn trọng tùy biến của tenant khi nâng cấp:** catalog khai báo quyền nào mặc định thuộc Admin hay Member; đồng bộ chỉ cấp quyền mặc định khi tạo role hệ thống hoặc khi permission **hoàn toàn mới** xuất hiện. Quyền mà tenant đã chủ động bỏ khỏi role thì không bao giờ tự cấp lại.

## 5. Luật chống leo thang quyền (đều có test)

1. Không tự gán hoặc sửa role của chính mình; **không sửa role mà mình đang giữ**.
2. Chỉ gán được role mà **mọi permission của role đó người gán đều có**, và không gán `data_scope` rộng hơn scope của chính mình cho permission đó. Cùng luật khi **sửa quyền của role**: không thêm vào role permission (hoặc scope) mà mình không có.
3. Role Owner **không gán, không gỡ qua API** (không có dòng trong `user_roles`); chỉ đổi qua quy trình chuyển quyền sở hữu workspace sau này.
4. Role Admin **chỉ Owner sửa được**. Role Member và role tùy chỉnh: người có `role.update` sửa được, kèm luật 1 và 2.
5. Chỉ gán role cho người là thành viên `ACTIVE` của chính tenant (role tenant A không gán được cho user tenant B; khóa ngoại kép và RLS là lớp thứ hai).
6. Role hệ thống (Owner, Admin, Member) không xóa được, không đổi `code`; quyền của Owner không sửa được.

## 6. Kiểm chứng

- **Ma trận**: dataset role (Owner, Admin, Member, một role tùy chỉnh) x permission, mỗi ô một ca trả 200 hoặc 403 đúng, qua route thử gắn từng permission.
- Đổi quyền xong gọi lại thì kết quả đổi ngay (cache bị vô hiệu), cả khi đổi qua một request khác.
- Không rò giữa tenant: role, gán role, cache quyền của tenant A không ảnh hưởng tenant B.
- Cookie, token mobile qua RBAC; token tích hợp qua `abilities` và **không** hưởng quyền của người tạo.
- `rls` cho `roles`, `role_permissions`, `user_roles`; `tenant`, `auth`, `contract` xanh; OpenAPI cho các endpoint mới.
- Làm hỏng có chủ đích như các task trước; so **số test CI với máy local**.
- **Infection ≥ 70% cho lớp phân quyền**: chỉ chạy ở CI (máy này không có PCOV/Xdebug), ở workflow riêng `.github/workflows/mutation.yml` (không chạy mỗi lần push): chạy tay (`workflow_dispatch`, có ô nhập ngưỡng) và một lần khi chính file workflow hoặc `backend/infection.authorization.json5` đổi. Chỉ quét `app/Modules/Authorization`, chỉ test nhóm `rbac`, một luồng (các test dùng chung một PostgreSQL). Lần đầu đo (ngưỡng 0); thấp hơn 70% thì viết thêm test ở 10.7 cho tới khi đạt, rồi đặt ngưỡng 70 vào workflow; P1-10 chỉ "Xong" sau đó. **Kết quả (11/11/2026): 79%, ngưỡng 70 đã bật; chi tiết ở bằng chứng P1-10.**
- **Không gỡ Owner cuối cùng**: không áp dụng ở P1-10. Owner suy ra từ cờ `tenant_users.is_owner`, không phải role gán được; không có API nào đổi cờ này (chuyển quyền sở hữu là việc sau), nên không có đường nào để gỡ.
- **Ghi quyền không qua sự kiện của model**: test kiến trúc `RbacWriteRulesTest` cấm ghi thẳng vào `roles`, `role_permissions`, `user_roles` (query builder, SQL thô, xoá/sửa hàng loạt qua model, `*Quietly`, `withoutEvents`, đổi quyền của role qua quan hệ) ngoài các model, `SyncPermissions` và `ManageRoles`/`ProvisionSystemRoles`.

## 7. Quyết định đã chốt với user

1. **Owner**: bất biến (không xóa, không đổi `code`, không sửa quyền), luôn có mọi permission ở scope `TENANT`, suy ra từ `is_owner` (nguyên tắc 6). **Admin, Member**: role hệ thống (`is_system = TRUE`), không xóa, không đổi `code`, sửa được permission và `data_scope`; Admin chỉ Owner sửa được (mục 5, luật 4). Mặc định: Admin có mọi permission scope `TENANT`; Member có quyền xem cơ bản scope `OWN`.
2. **Danh sách permission**: như mục 4, kèm hai quy tắc của catalog.
3. **`is_owner` là nguồn sự thật duy nhất**; Owner không có dòng `user_roles`, nên không thể lệch giữa cờ và role; permission mới tự áp cho Owner.
4. **Tenant có sẵn**: lệnh `authorization:provision-system-roles`, idempotent, chạy lại an toàn.
5. **Infection chỉ chạy ở CI** (ban đầu báo cáo, sau áp ngưỡng ≥ 70%); máy dev dựa vào Pest và làm hỏng có chủ đích.

## 8. Rủi ro đã thấy

- Tính quyền theo từng request có thể thành N+1; cần cache theo phiên bản và đo số truy vấn.
- Cache và phiên bản có thể lệch nếu một đường ghi quên tăng phiên bản: đặt việc tăng phiên bản ở một nơi (use case ghi, không ở controller) và có test kiến trúc cho mọi nơi ghi vào `user_roles`, `role_permissions`, `roles`, `tenant_users`.
- Đổi `is_owner` (chuyển quyền sở hữu, sau này) cũng phải tăng phiên bản quyền.
- Infection chậm; giới hạn phạm vi và chạy riêng.
