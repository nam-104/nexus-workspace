# Bằng chứng P3-02 · Project

Trạng thái: **Xong (22/12/2026).** Vào `main` bằng fast-forward ở `055b41a`; CI `main` run **51021450538** xanh toàn bộ (Pest 2197 test, 12176 assertion, độ phủ 97,4 %; Vitest 1435; e2e thật ba job xanh). Nhánh `feature/p3-02-projects` (từ `main` ở `3ad1b1f`) đã xoá. Mỗi bước một commit: 2.1 `ca1c633` (bảng), 2.2 `a5a793a` (scope `PARTICIPANT` cho project và quyền `project.*`), 2.3 `6dee32c` (API project, trạng thái, lưu trữ), 2.4 `c16915a` (thành viên project và quan hệ với workspace); bước 2.5 (kiểm chéo, dữ liệu mẫu, tài liệu, bằng chứng) là commit cuối.

## Làm gì

- **Bảng `projects` và `project_members`** (migration `2026_12_22_000001_create_projects_tables.php`, khớp `docs/database/schema_core_identity.sql` mục 9c): `projects` thuộc một workspace qua composite FK `(tenant_id, workspace_id)` với `ON DELETE RESTRICT`; mã duy nhất trong tenant `(tenant_id, lower(code)) WHERE deleted_at IS NULL`; `status` (`PLANNED` mặc định, CHECK 5 trạng thái); `status_before_archive` chỉ có giá trị (khác `ARCHIVED`) khi `status = 'ARCHIVED'` và bắt buộc có khi đó (CHECK ghép, `IS NOT NULL` viết rõ vì `NULL IN (...)` lọt qua CHECK); xoá mềm. `project_members` khoá `(tenant_id, project_id, tenant_user_id)`, composite FK tới `projects` và `tenant_users` (cascade), CHECK vai trò `MANAGER`/`MEMBER`/`VIEWER`, xoá cứng. Cả hai bật RLS FORCE.
- **Hợp đồng `Shared\Contracts\ProjectMembership::projectIdsOf`** (Project cài `DatabaseProjectMembership`): UNION một câu lệnh của project mình là thành viên và mọi project của workspace mình là `OWNER`; chỉ tính `tenant_users` `ACTIVE` chưa xoá mềm; bỏ project, workspace đã xoá mềm; không cache qua request.
- **`ScopeColumns` cột `project` và `ScopeColumns::projects()`, `ScopedRecord::scopeProjectId()`**; `Project` cài `ScopedRecord`. **`DataScopeEvaluator`**: với `PARTICIPANT`, bảng có cột project chỉ lọc theo project (không bao giờ theo workspace), bảng chỉ có cột workspace lọc theo workspace; danh sách id workspace và id project chỉ được hỏi khi bảng cần, mỗi thứ một lần mỗi request.
- **Năm quyền `project.*`** (`create`, `view`, `update`, `delete`, `manage_members`), đều là quyền dữ liệu `[PARTICIPANT, TENANT]`; mặc định Admin `TENANT`, Member `PARTICIPANT`. Tenant cũ nhận khi migration chạy, không cấp lại quyền đã gỡ. Nhãn và tên nhóm "Dự án" trong `vi.json`.
- **API** (module Project, `/api/v1/projects`, 12 route): `GET|POST /`, `GET|PATCH|DELETE /{project}`, `POST /{project}/status|archive|restore`, `GET|POST /{project}/members`, `PATCH|DELETE /{project}/members/{user}`. Mã lỗi: `workspace_not_found` (422), `project_code_taken` (409), `project_status_invalid` (409, kèm `details.from/to/allowed`), `project_archived` (409), `project_not_archived` (409), `project_member_not_in_workspace` (422), `project_member_exists` (409), `workspace_has_projects` (409, ở `DELETE /project-workspaces/{workspace}`). Audit `project.created|updated|status_changed|archived|restored|deleted|member_added|member_role_changed|member_removed`.
- **Luật (đã chốt với user):**
  - Quyền: `TENANT` mọi project. `PARTICIPANT`: xem các project chạm tới; sửa, đổi trạng thái, lưu trữ, khôi phục, xoá, quản lý người cần `MANAGER` của project hoặc `OWNER` của workspace; tạo cần `OWNER`/`MEMBER` đang hoạt động của workspace đích (`VIEWER` hoặc người ngoài: 403).
  - Người tạo thành `MANAGER` khi là thành viên đang hoạt động của workspace; Admin chỉ có scope `TENANT` mà không ở workspace thì không được đưa vào (giữ bất biến thành viên project ⊆ thành viên workspace).
  - Trạng thái (`Domain/ProjectStatus`): `PLANNED`→`ACTIVE`; `ACTIVE`→`ON_HOLD`|`COMPLETED`; `ON_HOLD`→`ACTIVE`; `COMPLETED`→`ACTIVE`. Chuyển trùng trạng thái hay ngoài bảng: 409. Lưu trữ từ mọi trạng thái chưa lưu trữ, khôi phục về `status_before_archive` rồi xoá cột đó về `null`. Project `ARCHIVED` chỉ đọc: chặn sửa, đổi trạng thái, lưu trữ lại và quản lý người (409); vẫn khôi phục và xoá mềm được.
  - Mã project bất biến; `PATCH` không nhận `code`, `workspace_id`, `status` (422).
  - Chỉ thêm được người là thành viên đang hoạt động của workspace (vai trò nào cũng được). Không chặn gỡ/hạ manager cuối.
  - Rời workspace (`ManageWorkspaces::removeMember`) thì rời mọi project của workspace đó, cả project đã lưu trữ và đã xoá mềm, mỗi project một audit `project.member_removed` kèm `{"reason": "removed_from_workspace"}`.
  - Không xoá được workspace còn project chưa xoá mềm, kể cả project đã lưu trữ.
- **Khoá:** tạo project khoá hàng `workspaces` rồi đọc lại; mọi thao tác ghi khoá hàng `projects`; thao tác đụng cả hai (thành viên project, rời workspace, xoá workspace, tạo project) luôn khoá `workspaces` trước rồi mới `projects`.
- **Dữ liệu mẫu:** `DemoDataSeeder` thêm hai project vào workspace `SP` mỗi tenant (`APP` đang chạy, owner là `MANAGER`, thành viên workspace là `MEMBER`; `WEB` lưu trữ từ `COMPLETED`).

## Danh sách bắt buộc mục 6

**Thành phần mới trong `Shared/`:**
- [x] `Contracts/ProjectMembership`: hợp đồng giữa module (Authorization hỏi, Project cài), cùng loại với `WorkspaceMembership`; không chứa logic nghiệp vụ, không phụ thuộc module (Deptrac). Đã thêm vào bản đồ ở `docs/architecture/shared-foundation.md`. `ScopeColumns`/`ScopedRecord` có sẵn, chỉ thêm cột `project` và `scopeProjectId()`. Test hành vi ở `ProjectScopeTest` (kể cả hỏi thẳng hợp đồng).

**Module (`Project`, đã có từ P3-01):**
- [x] Bảng sở hữu ở `architecture-blueprint.md` đã liệt kê `projects`, `project_members`; Deptrac và `ModuleBoundariesTest` xanh.
- [x] Chỉ dùng module khác qua `Shared\Contracts`; đọc `tenant_users` bằng truy vấn trong `Infrastructure` của Project (`WorkspaceRoster`, `ProjectRoster`, `DatabaseProjectMembership`).
- [x] Controller mỏng; nghiệp vụ và transaction ở `ManageProjects`/`ManageWorkspaces`, phạm vi và vai trò ở `ProjectAccess`, bảng chuyển trạng thái ở `Domain/ProjectStatus`; validation request tách khỏi validation nghiệp vụ.
- [x] Không thêm Repository, DTO hay `Base*`.

**Bảng mới có `tenant_id` (`projects`, `project_members`):**
- [x] `projects`: `tenant_id NOT NULL`, FK tới `tenants`, `UNIQUE (tenant_id, id)`. `project_members`: `tenant_id NOT NULL`, khoá chính bắt đầu bằng `tenant_id`, tenant đi qua hai composite FK (như `workspace_members`).
- [x] Composite FK `(tenant_id, workspace_id)`, `(tenant_id, project_id)`, `(tenant_id, tenant_user_id)`; test FK chéo tenant ở `ConstraintsTest`.
- [x] RLS bật, `FORCE`, có policy; `RowLevelSecurityTest` xanh.
- [x] `BelongsToTenant` trên `Project` và `ProjectMember`; `projects` xoá mềm kèm chỉ mục duy nhất từng phần `uq_projects_code`; `project_members` xoá cứng.
- [x] Chỉ mục: `idx_projects_tenant_workspace`, khoá chính và `idx_project_members_tenant_member` bắt đầu bằng `tenant_id`; `idx_projects_created_by` bắt đầu bằng `created_by` (FK tới bảng toàn cục `users`). Migration có `down()` (`MigrationLifecycleTest`); `schema_core_identity.sql` mục 9c (`SchemaMatchesReferenceTest`).
- [x] Factory `ProjectFactory` (`status()`, `archived()`, `createdBy()`), `ProjectMemberFactory` (`manager()`, `viewer()`); `DemoDataSeeder` có project. Test: `FactoriesTest`, `SeederTest` (kể cả bất biến thành viên project ⊆ thành viên workspace). Cách ly tenant: sweep, `AttackScenariosTest`, `ProjectScopeTest`.
- [x] Mọi cột khoá ngoại có chỉ mục dẫn đầu bằng cột đó (`ForeignKeyIndexTest`). Không có cột Confidential hay Sensitive mới.

**Endpoint mới (12 route `/projects`):**
- [x] Quét chéo tenant cho 10 route có `{project}` (2 route còn lại không có id trong đường dẫn, nằm ở ca header tenant giả).
- [x] Không nhận `tenant_id`, `id`, `status`, `status_before_archive`, `created_by`, `deleted_at` từ client (`$fillable` không có các cột đó; `PATCH` chặn `code`, `workspace_id`, `status`; `AttackScenariosTest`).
- [x] Lọc (`workspace_id`, `status`, `code`, `name`) và sắp xếp (`code`, `name`, `status`, `created_at`) qua whitelist của `ListQuery`, `per_page` tối đa 100; `filter[status]` và `filter[workspace_id]` được kiểm.
- [x] Permission và `data_scope` khai trong catalog; kiểm scope và vai trò ở `ProjectAccess`.
- [x] Validation, phân trang, đếm query không N+1 (danh sách project cho `TENANT` và `PARTICIPANT`, danh sách thành viên); test 401/403/404/409/422; có trong OpenAPI và `ApiContractTest` (so trường từng dòng của hai danh sách).

**Tác vụ nền, màn hình mới:** không có (giao diện thuộc P3-11).

## Điều lệch hoặc giới hạn cần nhớ

- **`ON DELETE RESTRICT` trên `projects` → `workspaces`** (theo user): đã thử xoá cứng tenant thì chuỗi cascade vẫn dọn sạch cả `workspaces` lẫn `projects` (test giữ lại làm chốt). `RESTRICT` trả mã `23001`, không phải `23503`.
- **Admin `TENANT` ngoài workspace tạo project không thành `MANAGER`**; project đó chưa có ai (audit `manager_user_id: null`). Admin vẫn chạm tới nhờ scope `TENANT`.
- **422 `workspace_not_found` trước 403** cho người có `PARTICIPANT`: lộ việc một id workspace trong chính tenant của họ có tồn tại hay không (theo cách của team, user chốt).
- **Đình chỉ ở mức tenant không gỡ dòng thành viên** (như P3-01): người bị đình chỉ vẫn nằm trong `project_members` nhưng không có quyền gì tới khi `ACTIVE` lại.
- **`PARTICIPANT` lọc bằng danh sách id project** (như workspace), đo lại ở P3-15 (backlog). **Danh sách thành viên chỉ trả `user_id`** (backlog, P3-11).
- **Lớp phòng thủ thêm:** bỏ `TenantScope` khi tìm project theo id (làm hỏng có chủ đích) thì sweep vẫn xanh vì RLS chặn trước; như ghi chú ở P2-04, RLS và `TenantScope` cùng canh, test chỉ chứng minh được lớp ngoài cùng.

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Schema/ConstraintsTest.php`, `RowLevelSecurityTest.php`, `MigrationLifecycleTest.php`, `FactoriesTest.php` | FK chéo tenant (3 ca), mã duy nhất trong tenant, 15 tổ hợp trạng thái × `status_before_archive`, trạng thái mặc định, vai trò thành viên, `RESTRICT` khi xoá workspace còn project (kể cả lưu trữ, xoá mềm), cascade, xoá tenant dọn sạch; RLS, vòng đời, factory | (thêm) |
| `tests/Schema/ProjectScopeTest.php` (mới) | `PARTICIPANT` theo project: 9 kiểu người, gỡ có hiệu lực ngay, gộp với `TENANT`, cột project thắng cột workspace, chỉ hỏi id khi cần, số câu lệnh cố định, `coversForUser`, hỏi thẳng hợp đồng | 19 |
| `tests/Auth/ProjectApiTest.php` (mới) | tạo (người tạo là `MANAGER` hay không), quyền tạo theo vai trò workspace, mã trùng, validate, danh sách và lọc theo scope, xem, sửa, cấm đổi mã/workspace/trạng thái qua `PATCH`, quyền sửa theo vai trò, 11 cặp chuyển trạng thái, lưu trữ và khôi phục từ 4 trạng thái, project lưu trữ chỉ đọc, xoá, thành viên (thêm/đổi/gỡ/danh sách), 5 kiểu người ngoài workspace, rời workspace thì rời project, không xoá workspace còn project, thứ tự khoá, số query cố định | 76 |
| `tests/Schema/ProjectPermissionsRolloutTest.php` (mới) | tenant cũ nhận năm quyền ở scope mặc định, không cấp lại thứ đã gỡ | 2 |
| `tests/Auth/CrossTenantRouteSweepTest.php` | 10 route `projects` có tham số, quét thêm `projects` và `project_members` | +10 |
| `tests/Auth/AttackScenariosTest.php` | header tenant giả, workspace và người của tenant khác, mass assignment (`status`, `status_before_archive`, `created_by`, `tenant_id`, `id`, `deleted_at`), project lưu trữ, người ngoài workspace hoặc bị đình chỉ/mời/đã rời, leo thang của người không phải `MANAGER`, SQL trong trường, bộ lọc và đường dẫn | +15 |
| `tests/Contract/ApiContractTest.php` | 12 endpoint `/projects` và mọi status đã khai; so trường từng dòng của danh sách project và thành viên; 409 `workspace_has_projects` | +2 |
| `tests/Auth/RbacMatrixTest.php` | năm quyền vào ma trận (Owner 48, Admin 42, Member 15, role tuỳ biến 5); 12 route thật theo 6 loại người | +6 |
| `SeederTest`, `PermissionCatalogTest`, `SystemRolesTest`, `PermissionSyncTest`, `TeamScopeTest` | dữ liệu mẫu có project; catalog, scope cho phép theo quyền, số quyền Admin; quyền giả của test đồng bộ đổi sang `gadget.*` (tên `project.*` đã là quyền thật) | (sửa) |

**Kết quả (22/12/2026, máy local, chạy tuần tự một tiến trình):** backend `vendor/bin/pest` **2197 test qua** (khoảng 17 phút); `composer lint` (Pint `--test`, PHPStan `--memory-limit=1G`, Deptrac) sạch; frontend Vitest **1435** qua (72 tệp), `npm run type-check` (`vue-tsc`) sạch. CI: xem trạng thái ở đầu trang.

## Làm hỏng có chủ đích

Mỗi lần sửa một chỗ trong mã, chạy lại test liên quan, rồi trả mã về như cũ. Bước 2.1 tự bắt một lỗi thật: CHECK cho lọt `ARCHIVED` kèm `status_before_archive = NULL`.

| Làm hỏng | Test đỏ |
| :-- | :-- |
| Lọc `PARTICIPANT` theo cột workspace trước cột project | `ProjectScopeTest` (5) |
| Mọi vai trò workspace mở project của nó | `ProjectScopeTest` (4) |
| Tính membership tenant bị đình chỉ | `ProjectScopeTest` (1; lần đầu lọt, đã thêm ca hỏi thẳng hợp đồng) |
| Tính workspace đã xoá | `ProjectScopeTest` (2) |
| Hỏi danh sách project cho mọi lần `PARTICIPANT` | `ProjectScopeTest` (1) |
| `VIEWER` của workspace tạo được project | `ProjectApiTest` (1) |
| Bỏ lối vào của `OWNER` workspace | `ProjectApiTest` (2) |
| Mọi vai trò trong project đều sửa được | `ProjectApiTest` (2) |
| `PLANNED` nhảy thẳng `COMPLETED` | `ProjectApiTest` (1) |
| Sửa được project lưu trữ | `ProjectApiTest` (1) |
| Bỏ khoá workspace khi tạo project | `ProjectApiTest` (1) |
| Người tạo thành `MANAGER` dù ngoài workspace | `ProjectApiTest` (1) |
| Xoá được workspace còn project | `ProjectApiTest` (1) |
| Rời workspace mà vẫn ở project | `ProjectApiTest` (1) |
| Bỏ sót project đã xoá mềm khi rời workspace | `ProjectApiTest` (1) |
| Gỡ nhầm project của workspace khác | `ProjectApiTest` (1) |
| Ai trong tenant cũng thêm được vào project | `ProjectApiTest` (3) |
| Bỏ khoá workspace trước project khi đổi thành viên | `ProjectApiTest` (1) |
| Đổi được thành viên của project lưu trữ | `ProjectApiTest` (1) |
| Lấy `status` từ thân request khi tạo | `AttackScenariosTest` (1) |
| Thêm trường chưa khai vào `ProjectMemberResource` | `ApiContractTest` (1) |
| Bỏ `TenantScope` khi tìm project theo id | không đỏ: RLS chặn trước (xem giới hạn ở trên) |
