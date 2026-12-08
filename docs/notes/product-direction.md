# Định hướng sản phẩm BSWebSaaS — chốt 08/12/2026

Owner chốt trong phiên thiết kế ngày 08/12/2026, qua các lượt «ok, hợp lý», «chốt». Đây là định hướng, chưa phải spec.
Việc nào chạm schema, hợp đồng hay §2 vẫn phải qua COUNCIL (CLAUDE.md §10.1) trước khi viết code. Thứ tự thực hiện ghi ở `docs/roadmap.md` mục 0.

## 1. Định vị

> **Website cho doanh nghiệp Việt bán ra thế giới**: đa ngôn ngữ chuẩn; AI viết và dịch đúng thuật ngữ ngành; có người duyệt trước khi đăng; Google PageSpeed chấm điểm cao, trang tải dưới 1,5 giây.

- **Không đối đầu** Sapo, Haravan ở mảng bán lẻ đa kênh. Không làm POS, kết nối sàn, livestream.
- **Sáu góc phải đứng đầu**, mỗi góc có số đo chứng minh:
  1. Đa ngôn ngữ thật: mỗi ngôn ngữ có URL riêng và hreflang; AI dịch xong phải có người duyệt mới đăng.
  2. Tốc độ: LCP ≤ 1,5 s.
  3. Nội dung có kiểm soát: duyệt nhiều cấp, phân quyền, nhật ký.
  4. An toàn và đúng luật Việt Nam: Luật BVDLCN 91/2025, passkey, tách dữ liệu từng website.
  5. Sẵn sàng cho tìm kiếm bằng AI: JSON-LD, cấu trúc nội dung để AI dẫn nguồn.
  6. Điểm Google PageSpeed cao.
- **Số đo thật** — Google PageSpeed Insights ngày 08/12/2026 trên av1.baoson.net (An Vinh), thứ tự cột: Hiệu suất · Hỗ trợ tiếp cận · Phương pháp hay nhất · SEO · Agentic Browsing:

  | Trang | Di động | Máy tính |
  |---|---|---|
  | Trang chủ `/` | 99 · 100 · 100 · 100 · 2/2 | 100 · 100 · 100 · 100 · 2/2 |
  | Sản phẩm `/jig-kiem-tap-lo-vf7` | 99 · 100 · 100 · 100 · 2/2 | chưa đo |
  | Bài viết `/an-vinh-to-chuc-team-building-2024` | 98 · **97** · 100 · 100 · 2/2 | chưa đo |

  - **Hiệu suất ≥ 98** trên cả 3 loại trang. Có thể cam kết công khai «≥ 90».
  - **Trang bài viết chỉ đạt 97 về hỗ trợ tiếp cận.** Cổng CI hiện chỉ đo `/`, `/lien-he`, `/tin-tuc`, chưa đo trang chi tiết bài viết. Cần sửa lỗi này và thêm một trang bài viết vào cổng đo. Trước khi sửa xong, chỉ được nói «100 trên các trang chính», không được nói «100 mọi trang».
  - Chưa có dữ liệu người dùng thật (CrUX) vì site còn ít truy cập, nên **không hứa «đạt Core Web Vitals»** cho website mới.

## 2. Ngách

| Bậc | Ngách | Ghi chú |
|---|---|---|
| **Mở đầu** | A1 · Công nghiệp hỗ trợ, nhà cung cấp cho doanh nghiệp FDI (cơ khí chính xác, linh kiện, khuôn mẫu) | An Vinh là ca điển hình. Ngôn ngữ chính: Nhật, Hàn, Anh |
| **Mở đầu** | A2 · Doanh nghiệp xuất khẩu nông sản, thủy sản, gỗ, thủ công mỹ nghệ | Cần catalog, chứng nhận, form hỏi giá. Ngôn ngữ: Trung, Nhật, Hàn, Anh |
| **Mở đầu** | B1 · Hiệp hội, quỹ, tổ chức phi lợi nhuận | Cần duyệt nhiều cấp và nhật ký. Owner đã có sẵn quan hệ trong nhóm này |
| Thử sau, qua mẫu ngành | A3 trung tâm đào tạo tiếng, du học, XKLĐ Nhật/Hàn · A4 khu công nghiệp, BĐS công nghiệp · A5 phòng khám phục vụ khách nước ngoài · B2 trường học, trung tâm đào tạo | Chưa có bằng chứng. Phỏng vấn 3–5 khách mỗi ngách trước khi đầu tư |
| Kênh bán | C · Đại lý làm web | Gắn thương hiệu riêng. Chỉ mở sau khi có 5–10 khách trực tiếp |

## 3. Tính năng tạo khác biệt (owner chốt)

| Tính năng | Chốt |
|---|---|
| **Bảng thuật ngữ ngành cho AI dịch** | Bộ thuật ngữ mẫu cho từng ngách (A1, A2, B1); khách tự thêm thuật ngữ riêng. AI dịch phải dùng đúng thuật ngữ trong bảng; có kiểm tra tự động sau khi dịch |
| **Chuyển nhà bằng AI** | Xây một lõi **Content Import API**: chỉ tạo bản nháp, bắt buộc đi qua quy trình duyệt, có kiểm tra dữ liệu, chống trùng, ghi nhật ký. Lõi này mở ra hai cửa: **(1) MCP server** — có trước; dùng cho đội ngũ nội bộ và đại lý, xác thực OAuth theo spec MCP, token gắn với một website, phạm vi quyền tối thiểu. **(2) Trình hướng dẫn «dán địa chỉ website cũ»** trong ứng dụng cho khách SME — làm sau, dùng chung lõi |
| **Form hỏi giá B2B** | Sản phẩm, số lượng, Incoterms, cảng hoặc thị trường đích, tệp đính kèm (đi qua kiểm tra tải lên §2.5). Nhận vào hộp «Khách liên hệ» |
| **Bộ tuân thủ BVDLCN** | Ô đồng ý ở form, mẫu chính sách, xử lý yêu cầu xóa dữ liệu, thời hạn lưu, nhật ký đồng ý |
| **Xuất dữ liệu khi khách rời đi** | Khách tự xuất miễn phí: Excel cho danh mục (bài, trang, sản phẩm, danh mục, liên hệ, đơn hàng) **kèm ZIP** chứa nội dung HTML dài và ảnh, vì một ô Excel chỉ chứa tối đa 32.767 ký tự. **Bản chạy độc lập** (tách code và cơ sở dữ liệu): dịch vụ trả phí, chạy ngoài SaaS, theo hướng eject ở CLAUDE.md §5 |
| **AI hỗ trợ khách tự động** | Trả lời dựa trên kho kiến thức (tài liệu hướng dẫn, bảng giá, câu hỏi thường gặp). Không tự thao tác trên tài khoản khách. Ca khó chuyển cho đại lý, owner xử lý sau cùng. Chi phí AI tính vào biên lãi các gói |
| **Công cụ «Kiểm tra website» công khai** | Dùng lại `scripts/storefront/seo-audit.mjs` và điểm PageSpeed. Mục đích: thu khách tiềm năng |
| Giỏ hàng · COD · VietQR đầy đủ, tìm kiếm Meilisearch | Làm sau, theo `docs/roadmap.md` |

## 4. Giá (đề xuất — chốt sau khi chạy lại biên lãi trên Điều phối AI)

Mỗi gói ứng với **1 website**. Hạn mức AI cộng dồn ở cấp tài khoản. Giá đã gồm VAT. Trả năm tính 10 tháng. Không thu phí khởi tạo.

| Gói | Giá/tháng | Nội dung chính |
|---|---|---|
| Miễn phí | 0 | Bắt buộc tên miền riêng mới được công khai (gợi ý biz.vn miễn phí 3 năm từ 01/01/2027 theo TT 149/2026/TT-BTC). Tên miền phụ chỉ để xem thử, đặt noindex. Xác minh số điện thoại. 10 trang, 1 ngôn ngữ, ghi «Tạo bởi…» |
| Khởi đầu | ~249.000 | Website giới thiệu doanh nghiệp, 2 ngôn ngữ, 1 tên miền chính + 2 tên miền chuyển hướng |
| Kinh doanh | ~499.000 | Bán hàng trong nước, 3 ngôn ngữ |
| **Quốc tế** | ~990.000 | 6 ngôn ngữ, bảng thuật ngữ, form hỏi giá B2B, duyệt 2 cấp |
| Tổ chức | ~990.000 | Duyệt nhiều cấp, 20 thành viên, bộ tuân thủ |
| Đại lý | Liên hệ | Từ 10 website trở lên, gắn thương hiệu riêng |

Dịch vụ thu một lần: chuyển nhà kèm cài đặt; biên dịch viên đối tác duyệt bản dịch; bản chạy độc lập. Tên miền tính theo từng website: 1 tên miền chính + www + các tên miền chuyển hướng.
**Vẫn mở:** khả năng chi trả của khách B2B ở mức ~990k (cần phỏng vấn 5–10 doanh nghiệp); biên lãi AI của gói Quốc tế; hợp đồng cổng thanh toán (COUNCIL #1312).

## 5. Thứ tự triển khai

1. **P0 · Hệ thống chạy được cho website thật** (An Vinh và các khách sau). Gồm: sửa lỗi hỗ trợ tiếp cận ở trang bài viết (97 → 100) và đưa trang chi tiết vào cổng đo cwv; đợt mở lại hàng chờ (#1315, #906, #1274, #1182, #1269); **soát độ khớp giữa màn hình thật và thiết kế** (Admin Shell + Canvas) rồi sửa theo danh sách ưu tiên; An Vinh hoàn tất lát B và chạy trên tên miền riêng; storefront đủ các mục SEO, form, Zalo.
2. **P1 · Bán được.** Gồm: mô hình 1 gói = 1 website + bảng giá mới (COUNCIL #1312); cổng thanh toán (giai đoạn đầu WHMCS); trang /bang-gia; luật gói Miễn phí; bộ tuân thủ BVDLCN; xuất Excel + ZIP; cổng CI chặn Hiệu suất ≥ 90 (COUNCIL); công cụ «Kiểm tra website».
3. **P2 · Khác biệt.** Gồm: bảng thuật ngữ ngành; form hỏi giá B2B; mẫu website theo ngách (A1, A2, B1); Content Import API + MCP server; AI hỗ trợ khách.
4. **P3 · Mở rộng.** Gồm: chương trình đại lý; trình hướng dẫn chuyển nhà trong ứng dụng; giỏ hàng, COD, VietQR đầy đủ; Meilisearch; dịch vụ bản chạy độc lập. Đăng nhập không mật khẩu giai đoạn 2 (#1296) chạy theo lịch riêng: sớm nhất 2–4 tuần sau bản 28.
