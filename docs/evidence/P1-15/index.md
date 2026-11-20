# Bằng chứng P1-15 · Màn hình vai trò, thành viên, cài đặt, token, trang lỗi

## 15.1 Backend: danh sách thành viên và danh mục quyền (20/11/2026, chưa commit)

- **Làm gì:**
  - `GET /api/v1/members` (module Tenant, quyền `member.view`): danh sách thành viên có hồ sơ và vai trò, lọc theo trạng thái và vai trò, tìm kiếm, sắp xếp, phân trang. Hồ sơ và vai trò lấy qua hai contract mới ở `Shared\Contracts`: `MemberProfiles` (cài ở Identity) và `MemberRoles` (cài ở Authorization), nên Tenant không đọc bảng của module khác.
  - `GET /api/v1/permissions` (module Authorization, quyền `role.view`): danh mục quyền (mã, nhóm, mô tả, có theo scope không, các scope cho phép), phân trang như mọi danh sách.
  - Tài liệu OpenAPI bằng Scribe, quy ước `search` ghi ở `docs/architecture/api-conventions.md`.
- **Test:**
  - `tests/Auth/MemberListTest.php`: 18 ca (trường trả về, không lộ trường khác, quyền `member.view` và `role.view`, cách ly workspace gồm cả vai trò của người ở hai workspace, người đã bị gỡ không hiện, lọc, tìm kiếm không phân biệt hoa thường và coi `%` `_` là chữ thường, phân trang và giới hạn 100, 422 có tên trường, số truy vấn không đổi khi số thành viên tăng, danh mục quyền, mã đã `deprecated` không hiện, sắp xếp).
  - `tests/Contract/ApiContractTest.php`: thêm ca phản hồi khớp OpenAPI cho hai endpoint (đúng, 401, 403, 422).
  - Contract và Architecture đạt (70 ca); Pint, PHPStan, Deptrac sạch.
- **Làm hỏng có chủ đích:** 6/7 bị bắt (bỏ `member.view`, bỏ `role.view`, ký tự đại diện của LIKE hoạt động, bỏ lọc vai trò, bỏ tìm kiếm, `scoped` luôn sai). Ca thứ 7 (bỏ global scope khi đọc vai trò) không bị test HTTP bắt vì RLS của PostgreSQL vẫn chặn dòng của workspace khác: đó là lớp bảo vệ thứ ba đang làm việc, được test riêng ở nhóm `rls`.
- **Toàn bộ backend:** 929 test đạt (4498 assertion, 910 cũ cộng 18 ca `MemberListTest` và 1 ca hợp đồng), Pint, PHPStan, Deptrac sạch.
- **Còn lại:** CI chưa kiểm (so số 929 sau khi push).
