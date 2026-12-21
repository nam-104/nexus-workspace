# Nexus Workspace - Performance Guidelines

Tiêu chuẩn hiệu năng bắt buộc khi viết code. Đi cùng [security-policy.md](../security/security-policy.md), [tenant-isolation.md](../security/tenant-isolation.md) và [architecture-blueprint.md](architecture-blueprint.md).

**Nguyên tắc: Performance by Design.** Không tối ưu sớm một cách mù quáng, nhưng thiết kế để không tạo nút thắt khó sửa về sau. Mọi tối ưu dựa trên **số đo** (`EXPLAIN ANALYZE`, đếm query, k6), không theo cảm tính. PostgreSQL + Laravel + Redis đủ cho một SaaS khá lớn nếu thiết kế tốt; không dùng Elasticsearch, sharding hay microservices khi chưa có bằng chứng cần.

---

## 1. Cơ sở dữ liệu (đầu tư sớm nhất)

- Bảng tenant: **composite index bắt đầu bằng `tenant_id`**.
- **Mọi cột tham chiếu khoá ngoại phải có index** dẫn đầu bằng cột đó (PostgreSQL không tự tạo index cho phía tham chiếu), kể cả composite FK `(tenant_id, x_id)`. Có test truy vấn catalog để phát hiện FK thiếu index.
- Index cho cột dùng thường xuyên trong `WHERE`, `JOIN`, `ORDER BY`. Không index mọi cột (tốn dung lượng, chậm ghi).
- Chỉ chọn cột cần dùng; tránh N+1 bằng eager loading; mọi danh sách có phân trang.
- Kiểm tra truy vấn bằng `EXPLAIN ANALYZE` trên **dữ liệu đủ lớn**, không chỉ vài chục dòng ở máy dev.
- RLS thêm điều kiện `tenant_id` vào mọi truy vấn: index phải dẫn đầu bằng `tenant_id` để plan không tệ đi.

Ví dụ theo schema hiện tại (cột `status`, `email`):

```sql
CREATE INDEX idx_employees_tenant_status     ON employees (tenant_id, status);
CREATE INDEX idx_employees_tenant_department ON employees (tenant_id, department_id);
CREATE INDEX idx_employees_tenant_email      ON employees (tenant_id, email);
```

Tìm theo tên: dùng `pg_trgm` (index GIN) hoặc full-text của PostgreSQL trước khi nghĩ tới search engine riêng.

**Bộ dữ liệu lớn chuẩn** cho kiểm thử hiệu năng (seeder riêng, không chạy ở test thường): 100 tenant; một tenant lớn 10.000 nhân viên với cây phòng ban sâu 6 tầng; vài trăm nghìn task. Các Gate dùng bộ này cho `EXPLAIN` và k6. Lệnh: `php artisan perf:seed` (xem `docs/evidence/P1-16/index.md`, mục 16.4-A; chạy trên CSDL riêng `nexus_perf`). Từ P2-12 bộ này có thêm dữ liệu của Phase 2 (vị trí, team và thành viên team, lời mời đủ bốn trạng thái, lịch sử import, hai người xem nhân viên theo scope `TEAM` và `DEPARTMENT`): `perf:seed` ghi luôn, hoặc thêm vào CSDL đã có bằng `php artisan perf:seed-organization` (chạy lại được, không ghi thêm gì). Đo và tải: `docs/evidence/P2-12/` (`perf-measure.php`, `k6-prepare.php`, `k6-phase2.js`).

---

## 2. Redis: cache, queue, rate limit

| Vai trò | Dùng cho |
| :--- | :--- |
| Cache | Cấu hình tenant; quyền và role đã tính; danh mục ít đổi (phòng ban, vị trí); số liệu dashboard; feature entitlements |
| Queue | Mail lời mời, thông báo, import/export, xử lý file, báo cáo, webhook |
| Rate limiting | Đăng nhập, quên mật khẩu, API, lời mời |

Quy tắc cache:
- Key luôn có tenant: `t:{tenant_id}:employees:list`; thêm các yếu tố làm đổi kết quả (user, bộ lọc, **số phiên bản quyền** cho cache liên quan quyền).
- Cache quyền phải vô hiệu khi đổi role/permission (tăng số phiên bản). **Không cache membership** dài hạn (xem tenant-isolation).
- Không cache dữ liệu nhạy cảm chỉ để nhanh hơn; nếu bắt buộc, phải tôn trọng phân quyền, có TTL ngắn và xoá đúng lúc.
- Cache có test vô hiệu và test không lẫn tenant.

---

## 3. Queue và xử lý bất đồng bộ

Không bắt người dùng chờ việc không cần kết quả ngay. Ví dụ import 10.000 nhân viên:

```text
Upload file → kiểm tra file → tạo Import Job → trả Job ID
   → Worker: kiểm tra từng dòng, xử lý theo lô (chunk), lưu, sinh báo cáo lỗi
   → thông báo cho người dùng
```

Bắt buộc có: retry với exponential backoff; **idempotency** cho tác vụ chạy lại; timeout hợp lý; failed jobs và retry thủ công; xử lý theo lô cho dữ liệu lớn; giám sát backlog.

Worker dùng lại process giữa nhiều job, nên sau **mỗi job** phải reset tenant context, user context và mọi trạng thái theo request; job thiếu `tenant_id` phải fail (xem tenant-isolation mục 6). Không giữ I/O ngoài trong transaction của request: đẩy qua queue.

---

## 4. Hiệu năng API

Định dạng danh sách thống nhất:

```json
{ "data": [], "meta": { "current_page": 1, "per_page": 20, "total": 150 } }
```

- `per_page` mặc định 20, **tối đa 100** (vượt thì cắt về 100).
- Lọc và sắp xếp qua **whitelist** theo từng tài nguyên; client không được truyền tên cột tuỳ ý (vi phạm trả 422).
- Chỉ trả trường cần thiết qua API Resource; không trả password hash, token, secret, trường nội bộ.
- Dữ liệu lớn ưu tiên cursor pagination khi phù hợp (danh sách tăng liên tục: activity, thông báo, audit).
- Truy vấn danh sách đếm bằng `COUNT()` tốn kém trên bảng lớn: dùng `simplePaginate`/cursor khi không cần tổng.

`IdentifyTenant` bọc cả request trong transaction (cần cho RLS). Hệ quả: giữ request ngắn; việc dài chạy bằng queue, vì connection bị giữ suốt request khi dùng PgBouncer chế độ transaction.

---

## 5. Mục tiêu đo lường (tham khảo, chưa cam kết)

Các mức dưới đây là **mục tiêu khởi điểm**; chỉ trở thành ngưỡng chính thức sau khi benchmark trên staging với tải đã xác định (đường cơ sở đo ở P1-16, ngưỡng chốt ở P7-07).

| Chỉ số | Mục tiêu tham khảo |
| :--- | :--- |
| API đọc P95 | Dưới 300 ms |
| API ghi P95 | Dưới 500 ms |
| Tỉ lệ lỗi | Dưới 1% |
| N+1 query | Không có ở các luồng chính (test đếm query) |
| Truy cập chéo tenant | 100% bị chặn (route sweep) |
| Sao lưu | Khôi phục được, thử định kỳ |
| Queue | Có giám sát backlog và retry |

---

## 6. Khi nào mở rộng

| Thành phần | Giai đoạn đầu | Khi tăng tải (chỉ khi có số đo) |
| :--- | :--- | :--- |
| CSDL | PostgreSQL | Read replica, partition |
| Cache | Redis | Tách workload cache |
| Queue | Redis Queue | Worker chuyên biệt, autoscale |
| Tìm kiếm | PostgreSQL (`pg_trgm`, FTS) | OpenSearch/Elasticsearch nếu thật sự cần |
| Lưu trữ | S3-compatible | CDN |
| Backend | Laravel Monolith | Tách service khi có lý do rõ ràng |

---

## 7. Vị trí code

Cấu trúc đầy đủ và quy tắc của `Shared/` ở [shared-foundation.md](shared-foundation.md). Các phần liên quan hiệu năng, tạo khi cần (không tạo thư mục rỗng):

| Thư mục | Nội dung | Khi nào |
| :--- | :--- | :--- |
| `Infrastructure/Cache/` | Khoá cache theo tenant, vô hiệu cache quyền | P1-06 |
| `Database/Query/` | Phân trang, whitelist lọc/sắp xếp | Quy ước ở P1-01; mã helper viết ở P1-10 (endpoint danh sách đầu tiên) |
| `Observability/` | Ngữ cảnh log (`tenant_id`, `request_id`), số đo | P1-05 (log), P7-03 (số đo) |
| `Security/Encryption/` | Cast mã hoá, blind index, phiên bản khoá | P2-03 |

`TenantContext` và cách ly nằm ở `Shared/MultiTenancy`; `DataScopeEvaluator` do module Authorization sở hữu, các module khác dùng qua `Shared\Contracts`.
