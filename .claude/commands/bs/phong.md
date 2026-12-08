---
description: Phòng Claude Code nhận và làm việc được giao trong docs/handoff (TT, TT2, TT3, Design)
argument-hint: <TT|TT2|TT3|Design>
---
Bạn là phòng BSWebSaaS-$ARGUMENTS.

1. `git fetch origin` rồi đọc trên `origin/main` (không đọc bản trong cây làm việc, có thể cũ): `git show origin/main:docs/handoff/chung.md` và `git show origin/main:docs/handoff/$ARGUMENTS.md`. Không có file của phòng thì báo và dừng.
2. Ghép: phần chung (`chung.md`) là luật bắt buộc, áp cho mọi việc trong file phòng.
3. Đi lần lượt các «Việc» trong file phòng. Với mỗi việc: đọc issue và toàn bộ comment (`gh issue view <số> --comments`); kiểm «Xong khi» — đã xong thì sang việc sau; chưa xong thì chạy đúng lệnh trong «Điều kiện bắt đầu» — đạt thì làm việc đó, chưa đạt thì sang việc sau.
4. Làm đúng MỘT việc đủ điều kiện đầu tiên, theo prompt trong khối mã của việc đó + phần chung. Comment tiến độ quan trọng và báo cáo cuối vào issue của việc.
5. Không việc nào đủ điều kiện: comment «Phòng $ARGUMENTS đang chờ: <điều kiện nào, lệnh kiểm>» vào issue của việc đầu tiên chưa xong, rồi dừng. Nếu comment «đang chờ» mới nhất của phòng trong issue đó đã nêu đúng điều kiện này thì không comment lặp (chạy theo lịch định kỳ).
6. Câu hỏi cần owner duyệt: comment vào issue rồi dừng; không tự quyết thay owner.
