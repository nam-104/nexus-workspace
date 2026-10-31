# Bằng chứng P1-01 - Khởi tạo Laravel, công cụ chất lượng, CI

Commit kiểm tra: `ac639c9` (nhánh `main`). Lần chạy CI: https://github.com/nam-104/nexus-workspace/actions/runs/41164579792 (kết quả: success).

## Kết quả CI (GitHub Actions, Linux)

| Hạng mục | Kết quả |
| :--- | :--- |
| Job Backend | Xanh (1 phút); mọi bước thành công |
| Composer Audit (`composer audit --locked`) | Chạy thật, "No security vulnerability advisories found" |
| Lint: Pint, PHPStan mức 8, Deptrac | Đạt; Deptrac 0 vi phạm |
| Smoke | 10 test đạt |
| Architecture | 10/10 đạt |
| Toàn bộ test | 34 test, 67 assertion đạt |
| Coverage | Đo thật bằng PCOV 1.0.12 trên Linux; tổng 56,5% |
| Job Frontend | Xanh; in rõ "frontend/ is added in task P1-13" |
| Job Docker Compose config | Xanh |

## Độ phủ `app/Shared` (từ log CI)

`TenantScope` 100%, `BusinessException` 100%, `TenantContextNotFoundException` 100%, `ApiErrorRenderer` 94,7%, `BelongsToTenant` 91,7%, **`IdentifyTenant` 0,0%**.

## Kiểm tra cục bộ

- `composer lint`, `composer test:smoke`, `composer test:arch`, `composer test:all` đạt.
- Test kiến trúc **bắt được vi phạm cố ý** (module import nội bộ module khác, `Shared` import module, Controller gọi `DB::`, lớp `Base*`, Helper dùng facade, model thiếu `BelongsToTenant`, `$guarded = []`, `tenant_id` trong `$fillable`); Deptrac bắt được vi phạm giữa các module. Sau khi dọn lại về xanh.

## Ngoại lệ còn mở (không coi là đã giải quyết)

1. `IdentifyTenant` đọc `tenants`/`tenant_users` bằng `DB::table`. Deptrac không thấy; test `ModuleBoundariesTest` canh bằng danh sách ngoại lệ có ghi chú. Gỡ ở **P1-05**.
2. Độ phủ `app/Shared` chưa đạt 90% vì `IdentifyTenant` chưa có test (cần CSDL). Bật `--min=90` ở **P1-05**.
3. Các nhóm test `db`, `rls`, `tenant`(mới có 5 test), `sec`, `auth`, `rbac`, `scope`, `contract` còn rỗng hoặc ít; Gate P1-16 yêu cầu mỗi nhóm có ít nhất một test.

Các việc chưa xếp task (Gitleaks, `npm audit`, nâng phiên bản action CI, PCOV cục bộ): xem [backlog](../../plan/backlog.md).
