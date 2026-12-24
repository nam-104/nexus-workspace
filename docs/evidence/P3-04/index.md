# Bằng chứng P3-04 · API Kanban

Trạng thái: **Xong (24/12/2026).** Vào `main` bằng fast-forward ở `08d819e`; CI `main` run **51509468989** xanh (Pest 2498 test, 14281 assertion; e2e với backend thật xanh; các job frontend khác được bỏ qua vì không đổi frontend). Nhánh `feature/p3-04-kanban` (từ `main` ở `39e23c1`) đã xoá. Mỗi bước một commit: 4.1 `1e0ce86` (bảng, vị trí thẻ), 4.2 `6f3d38f` (API cột), 4.3 `ef16365` (kéo thẻ); bước 4.4 (ca tấn công, test đua, tài liệu, bằng chứng) là commit cuối.

## Làm gì

- **Bảng `project_columns`** (migration `2026_12_24_000001_create_project_columns_table.php`, khớp `docs/database/schema_core_identity.sql`) và ba cột `tasks.column_id`, `tasks.position`, `tasks.board_version`. Mỗi cột gắn một `status`; FK ghép `(tenant_id, project_id, column_id, status)` để CSDL ép task nằm đúng cột của project mình và đúng trạng thái. Vị trí thẻ duy nhất trong cột, chỉ tính task còn sống.
- **Dữ liệu cũ:** migration tạo 5 cột mặc định cho mọi project (kể cả lưu trữ, đã xoá mềm) và xếp task theo số, lần lượt trong ngữ cảnh từng tenant, không tắt `FORCE RLS`. Sót task nào thì `SET NOT NULL` làm migration dừng.
- **API** (module Project, 6 route): `GET|POST /api/v1/projects/{project}/columns`, `PUT .../columns/order`, `PATCH|DELETE .../columns/{column}`, `POST /api/v1/tasks/{task}/move`. `GET /tasks` thêm `filter[column_id]`, `sort=position`; task trả thêm `column_id`, `position`, `board_version`.
- **Mã lỗi:** 409 `project_column_name_taken`, `project_column_limit`, `project_column_last_of_status`, `project_column_not_empty`, `project_columns_changed`, `task_move_conflict`, `project_archived`; 422 `project_column_target_invalid`, `task_column_invalid`, `task_anchor_invalid`.
- **Audit:** `project_column.created|updated|deleted`, `project.columns_reordered`, `task.moved`.
- **Luật (đã chốt với user):**
  - Cột mặc định: Cần làm, Đang làm, Đang duyệt, Hoàn thành, Đã huỷ. Tối đa 20 cột mỗi project; `status` của cột không đổi sau khi tạo; mỗi `status` luôn còn ít nhất một cột.
  - Xoá cột còn task phải chỉ định `?target_column_id=` cùng `status`. Thẻ sống xếp sau thẻ của cột đích, giữ thứ tự; task đã xoá mềm đi theo, hoặc sang cột đầu còn lại cùng `status`. Ghi một audit cho cột, không ghi cho từng task.
  - Quản lý cột theo `project.update`, xem theo `project.view`; kéo thẻ theo `task.update` với đúng luật vai trò của P3-03. Không có quyền mới.
  - Kéo thẻ gửi `after_task_id` (`null` là đầu cột) và `board_version` đã thấy. Thẻ mốc phải nằm trong tầm `task.view` của người kéo; vị trí tính trên mọi thẻ sống của cột, kể cả thẻ người có scope `OWN` không thấy.
  - `board_version` chỉ tăng khi thẻ đổi chỗ, nên sửa tiêu đề không gây xung đột. Đổi thứ tự trong cột không ghi audit và không đổi `updated_at`; sang cột khác thì có cả hai.
  - Tạo task: cuối cột `TODO` đầu tiên. Đổi `status` bằng `/status`: cuối cột đầu tiên của `status` mới. Task con là thẻ riêng.
- **Thứ tự:** số nguyên thưa cách nhau 1024, chèn giữa lấy trung bình; hết chỗ thì đánh số lại cả cột bằng các số lớn hơn số lớn nhất đang dùng, nên không đụng chỉ mục duy nhất.
- **Khoá:** mọi thao tác đặt vị trí thẻ và đổi cột khoá project `FOR UPDATE` trước, rồi tới task. Đổi `status` vì vậy chuyển từ `FOR SHARE` (P3-03) sang `FOR UPDATE`; sửa trường khác và giao việc vẫn `FOR SHARE`.

## Danh sách bắt buộc mục 6

**Thành phần trong `Shared/`:** không thêm, không sửa.

**Module:**
- [x] Đặt trong module `Project`; blueprint đã sửa (cột Kanban không thuộc `Work`): kéo thẻ là sửa `tasks` dưới khoá của `projects`.
- [x] Dùng module khác chỉ qua `Shared\Contracts`; Deptrac và test kiến trúc xanh.
- [x] Controller mỏng; nghiệp vụ và transaction ở `ManageColumns`, `MoveTask`, `ManageTasks`; phạm vi và vai trò ở `TaskAccess`, `ProjectAccess`; validation request tách khỏi validation nghiệp vụ.
- [x] Không thêm Repository, DTO, Interface hay `Base*`. `ProjectBoard` là service có bốn nơi dùng (tạo project, tạo và đổi trạng thái task, quản lý cột, kéo thẻ).

**Bảng mới có `tenant_id`:**
- [x] `tenant_id NOT NULL`, FK tới `tenants`, `UNIQUE (tenant_id, id)`; composite FK tới `projects` và từ `tasks` (`ConstraintsTest`, `ProjectBoardSchemaTest`).
- [x] RLS bật, `FORCE`, có policy (`RowLevelSecurityTest`); `BelongsToTenant` trên model.
- [x] Cột xoá cứng; tên duy nhất trong project, không phân biệt hoa thường.
- [x] Migration có `down()`, thử lùi rồi chạy lại trên dữ liệu nhiều tenant (`ProjectBoardSchemaTest`, `MigrationLifecycleTest`); tài liệu schema khớp (`SchemaMatchesReferenceTest`).
- [x] `ProjectFactory` tạo sẵn 5 cột, `TaskFactory` xếp thẻ vào cột (`FactoriesTest`), nên dữ liệu mẫu có bảng Kanban (`SeederTest`). Không có factory riêng cho cột.
- [x] Mọi khoá ngoại có chỉ mục (`ForeignKeyIndexTest`); `idx_tasks_column` phủ cả task đã xoá mềm. Không có cột Confidential hay Sensitive.

**Endpoint mới (6 route):**
- [x] Quét chéo tenant cả 6 route; header tenant giả và id của tenant khác ở `AttackScenariosTest`.
- [x] Không nhận `tenant_id`, `id`, `project_id`, `position` từ client; `column_id`, `position`, `board_version` gửi khi tạo hoặc sửa task bị bỏ qua.
- [x] Lọc và sắp xếp qua whitelist; danh sách cột phân trang, 20 cột vừa một trang mặc định.
- [x] Ma trận 6 route theo 9 loại người (`RbacMatrixTest`); test 401/403/404/409/422; có trong OpenAPI và `ApiContractTest`.
- [x] Đọc thẻ của một cột đi qua chỉ mục dưới RLS (`EXPLAIN` trong `TaskMoveApiTest`).

**Tác vụ nền, màn hình mới:** không có (giao diện thuộc P3-12).

## Đồng thời

`BoardRaceTest` chạy **4 tiến trình PHP thật** trên cùng một bảng, cùng xuất phát nhờ một advisory lock:

- **Cùng kéo 25 thẻ với cùng `board_version`:** mỗi thẻ đúng một tiến trình thắng, ba tiến trình kia nhận `task_move_conflict`.
- **Trộn kéo thẻ, tạo task, sửa tiêu đề, xếp lại cột (160 thao tác):** không mất thẻ, không trùng số hay vị trí, tổng `board_version` tăng đúng bằng số lượt kéo mà các tiến trình ghi nhận.

Lặp 20 lần liên tiếp trên máy local: 20/20 xanh. Test gọi thẳng use case, mỗi thao tác một transaction, không đi qua HTTP. `TaskConcurrencyTest` chứng minh riêng thao tác nào chờ thao tác nào.

## Lỗi tìm được trong lúc làm

Sau khi đánh số lại cột, thẻ đang kéo trong bộ nhớ vẫn giữ vị trí cũ. Nếu vị trí mới tính ra trùng số cũ đó, Eloquent coi như không đổi và không ghi, API vẫn trả 200 mà thẻ nằm sai chỗ. Đã sửa ở `ProjectBoard::placeAfter` (đọc lại thẻ), giữ bằng ca "around a step" trong `TaskMoveApiTest`.

## Điều lệch hoặc giới hạn cần nhớ

- **P3-07 (activity log):** kéo sang cột khác `status` chỉ ghi `task.moved`, không ghi thêm `task.status_changed`; muốn đủ lịch sử trạng thái phải đọc cả hai. Xoá cột không ghi audit theo từng task.
- **Các lượt kéo và đổi trạng thái trong cùng project chờ nhau.** Chưa đo với nhiều người dùng thật.
- **Chưa đo trên dữ liệu lớn:** đọc thẻ của cột, đánh số lại cột có rất nhiều thẻ; rà ở P3-15.
- **`filter[column_id]` nên gửi kèm `filter[project_id]`**, vì chỉ mục bắt đầu bằng `(tenant_id, project_id)`.
- **`position` của thẻ khác có thể đổi** sau một lượt kéo (đánh số lại), thứ tự thì không. Giao diện chỉ nên dùng nó để sắp xếp.
- **Giới hạn số thẻ mỗi cột (WIP)** chưa làm, ở backlog.
- **Infection** không phải điều kiện của task này; `infection.tasks.json5` đã thêm `Application/Columns` cho lần chạy sau.

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Schema/ProjectBoardSchemaTest.php` (mới) | điền dữ liệu cũ, FK kèm `status`, vị trí, tên cột | 8 |
| `tests/Auth/TaskBoardPlaceTest.php` (mới) | chỗ của task khi tạo và khi đổi trạng thái | 3 |
| `tests/Auth/ProjectColumnApiTest.php` (mới) | API cột: vai trò, tên, giới hạn, thứ tự, xoá, khoá | 32 |
| `tests/Auth/TaskMoveApiTest.php` (mới) | kéo thẻ, đánh số lại, scope `OWN`, xung đột, danh sách theo cột | 39 |
| `tests/Auth/BoardRaceTest.php` (mới) | 4 tiến trình cùng đổi một bảng | 2 |
| `tests/Auth/AttackScenariosTest.php` | header tenant giả, id của tenant khác, mass assignment, leo quyền, SQL | +12 |
| `tests/Auth/CrossTenantRouteSweepTest.php` | 6 route, quét thêm bảng `project_columns` | +6 |
| `tests/Contract/ApiContractTest.php` | 6 endpoint và mọi status đã khai | +1 |
| `RbacMatrixTest`, `TaskConcurrencyTest`, `TaskApiTest`, `ConstraintsTest`, `RowLevelSecurityTest` | thêm route, thao tác, ràng buộc | (sửa) |

**Kết quả (24/12/2026, máy local):** 1029 ca của các bộ liên quan qua hết trong hai lượt (393 ca kiểm chéo, kiến trúc, hợp đồng, đua; 636 ca `tests/Schema`, task, cột, nhãn); `composer lint` sạch. Pest đầy đủ để CI chạy (user chốt từ P3-04). Không đụng frontend.

## Làm hỏng có chủ đích

Mỗi lần sửa một chỗ trong mã, chạy lại test liên quan, rồi trả mã về như cũ. 41 phép, cuối cùng đều bị bắt; hai phép lọt ở lượt đầu và đã được bổ sung test (thứ tự thẻ khi xoá cột, đánh số lại từ 0).

| Bước | Số phép | Ví dụ |
| :-- | :-: | :-- |
| 4.1 | 9 | điền dữ liệu không có ngữ cảnh tenant; bỏ sót project đã xoá; FK không kèm `status`; đổi trạng thái chỉ khoá `FOR SHARE` |
| 4.2 | 11 | bỏ lại task đã xoá mềm; đích khác `status`; đổi cột không khoá project; nhận thứ tự cũ |
| 4.3 | 14 | chỉ xét thẻ người kéo nhìn thấy; nhận phiên bản cũ; nhận mốc ngoài tầm nhìn; không đọc lại thẻ sau khi đánh số |
| 4.4 | 7 | kéo thẻ không khoá project, chỉ khoá `FOR SHARE`, hay không đọc lại task (test đua bắt); tạo task không khoá project; route chỉ hỏi quyền xem |
