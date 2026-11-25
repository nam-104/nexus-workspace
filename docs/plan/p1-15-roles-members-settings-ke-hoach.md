# Kế hoạch P1-15 · Màn hình vai trò, thành viên, cài đặt, token, trang lỗi

Trạng thái: **đang làm** (15.1 xong, push 3d68252; 15.2 xong local, chưa commit). Nằm trong [phase-1-core.md](phase-1-core.md); phụ thuộc P1-09, P1-10, P1-12, P1-14 (xong). Quy chuẩn: [ui-guidelines.md](../ui-ux/ui-guidelines.md), [AGENTS.md](../../AGENTS.md).

## 1. Đã chốt với user (20/11/2026)

1. **Backend thiếu hai API cho các màn của plan**, nên thêm ở bước 15.1: `GET /members` (danh sách thành viên) và `GET /permissions` (danh mục quyền để vẽ ma trận). Plan gốc ghi P1-15 là việc frontend; đây là điểm lệch đã báo.
2. **Cài đặt workspace chỉ đọc** ở P1-15 (tên, slug, trạng thái, gói, ngày tạo, chủ sở hữu; quyền `workspace.view`). Sửa hồ sơ workspace vào backlog vì plan không nêu cài đặt nào và backend không có API sửa.
3. **`GET /members`:** quyền `member.view`; chỉ trả `id`, `full_name`, `email`, `membership_status`, `is_owner`, `roles` (id, name, code), `joined_at`; lọc `filter[membership_status]`, `filter[role_id]`; tìm kiếm `search` (một phần tên hoặc email, tối đa 100 ký tự); sắp xếp `created_at` (mặc định mới nhất); phân trang 20 mặc định, tối đa 100. Không trả điện thoại, số giấy tờ hay mã nhân viên (thuộc hồ sơ nhân sự, Phase 2).
4. **`GET /permissions`:** quyền `role.view`; đọc bảng `permissions` (bản sao của `PermissionCatalog`, bỏ mã đã `deprecated`), phân trang như mọi danh sách (frontend xin `per_page=100` để lấy cả danh mục); mỗi mục có `code`, `module`, `description`, `scoped`, `allowed_scopes`.

Chốt kỹ thuật khi làm 15.1:
- **Ranh giới module:** Tenant sở hữu tư cách thành viên nhưng không được đọc bảng `users` (Identity) hay `user_roles` (Authorization). Hai contract mới ở `Shared\Contracts`: `MemberProfiles` (Identity: hồ sơ theo id, lọc id theo tên/email) và `MemberRoles` (Authorization: vai trò của từng người, người giữ một vai trò). Tìm kiếm và lọc vai trò thu hẹp danh sách id thành viên trước, rồi mới đọc trang; hợp lý khi một workspace có hàng trăm đến vài nghìn người, nếu lớn hơn thì xem lại `MemberQuery`.
- **Tìm kiếm là `search`, không phải `filter[...]`:** `ListQuery` chỉ lọc bằng đẳng thức, nên tìm theo một phần chữ là tham số riêng, ghi ở [api-conventions.md](../architecture/api-conventions.md) mục 4. `%` và `_` trong chữ tìm là chữ thường, không phải ký tự đại diện.
- **Chủ sở hữu không có dòng vai trò:** `is_owner` là cờ của tư cách thành viên, `roles` của chủ sở hữu rỗng.

## 2. Các bước

| Bước | Nội dung | Kiểm tra |
| :-- | :-- | :-- |
| 15.1 | Backend: `GET /members`, `GET /permissions`, hai contract, resource, OpenAPI, test Pest | Pest (nhóm `auth`, `tenant`, `rbac`, `sec`, `contract`), làm hỏng có chủ đích, Pint, PHPStan, Deptrac |
| 15.2 | Vai trò và quyền: danh sách role, ma trận permission x data scope, tạo/sửa/xoá role, gán role; ẩn nút theo `usePermission` | Vitest, e2e giả lập, e2e thật, axe, ảnh 4 khung |
| 15.3 | Danh sách thành viên: bảng, tìm kiếm, lọc, phân trang trên URL, gán role nhanh | như trên |
| 15.4 | Token tích hợp: danh sách, tạo hiện một lần kèm nút sao chép, thu hồi qua `ConfirmDialog` | như trên |
| 15.5 | Cài đặt workspace (chỉ đọc) và trang lỗi 500 và mất mạng | như trên |
| 15.6 | `interaction-patterns.md`, `responsive-guidelines.md`, `accessibility.md` viết từ các mẫu đã dùng thật; e2e thật cho từng thao tác chính; đóng task | ảnh được xem, CI xanh, số test khớp |

Mỗi bước: lint, test, kiểm tra vi phạm có chủ đích, bằng chứng ở `docs/evidence/P1-15/`, hỏi user trước khi commit, so kết quả CI với local.

## 3. Chốt thêm cho 15.2 (20/11/2026)

- **Sửa đồng thời:** "người lưu sau thắng"; khoá lạc quan để backlog (cần backend hỗ trợ, FE tự tải lại rồi lưu vẫn có khoảng hở).
- **Ma trận quyền:** quyền bật/tắt là công tắc (`BaseSwitch`), quyền theo dữ liệu là ô chọn phạm vi (có "Không có"); điện thoại xếp từng quyền thành khối, không cuộn ngang; nhãn tiếng Việt theo mã quyền trong `vi.json` kèm test đối chiếu với `PermissionCatalog.php`.
- **Chỉ xem trước, sửa khi bấm "Chỉnh sửa quyền"; bản nháp cục bộ;** rời trang, huỷ hoặc đóng tab với thay đổi chưa lưu thì hỏi hoặc cảnh báo.
- **Nút theo quyền:** `role.create`, `role.update` (sửa quyền và đổi tên), `role.delete`; vai trò Chủ sở hữu chỉ xem; vai trò hệ thống không xoá được.
- **Lỗi nghiệp vụ 403 và 409 do màn hình giải thích:** hook dùng chung chỉ xử lý mã `forbidden` thuần.

## 4. Chốt cho 15.3 (20/11/2026)

- **Bố cục:** thanh lọc (tìm kiếm, vai trò, trạng thái) trên bảng; điện thoại xếp cột, bảng cuộn ngang trong khung như bảng vai trò.
- **Nút theo quyền:** `member.view` để vào trang, `role.assign` để đổi vai trò. Khoá ở UI các dòng backend từ chối: chính mình, Chủ sở hữu, thành viên bị tạm khoá; vai trò Quản trị khoá với người không phải chủ sở hữu; không đưa vai trò Chủ sở hữu ra.
- **Địa chỉ giữ trạng thái:** `search`, `filter[role_id]`, `filter[membership_status]`, `sort=created_at`, `page`, `per_page`; `useTableQuery` nhận thêm `search`; chờ 300 ms sau lần gõ cuối.
- **Lỗi nghiệp vụ do hộp thoại giải thích** (403 và 422 có mã riêng), như 15.2.

## 5. Chốt cho 15.4 (23/11/2026)

- **Danh sách quyền của token:** để cứng ở frontend kèm nhãn tiếng Việt và test đọc `backend/config/sanctum.php`; không thêm endpoint.
- **Người tạo:** "Bạn" nếu là chính mình, còn lại tra từ `GET /members` và chỉ khi có `member.view`; không tra được thì "Không rõ".
- **Hiện một lần:** màn token không đóng bằng Escape, bấm ra ngoài hay nút đóng; token không vào cache, URL hay storage; clipboard hỏng thì bôi đen để chép tay.
- **Chọn "Toàn quyền":** tắt và khoá quyền con, chỉ gửi `["*"]`.
- **Ngày hết hạn:** "Sắp hết hạn" khi còn dưới 30 ngày, "Đã hết hạn" khi quá hạn.

## 6. Chốt cho 15.5 (23/11/2026)

- **Cài đặt workspace (`/settings`, quyền `workspace.view`):** chỉ đọc, hiện những gì danh sách workspace đã có (tên, đường dẫn, trạng thái, tư cách của bạn, mã). Backend chưa có endpoint cho một workspace nên chưa có ngày tạo hay gói; không thêm endpoint ở bước này.
- **Trang lỗi 500:** route `/500` mở cho mọi người; `ErrorBoundary` thay màn hình hỏng khi vẽ bằng trang này; lỗi trong trình xử lý sự kiện không bị bắt.
- **Mất mạng:** dải `OfflineBanner` giữ nguyên trang đang làm; có mạng lại thì tự ẩn và báo. Truy vấn dùng `networkMode: 'always'` để lỗi mạng hiện ra thay vì trạng thái rỗng. Không làm trang `/offline` riêng: ứng dụng một trang không có service worker thì không phục vụ được khi tải mới lúc không có mạng.
- **Không tải được code của trang:** còn mạng thì sang `/500`; mất mạng thì ở lại trang cũ và báo lỗi mạng.

## 7. Chốt cho 15.6 (25/11/2026)

- **`e2e:seed` cấp vai trò như chủ sở hữu:** qua `ManageRoles` và `AssignRoles`, không có đường tắt bỏ qua kiểm tra (kiểm tra kiến trúc có sẵn cấm ghi quyền ngoài `ManageRoles`). Hai vai trò tuỳ chỉnh cho e2e: "Quản lý nhân sự" và "Kế toán".
- **e2e thật chạy ở máy local**, chưa vào CI (job CI e2e thật thuộc Gate P1-16, như đã chốt ở P1-14). Spec không đọc `docs/private/accounts.md`; mật khẩu lấy từ `E2E_USER_PASSWORD`.
- **Ba tài liệu** chỉ ghi mẫu đã dùng thật ở 15.1 đến 15.5; điều chưa kiểm được (máy thật, trình đọc màn hình, Firefox, WebKit) ghi rõ là còn thiếu.
- **Lỗi 500 khi thiếu `Accept: application/json`:** là lỗi backend có sẵn; user quyết sửa ngay trong 15.6 (`redirectGuestsTo(fn () => null)` kèm test Pest).
