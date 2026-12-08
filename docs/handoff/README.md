# Giao việc cho 4 phòng Claude Code BSWebSaaS

Mỗi phòng chỉ gõ một lệnh; gõ lại sau mỗi lần owner merge hoặc duyệt:

| Phòng | Lệnh | Việc (theo thứ tự) |
|---|---|---|
| BSWebSaaS-TT | `/bs:phong TT` | #1312 danh mục & bảng giá thật |
| BSWebSaaS-TT2 | `/bs:phong TT2` | #1387 tích hợp & theo dõi (đề xuất trước) |
| BSWebSaaS-TT3 | `/bs:phong TT3` | #1388 nghiệm thu An Vinh → #1381 Văn bản → #1383 dung lượng |
| BSWebSaaS-Design | `/bs:phong Design` | #1321 giao diện → port Giá & bán hàng + chọn gói → port Tích hợp |

- Lệnh tự ghép `chung.md` + file của phòng (đọc trên `origin/main`), tự kiểm điều kiện bắt đầu bằng lệnh git/gh ghi trong file, chọn việc kế tiếp, báo tiến độ bằng comment vào issue. Không việc nào đủ điều kiện thì comment «đang chờ: …» và dừng.
- Issue mang nhãn `phong:<tên>`: `gh issue list --label phong:TT3`.
- Owner chỉ cần: trả lời câu hỏi trong issue, merge PR «Merge tier: owner», rồi gõ lại lệnh của phòng.
- Phiên điều phối (claude.ai) sửa các file này khi giao việc mới; không phòng nào tự sửa file của phòng khác.
