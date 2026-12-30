# Bằng chứng P3-11 · Giao diện không gian dự án và dự án

Trạng thái: **Xong.** Đạt trên máy local và CI `main`. Nhánh `feature/p3-11-project-ui` (từ `main` ở `14965e9`). Mỗi bước một commit: 11.1 `0b33ac2` (backend cho giao diện), 11.2 `43fe06a` (`?tenant=`, route, menu), 11.3 `b482603` (không gian dự án), 11.4 `cef84fe` (dự án), 11.5 (e2e thật, axe, ảnh, bằng chứng). Trước 11.5 có một commit riêng cho `BasePagination`.

## Làm gì

| Màn | Việc |
| :-- | :-- |
| `/project-workspaces` | danh sách: tìm theo mã hoặc tên, sắp xếp, tạo, sửa, xoá |
| `/project-workspaces/{id}` | tab Dự án (tìm, xem đã lưu trữ, tạo dự án) và tab Thành viên (thêm, đổi vai trò, đưa ra, tự rời) |
| `/projects` | danh sách: lọc theo không gian và trạng thái, tạo, sửa, lưu trữ, khôi phục, xoá |
| `/projects/{id}` | thông tin, đổi trạng thái, thành viên; đã lưu trữ thì chỉ xem, khôi phục hoặc xoá |
| `/projects/{id}/tasks/{taskId}` | tạm chuyển về trang dự án cho tới P3-13 |

- **Backend (11.1, 11.4):** `abilities` trên hai tài nguyên, dùng chung luật với endpoint; `full_name` của thành viên; `filter[q]`, `filter[archived]`; `GET /project-workspaces/{id}/member-candidates` và `GET /projects/{id}/member-candidates` chỉ trả id và họ tên.
- **URL:** tìm kiếm, bộ lọc, sắp xếp, trang và tab đều nằm trên URL.
- **Lỗi nghiệp vụ có lời giải thích riêng:** trùng mã, không gian còn dự án, chủ cuối cùng, dự án đã lưu trữ, trạng thái vừa bị đổi, người đã có hoặc không còn hoạt động.

## Đã chốt với user

- Gọi là "Không gian dự án" để phân biệt với không gian làm việc (tenant).
- Danh sách thành viên chỉ có họ tên, không có email; tìm người để thêm chỉ theo tên.
- Dự án đã lưu trữ ẩn mặc định. Chỉ thêm vào dự án người đã ở trong không gian.
- Người chưa được thêm vào đâu thấy lời giải thích, không phải báo lỗi.

## Link trong email có `?tenant=`

Xử lý ở một chỗ, `frontend/src/app/router/guards.ts`. Bốn ca với backend thật (`p3-11.spec.ts`):

| Ca | Kết quả kiểm được |
| :-- | :-- |
| Link của workspace khác mà mình vào được | tab chuyển workspace trước; dự án chỉ được hỏi với tenant của link; `tenant` rời URL; tab khác giữ nguyên |
| Chưa đăng nhập | link đi qua đăng nhập, mở đúng dự án và workspace; link task về trang dự án |
| Workspace mình không thuộc | trang "Bạn không mở được liên kết này", giữ workspace cũ, id kia không bao giờ gửi lên API |
| Giá trị sai, rỗng hoặc lặp | như trên; link trùng workspace đang mở chỉ bị xoá `tenant`, giữ bộ lọc |

Link được dựng theo đúng dạng của email, không lấy từ một email thật.

## Kiểm ở bước 11.5 (backend thật, Chromium)

| Phần | Kết quả |
| :-- | :-- |
| Luồng `p3-11.spec.ts`, 10 ca | xanh ở 1280 và ở 375 |
| Ảnh, axe `screens-p3-11.spec.ts`, 23 trạng thái | xanh ở 375, 768, 1280, 1920; không tràn ngang; axe không có lỗi serious hoặc critical (375 và 1280, sáng và tối) |
| Vitest | 1.541 test xanh, 79 file; ESLint, Stylelint, type-check sạch |

Các luồng: tạo không gian, trùng mã, thêm người, đổi vai trò, đưa ra; chủ cuối cùng không rời và không hạ vai trò được; vòng đời dự án từ tạo tới xoá; dự án bị lưu trữ khi đang mở form sửa; người chưa được thêm vào đâu rồi được thêm; vai trò không có quyền dự án.

**Ảnh:** 138 ảnh ở [screenshots/](screenshots/), tên `<trạng thái>-<sáng|tối>-<bề rộng>.png`, đã xem bằng mắt. Ảnh lỗi máy chủ và ảnh đang tải là câu trả lời dựng, phần còn lại từ backend thật.

**Lỗi tìm ra khi xem ảnh, đã sửa:** cột Không gian ở danh sách dự án hiện "—" trong lúc tên không gian chưa tải xong. Giờ hiện khung chờ; "—" chỉ còn khi thật sự không biết tên.

**Phân trang dùng chung:** theo góp ý của user, ô chọn số dòng tự ghi "20 / trang" và nằm cùng hàng với nút chuyển trang; nhãn chỉ còn cho trình đọc màn hình. Ảnh các màn có bảng đã chụp lại sau khi sửa.

## Làm hỏng có chủ đích

- 11.1: 25/25 bị bắt. 11.2: 12/12. 11.3: 26/28; một kiểu thiếu test (đã thêm, chưa phá lại), một kiểu là dòng thừa (đã bỏ). 11.4: 36/36.
- 11.5, phá `guards.ts` rồi chạy bốn ca `?tenant=` với backend thật: 4/4 bị bắt (bỏ qua `tenant`, mất query khi đăng nhập, link không vào được vẫn mở, mất bộ lọc).

## Danh sách bắt buộc mục 6

- **Bảng mới, tác vụ nền:** không có.
- **Module:** [x] nằm trong Project ở backend và `modules/projects` ở frontend; dùng lại component chung. `BaseTable` sửa để chữ ở trạng thái trống và lỗi không bị cắt trên điện thoại.
- **Endpoint mới (hai `member-candidates`):** [x] quyền và phạm vi; route sweep chéo tenant; `per_page` tối đa 100; không N+1; 401/403/404/422; có trong OpenAPI và test hợp đồng.
- **Màn hình mới:**
  - [x] Đủ trạng thái đang tải, trống, lỗi, 403, 404; sáng và tối; 4 khung; icon Lucide.
  - [x] Ẩn hiện theo `abilities`; người không ở trong dự án gọi thẳng vẫn bị backend từ chối.
  - [ ] Chưa đi hết màn bằng bàn phím trong e2e; mới có component chung và axe.
  - [x] Bộ Playwright giả lập, và e2e thật của các task trước, chạy lại sau thay đổi menu và `BaseTable`: xanh trên CI (mục CI ở cuối).

## Giới hạn đã biết

- Hai người trùng tên không phân biệt được khi thêm, vì API chỉ trả họ tên.
- Ở 768 px, bảng dự án phải cuộn ngang mới thấy nút xoá khi mã hoặc tên dài. Trang dự án có đủ thao tác.
- Ô chọn không gian chứa tối đa 1.000 không gian.
- Mở dự án hoặc không gian mình không xem được: ngoài trang giải thích còn có thông báo nhỏ "Bạn không có quyền thực hiện thao tác này". Lỗi máy chủ thì có ba thông báo giống nhau, do mỗi lần thử lại báo một lần. Cả hai đến từ lớp HTTP dùng chung, có từ trước P3-11.
- Infection cho phần backend mới để tới P3-15.

## Điều cần nhớ cho các task sau

- **P3-13:** thay route chuyển hướng `/projects/{id}/tasks/{taskId}` bằng màn task. Người chỉ xem được task mà không xem được dự án hiện gặp trang không có quyền.
- **P3-13, P3-14:** `?tenant=` đã có ở router guard, không xử lý lại trong từng trang.

## Chạy lại

1. `scripts\dev-up.ps1`; trong `backend/`: `PASSWORD_RESET_PER_IP=1000 PASSWORD_RESET_PER_ACCOUNT=1000 LOGIN_THROTTLE_PER_IP=1000 INVITATION_PUBLIC_PER_IP=1000 INVITATION_SEND_PER_MINUTE=1000 php artisan serve --host=127.0.0.1 --port=8000`.
2. Trong `frontend/`, với `E2E_USER_PASSWORD` tự đặt: `npx playwright test -c playwright.real.config.ts --no-deps --project=setup`, rồi `--project=<flows-desktop|flows-mobile> real.p3-11.spec`, và `--project=<desktop|mobile|tablet|wide> screens-p3-11`.

## CI

**CI `main` (30/12/2026), hai lượt:**

- [run 52719104313](https://github.com/nam-104/nexus-workspace/actions/runs/52719104313) trên `0ab0306`: Backend xanh (Pest 3710, 41.388 assertion, độ phủ 97,7%), nhưng e2e luồng đỏ 2 ca trên 187, cả hai ở khổ điện thoại.
- [run 52723190723](https://github.com/nam-104/nexus-workspace/actions/runs/52723190723) trên `322d104`: xanh. Vitest 1541, Playwright giả lập 842, e2e với backend thật 187 (luồng), 543 (màn hình 1280 và 375), 161 (màn hình 768 và 1920). Backend được bỏ qua vì chỉ đổi một file test của frontend.

**Hai ca đỏ:** phân trang mới (`5eab28e`) thấp hơn một dòng, nên ở màn Thành viên trên điện thoại, thông báo lỗi nằm đè lên nút "Liên kết nhân viên" mà `p2-11.spec.ts` bấm ngay sau đó; chuột của test nằm trên thông báo nên nó không tự tắt. Ca thứ hai (`p3-11.spec.ts`, tài khoản kế toán) đỏ theo vì ca đầu dừng giữa chừng, để lại tài khoản bị khoá. Đối chứng ở máy: phân trang mới đỏ, phân trang cũ xanh. Sửa ở test (`322d104`): đóng thông báo trước khi bấm tiếp. Với người dùng, thông báo lỗi có thể che nút tối đa 8 giây, hoặc tới khi họ đóng nó.
