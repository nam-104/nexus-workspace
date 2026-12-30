# Bằng chứng P3-10 · Thông báo

Trạng thái: **Xong.** Đạt trên máy local và CI `main`. Nhánh `feature/p3-10-notifications` (từ `main` ở `885afac`). Mỗi bước một commit: 10.1 `26440fb` (bảng, giới hạn nhắc tên), 10.2 `fd1f391` (giao task, nhắc tên, realtime), 10.3 `4aa67f9` (API), 10.4 `7f04ce5` (email gom nhóm, nhắc đến hạn), 10.5 `d20df83` (worker thật, tấn công, bằng chứng). Chỉ backend; giao diện ở P3-14.

## Làm gì

| Loại | Ai được báo | Chống trùng (chỉ mục duy nhất trong CSDL) |
| :-- | :-- | :-- |
| `task_assigned` | người vừa được giao task | không khoá: A → B → A thì A được báo lại |
| `comment_mentioned` | người mới được nhắc tên, trên task hoặc trên project | một lần mỗi bình luận |
| `task_due` | người đang giữ task đến hạn ngày mai | một lần mỗi task và ngày hạn; dời hạn thì báo lại |

- **Ghi:** cùng transaction với thao tác, trong savepoint riêng. Ghi lỗi thì thao tác chính vẫn xong. Không báo cho chính người làm, người không thấy task hoặc project, và người đã tắt cả hai kênh.
- **Dữ liệu mỏng:** bảng `notifications` chỉ giữ id. Tiêu đề, tên người đọc lúc hiển thị, theo quyền lúc đó.
- **Realtime:** sau commit, `notification.created` rỗng lên kênh `user` của người có thông báo mới trong app.
- **Email:** 10 phút sau thông báo đầu, `TakeNotificationsForEmail` đánh dấu mọi thông báo đang chờ của người đó rồi commit; sau đó `SendNotificationEmail` gửi **một** email. Tối đa 20 mục mới nhất, không có nội dung bình luận.
- **Nhắc đến hạn:** lệnh `notifications:remind-due-tasks`, theo lịch của `NOTIFICATION_TIMEZONE`.

| API | Việc |
| :-- | :-- |
| `GET /api/v1/notifications` | danh sách của mình, mới nhất trước, cursor; `filter[unread]=true` |
| `GET /api/v1/notifications/unread-count` | số chưa đọc, luôn khớp danh sách |
| `POST /api/v1/notifications/{id}/read`, `POST /api/v1/notifications/read-all` | đánh dấu đã đọc |
| `GET`, `PATCH /api/v1/notification-preferences` | cài đặt theo loại và kênh, riêng từng workspace |

## Đã chốt với user

- Tối đa 20 người nhắc trong một bình luận (422 `comment_mentions_too_many`); bình luận cũ đã vượt vẫn sửa được nếu không nhắc thêm ai.
- Đánh dấu trước rồi mới gửi: thà hiếm khi mất một email còn hơn gửi trùng, vì thông báo trong app vẫn còn.
- Chỉ gửi lại khi chắc chắn máy chủ thư chưa nhận (không kết nối được, hoặc từ chối bằng mã 4xx/5xx), tối đa 3 lần sau 1, 10 và 60 phút.
- Lúc gửi kiểm lại: tenant, tài khoản, tư cách thành viên, quyền xem, task/project/bình luận còn sống, đã đọc chưa, kênh email còn bật. Tắt kênh app không làm tắt email.
- Mất quyền thì thông báo ẩn và không tính vào số chưa đọc; có quyền lại thì hiện lại.
- Bị bỏ giao trong 10 phút chờ mà vẫn thấy task thì email vẫn báo "được giao", giống trong app.
- Chưa làm, đã ghi ở [backlog](../../plan/backlog.md): báo quá hạn, báo bình luận mới không nhắc tên, múi giờ theo workspace, email theo ngôn ngữ người nhận, đặt lịch cho lệnh nhắc hạn.

## Danh sách bắt buộc mục 6

**Thành phần trong `Shared/`:**
- [x] Thêm `Contracts/TenantNames` (Tenant cài) và `DataScopeFilter::applyForUser` (Authorization cài), không phụ thuộc module; đã ghi ở `shared-foundation.md`.

**Module:**
- [x] `Notification` dùng Project, Work qua `Contracts` và `Events`; bảng có trong bảng sở hữu. Deptrac và test kiến trúc xanh.
- [x] Controller mỏng; không thêm Repository hay `Base*`.

**Bảng mới `notifications`, `notification_preferences`:**
- [x] `tenant_id` với khoá ngoại, khoá ngoại ghép theo tenant, RLS bật và `FORCE`, `BelongsToTenant`, migration có `down()`; `NotificationSchemaTest` và quét RLS xanh.

**Endpoint mới (6 route):**
- [x] Quét chéo tenant; 401/403/404/422; OpenAPI và `ApiContractTest`. Danh sách phân trang, số câu truy vấn không tăng theo số dòng.
- [x] Không nhận tenant, người nhận hay danh sách id từ client.

**Tác vụ nền (3 job, 1 lệnh):**
- [x] Cả ba job là `TenantScopedJob`; payload chỉ có id, không có địa chỉ email hay tiêu đề.
- [x] Chạy lại không gửi trùng, không tạo trùng (mục dưới). Lệnh chạy riêng từng tenant; tenant lỗi không chặn tenant khác.

**Màn hình mới:** không có.

## Kiểm ở bước 10.5

### Worker thật, máy chủ thư thật

Các tiến trình `queue:work` riêng, Redis thật và một máy chủ SMTP nhỏ cho test (`tests/Support/smtp-server.php`) ghi lại mọi email nhận được.

| Tình huống | Kết quả |
| :-- | :-- |
| 3 tenant, 4 worker song song, 28 thông báo cho 6 người, một người ở hai tenant | 7 email, mỗi người mỗi tenant đúng một; không nội dung nào của tenant khác |
| Worker chạy trước khi đủ 10 phút | không gửi gì |
| Worker bị giết khi máy chủ thư đã nhận nhưng chưa trả lời, job được giao lại | không gửi lần hai; thông báo mới sau đó vẫn gửi bình thường |
| Máy chủ thư không chạy, rồi chạy lại | gửi được ở lần sau |
| Như trên, nhưng người nhận bị đưa khỏi project trong lúc chờ | không gửi |
| Lệnh nhắc đến hạn chạy 3 tiến trình cùng lúc với 40 task | 40 thông báo, một email |

Test đòi hỏi ít nhất hai worker thật sự có việc. Cả tệp chạy lặp 3 lượt đều qua.

### Ca tấn công

| Cách tấn công | Kết quả |
| :-- | :-- |
| Người ở hai workspace dùng workspace này để đọc, đánh dấu thông báo của workspace kia | không thấy; 404 |
| Header tenant của workspace mình không thuộc về, trên 5 route | 403 |
| Gửi kèm `tenant_id`, `tenant_user_id`, `user_id`, `ids` của người khác | bị bỏ qua; chỉ đổi của mình |
| Chèn SQL vào bộ lọc, cursor, id, loại | 4xx, dữ liệu không đổi |
| Nhắc tên, giao task cho người ngoài project hoặc của workspace khác | không tạo thông báo, không gửi email |
| Job trỏ tới người hoặc thông báo của tenant khác, hoặc của người khác | không gửi, không đánh dấu |
| Giao rồi bỏ giao 10 lần để dội email | một email |
| Tên, tiêu đề có xuống dòng để giả dòng hoặc header email | gộp về một dòng, không thêm người nhận (`NotificationEmailTest`) |

### Tốc độ (máy local)

| Phép đo | Kết quả |
| :-- | :-- |
| Trang đầu của danh sách, 20.000 thông báo chưa đọc của một người | khoảng 2 ms (câu truy vấn) |
| Đếm số chưa đọc, cùng dữ liệu | tối đa 13 ms (câu truy vấn) |
| Lệnh nhắc hạn: 200 người, 5.000 task | 2,8 giây; chạy lại 2,1 giây |
| Đánh dấu và dựng email từ khoảng 2.000 thông báo của một người | 71 ms và 114 ms |

Lệnh nhắc hạn hỏi quyền theo từng người, nên số câu truy vấn tăng theo số người có task đến hạn, không theo số task.

## Giới hạn đã biết

- **Email có thể mất:** worker chết sau khi đánh dấu, hoặc mất Redis giữa hai job. Thông báo trong app vẫn còn.
- **Job "perhaps not sent" trong `failed_jobs`:** máy chủ thư có thể đã nhận. Chạy `queue:retry` cho job này có thể gửi trùng.
- **Job lấy bị mất** (mất Redis trong 10 phút chờ): thông báo đó chờ tới khi người nhận có thông báo kế tiếp rồi mới được gom.
- **`QUEUE_CONNECTION=sync` không biết chờ** nên không gửi email, trừ khi đặt `NOTIFICATION_EMAIL_AFTER_MINUTES=0`.
- **Đánh dấu đã đọc không phát realtime:** số chưa đọc trên thiết bị khác chỉ đổi khi tải lại.
- **Lệnh nhắc hạn chưa có lịch chạy;** task được đặt hạn ngày mai sau khi lệnh đã chạy thì không được nhắc, trừ khi chạy lại.

## Điều cần nhớ cho các task sau

### Link trong email có `?tenant=` (P3-11, P3-13, P3-14)

Email đã gửi đi thì không sửa được, nên các đường dẫn này phải mở được mãi:

| Link | Trang | Task |
| :-- | :-- | :-- |
| `/projects/{project_id}?tenant={tenant_id}` | chi tiết project (bình luận trên project) | P3-11 |
| `/projects/{project_id}/tasks/{task_id}?tenant={tenant_id}` | chi tiết task | P3-13 |

- **Đọc `tenant` trước khi tải dữ liệu.** App có thể đang mở workspace khác; không chuyển thì người dùng gặp 404 dù có quyền. Nên xử lý một chỗ ở router guard (`frontend/src/app/router/guards.ts`), không lặp ở từng trang.
- **`tenant` chỉ là gợi ý.** Chỉ chuyển khi nó nằm trong danh sách workspace của người dùng; ngược lại hiện trang không có quyền, không gọi API với giá trị đó. Backend vẫn kiểm tư cách thành viên ở mọi request.
- **Chưa đăng nhập** thì giữ nguyên cả đường dẫn lẫn `?tenant=` qua bước đăng nhập và chọn workspace.
- **Chuyển xong** thì bỏ `tenant` khỏi thanh địa chỉ, để người dùng đổi workspace rồi tải lại trang không bị kéo về.
- **E2E cần có:** mở link của workspace B khi app đang ở A; mở khi chưa đăng nhập; mở link của workspace không thuộc về; giá trị `tenant` sai định dạng.

### Khác

- **P3-14 (giao diện):**
  - Nhận `notification.created` thì tải lại số chưa đọc, và danh sách nếu đang mở. Tin rỗng, có thể tới hai lần.
  - Thông báo về task không có tên project. Bình luận trên project có `project` thay cho `task`.
  - `actor` rỗng khi không có người làm (nhắc hạn) hoặc không phải người.
  - Có thể cần nút "đánh dấu đã đọc" cập nhật ngay, vì thiết bị khác không được báo.
- **P3-12, P3-13:** nhắc quá 20 người trả 422 `comment_mentions_too_many`.
- **Triển khai (Phase 7):**
  - Chạy migration `2026_12_30_000001_create_notifications_tables`; chạy queue worker; đặt cấu hình thư thật.
  - Đặt lịch `notifications:remind-due-tasks` lúc 8:00 theo `NOTIFICATION_TIMEZONE`.
  - `REDIS_QUEUE_RETRY_AFTER` phải lớn hơn thời gian chạy tối đa của một job.

## Test

| Tệp | Nội dung |
| :-- | :-- |
| `tests/Schema/NotificationSchemaTest.php` (mới) | ràng buộc, chống trùng, khoá ngoại |
| `tests/Auth/NotificationTellTest.php` (mới) | ai được báo, theo cài đặt, rollback |
| `tests/Auth/NotificationApiTest.php` (mới) | danh sách, số chưa đọc, đã đọc, cài đặt |
| `tests/Auth/NotificationEmailTest.php` (mới) | khi nào gửi, còn gì trong email, không gửi trùng |
| `tests/Auth/NotificationDueTest.php` (mới) | nhắc đến hạn, múi giờ, tenant |
| `tests/Auth/NotificationWorkerTest.php` (mới) | worker và máy chủ thư thật |
| `tests/Auth/NotificationAttackTest.php` (mới) | ca tấn công |

## Làm hỏng có chủ đích

| Bước | Số phép | Bị bắt | Ghi chú |
| :-- | :-: | :-: | :-- |
| 10.1 | 9 | 9 | |
| 10.2 | 14 | 14 | ba phép lọt ở lượt đầu, đã siết test |
| 10.3 | 17 | 16 | phép còn lại chỉ thừa một câu đọc |
| 10.4 | 28 | 27 | phép còn lại không đổi kết quả: lớp phân quyền đã chặn; hai phép lọt ở lượt đầu, đã thêm test |
| 10.5 | 10 | 10 | bỏ nhãn `TenantScopedJob` do `QueueRulesTest` bắt, không phải test worker |

**Kết quả (30/12/2026, máy local):**

- Lượt cuối: thông báo, queue và kiến trúc 249 test xanh; `composer lint` sạch.
- Chạy ở bước 10.4, từ đó code trong `app/` không đổi: 1.844 test liên quan (task, sprint, bình luận, activity, realtime, tấn công, chéo tenant, RBAC, hợp đồng API, Unit, kiến trúc) xanh.
- **Chưa chạy:** Infection cho phần mới (để P3-15).

**CI `main` (30/12/2026):** [run 52701859451](https://github.com/nam-104/nexus-workspace/actions/runs/52701859451) trên `d20df83` xanh: Pest 3675 (41.075 assertion), độ phủ 97,7%, e2e với backend thật (luồng) 167. Các job frontend được bỏ qua vì P3-10 không đụng `frontend/`.
