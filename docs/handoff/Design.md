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

## Việc 2. Dọn hàng đợi PR cũ đang chờ merge

- **Issue:** #1321 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** mỗi PR trong danh sách dưới đã merge, hoặc có comment ghi rõ vì sao chưa (đỏ CI, xung đột, chờ owner) và việc kế tiếp.

```
Owner 09/12/2026 cho phòng tự merge PR tầng owner theo CLAUDE.md §8 bước 9 (review Opus độc lập trên đúng head; thêm Fable 5.2 khi có bảng dữ liệu, bảo mật §2 hoặc tiền; CI xanh; cập nhật theo main; phản biện các phương án merge và chỉ merge khi «merge ngay» là khuyến nghị duy nhất còn lại; ghi các review vào thân PR).
Danh sách, làm lần lượt, mỗi lần một PR (cập nhật theo main → chờ CI → review → merge):
 1. #1323 (màu chữ thương hiệu 4.5:1 — đóng #1320; sau đó báo TT3 đo lại trang bài viết)
 2. Lô sửa lỗi P0 quản trị: #1330, #1335, #1349, #1351, #1356, #1357, #1360, #1361, #1362, #1363, #1366, #1367 (đối chiếu từng PR với bảng canvas trong review)
 3. #1324 (tốc độ danh sách bài, trang), #1274 (thẻ «Tính năng» ở chi tiết website), #1380 (CI chạy 7 phần)
 4. #1269 (FrankenPHP 1.13.6 → 1.14.1, bản minor: đọc changelog, chạy cả bộ test + cwv; đây là ảnh runtime nên cần Fable)
KHÔNG đụng: #1395 (phòng TT), #1400 và #1402 (phòng TT2) — phòng tạo PR tự merge; các PR nháp #1176, #1182, #1194, #1197, #1199.
```

## Việc 3. Giao diện 3 mục #1321 có ích cho An Vinh

- **Issue:** #1321 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay; riêng mục 2.9 (404) khi `gh api repos/tuyenht/BSWebSaaS/pulls/1367 --jq .merged` trả true.
- **Xong khi:** 3 mục có PR merge; phần máy chủ (nếu cần) phối hợp với TT3 qua comment #1321.

```
Nhiệm vụ: port 1:1 các bảng canvas của owner thành Blade/Livewire, theo CLAUDE.md §8 «Design leads, backend follows» và .claude/rules/design-canvas.md. Mở bảng qua skill bs-design-canvas (bản sao plans/design-canvas/admin/project/), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Không tự thiết kế, không bớt trạng thái của bảng; bảng thiếu trạng thái thì ghi vào issue và hỏi owner. Mỗi PR kèm ảnh chụp so với canvas + bằng chứng admin preview/axe/contrast (CLAUDE.md §6 Tier 2).
Phạm vi (theo báo cáo TT3 ở #1388, phần backend của #1321): 1.24 ô chọn «ảnh chia sẻ» riêng cho từng bài (cột og_image_id đã có, không cần migration); 2.9 trang 404 có ô tìm và gợi ý (đợi #1367); tùy chọn video (lặp, thanh điều khiển, tỷ lệ). Mục 1.22 đã kết luận khớp bảng, không sửa.
```

## Việc 4. Port «Giá & bán hàng» và «Tạo website mới · chọn gói»

- **Issue:** #1312 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `git grep -lq SavePlanComposition origin/main -- app` thành công (PR 2 backend của #1312 đã merge).
- **Xong khi:** 2 màn chạy trên dữ liệu thật, khớp bảng project/c-gia-va-ban-hang.dc.html và project/c-tao-website-chon-goi.dc.html (bước xác nhận: Cộng trước VAT · VAT 10% · Phải trả).

```
Nhiệm vụ: port 1:1 các bảng canvas của owner thành Blade/Livewire, theo CLAUDE.md §8 «Design leads, backend follows» và .claude/rules/design-canvas.md. Mở bảng qua skill bs-design-canvas (bản sao plans/design-canvas/admin/project/), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Không tự thiết kế, không bớt trạng thái của bảng; bảng thiếu trạng thái thì ghi vào issue và hỏi owner. Mỗi PR kèm ảnh chụp so với canvas + bằng chứng admin preview/axe/contrast (CLAUDE.md §6 Tier 2).
Phạm vi: 2 màn nêu ở tiêu đề. Bảng giá công khai (project/c-bang-gia-cong-khai.dc.html) là PR 7 của #1312, làm sau cùng.
```

## Việc 5. Port «Tích hợp & Theo dõi»

- **Issue:** #1387 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `git grep -lq site_integrations origin/main -- database/migrations` thành công (bảng dữ liệu của TT2 đã merge).
- **Xong khi:** màn khớp bảng project/c-integrations-panel.dc.html, ghi đúng Luật 91/2025/QH15 + Nghị định 356/2025/NĐ-CP.

```
Nhiệm vụ: port 1:1 các bảng canvas của owner thành Blade/Livewire, theo CLAUDE.md §8 «Design leads, backend follows» và .claude/rules/design-canvas.md. Mở bảng qua skill bs-design-canvas (bản sao plans/design-canvas/admin/project/), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Không tự thiết kế, không bớt trạng thái của bảng; bảng thiếu trạng thái thì ghi vào issue và hỏi owner. Mỗi PR kèm ảnh chụp so với canvas + bằng chứng admin preview/axe/contrast (CLAUDE.md §6 Tier 2).
Phạm vi: màn Cài đặt › Tích hợp & Theo dõi.
```

