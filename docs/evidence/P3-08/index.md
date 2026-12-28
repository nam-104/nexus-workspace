# Bằng chứng P3-08 · File đính kèm

Trạng thái: **Xong.** Đạt trên máy local và CI `main`. Nhánh `feature/p3-08-attachments` (từ `main` ở `85136b9` sau khi rebase). Mỗi bước một commit: 8.1 `7856695` (bảng, quyền), 8.2 `b506c58` (tải lên, liệt kê), 8.3 `34e0ed5` (link tải, xoá, dọn file); bước 8.4 (log, ca tấn công, dữ liệu mẫu, tài liệu, bằng chứng) là commit cuối.

## Làm gì

- **Bảng `attachments`:** file của project, task hoặc bình luận; khoá ngoại ghép tách riêng cho task và bình luận; RLS `FORCE`; xoá mềm. Hai quyền mới `attachment.create` (Admin, Member) và `attachment.moderate` (Admin).
- **API** (9 route): tải lên và liệt kê theo task, project, bình luận; `GET /attachments/{id}/link`; `GET /attachments/{id}/download`; `DELETE /attachments/{id}`. Bình luận trả kèm `attachments`.
- **Kiểm file:** đuôi trong danh sách cho phép **và** nội dung khớp (libmagic qua Symfony Mime). File Office phải bắt đầu đúng chữ ký ZIP, khai đúng phần chính trong `[Content_Types].xml` (đọc như XML, không nhận DOCTYPE) và không có gì thuộc macro.
- **Lưu:** tên ngẫu nhiên qua `TenantStorage`; tên gốc bỏ đường dẫn, ký tự điều khiển và ký tự đảo chiều đọc, chỉ để hiển thị.
- **Ghi file:** trước transaction và trước mọi khoá của use case; DB lỗi thì xoá file. Middleware tenant vẫn bọc cả request trong một transaction, nên nếu commit ngoài cùng hỏng thì file ở lại và do lệnh dọn xử lý.
- **Tải xuống:** link ký bởi framework, sống 5 phút, gắn file, workspace và người xin. Lúc tải hỏi lại: workspace, tài khoản, tư cách thành viên đang hoạt động; còn thấy task hoặc project; file còn.
- **Xoá:** người tải lên (còn được đính kèm ở đó), người điều hành project, hoặc `attachment.moderate`. Dòng xoá mềm; file rời đĩa sau khi commit.
- **Dọn:** `php artisan work:purge-orphan-files` xoá file không còn dòng sống nào trỏ tới và cũ hơn 1 giờ.
- **Log:** `attachment.created`, `attachment.deleted` vào audit log và activity (tên file, dung lượng, bình luận; khi xoá thêm người đã tải lên). Không ghi nội dung hay đường dẫn.
- **Dữ liệu mẫu:** mỗi tenant một file trên task đang được bàn.

## Đã chốt với user

- 10 đề xuất của kế hoạch (loại file, 10 MB, link 5 phút, quyền, xoá, chỉ ổ local, không quét virus, chưa làm giới hạn theo gói, lệnh dọn, 30 lượt/phút).
- Chỉ người viết bình luận được thêm file vào bình luận đó.
- Danh sách file của task gồm cả file trong bình luận của task; của project cũng vậy, không gồm file của task.
- File `.txt`/`.csv` mà nội dung được nhận là HTML, XML, JSON hoặc PHP thì bị từ chối, file một byte cũng vậy.
- Ghi file trước transaction của use case, không sửa `IdentifyTenant`.

## Danh sách bắt buộc mục 6

**Thành phần trong `Shared/`:**
- [x] Chỉ thêm `TenantStorage::filesOlderThan` vào thành phần có sẵn, không phụ thuộc module; có test (`TenantStorageTest`); ghi ở `shared-foundation.md`.
- [x] Không tự viết thuật toán bảo mật: chữ ký link là signed URL của Laravel; nhận dạng file là libmagic và `ZipArchive`, `DOMDocument`.

**Module:**
- [x] `attachments` thuộc `Work`; dùng `Project\Contracts`. Deptrac và test kiến trúc xanh.
- [x] Controller mỏng; use case ở `Application/Attachments`, đọc ở `AttachmentReader`. Không thêm Repository hay `Base*`.

**Bảng mới có `tenant_id`:**
- [x] `tenant_id NOT NULL`, FK tới `tenants`, `UNIQUE (tenant_id, id)`, composite FK; RLS bật và `FORCE`; `BelongsToTenant`.
- [x] Migration có `down()`; tài liệu schema khớp; khoá ngoại đều có chỉ mục.
- [x] Dữ liệu mẫu (`SeederTest`), factory, `SchemaFixtures::attachment`.

**Endpoint mới (9 route):**
- [x] Quét chéo tenant cho cả 9 (route tải được ký cho người gọi để phép kiểm đi tới chỗ tìm file); sửa link, hết hạn, mất quyền giữa chừng, gửi kèm trường giả, token tích hợp.
- [x] Danh sách phân trang, tối đa 100, sắp xếp qua whitelist, số câu lệnh không đổi theo số file.
- [x] Ma trận quyền; 401/403/404/409/422/429; OpenAPI và `ApiContractTest`.

**Tác vụ nền:** một lệnh console chạy theo từng tenant (`RunsForEachTenant`), chạy lại được. **Màn hình mới:** không có (giao diện ở P3-13).

## Lỗi tìm được trong lúc làm

- **Token tích hợp gọi route tải lên bị 500** (có từ 8.2): bộ giới hạn tần suất chạy trước middleware `human` và đọc id của một caller không phải người. Đã sửa; ca tấn công ở 8.4 giữ.

## Điều cần nhớ cho các task sau

- **Triển khai:** đặt `upload_max_filesize`, `post_max_size` không nhỏ hơn 10 MB; che `signature` trong log máy chủ web; đặt lịch cho lệnh dọn.
- **Xoá task, project, bình luận:** file ở lại trên đĩa nhưng không tải được.
- **P3-13:** `url` của link dùng nguyên văn, xin lúc người dùng bấm; `file_name` hiển thị như chữ.
- **P3-09, P3-10:** listener của `AttachmentActivityRecorded` phải chạy sau commit.
- **Backlog:** quét virus, lịch dọn, che log, S3 và mã hoá khi lưu.

## Test

| Tệp | Nội dung |
| :-- | :-- |
| `tests/Auth/AttachmentApiTest.php` (mới) | tải lên, loại file, tên, quyền, link, tải, xoá, dọn, giới hạn tần suất |
| `tests/Schema/AttachmentSchemaTest.php` (mới) | ràng buộc, RLS, factory, phát quyền cho tenant cũ |
| `tests/Auth/ActivityLogTest.php` | hai hành động mới trong bảng thao tác × sự kiện (31) |
| `tests/Auth/AttackScenariosTest.php` | trường giả khi tải lên, token tích hợp |
| `CrossTenantRouteSweepTest`, `RbacMatrixTest`, `ApiContractTest`, `TenantStorageTest`, `SeederTest` | route, quyền, hợp đồng, lưu trữ, dữ liệu mẫu |

## Làm hỏng có chủ đích

| Bước | Số phép | Bị bắt | Ghi chú |
| :-- | :-: | :-: | :-- |
| 8.1 | 9 | 9 | migration |
| 8.2 | 9 | 8 | còn lại: phép kiểm 4 byte đầu của ZIP, libzip trên máy đã tự từ chối; giữ làm lớp dự phòng |
| 8.3 | 11 | 11 | chữ ký, thành viên, quyền xem, thứ tự xoá file, lệnh dọn, header |
| 8.4 | 6 | 6 | ghi log, người tải lên, bộ giới hạn gặp token |

**Kết quả (25/12/2026, máy local):** kiểm chéo, tấn công, hợp đồng và lưu trữ 469; `tests/Schema` 502; kiến trúc và Unit 503; test file, activity, dữ liệu mẫu và các phần bị ảnh hưởng 398; tất cả đều qua, `composer lint` sạch. Pest đầy đủ để CI chạy.

**CI `main` (28/12/2026):** [run 52256065949](https://github.com/nam-104/nexus-workspace/actions/runs/52256065949) trên `686c088` xanh: Pest 3388 (39.119 assertion), e2e với backend thật (luồng) 167. Các job frontend được bỏ qua vì P3-08 không đụng `frontend/`. Hai lượt trước đỏ không do P3-08: `SprintBurndownTest` (P3-05) dùng chung bộ sinh số ngẫu nhiên với cả tiến trình, sửa ở `cf3ca89`; `composer audit` báo `nesbot/carbon` 3.16.0, nâng lên 3.17.0 ở `686c088`.
