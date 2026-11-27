# Kế hoạch P2-01 · API phòng ban (cây)

Trạng thái: **xong local (27/11/2026), chờ CI** (bằng chứng: [../evidence/P2-01/index.md](../evidence/P2-01/index.md)). Kế hoạch được user duyệt 27/11/2026. Nằm trong [phase-2-organization.md](phase-2-organization.md); phụ thuộc Gate P1 (làm trên nhánh `feature/p2-01-departments` từ `main`, merge sau khi Gate P1-16 đóng và tag `v0.1.0`). Quy chuẩn: [00-nguyen-tac-va-kiem-thu.md](00-nguyen-tac-va-kiem-thu.md) mục 6, [api-conventions.md](../architecture/api-conventions.md).

## 1. Mục tiêu và phạm vi

Hiện chỉ có `GET /departments` (phẳng, phân trang, lọc theo scope `department.view`). P2-01 thêm phần ghi và một endpoint cây cho module Organization: tạo, sửa tên/mã, chuyển cha, xoá mềm, trả cả cây. Làm tiền đề cho nhân viên (P2-03) và màn hình phòng ban (P2-09).

- **Không làm:** luồng chuyển nhân viên khi xoá (nhân viên chưa có API, P2-03); khôi phục phòng ban đã xoá; sắp xếp thứ tự thủ công giữa các nút cùng cấp; giao diện (P2-09).
- **Không được xảy ra (anti-goal):** vòng trong cây dù hai request chạy đồng thời; người có scope hẹp đẩy nhánh ra ngoài phạm vi của chính mình hoặc tạo nút gốc; viết lại truy vấn con cháu thay vì dùng `DepartmentTree`.

## 2. Đã chốt với user (27/11/2026)

1. **Phương án B cho scope khi ghi.** Quyền ghi theo `data_scope` của từng quyền, dùng `DataScopeFilter::covers()` có sẵn:
   - `create`: `parent_id` bắt buộc với scope hẹp và phải nằm trong phạm vi; nút gốc (`parent_id = null`) chỉ cho scope `TENANT`.
   - `update` (tên, mã), `delete`: nút phải nằm trong phạm vi.
   - `move`: cả nút nguồn lẫn cha đích phải nằm trong phạm vi; chuyển lên gốc chỉ cho `TENANT`.
   - Ngoài phạm vi trả **403 `forbidden`**.
2. **Giữ cây không vòng bằng khoá tư vấn (`pg_advisory_xact_lock`) theo workspace** (khoá `departments:<tenant>`, cùng mẫu `ManageRoles` và `AssignRoles`). **Mọi** thao tác đổi cấu trúc (`create` có cha, `move`, `delete`) lấy cùng khoá rồi mới kiểm tra và ghi, để ca "vừa thấy không còn con thì có request khác tạo con" cũng bị chặn. Đã so với khoá dòng `FOR UPDATE` trên chuỗi tổ tiên (nhiều khoá, dễ deadlock) và trigger ở DB (lệch `schema_core_identity.sql`, lỗi nghèo): loại cả hai.
3. **Chuyển cha là endpoint riêng** `POST /departments/{id}/move` (body `parent_id`, `null` = lên gốc). Sửa tên/mã (`PATCH /departments/{id}`) không lấy khoá cây, không chạy CTE; audit tách `department.updated` và `department.moved`.
4. **Xoá = xoá mềm, chỉ khi rỗng:** còn phòng ban con chưa xoá thì 409 `department_has_children`; còn nhân viên chưa xoá thì 409 `department_has_employees`. Không làm luồng chuyển nhân viên ở task này.
5. **`name` và `code` sửa được** (khác vai trò, vì mã phòng ban dùng cho nhập CSV ở P2-08 và có thể phải đổi); `code` vẫn duy nhất theo workspace trong số phòng ban chưa xoá (chỉ mục `uq_departments_code` có sẵn).
6. **Cha đã xoá mềm hoặc của workspace khác coi như không tồn tại.**

Điểm mình tự quyết (bạn sửa nếu không đồng ý): mã lỗi theo quy ước mục 3 của api-conventions: 422 cho dữ liệu hoặc quy tắc không thoả, 409 cho xung đột với trạng thái hiện tại, 403 cho ngoài phạm vi, 404 cho nút không có hoặc ngoài workspace.

### Thứ tự kiểm tra (user chốt 27/11/2026)

1. Nút `{id}` không tồn tại, đã xoá mềm hoặc thuộc workspace khác: **404**, luôn trước hết.
2. Nút thuộc workspace nhưng ngoài scope của quyền: **403**.
3. Với `create` và `move`: `parent_id` không tồn tại, đã xoá mềm hoặc thuộc workspace khác: **422**; `parent_id` tồn tại cùng workspace nhưng ngoài scope: **403**; nút gốc mà người gọi không có scope `TENANT`: **403**.
4. Sau đó mới đến luật nghiệp vụ: vòng (422), mã trùng (409), còn con hoặc nhân viên (409).

## 3. Endpoint

| Phương thức, đường dẫn | Quyền | Ghi chú |
| :-- | :-- | :-- |
| `GET /departments` | `department.view` | Có sẵn, không đổi. |
| `GET /departments/tree` | `department.view` | Cây lồng nhau, không phân trang; chỉ nút trong scope. Mỗi nút: `id`, `parent_id`, `name`, `code`, `children[]`, nút cùng cấp sắp theo `name`. Với scope hẹp, nút có `parent_id = null` **hoặc cha không nằm trong tập được xem** thành gốc của cây trả về. Một truy vấn (lọc scope bằng `DataScopeFilter`), dựng cây trong PHP; số truy vấn cố định. |
| `POST /departments` | `department.create` | Body `name`, `code`, `parent_id` (nullable). 201 trả nút mới. |
| `PATCH /departments/{id}` | `department.update` | Body `name` và/hoặc `code`. |
| `POST /departments/{id}/move` | `department.update` | Body `parent_id` (nullable). Từ chối chuyển vào chính nó hoặc con cháu của nó: 422 `department_cycle` (dùng `DepartmentTree::subtreeIds` của chính nút, không viết CTE mới). Luôn trả **200** kèm nút phòng ban (kể cả khi cha mới trùng cha cũ: không đổi gì và không ghi audit), để OpenAPI, test hợp đồng và frontend P2-09 dùng một kiểu response. |
| `DELETE /departments/{id}` | `department.delete` | 204; xem chốt số 4. |

Route nằm sau `auth:sanctum`, `human`, `tenant` như `GET /departments` (token tích hợp không dùng). Tên route và mô tả OpenAPI qua Scribe; nhóm `Departments`.

**Kiểm tra dữ liệu vào:** `name` bắt buộc, chuỗi, tối đa 255, không ký tự điều khiển; `code` bắt buộc khi tạo, quy ước giống mã hiện có (`^[A-Z0-9][A-Z0-9_-]{0,49}$`, chữ hoa; **Mình quyết**, bạn sửa nếu muốn cho chữ thường), duy nhất (409 `department_code_taken`; chỉ mục `uq_departments_code` là lưới an toàn cuối, bắt `23505`); `parent_id` là UUID.

## 4. Thiết kế kỹ thuật

- **Lớp ứng dụng** `ManageDepartments` (`Organization/Application/Departments/`, mẫu `ManageRoles`): `create`, `rename`, `move`, `delete`, mỗi cái một transaction; thao tác đổi cấu trúc mở đầu bằng `pg_advisory_xact_lock(hashtext('departments:<tenant>'))`; mọi thao tác ghi `AuditLogger::record('department.created|updated|moved|deleted', 'department', id, cũ, mới)` trong cùng transaction.
- **Kiểm scope:** controller gọi `DataScopeFilter::covers(request, 'department.update', record)`; với `create`/`move` kiểm cha đích (hoặc nút gốc: chỉ khi người gọi có `TENANT` cho quyền đó). Thêm phương thức tường minh `DataScopeFilter::coversTenant(Request $request, string $permission): bool` (user chốt 27/11), không suy từ một bản ghi gốc ảo; dùng lại được cho `positions`, `teams`. Test thuộc tính giữ ba đường (lọc truy vấn, `covers`, `coversTenant`) khớp nhau.
- **Chống vòng:** sau khi lấy khoá, `subtreeIds($id)` của nút nguồn; nếu chứa `parent_id` đích thì 422 `department_cycle`. Cha đích phải tồn tại, chưa xoá, cùng workspace (TenantScope + RLS làm phần "cùng workspace").
- **Xoá:** kiểm `exists` phòng ban con chưa xoá và nhân viên chưa xoá có `department_id` = nút, dưới khoá, rồi soft delete. Khoá chỉ che các thao tác đổi cấu trúc: một nhân viên gán vào phòng ban vừa lúc xoá là việc của P2-03, FK `fk_employees_department` vẫn giữ nhất quán (xoá mềm không đụng FK), nên **P2-03 phải kiểm phòng ban chưa xoá khi gán** (ghi vào kế hoạch P2-03).
- **Tài nguyên:** `DepartmentResource` giữ trường hiện có (`id`, `parent_id`, `name`, `code`, `created_at`); thêm `DepartmentTreeResource` cho cây.
- **Không cần migration:** schema đã có composite FK cha, chỉ mục mã một phần, chỉ mục `(tenant_id, parent_id)`.
- **Quyền mặc định của role hệ thống** (`department.create/update/delete` cho Admin, scope `TENANT`) đã có trong `PermissionCatalog`; kiểm bằng ma trận ở bước 1.4, không đổi catalog.

## 5. Các bước

| Bước | Nội dung | Kiểm tra |
| :-- | :-- | :-- |
| 1.1 | `ManageDepartments`: tạo, sửa, chuyển, xoá + khoá tư vấn + audit; phương thức kiểm scope `TENANT`; endpoint ghi và `GET /departments/tree`; OpenAPI | Pest nhóm `auth`, `tenant`, `rbac`, `scope`, `contract`; Pint, PHPStan, Deptrac |
| 1.2 | Test nghiệp vụ: CRUD đúng; chuyển cha tạo vòng bị từ chối (cả chuyển vào chính nó và vào con cháu); mã trùng 409, mã đã xoá mềm tạo lại được; xoá chặn khi còn con hoặc nhân viên; cây nhiều tầng đúng thứ tự | `db`, `tenant` |
| 1.3 | Scope B: ma trận `TENANT`/`DEPARTMENT`/`OWN` x create/update/move/delete (gốc, ngoài phạm vi, đích ngoài phạm vi, nguồn ngoài phạm vi); scope `DEPARTMENT` vẫn đúng sau khi chuyển cây (người dùng mất quyền xem nhánh vừa đẩy ra ngoài); cây trả gốc ảo đúng ở scope hẹp | `scope`, `rbac` |
| 1.4 | Đồng thời và bảo mật: hai request chuyển chéo `A→B`, `B→A` không bao giờ tạo vòng (hai kết nối thật); tạo con dưới nút đang bị xoá; IDOR (id phòng ban của workspace khác: 404, cha ở workspace khác: 422); route sweep chéo tenant có thêm 4 route; ma trận quyền; audit từng thao tác; số truy vấn của `/tree` cố định khi cây lớn | `sec`, `rls`, `tenant`, `contract` |
| 1.5 | Ca hợp đồng so từng trường của dòng cho endpoint mới; làm hỏng có chủ đích (bỏ khoá, bỏ kiểm vòng, bỏ kiểm scope thì test phải đỏ); đo `/tree` trên `nexus_perf` (1.365 phòng ban) ; cập nhật tài liệu kiến trúc và `phase-2-organization.md`, bằng chứng `docs/evidence/P2-01/` | toàn bộ `pest`, lint |

Mỗi bước: lint, test, kiểm tra vi phạm có chủ đích, hỏi user trước khi commit, so kết quả CI với local (sau khi CI chạy lại được).

## 6. Rủi ro và điều cần theo dõi

- **Khoá tư vấn xếp hàng** các thao tác đổi cấu trúc trong một workspace: chấp nhận vì cây ít sửa; đo thời gian giữ khoá ở bước 1.5.
- **`GET /departments/tree` không phân trang:** ổn ở vài nghìn nút (đo ở 1.5); nếu một workspace vượt xa, thêm giới hạn hoặc tải theo nhánh (ghi backlog, không làm trước).
- **Xoá chỉ chắc chắn với nhân viên khi P2-03 kiểm phòng ban chưa xoá lúc gán** (xem mục 4).
- **Thống kê của CSDL:** `RecursiveDepartmentTree` cần thống kê hiện hành sau khi nạp hàng loạt (đã ghi ở P1-11); không ảnh hưởng thao tác thường ngày.
- **Merge:** nhánh này chỉ đụng `Organization`, `routes`, test và `docs/plan`; có thể conflict nhẹ ở `ApiContractTest.php` và `backlog.md` với hai nhánh đang chờ (`feature/members-search`, `feature/contract-list-fields`).
