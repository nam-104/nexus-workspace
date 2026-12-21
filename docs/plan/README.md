# Nexus Workspace - Kế hoạch xây dựng

Đây là **mục lục và bảng theo dõi tiến độ**. Quy tắc chung, chiến lược test, quy trình ảnh chụp giao diện nằm ở [00-nguyen-tac-va-kiem-thu.md](00-nguyen-tac-va-kiem-thu.md). Mỗi phase có file riêng, mỗi task có đủ: phụ thuộc, việc làm, kiểm tra task, kiểm tra chéo, tiêu chí xong.

Việc đã nhận diện nhưng chưa xếp vào task: [backlog.md](backlog.md).

Tiêu chuẩn bắt buộc về bảo mật và hiệu năng: [security-policy.md](../security/security-policy.md), [tenant-isolation.md](../security/tenant-isolation.md), [performance-guidelines.md](../architecture/performance-guidelines.md).

Tài liệu liên quan: [Architecture Blueprint](../architecture/architecture-blueprint.md) (cấu trúc module, quy tắc phụ thuộc, quy ước đặt tên), [UI/UX guidelines](../ui-ux/ui-guidelines.md) (quy chuẩn giao diện và code frontend) và [AGENTS.md](../../AGENTS.md) (quy tắc cho AI agent, đọc trước khi làm).

**Cách dùng:** làm theo thứ tự task trong phase (trừ khi cột phụ thuộc cho phép song song). Xong task thì đổi trạng thái ở bảng dưới và ở đầu task, ghi đường dẫn bằng chứng. Task chỉ được coi là xong khi **cả hai** phần "Kiểm tra task" và "Kiểm tra chéo" đều đạt.

Trạng thái: `Chưa làm` / `Đang làm` / `Chờ kiểm tra` / `Xong` / `Bị chặn`.

## Tổng quan 7 phase

| Phase | Nội dung | Số task | File | Trạng thái |
| :-: | :--- | :-: | :--- | :-: |
| 1 | Core: môi trường, DB + RLS, tenant kernel, xác thực, RBAC, Data Scope, SaaSAdmin tối thiểu, nền giao diện và màn hình lõi | 17 | [phase-1-core.md](phase-1-core.md) | Xong (Gate P1-16 đóng 01/12/2026, tag `v0.1.0`) |
| 2 | Organization: phòng ban, vị trí, nhân viên, team, vòng đời thành viên | 12 | [phase-2-organization.md](phase-2-organization.md) | Xong (Gate P2-12 đóng 21/12/2026; tag `v0.2.0` chờ phép) |
| 3 | Work Management (MVP): workspace, project, task, Kanban, sprint, thảo luận, realtime | 15 | [phase-3-work-management.md](phase-3-work-management.md) | Chưa làm |
| 4 | Attendance: ca làm, chấm công, nghỉ phép, phê duyệt | 10 | [phase-4-attendance.md](phase-4-attendance.md) | Chưa làm |
| 5 | Subscriptions & Billing: gói, giới hạn, feature flag, thanh toán, console super-admin | 10 | [phase-5-billing.md](phase-5-billing.md) | Chưa làm |
| 6 | Payroll, Recruitment, Analytics | 10 | [phase-6-payroll-recruitment-analytics.md](phase-6-payroll-recruitment-analytics.md) | Chưa làm |
| 7 | Triển khai & vận hành: hạ tầng, CI/CD, giám sát, backup, bảo mật, tải | 10 | [phase-7-deployment.md](phase-7-deployment.md) | Chưa làm |

Mỗi phase kết thúc bằng một **task Gate** (kiểm tra toàn phase, chạy lại toàn bộ test các phase trước, gắn tag phát hành). Chưa qua Gate thì không bắt đầu phase sau.

## Bảng tiến độ Phase 1 (cập nhật khi làm)

| Task | Tên | Phụ thuộc | Trạng thái | Bằng chứng |
| :-: | :--- | :--- | :-: | :--- |
| P1-00 | Chuẩn bị môi trường | - | Xong | 11/11 kiểm tra đạt (`scripts\check-env.ps1`): PHP 8.5.12, Composer 2.11.1, Node 24, Docker Engine 29.9.2 trong WSL2, PostgreSQL 18.6 trực tiếp và qua PgBouncer, Redis, Mailpit; README và `docker-compose.yml` đã có |
| P1-01 | Khởi tạo Laravel, công cụ chất lượng, CI | P1-00 | Xong | [Bằng chứng](../evidence/P1-01/index.md): CI xanh (backend, frontend, compose), Composer Audit sạch, 34 test, arch 10/10, Deptrac 0 vi phạm, độ phủ đo trên Linux (56,5%). Còn mở: `IdentifyTenant` và độ phủ `Shared`, xử lý ở P1-05 |
| P1-02 | Provisioning role và quyền CSDL | P1-00 | Xong | [Bằng chứng](../evidence/P1-02/index.md): idempotent, `nexus_app` bị chặn DROP/ALTER/tắt RLS, test canh gác thất bại khi đổi sang owner, owner đổi được chủ hàm, 3 role qua PgBouncer, 44 test; CI xanh (f07cdac) |
| P1-03 | Migration, constraint, RLS (kèm test CSDL) | P1-01, P1-02 | Xong | [Bằng chứng](../evidence/P1-03/index.md): migrate fresh/rollback lặp, 5 composite FK, partial unique, CHECK, RLS 6 bảng, `list_user_tenants`, schema khớp file SQL, mọi FK có index; 77 test; làm hỏng có chủ đích bắt được 4/4; CI xanh (d369c15) |
| P1-04 | Model, factory, trait | P1-03 | Xong | [Bằng chứng](../evidence/P1-04/index.md): 7 model, 7 factory, seeder chạy ngoài transaction, `TenantContext`, UUIDv7 (chốt), đăng nhập bằng `password_hash`; 122 test, lint sạch; làm hỏng có chủ đích bắt được 4/4; CI xanh (20c0f96) |
| P1-05 | Tenant kernel (context, IdentifyTenant) | P1-04 | Xong | [Bằng chứng](../evidence/P1-05/index.md): `IdentifyTenant` dùng `TenantContext` + `TenantResolver`/`MembershipVerifier` (hết `DB::table`), 48 test HTTP thật kể cả qua PgBouncer, rollback khi 5xx, log có `tenant_id`/`request_id`; 170 test, lint sạch; làm hỏng có chủ đích: 7 biến thể có hiệu lực đều bị bắt. CI xanh (a7f0be6): 170 test, độ phủ `Shared` 97,9% (ngưỡng 90% đang chặn), `composer audit` sạch |
| P1-06 | Cache, queue, storage theo tenant | P1-05 | Xong | [Bằng chứng](../evidence/P1-06/index.md): 4 bước 06.1 cache, 06.2 storage, 06.3 queue, 06.4 scheduler/command, mỗi bước CI xanh; cuối (be22dbb) 285 test, độ phủ `Shared` 97,3%; nhóm `tenant` 191, `sec` 170, `redis` 51 test. Còn mở: nơi lưu `failed_jobs` (backlog) |
| P1-07 | Xác thực Web (Sanctum SPA) | P1-05 | Xong | [Bằng chứng](../evidence/P1-07/index.md): 07.1 nền và 07.2 đăng nhập/đăng xuất/`/me` đã push (CI xanh, 333 test); 07.3 quên/đặt lại mật khẩu và hợp đồng OpenAPI (nhóm `contract` có test đầu tiên) CI xanh (03d9438): 370 test, độ phủ `Shared` 97,6%, nhóm `auth` 70, `contract` 9 |
| P1-08 | Xác thực Mobile và danh sách workspace | P1-07 | Xong | [Bằng chứng](../evidence/P1-08/index.md): token Bearer 30 ngày theo thiết bị (cấp, liệt kê, thu hồi, đăng xuất), `GET /workspaces`, bảng `personal_access_tokens` (UUID, chưa có `tenant_id`, để P1-09); 413 test, lint sạch, làm hỏng có chủ đích bắt 13/13; CI xanh (1e80f51): 413 test, đúng bằng máy local, độ phủ `Shared` 97,6% |
| P1-09 | Token tích hợp gắn tenant (External API) | P1-08 | Xong | [Bằng chứng](../evidence/P1-09/index.md): `tenant_id` + RLS cho `personal_access_tokens` (tra token qua hàm `SECURITY DEFINER`), token thuộc về tenant (không phụ thuộc người tạo), `abilities`, chỉ Owner cấp/xem/thu hồi (Gate, tạm `is_owner` tới P1-10), `IdentifyTenant` kiểm tra tenant của token, route của người chặn token tích hợp (403); 472 test, lint sạch, làm hỏng có chủ đích bắt 12/14 (2 tương đương); CI xanh (60f66b7): 472 test, đúng bằng máy local, độ phủ `Shared` 97,3% |
| P1-10 | RBAC | P1-08 | Xong | [Kế hoạch chi tiết](p1-10-rbac-ke-hoach.md) (đã duyệt); [bằng chứng](../evidence/P1-10/index.md): 10.1 xong, CI xanh 00f2c4e (catalog 27 quyền, đồng bộ, model bảng nối; 510 test); 10.2 xong, CI xanh fb01891 (role hệ thống, lệnh cấp role, quyền mới cho Admin/Member; 528 test); 10.3 xong, CI xanh 18ba149 (PermissionChecker, cache theo phiên bản, Gate, `permission:`; 563 test); 10.4a xong, CI xanh 67b2af9 (công cụ danh sách `Shared/Database/Query`; 593 test); 10.4b xong, CI xanh 0d1b5e6 (API role, luật chống leo thang khi sửa role; 640 test); 10.5 xong, CI xanh 3aa3add (gán role cho thành viên; 659 test); 10.6 xong, CI xanh b718cd1 (cắt trường nhạy cảm `GuardedResource`; 692 test); 10.7 xong, CI xanh 9e1187a (ma trận role x permission, luật cấm ghi quyền vòng qua cache; 723 test); Infection đo 79% trên lớp phân quyền (478/604 mutant bị giết, ngưỡng 70% đã bật), 11/11/2026 |
| P1-11 | DataScopeEvaluator | P1-10 | Xong | [Kế hoạch chi tiết](p1-11-data-scope-ke-hoach.md) (đã chốt 4 điểm với user); [bằng chứng](../evidence/P1-11/index.md): 11.1 xong, CI xanh c18e875 (contract `MemberEmployee`, `EmployeePlacement`, `DepartmentTree` + cài đặt ở Tenant, HRM, Organization; 740 test); 11.2 xong, CI xanh 281c940 (`DataScopeFilter`/`DataScopeEvaluator`, scope chưa cài ném lỗi, test thuộc tính trên cây ngẫu nhiên; sửa test đếm truy vấn chập chờn; 767 test); 11.3 xong, CI xanh 703e0a6 (`GET /departments`, `GET /employees` theo scope, OpenAPI; đo `EXPLAIN` 10.000 nhân viên cây 6 tầng: trường hợp xấu nhất 26 ms; 799 test); 11.4 xong, CI xanh ee55394 (trường nhạy cảm theo scope hẹp; 810 test, đúng bằng máy local) |
| P1-12 | Tạo tenant, super-admin tối thiểu, module Audit | P1-10 | Xong | [Kế hoạch chi tiết](p1-12-tenant-admin-audit-ke-hoach.md) (đã chốt 5 điểm với user); [bằng chứng](../evidence/P1-12/index.md): 12.1 xong, CI xanh bd664fc (bảng `audit_logs` chỉ thêm, RLS đọc/ghi tách, `AuditLogger`; 819 test); 12.2 xong, CI xanh 743148f (ghi audit cho role, gán role, token, khoá đăng nhập; 826 test); 12.3 xong, CI xanh a0657d0 (`GET /audit-logs`; 842 test); 12.4a xong, CI xanh d65e0ff (`platform_admins`, lệnh artisan, `/admin/tenants`; 854 test); 12.4b xong, CI xanh 18fa1c3 (`POST /admin/tenants`, mail mời owner, đăng nhập end-to-end; 887 test, đúng bằng máy local) |
| P1-13 | Nền tảng giao diện (design system, khung app) | P1-01 | Xong | [Kế hoạch chi tiết](p1-13-frontend-foundation-ke-hoach.md) (đã chốt 9 điểm với user); 13.1 xong, CI xanh 316b4ca/3acd5b2 (khung `frontend/`, ESLint/Stylelint/vue-tsc/Vitest chặn vi phạm; 32 test); 13.2 xong, CI xanh 6189f48 (token sáng/tối, `useTheme`, `design-system.md`; 150 test); 13.3 xong, CI xanh 6ed08be (10 component nền, trang xem trước `/playground`, i18n vi; 247 test); 13.4 xong, CI xanh 0a3e065 (Dialog, Drawer, Dropdown, ConfirmDialog + `useConfirm`, Toast + `useToast`, LoadingOverlay, EmptyState; 333 test); 13.5 xong cục bộ (`BaseTable`, `BasePagination`, `useTableQuery`: trang, sắp xếp, bộ lọc trên URL; 443 test), CI xanh 6393872; 13.5b Playwright + axe + ảnh bằng chứng tự sinh (`npm run test:e2e`), CI xanh e1036f0; 13.6 xong, CI xanh 03ed929 (`GET /me/permissions`, client API CSRF/401/403/429, `useAuth`, `useTenant`, `usePermission`, guard router; 616 test frontend, 903 backend); 13.7 xong, CI xanh aba71e7 (`AppLayout`, `AuthLayout`, `PlatformLayout`, topbar, sidebar 256/72px, drawer mobile, menu theo quyền, breadcrumb, `PageHeader`; 774 test frontend, 903 backend); 13.8 xong, CI xanh c491d85 (job `frontend-e2e` trong CI, axe cho trang khung giữa, `docs/ui-ux/component-catalog.md`);  [bằng chứng](../evidence/P1-13/index.md) |
| P1-14 | Màn hình đăng nhập và workspace | P1-07, P1-08, P1-13 | Xong | [Kế hoạch chi tiết](p1-14-auth-workspace-ke-hoach.md) (đã chốt 3 điểm với user); 14.1 xong, CI xanh 8cdcd2b (màn Đăng nhập, 429 đếm ngược, `safeRedirect`); 14.2 xong, CI xanh 7d31017 (quên và đặt lại mật khẩu, `useCountdown`); 14.3 xong, CI xanh 06deb7c (chọn workspace, `sessionStorage` mỗi tab, `/403`, trang chủ trống, `?reason=removed`); 14.4 xong, CI xanh 909f996 (e2e backend thật 135 ca, lệnh `e2e:seed`, hợp đồng FE và OpenAPI, sửa `/me/permissions`, 910 backend, 836 frontend, 252 e2e giả lập); job CI cho e2e thật để Gate P1-16; [bằng chứng](../evidence/P1-14/index.md) |
| P1-15 | Màn hình vai trò, thành viên, cài đặt, token, trang lỗi | P1-09, P1-10, P1-12, P1-14 | Xong | [Kế hoạch chi tiết](p1-15-roles-members-settings-ke-hoach.md) (đã chốt 4 điểm với user, thêm 5 điểm cho 15.2 4 điểm cho 15.3 và 5 điểm cho 15.4); 15.1 xong, push 3d68252 (`GET /members`, `GET /permissions`, hai contract); 15.2 xong, push 704ce65 và d61bb09, CI xanh (màn Vai trò và quyền: danh sách, ma trận quyền, tạo, đổi tên, xoá, cảnh báo chưa lưu); 15.3 xong, push 773e634 và 496de17, CI xanh (màn Thành viên: danh sách, tìm kiếm, lọc, đổi vai trò); 15.4 xong, push a90a875 và de6cce9, CI xanh (token tích hợp: danh sách, tạo hiện một lần kèm sao chép, thu hồi); 15.5 xong, push 43f47fb, CI xanh (cài đặt workspace chỉ đọc, trang lỗi 500, dải mất mạng); 15.6 xong, push 6dd7c3a và 542ff37, CI xanh (run 45541583661) (ba tài liệu UI/UX, `e2e:seed --member`, e2e thật 268 đạt, backend 941); [bằng chứng](../evidence/P1-15/index.md) |
| P1-16 | Gate Phase 1 | tất cả | Xong | **Đóng 01/12/2026, tag `v0.1.0`.** CI xanh run 46571034543 (push `dd1fa25`): backend 1035 (độ phủ `Shared` 97,6%, audit sạch), Vitest 1025, e2e giả lập 571, Firefox 71, WebKit 70, e2e thật 268 (run 46550355400 tìm ra hai lỗi: 5 advisory Symfony và race ở `login-locked`, đã sửa). Chia 5 bước (16.1 nhóm test + route sweep; 16.2 tấn công thủ công; 16.3 Infection; 16.4 hiệu năng + `failed_jobs`; 16.5 trình duyệt, CI e2e thật, máy sạch, đóng gate); 16.1 xong, push e3a96c1; 16.2 xong, push 6940a4d (43 ca tấn công qua HTTP, backend 994); 16.3 push 543d07d (job Infection cho `app/Shared`, chờ số đo ở CI); 16.4-A push ad04cfa (`perf:seed`); 16.4-B push ad23672 (đo và EXPLAIN trên `nexus_perf`; tìm kiếm và lọc vai trò của `/members` chậm do truyền danh sách id, chờ quyết định; test tấn công tăng lên 63; backend 1021); 16.4-D push 263a30b (`failed_jobs` chỉ INSERT cho `nexus_app`, giới hạn token sai 60/phút/IP; backend 1030); 16.4-C push f8c4336 (k6, 20 workspace song song qua PgBouncer, 0 dòng lẫn workspace); 16.5-A bỏ lịch hàng đêm của Infection (b7e2314); 16.5-D chạy lại từ máy sạch, sửa test phụ thuộc thứ tự (19817b2); 16.5-E nâng action lên Node 24 và cập nhật `architecture_review.md` (b6fc3d2); 16.5-B (Firefox, WebKit) và 16.5-C (e2e backend thật) CI xanh; bằng chứng [docs/evidence/P1-16](../evidence/P1-16/index.md) |

Bảng tiến độ các phase sau nằm ở đầu file của từng phase.

## Sơ đồ phụ thuộc giữa các phase

```text
Phase 1 (Core) ──> Phase 2 (Organization) ──> Phase 3 (Work, mở khoá scope PARTICIPANT)
                         │                          │
                         └──────────┬───────────────┘
                                    v
              Phase 4 (Attendance, dùng Employee + luồng phê duyệt)
                                    │
              Phase 5 (Billing, enforce giới hạn lên mọi module trước đó)
                                    │
              Phase 6 (Payroll dùng Attendance + Employee; Analytics dùng mọi module)
                                    │
              Phase 7 (Triển khai, tối ưu, vận hành)
```

Các điểm giao nhau dễ vỡ (mỗi điểm đều có task kiểm tra chéo tương ứng trong phase đó):
- Mọi bảng mới có `tenant_id` phải có RLS, composite FK, `BelongsToTenant` và test cách ly (Phase 2 trở đi).
- Mọi endpoint mới phải có permission và `data_scope` (Phase 2 trở đi).
- Mọi tác vụ nền mới phải mang `tenant_id` (Phase 3 trở đi).
- Giới hạn gói ở Phase 5 chặn thao tác ở Phase 2 đến 4, nên Phase 5 phải chạy lại test các phase đó.
