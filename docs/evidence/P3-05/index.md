# Bằng chứng P3-05 · Sprint

Trạng thái: **Xong (25/12/2026).** CI `main` ở `45bb3d6` ([lượt 51700872347](https://github.com/nam-104/nexus-workspace/actions/runs/51700872347)) xanh (Pest 2690 test, 15718 assertion; e2e với backend thật 167; các job frontend khác được bỏ qua vì không đổi frontend). CI đầu tiên trên `main` (`436061c`, [lượt 51549262861](https://github.com/nam-104/nexus-workspace/actions/runs/51549262861)) đỏ 2 trong 2652 ca vì tên múi giờ cũ; đã sửa ở `9e5509e` (xem "Lỗi tìm được"). CI của bản sửa đó ([lượt 51560141940](https://github.com/nam-104/nexus-workspace/actions/runs/51560141940)) còn đỏ 1 trong 2677 ca (`CET`); đã sửa ở `b7a6d3f`. Hai nhánh `feature/p3-05-sprints` (từ `main` ở `cf2e689`) và `fix/p3-05-timezone` đã xoá. Mỗi bước một commit: 5.1 `8026a07` (bảng), 5.2 `d251785` (API sprint), 5.3 `7c0da57` (đưa task vào sprint, lọc, đóng sprint), 5.4 `fc6bb8d` (sự kiện và burndown); bước 5.5 (ca tấn công, test đua, dữ liệu mẫu, tài liệu, bằng chứng) là commit cuối. Hai bản sửa lỗi có từ trước nằm trong commit riêng trên cùng nhánh: `5621c5f`, `bbb62be` (xem "Lỗi tìm được").

## Làm gì

- **Bảng `sprints`, `sprint_task_events` và cột `tasks.sprint_id`** (migration `2026_12_24_000002_create_sprints_tables.php`, khớp `docs/database/schema_core_identity.sql`). CSDL tự giữ ba luật: mỗi project một sprint `ACTIVE`; ngày của các sprint chưa đóng trong một project không chồng lấp (`EXCLUDE USING gist`, extension `btree_gist`); task chỉ vào sprint của project mình (FK ghép).
- **API** (module Project, 8 route) dưới `/api/v1/projects/{project}/sprints`: `GET|POST /`, `GET|PATCH|DELETE /{sprint}`, `POST /{sprint}/start`, `POST /{sprint}/complete`, `GET /{sprint}/burndown`. `POST|PATCH /tasks` nhận `sprint_id`; `GET /tasks` thêm `filter[sprint_id]` (id, hoặc `none` cho backlog); task trả thêm `sprint_id`.
- **Mã lỗi:** 409 `sprint_dates_overlap` (kèm sprint đang vướng), `sprint_already_active`, `sprint_not_planned`, `sprint_not_active`, `sprint_start_date_locked`, `sprint_completed`, `project_archived`; 422 `sprint_dates_invalid`, `sprint_target_invalid`, `task_sprint_invalid`.
- **Audit:** `sprint.created|updated|started|completed|deleted`; đổi sprint của task nằm trong `task.updated`, có cả id và tên sprint.
- **Luật (đã chốt với user):**
  - Dài 1 đến 90 ngày, tính cả hai đầu. Bắt đầu sớm hay muộn hơn ngày dự kiến đều được, ngày giữ nguyên. Sprint đang chạy không đổi được ngày bắt đầu; sprint đã đóng chỉ đọc.
  - Đóng sprint phải nói rõ `target_sprint_id` (`null` là backlog); đích là sprint `PLANNED` cùng project. Task chưa xong được chuyển đi; task `DONE`, `CANCELLED` và đã xoá mềm ở lại. Một audit cho cả sprint kèm số task.
  - Chỉ xoá được sprint `PLANNED`; task về backlog, kể cả task đã xoá mềm.
  - Không đưa task vào sprint đã đóng. Task đang ở đó vẫn sửa được và rời đi được. Task con có sprint riêng, không theo cha.
  - Xem theo `project.view`, thay đổi sprint theo `project.update`, đổi sprint của task theo `task.update` với luật vai trò của P3-03. Không có quyền mới.
- **Burndown:** cộng dồn `sprint_task_events` (ứng dụng chỉ thêm được, không sửa hay xoá), không đếm task hiện tại, nên việc làm sau này không đổi số của ngày trước.
  - Đếm số task, không đếm điểm. `DONE` và `CANCELLED` không còn là việc phải làm.
  - Bắt đầu sprint ghi một sự kiện cho mỗi task còn sống. Sau đó tạo, sửa `sprint_id`, đổi trạng thái, kéo thẻ và xoá mềm task đều ghi, chỉ khi số đếm của sprint đang chạy thật sự đổi. Đóng sprint không ghi gì, nên số cuối là số việc còn dở lúc đóng.
  - Ngày tính theo `timezone` client gửi (mặc định UTC), nhận cả tên cũ như `Asia/Saigon`; câu trả lời ghi lại đúng tên đã gửi. PHP tính mốc nửa đêm, PostgreSQL chỉ xếp sự kiện vào giữa các mốc.
  - Chỉ có các ngày của sprint: việc trước ngày đầu gộp vào ngày đầu, việc sau ngày cuối chỉ vào tổng. Ngày chưa có số liệu là `null`; sprint chưa bắt đầu trả 200 với toàn `null`.
  - Ai xem được project đều thấy tổng số, kể cả khi `task.view` chỉ ở `OWN`; không lộ nội dung task.
- **Khoá:** mọi thay đổi sprint khoá project `FOR UPDATE`. Đưa task vào sprint vẫn `FOR SHARE` như sửa task ở P3-03, nên phải chờ khi sprint đang được bắt đầu hay đóng.
- **Dữ liệu mẫu:** `DemoDataSeeder` thêm cho mỗi tenant một sprint đang chạy (3 task, 1 đã xong) và một sprint kế tiếp, đi qua use case nên có đủ sự kiện burndown.

## Danh sách bắt buộc mục 6

**Thành phần trong `Shared/`:** không thêm, không sửa.

**Module:**
- [x] Đặt trong module `Project` (blueprint đã ghi): sprint khoá hàng `projects` và sửa `tasks` trong cùng transaction.
- [x] Dùng module khác chỉ qua `Shared\Contracts`; Deptrac và test kiến trúc xanh.
- [x] Controller mỏng; nghiệp vụ và transaction ở `ManageSprints`, `ManageTasks`; phạm vi và vai trò ở `ProjectAccess`, `TaskAccess`; validation request tách khỏi validation nghiệp vụ.
- [x] Không thêm Repository, DTO, Interface hay `Base*`. `SprintLog` là service có ba nơi dùng (`ManageSprints`, `ManageTasks`, `MoveTask`).

**Bảng mới có `tenant_id`:**
- [x] `tenant_id NOT NULL`, FK tới `tenants`, composite FK tới `projects`, `sprints`, `tasks` (`ConstraintsTest`, `SprintSchemaTest`). `sprints` có `UNIQUE (tenant_id, id)`; `sprint_task_events` thì không, vì không bảng nào trỏ tới nó.
- [x] RLS bật, `FORCE`, có policy cho cả hai bảng (`RowLevelSecurityTest`); `BelongsToTenant` trên model.
- [x] `sprint_task_events`: vai trò ứng dụng bị thu `UPDATE`, `DELETE`, `TRUNCATE`. Sprint và task đã có sự kiện không xoá cứng riêng được, chỉ mất cùng project hoặc tenant.
- [x] Migration có `down()` (không gỡ `btree_gist`), thử lùi và chạy lại (`SprintSchemaTest`, `MigrationLifecycleTest`); tài liệu schema khớp (`SchemaMatchesReferenceTest`).
- [x] `SprintFactory` đủ ba trạng thái (`SprintSchemaTest`); dữ liệu mẫu (`SeederTest`). Không có factory cho sự kiện: chỉ `SprintLog` ghi.
- [x] Mọi khoá ngoại có chỉ mục (`ForeignKeyIndexTest`). Không có cột Confidential hay Sensitive.

**Endpoint mới (8 route):**
- [x] Quét chéo tenant cả 8 route (`CrossTenantRouteSweepTest`); header tenant giả và id của tenant khác ở `AttackScenariosTest`.
- [x] Không nhận `tenant_id`, `id`, `project_id`, `started_at`, `completed_at` từ client; `status` gửi khi tạo hoặc sửa bị từ chối 422.
- [x] Lọc và sắp xếp qua whitelist; danh sách phân trang; `timezone` kiểm trước khi dùng.
- [x] Ma trận 8 route theo từng loại người (`RbacMatrixTest`); test 401/403/404/409/422; có trong OpenAPI và `ApiContractTest`.

**Tác vụ nền, màn hình mới:** không có (giao diện thuộc P3-12).

## Đồng thời

`BoardRaceTest` chạy **4 tiến trình PHP thật**, cùng xuất phát nhờ một advisory lock:

- **Sprint bắt đầu và đóng trong lúc task ra vào và đổi trạng thái (mới, 480 thao tác trên 5 task và 60 sprint):** không lúc nào hai sprint cùng chạy, mỗi sprint bắt đầu và đóng đúng một lần, burndown của sprint đã đóng dừng đúng ở số task đã chuyển đi, burndown của sprint đang chạy khớp số task đang có.
- **Trộn kéo thẻ, tạo, sửa, đổi sprint (mở rộng từ P3-04):** tổng sự kiện khớp số task trong sprint.

Ca sprint lặp 20 lần liên tiếp trên máy local: 20/20 xanh. Test gọi thẳng use case, không đi qua HTTP.

## Kanban lọc theo sprint

Đổi sprint hay đóng sprint không đụng `column_id`, `position`, `board_version`. Kéo thẻ trên bảng đang lọc theo sprint vẫn giữ đúng thứ tự của cả bảng (`TaskSprintApiTest`).

## Đối chiếu burndown

- **Bảng tính tay** trong `SprintBurndownTest`, theo UTC, `Asia/Ho_Chi_Minh` và `Asia/Saigon`.
- **80 thao tác ngẫu nhiên**, sau mỗi thao tác so tổng sự kiện với số task thật.
- **Ngày đổi giờ mùa hè đúng nửa đêm** (`Africa/Cairo`).

## Lỗi tìm được trong lúc làm

- **`provision-roles.sql` cấp lại quyền đã thu** (có từ trước, `5621c5f`): `dev-up.ps1` chạy script này mỗi lần bật máy, nên DB dev đã mất các `REVOKE` trên những bảng chỉ được thêm hoặc chỉ được đọc. Đã sửa, giữ bằng `ProvisioningRerunTest`.
- **API trả 500 thay vì 422** (có từ trước, `bbb62be`): ký tự NUL trong mô tả của task, project, workspace và `due_date` năm `0000`. Cùng loại lỗi ở HRM và Tenant chưa sửa, đã ghi backlog.
- **`Asia/Saigon`:** Chrome ở Việt Nam có thể gửi tên này, PostgreSQL ở đây không nhận, nên mốc ngày tính bằng PHP, không dùng `AT TIME ZONE`.
- **PHP không phải ở đâu cũng biết tên cũ (CI bắt được):** PHP trên Ubuntu 24.04 đọc múi giờ của hệ thống, nơi các tên cũ đã tách sang gói `tzdata-legacy`, nên luật `timezone:all_with_bc` của Laravel trả 422 với `Asia/Saigon`. Máy local có đủ tên cũ nên không lộ. Đã dựng lại trong container Ubuntu 24.04 và sửa: `SprintBurndown::timezone()` đổi tên cũ sang tên hiện hành bằng `IntlTimeZone::getIanaID`, rồi mới tìm tên đó trong danh sách của PHP. Test hỏi thẳng tên đã đổi, nên máy local cũng bắt được nếu bước này mất.
- **Tên không phải múi giờ:** cũng trên máy đó, danh sách của PHP có cả tên file `leapseconds`, `tzdata.zi`, dùng vào là lỗi. ICU thì nhận chữ viết tắt chỉ nhiều nơi (`CST`, `IST`) và chỉ đọc tên tới ký tự NUL. Cả ba loại đều bị từ chối 422.
- **Tên ba chữ (CI bắt được):** CI chạy Ubuntu 26.04, không phải 24.04 như lần dựng lại đầu tiên; ở 26.04 các tên `CET`, `EST`, `PRC`... cũng đã sang `tzdata-legacy` nên bị trả 422. PHP còn coi `CET`, `EET`, `MET`, `WET` là chữ viết tắt lệch giờ cố định, bỏ giờ mùa hè, nên máy có đủ tên vẫn tính lệch một giờ vào mùa hè. Đã sửa: 11 tên này được ghi thẳng vùng tương ứng trong mã, không phụ thuộc PHP hay ICU của máy chủ.
- **Mốc ngày lệch một giờ** sau ngày đổi giờ mùa hè đúng nửa đêm, do cộng ngày dồn từ ngày đầu. Đã sửa: mỗi nửa đêm tính riêng từ ngày của nó.

## Điều lệch hoặc giới hạn cần nhớ

- **P3-07 (activity log):** đóng hoặc xoá sprint không ghi audit theo từng task; muốn có lịch sử theo task thì phải bổ sung.
- **P3-12 (giao diện):** gửi `timezone` của trình duyệt khi lấy burndown; ngày `null` là chưa có số liệu, không phải 0.
- **Chưa đo trên dữ liệu lớn:** burndown của sprint có rất nhiều sự kiện, `filter[sprint_id]` khi một tenant có rất nhiều task; rà ở P3-15.
- **Điểm ước lượng (story point)** chưa có, ở backlog.
- **Máy chủ cần PHP từ 8.4, extension `intl` và ICU từ 74** (`getIanaID`). `composer.json` đã khai báo, nên thiếu thì `composer install` báo ngay. Ubuntu 24.04 có ICU 74.2, CI (Ubuntu 26.04) có ICU 78.2.
- **`btree_gist`** phải được phép tạo trên PostgreSQL ở môi trường thật; kiểm khi chọn nơi triển khai.
- **Infection** không phải điều kiện của task này; `infection.tasks.json5` đã thêm `Application/Sprints` cho lần chạy sau.

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Schema/SprintSchemaTest.php` (mới) | ngày chồng lấp, một sprint chạy, FK, sự kiện chỉ thêm | 19 |
| `tests/Schema/ProvisioningRerunTest.php` (mới) | chạy lại script vai trò không cấp lại quyền đã thu | 2 |
| `tests/Auth/SprintApiTest.php` (mới) | API sprint: vai trò, ngày, bắt đầu, đóng, xoá, khoá | 43 |
| `tests/Auth/TaskSprintApiTest.php` (mới) | task vào ra sprint, lọc, thứ tự Kanban | 17 |
| `tests/Auth/SprintBurndownTest.php` (mới) | sự kiện, bảng tính tay, múi giờ, đối chiếu ngẫu nhiên, task đọc đã cũ | 77 |
| `tests/Auth/BoardRaceTest.php` | 4 tiến trình bắt đầu, đóng sprint và đổi task | +1 |
| `tests/Auth/AttackScenariosTest.php` | header tenant giả, id của tenant khác, mass assignment, leo quyền, SQL | +12 |
| `CrossTenantRouteSweepTest`, `RbacMatrixTest`, `ApiContractTest`, `TaskConcurrencyTest`, `ConstraintsTest`, `RowLevelSecurityTest`, `SeederTest`, `TaskApiTest`, `ProjectApiTest`, `ProjectWorkspaceApiTest` | thêm route, thao tác, ràng buộc, dữ liệu mẫu, đầu vào lạ | (sửa) |

**Kết quả (24/12/2026, máy local):** 1101 ca của các bộ liên quan qua hết trong một lượt (kiểm chéo, hợp đồng, tấn công, đua, `tests/Schema`, task, cột, sprint), thêm 54 ca kiến trúc; `composer lint` sạch. Pest đầy đủ để CI chạy. Không đụng frontend.

**Bản sửa múi giờ đầu tiên**, chạy trong container Ubuntu 24.04 (khác bản của CI; PHP 8.5.13, ICU 74.2, cài gói từ `composer.lock`): `SprintBurndownTest` 64/64, hợp đồng sprint 1/1, tấn công sprint 12/12. Với code cũ, cũng trong container đó, `Asia/Saigon` trả 422 và `leapseconds` được nhận.

**Bản sửa tên ba chữ (25/12/2026)**, chạy trong container cùng bản với CI (Ubuntu 26.04, PHP 8.5.4, ICU 78.2): `SprintBurndownTest` 77/77; mọi tên trong 598 tên của PHP trên máy local đều được nhận, cả ở Ubuntu 24.04. Với code trước đó, 11 tên ba chữ bị từ chối.

## Làm hỏng có chủ đích

Mỗi lần sửa một chỗ trong mã, chạy lại test liên quan, rồi trả mã về như cũ. 78 phép, cuối cùng đều bị bắt. Hai phép lọt ở lượt đầu: ở 5.5, không đọc lại task dưới khoá (test đua chỉ bắt được tuỳ lượt, nên đã thêm ca chắc chắn "task đọc đã cũ"); ở bản sửa múi giờ, không tìm tên ICU trả về trong danh sách của PHP (đã thêm ca `SystemV/EST5`).

| Bước | Số phép | Ví dụ |
| :-- | :-: | :-- |
| 5.1 | 11 | ràng buộc, chỉ mục và quyền của hai bảng mới |
| 5.2 | 14 | luật ngày, trạng thái và khoá của API sprint |
| 5.3 | 14 | nhận sprint của project khác; chuyển cả task đã xong hay đã xoá; đích không phải `PLANNED` |
| 5.4 | 19 | không ghi mốc đầu; bỏ sót sự kiện khi kéo thẻ hay xoá; ngày kết thúc theo UTC; hiện số của ngày chưa tới |
| 5.5 | 9 | đổi sprint hoặc task không khoá project; burndown cho người ngoài; không kiểm `timezone` |
| Múi giờ | 11 | không đổi tên cũ; nhận `CST`; không tìm tên trong danh sách của PHP; tính ngày bằng tên cũ (loại này có 3 phép, chạy trong container vì máy local biết tên cũ) |
