# Bằng chứng P1-10 - RBAC

Trạng thái: **xong** (11/11/2026). Bước 10.1 xong: CI xanh ở 00f2c4e (510 test, đúng bằng máy local, độ phủ `app/Shared` 97,4%). Bước 10.2 xong: CI xanh ở fb01891 (528 test, đúng bằng máy local). Bước 10.3 xong: CI xanh ở 18ba149 (563 test, đúng bằng máy local, độ phủ `app/Shared` 97,2%). Bước 10.4a xong: CI xanh ở 67b2af9 (593 test, đúng bằng máy local, độ phủ `app/Shared` 97,5%). Bước 10.4b xong: CI xanh ở 0d1b5e6 (640 test, đúng bằng máy local, độ phủ `app/Shared` 97,5%). Bước 10.5 xong: CI xanh ở 3aa3add (659 test, đúng bằng máy local, độ phủ `app/Shared` 97,5%; commit 77fb779 của 10.5 bị CI dừng ở `composer audit` vì 9 lỗ hổng Symfony mới công bố, đã nâng Symfony 8.1.11 ở 3aa3add). Bước 10.6 xong: CI xanh ở b718cd1 (692 test, đúng bằng máy local, độ phủ `app/Shared` 97,6%). Bước 10.7 xong: CI xanh ở 9e1187a, Infection đo 79% (xem mục 10.7). Kế hoạch và quyết định: [p1-10-rbac-ke-hoach.md](../../plan/p1-10-rbac-ke-hoach.md).

### Quyết định cho bước 10.7 (đã chốt với user)

1. Infection ở workflow riêng (tay, mỗi đêm, một lần khi file đổi), chỉ `app/Modules/Authorization`, chỉ nhóm `rbac`, một luồng; lần đầu đo thời gian và điểm.
2. Điểm dưới 70% thì viết thêm test trong 10.7 tới khi đạt rồi bật ngưỡng cứng; P1-10 chỉ "Xong" sau đó (không dời sang P1-16).
3. Test kiến trúc cấm ghi vào `roles`, `role_permissions`, `user_roles` vòng qua sự kiện của model.

## Bước 10.7 - Ma trận role x permission, kiểm tra chéo client, Infection

### Thay đổi

- `tests/Auth/RbacMatrixTest.php` (10 test): danh sách 27 quyền, quyền của Member (7), quyền của role tự tạo (4, scope hẹp có chủ đích) **viết tay** trong test, không tính từ catalog hay mặc định; một test khẳng định danh sách khớp catalog (thêm quyền mới là test đỏ cho tới khi cập nhật ma trận).
- Ma trận route: 5 loại người (Owner, Admin, Member, role tự tạo, không role) x 27 quyền, mỗi ô kiểm cả route `permission:<code>` (200/403) lẫn Gate; ô sai được nêu tên ("member on route workspace.update: expected 403, got 200").
- Ma trận endpoint role: 8 endpoint x 9 loại người (Owner, Admin, Member, không role, và 5 người chỉ giữ đúng một quyền `role.*`) = 72 ô; mỗi endpoint mở đúng cho quyền của nó (24 ô mở), đóng với bốn quyền còn lại.
- Token tích hợp (mọi ability) 403 và người chưa đăng nhập 401 trên cả 8 endpoint; cookie session của web app như token điện thoại (đọc và sửa; Member sửa bị chặn, tên role không đổi).
- `tests/Architecture/RbacWriteRulesTest.php` (21 test): quét `app/` tìm ghi vào 3 bảng vòng qua cache quyền; 18 mẫu nguồn chứng minh bắt đúng và không bắt nhầm (đọc, comment, bảng khác, module khác).
- `.github/workflows/mutation.yml` + `backend/infection.authorization.json5`: job Infection riêng (xem kế hoạch mục 6). Chạy được chỉ ở CI (máy này không PCOV). Cầu nối Pest với Infection: `backend/infection/phpunit-through-pest.php` (xem mục Infection bên dưới).

### Kiểm tra (cục bộ)

`composer lint` sạch; `pest` **723 test, 3194 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 692).

### Làm hỏng có chủ đích (21 phép; 19 bị bắt, 2 tương đương)

Ma trận: cho Member `workspace.update`, bỏ `member.view` của Member, cho Member `employee.salary.update`, Admin mất `audit.view`, bỏ một quyền khỏi catalog, 5 route đổi sang quyền khác (xoá hỏi `role.update`, tạo hỏi `role.view`, sửa hỏi `role.create`, đổi quyền hỏi `role.assign`, gán hỏi `role.update`), bỏ quyền của route xem role thành viên, middleware cho qua mọi người, middleware cho token tích hợp qua. Luật kiến trúc: thêm câu ghi thô có bí danh bảng vào code, xoá hàng loạt qua model, `saveQuietly` trên một role, và 5 phép làm hỏng chính luật (bỏ nhận bí danh, bỏ giới hạn quan hệ pivot, quét cả comment, không miễn model, bỏ ghi hàng loạt).

- **Tương đương (1):** bỏ middleware `human` khỏi nhóm route `roles`: middleware `permission:` đã chặn token tích hợp (nhiều lớp; test nhóm `members` vẫn có `human`).
- **Tương đương (2):** bỏ kiểm "là người" trong `RequirePermission`: `human` của route chặn trước; phép này bị bắt bởi test riêng ở `PermissionRouteTest` (route thử không gắn `human`).
- **Lỗi của chính phép thử:** phép "middleware cho qua mọi người" lần đầu thay chuỗi `403` nằm trong comment nên không đổi gì, sống sót giả; viết lại phép đúng thì bị bắt (5 test đỏ).
- **Lỗ hổng của luật, đã vá:** phép `saveQuietly` trên một biến (không có tên model trong câu lệnh) sống sót; luật giờ cấm mọi `*Quietly`/`withoutEvents` trong module Authorization.

### Lỗi và bài học

- Test endpoint dùng mã role cố định cho các ô tạo nên ô thứ hai gặp 409 `role_code_taken`; closure `fn` bắt biến theo giá trị nên bộ đếm không tăng, dùng mã ngẫu nhiên.
- Python ghi `\b` thành ký tự điều khiển (backspace) khi chuỗi không phải raw, làm hỏng regex trong test; dùng chuỗi raw và kiểm lại file bằng `grep` tìm ký tự `0x08`.
- Postgres lại tắt sau khi WSL dừng: `scripts\dev-up.ps1`.

### Infection (đo ở CI, 11/11/2026)

Run 42945102865 (commit 9e1187a), xanh, **56 phút 32 giây**, một luồng, chỉ `app/Modules/Authorization`, nhóm `rbac`:

| Chỉ số | Giá trị |
| :-- | :-- |
| Mutant sinh ra | 604 |
| Bị test giết | 478 |
| Lọt qua | 126 |
| Bỏ qua / timeout / không có test phủ | 0 / 0 / 0 |
| MSI = Covered MSI | **79%** (ngưỡng 70%) |

Ngưỡng 70 đã vào `mutation.yml` (mặc định của ô nhập và của lần chạy tự động); job nightly đỏ nếu điểm tụt dưới 70%. `--log-verbosity=all --debug` giữ lại để kiểm được lý do mỗi mutant bị giết.

**Lần chạy sau (fa09128, ngưỡng 70 đã bật): 78,64% (475 giết, 129 lọt, cũng xanh, 1 giờ 2 phút); điểm dao động quanh 78-79%.**

**126 mutant lọt qua (lần đo đầu), theo kiểu** (chưa xử lý, chọn không viết thêm test vì điểm đã đạt): 27 bỏ phần tử khỏi mảng (tập trung ở luật validate của `ReplaceRolePermissionsRequest` 21 và `ReplaceMemberRolesRequest` 10; có khả năng là chỗ test chưa đủ chặt), 45 về chuỗi và ép kiểu (`Concat`, `ConcatOperandRemoval`, `CastString`: phần lớn là định dạng khóa cache như `authz:perms:{version}:{user}`, bỏ `(string)`), độ dài `Str::random` 11/13 thay vì 12, bỏ `ksort($granted)`; số còn lại nằm chủ yếu ở `ManageRoles` (17) và `AssignRoles` (16), chưa mở từng cái. Việc đọc từng nhóm và viết test cho nhóm validate để lại cho lần nâng ngưỡng sau.

**Bốn lần job báo sai trước khi có số đo thật** (mỗi lần CI lộ một chỗ lệch giữa Infection và Pest, sửa trong `backend/infection/phpunit-through-pest.php`):

1. Infection hỏi `--version`: Pest trả 5.x nên Infection viết cấu hình kiểu PHPUnit 5, PHPUnit 13 từ chối. Script trả lời bằng phiên bản PHPUnit.
2. Báo cáo coverage gọi class test là `P\Tests\...`, JUnit của Pest ghi `Tests\...`: Infection không tìm thấy test. Script đổi tên trong JUnit sau mỗi lần chạy.
3. JUnit ghi đường dẫn file test tương đối, Infection nối thư mục tạm của nó vào trước nên Pest báo "Test file not found" và thoát lỗi; **cả 604 mutant bị tính là "bị giết" (100% giả)**. Script đổi sang đường dẫn tuyệt đối.
4. Infection chỉ coi mutant sống sót khi đầu ra có `OK (` như PHPUnit; Pest viết `Tests: N passed`, nên 134 mutant có toàn bộ test đạt vẫn bị tính là "bị giết". Script chạy Pest trong tiến trình con và thêm dòng `OK (` khi mã thoát là 0.

Bài học: chỉ tin điểm Infection sau khi đọc log của vài mutant (test đỏ thật, không có dòng "not found", và có mutant lọt qua); 100% ngay lần đầu là dấu hiệu cầu nối báo sai. Ngoài ra `timeout` mặc định 10 giây khiến 457 mutant bị bỏ qua vì test dùng PostgreSQL thật; đặt 120 giây trong `infection.authorization.json5`.

**Hai test đếm truy vấn chập chờn ở CI (nguyên nhân đã tìm ra ở P1-11 bước 11.2: `last_used_at` của token vắt qua ranh giới giây; sửa bằng cách cố định đồng hồ, xem [bằng chứng P1-11](../P1-11/index.md))** (`RoleApiTest` lệch 11/10, `SensitiveFieldsTest` lệch 8/7; không tái hiện ở máy, đã thêm danh sách câu SQL vào thông báo lỗi). Giả thuyết chưa kiểm chứng: `last_used_at` của token lưu theo độ chính xác giây, nên một lần gọi vắt qua giây kế tiếp sinh thêm một `UPDATE`. Nếu tái diễn: đọc danh sách SQL trong thông báo, nếu đúng thì cố định thời gian trong test (`Carbon::setTestNow`).

### Chưa kiểm chứng

- ~~Hai test đếm truy vấn chập chờn nói trên: nguyên nhân chưa xác nhận.~~ Đã xác nhận và sửa ở P1-11.2.
- Chưa mở từng mutant lọt qua ở `ManageRoles`, `AssignRoles` và luật validate.

### Quyết định cho bước 10.6 (đã chốt với user)

1. Trước P1-11, trường nhạy cảm chỉ hiện cho người có quyền ở scope `TENANT`; scope hẹp hơn (`OWN`, `DEPARTMENT`) thì ẩn (thà ẩn nhầm còn hơn lộ nhầm). Chỗ móc cho P1-11 là contract `SensitiveDataAccess`, nhận cả bản ghi.
2. Bỏ hẳn trường khỏi response, không trả `null`; helper test hợp đồng cho phép trường được bảo vệ vắng mặt.
3. Token tích hợp không bao giờ thấy trường nhạy cảm.
4. Phía ghi (Phase 2): gửi trường nhạy cảm mà thiếu quyền `.update` thì 403 `forbidden`, không lặng lẽ bỏ qua; đã ghi vào P2-03 và security-policy.

## Bước 10.6 - Cắt trường nhạy cảm trong API Resource

### Thay đổi

- `App\Shared\Http\Resources\GuardedResource`: Resource khai báo `guardedFields()` (trường => quyền) và viết các trường trong `fields()`; `toArray()` là `final` nên mọi đường render (một bản ghi, collection, `ListResponse`) đều bỏ trường người gọi không được xem. Khai báo trường không có trong `fields()` là lỗi lập trình (ném lỗi).
- **Lệch so với đề xuất:** dùng lớp cha thay cho trait. Một class tự viết `toArray()` sẽ lặng lẽ đè method của trait và bỏ qua việc cắt; với lớp cha, PHP cấm đè `final`, không cần test kiến trúc riêng cho chuyện đó.
- Contract `App\Shared\Contracts\SensitiveDataAccess` (chỗ móc cho P1-11), triển khai `ScopedSensitiveDataAccess` ở module Authorization: chỉ người (không phải token tích hợp), có tenant, giữ quyền ở scope `TENANT`; quyền không có trong catalog thì ném lỗi. Quyền của người gọi đọc một lần mỗi request (nhớ trên request theo tenant + người), nên danh sách nhiều dòng không tốn thêm truy vấn.
- Test kiến trúc `SensitiveFieldRulesTest`: Resource trả về trường có tên nhạy cảm (lương, phụ cấp, ngân hàng, hợp đồng, CCCD, hộ chiếu, mã số thuế, bảo hiểm, ngày sinh, địa chỉ nhà, sức khoẻ...) mà không kế thừa `GuardedResource` và khai báo trong `guardedFields()` thì đỏ; 7 mẫu nguồn chứng minh luật bắt đúng và không bắt nhầm (comment, trường thường).
- Helper hợp đồng: `expectDocumented(..., guarded: [...])` + `OpenApiSpec::withoutHidden` cho phép trường được bảo vệ vắng mặt, ở mọi tầng; trường khác vắng vẫn là vỡ hợp đồng. Chưa có endpoint thật nào dùng (API nhân viên ở P2-03).

### Kiểm tra (cục bộ)

`tests/Auth/SensitiveFieldsTest.php` (24 test, Resource mẫu `tests/Support/Resources/SampleEmployeeResource.php` thay cho module nhân viên ở Phase 2): ma trận 11 ca (Owner, Admin thấy đủ; Member, không role, quyền ở `DEPARTMENT`/`OWN`, chỉ có `.update` không thấy; mỗi quyền `TENANT` mở đúng một trường); bỏ hẳn trường, còn `null` thì vẫn hiện cho người được xem; collection và danh sách phân trang cắt mọi dòng; số truy vấn 30 dòng bằng 1 dòng (Admin và Member); token tích hợp có mọi ability không thấy; không tenant hoặc không đăng nhập không thấy; cookie session của web app như Bearer; đổi role có tác dụng ở request kế tiếp; dùng quyền của workspace trong request; cùng một request chạy lần lượt hai workspace hoặc đổi người thì không dùng nhầm quyền cũ; khai báo sai (trường không có, quyền không có trong catalog) ném lỗi. Thêm 8 test kiến trúc, 1 test helper hợp đồng.

Tổng cục bộ: `composer lint` sạch; `pest` **692 test, 3149 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 659).

### Làm hỏng có chủ đích (15 phép; 14 bị bắt, 1 tương đương)

Không bỏ trường, chấp nhận khai báo trường không có, scope nào cũng hiện, bỏ kiểm catalog, cho token tích hợp qua, không nhớ quyền trong request (số truy vấn tăng theo số dòng), nhớ mà trả rỗng, khoá nhớ bỏ tenant, khoá nhớ bỏ người, helper hợp đồng cho vắng mọi trường, helper không xét tầng con, luật kiến trúc không xét `extends`, đọc khai báo từ cả class, đọc cả comment.

- **Tương đương:** bỏ kiểm "có tenant" trong `ScopedSensitiveDataAccess`: `PermissionChecker::effective()` đã trả rỗng khi không có tenant (giữ lại để phòng thủ nhiều lớp).
- Hai phép về khoá nhớ lúc đầu sống sót; thêm test "cùng một request chạy lần lượt hai workspace rồi đổi người" thì bắt được (`TenantContext` cấm lồng tenant khác, nên chỉ xảy ra với route không gắn tenant chạy lần lượt từng workspace).

### Lỗi và bài học

- `php artisan test --parallel` làm cạn kết nối PostgreSQL ("remaining connection slots are reserved"); chạy tuần tự như CI.
- PHPDoc đặt trên `it(...)` không áp vào closure của Pest: dataset dùng chuỗi thay cho mảng để PHPStan biết kiểu.

### Chưa kiểm chứng

- Dữ liệu nhạy cảm lọt qua đường khác (xuất file, log, ví dụ OpenAPI, thông báo lỗi, `Model::toArray()` trả thẳng ra response): luật kiến trúc chỉ nhìn tên trường trong Resource; làm cùng từng tính năng.
- Scope hẹp cho trường nhạy cảm: chờ P1-11.

### Quyết định cho bước 10.5 (đã chốt với user)

1. Chỉ Owner gán hoặc gỡ role Admin.
2. Gán được cho thành viên `ACTIVE` và `INVITED` (người được mời chuẩn bị sẵn role, nhưng chưa có quyền gì cho tới khi `ACTIVE`). Người khác (đình chỉ, đã rời, không thuộc workspace) như không tồn tại: 404.
3. Không ai tự đổi role của mình, kể cả Owner (403 `own_roles`).

## Bước 10.5 - Gán role cho thành viên

### Thay đổi

- `GET /members/{user}/roles` (`role.view`) và `PUT /members/{user}/roles` (`role.assign`, body `{"roles": [role_id, ...]}`, thay toàn bộ, tối đa 20).
- `AssignRoles`: người đổi khác người được đổi; thành viên `ACTIVE`/`INVITED` (qua `MembershipVerifier::isActiveOrInvited`, không vượt ranh giới module); khóa advisory theo (tenant, user); role không thuộc workspace hay không tồn tại: 422; chỉ kiểm các role **thay đổi** (thêm hoặc gỡ), role giữ nguyên không kiểm; cả lần đổi là tất cả hoặc không gì. Ghi qua `UserRole` nên cache quyền được làm mới.
- `RoleChangeGuard::assertMayAssign`: role Owner không gán được (422 `owner_role_not_assignable`); Owner của workspace gán/gỡ mọi role khác; role Admin chỉ Owner (403 `role_owner_only`); người khác phải có mọi quyền của role với scope bằng hoặc rộng hơn (403 `role_exceeds_your_permissions`), **cả khi gỡ**, nên không ai tước được role mạnh hơn mình. Phần so quyền dùng chung với `assertMayChange`.
- **Lệch so với đề xuất:** người không tìm thấy trả 404 với mã chung `not_found` (không phải `member_not_found`), vì quy ước chỉ cho lỗi nghiệp vụ 403/409/422 và mọi 404 dùng một mã; vẫn không lộ người đó có tồn tại hay không.

### Kiểm tra (cục bộ)

`tests/Auth/MemberRolesTest.php` (18 test) và 1 test hợp đồng (mọi mã trạng thái của 2 endpoint): xem role của thành viên `ACTIVE`/`INVITED`; đình chỉ, đã rời, thuộc workspace khác, người lạ, id không tồn tại hay không phải UUID đều 404 và không đổi gì; thay role và người được gán thấy quyền ngay (cả khi gỡ hết); không tự đổi role (cả Owner); chỉ Owner gán/gỡ Admin, Admin vẫn gán được role thấp hơn; không gán role Owner; không gán role rộng hơn mình, không gỡ role mạnh hơn mình, tất cả hoặc không gì; role mạnh hơn giữ nguyên thì không chặn; người được mời có role nhưng không có quyền cho tới khi `ACTIVE`; 7 dạng body sai đều 422; `role.view` chỉ xem, không gán; Member và token tích hợp bị 403, thiếu đăng nhập 401.

Tổng cục bộ: `composer lint` sạch; `pest` **659 test, 3032 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 640).

### Làm hỏng có chủ đích (20 phép; 19 bị bắt, 1 tương đương)

Cho tự đổi role, bỏ kiểm thành viên, cho gán người bị đình chỉ, không cho gán người được mời, bỏ qua id lạ, không kiểm role thêm, không kiểm role gỡ, kiểm cả role giữ nguyên, không gỡ, gỡ bằng câu SQL trực tiếp (cache không làm mới), cho gán role Owner, Owner không được miễn, Admin gán được Admin, gán không so quyền, sửa role bỏ kiểm "sau", cho quá 20, cho trùng, gán chỉ cần `role.view`, xem không cần quyền.

- **Tương đương:** bỏ transaction riêng của `AssignRoles`: cả request đã nằm trong transaction của context tenant (như 10.2).

### Lỗi và bài học

- Test kiến trúc cache chặn mọi `->keys(` (client Redis có `keys()`), kể cả `Collection::keys()`: giữ luật chặt, code dùng `array_keys(...)`.

### Quyết định cho bước 10.4 (đã chốt với user)

1. Chỉ được sửa hoặc xóa một role khi người sửa có **mọi quyền của role đó với scope bằng hoặc rộng hơn**, xét cả trước và sau khi sửa; không sửa role mình đang giữ (trừ Owner); role Admin chỉ Owner sửa; role Owner không sửa được. Dùng chung hàm kiểm tra với việc gán role (10.5).
2. `code` của role cố định sau khi tạo: `PATCH` chỉ nhận `name`; `code` dạng `^[a-z][a-z0-9_]{1,49}$`, không trùng mã hệ thống.
3. Tách 10.4a (công cụ danh sách dùng chung ở `Shared/Database/Query`, vì `GET /roles` là endpoint danh sách đầu tiên) và 10.4b (API role).

## Bước 10.4b - API quản lý role

### Thay đổi

- Endpoints (cần `X-Tenant-ID`, người thật, quyền tương ứng): `GET /roles` (`role.view`), `POST /roles` (`role.create`), `GET /roles/{role}` (`role.view`), `PATCH /roles/{role}` (`role.update`, chỉ `name`), `PUT /roles/{role}/permissions` (`role.update`, thay toàn bộ danh sách), `DELETE /roles/{role}` (`role.delete`). Trong tài liệu OpenAPI, tham số là `{role_id}` (Scribe đổi tên tham số gắn model).
- `RoleChangeGuard` (dùng chung với 10.5): role Owner không đổi được (409 `system_role_protected`); Owner của workspace đổi được mọi role khác; role Admin chỉ Owner đổi (403 `role_owner_only`); không đổi role mình đang giữ (403 `role_held_by_you`); còn lại phải có mọi quyền của role với scope bằng hoặc rộng hơn, **trước và sau** khi đổi (403 `role_exceeds_your_permissions`, `details.permissions` liệt kê quyền thiếu). `PermissionChecker` thêm `effective()` để lấy cả tập quyền một lần.
- `ManageRoles`: tạo role không có quyền (tối đa 100 role mỗi workspace, 409 `role_limit_reached`; mã trùng 409 `role_code_taken`, có khóa advisory theo tenant và bắt cả lỗi UNIQUE của CSDL); đổi tên; thay quyền (chỉ thay quyền còn hiệu lực, giữ grant của quyền đã ngưng dùng để khi quyền quay lại thì như cũ); xóa (role hệ thống 409, role đang được gán 409 `role_in_use`). Mọi ghi qua model nên cache quyền được làm mới.
- Validate: `code` `^[a-z][a-z0-9_]{1,49}$`, không phải `owner`/`admin`/`member`; tên không có ký tự điều khiển, tối đa 100; `PATCH` gửi `code` hay `is_system` thì 422; danh sách quyền: mã trong catalog, không trùng, mỗi phần tử chỉ có `code`/`data_scope`, quyền dữ liệu bắt buộc `data_scope` (`OWN`/`DEPARTMENT`/`TENANT`), quyền bật/tắt không nhận `data_scope`.
- `RoleResource`: `id, name, code, is_system, editable, permissions[{code, data_scope}], created_at, updated_at`; role Owner hiện mọi quyền của catalog ở `TENANT` và `editable: false`. Danh sách nạp kèm quyền một lần (số truy vấn không đổi theo số role).
- Test hợp đồng: helper đọc được nhiều ví dụ cho cùng một mã trạng thái (Scribe ghi thành `oneOf`), và danh sách route dùng cùng quy tắc đổi tên tham số gắn model như Scribe.
- Test kiến trúc về file: bỏ qua **khai báo** method trùng tên hàm PHP (`function rename(`), vẫn bắt lời gọi thật (đã thử).

### Kiểm tra (cục bộ)

`tests/Auth/RoleApiTest.php` (46 test) và 1 test hợp đồng mới (mọi mã trạng thái của 6 endpoint): danh sách đúng tenant, sắp xếp/phân trang/422; số truy vấn cố định (10) dù thêm 10 role; xem role của tenant khác, id không tồn tại hay không phải UUID đều 404; Member và token tích hợp bị 403, thiếu đăng nhập 401, thiếu tenant 400; tạo role (10 dạng mã sai/trùng/dành riêng), cùng mã ở hai workspace được, giới hạn 100; đổi tên không đổi mã; luật đổi role cho cả đổi tên và thay quyền; không đổi role mình giữ (trừ Owner); không đụng role mạnh hơn mình (đổi tên, thay quyền, xóa); thay quyền và người giữ role thấy ngay; 11 dạng danh sách quyền sai đều 422 và không đổi gì; không cấp quyền mình không có hay scope rộng hơn; giữ grant của quyền đã ngưng dùng; xóa role không dùng, không xóa role hệ thống hay role đang gán; không đụng role của tenant khác; **ma trận endpoint x quyền**: mỗi endpoint chỉ cần đúng quyền của nó.

Tổng cục bộ: `composer lint` sạch; `pest` **640 test, 2872 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 593).

### Làm hỏng có chủ đích (30 phép; 28 bị bắt, 2 tương đương)

Đổi được role Owner, Owner không được miễn, mở role Admin, đổi được role mình giữ, không kiểm "trước", không kiểm "sau", không so scope, bỏ giới hạn, bỏ grant quyền ngưng dùng, không gỡ quyền, không cập nhật scope, đổi tên/xóa/thay quyền bỏ qua guard, xóa role đang dùng, cho đổi `code`, nhận mã dành riêng, regex mã lỏng, quyền dữ liệu thiếu scope, quyền bật/tắt có scope, khóa thừa, trùng mã quyền, danh sách không cần quyền, tạo chỉ cần `role.view`, xóa chỉ cần `role.update`, role Owner hiện grant lưu trữ, danh sách N+1, xem role hiện quyền ngưng dùng.

- **Tương đương:** (a) bỏ kiểm tra mã trùng trong use case: ràng buộc UNIQUE của CSDL vẫn cho 409 `role_code_taken`; (b) bỏ `whereUuid` trên route: `HasUuids` của Laravel đã trả 404 cho id không phải UUID.
- **Lần đầu thoát:** "tạo chỉ cần `role.view`" và "xóa chỉ cần `role.update`" vì test chỉ dùng Admin (đủ quyền) và Member (không quyền); đã thêm ma trận endpoint x quyền.

### Lỗi và bài học

- `filter[system]=banana` sẽ thành lỗi ép kiểu của PostgreSQL (500): đã bỏ bộ lọc này (chưa cần); `ListQuery` chỉ nên lọc cột chuỗi cho tới khi có kiểm tra giá trị theo kiểu.
- Test kiến trúc về file báo nhầm lần hai (sau `touch()` ở P1-09): sửa luật thay vì đổi tên method.
- Test đếm truy vấn phải làm ấm trước (lần đầu có cập nhật `last_used_at` của token và cache quyền trống).

### Chưa kiểm chứng

- Hai người sửa cùng một role thì người sau thắng (chưa có khóa lạc quan); chưa ghi audit (P1-12).

## Bước 10.4a - Công cụ danh sách dùng chung (`Shared/Database/Query`)

### Thay đổi

- `ListQuery`: mỗi tài nguyên khai báo whitelist lọc và sắp xếp (tên công khai trỏ tới cột, client không bao giờ gọi tên cột), thứ tự mặc định, cột phá hòa (mặc định `id`). Cú pháp `?filter[field]=value&sort=-created_at,name&page=2&per_page=50`. Lọc bằng một giá trị. `per_page` mặc định 20, quá 100 thì cắt về 100. Thứ tự luôn kết thúc bằng cột phá hòa nên các trang không trùng hay sót dòng. Dùng được cho cả Eloquent và query builder.
- Sai thì **422 `validation_failed`**, nêu tên trường (`sort`, `filter`, `filter.<field>`, `page`, `per_page`), không âm thầm bỏ qua. Thứ tự mặc định được kiểm theo cùng luật ngay khi khai báo (lỗi lập trình thì ném ngay, không để mọi request bị 422).
- `ListResponse::of($page, Resource::class)`: `{ "data": [...], "meta": { "current_page", "per_page", "total" } }`, mỗi phần tử đi qua API Resource.

### Kiểm tra (cục bộ)

`tests/Schema/ListQueryTest.php` (30 test): mặc định 20 và meta đúng; cắt 100; sắp xếp tăng/giảm/nhiều trường; phá hòa đúng thứ tự `id` cả khi thứ tự vật lý trong bảng đã khác (sau UPDATE); lọc theo whitelist; 21 dạng tham số sai đều 422 đúng trường (cột ngoài whitelist, tên cột thay vì tên công khai, `--name`, dấu phẩy thừa, trùng trường, mảng, chuỗi SQL, trang 0/âm/chữ/thập phân/quá lớn, `per_page` 0/rỗng/mảng/âm...); số nguyên hợp lệ; Eloquent; thứ tự mặc định sai bị từ chối khi khai báo; `{data, meta}` qua Resource.

Tổng cục bộ: `composer lint` sạch; `pest` **593 test, 2503 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 563).

### Làm hỏng có chủ đích (15 phép, bắt 15)

Bỏ cắt 100, đổi mặc định 20, bỏ qua sort lạ, cho `--`, cho trùng trường, bỏ chiều giảm, bỏ cột phá hòa, bỏ qua filter lạ, cho filter mảng, không áp filter, cho trang 0, regex trang lỏng, không kiểm thứ tự mặc định, `total` sai, phần tử không qua Resource.

- **Lần đầu thoát (2):** "bỏ cột phá hòa" vì PostgreSQL trả theo thứ tự vật lý trùng thứ tự `id`, đã thêm UPDATE để xáo thứ tự vật lý; "cho trang 0" dạng số nguyên, đã thêm ca số nguyên.
- **Lỗi tìm ra khi viết test:** thứ tự mặc định `name,-name` từng được chấp nhận khi khai báo nhưng làm mọi request không có `sort` bị 422; giờ kiểm theo cùng luật với `?sort=`.

## Bước 10.3 - Kiểm tra quyền: PermissionChecker, cache theo phiên bản, Gate, middleware

### Thay đổi

- Contract `Shared\Contracts\PermissionChecker` (`allows`, `scope`), cài đặt `RolePermissionChecker` ở module Authorization:
  - không phải thành viên `ACTIVE` (mời, đình chỉ, đã rời): không có quyền gì, kể cả khi có cờ owner hay có role;
  - Owner (`is_owner`, thành viên `ACTIVE`): mọi quyền của catalog ở scope `TENANT`, không cần role;
  - người khác: hợp các role trong **tenant đang xét**, scope rộng nhất thắng, bỏ quyền đã ngưng dùng;
  - mã không có trong catalog: ném lỗi (lỗi lập trình, không âm thầm từ chối); ngoài context tenant: không cho gì.
- `MembershipVerifier` thêm `isActiveOwner`. Membership và cờ owner đọc **mỗi lần** (không cache, như `IdentifyTenant`); chỉ tập quyền suy ra từ role được cache (`TenantCache`, 10 phút).
- `PermissionCacheVersion`: khóa cache gồm phiên bản toàn cục (catalog) và phiên bản của tenant. Đổi phiên bản bằng token ngẫu nhiên, **chỉ sau khi transaction commit**; người đọc lấy phiên bản trước khi truy vấn, nên tập quyền tính từ dữ liệu cũ nằm dưới phiên bản cũ và không bao giờ được trả sau thay đổi. Rollback không đổi phiên bản.
  - Tenant: lưu/xóa `RolePermission` (attach, detach, sync, updateExistingPivot), lưu/xóa `UserRole`, xóa `Role` (cascade).
  - Toàn cục: `SyncPermissions` khi có thay đổi.
- Gate: mỗi mã của catalog là một ability (`Gate::authorize('role.view')`), cùng quy tắc với middleware; người gọi không phải người (token tích hợp) bị từ chối.
- Middleware `permission:<mã>` (`RequirePermission`), chạy trong context tenant nhờ danh sách ưu tiên (đặt sau `IdentifyTenant`), kể cả khi route khai báo ngược thứ tự; nhiều `permission:` thì cần đủ tất cả; token tích hợp: 403.
- Token tích hợp: controller dùng `integration_token.manage`; bỏ Gate tạm `manage-integration-tokens` (P1-09). Owner vẫn được; giờ Admin cũng được (mặc định có quyền này), Member thì không.

### Kiểm tra (cục bộ)

`tests/Schema/PermissionCheckerTest.php` (15 test) và `tests/Auth/PermissionRouteTest.php` (20 test):

| Yêu cầu | Kết quả |
| :--- | :--- |
| Tính đúng khi nhiều role | Đạt: hợp quyền, scope rộng nhất thắng, chỉ role của tenant đang xét |
| Owner có cả quyền mới thêm | Đạt: mọi mã của catalog ở `TENANT`, không cần role |
| Thành viên không `ACTIVE` | Đạt: mời, đình chỉ, đã rời đều không có quyền (cả owner/admin); bị đình chỉ giữa chừng thì request kế bị 403 |
| Cache bị vô hiệu ngay khi đổi | Đạt: cấp, thu, gán, gỡ, xóa role, đồng bộ catalog; đổi trên một request, request sau thấy ngay; thay đổi đi tắt (không qua model) thì không thấy, chứng minh cache thật sự được dùng; thông báo chỉ sau commit, rollback thì không |
| Không rò giữa tenant | Đạt: phiên bản và tập quyền của A không ảnh hưởng B |
| Qua PgBouncer | Đạt (10 vòng xen kẽ hai tenant) |
| Số truy vấn cố định | Đạt: khi cache ấm, mỗi lần kiểm tra 2 truy vấn membership (owner: 1), không truy vấn role |
| 3 loại client | Đạt: cookie và token mobile qua RBAC; token tích hợp (kể cả `*`) bị 403 ở route có `permission:` và Gate trả false |
| Gate quản lý token tích hợp | Đạt: Owner, Admin 201/200; Member 403 |
| Mã quyền trên route | Đạt: mọi `permission:` của các route đều có trong catalog; mỗi mã có một ability Gate |

Tổng cục bộ: `composer lint` sạch; `pest` **563 test, 2458 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 528).

### Làm hỏng có chủ đích (24 phép; 23 bị bắt, 1 tương đương)

Không nhận Owner, bỏ yêu cầu membership, kiểm owner bỏ qua trạng thái và tenant, cho mã lạ, ngoài context cho tất cả, scope hẹp nhất thắng, tính quyền ngưng dùng, khóa cache thiếu phiên bản, thiếu user, bỏ cache, đổi phiên bản trước commit, bỏ phiên bản toàn cục, pivot lưu/xóa không đổi phiên bản, gán/gỡ không đổi, xóa role không đổi, đồng bộ không đổi, middleware cho token tích hợp qua, middleware cho mọi người, Gate cho token tích hợp, Gate cho mọi người, bỏ thứ tự ưu tiên sau `tenant`.

- **Tương đương:** bỏ điều kiện `ur.tenant_id = <tenant>` trong truy vấn quyền: RLS của `user_roles`/`role_permissions` đã giới hạn trong tenant; điều kiện giữ lại làm lớp thứ hai.
- **Lần đầu thoát:** "bỏ thứ tự ưu tiên" ban đầu không bị bắt vì nhóm `api` có `SubstituteBindings`, tự kéo `tenant` lên trước. Đã thêm route không thuộc nhóm `api`, khai báo `permission:` trước `tenant`.

### Lỗi và bài học

- Gate của Laravel **không** tự từ chối khi kiểu tham số không khớp người gọi: nó vẫn gọi callback với model `Tenant` của token tích hợp và gây lỗi 500. Test token tích hợp bắt được; callback nhận `object` và tự kiểm tra là người.

### Chưa kiểm chứng

- Ghi trực tiếp vào `user_roles`/`role_permissions` không qua model sẽ không đổi phiên bản (tối đa 10 phút cũ). Chưa có test kiến trúc cấm ghi như vậy; API ở 10.4/10.5 sẽ ghi qua model.

## Bước 10.2 - Role hệ thống của mỗi tenant

### Thay đổi

- `ProvisionSystemRoles` (chạy trong context tenant): tạo Owner, Admin, Member (`is_system`) **nếu còn thiếu**, kèm quyền mặc định của catalog (chỉ quyền chưa bị đánh dấu ngưng dùng). Role đã có thì giữ nguyên như tenant đã chỉnh (tên, quyền, scope), nên chạy lại không hoàn tác tùy biến. Owner không có dòng quyền nào. Nếu một role tùy chỉnh đã dùng mã `owner`/`admin`/`member` thì từ chối (409 `role_code_reserved`) và không tạo gì.
- Lệnh `authorization:provision-system-roles` (`--tenant=`, `--fail-fast`): chạy cho mọi tenant `ACTIVE`, báo từng tenant "created ..." hoặc "up to date", tenant lỗi không chặn tenant khác và lệnh trả mã lỗi.
- Bất biến trên model `Role`: role hệ thống không xóa được, không đổi mã (409 `system_role_protected`); `is_system` không bao giờ đổi; mã `owner`/`admin`/`member` dành riêng cho role hệ thống (422 `role_code_reserved`); đổi tên role hệ thống thì được. Xóa tenant vẫn xóa các role của nó (cascade ở CSDL).
- `SyncPermissions`: quyền **mới** trong catalog được cấp, với scope mặc định, cho Admin/Member hệ thống của mọi tenant ngay trong transaction đồng bộ (chuyển sang role BYPASSRLS bằng `SET LOCAL ROLE`). Quyền được khôi phục không tính là mới, và quyền tenant đã bỏ không bị cấp lại; role tùy chỉnh và Owner không nhận gì.

### Kiểm tra (cục bộ)

Test ở `tests/Schema/SystemRolesTest.php` (18 test): tạo đủ ba role với quyền đúng catalog; chạy lại không đổi gì và giữ tùy biến (bỏ quyền, nới scope, đổi tên); chỉ tạo role còn thiếu; không đụng tenant khác; từ chối role tùy chỉnh trùng mã; không cấp quyền ngưng dùng; không xóa/đổi mã/đổi `is_system`; mã dành riêng khi tạo và khi đổi tên; xóa tenant vẫn xóa role; quyền mới cấp cho Admin/Member của mọi tenant đúng một lần, không cấp lại sau khi tenant bỏ; quyền khôi phục không cấp lại; lệnh chạy cho tenant `ACTIVE` (bỏ qua `SUSPENDED`), chạy lại không đổi, báo lỗi tenant hỏng mà vẫn làm tenant khác.

Tổng cục bộ: `composer lint` sạch; `pest` **528 test, 2294 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 510).

### Làm hỏng có chủ đích (17 phép; 15 bị bắt, 2 tương đương)

Cấp lại quyền cho role đã có, nhận role tùy chỉnh làm role hệ thống, Owner nhận quyền mặc định, cấp quyền ngưng dùng, sai scope mặc định, cho xóa role hệ thống, cho đổi mã, cho đổi `is_system`, bỏ kiểm mã dành riêng khi tạo, khi đổi tên, đồng bộ không cấp quyền mới, cấp cho role tùy chỉnh, cấp cả quyền khôi phục, bỏ `SET LOCAL ROLE`, lệnh nuốt lỗi. **Tương đương:** (a) bỏ transaction riêng của `ProvisionSystemRoles`: nó luôn chạy trong `TenantContext::run`, vốn đã là một transaction; giữ lại để an toàn khi được gọi ở chỗ khác; (b) đồng bộ duyệt cả Owner: catalog không cho khai báo mặc định cho Owner nên không có gì để cấp.

### Chưa kiểm chứng

- Lệnh chỉ chạy cho tenant `ACTIVE` (theo `TenantRunner`); tenant đang bị khóa sẽ thiếu role cho tới khi được mở lại và chạy lệnh. Từ P1-12, tenant mới được cấp role khi tạo.
- Chưa chặn ghi quyền vào role Owner ở mức CSDL; API ở 10.4 sẽ từ chối.

## Bước 10.1 - Danh sách quyền (catalog) và model bảng nối

### Thay đổi

- `Authorization\Domain\PermissionCatalog`: 27 permission theo mục 4 của kế hoạch. Mỗi permission (`PermissionDefinition`) có mã `<đối tượng>.<hành động>`, cờ có `data_scope` hay không (chỉ `department.*`, `employee.*`; các quyền còn lại chỉ có hoặc không, lưu scope `TENANT`), và quyền mặc định cho Admin/Member. Owner không bao giờ được liệt kê (suy ra từ `is_owner`). Định nghĩa sai (mã sai dạng, quá dài, liệt kê Owner, role lạ, scope không cho phép) bị từ chối ngay khi nạp.
- Mặc định: Admin có mọi quyền ở scope `TENANT`; Member chỉ có quyền xem: `workspace.view`, `member.view` và `department.view`, `employee.view`, ba quyền xem nhạy cảm ở scope `OWN` (hồ sơ, lương, hợp đồng của chính mình).
- `Shared\Contracts\DataScope` (enum `OWN` < `PARTICIPANT` < `TEAM` < `DEPARTMENT` < `TENANT`, `widest()`, `covers()`), để các module nghiệp vụ và `PermissionChecker` (10.3) dùng chung.
- `SyncPermissions` + lệnh `authorization:sync-permissions`: chép catalog vào bảng `permissions`, chạy lại không đổi gì (không ghi lại dòng nào). Mã rời catalog được đánh dấu `deprecated_at` (giữ dòng và các role đang có nó), quay lại thì bỏ đánh dấu với cùng id. Từ chối catalog rỗng. Khóa bảng trong lúc đồng bộ để hai lần deploy không chen nhau. Kết quả trả danh sách quyền **mới**, để 10.2 cấp mặc định cho Admin/Member có sẵn.
- Tự đồng bộ sau mỗi lần migrate chạy tiến (listener `MigrationsEnded`), không chạy khi rollback hay `--pretend`. **Lưu ý deploy:** khi chỉ đổi catalog mà không có migration mới, chạy thêm `php artisan authorization:sync-permissions`.
- Migration `2026_11_04_000001_prepare_permissions_catalog` (có `down()`), đồng bộ `docs/database/schema_core_identity.sql`: cột `permissions.deprecated_at`; **thu quyền ghi bảng `permissions` của `nexus_app`** (chỉ đọc). Bảng là danh sách chung của mọi tenant, nên lỗi hay injection trong code tenant không thể tự tạo quyền mới. Việc đồng bộ chạy bằng kết nối migration.
- Model: `Role::permissions()` (pivot `RolePermission` có `tenant_id` lấy từ context, `data_scope` kiểu `DataScope`), `Role::assignments()`, `UserRole` (khóa ghép `tenant_id, user_id, role_id`, xóa đúng một dòng), `Permission::active()`.
- `FactoriesTest`: tạo permission bằng kết nối nền tảng (ứng dụng không còn quyền ghi) và đếm thêm số quyền của catalog.

### Kiểm tra (cục bộ, PostgreSQL 18)

| Yêu cầu | Kết quả |
| :--- | :--- |
| Catalog khớp bảng sau migrate | Đạt (module, mô tả, không quyền nào bị đánh dấu) |
| Đồng bộ chạy lại không đổi gì | Đạt (`xmin` của mọi dòng không đổi) |
| Permission bị xóa khỏi catalog xử lý rõ | Đạt: đánh dấu, giữ dòng và quyền đã gán cho role; quay lại cùng id; dòng lạ không từ catalog cũng bị đánh dấu |
| Quyền mới, đổi mô tả | Đạt (báo `created` / `updated`, id giữ nguyên) |
| Ứng dụng không ghi được bảng `permissions` | Đạt: INSERT/UPDATE/DELETE/TRUNCATE và đồng bộ bằng kết nối ứng dụng đều 42501 |
| Lệnh và listener | Đạt: lệnh báo thay đổi, chạy lại báo "up to date"; listener chạy khi migrate tiến, không chạy khi rollback/`--pretend`/thiếu cột |
| Model bảng nối, RLS | Đạt: `tenant_id` lấy từ context (không lấy từ input), tenant B không thấy grant của A, xóa role của một người không đụng dòng khác |
| Catalog | Đạt: đúng 27 mã, chỉ quyền nghiệp vụ có scope, Admin đủ quyền, Member chỉ quyền xem, 13 dạng định nghĩa sai bị từ chối |

Tổng cục bộ: `composer lint` sạch; `pest` **510 test, 2215 assertion đạt** ở cả cấu hình mặc định và cấu hình CI (trước đó 472, thêm 38).

### Làm hỏng có chủ đích (20 phép, bắt 20)

Xóa thay vì đánh dấu, quay lại mà vẫn đánh dấu, luôn ghi lại dòng, bỏ qua đổi mô tả, bỏ chặn catalog rỗng, bỏ khóa bảng, để ứng dụng ghi được bảng, listener chạy khi `--pretend`, chạy khi rollback, không đăng ký listener, bỏ kiểm cột, regex nhận `*`, cho mọi scope, cho liệt kê Owner, quyền bật/tắt có scope, Member được sửa nhân viên, `widest()` lấy phần tử đầu, `UserRole` xóa bỏ qua `user_id`, pivot thiếu `tenant_id`, `active()` hiện quyền đã đánh dấu.

**Lưu ý:** "bỏ khóa bảng" bị bắt gián tiếp (lệnh `LOCK` là chỗ kết nối ứng dụng bị từ chối khi đồng bộ); hai lần đồng bộ chạy song song thật chưa có test.
