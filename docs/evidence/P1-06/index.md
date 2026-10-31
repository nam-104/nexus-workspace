# Bằng chứng P1-06 - Cache, queue, storage theo tenant

Trạng thái: **đang làm**. Đã xong: 06.1 (cache + Redis, CI xanh). Xong cục bộ, chờ CI: 06.2 (storage). Chưa làm: 06.3 queue, 06.4 scheduler/command.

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

## P1-06.2 - Tenant storage (cục bộ; chờ CI)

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

- CI chưa chạy; link thật (symlink) chỉ được thử ở CI Linux, ở máy dev chỉ là junction.
- Ổ không phải local (S3...) chưa thử: bỏ qua kiểm tra link vì không có thư mục thật; kiểm tra đường dẫn vẫn áp dụng. Kiểm tra MIME/nội dung và signed URL để P3-08.
- Chưa hạn chế dung lượng/số file mỗi tenant (thuộc giới hạn gói, Phase 5).
