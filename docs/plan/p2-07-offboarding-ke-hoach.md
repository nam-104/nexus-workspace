# Kế hoạch P2-07 · Offboarding tự động

> Trạng thái: **Xong (16/12/2026): đã vào `main`, CI run `49759460046` xanh.** Ba điểm thiết kế đã chốt với user ở mục 6. Làm trên nhánh `feature/p2-07-offboarding`, ba bước 7.1 `cbe11cc`, 7.2 `871bca4`, 7.3 (commit cuối của nhánh); bằng chứng ở [docs/evidence/P2-07/index.md](../evidence/P2-07/index.md). Điều khác so với bản kế hoạch này ghi ở mục 7.

## 1. Mục tiêu và phạm vi

Khi một nhân viên chuyển sang `TERMINATED`, thành viên đang liên kết với họ (P2-06) bị đình chỉ trong workspace đó, các token tích hợp họ đã tạo bị thu hồi, và mọi thứ nằm trong một transaction; khi nhân viên quay lại (`ACTIVE` hoặc `LEAVE`) thì thành viên được bật lại theo một quy tắc rõ ràng. `User`, token thiết bị và các workspace khác không bị đụng tới.

- **Làm:** cột `tenant_users.suspension_reason`; hợp đồng `Shared\Contracts\MemberOffboarding` (Tenant cài) và `PermissionCache` (Authorization cài); `ManageEmployees::changeStatus` gọi hợp đồng trong cùng transaction; mã lỗi `409 owner_cannot_be_offboarded`; test end-to-end kịch bản nghỉ việc.
- **Không làm:** endpoint đổi trạng thái thành viên bằng tay và giao diện (P2-11); chuyển quyền sở hữu workspace; thu hồi token thiết bị hay đóng phiên cookie.

## 2. Hiện trạng đã đọc

- `IdentifyTenant` kiểm thành viên `ACTIVE` ở **mỗi request**: thành viên `SUSPENDED` nhận `403 not_a_member` ở request kế tiếp trong workspace đó, các workspace khác vẫn chạy.
- Token thiết bị (`tokenable_type = 'user'`, `tenant_id NULL`) và phiên cookie thuộc về `User`, tenant chọn theo từng request. Thu hồi chúng sẽ đăng xuất người đó khỏi mọi workspace, nên không làm.
- Token tích hợp thuộc workspace (`tokenable_type = 'tenant'`); chỉ có `created_by_user_id` nối token với người tạo.
- `RolePermissionChecker` kiểm thành viên `ACTIVE` trước khi đọc cache quyền, nên cache không làm quyền sống lại; vẫn vô hiệu cache của workspace cho chắc.
- `ManageEmployees::changeStatus` hiện chỉ đổi trạng thái và ghi audit; comment ghi "thuộc P2-07".
- Quy ước khoá của P2-06: thành viên trước, nhân viên sau.

## 3. Thiết kế

- **CSDL:** `tenant_users.suspension_reason VARCHAR(30) NULL`, CHECK chỉ cho phép lý do khi `status = 'SUSPENDED'` và lý do là `EMPLOYEE_TERMINATED`. `NULL` nghĩa là "không do offboarding quyết định" (mọi đình chỉ hiện có và mọi đình chỉ tay sau này).
- **Hợp đồng `MemberOffboarding`** (`lockMemberOf`, `linkedMemberId`, `suspend`, `reinstate`): HRM gọi, Tenant cài; HRM không đọc `tenant_users` hay `personal_access_tokens`.
- **`suspend`:** thành viên chủ sở hữu thì `409 owner_cannot_be_offboarded`; thu hồi token tích hợp do chính người đó tạo trong workspace (kể cả khi họ đã bị đình chỉ trước đó); nếu thành viên `ACTIVE` thì chuyển `SUSPENDED` kèm lý do, ghi audit `member.suspended`, vô hiệu cache quyền của workspace. Thành viên đã `SUSPENDED` giữ nguyên trạng thái và lý do.
- **`reinstate`:** chỉ bật lại thành viên đang `SUSPENDED` với lý do `EMPLOYEE_TERMINATED`; ghi audit `member.reinstated`; token đã thu hồi không sống lại. Đình chỉ vì lý do khác thì giữ.
- **Thứ tự khoá và vòng thử lại trong `changeStatus`:** khoá thành viên của nhân viên (`lockMemberOf`), rồi khoá hàng nhân viên, rồi đọc lại liên kết bằng `linkedMemberId`; nếu liên kết vừa đổi thì rollback và làm lại (tối đa vài lần), để không bao giờ khoá thành viên sau nhân viên.
- **Phạm vi trạng thái:** chỉ chuyển **sang** `TERMINATED` mới đình chỉ; chuyển **từ** `TERMINATED` sang `ACTIVE`/`LEAVE` mới bật lại; `ACTIVE` ↔ `LEAVE` không đụng tới thành viên.

## 4. Các bước triển khai

| Bước | Việc | Kiểm tra |
| :-- | :--- | :--- |
| **7.1** | Migration `suspension_reason`, hợp đồng `MemberOffboarding` + `PermissionCache`, cài đặt Tenant/Authorization, `ManageIntegrationTokens::revokeCreatedBy`, kế hoạch này. | Test hợp đồng: đình chỉ, thu hồi đúng token, chủ sở hữu bị từ chối, không liên kết thì không làm gì, bật lại đúng loại đình chỉ, cache, khoá, CHECK của CSDL; làm hỏng có chủ đích. |
| **7.2** | `ManageEmployees::changeStatus` gọi hợp đồng trong transaction (có khoá và vòng thử lại); `409 owner_cannot_be_offboarded` ở `PATCH`/`POST status`; docblock `@response`. | Test HTTP: nghỉ việc rồi cùng token bị 403 ở workspace này và dùng được ở workspace khác, token tích hợp do người đó tạo bị thu hồi, phục hồi, rollback toàn bộ khi một bước lỗi; đua khoá bằng kết nối thứ hai. |
| **7.3** | Test hợp đồng, bảo mật, ma trận quyền; sửa docblock `IntegrationTokenController`; bằng chứng `docs/evidence/P2-07/`; cập nhật `phase-2-organization.md`, kiến trúc. | Toàn bộ Pest, lint, Vitest xanh; bảng làm hỏng có chủ đích. |

## 5. Rủi ro đã xử lý trong thiết kế

- **Deadlock giữa offboarding và gán liên kết:** cùng một thứ tự khoá (thành viên trước, nhân viên sau) và đọc lại liên kết sau khi khoá nhân viên.
- **Bật lại nhầm một đình chỉ của người khác:** cột `suspension_reason` phân biệt; đình chỉ tay không bao giờ bị tự bật lại.
- **Chủ sở hữu bị khoá khỏi workspace:** từ chối cả thao tác đổi trạng thái nhân viên với `409`, không để trạng thái mâu thuẫn.
- **Thông tin lộ qua audit:** khoá chứa chữ "token" bị `AuditLogger` che, nên số token thu hồi ghi dưới tên `revoked_count`.

## 6. Đã chốt với user (16/12/2026)

1. **Chủ sở hữu bị cho nghỉ việc:** từ chối `409 owner_cannot_be_offboarded`, không đình chỉ; muốn đổi sang `TERMINATED` phải gỡ liên kết (hoặc chuyển quyền sở hữu sau này) trước.
2. **Phạm vi thu hồi token tích hợp:** chỉ token do chính người đó tạo trong workspace (`created_by_user_id`); đồng thời sửa câu docblock cũ ở `IntegrationTokenController` ("it keeps working if you leave").
3. **Gỡ liên kết khi nhân viên đang `TERMINATED`:** thành viên vẫn `SUSPENDED`, không tự bật lại; kích hoạt lại bằng tay thuộc P2-11 (hiện chưa có endpoint đổi trạng thái thành viên, ghi rõ giới hạn này ở bằng chứng).
4. **Phục hồi (`TERMINATED` sang `ACTIVE`/`LEAVE`):** tự chuyển thành viên đang liên kết từ `SUSPENDED` về `ACTIVE` kèm audit; token đã thu hồi không tự phục hồi, phải cấp mới. Đình chỉ vì lý do khác (chưa có ở P2-07) được giữ.
5. **Token thiết bị và phiên đa workspace:** không thu hồi token thiết bị, không đăng xuất toàn cục; workspace bị `SUSPENDED` trả `403` ngay ở request kế tiếp và cache quyền của workspace được vô hiệu.
6. **Ranh giới module:** HRM gọi Tenant qua contract trong `Shared\Contracts`, trong cùng transaction.

## 7. Điều khác so với kế hoạch khi triển khai (16/12/2026)

1. **Mã lỗi mới `409 employee_status_conflict`**: khi liên kết thành viên-nhân viên đổi đúng khe giữa lúc khoá thành viên và lúc khoá nhân viên, `changeStatus` rollback và thử lại (tối đa 3 lần); quá số lần đó mới trả mã này.
2. **Thu token cả khi thành viên đã bị đình chỉ sẵn**: nghỉ việc thì token họ tạo phải mất, nhưng trạng thái và lý do đình chỉ cũ được giữ nguyên (`suspension_reason` vẫn `NULL`), nên khi nhân viên quay lại họ không tự được bật.
3. **Khoá audit số token thu hồi tên là `revoked_count`**: `AuditLogger` che mọi khoá có chữ "token".
4. **`PermissionCache` là hợp đồng riêng của Authorization**, không phải gọi thẳng `PermissionCacheVersion`, để module Tenant không phụ thuộc Authorization; bump cả workspace (một lần miss cache cho mọi thành viên) vì offboarding hiếm.
5. **`ManageEmployees::changeStatus` làm việc trên bản ghi nhân viên đọc lại dưới khoá** (không dùng bản của route binding), để quyết định theo trạng thái hiện tại thay vì trạng thái lúc request bắt đầu.
