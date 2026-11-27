# Kế hoạch: tìm kiếm và lọc vai trò của `GET /members` bằng một câu SQL

Task riêng, làm sau khi Gate P1-16 đóng (user chốt 27/11/2026). Nguồn: mục backlog "`GET /members` thu hẹp bằng danh sách id" và mục 16.4-B của [bằng chứng P1-16](../evidence/P1-16/index.md).

## Vấn đề

`MemberQuery` lấy toàn bộ id thành viên về PHP (`pluck('user_id')`), gửi sang Identity (`MemberProfiles::matching`, chia khúc 1.000) và nhận lại id khớp để nhét vào `whereIn`; lọc vai trò cũng vậy (`MemberRoles::holders`). Với 5.000 thành viên: tìm kiếm khoảng 453 ms, lọc vai trò 100 ms, cả hai 633 ms, trong khi CSDL chạy xong trong khoảng 0,5 ms. Chi phí nằm ở việc chuyển danh sách id qua lại giữa Tenant, Identity và Authorization. Chỉ `MemberQuery` dùng hai hàm này.

## Hướng đã chốt: hợp đồng áp điều kiện lên truy vấn của người gọi (phương án A)

Không bảng phụ, không migration cho phần chính, dữ liệu đọc trực tiếp nên luôn tươi, ranh giới Deptrac giữ nguyên (chỉ đi qua `Shared\Contracts`), cô lập tenant do truy vấn gốc `TenantUser::query()` (RLS `FORCE`) đảm nhiệm: điều kiện thêm chỉ lọc bớt, không bao giờ trả dòng.

Đã so và loại: bảng chiếu `member_directory` (bảo trì cao, trễ hoặc lệch nếu một nơi ghi quên phát sự kiện, thêm bề mặt RLS), view nối ba bảng (hỏng ranh giới ở tầng SQL, view bỏ qua RLS nếu quên `security_invoker`). Phương án bảng chiếu chỉ đáng xét lại khi một workspace lên hàng chục nghìn thành viên hoặc cần tìm kiếm toàn văn.

## Cách làm

1. **Hợp đồng:** hai hàm mới nhận `Illuminate\Database\Query\Builder` (truyền `$query->getQuery()`, tránh vướng generic của `Eloquent\Builder<TenantUser>` ở PHPStan) và tên cột có kèm bảng do người gọi truyền vào, không hardcode tên bảng của module khác: `MemberProfiles::narrowToMatching($query, $userIdColumn, $text)` và `MemberRoles::narrowToHolders($query, $tenantIdColumn, $userIdColumn, $roleId)`. Điều kiện nối dùng `whereColumn`, không ghép chuỗi tên cột.
2. **Cài đặt:** mỗi module thêm `whereExists` tương quan bằng bảng của mình:
   - Identity: `exists (select 1 from users u where u.id = tenant_users.user_id and (u.full_name ilike ? or u.email ilike ?))`, giữ nguyên cách thoát `%`, `_`, `\` của LIKE.
   - Authorization: `exists (select 1 from user_roles ur where ur.tenant_id = tenant_users.tenant_id and ur.user_id = tenant_users.user_id and ur.role_id = ?)`, để dùng khoá chính ghép và chỉ mục `(tenant_id, role_id)`.
   - Subquery dựng trên `Query\Builder` nên global scope `BelongsToTenant` không tự gắn; cô lập tenant dựa vào RLS `FORCE` của `user_roles` và điều kiện `ur.tenant_id = tenant_users.tenant_id`. Ghi chú này đặt trong comment của `EloquentMemberRoles::narrowToHolders`.
   - Dùng `EXISTS` thay vì `IN (subquery)` để trình lập kế hoạch duyệt từ `tenant_users` (đã thu hẹp theo workspace) rồi dò khoá chính sang `users`.
3. **`MemberQuery`:** bỏ phần lấy toàn bộ id và hai lời gọi cũ; sau khi chuyển xong thì bỏ `matching` và `holders` khỏi hợp đồng.
4. **Chỉ mục trigram cho `users` (khuyến nghị, xem số đo):** migration của Identity tạo `pg_trgm` (extension "trusted", chủ CSDL tạo được) và hai chỉ mục GIN `users(full_name gin_trgm_ops)`, `users(email gin_trgm_ops)`; `down()` chỉ `DROP INDEX IF EXISTS` hai chỉ mục, không `DROP EXTENSION` (DBA có thể đã cài sẵn, module khác có thể dùng chung); cập nhật `schema_core_identity.sql`, chạy được trên máy sạch và CI (ảnh `postgres:18` có sẵn `pg_trgm`). Phải kiểm quyền tạo extension ở môi trường triển khai thật (Phase 7); nếu không tạo được thì tìm kiếm theo một phần e-mail chạy chậm khi nền tảng có hàng trăm nghìn người dùng.
5. **Test:** giữ nguyên `MemberListTest`; thêm ca người ở workspace khác không bao giờ xuất hiện dù trùng tên và e-mail; ký tự đặc biệt của LIKE; chuỗi tìm 1 đến 2 ký tự (trigram không được dùng, kết quả vẫn đúng); `ILIKE` dùng được chỉ mục khi chạy bằng `nexus_app`; số truy vấn mỗi trang không phụ thuộc số thành viên; `composer test:arch` và Deptrac xanh. Làm hỏng có chủ đích: bỏ điều kiện thì test phải đỏ; thêm ca hợp đồng của `/members` so trường từng dòng (mục backlog liên quan).
6. **Đo sau:** `docs/evidence/P1-16/perf-measure.php` trên `nexus_perf` (có 500.000 người dùng không thuộc workspace nào); mục tiêu tìm kiếm, lọc vai trò và cả hai dưới 30 ms ở 5.000 thành viên.

## Số đo đã có (27/11/2026, `nexus_perf` với 507.970 người dùng, chạy bằng nexus_app có ngữ cảnh workspace, trung vị 5 lần)

| Câu SQL một lần (`EXISTS`) | Không có chỉ mục trigram | Có chỉ mục trigram |
| :--- | :--- | :--- |
| Tìm "Member 123", trang đầu | 5,7 ms | 5,7 ms |
| Tìm "Member 4999" (hiếm) | 7,9 ms | 6,7 ms |
| Tìm "member" (phổ biến) | 4,2 ms | 4,2 ms |
| **Tìm một phần e-mail (`m49.perf`)** | **222 ms** | **1,8 ms** |
| Lọc vai trò (500 người) | 2,0 ms | |
| Lọc vai trò kèm tìm kiếm | 3,9 ms | |
| Đếm tổng khi tìm kiếm | 4,1 ms | |

- So với cách hiện tại (453 ms, 100 ms, 633 ms ở 5.000 thành viên), một câu SQL nhanh hơn một hai bậc.
- **Điểm yếu thật:** khi chuỗi tìm ít khớp (một phần e-mail), trình lập kế hoạch chọn quét tuần tự cả `users` (222 ms với 508.000 người dùng). Chỉ mục trigram đưa về 1,8 ms. Vì vậy bước 4 nên đi cùng.
- **Lưu ý khi đọc số:** ngay sau khi chèn 500.000 dòng, lần đo đầu cho 79 ms cho truy vấn tìm kiếm thường; sau khi autovacuum chạy (đặt bit nhìn thấy) còn 5,7 ms. Khi đo lại ở bước 6, chạy `VACUUM ANALYZE users` trước.
- Dữ liệu đo nằm ở `nexus_perf` (thêm người dùng `bulk<n>@bulk.example.test`), không đụng CSDL dev `nexus`; kịch bản đo ở thư mục tạm của phiên làm việc, sẽ đưa vào `docs/evidence` khi làm task.

## Việc cần xác nhận ở Phase 7

- Môi trường triển khai thật cho phép `CREATE EXTENSION pg_trgm` (extension trusted từ PostgreSQL 13) hoặc DBA đã cài sẵn ở bước provision.

## Kết quả đo sau khi làm (27/11/2026, `nexus_perf` 507.970 người dùng, `VACUUM ANALYZE users` xong, `MemberQuery::page` trung vị 7 lần, một workspace 5.000 thành viên)

| Trường hợp | Thời gian |
| :--- | :--- |
| Trang mặc định | 6,9 ms |
| Tìm "Member 123" | 15,6 ms |
| Tìm "member" (khớp 5.000 người) | 12,7 ms |
| Lọc vai trò (500 người) | 8,6 ms |
| Lọc vai trò kèm tìm kiếm | 13,4 ms (18,8 ms với `per_page=100`) |
| **Tìm một phần e-mail hiếm (`m49.perf`)** | **233 ms** |

- Câu lấy trang dùng đúng chỉ mục trigram (2,2 ms). Câu **đếm tổng** (`count(*)`) thì trình lập kế hoạch chọn merge join, quét `users_pkey` có lọc qua gần hết 508.000 dòng (225 ms) vì ước lượng sai số dòng khớp (101 thay vì 1). Dạng `IN (subquery)` bị y như vậy.
- Thử rào cản `OFFSET 0` trong truy vấn con: ca hiếm còn 1,2 ms nhưng ca phổ biến ("member") tăng từ 2,3 lên 115 ms. Không dạng nào thắng mọi ca, nên giữ `EXISTS` thuần.
- So với trước (453 ms tìm kiếm, 100 ms lọc vai trò ở 5.000 thành viên): ca thường nhanh hơn một hai bậc; ca xấu nhất (chuỗi hiếm hoặc dưới 3 ký tự, chỉ khi nền tảng có hàng trăm nghìn tài khoản) còn khoảng 200-230 ms. Mục tiêu dưới 30 ms đạt cho mọi ca trừ ca này.
- Việc còn lại nếu cần: ước lượng/ép kế hoạch cho truy vấn đếm khi chuỗi tìm hiếm; đo lại với dữ liệu thật ở Phase 7.
- **Đã kiểm chứng (27/11/2026, `nexus_perf`):** đặt `random_page_cost = 1.1` thì tìm một phần e-mail hiếm (`count(*)`) từ 224 ms xuống 1,1 ms; các ca khác giữ 2 đến 5 ms. Mặc định 4,0 (tối ưu cho đĩa quay) làm trình lập kế hoạch chọn merge join quét `users_pkey`. Ca chuỗi 1 đến 2 ký tự không khớp ai vẫn khoảng 200 ms ở mọi cấu hình.
- Docker dev: `docker-compose.yml` đặt `random_page_cost=1.1` cho PostgreSQL (SSD). **Phase 7:** đặt cùng giá trị ở CSDL thật (checklist triển khai) trước khi cho tìm kiếm chạy trên hàng trăm nghìn tài khoản.
