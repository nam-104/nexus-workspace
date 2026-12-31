# Bằng chứng P3-12 · Danh sách công việc, Kanban và Sprint

Trạng thái: **Xong.** Đạt trên máy local và CI `main`. Nhánh `feature/p3-12-task-views` (đã xoá). Mỗi bước một commit: 12.1 `68ca2e5` (API bảng, `abilities`), 12.2 `bb9d050` (tab, bộ lọc, Danh sách), 12.3 `94b1867` (Bảng, kéo thả), 12.4 `bf59d35` (Sprint, burndown), 12.5 (e2e thật, số đo, axe, ảnh, bằng chứng).

## Làm gì

| Tab ở `/projects/{id}` | Việc |
| :-- | :-- |
| Danh sách (mở đầu tiên) | tìm, lọc, sắp xếp, phân trang; tạo nhanh bằng tiêu đề; chuyển cột, đổi sprint từ menu của dòng |
| Bảng | kéo thả bằng chuột, ngón tay, bàn phím; cuộn thì tải thêm 50 thẻ; quản lý cột |
| Sprint | tạo, sửa, xoá, bắt đầu, đóng; burndown và bảng số |
| Thành viên | có từ P3-11, link cũ vẫn mở đúng |

Danh sách và Bảng dùng chung bộ lọc, giữ trên URL.

## Đã chốt với user

- Bảng mở vào sprint đang chạy nếu có. Bấm vào task chưa mở gì cho tới P3-13. Người khác kéo thì bảng chưa tự đổi cho tới P3-14.
- Burndown của sprint đang chạy mở sẵn. Đóng sprint không chọn sẵn nơi chuyển việc dở, để tránh chuyển nhầm hàng loạt.
- Sprint mới được gợi ý 14 ngày, nối sau sprint cuối. Nút "Bắt đầu" bị khoá kèm lời giải thích khi đã có sprint đang chạy. Không còn việc dở thì không hỏi nơi chuyển. Nơi chứa việc chưa xếp sprint gọi là "Backlog" ở mọi tab. Sprint đã đóng hiện 10 cái một lần.

## Kiểm ở bước 12.5 (backend thật, Chromium)

| Phần | Kết quả |
| :-- | :-- |
| Luồng `p3-12.spec.ts`, 10 ca | 1280: 9 xanh, 1 bỏ qua; 375: 8 xanh, 2 bỏ qua (ca chỉ dành cho khổ kia) |
| Ảnh, axe `screens-p3-12.spec.ts` | xanh ở 375, 768, 1280, 1920; không tràn ngang; axe không có lỗi serious hoặc critical (375 và 1280, sáng và tối) |
| Hồi quy P3-11 sau khi trang dự án có tab | luồng 10/10 ở 1280 và 10/10 ở 375; màn hình 46/46 ở 1280 và 375, 23/23 ở 768 và 1920 |
| Vitest | 1.722 test xanh, 86 file; ESLint, Stylelint, type-check sạch |
| `npm audit --omit=dev` | 0 lỗ hổng, đã tính `@dnd-kit/vue` 0.5.4 |

Điều các luồng chứng minh:

- **Kéo thả:** thứ tự trên bảng trùng thứ tự API trả về sau mỗi lần kéo, trong cột và giữa cột; tab Danh sách hiện trạng thái mới. Bấm Esc giữa chừng thì không gửi gì.
- **Ngón tay (375):** giữ rồi kéo thì chuyển thẻ, vuốt thì chỉ cuộn.
- **Bàn phím:** nhấc, chuyển, thả và huỷ.
- **Mất mạng:** thẻ về chỗ cũ, có thông báo; có mạng lại thì kéo được.
- **Hai trình duyệt:** kéo thẻ người khác vừa chuyển thì bị từ chối và hiện đúng chỗ mới; hai người kéo cùng lúc vẫn ra một thứ tự.
- **Cột:** thêm, đổi tên, đổi chỗ, xoá; việc của cột bị xoá sang cột cùng trạng thái.
- **Quyền:** người chỉ xem và dự án đã lưu trữ không có gì để kéo hay sửa.
- **Sprint:** tạo, bị từ chối vì trùng ngày (ghi tên sprint vướng), bắt đầu, đóng và chuyển việc dở, xoá; bảng số burndown trùng số API.

## Đo bảng 240 thẻ

200 thẻ ở một cột, 40 thẻ ở cột khác, khổ 1280. Bốn lần đo sau cùng:

| Số đo | Kết quả |
| :-- | :-- |
| Mở bảng (90 thẻ đầu) | 895 đến 946 ms |
| Cuộn tới thẻ thứ 200, ba lần tải thêm | 371 đến 397 ms |
| Mỗi khung hình khi kéo qua lại, khoảng 290 khung | trung vị 17 ms, p95 17 ms, chậm nhất 33 đến 50 ms |

Đo với Vite dev và một tiến trình PHP trên máy lập trình, không phải bản build hay máy chủ thật. Test chỉ đỏ khi p95 từ 100 ms hoặc một khung từ 1 giây, để không đỏ oan trên máy CI chậm.

## Ảnh

150 ảnh ở [screenshots/](screenshots/), tên `<trạng thái>-<sáng|tối>-<bề rộng>.png`. Đã xem bằng mắt.

Từng bước kéo thả, khổ 1280 và 375, nền sáng:

| Bước | 1280 | 375 |
| :-- | :-- | :-- |
| Trước | [ảnh](screenshots/drag-1-before-light-1280.png) | [ảnh](screenshots/drag-1-before-light-375.png) |
| Vừa nhấc | [ảnh](screenshots/drag-2-lifted-light-1280.png) | [ảnh](screenshots/drag-2-lifted-light-375.png) |
| Trên cột khác | [ảnh](screenshots/drag-3-over-light-1280.png) | [ảnh](screenshots/drag-3-over-light-375.png) |
| Đã thả | [ảnh](screenshots/drag-4-dropped-light-1280.png) | [ảnh](screenshots/drag-4-dropped-light-375.png) |

**Câu trả lời dựng, không từ backend:** ảnh đang tải, ảnh lỗi máy chủ, và `sprints-burndown-days` (burndown nhiều ngày cùng ngày của sprint, vì sprint tạo trong test chỉ có số liệu một ngày). Phần còn lại từ backend thật.

## Lỗi tìm ra, đã sửa

- **Không xoá được cột còn công việc** (có từ 12.3). Giao diện gửi cột nhận việc trong body của `DELETE`, còn API chỉ đọc trên URL, nên lần nào cũng trả 409 `project_column_not_empty`. Unit test không thấy vì API được giả lập. Đã sửa ở `projectsApi.ts`.

## Làm hỏng có chủ đích

Phá 10 chỗ trong code giao diện, từng chỗ một, rồi khôi phục:

- 6 bị e2e bắt: vị trí thả, phím mũi tên, phiên bản thẻ, đích khi xoá cột, quyền quản lý cột, đích khi đóng sprint.
- 2 lọt e2e nhưng bị unit test có sẵn bắt: không đọc lại công việc sau khi kéo, mạng lỗi không trả thẻ về.
- 2 lọt cả hai: thả lên nửa dưới của thẻ khác, burndown không đọc lại khi sửa sprint. Đã thêm test (`BoardDragArea.test.ts`, `ProjectSprints.test.ts`), phá lại thì bị bắt.

## Danh sách bắt buộc mục 6

- **Bảng mới, tác vụ nền:** không có.
- **Module:** [x] nằm trong Project ở backend và `modules/projects` ở frontend; dùng lại component chung. Thư viện kéo thả chỉ nằm trong `BoardDragArea.vue` và `useBoardDrag.ts`.
- **Màn hình mới:**
  - [x] Đủ trạng thái đang tải, trống, lỗi; sáng và tối; 4 khung; icon Lucide.
  - [x] Ẩn hiện theo `abilities`.
  - [x] Kéo thả làm được bằng bàn phím; menu "Chuyển tới cột" là cách thay thế.
  - [x] Bộ Playwright giả lập và e2e thật của các task khác: xanh trên CI (mục CI ở cuối).

## Giới hạn đã biết

- Cảm ứng mới thử bằng giả lập của Chromium, chưa thử điện thoại thật.
- Ở 768 px, bộ lọc của Bảng xuống nhiều hàng. Mã dự án dài thì Danh sách phải cuộn ngang mới thấy hết cột.
- Lỗi máy chủ hiện ba thông báo giống nhau, trên điện thoại che một phần nội dung. Lỗi của lớp HTTP dùng chung, có từ trước P3-11.

## Điều cần nhớ cho các task sau

- API không đọc body của `DELETE`: tham số phải nằm trên URL.
- **P3-13:** bấm vào thẻ và dòng chưa mở gì, chờ màn task.
- **P3-14:** khoá truy vấn của danh sách, bảng và burndown đều bắt đầu bằng `TASKS`; làm mới khoá này là cả ba đọc lại.

## Chạy lại

1. `scripts\dev-up.ps1`; trong `backend/`: `PASSWORD_RESET_PER_IP=1000 PASSWORD_RESET_PER_ACCOUNT=1000 LOGIN_THROTTLE_PER_IP=1000 INVITATION_PUBLIC_PER_IP=1000 INVITATION_SEND_PER_MINUTE=1000 php artisan serve --host=127.0.0.1 --port=8000`.
2. Trong `frontend/`, với `E2E_USER_PASSWORD` tự đặt: `npx playwright test -c playwright.real.config.ts --no-deps --project=setup`, rồi `--project=<flows-desktop|flows-mobile> real.p3-12.spec`, và `--project=<desktop|mobile|tablet|wide> screens-p3-12`.
3. Chỉ đo bảng lớn: `--project=flows-desktop --grep "240 cards" real.p3-12.spec`.

Không chạy ảnh P3-11 cùng lúc với P3-12: P3-12 thêm người vào không gian dự án, làm hỏng màn "chưa được thêm vào đâu" của P3-11.

## CI

**CI `main` (31/12/2026):** [run 52924190224](https://github.com/nam-104/nexus-workspace/actions/runs/52924190224) trên `d59645b`: xanh ngay lượt đầu.

- Backend: Pest 3759, 41.857 assertion.
- Frontend: Vitest 1722; Playwright giả lập 842, Firefox 90, WebKit 89.
- E2e với backend thật: 204 (luồng, 3 ca bỏ qua), 631 (màn hình 1280 và 375), 205 (màn hình 768 và 1920).
