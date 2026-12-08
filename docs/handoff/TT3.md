# Phòng BSWebSaaS-TT3

Chạy bằng `/bs:phong TT3`. Lệnh đó đọc `docs/handoff/chung.md` + file này trên `origin/main` mới nhất, kiểm điều kiện từng việc theo đúng lệnh ghi dưới đây, rồi làm việc đầu tiên đủ điều kiện mà chưa xong.

## Việc 1. Nghiệm thu website An Vinh

- **Issue:** #1388 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** đã comment báo cáo cuối vào #1388 (bảng vấn đề + số đo) và các PR session tier đã merge; #1320 đã xử lý.

```
Nhiệm vụ: rà toàn diện website An Vinh (site thật đầu tiên) để đảm bảo chạy tốt, quản trị đủ, nhanh nhất, dễ theo dõi chuyển đổi và tương tác khách — owner ưu tiên việc này trước các màn hình chờ thiết kế.
Địa chỉ website: front-end hiện tại av1.baoson.net (nếu An Vinh đã có tên miền chính thức đang chạy thì dùng tên miền đó, ghi rõ đã đo trên địa chỉ nào). Gộp 2 issue P0 đang mở: #1320 (trang chi tiết bài viết: hỗ trợ tiếp cận 97 → sửa và thêm vào cổng cwv) và phần backend của #1321 (phần giao diện thuộc phòng Design). Làm: (a) đo các trang chính (trang chủ, sản phẩm, danh mục, tin tức, liên hệ, báo giá): node scripts/storefront/seo-audit.mjs <url>; tap-check (scripts/storefront/tap-check.mjs, cần --chrome, chạy trong container dự án — không cài gì lên host, CLAUDE.md §7); Lighthouse/axe lấy từ job cwv của CI (in «Print Lighthouse measurements»), trang ngoài bộ đo sẵn thì đo thêm và dán số; (b) đối chiếu từng tính năng An Vinh dùng (Website doanh nghiệp + Sản phẩm + Tuyển dụng + Nhận báo giá kèm tệp + 3 ngôn ngữ) với feature-status.md — cái nào «một phần» thì nêu việc cụ thể để thành ✅; (c) luồng khách: bấm gọi/Zalo, gửi báo giá kèm tệp CAD, thư báo, hộp thư khách, tải Excel — chạy thử đầu cuối trên dev (không gửi biểu mẫu thử lên website thật của khách); (d) quản trị: soạn bài/sản phẩm/bản dịch AI, duyệt, menu, chuyển hướng.
Không ssh/không đụng prod; bước cần server thì mở issue nhãn server-task (CLAUDE.md §8 bước 8).
Báo cáo: bảng vấn đề xếp theo mức ảnh hưởng tới khách (tốc độ, chuyển đổi, SEO, quản trị), mỗi dòng có bằng chứng đo và PR sửa (session tier nếu không đụng migration/§2) hoặc issue.
```

## Việc 2. Mục «Văn bản»

- **Issue:** #1381 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** việc 1 đã xong VÀ `git grep -lq "create('billing_items'" origin/main -- database/migrations` thành công (PR 1 của #1312 đã merge, tránh trùng số tầng migration).
- **Xong khi:** PR migration + test xanh đã merge (owner merge); màn hình ghi «⏸ chờ owner thiết kế».

```
Nhiệm vụ: làm phần dữ liệu + chức năng của issue #1381: bảng phụ legal_document_details (entry_id PK/FK CASCADE, site_id + RLS FORCE fail-closed, doc_number citext, issued_on date, issuer citext, timestamptz), index (site_id, issued_on DESC, entry_id), (site_id, issuer, issued_on DESC, entry_id), UNIQUE (site_id, issuer, doc_number, năm của issued_on) — dùng biểu thức hoặc cột sinh issued_year; kiểm bằng test migration rằng biểu thức IMMUTABLE trên PostgreSQL 17 — báo trùng bằng lời thường «Đã có văn bản số … của … ban hành năm …»; số hiệu vào entry_search_words; mục nội dung riêng «Văn bản» (content_section) bật/tắt theo khóa sections.legal_documents (nếu prompt 1 chưa đăng ký khóa này thì đăng ký trong PR này và báo lại để tránh trùng); Policy theo quyền mục; tắt khóa thì ẩn mục, giữ dữ liệu.
Kiểm thử: RLS cô lập A/B, Query Budget danh sách (keyset), trùng số hiệu cùng/khác năm, tìm số hiệu có/không dấu, tắt khóa.
Màn hình: chưa có bảng thiết kế → «⏸ chờ owner thiết kế», không tự dựng UI. Merge tier: owner (migration).
```

## Việc 3. Dung lượng lưu trữ tính cả nội dung

- **Issue:** #1383 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `git grep -lq legal_document_details origin/main -- database/migrations` thành công (việc 2 đã merge).
- **Xong khi:** owner đã duyệt bảng đếm + cách chặn; PR merge.

```
Nhiệm vụ: làm theo issue #1383: bộ đếm theo site_id (media_bytes + content_bytes), cộng/trừ nguyên tử trong cùng giao dịch ghi (UPDATE … SET x = x + ?), lệnh storage:reconcile hằng đêm theo lô keyset, khi vượt media.storage_mb: chặn tải tệp mới bằng thông báo lời thường; KHÔNG chặn lưu chữ (chữ < 1% dung lượng, chặn sẽ làm khách không sửa được bài) — đây là điều chỉnh so với issue, ghi rõ trong COUNCIL để owner duyệt; email báo ở 80% và 95%. Trình COUNCIL phần bảng (D6 hay tenant+RLS) và điểm nóng ghi đồng thời trước khi migration.
Kiểm thử: tạo/sửa/xóa mềm/xóa vĩnh viễn cộng trừ đúng, reconcile khớp, chặn đúng ngưỡng, không tăng Query Budget ở trang lưu, cô lập A/B. Merge tier: owner.
```

