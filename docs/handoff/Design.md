# Phòng BSWebSaaS-Design

Chạy bằng `/bs:phong Design`. Lệnh đó đọc `docs/handoff/chung.md` + file này trên `origin/main` mới nhất, kiểm điều kiện từng việc theo đúng lệnh ghi dưới đây, rồi làm việc đầu tiên đủ điều kiện mà chưa xong.

## Việc 1. Phần giao diện của danh sách lệch thiết kế

- **Issue:** #1321 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** mọi dòng giao diện trong #1321 có PR đã merge hoặc ghi rõ lý do chờ. (09/12: phòng Design đã kết luận mục 1.22 khớp bảng — việc 1 xong.)

```
Nhiệm vụ: port 1:1 các bảng canvas của owner thành Blade/Livewire, theo CLAUDE.md §8 «Design leads, backend follows» và .claude/rules/design-canvas.md. Mở bảng qua skill bs-design-canvas (bản sao plans/design-canvas/admin/project/), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Không tự thiết kế, không bớt trạng thái của bảng; bảng thiếu trạng thái thì ghi vào issue và hỏi owner. Mỗi PR kèm ảnh chụp so với canvas + bằng chứng admin preview/axe/contrast (CLAUDE.md §6 Tier 2).
Phạm vi: các dòng giao diện của #1321.
```

## Việc 2. Giao diện 3 mục #1321 có ích cho An Vinh

- **Issue:** #1321 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay; riêng mục 2.9 (404) khi `gh api repos/tuyenht/BSWebSaaS/pulls/1367 --jq .merged` trả true.
- **Xong khi:** 3 mục có PR merge; phần máy chủ (nếu cần) phối hợp với TT3 qua comment #1321.

```
Nhiệm vụ: port 1:1 các bảng canvas của owner thành Blade/Livewire, theo CLAUDE.md §8 «Design leads, backend follows» và .claude/rules/design-canvas.md. Mở bảng qua skill bs-design-canvas (bản sao plans/design-canvas/admin/project/), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Không tự thiết kế, không bớt trạng thái của bảng; bảng thiếu trạng thái thì ghi vào issue và hỏi owner. Mỗi PR kèm ảnh chụp so với canvas + bằng chứng admin preview/axe/contrast (CLAUDE.md §6 Tier 2).
Phạm vi (theo báo cáo TT3 ở #1388, phần backend của #1321): 1.24 ô chọn «ảnh chia sẻ» riêng cho từng bài (cột og_image_id đã có, không cần migration); 2.9 trang 404 có ô tìm và gợi ý (đợi #1367); tùy chọn video (lặp, thanh điều khiển, tỷ lệ). Mục 1.22 đã kết luận khớp bảng, không sửa.
```

## Việc 3. Port «Giá & bán hàng» và «Tạo website mới · chọn gói»

- **Issue:** #1312 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `git grep -lq SavePlanComposition origin/main -- app` thành công (PR 2 backend của #1312 đã merge).
- **Xong khi:** 2 màn chạy trên dữ liệu thật, khớp bảng project/c-gia-va-ban-hang.dc.html và project/c-tao-website-chon-goi.dc.html (bước xác nhận: Cộng trước VAT · VAT 10% · Phải trả).

```
Nhiệm vụ: port 1:1 các bảng canvas của owner thành Blade/Livewire, theo CLAUDE.md §8 «Design leads, backend follows» và .claude/rules/design-canvas.md. Mở bảng qua skill bs-design-canvas (bản sao plans/design-canvas/admin/project/), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Không tự thiết kế, không bớt trạng thái của bảng; bảng thiếu trạng thái thì ghi vào issue và hỏi owner. Mỗi PR kèm ảnh chụp so với canvas + bằng chứng admin preview/axe/contrast (CLAUDE.md §6 Tier 2).
Phạm vi: 2 màn nêu ở tiêu đề. Bảng giá công khai (project/c-bang-gia-cong-khai.dc.html) là PR 7 của #1312, làm sau cùng.
```

## Việc 4. Port «Tích hợp & Theo dõi»

- **Issue:** #1387 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `git grep -lq site_integrations origin/main -- database/migrations` thành công (bảng dữ liệu của TT2 đã merge).
- **Xong khi:** màn khớp bảng project/c-integrations-panel.dc.html, ghi đúng Luật 91/2025/QH15 + Nghị định 356/2025/NĐ-CP.

```
Nhiệm vụ: port 1:1 các bảng canvas của owner thành Blade/Livewire, theo CLAUDE.md §8 «Design leads, backend follows» và .claude/rules/design-canvas.md. Mở bảng qua skill bs-design-canvas (bản sao plans/design-canvas/admin/project/), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Không tự thiết kế, không bớt trạng thái của bảng; bảng thiếu trạng thái thì ghi vào issue và hỏi owner. Mỗi PR kèm ảnh chụp so với canvas + bằng chứng admin preview/axe/contrast (CLAUDE.md §6 Tier 2).
Phạm vi: màn Cài đặt › Tích hợp & Theo dõi.
```

