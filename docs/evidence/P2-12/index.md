# Bằng chứng P2-12 · Gate Phase 2

Trạng thái: **Xong (21/12/2026).** 12.1 đến 12.6 đã vào `main` (đầu `3786608`), CI run `50721176731` xanh (xem "CI" bên dưới). **Chưa gắn tag `v0.2.0`**: chỉ gắn khi bạn cho phép riêng.

## Các bước

| Bước | Commit | Nội dung |
| :--- | :--- | :--- |
| 12.1 | `a94698e` | Hồi quy Phase 1; helper `endSession` (`sessionStorage.clear()`, `goto('about:blank')`, `clearCookies()`) cho `p2-09` và `p2-10`; sửa test flake `EmployeeImportTest` (chuỗi tìm `abc` trùng ký tự hex của UUID, đổi thành `zzz`) |
| 12.2 | `94594eb` | Rà mục 6: 17 hợp đồng vào `shared-foundation.md`, import/export vào `security-policy.md`, `architecture_review.md`, hai test đếm query (team, lời mời) |
| 12.3 | `faf9b98`, sửa `15e8c1e` | Ba cấu hình Infection `organization`, `members`, `import` và workflow `mutation-phase2.yml` (chỉ `workflow_dispatch`); `CrossTenantRouteSweepTest` thiếu khoá `import` trong dataset, đã thêm |
| 12.4 | `63f7313` | Kịch bản tấn công: `ConfidentialDataAtRestTest`, `DatabaseScan`, token lời mời sai một ký tự ở 64 vị trí, phạm vi export `OWN` và `TEAM` |
| 12.5 | `d925441` | `perf:seed-organization`, dữ liệu Phase 2 trong `perf:seed`, EXPLAIN, k6 |
| 12.6 | (chưa commit) | Dựng sạch, tài liệu này, `test:all` không còn bị Composer cắt ở 300 giây |

## 12.3 Infection cho phần mới

Chạy ở `main` (`15e8c1e`) bằng `workflow_dispatch`, đều **xanh** (ngưỡng bật là 70%).

| Bộ | Run | Tổng mutant | Bị bắt | Quá giờ (Timed Out) | Lọt | **Bỏ qua (Skipped)** | Covered MSI |
| :--- | :--- | ---: | ---: | ---: | ---: | ---: | ---: |
| organization | `50269096393` | 290 | 234 | 0 | 35 | 21 | 86,99% |
| members | `50269101516` | 400 | 341 | 0 | 56 | 3 | 85,89% |
| import | `50269106597` | 676 | 279 | 37 | 90 | **270** | 77,83% |
| employees | `50269111644` | 414 | 180 | 0 | 33 | **201** | 84,51% |

Số lấy từ artifact `infection-*-summary.log` của từng run (không ước lượng); công thức khớp cả bốn bộ: `(bị bắt + quá giờ) / (bị bắt + quá giờ + lọt)`, nghĩa là **mutant Skipped không nằm trong mẫu số**.

**Đọc đúng các con số:**
- Skipped là mutant mà Infection bỏ qua vì chạy quá thời hạn cấu hình (`timeout` 120 giây), tức **chưa được kiểm**. Log in dòng "N mutants required more time than configured" cho nhóm này. `import` chỉ kiểm được 406 trên 676 mutant (60%), `employees` 213 trên 414 (51%). Hai phần trăm 77,83% và 84,51% chỉ nói về phần đã kiểm, nên **không coi là số sạch**.
- `organization` và `members` bỏ qua ít (7% và 1%), nên 86,99% và 85,89% đáng tin hơn.
- Mốc để so: `employees` đạt 82% ở P2-03 (lượt đo sạch).
- Cả bốn bộ vượt ngưỡng 70%; mutant lọt chưa được xem từng cái (artifact có chi tiết).
- Để giảm phần Skipped khi đo lại: tăng `timeout` hoặc tách các test chạy lâu (ca 10.000 dòng) khỏi bộ Infection. Chưa làm, ghi lại cho lần sau.

## 12.4 Kịch bản bảo mật

- Quét CSDL (`DatabaseScan`) không thấy dữ liệu nhạy cảm ở dạng rõ trong các cột mã hoá.
- Token lời mời sai một ký tự ở cả 64 vị trí đều bị từ chối như token không tồn tại (404 cùng một dạng).
- Export theo `OWN` và `TEAM` chỉ chứa dòng trong phạm vi.
- **Ghi nhận thiết kế (đúng thiết kế, không phải lỗi):**
  1. Cùng workspace: nhân viên ngoài phạm vi trả **403**, nhân viên không tồn tại trả **404**.
  2. Dữ liệu mã hoá gắn dữ liệu bổ sung (AAD) theo **cột**, không theo dòng.
  3. Kịch bản tấn công là test lập trình trong Pest, không dùng công cụ ngoài.
  4. Không rà tay từng endpoint 401/403/404/422: đã có `RbacMatrixTest`, `CrossTenantRouteSweepTest`, `ApiContractTest`. `RbacMatrixTest` dùng route thử theo mã quyền cùng các route thật của import/export; việc so toàn bộ route thật với bảng ca là của `CrossTenantRouteSweepTest`.
  5. Không thêm factory Eloquent cho `Team`, `Invitation`, `ImportJob`: test dùng `Fx::`. Đây là ngoại lệ có chủ đích của Gate.

## 12.5 Hiệu năng

Dữ liệu `nexus_perf`: 10.000 nhân viên, 1.365 phòng ban, 2.730 team, 1.500 lời mời. Số thô ở `perf-result.json` và `k6-result.json` cùng thư mục.

- **EXPLAIN** bằng `nexus_app` (có RLS): `DEPARTMENT`, `OWN`, team, lời mời đều dùng index. **`TEAM` quét tuần tự cả `employees`** vì điều kiện `id = ? OR id IN (subquery)`; 1,1 ms ở 13.000 dòng. Đã ghi vào `docs/plan/backlog.md`, **không sửa trong Gate**.
- **k6** (`k6-phase2.js`): 7.830 request, 0% lỗi, p95 79 ms, 0 dòng lẫn workspace, 0 dòng ngoài phạm vi (OWN 1, TEAM 60, DEPARTMENT 2.497, tính độc lập bằng SQL).
- **Export 10.000 dòng:** 2,05 giây (P2-08 đo 0,92 giây). Chưa giải thích hết: câu 500 id mất khoảng 44 ms dù CSDL chỉ 0,1 ms; đo trên loopback Windows với `php -S`. Không coi là hồi quy đã được kết luận.
- Giới hạn môi trường: một máy, không có mạng thật, `php -S` thay cho PHP-FPM.

## 12.6 Dựng sạch (21/12/2026, commit `d925441`)

**Cách làm:** clone nhánh vào thư mục riêng (không có `.env`, `vendor`, `node_modules`), project Compose `nexus-clean` với cổng riêng (PostgreSQL 15432, PgBouncer 16432, Redis 16379, Mailpit 11025 và 18025), làm theo README (`dev-up`, `composer install`, `key:generate`, `migrate`, `composer lint`, `composer test:all`, `npm ci`, lint, type-check, Vitest, Playwright). Xong `docker compose -p nexus-clean down -v` và xoá clone; `nexus`, `nexus_perf`, `nexus_test` của môi trường dev còn nguyên.

| Kiểm tra | Kết quả |
| :--- | :--- |
| `composer install` / `npm ci` | 25 giây / 5 giây |
| `composer lint` | Pint đạt, PHPStan 0 lỗi, Deptrac 0 vi phạm |
| Pest toàn bộ | **1947 đạt, 10.490 assertion**, 731 giây (P2-11 kết thúc ở 1934) |
| Vitest | **1435 đạt** (14,8 giây) |
| ESLint, Stylelint, `vue-tsc` | sạch |
| Playwright giả lập, Chromium | **842 đạt, 590 bỏ qua theo thiết kế** |
| Firefox | **100 đạt**, 1332 bỏ qua (local; CI đếm 90, xem "CI") |
| WebKit | **99 đạt**, 1333 bỏ qua (local; CI đếm 89, xem "CI") |
| Playwright backend thật | **727 đạt, 336 bỏ qua, 0 hỏng** (20,6 phút) |

Số backend thật và Chromium giả lập bằng đúng số của CI run `50216796100` ở P2-11 (727, 842); Pest tăng 13 test so với cuối P2-11 (các test thêm ở 12.2 đến 12.4).

**Phát hiện khi dựng sạch:**
1. `composer test:all` bị Composer cắt ở 300 giây (`process timeout`) vì Pest Phase 2 chạy 731 giây; lần đầu nhìn như test lỗi. Sửa: `backend/composer.json` chạy `Composer\Config::disableProcessTimeout` trước `pest`.
2. **Sự cố của tôi (đã khôi phục):** `docker-compose.yml` ghim `name: nexus`, nên khi chạy `dev-up` trong clone, project Compose của clone trùng tên môi trường dev, tạo lại container dev, gắn cùng volume dữ liệu và chạy provision với mật khẩu của clone. Không mất dữ liệu (không dùng `-v`); đã `down` rồi chạy lại `dev-up` của dev, `check-env` đạt 11/11, ba CSDL còn đủ. Từ đó clone đổi `name:` thành `nexus-clean` (chỉ trong bản clone dùng một lần). README chưa nói điều này; **chưa sửa**, chờ bạn quyết (ví dụ cho `name:` đọc từ biến môi trường).
3. Chạy lại e2e giả lập ghi đè ảnh evidence trong clone, không đụng repo chính.

## Checklist đóng Gate

| Điều kiện (phase-2-organization.md, P2-12) | Kết quả | Chỗ xem |
| :--- | :--- | :--- |
| `all` gồm toàn bộ test Phase 1, không hồi quy | Pest 1947 đạt từ máy sạch | 12.6 |
| Infection cho phần mới | 4 bộ xanh, MSI 77,83 đến 86,99%; **có phần lớn mutant Skipped ở `import` và `employees`** | 12.3 |
| Mục 6 cho mọi bảng, endpoint, màn hình mới | Đã rà, khoảng trống đã đóng | 12.2 |
| Kịch bản bảo mật: IDOR, export ngoài phạm vi, đoán token lời mời, đọc cột mã hoá | Có test cho từng mục | 12.4 |
| k6 với 10.000 nhân viên, cây phòng ban sâu | 7.830 request, 0 lỗi, p95 79 ms, 0 lẫn | 12.5 |
| `EXPLAIN` các truy vấn scope dùng index | Đạt, **trừ `TEAM`** (Seq Scan, đã vào backlog) | 12.5 |
| Dựng từ máy sạch và chạy lại toàn bộ | Đạt | 12.6 |
| Cập nhật tài liệu, OpenAPI, bảng tiến độ | Tài liệu và OpenAPI ở 12.2; bảng tiến độ cập nhật khi đóng Gate | 12.2 |
| CI xanh cho các commit của nhánh | Xanh, run `50721176731` (xem "CI") | CI |
| Tag `v0.2.0` | **Chưa gắn**, chờ phép của bạn | còn mở |

## CI (21/12/2026)

Run `50721176731` (push `3786608` lên `main`): `Backend` xanh (11 phút 19 giây), `Frontend e2e (real backend)` xanh (22 phút 9 giây). Các job `Frontend`, `Frontend e2e`, Firefox, WebKit và `Docker Compose config` được bỏ qua theo bộ lọc `changes` vì commit chỉ đổi backend và tài liệu.

| Hạng mục | CI | Máy sạch | Khớp |
| :--- | :--- | :--- | :-: |
| Pest | 1947 đạt, 10.490 assertion (585 giây) | 1947, 10.490 | có |
| e2e backend thật | 727 đạt, 336 bỏ qua | 727, 336 | có |
| `composer audit` | không có advisory | không đo | |
| Độ phủ `app/Shared` | 97,7% | không đo (PCOV bị chặn ở máy) | |
| Vitest, Chromium, Firefox, WebKit | bỏ qua theo bộ lọc | 1435, 842, 100, 99 | |

Với bốn dòng cuối: frontend không đổi từ `faf9b98` (`git diff faf9b98..HEAD -- frontend` rỗng) và run `50262465683` ở đúng commit đó xanh đủ các job frontend (`Frontend`, `Frontend e2e`, Firefox, WebKit, e2e thật). Số máy sạch trùng số P2-11 (Vitest 1435, Chromium 842).

**Điểm lệch Firefox và WebKit (ghi nhận 21/12/2026):** máy sạch đếm 100 và 99 ca đạt, còn CI đếm 90 và 89 (run `50746852739`; cùng số với CI của P2-11, run `50216796100`). Chromium (842) và e2e thật (727) khớp ở cả hai nơi. Chênh 10 ca ở cả hai trình duyệt chưa được giải thích (chưa so danh sách ca). Số CI là số chuẩn của Gate.

**`npm audit` (đầu Gate, trước khi nâng `vue-i18n`):** `--omit=dev` có 5 cảnh báo mức vừa, cùng một advisory của `vue-i18n` (GHSA-786j-gfwp-vhm5, chỉ ảnh hưởng trang SSR; frontend là SPA), 0 high, 0 critical ở runtime. Đầy đủ có 18 (17 vừa, 1 critical) ở công cụ dev, không vào bản build. **Đã xử lý sau Gate (21/12/2026):** commit `a91fd37` vá `cross-spawn` (critical, dev) trong lockfile và thêm workflow `security-audit.yml`; PR #6 nâng `vue-i18n` lên 11.5.2. Run `50752548656` (`security-audit.yml`, `main` tại `9ce7259`): `composer audit` sạch, `npm audit --omit=dev` **0 lỗ hổng**; bản đầy đủ còn 6 mức vừa ở công cụ dev (không vào bản build).

## Còn mở

1. Tag `v0.2.0` khi bạn cho phép riêng.
2. Backlog: `TEAM` Seq Scan; Admin đình chỉ được Admin khác; tra tên thành viên team; chưa có `en.json`; `npm audit` (`vue-i18n`).
3. Infection: giảm phần Skipped của `import` và `employees` (tăng `timeout` hoặc tách ca 10.000 dòng); chưa xem từng mutant lọt.
4. README: ghi cách chạy dựng sạch song song với dev (`name:` của Compose).
