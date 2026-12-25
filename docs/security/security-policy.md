# Nexus Workspace - Security Policy

Tiêu chuẩn bảo mật **bắt buộc** khi viết code. Đi cùng [tenant-isolation.md](tenant-isolation.md) (cách ly tenant), [performance-guidelines.md](../architecture/performance-guidelines.md) và [AGENTS.md](../../AGENTS.md).

**Nguyên tắc: Security by Design.** Bảo mật nằm trong thiết kế nền tảng, không chờ có lỗ hổng mới bổ sung. Nexus là SaaS multi-tenant chứa dữ liệu nhân sự và công việc của nhiều doanh nghiệp, nên một lỗi cách ly tenant là lỗi nghiêm trọng nhất.

AI agent và người viết code **không tự ý thêm thư viện hay cơ chế bảo mật theo cảm tính**; mọi thay đổi về cơ chế (mã hoá, băm, xác thực, cách ly) phải qua quyết định có ghi lại.

---

## 1. Phân loại dữ liệu

| Mức | Ví dụ | Biện pháp tối thiểu |
| :--- | :--- | :--- |
| Public | Tên công ty công khai, logo, tin tuyển dụng công khai | Kiểm soát quyền cơ bản |
| Internal | Dự án, task, phòng ban, thông tin liên hệ công việc | Xác thực + phân quyền + cách ly tenant |
| Confidential | Lương, hợp đồng, CCCD, ngày sinh, địa chỉ, tài khoản ngân hàng, thông tin ứng viên | Permission riêng + Data Scope + audit khi đọc/ghi + mã hoá lưu trữ |
| Sensitive | Mật khẩu, token, API secret, khoá mã hoá, secret webhook | Băm hoặc mã hoá, không bao giờ ghi log, che khi hiển thị, hiện một lần |

Quy tắc: dữ liệu Confidential và Sensitive **không** được bảo vệ chỉ bằng ẩn menu hoặc nút trên giao diện. Backend kiểm tra quyền trên **từng request**.

### Ánh xạ vào schema hiện tại

| Bảng.cột | Mức | Xử lý |
| :--- | :--- | :--- |
| `users.email` | Internal | Giữ rõ (là định danh đăng nhập), unique |
| `users.password_hash` | Sensitive | Argon2id (mục 4), không bao giờ vào response/log |
| `tenants.*`, `departments.*` | Internal | Cách ly tenant |
| `employees.email`, `employees.phone` | Internal | Giữ rõ; `email` duy nhất trong workspace (không phân biệt hoa thường) |
| `employees.salary` | Confidential | Mã hoá ứng dụng (JSON `{amount, currency}`), quyền `employee.salary.view/update`, audit đọc và ghi (P2-03) |
| `employees.contract` | Confidential | Mã hoá ứng dụng (JSON), quyền `employee.contract.view/update`, audit đọc và ghi (P2-03) |
| `employees.national_id` | Confidential | Mã hoá ứng dụng, quyền `employee.personal_data.view/update`; **blind index** `national_id_index` (HMAC gắn `tenant_id`, khoá riêng) để tìm đúng giá trị và giữ duy nhất trong workspace (P2-03) |
| `employees.date_of_birth`, `employees.address`, `employees.bank_account` | Confidential | Mã hoá ứng dụng, quyền `employee.personal_data.view/update`, audit đọc và ghi (P2-03) |
| `personal_access_tokens.token` | Sensitive | Sanctum lưu hash; hiện token đúng một lần lúc tạo |
| `invitations.token_hash` | Sensitive | Chỉ lưu SHA-256 của token 32 byte ngẫu nhiên (`Shared/Security/Token`); token rõ chỉ nằm trong mail gửi qua job có payload mã hoá (`ShouldBeEncrypted`), không vào response/log/audit (P2-05) |
| File CSV import nhân viên (tải lên) | Confidential (chứa cột nhạy cảm nếu người nhập có quyền điền) | Lưu tạm qua `TenantStorage` ở `tenants/{tenant_id}/...`, chỉ dùng cho job nền; xoá khi job kết thúc (`ImportJobs` đặt `file_path` về null và xoá file), và job bị bỏ dở quá `IMPORT_STALE_AFTER_MINUTES` (worker chết, hết giờ) bị kết thúc `FAILED` kèm xoá file khi một lần nhập mới của workspace bắt đầu (`StartEmployeeImport`, `ImportJobs::abandon`); mọi cột nhạy cảm phải có quyền `.update` tương ứng, thiếu thì từ chối 403 `import_columns_forbidden` ngay lúc tải lên và không giữ gì (P2-08) |
| File đính kèm (P3-08) | Internal (nội dung do người tải quyết định, hệ thống không phân loại được; **không** mã hoá ở tầng ứng dụng) | Lưu qua `TenantStorage` ở `tenants/{tenant_id}/attachments/` bằng tên ngẫu nhiên; chỉ ai thấy task hoặc project mới xin được link; link ký bởi framework sống 5 phút, mọi quyền được hỏi lại lúc tải; xoá file thì file rời đĩa sau khi commit |
| `import_jobs.errors` (báo cáo lỗi import) | Internal | Chỉ ghi dòng, cột và mã lỗi, **không bao giờ ghi giá trị ô** (kể cả ô nhạy cảm sai định dạng); tối đa `max_errors` dòng (P2-08) |
| File CSV export nhân viên (tải về) | Confidential | Chỉ dòng trong data scope của người xuất; cột nhạy cảm theo quyền và theo từng dòng; ô bắt đầu bằng `=`, `+`, `-`, `@`, tab, CR, LF được thêm `'` (`CsvCell`); tối đa `EXPORT_MAX_ROWS`; dựng hoàn chỉnh trong bộ nhớ, không ghi ra đĩa, và audit `employee.exported` (cột, số dòng, trường nhạy cảm đã lộ) ghi **trước** khi trả file (P2-08) |
| Secret webhook, khoá cổng thanh toán (Phase 5) | Sensitive | Mã hoá có thể giải mã, che khi hiển thị |

Bảng ánh xạ này được cập nhật mỗi khi thêm cột Confidential/Sensitive (mục kiểm tra của task, xem [00-nguyen-tac-va-kiem-thu.md](../plan/00-nguyen-tac-va-kiem-thu.md)).

---

## 2. Xác thực, phân quyền, phạm vi dữ liệu

Ba câu hỏi tách bạch: **Authentication** (ai?), **Authorization** (được làm gì?), **Data Scope** (nhìn thấy dữ liệu nào?). Không dùng Role đơn lẻ để quyết định tất cả.

| Role mẫu | Permission | Data Scope |
| :--- | :--- | :--- |
| Admin | `employee.view` | `TENANT` |
| HR Manager | `employee.view` | `DEPARTMENT` |
| Manager | `employee.view` | `TEAM` |
| Employee | `employee.view` | `OWN` |

HR Manager xem được nhân viên trong phòng ban mình **nhưng không mặc định xem được lương toàn công ty**. Vì vậy dữ liệu nhạy cảm có permission riêng:

```text
employee.view / create / update / delete
employee.salary.view / update
employee.contract.view / update
employee.personal_data.view / update
```

Quy ước đặt tên: `<đối tượng>.<hành động>` hoặc `<đối tượng>.<nhóm dữ liệu>.<hành động>`. Mỗi permission nhạy cảm cũng có `data_scope`, và API trả về **không có** trường nhạy cảm (không phải trả rỗng) khi thiếu permission tương ứng.

**Mặc định (từ P2-03):** sáu quyền `employee.salary.*`, `employee.contract.*`, `employee.personal_data.*` **không vai trò hệ thống nào giữ ngoài Chủ sở hữu** (`is_owner` suy ra mọi quyền): không Admin, không Member (kể cả xem của chính mình). Chủ workspace cấp thủ công trong một vai trò riêng, và theo luật "chỉ cấp được thứ mình đang giữ" thì chỉ người đang giữ quyền đó mới cấp tiếp được. Chỉ áp cho vai trò tạo mới; vai trò hệ thống đã có ở workspace cũ giữ nguyên cấu hình của workspace (xem `ProvisionSystemRoles`).

- **Đọc:** API Resource có trường nhạy cảm kế thừa `App\Shared\Http\Resources\GuardedResource` và khai báo từng trường cần quyền nào; trường bị bỏ khỏi response khi người gọi không được xem. Test kiến trúc bắt Resource trả về trường có tên nhạy cảm (lương, hợp đồng, CCCD, ngân hàng, ngày sinh...) mà không khai báo. Token tích hợp không bao giờ thấy trường nhạy cảm. Quyền ở scope hẹp (`OWN`, `DEPARTMENT`) hiện trường trên đúng các bản ghi scope đó với tới (`DataScopeFilter::covers`, P1-11); bản ghi không cho biết là của ai (không phải `ScopedRecord`) chỉ hiện với scope `TENANT`: thà ẩn nhầm còn hơn lộ nhầm.
- **Ghi:** body gửi trường nhạy cảm mà thiếu quyền `.update` tương ứng thì trả 403 `forbidden`, không lặng lẽ bỏ qua (làm cùng API nhân viên, P2-03). Quyết định theo **khoá có mặt trong body** (kể cả `null`, rỗng, sai kiểu), không theo giá trị, và chạy **trước** kiểm tra dữ liệu (422): người không có quyền không nhận được 422 mô tả định dạng của trường họ không được chạm. Thứ tự đầy đủ ở [p2-03-employees-ke-hoach.md](../plan/p2-03-employees-ke-hoach.md), mục 4.4.
- **Chưa phủ:** xuất file, log, ví dụ trong tài liệu OpenAPI, thông báo lỗi; mỗi tính năng tương ứng tự kiểm khi làm.

Xác thực: Sanctum, mô hình theo [00-nguyen-tac-va-kiem-thu.md](../plan/00-nguyen-tac-va-kiem-thu.md) mục 2. Header `X-Tenant-ID` chỉ là yêu cầu chọn tenant, không phải bằng chứng quyền.

---

## 3. Cách ly tenant

Rủi ro số một của hệ thống, xem [tenant-isolation.md](tenant-isolation.md).

---

## 4. Băm và mã hoá

| Cơ chế | Dùng cho | Ghi chú |
| :--- | :--- | :--- |
| Băm một chiều | Mật khẩu | **Argon2id** (cấu hình tham số bộ nhớ/thời gian, ghi trong `config/hashing.php`); bcrypt chỉ là phương án dự phòng. Không lưu bản rõ |
| Băm | API token | Sanctum đã băm; hiển thị một lần |
| Mã hoá có thể giải mã (ứng dụng) | Lương, CCCD, hợp đồng, tài khoản ngân hàng, secret cần hiện lại | Cast mã hoá trong `Shared/Security/Encryption`; **khoá dữ liệu tách khỏi `APP_KEY`**, ciphertext mang số phiên bản khoá để xoay khoá không mất dữ liệu cũ |
| Blind index (HMAC) | Cột mã hoá cần tìm đúng giá trị (vd. CCCD) | Chỉ tìm chính xác, khoá HMAC riêng; không tìm gần đúng trên cột mã hoá |
| Mã hoá bản sao lưu | Backup | Phase 7 |
| TLS | Mọi kết nối | HTTPS bắt buộc ở production, HSTS |

Laravel có sẵn hashing và encryption nhưng **không dùng một cơ chế cho mọi loại dữ liệu**. Không mã hoá cột chỉ vì "cho chắc": cột Internal giữ rõ để lọc, sắp xếp và đánh index được. Khoá mã hoá không nằm trong repo; xoay khoá có test (P6-01).

---

## 5. Checklist bảo mật API

| Hạng mục | Yêu cầu | Cưỡng chế / kiểm tra |
| :--- | :--- | :--- |
| HTTPS | Bắt buộc ở production | P7-06 |
| Xác thực | Sanctum | P1-07 đến P1-09 |
| Mật khẩu | Argon2id | P1-07, test hash |
| Rate limit | Đăng nhập, quên mật khẩu, lời mời, API | P1-07, thẻ `auth` |
| CORS | Allowlist domain, không `*` | P1-07, P7-06 |
| CSRF | Bảo vệ cookie SPA | P1-07 |
| SQL injection | Truy vấn có tham số; không ghép chuỗi vào SQL; cột sắp xếp/lọc qua whitelist | Test payload (thẻ `sec`) |
| XSS | Escape đầu ra; chữ có định dạng là Markdown, chỉ thành HTML qua `Shared\Security\Sanitization\SafeMarkdown`, FE chỉ được `v-html` với trường do nó tạo; CSP | `SafeMarkdownTest` (bộ payload `XssPayloads`), `SanitizationRulesTest`; P3-13, P7-06 |
| **IDOR** | Mỗi resource kiểm tra tenant, quyền và data scope; không chỉ kiểm tra "tồn tại" | Route sweep (thẻ `sec`, xem tenant-isolation) |
| **Mass assignment** | Chỉ `$fillable`; **cấm `$guarded = []`**; `tenant_id`, `created_by`, `salary`, `is_admin` không bao giờ nhận trực tiếp từ client | Pest arch test + test payload |
| Upload file | Mục 6 | P3-08 |
| Secrets | Không commit `.env`/khoá; chỉ `.env.example` | CI quét bí mật |
| Audit log | Mục 7 | P1-12 |
| Header bảo mật | `X-Content-Type-Options`, `Referrer-Policy`, `X-Frame-Options`/CSP, HSTS | Cơ bản ở P1-07, đầy đủ ở P7-06 |

Ví dụ IDOR: `GET /api/v1/employees/123` không được dừng ở "nhân viên 123 có tồn tại". Phải kiểm tra tenant, permission `employee.view` và data scope của người đang gọi.

Ví dụ mass assignment: body `{"full_name":"A","tenant_id":"khác","salary":100000000,"is_admin":true}` chỉ được lấy `full_name`; các trường còn lại bị bỏ qua hoặc bị từ chối (422), và trường nhạy cảm đi qua luồng và quyền riêng.

---

## 6. Upload file

- Không tin phần mở rộng; kiểm tra MIME **và nội dung thật** của file.
- Giới hạn dung lượng theo loại file.
- Đổi tên khi lưu (không dùng tên gốc làm đường dẫn).
- Lưu ở private storage hoặc private bucket, không để trong thư mục public.
- Kiểm tra quyền trước khi tải xuống; dùng signed URL có hạn.
- Đường dẫn có tiền tố tenant (xem tenant-isolation).

**File đính kèm (P3-08), cách đang làm:**

- Loại cho phép: PNG, JPEG, GIF, WebP, PDF, TXT, CSV, DOCX, XLSX, PPTX; đuôi và nội dung phải khớp. File Office được đọc danh sách thành phần để chặn macro. Không SVG, HTML, file chạy, file nén.
- Tối đa 10 MB (`ATTACHMENT_MAX_BYTES`; PHP cần `upload_max_filesize`, `post_max_size` không nhỏ hơn); 30 lượt tải lên mỗi phút cho một người, 60 lượt tải xuống mỗi phút cho một địa chỉ.
- Tải xuống luôn là `attachment` kèm `nosniff`, `no-referrer`, `Cache-Control: private, no-store`.
- Link tải nằm trong URL, nên ai có link đều tải được trong 5 phút: **máy chủ web khi triển khai phải che tham số `signature` trong log truy cập**.
- **Chưa quét virus** (xem backlog).

---

## 7. Audit log và giám sát

Module **Audit** (xem [architecture-blueprint.md](../architecture/architecture-blueprint.md)) sở hữu bảng `audit_logs`, các module khác ghi qua `Shared\Contracts\AuditLogger`.

Trường tối thiểu: `actor_id`, `tenant_id`, `action`, `resource_type`, `resource_id`, `old_values`, `new_values`, `ip_address`, `user_agent`, `created_at`.

Quy tắc:
- Ghi các hành động quan trọng: đăng nhập thất bại hàng loạt, đổi quyền, đổi lương/hợp đồng, **đọc** dữ liệu Confidential, tạo/thu hồi token, impersonation, xoá, xuất dữ liệu.
- **Không** ghi bản rõ mật khẩu, token, secret hay toàn bộ dữ liệu cá nhân vào log/audit; ghi tên trường đã đổi và giá trị che hoặc băm với trường nhạy cảm.
- Bất biến: không `UPDATE`/`DELETE` (kể cả bằng role ứng dụng); quyền xem riêng; có thời hạn lưu trữ.
- Có cảnh báo bảo mật: đăng nhập bất thường, brute force, truy cập chéo tenant bị chặn, tăng đột biến lỗi 403/404.

Giám sát vận hành (log ứng dụng, theo dõi lỗi, request chậm, query chậm, hàng đợi) ở P7-03; log phải có `tenant_id` và `request_id`, không chứa dữ liệu nhạy cảm.

---

## 8. Mức ưu tiên và nơi thực hiện trong kế hoạch

| Mức | Nội dung | Thực hiện ở |
| :-: | :--- | :--- |
| **P0** - bắt buộc trước khi viết nghiệp vụ | Cách ly tenant và chống IDOR; xác thực và kiểm tra membership; RBAC + Data Scope; validation và chống mass assignment; băm mật khẩu, HTTPS, quản lý bí mật; ràng buộc CSDL và index theo tenant; rate limit xác thực; test truy cập chéo tenant; **RLS** | Phase 1 (P1-02 đến P1-12), Gate P1 |
| **P1** - trước khi dùng thực tế | Cache và queue Redis; audit log; private file storage; sao lưu và thử khôi phục; theo dõi lỗi và giám sát; header, CORS, CSRF đầy đủ; retry và idempotency cho queue; kiểm thử tải | Phase 3 (Gate MVP) và Phase 7 |
| **P2** - khi mở rộng | Read replica, partition, CDN, tracing phân tán, WAF, search engine riêng | Sau Phase 7, khi có số đo cho thấy cần |

**Khác với đề xuất ban đầu:** RLS được đặt ở **P0**, không phải P2. Lý do: RLS đã nằm sẵn trong schema (P1-03), kèm composite FK và cơ chế `set_config` trong transaction; thêm RLS về sau sẽ phải sửa mọi bảng, mọi kết nối và mọi test, trong khi đặt từ đầu gần như không tốn thêm. RLS là lớp phòng thủ bổ sung **chứ không thay** cho cách ly ở tầng ứng dụng.
