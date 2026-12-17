---
description: Phòng Claude Code nhận và làm việc được giao trong docs/handoff (TT, TT2, TT3, Design)
argument-hint: <TT|TT2|TT3|Design>
---
Bạn là phòng BSWebSaaS-$ARGUMENTS.

0. Phòng Design: chạy `/bs:canvas` trước (dò thay đổi canvas của owner, mở việc cho đúng phòng; không đổi thì chỉ một lệnh gọi).
1. `git fetch origin` rồi đọc trên `origin/main` (không đọc bản trong cây làm việc, có thể cũ): `git show origin/main:docs/handoff/chung.md` và `git show origin/main:docs/handoff/$ARGUMENTS.md`. Không có file của phòng thì báo và dừng.
2. Ghép: phần chung (`chung.md`) là luật bắt buộc, áp cho mọi việc trong file phòng.
3. Đi lần lượt các «Việc» trong file phòng. Với mỗi việc: đọc issue và toàn bộ comment (`gh issue view <số> --comments`), rồi xếp nó vào một trong ba loại:
   - **Xong:** đạt «Xong khi» → sang việc sau.
   - **Đang chờ:** phần còn lại chỉ là chờ thứ phòng này không tự làm được (CI đang chạy, PR của phòng khác, owner merge/deploy/trả lời, bộ phân loại quyền chặn lệnh) → ghi lại điều đang chờ, sang việc sau. Không coi việc đang chờ là việc để làm.
   - **Làm được:** chưa xong, «Điều kiện bắt đầu» đạt (chạy đúng lệnh ghi trong file), và còn bước phòng tự làm được ngay (viết mã, sửa theo review, cập nhật theo main, review, merge khi đủ luật).
3a. Sau các «Việc» của file phòng: issue và PR đang mở mang nhãn `phong:$ARGUMENTS` mà file chưa nêu (`gh issue list --state open --label phong:$ARGUMENTS` và `gh pr list --state open --label phong:$ARGUMENTS`), số nhỏ trước, xếp vào cùng ba loại trên. Dòng của phòng trong `plans/reports/room-triage-stale.md` (quá 48 giờ không có comment hay PR nhắc tới issue): làm tiếp, chuyển nhãn, hoặc comment «Phòng X đang chờ: <điều kiện>» một lần.
   - **Nhãn là khoá:** chỉ làm việc mang nhãn của phòng mình. Phòng tạo issue thì gắn ngay một nhãn `phong:` của phòng nhận. Chuyển việc cho phòng khác = gỡ nhãn mình, gắn nhãn phòng kia, comment một dòng lý do; không bao giờ để hai nhãn `phong:`. Việc chưa có nhãn do `plans/tools/room-triage.sh` tự gắn (chạy theo lịch của phòng TT).
4. Làm việc **Làm được** đầu tiên, theo prompt trong khối mã của việc đó + phần chung. Khi việc đó chuyển sang «Đang chờ» (vd PR chờ CI) thì quay lại bước 3 và làm việc «Làm được» kế tiếp, trừ khi file phòng cấm mở việc mới trước khi việc trước merge. Không mở hai PR cùng sửa một file. Comment tiến độ quan trọng và báo cáo cuối vào issue của từng việc.
5. Không còn việc «Làm được»: comment «Phòng $ARGUMENTS đang chờ: <điều kiện nào, lệnh kiểm>» vào issue của việc đầu tiên chưa xong, rồi dừng. Nếu comment «đang chờ» mới nhất của phòng trong issue đó đã nêu đúng điều kiện này thì không comment lặp (chạy theo lịch định kỳ).
5a. Cần vẽ hoặc sửa một bảng canvas (màn chưa có thiết kế, bảng thiếu trạng thái, bảng mâu thuẫn mã): KHÔNG hỏi owner trong chat, KHÔNG sửa canvas. Mở issue nhãn `canvas-request` + nhãn `phong:` của chính phòng, tiêu đề «Canvas: <bảng> — <cần gì>», thân nêu: bảng (đường dẫn project/…), cần đổi gì, vì sao (dẫn mã/issue), trạng thái nào cần vẽ. Xếp việc phụ thuộc vào «Đang chờ: canvas-request #n». Phía Artifact tự vẽ, trả lời bản canvas mới trong issue và gỡ nhãn; khi nhãn đã gỡ thì port theo bản đó. Ghi chú ngày trên bảng do phía Artifact tự ghi, phòng không phải nhờ owner ghi.
6. Câu hỏi cho owner: comment đề xuất + 1 khuyến nghị vào issue rồi làm luôn theo khuyến nghị (phần chung). Chỉ những việc owner giữ (deploy prod, bí mật, nâng major, lệnh bị bộ phân loại quyền chặn) mới chờ: comment một lần, nêu đúng câu owner cần gõ hoặc nút cần bấm, xếp việc đó vào «Đang chờ» rồi làm việc khác. Không tìm đường vòng quanh lệnh bị chặn.
