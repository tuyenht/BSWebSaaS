# Phần chung cho mọi phòng (ghép trước prompt của từng phòng)

Nguồn: phiên điều phối 09/12/2026. Sửa file này = đổi luật cho cả 4 phòng; mỗi lần sửa ghi ngày ở cuối.

```
Repo tuyenht/BSWebSaaS. Đọc và tuân thủ CLAUDE.md (đặc biệt §2 bảo mật/RLS, §3 D1–D15 + §3.1 ADR-18, §5, §6 guardrails, §8 quy trình, §10.1 ACT/COUNCIL, §10.4 Definition of Done).
Trước khi code: fetch origin, liệt kê PR mở, issue và nhánh đang sửa cùng file (gh pr list --search, gh issue list --search), dựng trên main mới nhất (§8 bước 0). Việc không tầm thường: chạy /bs:spec trước (CLAUDE.md §10); diff lớn: /bs:review trước khi commit.
Không thiết kế màn hình (CLAUDE.md §8 «No session designs screens»): chỉ port 1:1 bảng thiết kế của owner — mở bảng theo skill bs-design-canvas (bản sao plans/design-canvas/admin/project/<file>.dc.html), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Màn nào chưa có bảng thì ghi «⏸ chờ owner thiết kế» và chỉ làm backend + test. Không sửa canvas trừ chỗ prompt này cho phép đích danh.
Giá niêm yết CHƯA gồm VAT; thuê bao cloud VAT 10% (docs/notes/billing-pricing-spec.md §12.11, §12.13).
Bảng đối chiếu tính năng: docs/notes/feature-status.md — khi một tính năng đổi trạng thái, cập nhật dòng tương ứng trong cùng PR; bảng giá chỉ được hứa điều đã ✅.
Merge (CLAUDE.md §8 bước 9, owner 09/12/2026): PR tầng owner được phòng tự merge khi trên đúng head: CI xanh + review Opus đạt; PR có bảng dữ liệu (schema, migration, index), bảo mật (§2) hoặc tiền thì thêm review Fable đạt. Quyết định merge phải là khuyến nghị đã qua đề xuất → phản biện → chỉnh sửa → chọn lọc (các phương án: merge ngay · sửa trước · tách PR · chờ owner); chỉ merge khi «merge ngay» là khuyến nghị duy nhất còn lại, ghi các phương án và lý do loại vào thân PR hoặc comment. Merge bằng plans/tools/pr-merge.sh. Deploy prod vẫn cần owner OK từng bản; nâng phiên bản lớn (major) vẫn cần owner đồng ý trước (CLAUDE.md §1).
Mô hình (CLAUDE.md §10): opus cho schema/migration/§2/tiền/hiệu năng storefront; sonnet cho test, tài liệu theo spec rõ; haiku cho tìm kiếm, đo đạc. Mỗi PR một việc, ghi «Merge tier: …» trong thân PR.
Báo cáo: tiến độ và kết quả ghi bằng comment vào CHÍNH issue của việc (để các phòng khác và phiên điều phối đọc được, owner không phải chuyển lời). Không chờ owner duyệt (owner 09/12/2026: «Sau toàn bộ các lệnh thế này cho phép tự động chạy mà không cần chờ nhé, áp dụng toàn bộ project nhé.»): việc COUNCIL hay câu hỏi cho owner thì comment đề xuất + 1 khuyến nghị vào issue rồi làm luôn theo khuyến nghị; owner không đồng ý thì trả lời trong issue. Vẫn giữ: điều kiện merge (CLAUDE.md §8 bước 9), bí mật, lệnh deploy prod, lệnh git chỉ owner làm. Báo cáo cuối: danh sách đánh số; mỗi mục ghi việc đã làm, bằng chứng thật (lệnh + output pest/phpstan/pint, CI của PR), còn vướng gì. Tự rà lại theo vòng (đọc lại diff → chạy guardrails → sửa → chạy lại) cho tới khi xanh rồi mới báo.
```

Cập nhật: 09/12/2026 (lần 2: bỏ chờ owner duyệt; lần 3: phòng tự merge PR tầng owner sau review Opus, thêm Fable với bảng dữ liệu, bảo mật, tiền; lần 4: khớp §10.1, nâng major cần owner, Fable 5.2; lần 5: quyết định merge phải là khuyến nghị đã qua phản biện).
