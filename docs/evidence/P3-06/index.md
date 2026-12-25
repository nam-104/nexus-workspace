# Bằng chứng P3-06 · Thảo luận và bình luận

Trạng thái: **Xong (25/12/2026).** CI `main` ở `70b4155` ([lượt 51708877448](https://github.com/nam-104/nexus-workspace/actions/runs/51708877448)) xanh: Pest 3167 test, 37558 assertion; Vitest 1435; e2e với backend thật 733 (luồng 167, màn hình 115 và 451); e2e 842; Firefox 90; WebKit 89. Nhánh `feature/p3-06-comments` (từ `main` ở `7d6688f`) đã xoá. Mỗi bước một commit: 6.1 `2ce4920` (bảng, module, quyền), 6.2 `d1afb2e` (bộ làm sạch), 6.3 `f00ce00` (API bình luận, cache HTML), 6.4 `dd2b5da` (nhắc tên); bước 6.5 (ca tấn công, dữ liệu mẫu, Infection, tài liệu, bằng chứng) là commit cuối, `70b4155`.

## Làm gì

- **Module mới `Work`**, hai bảng `comments` và `comment_mentions` (khớp `docs/database/schema_core_identity.sql`). `Work` hỏi về task và project qua `Project\Contracts\WorkPlaces`, không chép lại luật phạm vi.
- **API** (6 route): `GET|POST /api/v1/tasks/{task}/comments`, `GET|POST /api/v1/projects/{project}/comments`, `PATCH|DELETE /api/v1/comments/{comment}`. Danh sách trả bình luận gốc kèm số trả lời; các trả lời lấy bằng `filter[parent_id]`; xếp cũ nhất trước, `sort=-created_at` để đảo.
- **Hai quyền mới:** `comment.create` (mặc định Admin, Member), `comment.moderate` (mặc định Admin). Tenant đang có tự nhận khi chạy migration.
- **Mã lỗi:** 409 `project_archived`; 422 `comment_parent_invalid`, `comment_mention_invalid` (kèm `user_ids`).
- **Audit:** `comment.created|updated|deleted`: ai làm, ở đâu; **không** chép nội dung hay người được nhắc.
- **Luật (đã chốt với user):**
  - Trả lời một cấp. `VIEWER` không bình luận, trừ khi là `OWNER` của workspace hoặc có quyền sửa mọi task (mọi project) của tenant.
  - Chỉ người viết sửa được. Xoá: người viết, `MANAGER`, `OWNER` của workspace, hoặc người có `comment.moderate`. Mất vai trò hoặc mất `comment.create` thì không sửa, xoá được bình luận cũ của mình.
  - Bình luận đã xoá mà còn trả lời thì giữ chỗ, `body`, `body_html` là `null`, `mentions` là `[]`; không sửa hay trả lời tiếp được.
  - Nhắc tên: thành viên đang hoạt động của project (kể cả `VIEWER`) và `OWNER` của workspace. Khi sửa chỉ kiểm người mới thêm. Người đã rời hoặc bị đình chỉ vẫn hiện tên ở bình luận cũ.
- **Dữ liệu mẫu:** mỗi tenant có một câu hỏi trên task, một trả lời (hai người nhắc nhau) và một bình luận của project, đi qua use case.

## Định dạng an toàn

- **Chỉ lưu chữ gốc** (Markdown, 1 đến 10.000 ký tự); HTML tạo lúc đọc bởi `Shared\Security\Sanitization\SafeMarkdown`, chỗ duy nhất được tạo HTML (test kiến trúc `SanitizationRulesTest`).
- **Hai lớp độc lập:** `league/commonmark` rồi `symfony/html-sanitizer`. Quyết định chọn thư viện ở [shared-foundation.md](../../architecture/shared-foundation.md).
- **172 mẫu tấn công** (`XssPayloads`) đều bị chặn, kể cả khi chỉ còn một trong hai lớp. Đã mở bằng Chromium, Firefox và WebKit của Playwright, không mẫu nào chạy được; lần thử này làm ở 6.2, trước vài chỉnh sửa giữ chữ cuối cùng.
- **Nhắc tên** ghi là `@{id người dùng}`. Tên được thoát HTML và chèn **sau** khi đọc cache (`Mentions::fill`), nên cache không chứa tên và đổi tên là thấy ngay. Id gõ bừa không hiện tên ai.
- **Cache** `t:{tenant}:v{n}:comment_html:v{luật}:{sha256}` trong Redis, một ngày. Luật đổi thì tăng `SafeMarkdown::VERSION` (có test nhắc).

## Danh sách bắt buộc mục 6

**Thành phần trong `Shared/`:**
- [x] `Security/Sanitization` (`SafeMarkdown`, `MarkdownSyntax`, `Mentions`): lý do kiến trúc là danh sách thẻ được phép phải có một bản duy nhất; đã ghi vào shared-foundation. Không phụ thuộc module nào.
- [x] Thuật toán làm sạch là của thư viện, không tự viết. Có Unit test (`SafeMarkdownTest`, `MentionsTest`).
- [x] `TenantCache` thêm `many()`, `putMany()` (`TenantCacheTest`).

**Module mới `Work`:**
- [x] Có trong bảng sở hữu của blueprint và `deptrac.yaml`; chỉ dùng `Project\Contracts` và `Shared`; Deptrac và test kiến trúc xanh.
- [x] Controller mỏng; nghiệp vụ và transaction ở `ManageComments`; phạm vi và vai trò ở `CommentAccess`; validation request tách khỏi validation nghiệp vụ.
- [x] `WorkPlaces` là contract vì `Work` không được đọc bảng của `Project`. Không thêm Repository hay `Base*`.

**Bảng mới có `tenant_id`:**
- [x] `tenant_id NOT NULL`, FK tới `tenants`. `comments` có `UNIQUE (tenant_id, id)`; `comment_mentions` có khoá chính `(tenant_id, comment_id, tenant_user_id)`, không có cột `id`.
- [x] Composite FK tới `projects`, `tasks`, `tenant_users` và bình luận gốc. FK tới task và tới bình luận gốc tách riêng, vì gộp lại thì `MATCH SIMPLE` bỏ qua kiểm tra khi `task_id` là `NULL` (`CommentSchemaTest`).
- [x] RLS bật, `FORCE`, có policy (`RowLevelSecurityTest`); `BelongsToTenant`; soft delete ở `comments`.
- [x] Migration có `down()` (`MigrationLifecycleTest`); tài liệu schema khớp (`SchemaMatchesReferenceTest`); khoá ngoại đều có chỉ mục (`ForeignKeyIndexTest`).
- [x] `CommentFactory` (`CommentSchemaTest`), dữ liệu mẫu (`SeederTest`). Không có cột Confidential hay Sensitive.

**Endpoint mới (6 route):**
- [x] Quét chéo tenant (`CrossTenantRouteSweepTest`); header tenant giả, id của tenant khác, mass assignment, leo quyền, SQL và tên chứa mã độc (`AttackScenariosTest`).
- [x] Không nhận `tenant_id`, `id`, nơi đặt, người viết, thời gian hay HTML từ client; `parent_id` khi sửa bị từ chối 422.
- [x] Lọc, sắp xếp qua whitelist; phân trang tối đa 100; số câu lệnh không đổi theo số bình luận, người viết và người được nhắc.
- [x] Ma trận quyền (`RbacMatrixTest`); 401/403/404/409/422; OpenAPI và `ApiContractTest`.

**Tác vụ nền, màn hình mới:** không có (thông báo ở P3-10, giao diện ở P3-13).

## Đồng thời

`CommentConcurrencyTest` giữ khoá trên kết nối thứ hai: mọi thao tác ghi chờ khi project hoặc task đang bị sửa, lưu trữ hay xoá, và không chờ nhau; trả lời chờ khi bình luận gốc đang bị xoá, và ngược lại. Không có test nhiều tiến trình riêng cho bình luận.

## Tốc độ (đo ở 6.3, một trang 100 bình luận)

| Nội dung | Lần đầu | Các lần sau (Redis) |
| :-- | :-: | :-: |
| Ngắn | khoảng 64 ms | |
| Dài 10.000 ký tự | 1.366 ms | khoảng 80 ms |

Task có 20.000 bình luận gốc và 60.000 trả lời: khoảng 75 ms, trang cuối khoảng 110 ms. Chưa đo lại sau 6.4, bước này thêm một truy vấn mỗi trang.

## Lỗi tìm được trong lúc làm

- **Tên không hiện trong HTML** (6.4): bộ làm sạch ghi `@` thành `&#64;`, nên dấu nhắc tên không được nhận ra. Test bắt được ngay lượt đầu.
- **Dấu nhắc tên dính liền sau địa chỉ web** (6.4, rà soát độc lập): link lấy mất ký tự `@`. Đã sửa ở `MarkdownSyntax`.
- **Hai bình luận trong cùng một giây bị đảo thứ tự** khi xếp mới nhất trước (6.3): `created_at` mất phần lẻ của giây. Đã sửa.
- **`predis/predis`** có 2 cảnh báo bảo mật, đã nâng lên 3.8.2 trên `main` (`45bb3d6`).

## Điều cần nhớ cho các task sau

- **P3-07 (activity log):** đọc `comment.created|updated|deleted`; audit có `project_id`, `task_id`, `parent_id`, không có nội dung.
- **P3-10 (thông báo):** đọc `comment_mentions`; **phải giới hạn số người nhắc trong một bình luận** (dự kiến 20 đến 50), hiện chỉ chặn bởi 10.000 ký tự (khoảng 250 người).
- **P3-13 (giao diện):** chỉ `v-html` với `body_html`; thẻ nhắc tên là `<bdi class="mention" data-user-id>`; người bị xoá hẳn khỏi tenant còn lại `@{id}`, hiển thị thành "Người dùng đã xoá"; kiểm lại XSS trên trang thật.
- **Nội dung cố tình viết để làm chậm** có thể khiến lần mở đầu tiên mỗi ngày mất nhiều giây; HTML được lưu theo từng 10 bình luận nên lần sau không làm lại từ đầu. Rà ở P3-15.
- **Giới hạn của Markdown:** link có `|` hoặc `[` trong đường dẫn bị cắt ở đó; `a.*, b.*` mất dấu sao nếu không đặt trong code.
- **Infection:** suite `comments` (`infection.comments.json5`, chạy tay bằng `mutation-phase3.yml`), không phải điều kiện của task này. Đã chạy sau khi đóng task ([lượt 51713130669](https://github.com/nam-104/nexus-workspace/actions/runs/51713130669), 25/12/2026, commit `8b42d82`): **MSI 99%**; 149 mutant, 131 bị bắt, 1 lọt (`Continue_`, `CommentReader.php:104`), 17 quá thời gian chờ nên không tính.

## Test

| Tệp | Nội dung | Số ca |
| :-- | :-- | :-: |
| `tests/Auth/CommentApiTest.php` (mới) | API, vai trò, phạm vi, nhắc tên, cache | 84 |
| `tests/Auth/CommentConcurrencyTest.php` (mới) | ai chờ ai | 2 |
| `tests/Schema/CommentSchemaTest.php` (mới) | ràng buộc, quyền cho tenant đang có | 10 |
| `tests/Unit/Security/SafeMarkdownTest.php`, `MentionsTest.php` (mới) | XSS, giữ chữ, nhắc tên | 334 |
| `tests/Architecture/SanitizationRulesTest.php` (mới) | một chỗ tạo HTML | 10 |
| `tests/Auth/AttackScenariosTest.php` | sáu nhóm tấn công vào bình luận | +13 |
| `CrossTenantRouteSweepTest`, `RbacMatrixTest`, `ApiContractTest`, `ConstraintsTest`, `RowLevelSecurityTest`, `SystemRolesTest`, `PermissionCatalogTest`, `TenantCacheTest`, `SeederTest` | thêm route, quyền, ràng buộc, dữ liệu mẫu | (sửa) |

**Kết quả (25/12/2026, máy local):** 1.676 ca của các bộ liên quan đều qua (`tests/Schema` 474, `tests/Feature` 206, kiến trúc và Unit 503, còn lại là kiểm chéo, tấn công, hợp đồng, bình luận); `composer lint` sạch. Lượt đầy đủ có 1 ca đỏ là lỗi của test (xem dưới); sau khi sửa và thêm 2 ca, chỉ chạy lại toàn bộ test bình luận. Pest đầy đủ để CI chạy.

**Test đỏ ngẫu nhiên đã sửa:** ca đếm số câu lệnh của một trang có lúc thừa một câu, vì `last_used_at` của token được ghi lại khi đồng hồ sang giây mới. Đã đứng đồng hồ trong lúc đếm, như các test khác của dự án; lặp 21 lần đều xanh.

**Rà soát độc lập cả nhánh (chỉ đọc):** không thấy lỗi trong code; một chỗ thiếu test (nhắc mới người đã bị gỡ khỏi tenant) đã bổ sung.

## Làm hỏng có chủ đích

Mỗi lần sửa một chỗ trong mã, chạy lại test liên quan, rồi trả mã về như cũ.

| Bước | Số phép | Bị bắt | Ghi chú |
| :-- | :-: | :-: | :-- |
| 6.1 | 14 | 14 | ràng buộc, RLS, quyền |
| 6.2 | 43 | 42 | phép còn lại không đổi kết quả vì lớp khác vẫn chặn |
| 6.3 | 44 | 43 | phép còn lại không đổi kết quả vì lớp khác vẫn chặn |
| 6.4 | 30 | 30 | 3 phép lọt ở lượt đầu, đã thêm test |
| 6.5 | 16 | 15 | nhận bình luận gốc ở nơi khác: RLS đã chặn tenant khác; cùng tenant thì `CommentApiTest` bắt (đã thử ở 6.3) |
