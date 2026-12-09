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

