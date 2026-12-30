# Nexus Workspace - Tenant Isolation

Cách ly tenant là yêu cầu bảo mật **ưu tiên cao nhất**. Tài liệu này là chuẩn bắt buộc cho mọi bảng, endpoint, tác vụ nền và tính năng mới. Bổ sung cho [security-policy.md](security-policy.md) và mục 3 của [nexus_workspace_architecture.md](../architecture/nexus_workspace_architecture.md).

## 1. Kịch bản phải chặn được

User A thuộc Công ty A, User B thuộc Công ty B; cả hai đều có employee ID, project ID hợp lệ. User A **không** được đọc, sửa, xoá hay đếm dữ liệu của Công ty B, bằng bất kỳ đường nào: API, tìm kiếm, xuất file, realtime, cache, queue, storage.

## 2. Chuỗi xử lý bắt buộc cho mỗi request

| Bước | Việc | Thực hiện |
| :-: | :--- | :--- |
| 1 | Xác thực: user là ai | Sanctum |
| 2 | Xác định tenant được yêu cầu | `IdentifyTenant`: header `X-Tenant-ID` hoặc subdomain; tenant phải tồn tại và `ACTIVE` |
| 3 | Kiểm tra membership | Tra `tenant_users` (`ACTIVE`, chưa xoá mềm) **ở mỗi request** |
| 4 | Kiểm tra permission | Middleware permission / Policy |
| 5 | Kiểm tra data scope | `DataScopeEvaluator` (`OWN`, `PARTICIPANT`, `TEAM`, `DEPARTMENT`, `TENANT`) |
| 6 | Truy vấn có tenant | `BelongsToTenant` + RLS (`app.current_tenant_id`) |

## 3. Quy tắc kỹ thuật

1. **Không tin `tenant_id` từ request body/query.** Tenant chỉ lấy từ ngữ cảnh đã xác thực (bước 2 và 3). `tenant_id` không nằm trong `$fillable` của bất kỳ model nào.
2. `X-Tenant-ID` chỉ là **yêu cầu chọn workspace**, không phải bằng chứng quyền truy cập.
3. Mọi truy vấn nghiệp vụ đi qua model có `BelongsToTenant`; truy vấn thô (`DB::`) phải có điều kiện `tenant_id` và chạy sau khi đã set context. `Controller` không gọi `DB::`.
4. Khoá ngoại giữa bảng tenant dùng **composite FK `(tenant_id, id)`**; mọi bảng có `UNIQUE (tenant_id, id)`.
5. **RLS bật và `FORCE`** trên mọi bảng có `tenant_id`; ứng dụng kết nối bằng `nexus_app` (không owner, không `BYPASSRLS`).
6. Cache key luôn có tiền tố tenant: `t:{tenant_id}:...`; cache liên quan quyền có thêm user và số phiên bản quyền.
7. Queue job mang `tenant_id` trong payload và **khôi phục context đầy đủ** (container và PostgreSQL) trước khi chạy.
8. Storage, broadcast channel, tên kênh realtime đều có tiền tố tenant.
9. **Membership không được cache dài hạn.** Khi user bị gỡ/đình chỉ, request kế tiếp phải bị từ chối dù token Sanctum còn hạn; nếu cần cache để tăng tốc thì phải vô hiệu ngay khi đổi trạng thái membership.
10. Tenant `SUSPENDED` hoặc hết hạn bị chặn ở bước 2.

## 4. Các lớp phòng thủ

| Lớp | Cơ chế | Chặn được | Không chặn được |
| :--- | :--- | :--- | :--- |
| Ứng dụng | `TenantScope` (fail-closed), `BelongsToTenant`, policy | Quên điều kiện tenant trong truy vấn thông thường | `withoutGlobalScopes()`, truy vấn thô, công cụ báo cáo |
| Dữ liệu | Composite FK | Tham chiếu chéo tenant khi ghi | Đọc chéo tenant |
| Engine | RLS + `FORCE` | Đọc/ghi chéo tenant kể cả khi lớp ứng dụng bị bỏ qua hoặc có SQL injection | Quyền sai bên trong cùng tenant (do phân quyền xử lý) |

Ba lớp chồng lên nhau; không lớp nào được coi là đủ một mình.

## 5. Mã lỗi khi truy cập chéo tenant

- Resource của tenant khác: trả **404**, không phải 403, để không lộ việc resource tồn tại.
- Có resource trong tenant nhưng thiếu permission hoặc ngoài data scope: **403** (hoặc 404 nếu việc tồn tại bản thân là thông tin nhạy cảm; quy ước theo từng resource ghi trong OpenAPI).
- Danh sách và đếm chỉ phản ánh dữ liệu trong tenant và scope (`COUNT()` cũng không được lộ số liệu chéo tenant).

## 6. Truyền ngữ cảnh tenant

| Nơi | Cách làm | Rủi ro cần kiểm tra |
| :--- | :--- | :--- |
| HTTP | `IdentifyTenant` bọc request trong transaction, `set_config(..., true)` | Không rò sang request kế tiếp (PgBouncer, Octane) |
| Queue job | `tenant_id` trong payload; middleware job khôi phục context, **reset sau job** | Worker dùng lại process: job sau không được thừa hưởng context của job trước; job thiếu `tenant_id` phải fail |
| Command, scheduler | Lặp từng tenant, set context tường minh | Context của lần lặp trước không rò sang lần sau |
| Seeder, factory | Set context từng tenant **trong transaction** | `set_config(..., true)` mất ngay nếu không có transaction |
| Webhook, trang công khai | Tenant lấy từ dữ liệu đã xác thực (giao dịch, tin tuyển dụng), không từ input thô | Giả mạo định danh tenant |
| Realtime | Kênh riêng tư, tên có tenant và mã kênh (`realtime_channel_keys`); ký kênh đọc mã trước rồi mới kiểm membership và quyền; ai mất quyền thì đổi mã trong cùng transaction (quyền từ vai trò: đổi thêm một lần sau khi cache quyền đã mới); người bị đình chỉ, rời tenant, đăng xuất, đổi mật khẩu thì bị ngắt kết nối. Chỗ mới lấy đi quyền phải gọi `RealtimeAccess`. Sự kiện phát sau commit qua `PublishActivity` (`TenantScopedJob`), chỉ mang hành động và id; việc của task (kể cả bình luận, file) không bao giờ lên kênh `project`. Thông báo mới chỉ phát `notification.created` rỗng lên kênh `user` của người nhận (`AnnounceNotifications`) | Đăng ký kênh tenant khác; mất quyền giữa lúc xin kênh; bảng mọi điểm mất quyền; sự kiện tới người không còn thấy task |
| Cache, storage | Tiền tố `t:{tenant_id}` | Đoán đường dẫn/khoá |

## 7. Kiểm thử bắt buộc (thẻ `tenant` và `sec`)

1. **Route sweep tự động:** test liệt kê mọi route có tham số resource (từ router), tạo dữ liệu ở tenant B, gọi bằng user tenant A với id của B; kỳ vọng 404 (hoặc 403 theo quy ước). Route mới nào không qua được sweep thì CI đỏ. Mục tiêu: **100% truy cập chéo tenant bị chặn**.
2. Test ở ba tầng: Eloquent (scope), SQL thô bằng `nexus_app` (RLS), và HTTP.
3. Giả mạo: body chứa `tenant_id` khác bị bỏ qua hoặc 422; `X-Tenant-ID` của tenant không thuộc về trả 403; token gắn tenant A dùng cho tenant B trả 403.
4. Vòng đời membership: gỡ/đình chỉ rồi gọi lại cùng token trả 403 ở tenant đó, tenant còn lại vẫn dùng được.
5. Queue/command/connection pool: hai tác vụ liên tiếp khác tenant không lẫn; job thiếu `tenant_id` fail; không rò qua PgBouncer.
6. Cache và storage: tenant B không đọc được khoá/đường dẫn của A.
7. Tìm kiếm, xuất file, báo cáo, realtime: chỉ trong tenant và scope.

## 8. Checklist cho mỗi thay đổi

- [ ] Bảng mới: `tenant_id`, `UNIQUE (tenant_id, id)`, composite FK, RLS + `FORCE`, `BelongsToTenant`, index bắt đầu bằng `tenant_id`.
- [ ] Endpoint mới: có trong route sweep; không nhận `tenant_id` từ client; permission và data scope khai báo.
- [ ] Tác vụ nền mới: mang `tenant_id`, reset context sau khi chạy, fail khi thiếu.
- [ ] Cache/file/kênh realtime mới: có tiền tố tenant.
- [ ] Không có `withoutGlobalScopes()` hay `DB::` trong luồng tenant mà không có lý do ghi chú và test.
