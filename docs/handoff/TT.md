# Phòng BSWebSaaS-TT

Chạy bằng `/bs:phong TT`. Lệnh đó đọc `docs/handoff/chung.md` + file này trên `origin/main` mới nhất, kiểm điều kiện từng việc theo đúng lệnh ghi dưới đây, rồi làm việc đầu tiên đủ điều kiện mà chưa xong.

## Việc 1. Danh mục bán hàng và bảng giá thật

- **Issue:** #1312 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay. (09/12: PR 1 #1395 đã merge → việc kế tiếp là PR 2.)
- **Xong khi:** từng PR theo bảng §13.6 của `docs/notes/billing-pricing-spec.md` đã merge. Mỗi PR: review Opus độc lập + Fable 5.2 (bảng dữ liệu/tiền) trên đúng head, CI xanh, phản biện các phương án merge (CLAUDE.md §8 bước 9) rồi phòng tự merge; không mở PR kế khi PR trước chưa merge.

```
Nhiệm vụ: hiện thực danh mục bán hàng theo docs/notes/billing-pricing-spec.md (PR #1333 đã merge; owner duyệt lược đồ ở §13.8 mục 1 và §12.13). Làm đúng **kế hoạch PR §13.6, mỗi PR một việc** (PR 1 = #1395 đã merge 09/12). Mỗi lượt /bs:phong: PR đang mở thì đưa nó tới merge; PR trước đã merge thì mở ngay PR kế tiếp trong bảng, không chờ owner và không chờ deploy prod. Nội dung: billing_items / billing_item_prices (giá TRƯỚC thuế, tax_code + vat_rate_bp theo dòng giá) / bản dịch / chi phí / gói = loại website + tính năng × số lượng, lịch đổi giá có ngày hiệu lực, giá sàn, lần thu lưu net_vnd + vat_vnd = amount_vnd.
Nguồn dữ liệu giá hiện hành: canvas project/ai-quota.js (PRICING.FEATS, PACKS, SERVICES, SVC_GROUPS, TRACE) — seeder lấy đúng các số này (gói: free 0, lpk 129.000, biz 299.000, ind 499.000, shop 649.000 sắp mở bán; tính năng và dịch vụ như file).
Các khóa còn «đề xuất» trong feature-status.md cần đăng ký: sections.*, contact.floating, tracking.integrations, forms.attachments, forms.cv, site.pages_max, trial.* (users.max đã có, làm mẫu cho kiểm thử chặn hạn mức).
Màn quản trị (phòng TT port, phòng Design chỉ đối chiếu sau khi merge): «Giá & bán hàng» (c-gia-va-ban-hang, có tab Dịch vụ thêm) trong PR 2; «Tạo website mới · chọn gói» (c-tao-website-chon-goi, bước xác nhận hiện Cộng trước VAT · VAT 10% · Phải trả; VietQR lấy số phải trả) trong PR 5.
Phân loại: lược đồ đã được duyệt — làm theo đúng spec. Chỉ khi phải lệch khỏi spec (thêm/bớt cột, bảng, index, đổi ngoại lệ D6 §12.7c) mới dừng và trình COUNCIL. Merge tier: owner.
Thứ tự đúng bảng §13.6 (PR 1 danh mục → PR 2 Action + port «Giá & bán hàng» → PR 3 sites.plan_id + Entitlement + khóa mới, trong đó site.pages_max chặn khi tạo trang riêng, bài viết và sản phẩm không tính → PR 4–6 thanh toán, AI → PR 7 trang /bang-gia → PR 8 contract). Cột «Review» của §13.6 ghi PR nào cần duyệt Opus + Fable: làm đúng như vậy.
```

## Việc 2. Giá bậc ngôn ngữ và 50.000 chữ dịch (owner 11/12/2026)

- **Issue:** #1312 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay, nhưng theo luật việc 1: không mở PR mới khi PR trước của #1312 chưa merge. Làm trong PR kế tiếp có đụng báo giá hoặc seeder, hoặc một PR nhỏ riêng ngay sau.
- **Xong khi:** báo giá máy chủ cho kết quả trùng canvas `PRICING.quote` ở các cấu hình có 0, 1, 2, 3 ngôn ngữ thêm (test); khóa grant dịch lần đầu 50.000 chữ; PR merge theo luật §8 bước 9.

```
Đọc docs/notes/billing-pricing-spec.md §13.11 và product-direction §4 (owner duyệt 11/12/2026 17:20). locales.extra: đơn vị đầu 199.000 ₫, từ đơn vị thứ hai 149.000 ₫/tháng (canvas project/ai-quota.js bản 1796984631-7d8a: priceNext + PRICING.featPrice). Cách lưu: dùng lại billing_discount_rules nếu biểu diễn được mà không đổi nghĩa luật giảm giá; phải thêm cột vào billing_item_prices thì comment COUNCIL vào #1312 rồi làm theo khuyến nghị. Test: giá gói tùy chỉnh và đơn mua thêm ngôn ngữ (thứ 1, 2, 3) trùng canvas; giá sàn không đổi. Dịch vụ «Chuyển và tối ưu website cũ» (spec §13.13: khởi tạo 1.990.000 ₫, trả năm miễn; trang 150k, bài 120k, sản phẩm 140k, bản ngôn ngữ thêm; giảm 10%/20% từ 50/200 mục; lưu giống «Đăng bài và sản phẩm»; đang sắp có) và mô tả mới của «Thiết kế giao diện riêng», «Tuyển dụng», «Thư viện tài liệu»: seeder lấy lại từ canvas khi tới bước dịch vụ.
```

## Việc 3. Chương trình và mã khuyến mại (owner 11/12/2026 19:51)

- **Issue:** #1487 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** việc 2 đã xong (đơn giá theo bậc có trước, khuyến mại áp lên giá đó); vẫn theo luật một PR #1312 mở tại một thời điểm.
- **Xong khi:** như mục «Xong khi» của #1487.

```
Làm issue #1487. Bước 1 COUNCIL: comment đề xuất lược đồ + 1 khuyến nghị vào #1487 rồi làm luôn (bảng D6 mới, tiền → PR tầng owner, review Opus + Fable 5.2). Dựa trên billing_checkouts, billing_discount_rules, subscriptions.commitment_months đã có; không dùng bảng coupons của cửa hàng khách. Màn hình chưa có bảng thiết kế: ghi «⏸ chờ owner thiết kế», chỉ làm Action, Policy, quy tắc, test. Áp được ngay chương trình «khách cũ của Bảo Sơn: ưu đãi khách cũ của Bảo Sơn cho «Chuyển và tối ưu website cũ»: miễn phí khởi tạo kể cả trả theo tháng + giảm 20% tiền nội dung (sau giảm theo số lượng), tới 30/06/2027 (owner 11/12 22:52)» bằng seeder hoặc lệnh có Audit.
```


## Việc 4. Chữ gói Dùng thử: xác minh email thay số điện thoại (owner 12/12/2026 23:52)

- **Issue:** #1312 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay; làm kèm PR đang mở chạm Bảng giá hoặc danh mục gói, không mở PR riêng chỉ để đổi chữ nếu chưa có chữ này trong mã.
- **Xong khi:** `git grep -n "xác minh số điện thoại\|phone verified" origin/main -- app lang resources database` không còn dòng nào nói về gói Dùng thử.

```
Canvas bản 1797094423-2ea5 đổi luật Dùng thử: «Mỗi người 1 website dùng thử, xác minh email» (en: «One trial website per person, email verified») trong project/ai-quota.js (PACKS free.rules/rulesEn) và câu hỏi đáp trên project/c-bang-gia-cong-khai.dc.html. Khi port Bảng giá, câu hỏi đáp hoặc chữ gói Dùng thử, dùng chữ mới; lang/*.json giữ đủ khóa theo en.json. Luồng đăng ký là TT3 Việc 10, không làm ở đây.
```

## Việc 5. Port các bảng canvas vẽ ngày 18/12 (owner 18/12/2026 17:06)

- **Issue:** #1816, #1784, #1796, #1820 (báo cáo bằng comment vào từng issue)
- **Điều kiện bắt đầu:** ngay; port theo bản canvas mới nhất (`chung.md`).
- **Xong khi:** mỗi issue có PR đã merge theo đúng tầng, hoặc comment ghi rõ đang chờ gì.

```
Thứ tự: 1) #1816 — PR #1817 đang mở (chấm chuyển ảnh ≥ 3:1, website khách + trình dựng; session tier): cập nhật theo main, CI xanh, merge. 2) #1784 + #1796 — gộp vào PR #1785 (hết phiên: «Xoá chữ và thoát», bước hỏi lại, trạng thái «không hỏi được máy chủ», thông báo errors.warn.wiped trên màn đăng nhập); §2 → tầng owner (Opus + Fable 5.2). 3) #1820 — dải gói Dùng thử ở bảng 16 (đã hết 50/50; mức 45/50 cần TrialLeadMails trả số đã gửi). Thứ tự dải ở đầu danh sách: dải gói trên, dải Thư rác (#1818, phòng TT3) dưới.
```
