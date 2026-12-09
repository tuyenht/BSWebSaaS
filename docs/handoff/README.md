# Giao việc cho 4 phòng Claude Code BSWebSaaS

## Cài một lần (vì cây làm việc dùng chung có thể đang ở nhánh khác, chưa có file lệnh)

Trong một phòng bất kỳ, gửi nguyên câu:

> Cài lệnh dùng chung cho mọi phòng, không đổi cây làm việc: tạo file `~/.claude/commands/bs/phong.md` với nội dung đúng như mục «Lệnh cài ở máy» trong `git show origin/main:docs/handoff/README.md`, rồi báo đường dẫn file.

Sau đó mỗi phòng mở lại (hoặc `/clear`) để thấy lệnh `/bs:phong`. File ở máy chỉ là lệnh chuyển tiếp: luôn đọc bản mới nhất `origin/main:.claude/commands/bs/phong.md`, nên phiên điều phối sửa quy trình thì các phòng nhận ngay, không cài lại.

**Tự chạy:** phòng nào đã có lịch kiểm việc định kỳ (vd 30 phút) thì gửi: «Thêm vào lịch kiểm việc định kỳ của phòng bước: chạy `/bs:phong <tên phòng>`; nếu lần trước đang chờ owner thì chỉ kiểm lại điều kiện, không comment lặp.»

### Lệnh cài ở máy

```
---
description: Phòng Claude Code nhận việc trong docs/handoff (TT, TT2, TT3, Design)
argument-hint: <TT|TT2|TT3|Design>
---
Chạy `git fetch origin`, đọc `git show origin/main:.claude/commands/bs/phong.md` và làm đúng theo nội dung đó, với $ARGUMENTS là tên phòng: $ARGUMENTS
```

## Chạy hằng ngày

Mỗi phòng chỉ gõ một lệnh; gõ lại sau mỗi lần owner merge hoặc duyệt:

| Phòng | Lệnh | Việc (theo thứ tự) |
|---|---|---|
| BSWebSaaS-TT | `/bs:phong TT` | #1312 danh mục & bảng giá thật |
| BSWebSaaS-TT2 | `/bs:phong TT2` | #1387 tích hợp & theo dõi (đề xuất trước) |
| BSWebSaaS-TT3 | `/bs:phong TT3` | #1388 nghiệm thu An Vinh (xong) → #1393 email qua hàng đợi → thư xác nhận khách → #1394 Excel → #1391 dịch AI sản phẩm → #1392 ảnh 768 → form ứng tuyển → #1381 Văn bản → #1383 dung lượng |
| BSWebSaaS-Design | `/bs:phong Design` | #1321 (1.22 xong) → dọn 17 PR cũ chờ merge → 3 mục #1321 cho An Vinh → port Giá & bán hàng + chọn gói → port Tích hợp |

- Lệnh tự ghép `chung.md` + file của phòng (đọc trên `origin/main`), tự kiểm điều kiện bắt đầu bằng lệnh git/gh ghi trong file, chọn việc kế tiếp, báo tiến độ bằng comment vào issue. Không việc nào đủ điều kiện thì comment «đang chờ: …» và dừng.
- Issue mang nhãn `phong:<tên>`: `gh issue list --label phong:TT3`.
- Owner chỉ cần: trả lời câu hỏi trong issue, OK lệnh deploy prod từng bản, rồi gõ lại lệnh của phòng. PR tầng owner do phòng tự merge khi đủ điều kiện ở CLAUDE.md §8 bước 9 (CI xanh + review Opus, thêm Fable với bảng dữ liệu, bảo mật, tiền).
- Phiên điều phối (claude.ai) sửa các file này khi giao việc mới; không phòng nào tự sửa file của phòng khác.
