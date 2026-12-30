# Bằng chứng P3-09 · Realtime theo tenant

Trạng thái: **Xong.** Đạt trên máy local và CI `main`. Nhánh `feature/p3-09-realtime` (từ `main` ở `652507d`). Mỗi bước một commit: 9.1 `7b9559c` (máy chủ Reverb), 9.2 `54189b8` (mã kênh, ký kênh), 9.3 `2de2104` (mất quyền thì đổi kênh), 9.4 `4d57006` (phát sự kiện); bước 9.5 (worker thật, nhiều tenant, tấn công, tải, bằng chứng) `ade6e24`. Kèm `eec35ef` sửa một test chập chờn có sẵn của lời mời.

## Làm gì

- **Máy chủ:** Laravel Reverb (MIT), một service trong Docker Compose. Không nhận sự kiện từ client; từ chối khởi động khi `REVERB_APP_SECRET` thiếu hoặc ngắn hơn 32 ký tự.
- **Tên kênh:** `private-tenant.{tenant}.{mã kênh}.{loại}`. Mã kênh là UUID ngẫu nhiên của tenant ở bảng `realtime_channel_keys` (RLS `FORCE`).

| Loại | Ai vào được | Mang gì |
| :-- | :-- | :-- |
| `tenant` | mọi thành viên đang hoạt động | chỉ `channel.rotated`, rỗng |
| `user.{id}` | chính người đó | việc của task họ tạo hoặc được giao |
| `project.{id}` | người thấy project (`project.view`) | việc của project, không có gì về task |
| `project.{id}.tasks` | người thấy **mọi** task của project | việc của task, kể cả bình luận và file |

- **Xin kênh:** `POST /api/v1/realtime/subscriptions` với `socket_id` và `project_id` (tuỳ chọn). Đọc mã kênh trước, rồi mới hỏi tư cách thành viên và quyền.
- **Mất quyền:** đổi mã kênh trong cùng transaction với việc gỡ quyền; quyền từ vai trò thì đổi thêm một lần sau khi cache quyền đã mới. Người bị đình chỉ, rời tenant, đăng xuất, đổi mật khẩu hoặc bị thu hồi token thì bị ngắt kết nối.
- **Sự kiện:** listener chạy sau commit, job `PublishActivity` (`TenantScopedJob`, thử 3 lần). Tên sự kiện là hành động (`task.moved`), dữ liệu chỉ có id:

| Về | Dữ liệu |
| :-- | :-- |
| project | `{project_id, id}` |
| một task | `{project_id, task_id}` |
| bình luận, file của task | `{project_id, task_id, id}` |
| nhiều task cùng đổi | `{project_id, task_id: null}` |

## Đã chốt với user

- Mã kênh theo tenant, bảng thuộc module `Notification`, tắt sự kiện từ client, dữ liệu mỏng, bình luận và file của task không lên kênh `project`.
- Giữ kênh thứ tư `tenant`: một tin cho cả tenant thay vì gửi từng người.
- Kênh `user` chỉ tới người **hiện còn** thấy task; người vừa bị bỏ giao cũng nhận một tin.
- Nhiều task cùng đổi thì `task_id` là `null`, vì không phải ai nhận tin cũng thấy hết các task đó.
- Tenant chưa có ai mở realtime thì không phát gì.

## Danh sách bắt buộc mục 6

**Thành phần trong `Shared/`:**
- [x] Chỉ thêm interface `Contracts/RealtimeAccess`: Identity, Tenant, Authorization và Project cùng gọi, Notification cài. Không phụ thuộc module; đã ghi ở `shared-foundation.md`.
- [x] Không tự viết thuật toán bảo mật: chữ ký kênh do thư viện Pusher mà Laravel dùng tạo ra.

**Module:**
- [x] Module `Notification` có trong bảng sở hữu và `deptrac.yaml`; dùng module khác qua `Contracts`, `Events`. Deptrac và test kiến trúc xanh.
- [x] Controller mỏng; không thêm Repository hay `Base*`.

**Bảng mới `realtime_channel_keys`:**
- [x] Có `tenant_id` với khoá ngoại tới `tenants`, RLS bật và `FORCE`, `BelongsToTenant`, migration có `down()`; `tests/Schema` xanh. Có trong danh sách bảng của phép quét chéo tenant.

**Endpoint mới (1 route):**
- [x] Quét chéo tenant; 401/403/404/422/429; giới hạn 120 lượt mỗi phút mỗi người; OpenAPI và `ApiContractTest`.
- [x] Không nhận `tenant_id`, mã kênh hay tên kênh từ client.

**Tác vụ nền (3 job):**
- [x] `PublishActivity`, `AnnounceMovedChannels` là `TenantScopedJob`; `EndConnections` là `PlatformJob`, vì tài khoản và kết nối không thuộc tenant nào.
- [x] Chạy lại được: sự kiện chỉ nói "có thay đổi", nhận hai lần không sai.

**Màn hình mới:** không có (giao diện ở P3-14).

## Kiểm ở bước 9.5

### Nhiều tenant cùng lúc, worker thật

Các tiến trình `queue:work` riêng, Redis thật, Reverb thật, WebSocket thật.

- **Ba tenant, ba worker chạy song song:** 30 thay đổi xen kẽ, mã kênh của tenant thứ ba đổi khi việc còn chờ. Hai tenant đầu nhận đúng 10 tin của mình; người còn ở kênh cũ của tenant thứ ba chỉ nhận `channel.rotated`. Test đòi hỏi ít nhất hai worker thật sự có việc.
- **Rời project khi tin còn trong hàng đợi:** không nhận tin đó, kể cả sau khi xin lại kênh.
- **Reverb không trả lời:** job quay lại hàng đợi và được gửi ở lần sau.

### Ca tấn công

Kẻ tấn công là thành viên của tenant, chỉ thấy task của mình.

| Cách tấn công | Kết quả |
| :-- | :-- |
| Dùng chữ ký của kênh này cho kênh khác (task của project, người khác, tenant khác có mã bị lộ, `presence-`, `private-encrypted-`) | từ chối |
| Đổi hoặc bỏ `channel_data`; dùng chữ ký trên kết nối khác | từ chối |
| Vào kênh không cần chữ ký có tên gần giống | vào được nhưng không bao giờ có tin |
| Giữ chữ ký cũ, vào lại kênh cũ sau khi mất quyền | vào được nhưng không còn tin nào |
| Gọi API của Reverb (xem kênh, kết nối; gửi sự kiện; ngắt người khác) không có chữ ký đúng | 401 |
| Gửi dồn dập | bị ngắt kết nối; người khác không bị ảnh hưởng |

Các ca ở bước 9.2 (header tenant giả, token tích hợp, `socket_id` lạ, trường giả, CSRF) nằm trong `RealtimeChannelTest`.

### Tải

`realtime-load.mjs` chạy bằng Node 24 với một container Reverb riêng, số đo ở `realtime-load-result.json`. Mỗi kết nối vào 4 kênh.

| Phép đo | Kết quả |
| :-- | :-- |
| Kết nối | 900 (30 tenant × 30 người) |
| Sự kiện | 1.000 trong 20 giây (50 mỗi giây) |
| Lượt nhận | 30.000 trên 30.000; **0 lẫn tenant, 0 mất, 0 trùng, 0 kết nối bị rớt** |
| Từ lúc gửi tới lúc nhận (ms) | p50 4,4; p95 5,5; p99 6,2; lớn nhất 14 |
| Reverb trả lời lời gọi gửi (ms) | p50 4,8; p95 5,7; p99 6,6 |
| Kết nối và vào 4 kênh (ms) | p50 18,1; p95 53,8; p99 254,4 |
| Vượt 1.000 kết nối | thử thêm 105: 100 vào được, 5 bị từ chối; người đang kết nối không bị rớt |

- **Phép kiểm biết báo đỏ:** cho cứ 50 sự kiện có một cái gửi nhầm sang tenant kế bên thì script đếm ra 50 lượt nhận sai và thoát với mã lỗi.
- **Giới hạn của phép đo:** script tự ký kênh và tự gửi như backend, nên số này là của Reverb, chưa gồm thời gian trong hàng đợi và truy vấn của job. Tất cả chạy trên một máy, không qua mạng; không phải số của môi trường chạy thật.

## Giới hạn đã biết

- **`channel.rotated` có thể lỡ** (mất mạng đúng lúc, Reverb khởi động lại): người còn quyền sẽ im lặng ở kênh cũ cho tới khi xin lại. Đây là hướng hỏng an toàn: thiếu tin, không lộ tin.
- **Tin có thể mất:** Reverb không lưu lại tin cho người đang mất kết nối; job thử 3 lần rồi thôi. Realtime chỉ là lời nhắc tải lại, không phải nguồn dữ liệu.
- **Ngắt kết nối tác động mọi thiết bị** của người đó, kể cả khi chỉ đăng xuất một máy; thiết bị còn phiên thì nối lại được.
- **Token hoặc phiên tự hết hạn không ngắt kết nối đang mở.** Người đó vẫn là thành viên còn quyền; muốn xin kênh mới thì phải đăng nhập lại.
- **Tối đa 1.000 kết nối trên một máy chủ** (`REVERB_APP_MAX_CONNECTIONS`). Ảnh Docker chưa có extension vòng lặp sự kiện (`uv`), nên PHP dùng `stream_select`, vốn chỉ theo dõi được khoảng 1.024 kết nối. Muốn hơn thì phải thêm `uv` hoặc chạy nhiều máy chủ qua Redis (Phase 7).
- **Người thấy cả tenant nhưng không ở trong project** (scope `TENANT`) vẫn nhận tin về task họ tạo hoặc được giao.

## Điều cần nhớ cho các task sau

- **P3-14 (giao diện):**
  - Xin lại kênh khi kết nối lại, khi nhận `channel.rotated`, và **định kỳ** (đề xuất 5 phút) để phòng lỡ tin đó. Tên kênh khác thì rời kênh cũ, vào kênh mới rồi tải lại dữ liệu.
  - Mỗi lần kết nối có `socket_id` mới nên chữ ký cũ không dùng lại được.
  - Vào kênh **trước**, tải dữ liệu **sau**, để không lỡ thay đổi ở giữa.
  - Người thấy mọi task có thể nhận cùng một tin ở `project.tasks` và `user`; gộp các lần tải lại sát nhau.
  - `task_id: null` thì tải lại danh sách hoặc bảng của project, và task đang mở nếu cùng project.
  - Xin kênh bị 403 hoặc 404 thì ngừng nghe project đó.
- **P3-10 (thông báo):** dùng lại kênh `user`, `ChannelKeys` và `RealtimeServer`; dữ liệu vẫn chỉ có id.
- **Đổi mật khẩu khi đang đăng nhập** (chưa có API): phải gọi `RealtimeAccess::disconnect($userId)` như `ResetPassword`.
- **Chỗ mới lấy đi quyền** phải gọi `RealtimeAccess`; test kiến trúc chỉ bắt được các lệnh xoá, sửa thành viên hàng loạt.
- **Triển khai:**
  - Chạy migration `2026_12_28_000001_create_realtime_channel_keys_table`.
  - Đặt `BROADCAST_CONNECTION=reverb` và chạy queue worker; với `QUEUE_CONNECTION=sync` thì người dùng phải chờ lúc phát tin.
  - Mọi job đang chung một hàng đợi, nên một lượt import lớn làm tin tới chậm; nên tách hàng đợi hoặc chạy nhiều worker.
  - Bản phát hành bỏ quyền khỏi danh mục thì khởi động lại Reverb để mọi người xin lại kênh.

## Test

| Tệp | Nội dung |
| :-- | :-- |
| `tests/Feature/Realtime/ReverbServerTest.php` (mới) | cấu hình máy chủ, chữ ký, sự kiện từ client, secret |
| `tests/Auth/RealtimeChannelTest.php` (mới) | ai được ký vào kênh nào, mất quyền giữa lúc xin |
| `tests/Auth/RealtimeAccessLossTest.php` (mới) | mọi điểm mất quyền, ngắt kết nối |
| `tests/Auth/RealtimeActivityTest.php` (mới) | ai nghe được gì, worker thật, nhiều tenant, tấn công |
| `tests/Architecture/RealtimeAccessRulesTest.php` (mới) | sửa thành viên hàng loạt phải đổi kênh |

## Làm hỏng có chủ đích

| Bước | Số phép | Bị bắt | Ghi chú |
| :-- | :-: | :-: | :-- |
| 9.3 | 24 | 23 | phép còn lại chỉ ra một đoạn thừa, đã bỏ |
| 9.4 | 15 | 15 | sau commit, người nhận, kênh, thứ tự đọc mã |
| 9.5 | 7 | 7 | bỏ nhãn `TenantScopedJob` do `QueueRulesTest` bắt, không phải test realtime |

**Kết quả (30/12/2026, máy local):**

- Realtime và queue 140; quét chéo tenant, lời mời và kiến trúc 199: đều qua ở lượt cuối. `composer lint` sạch.
- Chạy ở bước 9.4, từ đó code trong `app/` không đổi: tấn công, chéo tenant, RBAC và hợp đồng 421; project, task, sprint 466; `tests/Schema` 502; file, bình luận, activity và kiến trúc 308. Trong nhóm cuối `ActivityLogTest` đỏ một ca vì chạy song song với bộ khác dùng chung thư mục `Storage::fake`; chạy lại riêng thì qua.
- **Chưa chạy:** Infection cho phần mới.

**CI `main` (30/12/2026):** [run 52673034782](https://github.com/nam-104/nexus-workspace/actions/runs/52673034782) trên `f7c2fb7` xanh: Pest 3505 (40.125 assertion), độ phủ 97,7%, e2e với backend thật (luồng) 167. Các job frontend được bỏ qua vì P3-09 không đụng `frontend/`. Lượt trước đỏ không do P3-09: `composer audit` báo lỗ hổng mới ở `egulias/email-validator`, `league/commonmark`, `predis/predis`, `nette/utils`; nâng cả bốn ở `f7c2fb7`.
