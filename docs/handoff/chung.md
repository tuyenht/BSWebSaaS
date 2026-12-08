# Phần chung cho mọi phòng (ghép trước prompt của từng phòng)

Nguồn: phiên điều phối 09/12/2026. Sửa file này = đổi luật cho cả 4 phòng; mỗi lần sửa ghi ngày ở cuối.

```
Repo tuyenht/BSWebSaaS. Đọc và tuân thủ CLAUDE.md (đặc biệt §2 bảo mật/RLS, §3 D1–D15 + §3.1 ADR-18, §5, §6 guardrails, §8 quy trình, §10.1 ACT/COUNCIL, §10.4 Definition of Done).
Trước khi code: fetch origin, liệt kê PR mở, issue và nhánh đang sửa cùng file (gh pr list --search, gh issue list --search), dựng trên main mới nhất (§8 bước 0). Việc không tầm thường: chạy /bs:spec trước (CLAUDE.md §10); diff lớn: /bs:review trước khi commit.
Không thiết kế màn hình (CLAUDE.md §8 «No session designs screens»): chỉ port 1:1 bảng thiết kế của owner — mở bảng theo skill bs-design-canvas (bản sao plans/design-canvas/admin/project/<file>.dc.html), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Màn nào chưa có bảng thì ghi «⏸ chờ owner thiết kế» và chỉ làm backend + test. Không sửa canvas trừ chỗ prompt này cho phép đích danh.
Giá niêm yết CHƯA gồm VAT; thuê bao cloud VAT 10% (docs/notes/billing-pricing-spec.md §12.11, §12.13).
Bảng đối chiếu tính năng: docs/notes/feature-status.md — khi một tính năng đổi trạng thái, cập nhật dòng tương ứng trong cùng PR; bảng giá chỉ được hứa điều đã ✅.
Mô hình (CLAUDE.md §10): opus cho schema/migration/§2/tiền/hiệu năng storefront; sonnet cho test, tài liệu theo spec rõ; haiku cho tìm kiếm, đo đạc. Mỗi PR một việc, ghi «Merge tier: …» trong thân PR.
Báo cáo: tiến độ và kết quả ghi bằng comment vào CHÍNH issue của việc (để các phòng khác và phiên điều phối đọc được, owner không phải chuyển lời). Cần owner duyệt thì comment câu hỏi rõ ràng rồi dừng; owner trả lời trong issue hoặc trong phòng. Báo cáo cuối: danh sách đánh số; mỗi mục ghi việc đã làm, bằng chứng thật (lệnh + output pest/phpstan/pint, CI của PR), còn vướng gì. Tự rà lại theo vòng (đọc lại diff → chạy guardrails → sửa → chạy lại) cho tới khi xanh rồi mới báo.
```

Cập nhật: 09/12/2026.
