# Bằng chứng P3-07 · Activity log

Trạng thái: **Xong.** Đạt trên máy local và CI `main`. Nhánh `feature/p3-07-activities` (từ `main` ở `8b42d82`). Mỗi bước một commit: 7.1 `f42d40f` (bảng), 7.2 `65701a3` (phát sự kiện, ghi log), 7.3 `d0383b8` (API đọc); bước 7.4 (mã và tiêu đề task, sửa id chữ hoa, ca tấn công, dữ liệu mẫu, đo, bằng chứng) là commit cuối.

## Làm gì

- **Bảng `activities`**, tách khỏi `audit_logs`: chỉ thêm, `UPDATE`, `DELETE`, `TRUNCATE` bị thu quyền của `nexus_app` và `nexus_rls_bypass`; RLS `FORCE`. `actor_id` và `subject_id` không đặt khoá ngoại, nên xoá hẳn nhãn, cột, sprint hay tài khoản vẫn còn lịch sử. Xoá hẳn task hay project thì log mất theo; xoá mềm thì còn.
- **Ghi:** `Project` phát `ProjectActivityRecorded` (cùng chỗ ghi audit, `ProjectJournal`), bình luận phát `CommentActivityRecorded`; `Work\...\RecordActivity` ghi ngay trong transaction của thao tác, bọc savepoint. Ghi lỗi thì thao tác chính vẫn xong, lỗi được báo mà không kèm giá trị. Listener sau này có I/O ngoài hoặc queue (P3-09, P3-10) **phải** chạy sau commit (ghi ở docblock sự kiện).
- **Thao tác hàng loạt:** một dòng tổng, rồi một dòng cho mỗi task còn sống (`batch_id`), ghi bằng một câu `INSERT`.
- **Không chép:** mô tả và mục tiêu sprint chỉ ghi "đã đổi"; nội dung và người được nhắc trong bình luận không ghi.
- **API** (2 route): `GET /api/v1/tasks/{task}/activities`, `GET /api/v1/projects/{project}/activities`; mới nhất trước, phân trang cursor `(occurred_at, id)`, `filter[subject]`. Mỗi dòng có `task: {id, code, title}` (tên hiện tại, kể cả task đã xoá mềm; `null` nếu không gắn task).
- **Phạm vi:** dòng thời gian project bỏ dòng từng phần của thao tác hàng loạt và dòng của task người xem không thấy (`task.view`), lọc ngay trong truy vấn qua `Project\Contracts`. Task đã xoá mềm được xét như lúc còn.
- **Dữ liệu mẫu:** mỗi tenant sáu dòng (bắt đầu sprint, đổi trạng thái, đổi hạn, ba bình luận), đúng người làm.

## Bảng thao tác × sự kiện

`ActivityLogTest` gọi từng thao tác qua API thật và so đúng từng dòng; một test quét mã nguồn, thêm hành động mới mà bảng thiếu thì đỏ.

| Thao tác | `action` | Kèm dòng theo task |
| :-- | :-- | :-- |
| Tạo, sửa, xoá project | `project.created`, `project.updated`, `project.deleted` | |
| Đổi trạng thái, lưu trữ, khôi phục | `project.status_changed`, `project.archived`, `project.restored` | |
| Thêm, đổi vai trò thành viên | `project.member_added`, `project.member_role_changed` | |
| Gỡ thành viên (hoặc rời workspace) | `project.member_removed` | `task.updated` (bỏ người được giao) |
| Sắp xếp cột | `project.columns_reordered` | |
| Tạo, sửa cột | `project_column.created`, `project_column.updated` | |
| Xoá cột | `project_column.deleted` | `task.moved` |
| Tạo, sửa nhãn | `project_label.created`, `project_label.updated` | |
| Xoá nhãn | `project_label.deleted` | `task.updated` |
| Tạo, sửa, bắt đầu sprint | `sprint.created`, `sprint.updated`, `sprint.started` | |
| Đóng, xoá sprint | `sprint.completed`, `sprint.deleted` | `task.updated` |
| Tạo, sửa, xoá task | `task.created`, `task.updated`, `task.deleted` | |
| Đổi trạng thái task | `task.status_changed` | |
| Kéo thẻ sang cột khác | `task.moved` (có cả `status` cũ và mới, không ghi thêm `task.status_changed`) | |
| Tạo, sửa, xoá bình luận | `comment.created`, `comment.updated`, `comment.deleted` | |

Không ghi: thao tác của project workspace, đổi thứ tự trong cùng một cột, thao tác không đổi gì.

## Danh sách bắt buộc mục 6

**Thành phần trong `Shared/`:**
- [x] `ListQuery::paginateByCursor`, `CursorPage`, `ListResponse::ofCursor`: bổ sung vào thành phần có sẵn, không phụ thuộc module; có test (`ListQueryTest`); ghi ở `api-conventions.md`.
- [x] Không có thuật toán bảo mật tự viết; cursor chỉ là vị trí đọc tiếp, mọi giá trị được kiểm và bind.

**Module:**
- [x] `activities` thuộc `Work` (đã có trong blueprint và `deptrac.yaml`); nghe sự kiện và dùng `Contracts` của `Project`. Deptrac và test kiến trúc xanh.
- [x] Controller mỏng; đọc ở `ActivityReader`, ghi ở `RecordActivity`. Không thêm Repository hay `Base*`.

**Bảng mới có `tenant_id`:**
- [x] `tenant_id NOT NULL`, FK tới `tenants`, `UNIQUE (tenant_id, id)`; composite FK tới `projects`, `tasks` và dòng tổng.
- [x] RLS bật, `FORCE`, có policy; `BelongsToTenant`. Không soft delete (bảng chỉ thêm).
- [x] Migration có `down()`; tài liệu schema khớp; khoá ngoại đều có chỉ mục.
- [x] Dữ liệu mẫu (`SeederTest`); test dựng dòng bằng `SchemaFixtures::activity`. Không có cột Confidential hay Sensitive.

**Endpoint mới (2 route):**
- [x] Quét chéo tenant; header tenant giả, id và cursor của tenant khác, không có route ghi, không tự khai người làm hay thời gian, leo phạm vi, SQL (`AttackScenariosTest`).
- [x] Lọc qua whitelist; `sort`, `page`, cursor sai trả 422; tối đa 100 dòng; số câu lệnh không đổi theo số dòng, người và task.
- [x] Ma trận quyền; 401/403/404/422; OpenAPI và `ApiContractTest`.

**Tác vụ nền, màn hình mới:** không có (giao diện ở P3-13).

## Tốc độ (đo ở 7.4)

Một project có 210.000 dòng và 2.000 task, máy local; mỗi trang 100 dòng. "Request" là trung vị 5 lần gọi qua HTTP kernel; "CSDL" là thời gian câu đọc log trong `EXPLAIN ANALYZE`.

| Ca | Request | CSDL |
| :-- | :-: | :-: |
| Project, `TENANT` | 30 ms | 0,06 ms |
| Project, `PARTICIPANT` | 40 ms | 0,6 ms |
| Project, `OWN` (20 task của mình) | 42 ms | 0,3 ms |
| Project, `OWN` (không có task nào) | 43 ms | 0,3 ms |
| Project, `TENANT`, gần cuối log | 36 ms | 0,08 ms |
| Task | 38 ms | 0,2 ms |
| Lọc loại hiếm (`label`, 0,1% số dòng) | 46 ms | 13 ms |
| Xấu nhất: không thấy task nào, lọc `subject=task` (đọc hết log) | 48 ms | 27 ms |

Ghi một thao tác hàng loạt: 1 task 4,6 ms; 100 task 5,9 ms; 2.000 task 88 ms. `filter[subject]` không có chỉ mục riêng: ca xấu nhất tăng tuyến tính theo độ dài log của một project; xem lại ở P3-15 nếu log lớn hơn nhiều.

## Lỗi tìm được trong lúc làm

- **Khoá ngoại `batch_id`** (7.1) chỉ giữ cùng tenant, cho phép trỏ sang dòng của project khác: đã thêm `project_id`.
- **Id chữ hoa trong `old`, `new`** (7.3, rà soát độc lập) không khớp `people`: API trả chữ thường.
- **Gửi lại người được giao viết chữ hoa** (có từ P3-03) sinh thêm audit: đã sửa trong `ManageTasks`.
- **Test yếu:** lỗi báo ra kèm giá trị (7.2), giờ UTC trong cursor (7.3), bỏ lọc theo project (7.4) từng không làm test nào đỏ; đã bổ sung.

## Điều cần nhớ cho các task sau

- **P3-09, P3-10:** listener của hai sự kiện phải chạy sau commit.
- **P3-13:** dịch `action`; giá trị `old`/`new` khác nhau theo hành động; đọc tiếp bằng `meta.next_cursor`; `people` cho tên theo id; `task` là tên hiện tại.
- **Người đã rời tenant** vẫn hiện tên tài khoản trong log (khác bình luận, nơi người bị xoá hẳn khỏi tenant còn lại id).
- **Dọn log cũ** (nếu cần) phải chạy bằng `nexus_owner`.
- **Infection:** code của `Work` nằm trong suite `comments` (`infection.comments.json5`).

## Test

| Tệp | Nội dung |
| :-- | :-- |
| `tests/Auth/ActivityLogTest.php` (mới) | bảng thao tác × sự kiện, ghi lỗi, rollback, batch |
| `tests/Auth/ActivityApiTest.php` (mới) | phạm vi, cursor, lọc, tên người và task, số câu lệnh |
| `tests/Schema/ActivitySchemaTest.php` (mới) | ràng buộc, quyền, chỉ mục |
| `tests/Auth/AttackScenariosTest.php` | tấn công vào activity |
| `ListQueryTest`, `CrossTenantRouteSweepTest`, `RbacMatrixTest`, `ApiContractTest`, `TaskApiTest`, `SeederTest` | cursor, route, quyền, hợp đồng, id chữ hoa, dữ liệu mẫu |

## Làm hỏng có chủ đích

| Bước | Số phép | Bị bắt | Ghi chú |
| :-- | :-: | :-: | :-- |
| 7.1 | 22 | 22 | ràng buộc, RLS, quyền |
| 7.2 | 23 | 23 | 1 phép lọt ở lượt đầu, đã sửa test |
| 7.3 | 26 | 24 | 2 phép còn lại không đổi kết quả vì lớp khác vẫn chặn |
| 7.4 | 7 | 7 | 1 phép lọt ở lượt đầu (bỏ lọc theo project), đã thêm ca |

**Kết quả (25/12/2026, máy local):** kiểm chéo, tấn công và hợp đồng 400; test của project, sprint, task, bình luận, activity và `tests/Schema` 1.107; kiến trúc và Unit 503; tất cả đều qua, `composer lint` sạch. Sau đó sửa 4 lỗi kiểu do lint báo (dữ liệu mẫu và một ca tấn công), chạy lại đúng hai phần đó. Pest đầy đủ để CI chạy.

**CI `main` (25/12/2026):** [run 51727262888](https://github.com/nam-104/nexus-workspace/actions/runs/51727262888) trên `7543796` xanh: Pest 3262 (38.258 assertion), e2e với backend thật (luồng) 167. Các job frontend được bỏ qua vì P3-07 không đụng `frontend/`.
