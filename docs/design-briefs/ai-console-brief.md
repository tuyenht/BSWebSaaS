# Brief — Console nền tảng: Điều phối AI (⏸ chờ thiết kế, chờ owner duyệt)

Đặc tả backend: `docs/notes/ai-platform.md`. Prompt dưới đây gửi nguyên văn cho Claude Design.

```text
Bối cảnh: BSWebSaaS — SaaS website builder đa tenant, đa ngôn ngữ của Bảo Sơn; admin phong cách Velzon
(AdminKit). Đây là màn của CONSOLE NỀN TẢNG (mặt «Nền tảng», khung board 01), chỉ nhân sự Bảo Sơn thấy.
Khách hàng (website) KHÔNG BAO GIỜ thấy màn này, không thấy tên nhà cung cấp hay model: họ chỉ mua gói và
dùng «từ AI» / «lượt tạo ảnh» (đã có board «Gói & mức dùng», ai-quota.js — giữ nguyên, không vẽ lại).

Mục tiêu người dùng (Quản trị nền tảng, không phải kỹ sư AI): thêm nhà cung cấp AI và khoá API; chọn model
nào làm việc nào (chất lượng trước, giá sau); biết mỗi tháng AI tốn bao nhiêu và lãi bao nhiêu theo gói;
được báo ngay khi một nhà cung cấp lỗi hoặc sắp chạm trần chi tiêu.

Đặt trong Cài đặt nền tảng › «AI» — 5 tab:
1. Tổng quan: giá vốn tháng này / trần; doanh thu gói có AI; lãi gộp; biểu đồ giá vốn 30 ngày theo nhà cung
   cấp; «Cần chú ý» (nhà cung cấp lỗi, gần chạm trần 80%, khoá sắp hết hạn, việc không còn tuyến chạy được).
2. Nhà cung cấp: danh sách (tên, loại kết nối, năng lực: Chữ · Bài dài · Ảnh · Tìm kiếm, trạng thái sức khoẻ,
   chi tiêu hôm nay / trần ngày, cam kết không huấn luyện + điều khoản dữ liệu: có/chưa). Thêm/sửa: tên, loại
   (Anthropic, OpenAI, Gemini, xAI, Groq, tương thích OpenAI + địa chỉ), khoá API (ô mật: «Đã lưu · không xem
   lại được · Thay»), nút «Kiểm tra kết nối», trần chi tiêu ngày, công tắc tạm dừng. Chỉ được bật khi đã đánh
   dấu cam kết dữ liệu.
3. Model: theo nhà cung cấp; năng lực; hạng chất lượng; giá vốn (vào/ra mỗi triệu token, mỗi ảnh, mỗi lượt
   tìm) có «hiệu lực từ ngày» — sửa giá = thêm dòng mới, xem lịch sử giá.
4. Việc & tuyến: bảng các VIỆC cố định (Dịch trang · Gợi ý SEO · Dịch nhãn · Viết lại đoạn · Mẫu email · Viết
   bài · Nghiên cứu tìm kiếm · Tạo ảnh). Mỗi việc: model chính + dự phòng (kéo thả thứ tự; chỉ chọn được model
   đủ năng lực), tham số đơn giản (ví dụ ảnh: chất lượng Thường/Cao, cỡ), ghi đè theo gói (ví dụ gói Doanh
   nghiệp dùng ảnh chất lượng cao), «Thử nghiệm»: chia 10% cho model mới. Cạnh mỗi model hiện điểm đối chiếu
   gần nhất (chất lượng · giá vốn mỗi lần · độ trễ) và cảnh báo nếu chưa qua đối chiếu.
5. Nhật ký & báo cáo: lọc theo ngày/website/việc/nhà cung cấp/kết quả (thành công · lỗi · dùng dự phòng · từ
   chối vì hết hạn mức); báo cáo tháng: giá vốn · doanh thu · lãi theo gói và theo website; xuất CSV.

Quyền: Quản trị nền tảng sửa mọi thứ; Nhân viên thanh toán chỉ xem Tổng quan + Báo cáo; Nhân viên hỗ trợ chỉ
xem Nhật ký của một website. Người không có quyền thấy câu giải thích, không thấy nút.

Bắt buộc cho người không rành kỹ thuật: trạng thái trống (chưa có nhà cung cấp nào: hướng dẫn 3 bước) · đang tải
· lỗi bằng lời thường («Không kết nối được tới nhà cung cấp — kiểm tra khoá API») · không ngõ cụt ·
mobile-first · tương phản WCAG AA. Mọi thao tác nguy hiểm (xoá khoá, tắt nhà cung cấp đang là tuyến chính)
có hộp xác nhận nêu hậu quả («3 việc sẽ chuyển sang dự phòng»).

Dữ liệu thật (không lộ id số, dùng ulid): ai_providers (name, driver, status, no_training, dpa_signed_at,
daily_budget), ai_models (model, capabilities, quality_tier, status), ai_model_prices (giá, effective_from),
ai_task_routes (task, plan, position, model, params, share_pct), ai_usage_events / ai_usage_daily (số lần,
giá vốn micro-USD hiển thị thành USD và VND, đơn vị đã trừ, kết quả), ai_eval_runs (điểm, giá vốn, độ trễ).

Ràng buộc kỹ thuật: Livewire 4 + Blade + Tailwind 4, component <x-bs-admin::*>, icon Remix inline-SVG, KHÔNG
Bootstrap/Flux, chỉ token AdminKit. Đầu ra: prototype tương tác .dc.html (board mới trên canvas, nối khung 01)
+ README handoff theo mẫu docs/README.md, lưu vào design_handoff_ai-console/.
```
