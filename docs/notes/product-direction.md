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

## 4. Giá — tính trên đầu tính năng (owner chốt 08/12/2026)

Nguồn số liệu trên canvas: `ai-quota.js › BSAI.PRICING` (bản 1796721313-94c7). Schema đi COUNCIL #1312. Mọi con số là **giả định**: chi phí biên chờ đo, giá lẻ chờ phỏng vấn khách.

**Nguyên tắc**
- Bán ra ngoài là **gói theo ngành**. Mỗi gói = 1 website = 1 nền website + các tính năng chọn sẵn.
- **Giá gói = tổng giá lẻ các tính năng − ưu đãi trọn gói (10–35%).** Gói luôn rẻ hơn mua lẻ. Khách mua gói rồi vẫn mua lẻ thêm được từng tính năng.
- **Tính năng nhà tự làm:** định giá theo giá trị và giá thị trường. Sàn = chi phí biên (hạ tầng + hỗ trợ). Không áp tỷ lệ lãi cố định.
- **AI** (tốn tiền theo lượng dùng): giá ≥ giá vốn × 1,5 (lãi ≥ 50% trên vốn), mục tiêu × 1,7–2.
- Mỗi gói kèm một ít AI để dùng thử. Dùng nhiều thì mua gói AI riêng (đăng ký hằng tháng hoặc mua một lần).
- Giá đã gồm VAT 10% (owner 08/12). Trả năm tính 10 tháng. Tăng giá cho khách đang dùng: báo trước ≥ 15 ngày (owner 08/12).
- Thanh toán giai đoạn đầu: chuyển khoản / VietQR trong ứng dụng, nhân viên xác nhận; WHMCS quản lý độc lập, không đồng bộ (sau thay bằng công cụ riêng). Hóa đơn VAT xuất qua Bkav eHoadon, giai đoạn đầu làm tay.

**Có sẵn ở mọi gói, miễn phí** (owner 08/12: điểm mạnh để bán, kể cả gói Dùng thử)
- **Tích hợp & theo dõi: hơn 15 công cụ nối sẵn** — GA4, Tag Manager, Google Ads, Search Console, Bing, Clarity; Pixel của Meta, TikTok, Zalo, LinkedIn, Pinterest, X; chat Zalo OA, Messenger, Tawk.to; webhook (theo bảng «Tích hợp» trên canvas).
- **Nút liên hệ nổi & thanh hỗ trợ: hơn 12 kênh** — Zalo, gọi, SMS, Messenger, WhatsApp, Telegram, Viber, Email, Google Maps, TikTok, YouTube, Instagram; thanh liên hệ dưới màn hình điện thoại; đếm lượt bấm 30 ngày không cần GA (theo bảng Floating Contact).
- Biểu mẫu + hộp thư khách (có ô đồng ý bảo vệ dữ liệu cá nhân) · SEO chuẩn và tốc độ cao (sitemap, dữ liệu có cấu trúc, kiểu đường dẫn, chuyển hướng 301) · Tìm kiếm trong website · Email thông báo (30 thư/ngày qua hộp thư chung, không giới hạn với SMTP riêng) · Bảo mật & sao lưu (HTTPS, passkey/2 lớp, phân quyền, nhật ký, sao lưu hằng ngày) · Tự xuất dữ liệu (Excel + ZIP).
- Chi phí các tiện ích này (~6k/website/tháng) tính vào giá nền.

**Giá lẻ (mỗi tháng)**

| Nhóm | Tính năng · giá |
|---|---|
| Nền website (chọn một) | Website một trang 129k · Website nhiều trang tới 15 trang 229k (đã gồm lưu trữ, HTTPS, sao lưu, 1 tên miền chính + www + tên miền chuyển hướng, 1 ngôn ngữ và mọi tiện ích miễn phí ở trên) |
| Trang nội dung | Tin tức 99k · Dịch vụ 49k · Dự án 49k · Sản phẩm 99k · Tuyển dụng 39k · Thư viện tài liệu 39k |
| Khách hàng | Nhận yêu cầu báo giá kèm tệp 99k (module đặc thù B2B, owner 08/12 tối; đã có trong ứng dụng từ 23/11) · Chat trực tuyến có AI trả lời 99k (sắp có; chat Zalo OA/Messenger/Tawk.to đã miễn phí qua Tích hợp) |
| Bán hàng (sắp có) | Giỏ hàng & quản lý đơn hàng (COD, VietQR) 149k · Mã giảm giá 39k |
| Làm việc nhóm | Duyệt bài nhiều cấp 399k · Nhóm quyền tùy chỉnh 499k (tùy chọn nâng cao: phức tạp, ít phổ biến, không nằm sẵn trong gói nào — owner 08/12 tối) |
| Mở rộng | +1 ngôn ngữ 199k (dịch AI lần đầu tới 20.000 từ + 5.000 từ dịch bài mới/tháng) · +10 trang 29k · +1 tên miền 29k · +1 GB 19k (owner 08/12 tối; giá vốn ~1k/GB; gói đã kèm 1–5 GB) |

Vì sao +1 ngôn ngữ là 149k: Weglot Starter €15/tháng (~460k) cho 1 ngôn ngữ, 10.000 từ; thuê dịch 150–400k/trang A4. 149k rẻ hơn cả hai mà vẫn đủ trả phần dịch AI.

**Gói theo ngành**

| Gói | Giá/tháng | Mua lẻ | Khách tiết kiệm | AI kèm theo/tháng | Lãi gộp* |
|---|---|---|---|---|---|
| Dùng thử miễn phí (đủ tính năng gói Sản phẩm; 300 MB, 2 tài khoản, 1 ngôn ngữ, tên miền con, noindex, quảng cáo nền tảng từ ngày 16) | 0 | — | — | 2.000 từ · 2 ảnh | chi phí tệ nhất ~50k/website (ước tính) |
| Trang giới thiệu sản phẩm, dịch vụ (một trang chạy quảng cáo) | 129k | 129k | giá nền, không ưu đãi | 5.000 · 5 | 79% |
| Website doanh nghiệp, tổ chức (tới 15 trang, Tin tức, Dịch vụ/năng lực, Dự án/hoạt động) — mọi doanh nghiệp, hội, quỹ, cơ quan | 299k | 426k | 30% | 10.000 · 10 | 81% |
| **Website doanh nghiệp + Sản phẩm** (gợi ý; trọn gói trên + Sản phẩm, Tài liệu tải về, Nhận yêu cầu báo giá kèm tệp) | 499k | 663k | 25% | 20.000 · 15 | 81% |
| Website doanh nghiệp + Đặt hàng (trọn gói Sản phẩm + đặt hàng lưu đơn, mã giảm giá; sắp mở bán) | 649k | 851k | 24% | 20.000 · 15 | 84% |
| Đại lý | Liên hệ | | | | Từ 10 website, gắn thương hiệu riêng |

Dùng thử (owner 08/12/2026 tối): đủ tính năng của «Website doanh nghiệp + Sản phẩm» vì đã có quảng cáo nền tảng và chưa lên Google; khách trả tiền để gắn tên miền, bỏ quảng cáo, lên Google. Bảng giá: Dùng thử là dải riêng phía trên, 4 gói trả phí một hàng (màn hẹp trượt ngang). Màn tùy chỉnh không còn ô chọn Một trang/Nhiều trang: loại website theo gói đã chọn.

Câu chữ (owner 08/12/2026 tối): không hứa kết quả nền tảng không quyết định (ví dụ «khách tìm thấy trên Google»); tốc độ chỉ cam kết công khai PageSpeed từ 90; «gắn được tên miền riêng», không «đã gồm tên miền». Tuyển dụng nhận CV qua khóa đề xuất `forms.cv`, tách khỏi `forms.attachments` (bản vẽ, ảnh) của Báo giá.

Dung lượng theo gói (hiện trên thẻ và bảng so sánh): Trang giới thiệu 1 GB, Website doanh nghiệp 2 GB, + Sản phẩm 5 GB (Sản phẩm kèm 3 GB), Dùng thử 300 MB.

Dịch vụ giá trị gia tăng (owner 08/12/2026 tối; giá ĐỀ XUẤT, giả định ~300.000 ₫/giờ công + AI viết nháp; đã gồm VAT; mua được cho mọi gói):
- Thu một lần: Hoàn thiện dữ liệu trọn gói từ 4.990.000 (Trang giới thiệu 1.990.000 · Website doanh nghiệp 4.990.000 · + Sản phẩm 7.990.000) · Dựng lại từ website cũ từ 2.990.000 · Viết bài ban đầu 10 bài 1.490.000 · Biên dịch viên duyệt từ 1.990.000/ngôn ngữ · Giao diện riêng từ 5.000.000.
- Hằng tháng (chăm sóc), tính theo «trang nội dung» = 1 sản phẩm hoặc 1 bài ở 1 ngôn ngữ (website 3 ngôn ngữ ×3), theo mẫu báo giá SGC 2026 của Bảo Sơn (21/42/72 trang = 3,5/5,8/8,8 triệu chưa VAT; phát sinh 480.000/mã sản phẩm, 420.000/bài cho 3 ngôn ngữ): Khởi đầu 8 trang 1.490.000 · Tiêu chuẩn 21 trang 3.850.000 · Chuyên sâu 42 trang 6.380.000 · Toàn diện 72 trang 9.680.000 (đã gồm VAT) · phát sinh 180.000/trang · ký 6 tháng −5%, 12 tháng −10%.
- Thêm ngôn ngữ 199k: chọn phương án (a) (owner 08/12/2026 tối) — giữ giá, bảng giá ghi rõ đã kèm AI dịch 20.000 từ ban đầu + 5.000 từ bài mới/tháng.
- Đối chiếu P.A Việt Nam (08/12/2026): WebCare 1.500.000 / 2.500.000 / 4.000.000 ₫/tháng niêm yết, chưa VAT, kỳ 2 năm, gói tính theo lượt cập nhật; web dựng sẵn Web30s 199k–999k/tháng (199k đã có 4 GB, 75 trang, 2 ngôn ngữ).

Đối chiếu đối thủ (tra 08/12/2026; nguồn là trang và blog của từng hãng, chưa xác minh bảng giá chính thức hiện hành):

| Hãng | Thuê tháng | Làm một lần | Chăm sóc / phát sinh |
|---|---|---|---|
| P.A Việt Nam (Web30s) | 199k / 299k / 499k / 999k (199k đã có 4 GB, 75 trang, 2 ngôn ngữ) | — | WebCare 1,5 / 2,5 / 4 triệu/tháng chưa VAT, kỳ 2 năm |
| Nhân Hòa (Web4s) | Basic 292k · Professional 492k | WordPress 2,388 / 3,588 / 5,988 triệu · VIP 40 triệu trọn đời | banner lẻ 200–500k |
| Sapo Web | Standard 499k | giao diện 3–5 triệu, lập trình 3–10 triệu (blog Sapo) | bảo trì 2–5 triệu/năm |
| Mắt Bão WS (matbao.ws) | — | trọn gói từ 2 triệu (mẫu 2–7 triệu); giới thiệu 5–15 triệu | — |

Vị trí của mình: thuê tháng ở giữa (299k / 499k); làm một lần 1,99–7,99 triệu nằm trong khoảng thị trường; chăm sóc theo trang nội dung, có biên tập + dịch. Đã thêm: banner lẻ 290k, tên miền & email (bán chéo sản phẩm Bảo Sơn), 1 buổi hướng dẫn quản trị kèm Hoàn thiện dữ liệu.

Dịch vụ kèm (owner 08/12/2026 22:26): banner lẻ 290k giữ nguyên; tên miền theo bảng giá chung của Bảo Sơn, tùy đuôi; email doanh nghiệp Google từ 79k/tháng/địa chỉ. Lưu ý giá vốn: Google Business Starter 840.000 ₫/người/năm (≈70k/tháng) khi trả năm, 1.008.000 ₫/năm (≈84k/tháng) gói linh hoạt — 79k chỉ có lãi ở gói năm. Trang bảng giá ghi rõ cập nhật phần mềm, bảo mật, HTTPS, sao lưu đã gồm trong phí tháng; dịch vụ chăm sóc là phần nội dung.

Owner 08/12/2026 22:44: giá dịch vụ giá trị gia tăng CHƯA gồm 10% VAT (giá gói vẫn đã gồm VAT, theo quyết định 08/12); gói Website doanh nghiệp tới 30 trang, 5 GB; tính năng Sản phẩm +5 GB (gói Doanh nghiệp + Sản phẩm 10 GB); giữ giá 299k. Email Google bán theo năm (giá vốn gói linh hoạt 84k/tháng > 79k).

Owner 08/12/2026 22:54 — đề xuất, chờ COUNCIL phần dữ liệu:
- **Dung lượng lưu trữ = tệp + nội dung** (trang, bài, sản phẩm, bản dịch, biểu mẫu nhận được). Cách đo đề xuất: bộ đếm byte theo `site_id` cộng/trừ trong cùng giao dịch khi ghi nội dung (`octet_length` của các cột chữ/JSON), cộng tổng `media.size`; lệnh reconcile hằng đêm. Không quét `pg_total_relation_size` hay `COUNT(*)` theo yêu cầu (ADR-18). Chữ thường < 1% so với ảnh nên không đổi hạn mức gói. Cần cột/bảng đếm mới → COUNCIL.
- **Dùng thử:** cơ bản dùng thật (trang, tin tức, dịch vụ, dự án, sản phẩm tới 30 bài + 30 sản phẩm, biểu mẫu tới 50 lượt/tháng, giao diện mẫu, logo, màu; 300 MB; 2 tài khoản; 1 ngôn ngữ). Nâng cao xem trước, không lưu: tên miền riêng, thêm ngôn ngữ, duyệt nhiều cấp, nhóm quyền, mã nhúng/theo dõi, chuyển hướng ngoài, nhập từ website cũ. Xuất dữ liệu của chính khách vẫn mở (đã chốt miễn phí mọi gói).
- **Chống lạm dụng dùng thử:** tên miền con dùng thử đặt ở một tên miền riêng, khác tên miền thương hiệu (đăng ký Public Suffix List để cách ly cookie, giữ uy tín tên miền chính nếu bị đưa vào danh sách đen); 1 dùng thử / số điện thoại; chặn mã nhúng (nguồn lừa đảo chính); biểu mẫu có chống spam, không cho trường mật khẩu/thẻ; nút báo cáo vi phạm ở chân trang; noindex. Giao diện và tính năng: storefront là HTML công khai nên không giấu được bằng gói dùng thử; thứ cần giữ là mã nguồn mẫu giao diện (không bao giờ cho tải), quản trị không lộ cấu hình nền tảng, giới hạn tốc độ API/quản trị.

Dịch vụ thêm, bản viết lại (owner 08/12/2026 23:07; giá chưa gồm VAT): 4 nhóm. **Làm website ban đầu** (một lần): làm sẵn website từ 1,99 tr (1 trang 1,99 / doanh nghiệp 4,99 / có sản phẩm 7,99), chuyển website cũ từ 2,99 tr (tới 100 mục), viết 10 bài 1,49 tr, giao diện riêng từ 4,99 tr, người dịch kiểm bản dịch từ 1,99 tr/ngôn ngữ, banner 290k. **Cập nhật hằng tháng** thay 4 gói chăm sóc + phát sinh: tính theo đơn vị — bài 220k, sản phẩm 240k (tiếng Việt), mỗi ngôn ngữ thêm +100k/bài, +120k/sản phẩm (3 ngôn ngữ = 420k / 480k, khớp báo giá SGC); từ 10 mục/tháng −10%, hợp đồng 12 tháng −10% thêm. **Tên miền và email**: tên miền theo bảng giá; email Google từ 79k/địa chỉ/tháng, trả năm. **Khác**: bản chạy riêng, đại lý — báo giá.

Owner 08/12/2026 23:15–23:18 — tính lại «Đăng bài và sản phẩm mới»: bài 220k (tới 1.000 chữ), sản phẩm 240k (tới 5 ảnh, bảng thông số, 300 chữ); thêm bản tiếng Anh +100k, tiếng Trung/Nhật/Hàn/khác +180k mỗi bài hoặc sản phẩm; đặt tối thiểu 3 mục/lần; từ 10 mục −5%, từ 30 mục −10%, hợp đồng 12 tháng −5% thêm (tối đa −15%). Giá vốn ước: biên tập ~125k/giờ (lương 12–15 tr gồm bảo hiểm); bài ~100k, sản phẩm ~115k, bản Anh ~40k, bản Trung/Nhật/Hàn thuê ngoài ~110–170k (dịch thường 55–100k/trang 250 từ, AI + người sửa ~50–60%). Lãi gộp ~55% (chỉ tiếng Việt), tệ nhất ~25% (3 ngôn ngữ, giảm đủ). «30 trang» = trang riêng (trang chủ, giới thiệu, liên hệ, chính sách…); bài viết và sản phẩm không giới hạn, không tính vào.

Owner 08/12/2026 23:21: **mọi giá niêm yết (gói, tính năng, dịch vụ) CHƯA gồm 10% VAT** — thay quyết định 06/12 và 08/12 «giá gói đã gồm VAT». Thanh toán hiện: giá chưa VAT + VAT 10% = phải trả; VietQR lấy số phải trả. Lãi tính trên giá niêm yết (hệ số NETF = 1). Còn chờ kế toán: gói phần mềm có thuộc diện không chịu VAT không (khoản 21 Điều 5 Luật 48/2024/QH15). **Văn bản** = một mục riêng trên menu như Dịch vụ, Dự án (content_section, khóa `sections.legal_documents`), dữ liệu là bài viết + bảng phụ 3 trường — chờ COUNCIL.

Owner 08/12/2026 23:54–23:55: duyệt toàn bộ mục A (merge #1333; #1381 Văn bản; #1383 dung lượng gồm nội dung; giới hạn dùng thử 30/30/50; hạ gói theo §12.10; tách `forms.cv`; giao diện riêng từ 4,99 tr). **Thuê bao cloud tính VAT 10%** (kế toán). Màn hình chưa thiết kế (quảng cáo dùng thử, Văn bản, điều khoản) làm **sau** khi hoàn thiện tính năng, quản trị hiện tại và các website như An Vinh. Bảng giá công khai thêm dải «Gói nào cũng có sẵn» (HTTPS miễn phí, tốc độ cam kết từ 90, sao lưu mỗi ngày giữ 7 ngày + 4 tuần, tự cập nhật, 12 kênh liên hệ, chuẩn Google/điện thoại) ở đầu trang và đầu bảng so sánh. Sửa giá vốn dịch: «Người dịch kiểm lại bản dịch» 2,99 tr (Anh) / 4,99 tr (Trung, Nhật, Hàn) mỗi 20.000 chữ — bản 1,99 tr hụt vốn; bản Trung/Nhật/Hàn trong dịch vụ đăng bài +240k/bài, +150k/sản phẩm.

Audit 09/12/2026 00:02 (owner: theo dõi kỹ Admin Shell + Canvas + quản trị đã xây): bảng đối chiếu ở `docs/notes/feature-status.md`. Tích hợp & theo dõi mới chạy phần xác minh Google/Bing/Facebook; GA4, Google Ads, Pixel, gửi từ máy chủ, tệp bám đuổi, webhook CRM, khung chat đã thiết kế (c-integrations-panel) nhưng chưa có mã → bảng giá hiện «sắp có». Thêm dịch vụ «Cài đo chuyển đổi và quảng cáo bám đuổi» 990k một lần (sắp có; canvas có nút «Để chúng tôi lo» mà bảng giá chưa có).

Thang gói (owner 08/12/2026 tối, thay các bản trước): một trục duy nhất, gói sau chứa trọn gói trước — Trang giới thiệu (một trang) → Website doanh nghiệp, tổ chức → + Sản phẩm (tầng 1) → + Đặt hàng (tầng 2) → + Thanh toán trực tuyến (tầng 3, tính giá sau). Không còn gói theo mục đích (tin tức, đa ngôn ngữ, tự chọn): đó là tiện ích chọn thêm trên nền Website doanh nghiệp. Ví dụ An Vinh = Website doanh nghiệp + Sản phẩm + Tuyển dụng + 3 ngôn ngữ = 1.039k/tháng (chỉ tiếng Việt: 529k).

Gói tùy chỉnh (owner 08/12/2026): khách bỏ hoặc thêm từng việc từ gói đã chọn. Bậc giảm theo số việc (không tính trang, tên miền, dung lượng; mỗi ngôn ngữ tính một việc): 2 việc 5%, 3 việc 8%, 5 việc 12%, từ 7 việc 15% — luôn kém gói chọn sẵn (18–24%). Giá = mức thấp nhất giữa «tính từ đầu theo bậc» và «gói chọn sẵn nằm trọn trong lựa chọn + phần thêm theo bậc», rồi làm tròn xuống tận cùng 9.000 ₫; lãi gộp sàn 60% (kiểm 4.000 cấu hình ngẫu nhiên, thấp nhất 79%). Khi gộp thêm một gói cho cùng giá hoặc rẻ hơn mà được thêm việc, màn chọn gói gợi ý «Lấy thêm các việc này».

Gói Dùng thử (owner 08/12/2026, thay bản trước): chạy ở tên miền con do nền tảng cấp, không thời hạn, xem và gửi link được, noindex. 15 ngày đầu không có quảng cáo; từ ngày 16 website hiện quảng cáo của chính nền tảng (khối tĩnh render phía máy chủ, không dùng mạng quảng cáo bên thứ ba, không vượt ngân sách JS 30KB, không gây xê dịch bố cục). Chân trang thay dòng bản quyền bằng «Đang dùng thử website từ <tên nền tảng>». Gắn tên miền riêng, bỏ quảng cáo và dòng dùng thử = gói trả phí. Gói «Website cho hội, tổ chức» đổi Tuyển dụng thành Dự án/chương trình (ngách B1); giá 399k; Duyệt nhiều cấp và Nhóm quyền là tùy chọn nâng cao, không nằm sẵn trong gói (owner 08/12 tối).

Cách trình bày cho khách (owner 08/12/2026): khách không chọn theo tên gói mà theo việc website làm được. Tên gói là tên của kết quả (dùng trên hóa đơn và khi hỏi hỗ trợ); thẻ gói mở đầu bằng một câu «website giúp bạn …», rồi danh sách «Website của bạn làm được» viết bằng động từ của khách (sinh từ từng tính năng), cuối cùng mới tới «Hợp với: ngành …». Bảng so sánh dùng cùng câu đó cho mỗi dòng.

\*Sau VAT, chi phí biên + giá vốn AI khi khách dùng hết; số giả định. Đối chiếu: Sapo Web Standard 499k, Haravan Standard 300k.

**Gói miễn phí** (giữ như bản trước):
- Website chỉ công khai khi gắn tên miền riêng. Gợi ý biz.vn, miễn phí 3 năm từ 01/01/2027 theo TT 149/2026/TT-BTC.
- Tên miền phụ chỉ để xem thử, đặt noindex.
- Xác minh số điện thoại. Website ghi «Tạo bởi…».
- Chi phí thu hút khách khoảng 18k mỗi website mỗi tháng.

**Dịch vụ thu một lần** (báo giá riêng, có trên `/bang-gia`): chuyển nhà kèm cài đặt; biên dịch viên đối tác duyệt bản dịch; bản chạy độc lập.


**Khóa tính năng:**
- Dùng lại `FeatureRegistry` / `ModuleCatalog`: `locales.extra` cho ngôn ngữ mua thêm, `ai.words_monthly` cho từ AI, `module.catalog` / `module.contacts` cho Sản phẩm và Biểu mẫu.
- Đề xuất thêm: `site.pages_max`, `sections.*` (content_sections, **không** thêm `entries.type`), `forms.attachments` (website đang dùng ô tệp phải được giữ quyền), `contact.floating`, `contact.chat`, `tracking.integrations`.

**Tạo website thứ hai:** màn «Tạo website mới · chọn gói» trên canvas — 3 bước, gợi ý gói theo lĩnh vực, tự gợi ý gói rẻ hơn khi mua lẻ vượt giá gói.

**Vẫn mở:**
- Gói đang gắn theo khách hàng, chưa theo từng website (ví dụ An Vinh có 3 website). Cần COUNCIL #1312.
- Phỏng vấn 5–10 doanh nghiệp B2B về mức 569–749k.
- Hợp đồng cổng thanh toán.
- Gói «Cơ bản» 60.000 từ AI trong #1266 thuộc mô hình cũ: khách cũ giữ nguyên, gói mới dùng hạn mức ở bảng trên.

**Owner duyệt 11/12/2026 17:20** (audit gói theo 4 website thật: An Vinh, SGC, CPE, t5g; canvas bản 1796984631-7d8a; giá chưa gồm VAT):
1. **Ngôn ngữ: giá theo giá trị, không theo giá vốn.** Ngôn ngữ thêm đầu tiên 199.000 ₫/tháng, **từ ngôn ngữ thêm thứ hai 149.000 ₫**. Dịch AI lần đầu 20.000 → **50.000 chữ** mỗi ngôn ngữ; 5.000 chữ/tháng cho bài mới giữ nguyên. Lý do: phần lõi đa ngôn ngữ chạy xuyên nền tảng (trên `main` 463/1.468 tệp mã, 488/890 tệp test đụng `locale`); Weglot 17 USD/1 ngôn ngữ, 32 USD/3 ngôn ngữ (chưa gồm hosting); website thật cần ~31.000–38.000 chữ. Loại: 99k (giảm nửa trường hợp phổ biến nhất), gộp ngôn ngữ vào gói (khách chỉ tiếng Việt chịu thêm).
2. **Tính năng chưa xong ghi rõ từng phần:** Tuyển dụng «đăng tin: có · nhận CV: sắp có»; Thư viện tài liệu «tệp tải trong trang: có · trang danh sách: sắp có»; AI dịch sản phẩm: mã đã có trên `main` (Catalog Editor dùng TranslatesWithAi), #1391 còn mở → phòng TT3 xác nhận rồi sửa feature-status.
3. ~~(Thay bằng bản 19:51 bên dưới)~~ **Chuyển website cũ:** 3,99 tr (≤100 mục) · 6,99 tr (≤500) · 14,99 tr (≤2.000) · báo giá (>2.000); mỗi bản ngôn ngữ là một mục; website cũ không phải WordPress +3 tr (≤500); trả trước 12 tháng thuê website −1 tr. **«Sắp có» tới khi xong thí điểm lõi nhập + MCP** (làm tay ~12 phút/mục thì lỗ). Kèm: khảo sát, giữ nguyên chữ (máy so chữ), 301, mẫu có sẵn theo logo và màu, duyệt trên website chạy thử, giữ website cũ 30 ngày, 14 ngày sửa lỗi.
4. **Khách cũ đã làm website với Bảo Sơn** (phần phí chuyển thay bằng bản 19:51 bên dưới)**:** giữ nguyên giá gói (chất lượng khác thì giá khác); **miễn phí chuyển** khi trả trước 12 tháng đúng dịp gia hạn hosting; khách đang trả trên ~4,5 tr/năm thì **giảm 50%** phí chuyển; hạn **30/06/2027**. Ưu đãi nội bộ, không in trên bảng giá công khai. Kèm bản so sánh đo được (PageSpeed, bảo mật, sao lưu) và chạy song song website cũ 30 ngày. Website ít cập nhật thì để yên trên hosting.
5. **Chuyển nhà = MCP + AI theo cách kết hợp:** AI điều khiển (ghép loại nội dung, xử lý mã riêng của theme, khối Elementor/Flatsome); công cụ trong MCP chép nguyên văn và so chữ. Lõi nhập (chỉ tạo bản nháp, qua duyệt, kiểm dữ liệu, chống trùng, nhật ký) là bắt buộc vì MCP ghi qua nó. Trình hướng dẫn nhập trong ứng dụng hoãn. Thí điểm SGC rồi CPE (WordPress do Bảo Sơn làm).
6. **Giao diện khi chuyển:** 3 mức — mẫu có sẵn + nhận diện (tính trong phí chuyển) · giao diện riêng từ 4,99 tr (2 phương án trang chủ, 2 vòng sửa) · «giống website cũ» (tính như giao diện riêng; dựng lại bố cục, không chép mã hay theme mua sẵn). Làm bằng khối của nền tảng + màu, chữ, ảnh; không mã riêng cho từng khách; bố cục mới thành khối dùng chung do owner duyệt. Quy trình: khảo sát → **ký phạm vi** → chuyển nội dung và dựng giao diện song song trên website chạy thử → **chọn hướng** (chỉ giao diện riêng) → **ký nghiệm thu** → đổi tên miền; mỗi cửa duyệt hạn 5 ngày làm việc. Giao diện riêng do owner hoặc nhà thiết kế Bảo Sơn làm (phiên Claude Code không thiết kế).
7. **t5g.org.vn** (Trung tâm Truyền thông – GDSK Trung ương): chưa nhận vào gói công khai. Hỏi trước 2 câu: dữ liệu có bắt buộc lưu ở Việt Nam không; mua theo thuê dịch vụ hay mua sắm. Không bắt buộc → nền tảng, báo giá riêng (~1,8–2,2 tr/tháng + phí chuyển) sau khi có Văn bản (#1381) và thư viện truyền thông (owner thiết kế). Bắt buộc → «Bản chạy riêng» trên máy chủ trong nước. Căn cứ: Nghị định 224/2026/NĐ-CP (thay 42/2022, hiệu lực 01/07/2026); quản lý đầu tư CNTT theo Nghị định 45/2026/NĐ-CP (thay 73/2019 — nguồn thứ cấp, cần đọc văn bản gốc trước khi báo giá).
8. **Sổ chi phí xây nền tảng:** từ nay ghi theo tháng, theo mảng (đa ngôn ngữ, bán hàng, AI…): giờ công owner, tiền AI, máy chủ. Dùng để định giá tính năng sau và tính hoàn vốn thật; không dựng lại số cũ.

**Owner duyệt 11/12/2026 19:51** (thay mục 3 và phần phí chuyển ở mục 4 của bản 17:20; canvas bản 1796993575-6d50):
1. **Phí chuyển website theo số mục.** Mỗi trang, bài, sản phẩm ở mỗi ngôn ngữ là một mục; ảnh, danh mục, menu, 301 không tính. Không cam kết: phí khởi tạo 990.000 ₫ gồm 100 mục đầu; mục 101–1.000: 3.000 ₫/mục; mục 1.001–5.000: 2.000 ₫/mục; trên 5.000: báo giá. Website cũ không phải WordPress: nhân 2. Gói Trang giới thiệu: tối đa 10 mục. Giá vốn khi có công cụ MCP: ~1,5 giờ cố định + ~1.300 ₫/mục (không phải WordPress ~3,5 giờ + ~2.500 ₫/mục), giờ công 300k → lãi 42–53% khi không cam kết. Lý do đổi: bản 17:20 lấy giờ công gần như thủ công; hosting chuyển WordPress thường miễn phí.
2. ~~(Điều kiện «duy trì» đã thay bằng dòng 20:09 bên dưới: chỉ trả năm)~~ **Duy trì 12 tháng = miễn phí khởi tạo + 200 mục đầu.** «Duy trì» = `subscriptions.commitment_months ≥ 12` (đã có trong spec #1312): trả trước 12 tháng, hoặc trả hằng tháng có cam kết 12 tháng. Nghỉ trước hạn: trả lại (12 − số tháng đã dùng) ÷ 12 × giá niêm yết của phần đã miễn (ghi trong điều khoản dịch vụ; không giữ dữ liệu của khách để đòi khoản này). Ngưỡng 200 phủ An Vinh (59 mục), SGC (~150), gần hết CPE (~300); tốn ~0,7 tr = 24% doanh thu năm đầu gói 299k, 14% gói 499k. Loại: 100 mục (không phủ khách song ngữ), 500 mục (quá 35% doanh thu năm đầu gói 299k), ngưỡng theo gói (khó giải thích), hoàn dần vào hóa đơn (cần sổ số dư mới, chưa có).
3. ~~(Mức 500 mục đã bỏ theo bản 22:46: ưu đãi khách cũ chờ owner chốt mức)~~ **Khách cũ của Bảo Sơn:** miễn phí tới 500 mục khi duy trì 12 tháng, hạn 30/06/2027 — là một chương trình khuyến mại chỉ áp cho danh sách tài khoản (mục 4); trước khi có bộ khuyến mại, nhân viên áp tay và ghi lý do.
4. **Chương trình và mã khuyến mại** (khu quản trị nền tảng, việc COUNCIL của phòng TT): giảm %, giảm tiền, tặng số lượng (mục chuyển, tháng, chữ AI), kéo dài dùng thử; nhập mã hoặc tự áp cả chiến dịch; giới hạn thời gian, tổng lượt, lượt mỗi tài khoản, mức giảm tối đa mỗi đơn, tổng ngân sách; mặc định một mã mỗi đơn (ưu đãi duy trì 12 tháng là điều khoản giá, cộng được); không kéo phần AI dưới giá vốn; mã giảm trên 50% hoặc ngân sách lớn cần owner duyệt; tách khỏi «Mã giảm giá» của cửa hàng khách (`coupons` theo site). Trần giảm giá để trong cấu hình, mặc định 50%: Nghị định 239/2026/NĐ-CP (hiệu lực 26/6/2026) được nhiều nguồn nói đã bỏ trần 50% và bỏ thông báo Sở Công Thương với giảm giá, nhưng nguồn khác nói Thông tư 39/2025/TT-BCT vẫn áp — kế toán hoặc luật sư xác nhận văn bản gốc. Màn hình quản lý: chờ owner thiết kế.

**Owner 11/12/2026 20:09 (thay mục 2 và điều kiện ở mục 3 của bản 19:51):** «Bắt buộc trả trước 12 tháng mới miễn phí giới hạn, không thì thu phí.» Miễn khởi tạo + 200 mục (khách cũ của Bảo Sơn: 500 mục) **chỉ khi trả trước 12 tháng thuê website**; trả theo tháng, kể cả có cam kết, tính đủ phí chuyển. Bỏ khoản trả lại khi nghỉ sớm (không còn cần điều khoản dịch vụ cho khoản này).

**Owner duyệt 11/12/2026 22:46 — «Chuyển và tối ưu website cũ» (thay toàn bộ cách tính phí chuyển của các bản 17:20, 19:51, 20:09; canvas 1797004029-a010).** Owner: «cần phải tính theo đầu giá bài viết; mỗi bài viết phải viết lại nội dung chuẩn hoá, tối ưu, chuẩn seo/geo… toàn bộ nội dung, hình ảnh, các thuộc tính đều phải tối ưu»; công cụ MCP tạm thời chỉ Bảo Sơn dùng, chưa cấp cho khách; miễn phí chỉ một phần.
- Giá (chưa VAT): phí khởi tạo 1.990.000 ₫ (website không phải WordPress 2.990.000 ₫); trang 150.000 ₫; bài 120.000 ₫; sản phẩm 140.000 ₫; thêm bản tiếng Anh 60.000 ₫/mục; thêm bản Trung, Nhật, Hàn: 140.000 ₫/trang hoặc bài, 90.000 ₫/sản phẩm; từ 50 mục giảm 10%, từ 200 mục giảm 20% (mỗi bản ngôn ngữ là một mục); trên 1.000 mục báo giá. Bằng ~55–60% giá viết mới vì đã có nội dung gốc; lãi ước 44–57%.
- Mỗi mục gồm: viết lại chuẩn hóa, dễ đọc; tiêu đề và mô tả cho Google; đề mục; hỏi đáp cho AI tìm kiếm (GEO); liên kết nội bộ; ảnh đặt tên, chú thích, cắt chỉnh, nén; sản phẩm bảng thông số chuẩn, đúng danh mục; 301 từ đường dẫn cũ.
- Miễn phí một phần: **trả năm thuê website thì miễn phí khởi tạo**; tiền từng mục tính đủ. Khách cũ của Bảo Sơn và kích cầu: mã khuyến mại (#1487), có trần ngân sách.
- **Kho tin cũ lớn** (owner duyệt ngoại lệ): khách chọn bài còn giá trị để tối ưu; bài còn lại chuyển nguyên trạng vào mục lưu trữ, có 301, 10.000 ₫/bài.
- Ví dụ: An Vinh 27 trang, 22 bài, 10 sản phẩm = 7,28 tr + khởi tạo; SGC Việt + Nhật ~152 mục ~16,8 tr + khởi tạo (báo giá SGC 2026 viết mới ~420k/trang 3 ngôn ngữ); CPE ước 230 mục Việt + Anh ~17,6 tr + khởi tạo.
- **Khách cũ đã làm website với Bảo Sơn (owner duyệt 11/12/2026 22:52):** miễn phí khởi tạo kể cả trả theo tháng + giảm 20% tiền nội dung (tính sau giảm theo số lượng; ví dụ SGC ~16,8 tr còn ~13,5 tr), hạn 30/06/2027. Chạy bằng chương trình khuyến mại chỉ áp cho danh sách tài khoản (#1487); không in trên bảng giá công khai; trước khi có bộ khuyến mại, nhân viên áp tay và ghi lý do.

## 5. Thứ tự triển khai

1. **P0 · Hệ thống chạy được cho website thật** (An Vinh và các khách sau). Gồm: sửa lỗi hỗ trợ tiếp cận ở trang bài viết (97 → 100) và đưa trang chi tiết vào cổng đo cwv; đợt mở lại hàng chờ (#1315, #906, #1274, #1182, #1269); **soát độ khớp giữa màn hình thật và thiết kế** (Admin Shell + Canvas) rồi sửa theo danh sách ưu tiên; An Vinh hoàn tất lát B và chạy trên tên miền riêng; storefront đủ các mục SEO, form, Zalo.
2. **P1 · Bán được.** Gồm: mô hình 1 gói = 1 website + bảng giá mới (COUNCIL #1312); cổng thanh toán (giai đoạn đầu WHMCS); trang /bang-gia; luật gói Miễn phí; bộ tuân thủ BVDLCN; xuất Excel + ZIP; cổng CI chặn Hiệu suất ≥ 90 (COUNCIL); công cụ «Kiểm tra website».
3. **P2 · Khác biệt.** Gồm: bảng thuật ngữ ngành; form hỏi giá B2B; mẫu website theo ngách (A1, A2, B1); Content Import API + MCP server; AI hỗ trợ khách.
4. **P3 · Mở rộng.** Gồm: chương trình đại lý; trình hướng dẫn chuyển nhà trong ứng dụng; giỏ hàng, COD, VietQR đầy đủ; Meilisearch; dịch vụ bản chạy độc lập. Đăng nhập không mật khẩu giai đoạn 2 (#1296) chạy theo lịch riêng: sớm nhất 2–4 tuần sau bản 28.
