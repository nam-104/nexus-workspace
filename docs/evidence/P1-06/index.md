# Bằng chứng P1-06 - Cache, queue, storage theo tenant

Trạng thái: **Xong** (cả 4 bước, CI xanh ở be22dbb: 285 test, 1155 assertion, độ phủ `app/Shared` 97,3% với `TenantRunner` 100%; nhóm `tenant` 191 test, `sec` 170, `redis` 51).

## P1-06.1 - Tenant cache trên Redis thật (cục bộ và CI xanh ở 965b359: 203 test, độ phủ `app/Shared` 98,4%, Redis chạy thật không skip)

Quyết định: dùng **Predis v3.7.0** (MIT, thuần PHP, không cần DLL; `composer audit` sạch; chỉ thêm đúng một gói vào `composer.lock`). Production có thể chuyển `phpredis` bằng `REDIS_CLIENT`. Không ghi mật khẩu Redis vào file nào; `REDIS_PASSWORD` đặt trong `backend/.env`.

| Yêu cầu | Kết quả | Test |
| :--- | :--- | :--- |
| Chạy trên Redis thật, không lùi về `array`/`file` | Đạt: kiểm client là `predis`, store là `RedisStore`, `PING`, và đọc lại khóa thô trong Redis; mỗi test dùng tiền tố ngẫu nhiên nên không cần `FLUSHDB`. Thiếu Redis thì skip ở máy dev, **thất bại** ở CI (`NEXUS_REQUIRE_REDIS=1`) | `TenantCacheTest` |
| Khóa `t:{tenant}:v{n}:{key}` | Đạt | `TenantCacheTest` |
| Tenant A không đọc, ghi đè, xóa, flush được cache của B (và ngược lại) | Đạt; khóa mô phỏng khóa đầy đủ của tenant khác chỉ là khóa dài hơn trong namespace của chính mình | `TenantCacheTest` |
| Thiếu tenant context thì ném lỗi | Đạt cho cả 7 thao tác | `TenantCacheTest` |
| Tenant id không hợp lệ | Đạt: ném `InvalidArgumentException` (4 dạng) | `TenantCacheTest` |
| Khóa sai (rỗng, khoảng trắng, xuống dòng, glob, dấu `/`, quá dài) | Đạt | `TenantCacheTest` |
| Mọi mục có TTL; không có API ghi vĩnh viễn | Đạt: TTL > 0 đọc từ Redis; 0 và số âm bị từ chối; test kiến trúc cấm `forever` | `TenantCacheTest`, `CacheRulesTest` |
| Xóa theo phiên bản, không dùng `KEYS`/`SCAN`/`FLUSHDB`/`FLUSHALL` | Đạt: ghi lại mọi lệnh Redis gửi đi (bật event của kết nối) và kiểm không có lệnh cấm; bản cũ bị bỏ lại tới hết TTL; khóa phiên bản không hết hạn | `TenantCacheTest` |
| Cache dùng chung có API riêng, không lẫn với tenant | Đạt: `GlobalCache` (khóa `g:`), không cần context, tenant không đọc/ghi đè/flush được | `TenantCacheTest` |
| Module không đi vòng qua `Cache::`, `cache()`, `Redis::`, `FLUSHDB`, `KEYS`, `Cache::flush` | Đạt: 3 test kiến trúc đọc mã nguồn (bỏ qua comment) | `CacheRulesTest` |
| Kiểm tra qua context thật (`TenantContext::run`), không rò sang context sau | Đạt | `TenantCacheTest` |

Tổng cục bộ: `composer lint` sạch; `pest` **203 test, 714 assertion đạt** (trước đó 170); `composer audit --locked` sạch.

### Làm hỏng có chủ đích (9 phép, đều bị bắt, file khôi phục)

Khóa không chứa tenant (7 test đỏ), `flush()` xóa cả store (4 test, gồm test kiến trúc), bỏ kiểm tra khóa (7), bỏ kiểm tra UUID (4), bỏ phiên bản (2), `GlobalCache` không có tiền tố `g:` (2), cho TTL 0 (2), bỏ kiểm tra context (8), một file module dùng `Cache::flush()` (2 test kiến trúc).

### Lỗi và bài học

1. Test "không gửi lệnh cấm" lúc đầu **đạt giả**: danh sách lệnh rỗng vì sự kiện lệnh của Redis mặc định tắt và chỉ áp dụng cho kết nối tạo sau khi bật. Nhờ có kiểm `not->toBeEmpty()` mà lộ ra; fixture giờ bật sự kiện và dựng lại kết nối.
2. Test kiến trúc cấm `FLUSHDB`/`KEYS` ban đầu báo nhầm vào chính comment của `TenantCache`; đổi sang đọc mã sau khi bỏ comment.

### Thay đổi hạ tầng

- `.github/workflows/ci.yml`: thêm service `redis:8` (cùng image với `docker-compose.yml`) và biến `NEXUS_REQUIRE_REDIS`, `REDIS_HOST`, `REDIS_PORT`. **Cần user xem diff trước khi push.**
- `backend/.env.example`: `CACHE_STORE=redis` (file `backend/.env` cục bộ giữ `file`, tự đổi nếu muốn). `phpunit.xml` cố định `REDIS_CLIENT=predis`, `CACHE_STORE=array` cho các test khác.

### Điều chưa kiểm chứng

- Một lần đọc khóa phiên bản trước mỗi thao tác (thêm 1 vòng Redis cho mỗi lệnh); chưa đo, xem xét ở Gate P1-16 nếu cần.
- Tenant nào có dữ liệu cache lớn thì bản cũ vẫn chiếm bộ nhớ tới hết TTL (đánh đổi đã chọn so với quét khóa).

## P1-06.2 - Tenant storage (cục bộ và CI xanh ở fe0b4de: 246 test, độ phủ `app/Shared` 97,3%, hai test symlink chạy bằng symlink thật của Linux)

Test ở `tests/Feature/Storage/TenantStorageTest.php` (42 test, nhóm `tenant`/`sec`) chạy trên một ổ local đặt trong thư mục tạm riêng của từng test, tự dọn sau test (đã kiểm không để sót thư mục hay link).

| Yêu cầu | Kết quả |
| :--- | :--- |
| File nằm ở `tenants/{tenant}/...` | Đạt (đọc lại trực tiếp trên ổ đĩa) |
| Tenant A không đọc, ghi đè, liệt kê, xóa được file của B | Đạt; tên thư mục của tenant khác chỉ là một thư mục bình thường trong vùng của chính mình |
| Thiếu tenant context thì ném lỗi; tenant id không phải UUID thì ném lỗi | Đạt cho cả 8 thao tác, 4 dạng tenant id xấu |
| Đường dẫn vượt thư mục | Đạt: 22 dạng (`..`, `a/../../b`, tuyệt đối, `//`, dấu `\`, `C:/`, NUL, `%2e%2e`, `%2f`, `~`, glob, khoảng trắng, xuống dòng, dấu chấm Unicode, quá dài, đoạn quá dài...) bị từ chối ở cả 5 thao tác và **không ghi gì lên ổ đĩa** (so cây thư mục trước và sau) |
| Symlink | Đạt: link trong thư mục tenant A trỏ sang thư mục tenant B, hoặc ra ngoài cả ổ đĩa, đều bị từ chối cho đọc, ghi (kể cả vào thư mục chưa tồn tại bên dưới link), xóa, liệt kê; file của B không bị ghi |
| Phân biệt private, dùng chung, tạm | Đạt: `TenantStorage` (private), `GlobalStorage` (`shared/`, không cần context, tenant không đọc/ghi đè được), thư mục tạm `_tmp` có tên riêng, không đụng được bằng phương thức thường, `purgeTemporary` chỉ xóa file đủ cũ của đúng tenant hiện tại |
| Code không đi vòng qua helper | Đạt: test kiến trúc cấm `Storage::`, `File::`, `storage_path()`, `file_put_contents`, `fopen`, `unlink`... ngoài `Shared/Infrastructure/Storage` |
| Không rò sang context sau | Đạt |

Tổng cục bộ: `composer lint` sạch; `pest` **246 test, 904 assertion đạt, 0 bỏ qua** (trước đó 203); `composer audit` sạch.

### Làm hỏng có chủ đích (11 phép, đều bị bắt, file khôi phục)

Vùng không chứa tenant id (6 lỗi), bỏ kiểm tra symlink (2), cho phép `..` (6), cho phép mọi ký tự trong đoạn (15), `_tmp` không được giữ riêng (1), `purgeTemporary` xóa hết (1), bỏ kiểm tra context (9), `GlobalStorage` không có `shared/` (1), bỏ kiểm tra UUID (4), bỏ giới hạn độ dài (1, sau khi sửa test), module ghi file trực tiếp (1 test kiến trúc).

### Lỗi và bài học

1. **Test giới hạn độ dài đạt giả**: chuỗi thử `str_repeat('a/', 300)` kết thúc bằng `/` nên bị loại vì đoạn rỗng chứ không phải vì quá dài; tắt giới hạn mà không test nào đỏ. Đã đổi sang chuỗi dài hợp lệ từng đoạn và thử lại.
2. Script làm hỏng của mình chỉ đọc `failures` mà bỏ sót `errors` của Pest nên tưởng một phép làm hỏng không bị bắt; kiểm lại thì bị bắt (6 lỗi). Từ nay đọc cả hai.
3. Trên Windows không có đặc quyền tạo symlink, hai test link ban đầu bị bỏ qua nên **chưa kiểm chứng gì** về link. Đã thêm đường lui dùng *junction* (`mklink /J`, cũng là link ở mức hệ thống tệp, `realpath` phân giải như nhau) để test chạy thật ở máy dev; trên CI Linux dùng symlink thật và test **thất bại** nếu không tạo được link (`CI` đặt).
4. Test dọn dẹp ban đầu bỏ sót junction (PHP `is_link`/`is_dir` không nhận ra), để lại thư mục tạm; đã đổi cách nhận diện link bằng `realpath` và xóa link bằng `rmdir`.
5. `delete()` của Flysystem trả `true` kể cả khi file không tồn tại; test đã sửa thành kiểm tra file của tenant khác còn nguyên.

### Điều chưa kiểm chứng

- Link thật (symlink) chỉ được thử ở CI Linux (đã xanh); ở máy dev chỉ là junction.
- Ổ không phải local (S3...) chưa thử: bỏ qua kiểm tra link vì không có thư mục thật; kiểm tra đường dẫn vẫn áp dụng. Kiểm tra MIME/nội dung và signed URL để P3-08.
- Chưa hạn chế dung lượng/số file mỗi tenant (thuộc giới hạn gói, Phase 5).

## P1-06.3 - Tenant queue và vòng đời worker (cục bộ và CI xanh ở 5801eab: 270 test, độ phủ `app/Shared` 96,7%, test `queue:work` tiến trình riêng chạy đạt trên Linux)

Thiết kế: tenant **không** do job mang mà do hook của hàng đợi ghi vào payload lúc dispatch (`tenant_id` ở ngoài và trong `data`, vì hook `failed()` chỉ nhận `data`). Worker dùng `TenantAwareCallQueuedHandler` (thay `CallQueuedHandler` của Laravel trong container) để khôi phục tenant bằng `TenantContext::run` (một transaction) cho cả lúc chạy job lẫn `failed()`, rồi dọn.

Test ở `tests/Feature/Queue/TenantQueueTest.php` (21 test) chạy trên Redis thật, bằng chính đối tượng `Worker` của Laravel (dùng lại cho nhiều job như `queue:work`) và có một test chạy **tiến trình `php artisan queue:work` riêng**.

| Yêu cầu | Kết quả |
| :--- | :--- |
| Job dispatch trong context tự mang `tenant_id` | Đạt: có ở payload và trong `data` |
| Job tenant không có context thì không dispatch được | Đạt: ném lỗi, hàng đợi rỗng; job nền tảng (`PlatformJob`) dispatch không cần context và không có `tenant_id` |
| Job không tự ghi đè tenant | Đạt: job mang thuộc tính `tenant_id` của tenant khác vẫn chạy ở tenant lúc dispatch |
| Một worker chạy liên tiếp job của A, B, job nền tảng, A | Đạt: mỗi job thấy đúng tenant ở container **và** ở phiên CSDL; job nền tảng chen giữa không thừa hưởng tenant; sau cùng context rỗng, `transactionLevel = 0` |
| Context dọn khi job ném lỗi | Đạt; job kế tiếp của tenant khác nhận đúng tenant |
| Retry giữ tenant; `failed()` chạy đúng tenant; thất bại sau lần thử cuối | Đạt: 3 lần `handle` rồi `failed`, tất cả ở tenant A, và job được ghi vào nơi lưu job thất bại |
| `queue:retry` giữ nguyên `tenant_id` | Đạt |
| Payload thiếu tenant ở job tenant | Đạt: thất bại ngay, không chạy, không retry; job kế tiếp vẫn bình thường |
| Payload có tenant sai định dạng (`../other`, `*`, số, rỗng) | Đạt: không chạy |
| Job nền tảng không được khởi động trong context của người khác; sync queue từ chối đổi tenant lồng nhau | Đạt (`LogicException`); cùng tenant thì chạy được |
| `after_commit` | Đạt: cấu hình bật; job chỉ vào Redis sau khi transaction ngoài cùng commit (kể cả khi dispatch trong transaction lồng/savepoint); transaction rollback thì không bao giờ vào Redis |
| Tiến trình `queue:work` thật | Đạt: hai job của hai tenant chạy trong **cùng một tiến trình khác tiến trình test**, mỗi job thấy đúng tenant ở container và phiên CSDL |
| Mọi class queued phải chọn `TenantScopedJob` hoặc `PlatformJob`; không đẩy vào hàng đợi đi vòng qua hook | Đạt: 3 test kiến trúc (`QueueRulesTest`) |

Tổng cục bộ: `composer lint` sạch; `pest` **270 test, 1056 assertion đạt, 0 bỏ qua** (trước đó 246); `composer audit` sạch; không để sót file tạm.

### Làm hỏng có chủ đích (12 phép; 11 bị bắt, 1 tương đương; file khôi phục)

Không ghi tenant lúc dispatch (2 test), không ghi `data.tenant_id` (9), cho dispatch không context (1), không gắn handler (13), `call()` bỏ qua tenant (7), `failed()` bỏ qua tenant (1), job thiếu tenant vẫn chạy (1), bỏ kiểm tra context kế thừa (1), tắt `after_commit` (3), class queued không có marker (1 test kiến trúc), module đẩy thẳng vào hàng đợi (1 test kiến trúc). Hai phép làm hỏng chính (không gắn handler, `call()` bỏ qua tenant) cũng bị test tiến trình `queue:work` thật bắt. **Biến thể tương đương:** bỏ kiểm tra UUID của payload trong handler không làm test nào đỏ vì `TenantContext::run` vẫn từ chối id sai (hai lớp chồng nhau là chủ ý).

### Lỗi và bài học

1. **Hook bị Laravel xóa sau mỗi test**: `TestCase` gọi `Queue::createPayloadUsing(null)` khi dọn nên cờ "chỉ đăng ký một lần" khiến chỉ test đầu tiên có hook (10/20 đạt giả). Đăng ký ở mỗi lần `boot`.
2. **Hook thấy đối tượng job, không phải tên lớp**: lúc chạy hook, `data.commandName` còn là object (được serialize sau), nên kiểm tra `is_string` bỏ qua mọi job tenant và cho dispatch không context. Test "không dispatch được khi thiếu context" bắt được; đã xử lý cả object lẫn chuỗi.
3. **`PendingDispatch` chỉ gửi khi bị giải phóng**: test dùng arrow function nên đối tượng thoát khỏi closure và việc dispatch (kèm lỗi) xảy ra sau `toThrow`. Đổi sang closure dạng khối để câu lệnh kết thúc bên trong.
4. **`Worker` không tự ghi job thất bại**: chỉ lệnh `queue:work` lắng nghe `JobFailed` rồi ghi vào nơi lưu job thất bại; test gọi trực tiếp `Worker` nên thêm đúng bộ lắng nghe đó. Việc này cũng cho thấy cần chốt nơi lưu job thất bại trước khi bật queue Redis ngoài test (xem mục dưới).
5. **Test để sót 90 file `nexus-failed-*.log` trong thư mục tạm** vì quên dọn; đã xóa và thêm bước dọn trong `afterEach`.

### Việc chưa chốt, cần user quyết

- **Nơi lưu job thất bại.** Mặc định Laravel dùng bảng `failed_jobs` (chưa có trong schema), payload chứa dữ liệu nhiều tenant. Hai hướng: (a) bảng nền tảng không RLS, chỉ role admin (`nexus_rls_bypass`) đọc/ghi, `queue.failed.database = pgsql_admin`; (b) thêm cột `tenant_id` + RLS + provider tùy chỉnh. Vì chưa chốt, `.env.example` vẫn để `QUEUE_CONNECTION=sync` và test dùng nơi lưu dạng file. Đã ghi ở `docs/plan/backlog.md`.

### Điều chưa kiểm chứng

- `queue:work` thật chỉ được thử bằng lệnh `--stop-when-empty` (không thử chế độ chạy lâu dài với `--max-jobs` hay tín hiệu dừng).
- Job có `ShouldBeUnique`, batch, chain, `SerializesModels` với model có tenant chưa thử.
- Job bị kill giữa chừng do timeout: transaction của PostgreSQL tự rollback khi kết nối đóng; chưa thử.

## P1-06.4 - Chạy việc cho từng tenant: `TenantRunner` (cục bộ và CI xanh ở be22dbb)

Thiết kế: `Shared\Contracts\TenantLister` (module Tenant cài đặt, chỉ liệt kê tenant `ACTIVE`, đọc lười theo từng đoạn 100) cho `Shared\MultiTenancy\TenantRunner`; callback nhận `string $tenantId`, không biết model `Tenant`. Lệnh console dùng trait `RunsForEachTenant` (tùy chọn `--tenant=*` và `--fail-fast`).

Chính sách lỗi: **mặc định chạy tiếp các tenant còn lại**, gom lỗi, kết thúc bằng mã thoát khác 0; `--fail-fast` dừng ở lỗi đầu tiên và liệt kê các tenant chưa tới là "skipped". Mỗi tenant chạy trong một `TenantContext::run` riêng nên việc ghi dữ liệu của tenant lỗi được rollback.

Test ở `tests/Tenancy/TenantRunnerTest.php` (14 test) trên schema thật, qua lệnh Artisan thật và có một ca qua PgBouncer.

| Yêu cầu | Kết quả |
| :--- | :--- |
| Mỗi tenant có context độc lập; chỉ tenant `ACTIVE` | Đạt: 3 tenant active được thăm đúng một lần, mỗi lần thấy đúng tenant ở container **và** ở phiên CSDL; `SUSPENDED`/`PENDING`/`EXPIRED` không được thăm; sau cùng context rỗng, `transactionLevel = 0` |
| Một tenant lỗi không làm rò context sang tenant kế tiếp, không bỏ dở lịch | Đạt: tenant sau tenant lỗi vẫn chạy trong context của chính nó; dữ liệu tenant lỗi được rollback; mã thoát 1 và đầu ra nêu tenant lỗi |
| Chính sách fail-fast | Đạt: dừng ở lỗi đầu, "0 succeeded, 1 failed, 2 skipped (stopped at the first failure)", không ghi gì |
| Không chạy lồng trong context của tenant khác | Đạt: từ chối, không chạy gì |
| `--tenant`: chỉ chạy các tenant được nêu | Đạt: theo thứ tự nêu, bỏ trùng và chuẩn hóa chữ hoa; tenant được nêu mà không active (hoặc không tồn tại) bị ghi là lỗi nhưng các tenant khác vẫn chạy; giá trị sai định dạng bị từ chối **trước khi chạy bất cứ gì** |
| Tenant bị khóa sau khi danh sách đã đọc | Đạt: được bỏ qua (kiểm tra lại từng tenant ngay trước khi chạy) |
| Log xác định tenant đang xử lý | Đạt: mỗi dòng log trong lúc chạy có `tenant_id` đúng; báo cáo lỗi được ghi trong context của tenant lỗi nên nêu đúng tenant; sau khi chạy không còn `tenant_id`, giá trị chung có sẵn (request id) vẫn còn, kể cả với kênh log tạo sau đó |
| Số lượng lớn | Đạt: 120 tenant, mỗi tenant một lần, đúng thứ tự, đọc lười |
| Qua PgBouncer | Đạt: 6 tenant, một tenant lỗi ở giữa, mỗi lần thấy đúng tenant, phiên sạch sau cùng |
| Không đường nào khác duyệt danh sách tenant | Đạt: test kiến trúc `TenantIterationRulesTest` |

Tổng cục bộ: `composer lint` sạch; `pest` **285 test, 1155 assertion đạt, 0 bỏ qua** (trước đó 270); `composer audit` sạch; không để sót file tạm.

### Làm hỏng có chủ đích (12 phép; 12 bị bắt sau khi bổ sung 1 test)

Callback chạy ngoài context (6 test), lỗi đầu luôn dừng (3), bỏ fail-fast (1), bỏ từ chối chạy lồng (1), bỏ kiểm tra lại tenant active (2), không đưa tenant vào log (1), không khôi phục context log chung (ban đầu **không** bắt được; xem dưới), bỏ kiểm tra UUID của `--tenant` (3 lỗi), lister liệt kê mọi trạng thái (1), mã thoát luôn thành công (4), không báo cáo lỗi trong context tenant (1), một module tự duyệt tenant (1 test kiến trúc).

### Lỗi và bài học

1. **Phép làm hỏng "không khôi phục context log chung" lúc đầu không bị bắt**: các kênh log đã tạo giữ bản sao riêng của context nên `request_id` còn đó dù mình không khôi phục; phần khôi phục chỉ có tác dụng với kênh tạo sau. Đã thêm kiểm tra bằng một kênh log mới sau khi chạy.
2. Hằng số khai báo trong trait không truy cập được qua tên trait (PHP); chuyển chuỗi tùy chọn sang lớp `ForEachTenantOptions`.
3. Hai lỗi trong test của mình: `Artisan::output()` chỉ đọc được một lần (lần gọi thứ hai trả chuỗi rỗng), và thứ tự chạy của `--tenant` là thứ tự được nêu chứ không phải thứ tự sắp xếp.
4. Báo cáo lỗi lúc đầu bị ghi hai lần (một lần trong context tenant, một lần ở vòng ngoài); đã bỏ lần thứ hai.
5. Test kiến trúc ban đầu báo nhầm vào chính provider đăng ký contract `TenantLister`; đã thêm provider vào danh sách cho phép, có ghi chú.

### Điều chưa kiểm chứng

- Chưa có tác vụ lập lịch thật dùng trait (mới có lệnh thử nghiệm); `Schedule` của Laravel gọi lệnh bằng tên như bình thường, chưa thử bằng `schedule:run`.
- Chưa có giới hạn thời gian cho mỗi tenant (một tenant chạy quá lâu giữ cả lịch); cân nhắc khi có tác vụ thật đầu tiên.
- Chưa chạy song song giữa các tenant (chạy tuần tự có chủ đích).
