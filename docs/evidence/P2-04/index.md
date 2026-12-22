# Bằng chứng P2-04 · Team và scope `TEAM`

Trạng thái: **Xong (03/12/2026).** Làm xong local 02/12/2026; vào `main` bằng fast-forward ở `027137e`; CI `main` run **46837167349** xanh toàn bộ (02/12/2026). Nhánh `feature/p2-04-teams` (từ `main` ở `a4f3355`) đã xoá local. Mỗi bước một commit: 4.1 `92893bb`, 4.2 `f4d356d`, 4.3 `2517b02`, 4.4 `453de98`; bước 4.5 (tài liệu, bằng chứng, test chốt) là commit cuối. Thiết kế đã duyệt cùng các chốt: scope tuyến tính khi gộp role, chưa làm trưởng nhóm, bỏ `OWN` khỏi `team.*`, không đổi phòng ban của team, chặn 409 khi xoá team còn người, nhân viên của phòng ban khác vào được team, nhãn và scope trong `vi.json`.

## Làm gì

- **Bảng `teams` và `team_members`** (migration `2026_12_02_000001_create_teams_tables.php`, khớp `docs/database/schema_core_identity.sql`): `teams` thuộc đúng một phòng ban (`department_id NOT NULL`, composite FK `(tenant_id, department_id)`), tên duy nhất theo phòng ban không phân biệt hoa thường và chỉ trong số team chưa xoá (`uq_teams_name` trên `lower(name) WHERE deleted_at IS NULL`); `team_members` có khoá `(tenant_id, team_id, employee_id)`, composite FK tới `teams` và `employees` (cascade), chỉ mục `(tenant_id, employee_id)`. Cả hai bật RLS FORCE.
- **Hợp đồng trong `Shared\Contracts`**: `TeamMembership` (Organization cài: `teamIdsOf`, `memberIdsOf`, `whereEmployeeInTeams`, đều một câu lệnh, bỏ team đã xoá mềm); `EmployeeDirectory` (HRM cài: `existingIds`, `whereExist`); `ScopeColumns` thêm cột `team` và `ScopeColumns::teams()`; `ScopedRecord::scopeTeamId()`.
- **`DataScopeEvaluator`** cài `TEAM`: với bảng nhân viên là hồ sơ của chính mình **cộng** hồ sơ người cùng team (nên không bao giờ ít hơn `OWN`); với bảng `teams` là các team mình đang ở; bảng không thuộc nhân viên và không phải team thì rỗng kèm cảnh báo log `data_scope_team_not_applicable` (không 500). Nhân viên đã xoá mềm không nhận gì từ `TEAM` dù còn dòng thành viên. Tập team và tập "cùng team" tính một lần mỗi request (`ScopeReach`). `PARTICIPANT` vẫn ném `UnsupportedDataScopeException`.
- **Scope theo từng quyền** (`PermissionDefinition::scopes`): `employee.*` thêm `TEAM`; `team.view|update|manage_members` nhận `TEAM, DEPARTMENT, TENANT`; `team.create|delete` nhận `DEPARTMENT, TENANT`; không quyền `team.*` nào nhận `OWN`; `department.*` giữ `OWN, DEPARTMENT, TENANT`. API role kiểm theo từng quyền (422 kèm danh sách scope được phép); `allowed_scopes` trả về cho giao diện sửa vai trò nên ma trận quyền tự hiện `TEAM`. Mặc định: Admin có đủ năm quyền ở `TENANT`, Member có `team.view` ở `TEAM`.
- **API** (module Organization): `GET|POST /teams`, `PATCH|DELETE /teams/{team}`, `GET|POST /teams/{team}/members`, `DELETE /teams/{team}/members/{employee}`. Mã lỗi: `team_name_taken` (409), `team_has_members` (409), `team_member_exists` (409), `team_department_not_found` (422), `team_employee_not_found` (422); `department_has_teams` (409) khi xoá phòng ban còn team. Tạo team lấy khoá cấu trúc phòng ban; đổi thành viên và xoá team khoá hàng của team. Kiểm "còn người" khi xoá team dùng cùng tập người mà danh sách thành viên hiện (không tính nhân viên đã xoá mềm), nên team chỉ còn nhân viên đã xoá vẫn xoá được. Audit `team.created|updated|deleted|member_added|member_removed`.
- **Frontend**: năm nhãn `team_*`, nhóm quyền `team`, scope `TEAM` ("Trong nhóm của mình") trong `vi.json`; không làm giao diện quản lý team (thuộc P2-10).
- **Workspace đã có từ trước**: khi migration chạy, `SyncPermissions` cấp quyền mới cho Admin và Member có sẵn ở scope mặc định, không động vào vai trò khác, và không cấp lại thứ workspace đã gỡ (có test, xem dưới). Không cần backlog.

## Điều lệch hoặc giới hạn cần nhớ

- **Gộp nhiều role là tuyến tính** (đã chốt): `TEAM` ở role này và `DEPARTMENT` ở role kia cho `DEPARTMENT`; team của một phòng ban nằm ngoài cây phòng ban của người đó không được cộng thêm. Ghi trong `docs/architecture/nexus_workspace_architecture.md`.
- **Danh sách thành viên chỉ trả `employee_id`** (Organization không đọc bảng `employees`); giao diện tra tên qua `/employees`.
- **Chưa có "vai trò trong team"** (trưởng nhóm) và chưa có số thành viên trong danh sách team.
- Với `OWN` trên bảng `teams` (chỉ có thể xảy ra nếu dữ liệu bị sửa tay vì API không cho): rơi về "team của phòng ban mình", rộng hơn `TEAM`. Không dùng được qua API.
- Tập "cùng team" nằm trong bộ nhớ của request; ổn tới vài nghìn người mỗi team.
- Lọc `tenant_id` tường minh trong `DatabaseTeamMembership` là lớp phòng thủ thêm: RLS đã chặn trước nên test không phân biệt được khi bỏ nó.
- Kiểm trùng tên trước khi ghi (tạo và đổi tên) cho cùng câu trả lời với việc bắt lỗi unique `23505` (409), như phòng ban: bỏ kiểm trước thì hành vi nhìn từ ngoài không đổi.

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Schema/TeamFoundationTest.php` (mới) | `TeamMembership`, `EmployeeDirectory`, `ScopeColumns`, `scopeTeamId`: tập team và tập cùng team, team xoá mềm, tenant khác, một câu lệnh mỗi câu trả lời, `whereExist` đếm và phân trang được | 10 |
| `tests/Schema/TeamScopeTest.php` (mới) | scope `TEAM` cho danh sách và từng bản ghi: một team, hai team, không team (vẫn thấy hồ sơ mình), chỉ trong team đã xoá, nhân viên đã xoá, không có nhân viên; đổi team có hiệu lực ngay; gộp role; bảng `teams`; `department.*` với `TEAM` rỗng kèm log; số câu lệnh cố định; so với cách tính ngây thơ trên dữ liệu ngẫu nhiên (6 seed); `PARTICIPANT` vẫn lỗi | 20 |
| `tests/Auth/TeamApiTest.php` (mới) | tạo, danh sách theo scope, lọc, sắp, đổi tên, xoá, thành viên, 401/403/404/409/422, audit, mass assignment, tích hợp với `/employees` và `DELETE /departments` | 47 |
| `tests/Auth/TeamConcurrencyTest.php` (mới) | tạo team chờ khoá cấu trúc phòng ban; thêm, gỡ, xoá chờ khoá hàng của team, đổi tên không chờ; xoá không lọt khi team vừa có người | 3 |
| `tests/Schema/TeamPermissionsRolloutTest.php` (mới) | workspace cũ nhận `team.*` cho Admin và Member khi đồng bộ catalog, không cấp lại thứ đã gỡ; use case từ chối phòng ban đã xoá | 3 |
| `tests/Schema/ConstraintsTest.php`, `RowLevelSecurityTest.php`, `MigrationLifecycleTest.php`, `SchemaMatchesReferenceTest.php` | FK chéo tenant của `teams` và `team_members`, tên team duy nhất, RLS, vòng đời migration, SQL tham chiếu khớp migration | (thêm) |
| `tests/Auth/CrossTenantRouteSweepTest.php`, `AttackScenariosTest.php`, `tests/Contract/ApiContractTest.php` | năm route `teams` vào quét chéo tenant; SQL, tenant giả, mass assignment, nhân viên tenant khác; mọi endpoint và status đã khai | +5, (thêm), +2 |
| `RbacMatrixTest`, `SystemRolesTest`, `PermissionCatalogTest`, `RoleApiTest`, `MemberListTest`, `ScopedListsTest`, `DataScopeTest` | ma trận 36 quyền (Owner 36, Admin 30, Member 6, role tuỳ biến 5); số quyền Admin; scope cho phép theo từng quyền; `TEAM` hoạt động, `PARTICIPANT` vẫn lỗi | (sửa) |
| `frontend/tests/modules/authorization/permissionLabels.test.ts` | nhãn cho mọi quyền, tên nhóm `team`, scope `TEAM` | (sửa) |

**Kết quả:** backend `vendor/bin/pest` **1465 test qua, 7260 assertion**; Pint (`--test`), PHPStan (`--memory-limit=1G`), Deptrac sạch; Vitest **1116** qua (59 tệp). Lần chạy toàn bộ đầu tiên có 3 test đỏ vì số quyền viết tay (ma trận, số quyền Admin) và 1 lỗi hết cổng TCP khi chạy song song với Vitest; đã sửa test và chạy tuần tự.

### Làm hỏng có chủ đích (mỗi lần phải đỏ, rồi khôi phục)

Bước 4.1 và 4.2 (chạy lúc làm từng bước): bỏ `lower(name)`, bỏ `FORCE RLS`, bỏ lọc xoá mềm và `distinct` trong `DatabaseTeamMembership`; bước 4.3: bỏ hồ sơ của chính mình, bỏ kiểm nhân viên đã xoá, bỏ lọc cột `team`, `covers()` của team luôn đúng (6 phép, đều đỏ).

Bước 4.5, trên code 4.4 và schema 4.1 (script chạy từng phép rồi khôi phục tệp):

| Bỏ gì | Kết quả |
| :-- | :-- |
| khoá cấu trúc phòng ban khi tạo team | `TeamConcurrencyTest` đỏ |
| kiểm phòng ban tồn tại trong `ManageTeams::create` | `TeamPermissionsRolloutTest` đỏ (lần đầu **không** bị bắt vì `TeamAccess` kiểm trước; đã thêm test ở mức use case) |
| kiểm "còn người" khi xoá team | 2 ca đỏ |
| khoá hàng của team khi xoá | `TeamConcurrencyTest` đỏ |
| kiểm nhân viên tồn tại khi thêm | 1 ca đỏ |
| kiểm đã là thành viên | 1 ca đỏ |
| 404 khi gỡ người không ở trong team | 1 ca đỏ |
| `TeamAccess::forTeam` | 4 ca đỏ |
| `TeamAccess::forCreate` | 2 ca đỏ |
| kiểm team của `DELETE /departments` | 1 ca đỏ |
| lọc nhân viên đã xoá ở danh sách thành viên, và ở kiểm "còn người" khi xoá | 2 ca đỏ |
| FK đơn thay cho composite (employee, team, department) | `ConstraintsTest` và `SchemaMatchesReferenceTest` đỏ, cả ba lần |
| cấp quyền mặc định cho vai trò có sẵn trong `SyncPermissions` | `TeamPermissionsRolloutTest` đỏ |
| kiểm trùng tên trước khi ghi (tạo, đổi tên) | **không** đỏ: lỗi unique `23505` được đổi thành cùng 409 (xem phần giới hạn) |

Phép "FK đơn" của bước 4.1 lần đầu viết sai cú pháp (migration lỗi, không chứng minh được gì); đã làm lại bằng script thay chuỗi chính xác và cả ba FK đều bị bắt.

## Việc còn lại

- Không còn việc trong phạm vi P2-04 (CI `main` run 46837167349 xanh, task đã đóng).
- Giao diện quản lý team và danh sách thành viên có tên (P2-10).
- `PARTICIPANT` chờ Phase 3. *(Cập nhật 22/12/2026: cài ở P3-01, `UnsupportedDataScopeException` đã xoá.)*
