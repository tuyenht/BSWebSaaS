# Đối chiếu tính năng: canvas · mã · khóa tính tiền · bảng giá

Nguồn: `PRICING.TRACE` trong canvas `project/ai-quota.js` (artifact b61448fc…, bản 1796749606-512b). Kiểm trên `main` ngày 09/12/2026. Owner 09/12/2026 00:02: «theo dõi kỹ Admin Shell + Canvas + quản trị đã xây». Cập nhật bảng này mỗi khi một tính năng đổi trạng thái; bảng giá công khai chỉ được hứa điều có ✅, còn lại ghi «sắp có».

| Tính năng | Giá bán | Trạng thái | Thiết kế (canvas) | Mã trên main | Khóa tính tiền | Còn thiếu |
|---|---|---|---|---|---|---|
| Nút liên hệ nổi & thanh hỗ trợ: 12 kênh | mọi gói | ✅ đã chạy | c-floating-contact-panel | Admin FloatingContactSettings; Storefront ContactClickCounter (đếm lượt bấm 30 ngày theo kênh) | contact.floating (đề xuất) |  |
| Đầu trang & chân trang xếp theo hàng: 22 mẫu | mọi gói | 🟡 một phần | c-dau-trang-chan-trang | Website in được: Theme Chrome/Rows, themes/default/partials/rows, sf-rows.css; khung riêng của một trang (page_frame) | — | Ô chỉnh trong quản trị: đang làm (issue #2729). Website chưa lưu kiểu mới vẫn in đầu trang, chân trang cũ |
| Biểu mẫu + hộp thư khách | mọi gói | ✅ đã chạy | 15-bieu-mau, 16-khach-lien-he | Forms SubmitForm (ô đồng ý), Admin Forms Inbox, LeadCsvExport (xác nhận lại mật khẩu), lọc thư rác; email báo khách mới gửi qua hàng đợi (NewLeadNotification, nút «Mở khách này»); khách nhận thư xác nhận theo mẫu «Xác nhận đã nhận liên hệ» (tắt được ở tab «Mẫu thư», 1 thư mỗi địa chỉ mỗi 10 phút, theo ngôn ngữ trang) | module contacts (ModuleCatalog) | Tự xóa theo thời hạn: chờ owner chốt thời hạn |
| Tích hợp & theo dõi | mọi gói | 🟡 một phần | c-integrations-panel | Admin IntegrationsSettings: chỉ xác minh Google Search Console, Bing, Facebook; khung chat nhúng Tawk.to, Zalo OA: nút «Chat» trên website, chỉ tải khi khách bấm (Storefront ChatWidget) | tracking.integrations (đề xuất) | Chưa có mã: GA4, Tag Manager, Google Ads, Clarity, Pixel Meta/TikTok/Zalo/LinkedIn, gửi sự kiện từ máy chủ, tệp đối tượng bám đuổi, tên miền theo dõi riêng, xin phép cookie, danh sách nguồn mã (CSP), webhook sang CRM |
| SEO chuẩn và tốc độ cao | mọi gói | ✅ đã chạy | — | Admin SeoSettings, Settings/Permalinks, Settings/Redirects; sitemap; JSON-LD | permalinks.custom, redirects.external |  |
| Tìm kiếm trong website | mọi gói | ✅ đã chạy | c-ket-qua-tim-kiem | Storefront SiteSearch + entry_search_words | — |  |
| Email thông báo | mọi gói | ✅ đã chạy | c-email-settings | Admin EmailSettings, EmailDnsStatus | mail.platform_daily |  |
| Bảo mật & sao lưu | mọi gói | ✅ đã chạy | 31-bao-mat-nang-cao, 29-nhat-ky | HTTPS tự cấp (Caddy on_demand_tls + /caddy/ask); 2 lớp, đăng nhập an toàn; nhật ký; sao lưu CSDL mỗi ngày 03:15, giữ 7 ngày + 4 tuần | — |  |
| Tự xuất dữ liệu khi cần | mọi gói | 🟡 một phần | — | Cài đặt › Dữ liệu & Phục hồi: xuất trang, bài viết, sản phẩm, chuyên mục (mọi ngôn ngữ, kể cả bản nháp) thành tệp ZIP gồm các bảng mở bằng Excel, nội dung đầy đủ dạng HTML và danh sách địa chỉ ảnh; hoặc chỉ các bảng. Chọn được cả website (nội dung và thư viện ảnh), chỉ nội dung, hoặc chỉ thư viện ảnh; có thư viện thì chia nhiều tệp ZIP, mỗi tệp tối đa khoảng 500 MB. Mỗi website 1 bản mỗi ngày, tệp giữ 24 giờ, báo qua email. Tải danh sách khách liên hệ (CSV) | — | Tệp chưa có đơn hàng và khách hàng; chưa có nhập nội dung từ tệp và điểm phục hồi. Các bảng là văn bản Unicode của Excel (UTF-16, phân tách bằng tab), mở thành cột trên mọi vùng (#1394, #1444; chưa thử trên Excel thật) |
| Tin tức | 99.000 ₫ | ✅ đã chạy | 05-quan-ly-bai-viet, 06-trinh-soan-noi-dung | Mục posts (content_sections) + chuyên mục + mẫu | sections.news (đề xuất) |  |
| Dịch vụ | 49.000 ₫ | ✅ đã chạy | 05-quan-ly-bai-viet | Mục services (gói nội dung) | sections.services (đề xuất) |  |
| Dự án · công trình | 49.000 ₫ | ✅ đã chạy | 05-quan-ly-bai-viet | Mục projects (gói nội dung) | sections.projects (đề xuất) |  |
| Sản phẩm | 99.000 ₫ | ✅ đã chạy | 08-san-pham-danh-sach, 09-san-pham-trinh-sua | Catalog module (ModuleCatalog catalog) | module.catalog → «catalog» trong ModuleCatalog |  |
| Tuyển dụng | 39.000 ₫ | 🟡 một phần | — | Mục bài viết tạo qua gói nội dung + biểu mẫu nhận hồ sơ (LeadFileKinds cv) | sections.jobs, forms.cv (đề xuất) | Trường riêng cho tin tuyển dụng (hạn nộp, mức lương); màn hình chưa thiết kế. Nhận CV đang tắt (`config/forms.php` `file_kinds`): chưa có thời hạn giữ CV ngắn theo Luật 91/2025 điều 25 |
| Thư viện tài liệu | 39.000 ₫ | 🟡 một phần | — | Tệp tải về đặt trong khối trang (document slots) | sections.documents (đề xuất) | Trang danh sách tài liệu riêng |
| Văn bản, quy định | 199.000 ₫ | ⬜ chưa có mã | — (chờ owner thiết kế) | Chưa có; issue #1381 đã duyệt | sections.legal_documents (đề xuất) |  |
| Nhận yêu cầu báo giá kèm tệp | 99.000 ₫ | ✅ đã chạy | 15-bieu-mau, 16-khach-lien-he | Biểu mẫu nhận tệp CAD/PDF/ảnh (LeadFileKinds), tải tệp có quyền riêng, hạn 60 giây | forms.attachments (bản vẽ, ảnh; CV theo cấu hình nền tảng) |  |
| Chat trực tuyến có AI trả lời | 99.000 ₫ | ⬜ chưa có mã | c-integrations-panel (khung chat nhúng) | Chưa có | contact.chat (đề xuất) |  |
| Đặt hàng & quản lý đơn | 149.000 ₫ | ⬜ chưa có mã | — | Chưa có | module.orders (đề xuất) |  |
| Mã giảm giá | 39.000 ₫ | ⬜ chưa có mã | — | Chưa có | orders.coupons (đề xuất) |  |
| Duyệt bài nhiều cấp | 399.000 ₫ | ✅ đã chạy | 17-hop-duyet, 18-quy-trinh-duyet, 19-duyet-xuat-ban | Workflow engine, Admin WorkflowSettings | workflow.editorial |  |
| Nhóm quyền tùy chỉnh | 499.000 ₫ | ✅ đã chạy | c-nhom-quyen, 22-thanh-vien | Admin Roles; phạm vi chuyên mục theo thành viên | rbac.custom_roles, rbac.category_scopes |  |
| Thêm ngôn ngữ | 199.000 ₫ (từ ngôn ngữ thứ hai 149.000 ₫; dịch lần đầu 50.000 chữ, owner 11/12) | ✅ đã chạy | — | Admin LanguageSettings; AI dịch | locales.extra | AI dịch có cho bài viết, trang và sản phẩm (sản phẩm: bản nháp theo ngôn ngữ, «Đăng» mới hiện cho khách; #1441, lên prod bản 33) |
| Thêm 10 trang riêng | 29.000 ₫ | 🟡 một phần | — | Chưa có khóa đếm trang | site.pages_max (đề xuất) | Giới hạn 30 trang riêng chưa được chặn trong mã |
| Thêm tên miền riêng | 29.000 ₫ | ✅ đã chạy | 21-ten-mien | Admin Settings/Domains | custom_domains.max |  |
| Thêm dung lượng lưu trữ | 19.000 ₫ | 🟡 một phần | 12-thu-vien-anh-tep | Hạn mức tính trên tệp và nội dung | media.storage_mb | Báo khi dùng tới 80% / 95%: issue #1383 |
| Thêm 10 tài khoản quản trị | 99.000 ₫ | ✅ đã chạy | 22-thanh-vien | Chặn mời khi vượt hạn mức | users.max |  |
| AI kèm gói | mọi gói | ✅ đã chạy | c-dieu-phoi-ai, c-han-ngach-ai-va-mua-them | Hạn mức từ AI theo tháng | ai.words_monthly |  |

## Dịch vụ thêm đang «sắp có»

- **Chuyển và tối ưu website cũ** (khởi tạo 1.990.000 ₫, trả năm miễn; trang 150k, bài 120k, sản phẩm 140k, bản ngôn ngữ thêm 60–140k; owner 11/12 22:46): mở bán khi lõi nhập + MCP (công cụ nội bộ của Bảo Sơn) xong thí điểm SGC, CPE (`docs/handoff/TT2.md` việc 2). Trước đó nhận theo báo giá riêng.

- **Cài đo chuyển đổi và quảng cáo bám đuổi** (990.000 ₫, một lần): mở bán khi «Tích hợp & theo dõi» chạy đủ.

## Khóa tính tiền chưa đăng ký

Các khóa ghi «đề xuất» chưa có trong `FeatureRegistry`/`ModuleCatalog`; đăng ký cùng danh mục bán hàng (#1312, đặc tả `docs/notes/billing-pricing-spec.md`). Riêng `site.pages_max` (30 trang riêng) chưa được chặn trong mã.

## Tài liệu thiết kế kỹ thuật liên quan

- Tích hợp & theo dõi: `docs/adr/ADR-22-first-party-tracking.md` (Accepted 09/12/2026 cho website thu khách liên hệ; kế hoạch PR ở #1387), `docs/tracking_integrations_spec.md`, `docs/tracking_storefront_impl.md`, CSP: `docs/adr/ADR-21-csp-nonce-cookieless.md`. ADR-22 ghi «Deferred cho An Vinh»; owner 08/12/2026 23:54 ưu tiên theo dõi chuyển đổi cho các website như An Vinh → cần COUNCIL chấp nhận ADR-22 và bỏ Deferred.
