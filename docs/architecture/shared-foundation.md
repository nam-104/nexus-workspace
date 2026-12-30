# Nexus Workspace - Shared Foundation (backend)

`backend/app/Shared/` là **nền tảng kỹ thuật dùng chung**, không phải nơi chứa logic nghiệp vụ dùng chung và không phải nơi để mọi đoạn code "chưa biết đặt đâu". Bổ sung cho [architecture-blueprint.md](architecture-blueprint.md) (ranh giới module) và [security-policy.md](../security/security-policy.md).

Logic nghiệp vụ như tính lương, tính ngày phép, điều kiện chuyển trạng thái task **luôn nằm trong module sở hữu nó**. Module khác cần dùng thì đi qua `Contracts` của module đó (xem blueprint mục 5), không đưa vào `Shared`.

## 1. Phân loại thành phần

| Loại | Dùng khi | Ví dụ | Vị trí |
| :--- | :--- | :--- | :--- |
| Helper | Hàm nhỏ, thuần, không trạng thái, không phụ thuộc | `toSnakeCase()` | `Support/Helpers` |
| Service | Có trách nhiệm rõ, có phụ thuộc (DB, Redis, cấu hình, khoá) | `EncryptionService` | theo nhóm bên dưới |
| Formatter | Chuyển dữ liệu sang dạng **hiển thị** | `CurrencyFormatter` | `Support/Formatters` |
| Normalizer | Chuẩn hoá dữ liệu về một dạng trước khi xử lý/lưu | `EmailNormalizer` | `Support/Normalizers` |
| Value Object | Giá trị có quy tắc | `Money`, `DateRange` | `Data/ValueObjects` |
| Cast | Chuyển đổi cột Eloquent | cast mã hoá | `Data/Casts` |
| Trait | Hành vi nhỏ, ổn định cho nhiều class | `BelongsToTenant` | gần nơi dùng |
| Contract | Định nghĩa giao tiếp | `LimitChecker`, `AuditLogger` | `Contracts` |

Quy tắc phân loại: nếu cần DB, Redis, cấu hình, khoá mã hoá hay dependency injection thì là **Service**, không viết thành Helper tĩnh. Trait không dùng để chia sẻ logic nghiệp vụ.

## 2. Cấu trúc

```text
backend/app/Shared/
├── Support/                 Helpers/, Formatters/, Normalizers/, Constants/
├── Security/                Encryption/, Hashing/, Token/, Masking/, Sanitization/
├── Data/                    ValueObjects/, Casts/   (DTO riêng của module nằm trong module)
├── Infrastructure/          Storage/, Cache/, Mail/, Queue/, Http/
├── Database/                Query/ (phân trang, bộ lọc whitelist), Transactions/ (chỉ khi cần)
├── Observability/           Logging/, Metrics/
├── MultiTenancy/            context, IdentifyTenant, TenantScope, BelongsToTenant
├── Exceptions/  Events/  Contracts/
```

**Thư mục chỉ được tạo khi có thành phần đầu tiên cần dùng** (bảng ở mục 4), không dựng sẵn khung rỗng.

## 3. Quy tắc

1. Chỉ đưa vào `Shared` khi có **ít nhất hai nơi dùng** hoặc có lý do kiến trúc rõ được ghi lại.
2. `Shared` không phụ thuộc module nghiệp vụ nào (kiểm bằng Deptrac).
3. Không đưa logic HRM, Project, Tenant... vào Helper dùng chung.
4. Không tạo `Helper.php`, `CommonService`, `BaseService`, `Utils` chứa nhiều chức năng không liên quan (kiểm bằng Pest arch test).
5. Helper thuần, dễ test, không side effect; mỗi Service một trách nhiệm cụ thể.
6. Không tự triển khai thuật toán bảo mật (mã hoá, băm, sinh token ngẫu nhiên, escape/sanitize HTML); dùng thư viện và cơ chế của framework, và cơ chế mới phải qua quyết định ghi lại.
7. Mọi thành phần `Shared` có **Unit test**: Helper, Normalizer, Value Object, Formatter test thuần (không mock, không DB); Service test bằng cách mock phụ thuộc, hoặc dùng DB thật khi bản chất của nó là truy vấn. Không viết test nghiệp vụ của module vào `Shared`.
8. Không đổi API của thành phần `Shared` tuỳ tiện vì ảnh hưởng nhiều module; đổi thì cập nhật mọi nơi dùng trong cùng nhánh và chạy lại test liên quan. Vì là một ứng dụng triển khai một khối và mọi nơi dùng đều nằm trong repo, **không dùng chu trình `@deprecated` rồi xoá sau**: sửa thẳng và sửa hết nơi gọi trong cùng nhánh (Deptrac và Larastan bắt chỗ sót). Chu trình deprecation chỉ cần khi `Shared` được tách thành package có người dùng ngoài repo.
9. Hai hàm cùng tên nhưng khác quy tắc nghiệp vụ **không** ép gộp thành một hàm chung.
10. Không bọc framework một cách máy móc: Laravel đã có Cache, Mail, Queue, HTTP client, Storage, transaction. Chỉ tạo interface hoặc wrapper khi cần thống nhất hành vi hoặc cô lập khỏi nhà cung cấp.

## 4. Thành phần theo nhu cầu (làm đúng lúc, không làm hết một lượt)

Danh sách dưới đây là **bản đồ**, không phải checklist phải xong trước khi viết nghiệp vụ. Mỗi thành phần được viết ở task đầu tiên thật sự dùng nó.

| Thành phần | Nội dung | Task đầu tiên cần |
| :--- | :--- | :-: |
| `MultiTenancy/TenantContext` | `run($tenantId, $callback)`: đặt tenant cho container và cho PostgreSQL trong một transaction, rồi dọn; dùng cho seeder, factory, command và test, sau này cho `IdentifyTenant` và job | P1-04 (xong) |
| `Observability/Logging` | Ngữ cảnh log `tenant_id`, `request_id`; không ghi dữ liệu nhạy cảm | P1-05 |
| `Infrastructure/Cache` | `TenantCache` (khóa `t:{tenant}:v{n}:{key}`, tenant lấy từ `TenantContext`, thiếu thì ném lỗi, `flush()` chỉ tăng phiên bản, mọi mục bắt buộc có TTL) và `GlobalCache` (khóa `g:` cho dữ liệu không thuộc tenant); module không được dùng `Cache::`, `cache()`, `Redis::` trực tiếp, không `FLUSHDB`/`KEYS`/`Cache::flush` (test kiến trúc `CacheRulesTest`) | P1-06.1 (xong cục bộ) |
| `Database/Query` | Phân trang (`per_page` tối đa 100), bộ lọc và sắp xếp qua whitelist | P1-01 chỉ chốt **quy ước** (định dạng `{data, meta}`, giới hạn, mã lỗi 422); **mã helper viết ở P1-10**, khi có endpoint danh sách đầu tiên (không tạo interface khi chưa có triển khai) |
| `Contracts/TenantResolver`, `Contracts/MembershipVerifier` | Interface để `IdentifyTenant` không đọc bảng của module Tenant; module Tenant cài đặt (`Infrastructure/Services/Eloquent*`) và bind ở `ModuleServiceProvider` | P1-05 (xong, chờ CI) |
| `Contracts/AuditLogger` | Interface ghi audit log; module Audit cài đặt | P1-12 |
| `Contracts/ApprovalGateway` | Interface gọi engine phê duyệt; module Attendance gọi, engine cài đặt | P4-03 |
| `Contracts/LimitChecker` | Interface kiểm giới hạn gói; module Subscription cài đặt, các module khác gọi | P5-03 |
| `Support/Normalizers` | `EmailNormalizer` (chữ thường, cắt khoảng trắng) | P1-07 |
| `Security/Hashing` | Băm không phải mật khẩu (token một lần, HMAC cho blind index). **Mật khẩu dùng thẳng `Hash` của Laravel (Argon2id)**, không bọc | P2-05 |
| `Security/Token` | Sinh token một lần 32 byte ngẫu nhiên (`make`, `hash`, `isWellFormed`, `equals`) cho lời mời/xác minh, chỉ lưu SHA-256 | P2-05 (xong local) |
| `Contracts/RoleAssignmentGuard` | Interface để module Tenant kiểm tra quyền gán role lúc mời và cấp role lúc chấp nhận mà không chạm bảng của Authorization | P2-05 (xong local) |
| `Contracts/EmployeeAccountLink`, `Contracts/EmployeeLinkTarget` | Phía nhân viên của liên kết thành viên-nhân viên (`lockForLinking`, `lockMatchingEmail`, `assignUser`, `clearUser`) để module Tenant giữ `tenant_users.employee_id` mà không chạm bảng `employees`; HRM cài (`EloquentEmployeeAccountLink`). Khoá luôn theo thứ tự thành viên trước, nhân viên sau. `EmployeeLinkTarget` cài `ScopedRecord` nên kiểm data scope được như với chính nhân viên | P2-06 (xong local) |
| `Contracts/MemberOffboarding` | Lo phần thành viên khi nhân viên nghỉ việc hoặc quay lại (`lockMemberOf`, `linkedMemberId`, `suspend`, `reinstate`): đình chỉ thành viên liên kết và thu token tích hợp do họ tạo, hoặc bật lại đúng loại đình chỉ do nghỉ việc; Tenant cài (`EloquentMemberOffboarding`), HRM gọi trong transaction của `changeStatus` nên HRM không đọc `tenant_users` hay token. Thành viên chủ sở hữu thì ném `409 owner_cannot_be_offboarded` | P2-07 (xong local) |
| `Contracts/PermissionCache` | Cho module khác báo rằng ai được làm gì trong workspace đã đổi theo cách vai trò không cho thấy (thành viên bị đình chỉ hoặc quay lại), để bộ nhớ đệm quyền của workspace bị bỏ ngay sau khi commit; Authorization cài (`PermissionCacheInvalidation` gọi `PermissionCacheVersion::bumpTenant`) | P2-07 (xong local) |
| `Contracts/DataScopeFilter::coversForUser` | Cùng câu trả lời với `covers()` nhưng cho một người gọi theo id, khi không có `Request` của họ (route công khai làm việc thay người khác, như chấp nhận lời mời kiểm lại quyền của người mời); không cache, `false` nếu không có tenant context | P2-06 (xong local) |
| `Security/Masking` | Che email, số điện thoại, số tài khoản trong log, audit, giao diện | P1-12 |
| `Security/Encryption` | Cast mã hoá, phiên bản khoá, blind index | P2-03 |
| `Support/Formatters` | Chỉ cho xuất file, email, PDF (xem mục 5) | Chưa cần: file CSV dùng `Support/Csv`, định dạng hiển thị để frontend |
| `Support/Csv` | `CsvReader` (đọc cả file, kiểm nội dung thật: UTF-8 có hoặc không BOM, từ chối byte null, file nhị phân, UTF-16, Latin-1, quá số dòng hoặc byte; dùng `SplTempFileObject(-1)` vì `StorageRulesTest` cấm `fopen`), `CsvWriter` (UTF-8 kèm BOM, `CRLF`, `escape: ''`, ghi vào luồng hoặc `toString` trong bộ nhớ), `CsvCell` (thêm `'` trước ô bắt đầu bằng `=`, `+`, `-`, `@`, tab, CR, LF), `CsvLimits` (đọc `config/imports.php`); không biết gì về nhân viên | P2-08 (xong local) |
| `Contracts/DepartmentRegistry`, `Contracts/PositionRegistry` (mở rộng) | Thêm `idsByCodes`, `codesByIds` (một truy vấn cho mọi mã) và `liveIdsUnderLock` (khoá một lần cho cả tập), để HRM import và export theo mã mà không chạm bảng của Organization; Organization cài | P2-08 (xong local) |
| `Contracts/AuditLogger::record(..., actorId)` | Việc chạy trong queue không có người gọi, nên nói rõ làm thay ai; không có thì người gọi của request là người thực hiện | P2-08 (xong local) |
| `Contracts/PermissionChecker` | Ai được làm gì trong workspace hiện tại; Authorization cài (`RolePermissionChecker`, bộ nhớ đệm theo phiên bản). Cần tenant context, thiếu thì không cho gì; mã quyền không có trong danh mục là lỗi lập trình và ném, để gõ sai tên quyền không lặng lẽ cho hay chặn tất cả. Token tích hợp không đi qua đây (mang quyền riêng) | P1-10 |
| `Contracts/SensitiveDataAccess` | Người gọi có được xem dữ liệu nhạy cảm (lương, hợp đồng, giấy tờ) mà một quyền bảo vệ trên một bản ghi không; Authorization cài (`ScopedSensitiveDataAccess`), `GuardedResource` đọc. Mặc định từ chối: không có người, tenant hay quyền thì không | P1-10 |
| `Contracts/ScopeColumns` | Giá trị (không phải interface): bảng giữ nhân viên, phòng ban và team của một dòng ở cột nào, để `DataScopeFilter` thu hẹp truy vấn theo `OWN`, `TEAM`, `DEPARTMENT` (`employees()`, `departments()`, `teams()`) | P1-11 |
| `Contracts/DepartmentTree` | Cây phòng ban của tenant hiện tại (`departments.parent_id`, recursive CTE); Organization cài (`RecursiveDepartmentTree`), dùng chung cho scope `DEPARTMENT` và các truy vấn con cháu | P1-11 |
| `Contracts/EmployeePlacement` | Nhân viên đang ở phòng ban nào (null nếu đã xoá mềm, chưa có phòng ban hoặc id lạ); HRM cài, gọi mỗi request, không cache qua request | P1-11 |
| `Contracts/MemberEmployee` | Một người là nhân viên nào trong tenant (`tenant_users.employee_id`); Tenant cài. Chỉ thành viên `ACTIVE` chưa xoá mềm và đã liên kết mới có giá trị, còn lại là null; gọi mỗi request, không cache. Là nền của scope `OWN` | P1-11 |
| `Contracts/MemberProfiles` | Tên và email của các tài khoản mà module khác đã biết id (danh sách thành viên), không đọc bảng `users`; Identity cài (`EloquentMemberProfiles`). Có `narrowToMatching` để tìm kiếm bằng `EXISTS` thay cho danh sách id; `narrowToNamed` chỉ tìm theo tên, cho người không được xem email (khớp theo email sẽ làm lộ email); `orderByName` xếp theo tên | P1-15, P3-11 |
| `Contracts/MemberRoles` | Vai trò mà người ta giữ trong workspace hiện tại, để danh sách thành viên hiện và lọc theo vai trò; Authorization cài (`EloquentMemberRoles`). Có `narrowToHolders` (`EXISTS`) | P1-15 |
| `Contracts/UserDirectory` | Tìm và đăng ký tài khoản của Identity cho module khác, vì chúng không đọc bảng hay model của Identity; Identity cài (`EloquentUserDirectory`) | P1-12 |
| `Contracts/RoleProvisioner` | Cấp cho tenant hiện tại các vai trò dựng sẵn; Authorization cài (`SystemRoleProvisioner`), chạy trong tenant context | P1-12 |
| `Contracts/OwnerInvitations` | Báo cho chủ sở hữu đầu tiên của workspace mới bằng email; Identity cài (`MailOwnerInvitations`, vì Identity giữ tài khoản, link đặt mật khẩu và thư). Gọi sau khi workspace đã commit | P1-12 |
| `Contracts/RoleSeeding` | Cấp vai trò thay chủ workspace cho lệnh dựng dữ liệu e2e và `perf:seed`; Authorization cài (`EloquentRoleSeeding`), đi qua đúng use case của màn hình vai trò (audit, bộ nhớ đệm quyền, luật chống leo thang đều áp dụng) | P1-15 |
| `Contracts/DepartmentOccupancy` | Còn người làm trong phòng ban không (nhân viên xoá mềm không tính); HRM cài, Organization hỏi trước khi xoá phòng ban | P2-01 |
| `Contracts/PositionOccupancy` | Còn người giữ vị trí không (nhân viên xoá mềm không tính); HRM cài, Organization hỏi trước khi xoá vị trí | P2-02 |
| `Contracts/EmployeeMembership` | Thành viên workspace còn trỏ tới nhân viên không (`tenant_users.employee_id`); Tenant cài, HRM hỏi trước khi xoá nhân viên. Thành viên bị đình chỉ vẫn tính vì con trỏ còn | P2-03 |
| `Contracts/EmployeeDirectory` | Nhân viên nào tồn tại, cho module không được đọc bảng `employees`; HRM cài (`EloquentEmployeeDirectory`). Nhân viên của tenant khác cũng lạ như id bịa. Có `whereExist` để lọc truy vấn bằng `EXISTS` | P2-04 |
| `Contracts/TeamMembership` | Ai ở team nào, cho scope `TEAM`; Organization cài (`DatabaseTeamMembership`). Team xoá mềm không tính cho ai; gọi mỗi request, không cache qua request | P2-04 |
| `Contracts/WorkspaceMembership` | Ai ở workspace dự án nào, cho scope `PARTICIPANT`; Project cài (`DatabaseWorkspaceMembership`). Workspace xoá mềm và thành viên có membership tenant không `ACTIVE` hoặc đã xoá mềm không tính; gọi mỗi request, không cache qua request | P3-01 |
| `Contracts/ProjectMembership` | Người dùng chạm tới project nào với scope `PARTICIPANT`: hợp (UNION, một câu lệnh) của project mình là thành viên và mọi project của workspace mình là `OWNER`; Project cài (`DatabaseProjectMembership`). Project, workspace xoá mềm và membership tenant không `ACTIVE` hoặc đã xoá mềm không tính; gọi mỗi request, không cache qua request | P3-02 |
| `Contracts/RealtimeAccess` | Báo rằng ai đó vừa mất quyền: đổi mã kênh realtime của tenant trong cùng transaction (`narrowed`, `rolesNarrowed` khi quyền đến từ vai trò) hoặc ngắt kết nối của một người (`disconnect`); Notification cài (`ChannelMoves`). Chỗ mới lấy đi quyền phải gọi | P3-09 |
| `Contracts/TenantNames` | Tên của tenant khi còn `ACTIVE`, cho nội dung người đọc (email); module Tenant cài | P3-10 |
| `Contracts/DataScopeFilter::applyForUser` | `apply()` cho một người gọi theo id, khi không có `Request` của họ (job gửi email, lệnh nhắc đến hạn); không cache | P3-10 |
| `Infrastructure/Storage` | `TenantStorage` (lưu theo `tenants/{tenant_id}/...`, tenant lấy từ `TenantContext`, thiếu thì ném lỗi, đường dẫn chỉ gồm đoạn `A-Za-z0-9._-` không có `.`/`..`, trên ổ local từ chối link trỏ ra ngoài thư mục tenant, thư mục tạm riêng `_tmp` có `purgeTemporary`; `filesOlderThan` để dọn file không còn ai trỏ tới) và `GlobalStorage` (`shared/...` cho file không thuộc tenant); module không được dùng `Storage::`, `File::`, `storage_path()` hay hàm file gốc (test kiến trúc `StorageRulesTest`) — P1-06.2 (xong cục bộ). Kiểm tra MIME và nội dung và link tải có chữ ký nằm trong module `Work` (P3-08), vì mới có một nơi dùng | P3-08 |
| `Infrastructure/Queue` | `TenantScopedJob` / `PlatformJob` (mọi class queued phải chọn đúng một, test kiến trúc `QueueRulesTest`); hook ghi `tenant_id` của context vào payload lúc dispatch (cả trong `data` để `failed()` đọc được; job tenant mà không có context thì không dispatch được); `TenantAwareCallQueuedHandler` thay handler của Laravel, khôi phục tenant bằng `TenantContext::run` trước khi chạy job và trước `failed()`, dọn sau mỗi job; payload thiếu tenant thì job tenant thất bại ngay, không retry; kết nối `redis` bật `after_commit` | P1-06.3 (xong cục bộ) |
| `MultiTenancy/TenantRunner` + `Contracts/TenantLister` + `Infrastructure/Console/RunsForEachTenant` | Chạy việc cho từng tenant ACTIVE (lệnh console, lịch): mỗi tenant một `TenantContext::run`, dọn sau mỗi tenant, log có `tenant_id`, mặc định chạy tiếp khi một tenant lỗi rồi trả mã thoát khác 0, `--fail-fast` dừng ở lỗi đầu, `--tenant=` chọn tenant, từ chối chạy khi đang trong context; chỉ runner được duyệt danh sách tenant (`TenantIterationRulesTest`) | P1-06.4 (xong cục bộ) |
| `Security/Sanitization` | `SafeMarkdown::toHtml()`: chỗ **duy nhất** biến chữ người dùng gõ (Markdown) thành HTML (test kiến trúc `SanitizationRulesTest`). Chỉ có đậm, nghiêng, gạch ngang, code, link, danh sách, trích dẫn; phần còn lại của Markdown và mọi thẻ HTML hiện nguyên như gõ. `MarkdownSyntax` khai báo cú pháp được dùng và các mẫu chữ hằng ngày không coi là cú pháp (`20*30*40`, `[Ghi chú]: xong`, `D:\_Cũ`). CSDL chỉ lưu chữ gốc, HTML tạo lúc đọc. Nơi lưu tạm HTML (bình luận: `CommentHtml`, Redis, một ngày) phải đưa `SafeMarkdown::VERSION` vào khóa; đổi luật hoặc thư viện làm HTML ra khác thì tăng `VERSION` (có test nhắc). `Mentions`: nhắc tên ghi trong chữ gốc là `@{id người dùng}`; `in()` đọc các id, `fill()` chèn tên (đã thoát HTML) vào HTML **sau** khi đọc nơi lưu tạm, chỉ cho những id nơi gọi cho phép, nên đổi tên là thấy ngay. Đặt ở `Shared` vì danh sách thẻ được phép phải có một bản duy nhất cho mọi module hiện chữ có định dạng | P3-06 |
| `Data/ValueObjects` `DateRange` | Khoảng thời gian cho ca làm, nghỉ phép | P4-01 |
| `Infrastructure/Http` | Client gọi API ngoài có timeout, retry, ánh xạ lỗi | P5-05 |
| `Data/ValueObjects` `Money` | Số tiền theo đơn vị nhỏ nhất kèm tiền tệ | P5-01 |
| Import/Export | Dịch vụ import/export nền chung | Không làm: import chạy bằng job riêng của HRM (`ImportEmployees`), export đồng bộ; hạ tầng dùng chung chỉ là `Support/Csv` ở trên |
| Notification dispatcher | Điều phối thông báo | Không làm: module Notification nghe sự kiện của Project và Work (`NotifyPeople`, P3-10) |

Không viết sẵn: `Clock` (đủ dùng `Carbon::setTestNow` cho đồng hồ giả), `TransactionManager` (dùng `DB::transaction` ở UseCase; chỉ thêm wrapper khi có nhu cầu như xử lý `afterCommit` đồng nhất), `MailService` (dùng Mail và queue của Laravel), cho đến khi có nơi dùng thật.

## 5. Định dạng dữ liệu: cấu trúc ở backend, hiển thị ở frontend

- API trả dữ liệu **có cấu trúc, chuẩn hoá**, không trả chuỗi đã định dạng:

  ```json
  { "salary": { "amount": 15000000, "currency": "VND" }, "joined_at": "2026-10-12" }
  ```

- Thời điểm lưu và trả ở UTC (ISO 8601); frontend hiển thị theo múi giờ và locale của người dùng/tenant. Ngày không kèm giờ (`joined_at`) giữ dạng ngày.
- Tiền: số nguyên theo đơn vị nhỏ nhất kèm mã tiền tệ (Value Object `Money`), **không dùng số thực**.
- **Formatter chỉ dùng ở nơi phải tạo chuỗi hiển thị phía server**: file xuất, email, PDF (hoá đơn, phiếu lương). Không format ngay khi lưu DB, không format trong API Resource.
- Số điện thoại chuẩn hoá về E.164 khi có đủ thông tin quốc gia; không mặc định mọi số thuộc Việt Nam; không thay đổi nội dung người dùng nhập nếu việc chuẩn hoá làm đổi ý nghĩa.

## 6. Kiểm thử và cưỡng chế

| Quy tắc | Cách kiểm |
| :--- | :--- |
| `Shared` không phụ thuộc module; không vòng | Deptrac, Pest arch (đã có ở P1-01) |
| Không có class/tệp tên `Helper`, `Helpers`, `CommonService`, `Utils`, `BaseService` làm nơi chứa chung | Pest arch test |
| Helper tĩnh không có phụ thuộc và không dùng facade/DB/cache | Pest arch test (class trong `Support/Helpers` không `use` `Illuminate\Support\Facades\*` trừ `Str`/`Arr`) |
| Mọi class trong `Shared` có test tương ứng | Độ phủ `app/Shared` ≥ 90% đo bằng PCOV (Xdebug nếu không có PCOV), CI chạy `--min=90` cho `app/Shared` ở mỗi PR và Gate từng phase kiểm lại; độ phủ chỉ là điều kiện cần, chất lượng test kiểm bằng Infection (MSI ≥ 70% cho `app/Shared`) ở Gate |
| Không tự cài thuật toán bảo mật | Review theo [security-policy.md](../security/security-policy.md); không thêm thư viện bảo mật khi chưa duyệt |

## 7. Quyết định cần chốt

| Vấn đề | Phương án | Chốt ở |
| :--- | :--- | :-: |
| Cách sinh khoá chính UUID | **Đã chốt ở P1-04: UUIDv7 ở cả hai phía.** Ứng dụng sinh bằng `HasUuids` (Laravel 13 dùng `Str::uuid7()`), CSDL mặc định `uuidv7()` cho insert thô; bỏ extension `uuid-ossp`. Lý do: `uuid_generate_v4()` ngẫu nhiên làm phân mảnh B-tree trên bảng lớn, UUIDv7 có thứ tự thời gian. Hệ quả: **yêu cầu PostgreSQL ≥ 18** (đã là phiên bản của compose và CI); nhà cung cấp CSDL thấp hơn phải xử lý trước (có thể thay default bằng giá trị do ứng dụng luôn cung cấp). Đo lại ở Gate P2 bằng bộ dữ liệu lớn | P1-04 (xong) |
| Cơ chế log có ngữ cảnh (`tenant_id`, `request_id`) | Đặt **một lần** qua `Log::shareContext` (không gắn `withContext` tay vào từng lệnh gọi (dễ quên); processor che trường nhạy cảm theo `Security/Masking`; job đưa `tenant_id`, `request_id` vào payload để log của job có cùng ngữ cảnh | P1-05 |
| Thư viện làm sạch HTML | **Đã chốt ở P3-06: `symfony/html-sanitizer`, đứng sau `league/commonmark`.** Hai lớp độc lập: CommonMark chỉ sinh các thẻ đã khai báo và escape mọi thẻ người dùng gõ; Symfony chỉ cho qua danh sách trắng (thẻ, thuộc tính, `http`/`https`/`mailto`), dựa trên bộ phân tích HTML5 có sẵn của PHP 8.4. Lý do: cả hai được bảo trì, `league/commonmark` đã đi kèm Laravel, và danh sách trắng do ta khai báo. Mỗi lớp đứng riêng đều chặn hết bộ payload chuẩn. Giới hạn lồng nhau 20 cấp; độ dài do nơi lưu chặn (bình luận 10.000 ký tự) | P3-06 (xong) |
| Tách `Shared` thành package Composer | Chỉ khi có ứng dụng thứ hai dùng chung hoặc một nhóm thành phần đã ổn định và có vòng đời riêng; không tách ở MVP vì phát sinh quản lý phiên bản và tương thích | Sau Phase 7 |
