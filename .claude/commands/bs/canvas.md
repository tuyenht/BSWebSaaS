---
description: Dò thay đổi trên canvas thiết kế của owner, mở việc cho đúng phòng (rẻ token, không sửa canvas)
---
Mục đích (owner 17/12/2026 10:35): thay đổi owner vẽ trên canvas tới tay phòng Claude Code mà owner không phải chuyển lời, và tốn ít token nhất. Lệnh chỉ ĐỌC canvas, không bao giờ sửa canvas.

1. Lấy danh sách tệp: Artifact `list_files` của canvas (slug trong skill `bs-design-canvas`). Chỉ giữ các tệp `project/*` không mang `of_type`, bỏ `project/_ds/*` và ảnh.
2. So `sha256` từng tệp với `plans/design-canvas/manifest.json` (`{"version": "...", "files": {"project/...": "sha"}}`; chưa có thì tạo từ bản sao hiện có rồi coi như không đổi). Không tệp nào đổi → ghi `version` mới vào manifest rồi dừng. Đây là đường thường gặp: một lệnh gọi, không tải tệp nào.
3. Có tệp đổi: tải đúng các tệp đó (Artifact `read_file` với `paths`, ≤ 32 tệp một lần), so với bản sao trong `plans/design-canvas/admin/project/` bằng `diff` (không đọc cả tệp vào ngữ cảnh; chỉ đọc phần diff). Giao bước so và tóm tắt cho tác tử `haiku`; phân loại khó thì `sonnet`.
4. Với mỗi bảng đổi, viết tóm tắt ≤ 10 dòng: chữ/trạng thái/luật nào đổi, ghi chú ngày trên bảng (dạng «dd/mm (anh)», «dd/mm:» hoặc «dd/mm (tự động, #n)») nếu có — không có ghi chú vẫn dò được vì so theo sha256, không nhờ owner ghi, và bản canvas mới.
   - Đã có việc trong `docs/handoff/*.md` hoặc issue đang mở nêu đúng bảng đó với bản canvas này hoặc mới hơn → chỉ comment «đã thấy, thuộc <việc>» nếu cần, không mở việc mới.
   - Chưa có → mở issue «Canvas: <tên bảng> đổi <ngày>» kèm tóm tắt + diff rút gọn, gắn đúng một nhãn `phong:` theo bảng: màn quản trị/đăng nhập/tài khoản → `phong:Design`; giá, gói, thanh toán, khuyến mại → `phong:TT`; tích hợp, theo dõi, đồng ý cookie, chuyển website → `phong:TT2`; đăng ký, An Vinh, văn bản, tuyển dụng → `phong:TT3`; không rõ → `phong:Design` và ghi lý do.
5. Cập nhật bản sao + manifest sau khi đã mở/ghi việc (không cập nhật trước, để lần chạy hỏng còn thấy thay đổi).
6. Báo một dòng: «Canvas bản X: N bảng đổi, mở #…» hoặc «Canvas không đổi».

Không làm: sửa canvas, tải toàn bộ canvas, đọc bảng không đổi, port thay phòng nhận việc.
