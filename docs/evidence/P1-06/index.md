# Bằng chứng P1-06 - Cache, queue, storage theo tenant

Trạng thái: **đang làm**. Đã xong cục bộ: 06.1 (cache + Redis). Chưa làm: 06.2 storage, 06.3 queue, 06.4 scheduler/command.

## P1-06.1 - Tenant cache trên Redis thật (cục bộ, Redis 8 qua Predis; chờ CI)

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

- CI chưa chạy (service Redis mới, test Redis ở CI).
- Một lần đọc khóa phiên bản trước mỗi thao tác (thêm 1 vòng Redis cho mỗi lệnh); chưa đo, xem xét ở Gate P1-16 nếu cần.
- Tenant nào có dữ liệu cache lớn thì bản cũ vẫn chiếm bộ nhớ tới hết TTL (đánh đổi đã chọn so với quét khóa).
