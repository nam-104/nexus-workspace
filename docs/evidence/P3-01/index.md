# Bằng chứng P3-01 · Workspace dự án và scope `PARTICIPANT`

Trạng thái: **Xong (22/12/2026).** Vào `main` bằng fast-forward ở `257c246`, rồi phần bổ sung factory, dữ liệu mẫu và mục 6 (`17c6ea2`) cùng bản vá `league/commonmark` (`22a2aa0`). CI `main`: run **50960315464** xanh (backend: Pest 2041 test, 11142 assertion, độ phủ 97,6 %, `composer audit` sạch; các job frontend bỏ qua vì `frontend/` không đổi), run **50952699050** cho các job frontend (Vitest 1435, e2e, firefox, webkit, e2e backend thật xanh; job backend của run đó đỏ ở bước `composer audit` vì advisory `league/commonmark` công bố cùng ngày, test chưa chạy). Nhánh `feature/p3-01-workspaces` (từ `main` ở `69e53f3`) đã xoá. Mỗi bước một commit: 1.1 `2a81ef2`, 1.2 `ca574bf`, 1.3 `01f1488`; bước 1.4 (kiểm chéo, tài liệu, bằng chứng) là commit cuối. Thiết kế đã duyệt cùng các chốt: giữ tên bảng `workspaces` và module `Project` (tài liệu phân biệt với tenant), thành viên nối tới `tenant_users`, không gắn `PARTICIPANT` vào `employee.*`, luật vai trò trong workspace (dưới đây), giới hạn khi đình chỉ ở mức tenant, và giữ cách lọc bằng danh sách id cho tới khi đo ở P3-15.

## Làm gì

- **Bảng `workspaces` và `workspace_members`** (migration `2026_12_21_000001_create_workspaces_tables.php`, khớp `docs/database/schema_core_identity.sql` mục 9a): `workspaces` có `code` duy nhất theo `lower(code)` trong số workspace chưa xoá, `created_by` có chỉ mục, xoá mềm; `workspace_members` có khoá `(tenant_id, workspace_id, tenant_user_id)`, composite FK tới `workspaces` và `tenant_users` (cascade), CHECK vai trò `OWNER/MEMBER/VIEWER`, xoá cứng. Cả hai bật RLS FORCE.
- **Hợp đồng trong `Shared\Contracts`**: `WorkspaceMembership` (Project cài: `workspaceIdsOf`, một câu lệnh, bỏ workspace đã xoá mềm và thành viên có membership tenant không `ACTIVE` hoặc đã xoá mềm); `ScopeColumns` thêm cột `workspace` và `ScopeColumns::workspaces()`; `ScopedRecord::scopeWorkspaceId()`.
- **`DataScopeEvaluator`** cài `PARTICIPANT`: các workspace mà người gọi là thành viên còn hoạt động, tính một lần mỗi request. Bảng không có cột workspace thì rỗng kèm cảnh báo log `data_scope_participant_not_applicable` (không 500). `UnsupportedDataScopeException` đã xoá.
- **Năm quyền** trong `PermissionCatalog`: `project_workspace.create` (có hoặc không), `project_workspace.view|update|delete|manage_members` (scope `PARTICIPANT` hoặc `TENANT`). Mặc định Admin cả năm ở `TENANT`, Member bốn quyền dữ liệu ở `PARTICIPANT`, không có `create`. Tenant đã có từ trước nhận quyền mới khi migration chạy (`SyncPermissions`), không cấp lại thứ đã gỡ. Nhãn trong `vi.json`.
- **API** (module Project, `/api/v1/project-workspaces`): `GET|POST /`, `GET|PATCH|DELETE /{workspace}`, `GET|POST /{workspace}/members`, `PATCH|DELETE /{workspace}/members/{user}`. Thành viên gọi bằng `user_id` (như `/members/{user}`), bên trong đổi sang dòng `tenant_users` đang sống. Người tạo là `OWNER` đầu tiên. Mã lỗi: `workspace_code_taken` (409), `workspace_member_exists` (409), `workspace_last_owner` (409), `workspace_member_not_found` (422). Audit `project_workspace.created|updated|deleted|member_added|member_role_changed|member_removed`.
- **Luật vai trò** (`WorkspaceAccess`): scope `TENANT` thao tác mọi workspace, có hay không có vai trò trong đó; scope `PARTICIPANT` xem được với mọi vai trò, còn sửa, xoá và quản lý thành viên phải là `OWNER` của workspace. Từ chối là 403 như middleware quyền; workspace không có hoặc của tenant khác là 404.
- **Owner cuối** (`ManageWorkspaces`): mọi thao tác ghi khoá hàng workspace trước (`SELECT … FOR UPDATE`), rồi mới đếm các `OWNER` có `tenant_users.status = 'ACTIVE'` và `deleted_at IS NULL`. Gỡ hoặc hạ owner hoạt động cuối cùng trả 409, kể cả với scope `TENANT`. Owner bị đình chỉ không được tính là "owner khác", nhưng gỡ hoặc hạ chính họ thì được (không làm giảm số owner hoạt động).
- **Danh sách thành viên** trả `workspace_id`, `user_id`, `role`, `status` (của membership tenant), `created_at`; người bị đình chỉ vẫn hiện để gỡ được, người đã rời tenant thì ẩn.

## Danh sách bắt buộc mục 6

**Thành phần mới trong `Shared/`:**
- [x] `Contracts/WorkspaceMembership` là hợp đồng giữa module (Authorization hỏi, Project cài), cùng loại với `TeamMembership`; không chứa logic nghiệp vụ, không phụ thuộc module (Deptrac). Đã thêm vào bản đồ ở `docs/architecture/shared-foundation.md`. `ScopeColumns` và `ScopedRecord` có sẵn, chỉ thêm cột `workspace` và `scopeWorkspaceId()`. Test hành vi ở `ParticipantScopeTest` (hợp đồng chạy trên CSDL nên không có Unit test riêng, như `TeamMembership`).

**Module mới (`Project`):**
- [x] Có trong bảng sở hữu ở `architecture-blueprint.md` (`workspaces`, `workspace_members`, …) và trong `deptrac.yaml` (`Project.Public`, `Project.Internal`); `composer lint` (Deptrac) và `ModuleBoundariesTest` xanh.
- [x] Chỉ dùng module khác qua `Shared\Contracts` (`AuditLogger`, `DataScopeFilter`); đọc `tenant_users` bằng truy vấn trong `Infrastructure` của Project (như `DatabaseTeamMembership` đọc bảng của mình), không dùng model của Tenant.
- [x] Controller mỏng; nghiệp vụ và transaction ở `ManageWorkspaces`, kiểm scope và vai trò ở `WorkspaceAccess`; validation request (`*Request`) tách khỏi validation nghiệp vụ (mã trùng, owner cuối, người không `ACTIVE`).
- [x] Không thêm Repository, DTO hay `Base*`; `WorkspaceRoster` là chỗ duy nhất gom các truy vấn có nối `tenant_users`.

**Bảng mới có `tenant_id` (`workspaces`, `workspace_members`):**
- [x] `workspaces`: `tenant_id NOT NULL`, FK tới `tenants`, `UNIQUE (tenant_id, id)`. `workspace_members`: `tenant_id NOT NULL`, khoá chính bắt đầu bằng `tenant_id`, tenant đi qua hai composite FK (như `team_members`).
- [x] Composite FK `(tenant_id, workspace_id)` tới `workspaces` và `(tenant_id, tenant_user_id)` tới `tenant_users`; test FK chéo tenant ở `ConstraintsTest`.
- [x] RLS bật, `FORCE`, có policy, cho cả hai bảng; `RowLevelSecurityTest` xanh.
- [x] `BelongsToTenant` trên `Workspace` và `WorkspaceMember`; `workspaces` xoá mềm kèm chỉ mục duy nhất từng phần `uq_workspaces_code (tenant_id, lower(code)) WHERE deleted_at IS NULL`; `workspace_members` xoá cứng.
- [x] Chỉ mục: khoá chính và `idx_workspace_members_tenant_member` bắt đầu bằng `tenant_id`; riêng `idx_workspaces_created_by` bắt đầu bằng `created_by` vì đó là FK tới bảng toàn cục `users` (luật chỉ mục cho cột khoá ngoại). Migration có `down()` (`MigrationLifecycleTest`); `schema_core_identity.sql` mục 9a cập nhật (`SchemaMatchesReferenceTest`).
- [x] Factory `WorkspaceFactory` (kèm `createdBy()`), `WorkspaceMemberFactory` (kèm `owner()`, `viewer()`); `DemoDataSeeder` tạo hai workspace mỗi tenant (một có owner, thành viên, người xem; một chỉ có owner). Test: `FactoriesTest`, `SeederTest` (đếm workspace và thành viên từng tenant). Cách ly tenant: `CrossTenantRouteSweepTest`, `AttackScenariosTest`, `ParticipantScopeTest`.
- [x] Mọi cột khoá ngoại có chỉ mục dẫn đầu bằng cột đó (`ForeignKeyIndexTest` xanh). Không có cột Confidential hay Sensitive mới.

**Endpoint mới (9 route `/project-workspaces`):**
- [x] Quét chéo tenant cho 7 route có tham số (2 route còn lại không có id trong đường dẫn, nằm ở ca header tenant giả).
- [x] Không nhận `tenant_id`, `id`, `created_by`, `deleted_at`, `tenant_user_id`, `workspace_id` từ client (`$fillable` và request chỉ lấy trường đã khai; `AttackScenariosTest`).
- [x] Lọc và sắp xếp qua whitelist của `ListQuery`, `per_page` tối đa 100.
- [x] Permission (`project_workspace.*`) và `data_scope` (`PARTICIPANT`, `TENANT`) khai trong catalog; kiểm scope và vai trò ở `WorkspaceAccess`.
- [x] Validation, phân trang, đếm query không N+1 (`ProjectWorkspaceApiTest`, cả `TENANT` lẫn `PARTICIPANT`); test 401/403/404/409/422; có trong OpenAPI và `ApiContractTest`.

**Tác vụ nền, màn hình mới:** không có (giao diện thuộc P3-11).

## Điều lệch hoặc giới hạn cần nhớ

- **Route là `/api/v1/project-workspaces`**, không phải `/workspaces`: `GET /api/v1/workspaces` đã là danh sách tenant của người đăng nhập (frontend `auth.ts`). Bảng và module vẫn tên `workspaces` / `Project`. Quyền tên `project_workspace.*` vì `workspace.view/update` đã là quyền hồ sơ tenant.
- **Thành viên nối tới `tenant_users`, không tới `employees`**: `uq_tenant_user` là chỉ mục từng phần nên không làm đích FK được; cột trạng thái là `tenant_users.status`.
- **Đình chỉ ở mức tenant không khoá workspace (giới hạn thiết kế, user chốt 22/12/2026).** Đình chỉ hay offboarding một người ở mức tenant luôn thắng vai trò của họ trong workspace, và module Tenant không nối ngược sang khoá bảng `workspaces`. Vì vậy một workspace có thể còn 0 owner hoạt động: khi owner duy nhất bị đình chỉ hoặc rời tenant, hoặc khi việc đình chỉ xảy ra đúng lúc một owner khác đang được gỡ. Lối ra: người có `project_workspace.manage_members` ở scope `TENANT` (Chủ sở hữu, Admin) vẫn vào chỉ định `OWNER` mới được. Chặn owner cuối chỉ áp cho các thao tác qua API workspace.
- **`PARTICIPANT` lọc bằng danh sách id** (`whereIn` với kết quả của `workspaceIdsOf`): số câu lệnh cố định, nhưng câu SQL có một dấu `?` cho mỗi workspace của người gọi. Giữ để ranh giới Authorization và Project sạch; đổi sang truy vấn con chỉ khi `EXPLAIN ANALYZE` ở P3-15 cho thấy cần (backlog).
- **Danh sách thành viên chỉ trả `user_id`** (Project không đọc bảng `users`); giao diện tra tên qua `GET /members` (backlog, P3-11).
- **Gộp nhiều role là tuyến tính** như `TEAM`: với `project_workspace.*` chỉ có `PARTICIPANT` và `TENANT`, nên giữ cả hai là `TENANT`.
- Lọc `tenant_id` tường minh trong `DatabaseWorkspaceMembership` và `WorkspaceRoster` là lớp phòng thủ thêm: RLS đã chặn trước nên test không phân biệt được khi bỏ nó.

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Schema/ConstraintsTest.php`, `RowLevelSecurityTest.php`, `MigrationLifecycleTest.php` | FK chéo tenant của `workspaces` và `workspace_members`, CHECK vai trò, cascade, mã duy nhất, RLS, vòng đời migration (bước 1.1) | (thêm) |
| `tests/Schema/ParticipantScopeTest.php` (mới) | scope `PARTICIPANT` cho danh sách và từng bản ghi: workspace sống, membership không `ACTIVE`, workspace đã xoá, người rời rồi quay lại, gỡ có hiệu lực ngay, gộp với `TEAM`/`DEPARTMENT`/`TENANT`, bảng không có cột workspace (rỗng kèm log), tenant khác, số câu lệnh cố định, hỏi cho người không phải người gọi | 19 |
| `tests/Auth/ProjectWorkspaceApiTest.php` (mới) | tạo (owner đầu tiên, audit), mã trùng, validate, danh sách và xem theo scope, sửa, xoá, thành viên (thêm/đổi vai trò/gỡ, `status`), 422 cho người không `ACTIVE`, luật OWNER với `PARTICIPANT`, owner cuối (kể cả `TENANT`, owner bị đình chỉ hoặc đã rời không thay thế), khoá hàng trước khi đếm, số câu lệnh cố định cho `TENANT` và `PARTICIPANT` | 39 |
| `tests/Schema/FactoriesTest.php`, `SeederTest.php` | factory workspace và thành viên tạo được dòng CSDL chấp nhận, cùng tenant; seeder tạo 2 workspace, 4 thành viên, mỗi workspace một owner, mỗi tenant | +1, (sửa) |
| `tests/Schema/ProjectWorkspacePermissionsRolloutTest.php` (mới) | tenant cũ nhận năm quyền cho Admin và Member ở scope mặc định khi đồng bộ catalog, không cấp lại thứ đã gỡ | 2 |
| `tests/Auth/CrossTenantRouteSweepTest.php` | bảy route `project-workspaces` có tham số vào quét chéo tenant (404, không đổi gì) | +7 |
| `tests/Auth/AttackScenariosTest.php` | header tenant giả (đọc và ghi), người và workspace của tenant khác, mass assignment `tenant_id`/`id`/`created_by`/`deleted_at`/`tenant_user_id`/`workspace_id`, leo thang của `MEMBER`/`VIEWER`/người ngoài với `PARTICIPANT`, thêm người bị đình chỉ/mời/đã rời, lách chặn owner cuối (id viết hoa, thêm lại với vai trò thấp hơn, owner bị đình chỉ đứng thay), SQL trong trường và đường dẫn; `/project-workspaces` vào ca header tenant giả của mọi route đọc | +14 |
| `tests/Contract/ApiContractTest.php` | chín endpoint và mọi status đã khai; so trường từng dòng (`itemFields`) của `GET /project-workspaces` và `GET /project-workspaces/{workspace}/members` | +1 |
| `tests/Auth/RbacMatrixTest.php` | năm quyền vào ma trận (Owner 43, Admin 37, Member 10, role tuỳ biến 5); chín route thật theo từng loại người (Owner, Admin, Member, chỉ xem, chỉ tạo, không vai trò) | +6 |
| `SystemRolesTest`, `PermissionCatalogTest`, `RoleApiTest`, `ScopedListsTest`, `ScopedSensitiveFieldsTest`, `DataScopeTest`, `TeamScopeTest` | số quyền Admin, scope cho phép theo từng quyền, `PARTICIPANT` giờ trả rỗng thay vì lỗi trên bảng không có cột workspace (bước 1.2) | (sửa) |
| `frontend/tests/modules/authorization/permissionLabels.test.ts` | nhãn cho mọi quyền và nhóm `project_workspace` (bước 1.2); nhãn scope `PARTICIPANT` ("Trong không gian dự án mình tham gia"), thiếu từ bước 1.2 và được kiểm chéo ở 1.4 bắt ra: màn sửa vai trò sẽ hiện khoá thô `scopes.PARTICIPANT` | (sửa) |

**Kết quả (22/12/2026, máy local, chạy tuần tự một tiến trình):** backend `vendor/bin/pest` **2041 test qua** (khoảng 14 phút; lần chạy sau khi thêm factory và seeder, với `vendor/` đã khớp `composer.lock`: trước đó `vendor/` ở máy cũ hơn lock, ví dụ Laravel 13.46 so với 13.48, lần chạy 2040 test dùng bản cũ đó); `composer lint` (Pint `--test`, PHPStan `--memory-limit=1G`, Deptrac) sạch; frontend Vitest **1435** qua (72 tệp), `vue-tsc` và Stylelint sạch, ESLint sạch trên mã của repo (tệp cache cục bộ `.impeccable/hook.cache.json`, đã bị git bỏ qua, không tính). Lần chạy đầu ở bước 1.3 có 44 lỗi giả do hai tiến trình Pest chạy song song trên cùng CSDL test; chạy lại tuần tự thì xanh. CI: xem trạng thái ở đầu trang.

## Làm hỏng có chủ đích

Mỗi lần sửa một chỗ trong mã, chạy lại test liên quan, rồi trả mã về như cũ.

| Làm hỏng | Test đỏ |
| :-- | :-- |
| Đếm cả owner bị đình chỉ khi kiểm owner cuối | `ProjectWorkspaceApiTest` (2 ca) |
| Bỏ chặn owner cuối khi gỡ thành viên | `ProjectWorkspaceApiTest` (6 ca) |
| Bỏ kiểm `OWNER` với scope `PARTICIPANT` | `ProjectWorkspaceApiTest` (2 ca) |
| Cho thêm người có membership không `ACTIVE` | `ProjectWorkspaceApiTest` (2 ca) |
| Bỏ khoá hàng workspace | `ProjectWorkspaceApiTest` (1 ca) |
| Thêm trường chưa khai vào `WorkspaceMemberResource` | `ApiContractTest` |
| Bỏ khai 409 `workspace_last_owner` khỏi docblock gỡ thành viên | `ApiContractTest` |
| Lấy `tenant_user_id` từ thân request | `AttackScenariosTest` |
