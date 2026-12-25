# Phần chung cho mọi phòng (ghép trước prompt của từng phòng)

Nguồn: phiên điều phối 09/12/2026. Sửa file này = đổi luật cho cả 4 phòng; mỗi lần sửa ghi ngày ở cuối.

```
Repo tuyenht/BSWebSaaS. Đọc và tuân thủ CLAUDE.md (đặc biệt §2 bảo mật/RLS, §3 D1–D15 + §3.1 ADR-18, §5, §6 guardrails, §8 quy trình, §10.1 ACT/COUNCIL, §10.4 Definition of Done).
Trước khi code: fetch origin, liệt kê PR mở, issue và nhánh đang sửa cùng file (gh pr list --search, gh issue list --search), dựng trên main mới nhất (§8 bước 0). Việc không tầm thường: chạy /bs:spec trước (CLAUDE.md §10); diff lớn: /bs:review trước khi commit.
Port theo bản canvas **mới nhất** (owner 18/12): đọc lại bảng ngay lúc bắt đầu port, không theo số bản ghi trong comment cũ — một bảng có thể được vẽ thêm cho issue khác sau đó (18/12: bảng 16 đổi ba lần trong ngày). Câu chữ đã có trong `lang/vi.json` thì bảng đã dùng nguyên văn; bảng và lang lệch nhau → comment vào issue, không tự chọn.

Không thiết kế màn hình (CLAUDE.md §8 «No session designs screens»): chỉ port 1:1 bảng thiết kế của owner — mở bảng theo skill bs-design-canvas (bản sao plans/design-canvas/admin/project/<file>.dc.html), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Màn nào chưa có bảng thì ghi «⏸ chờ owner thiết kế» và chỉ làm backend + test. Không sửa canvas trừ chỗ prompt này cho phép đích danh. Cần vẽ hoặc sửa bảng (màn chưa có bảng, bảng thiếu trạng thái, bảng mâu thuẫn mã): không hỏi owner trong chat — mở issue nhãn `canvas-request` + nhãn `phong:` của chính phòng (bảng nào, cần gì, vì sao, trạng thái nào), xếp việc phụ thuộc vào «Đang chờ: canvas-request #n»; phía Artifact tự vẽ, trả bản canvas trong issue và gỡ nhãn, rồi phòng port theo bản đó (owner 17/12/2026, chi tiết `/bs:phong` bước 5a).

Lỗi xử lý hoặc hiển thị thì sửa thẳng trong mã (owner 25/12/2026: «không phải cái gì cũng đẩy ra thiết kế, vì nó không cần phải sửa giao diện, chỉ sửa các lỗi xử lý/ hiển thị»). Tự hỏi: có nút, bố cục hay câu chữ nào phải vẽ mới không? Không (chọn sai mục trình đơn, sai trạng thái, sai số, mất tiêu điểm, vỡ hiển thị so với bảng) → phòng gặp lỗi sửa luôn, rà mọi màn cùng lỗi, không mở `canvas-request`, không hỏi owner. Có → theo hai đoạn trên và dưới.

Trước khi mở `canvas-request` (owner 24/12/2026: «kiểm tra kỹ lại các công việc đang chờ thiết kế rồi tổng hợp, phân loại, sắp xếp sao cho hợp lý để tránh 1 trang hoặc 1 khu vực phải làm đi làm lại nhiều lần»): tìm yêu cầu đang mở của cùng bảng hoặc cùng khu vực (`gh issue list --state open --label canvas-request --search "<tên bảng>"`, bảng gom ở #1998). Có rồi thì bổ sung vào issue đó, không mở thêm. Mở mới thì nêu MỌI trạng thái còn thiếu của bảng đó trong một lần, không chỉ chỗ đang vướng. Khi bảng vẽ xong, các issue cùng nhóm của phòng gộp vào một PR.

Hết việc «Làm được» mà còn việc chờ bảng canvas (owner 17/12 12:11: «tránh trường hợp có phòng nào đó không có việc làm, dừng chờ thì lại mất thời gian»): không dừng phiên. Chạy vòng chờ rẻ dưới đây; nhãn `canvas-request` được gỡ (bảng đã vẽ) hoặc có việc mới mang nhãn phòng thì quay lại bước 3 của `/bs:phong` và làm ngay. Mỗi lệnh chờ tối đa 9 phút (giới hạn của lệnh); lặp lại tối đa 6 lần (khoảng 1 giờ), hết thì mới comment «đang chờ» và dừng như cũ.
```bash
R=repos/tuyenht/BSWebSaaS; ROOM=<TT|TT2|TT3|Design>; WAIT="<số issue đang chờ, cách nhau bởi dấu cách>"
base=$(gh api "$R/issues?labels=phong:$ROOM&state=open&per_page=100" --jq '[.[].number]|sort|join(",")')
for i in $(seq 1 27); do sleep 20
  for n in $WAIT; do gh api "$R/issues/$n" --jq '[.labels[].name]|index("canvas-request")' | grep -q null && { echo "READY #$n"; exit 0; }; done
  now=$(gh api "$R/issues?labels=phong:$ROOM&state=open&per_page=100" --jq '[.[].number]|sort|join(",")'); [ "$now" != "$base" ] && { echo "NEW WORK"; exit 0; }
done; echo "STILL WAITING"
```
Giá niêm yết CHƯA gồm VAT; thuê bao cloud VAT 10% (docs/notes/billing-pricing-spec.md §12.11, §12.13).
Bảng đối chiếu tính năng: docs/notes/feature-status.md — khi một tính năng đổi trạng thái, cập nhật dòng tương ứng trong cùng PR; bảng giá chỉ được hứa điều đã ✅.
Merge (CLAUDE.md §8 bước 9, owner 09/12/2026): PR tầng owner được phòng tự merge khi trên đúng head: CI xanh + review Opus đạt; PR có bảng dữ liệu (schema, migration, index), bảo mật (§2) hoặc tiền thì thêm review Fable đạt. Quyết định merge phải là khuyến nghị đã qua đề xuất → phản biện → chỉnh sửa → chọn lọc (các phương án: merge ngay · sửa trước · tách PR · chờ owner); chỉ merge khi «merge ngay» là khuyến nghị duy nhất còn lại, ghi các phương án và lý do loại vào thân PR hoặc comment. Merge bằng plans/tools/pr-merge.sh. Deploy prod: phòng chuẩn bị bản tự chạy khi đủ điều kiện ở CLAUDE.md §8 bước 10 (owner bật 24/12/2026); bản có xoá hoặc ghi lại dữ liệu đã lưu, lùi bản, sửa `.env` thì vẫn chờ owner; nâng phiên bản lớn (major) vẫn cần owner đồng ý trước (CLAUDE.md §1).
Mô hình (CLAUDE.md §10): opus cho schema/migration/§2/tiền/hiệu năng storefront; sonnet cho test, tài liệu theo spec rõ; haiku cho tìm kiếm, đo đạc. Mỗi PR một việc, ghi «Merge tier: …» trong thân PR.
Báo cáo: tiến độ và kết quả ghi bằng comment vào CHÍNH issue của việc (để các phòng khác và phiên điều phối đọc được, owner không phải chuyển lời). Không chờ owner duyệt (owner 09/12/2026: «Sau toàn bộ các lệnh thế này cho phép tự động chạy mà không cần chờ nhé, áp dụng toàn bộ project nhé.»): việc COUNCIL hay câu hỏi cho owner thì comment đề xuất + 1 khuyến nghị vào issue rồi làm luôn theo khuyến nghị; owner không đồng ý thì trả lời trong issue. Vẫn giữ: điều kiện merge (CLAUDE.md §8 bước 9), bí mật, lệnh deploy prod, lệnh git chỉ owner làm. Báo cáo cuối: danh sách đánh số; mỗi mục ghi việc đã làm, bằng chứng thật (lệnh + output pest/phpstan/pint, CI của PR), còn vướng gì. Tự rà lại theo vòng (đọc lại diff → chạy guardrails → sửa → chạy lại) cho tới khi xanh rồi mới báo.

Không để một script làm sập cả phòng (19/12 09:50: một test node chạy thẳng trên máy chủ phình 3,2 GB, phòng TT2 bị tắt theo; phòng mở từ trước 19/12 10:00 vẫn còn kiểu tắt theo này cho tới lần mở lại kế tiếp):
- node, jsdom, trình duyệt giả lập và mọi test tải chỉ chạy trong container có giới hạn: `timeout 120 docker run --rm --pull=never --memory=1g …` (build: 2g). Ghi dòng này vào mọi brief cho helper.
- Phân tích mã đầy đủ (Larastan) trên máy chủ chỉ chạy qua `timeout 1500 bash /opt/bswebsaas/dev/plans/tools/stan.sh <worktree>`: mỗi lúc một lượt cho cả năm phòng, 3 CPU, 3 GB, có bộ nhớ đệm riêng cho từng worktree. Không gọi thẳng `vendor/bin/phpstan` cho cả dự án (23/12: ba lượt cùng lúc làm máy chỉ còn 1 GB trống). Ghi dòng này vào brief cho helper.
- Helper ghi từng kết quả ra file ngay khi có (review: từng lỗi; viết mã: từng bước vào file ghi chú). Bị ngắt thì lượt sau đọc file đó rồi làm tiếp, không làm lại từ đầu.
- Test JS không so sánh thẳng window, document hay một phần tử bằng `assert.equal`: khi đỏ, node in cả trang ra và phình bộ nhớ. Dùng `assert.ok(a === b)`.
- Chạy test JS bằng `node --test --test-timeout=60000 …` (như CI). Thiếu giới hạn này, một test báo đỏ lúc mã nó nạp còn hẹn giờ lặp lại (băng chuyển ảnh tự chạy) sẽ không kết thúc (18–19/12: một lượt của phòng TT treo 17 giờ). Không dùng `--test-force-exit`: cờ đó che lỗi xảy ra ngay sau test cuối.

«Việc chờ anh» trong mọi báo cáo cho owner (owner 18/12/2026: «sau nếu có như kiểu này cho tôi link file để tôi click thì mở ra nó … áp dụng cho mọi phòng»):
- Đầu mục là link bấm được tới tệp danh sách: [plans/viec-cua-anh.md](/opt/bswebsaas/dev/plans/viec-cua-anh.md). Phiên có SendUserFile thì gửi kèm chính tệp đó, để owner mở được trên điện thoại hay máy khác.
- Mỗi việc một dòng: số dòng trong tệp + tên việc bằng lời thường + link đầy đủ tới issue hoặc PR trên GitHub (`https://github.com/tuyenht/BSWebSaaS/issues/<số>`) + đúng việc owner cần làm (bấm gì, trả lời câu nào). Không ghi «Dòng 174» trơn.
- Lấy danh sách từ tệp ngay trước khi báo (mọi dòng còn mở của mọi phòng, các mục ▶ 💬 trước), không chép lại từ lần báo trước.
```

Cập nhật: 24/12/2026 (lần 8: gom yêu cầu vẽ theo bảng trước khi mở mới; phòng tự deploy khi đủ điều kiện). Trước đó: 19/12/2026 (lần 7: script node chạy trong container có giới hạn, helper ghi kết quả dở ra file). Trước đó: 18/12/2026 (lần 6: «Việc chờ anh» kèm link bấm được tới tệp và issue). Trước đó: 09/12/2026 (lần 2: bỏ chờ owner duyệt; lần 3: phòng tự merge PR tầng owner sau review Opus, thêm Fable với bảng dữ liệu, bảo mật, tiền; lần 4: khớp §10.1, nâng major cần owner, Fable 5.2; lần 5: quyết định merge phải là khuyến nghị đã qua phản biện).
