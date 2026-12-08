# Phòng BSWebSaaS-TT2

Chạy bằng `/bs:phong TT2`. Lệnh đó đọc `docs/handoff/chung.md` + file này trên `origin/main` mới nhất, kiểm điều kiện từng việc theo đúng lệnh ghi dưới đây, rồi làm việc đầu tiên đủ điều kiện mà chưa xong.

## Việc 1. Tích hợp & theo dõi (ADR-22)

- **Issue:** #1387 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** Bước 1 làm ngay. Phần viết mã chỉ khi CẢ HAI đúng: (a) owner đã comment duyệt trong #1387 (`gh api repos/tuyenht/BSWebSaaS/issues/1387/comments --jq '.[]|select(.user.login=="tuyenht")|.body'` có chữ «duyệt»); (b) `git grep -q "'site.pages_max'" origin/main -- app/Modules/Tenancy/Registry/FeatureRegistry.php` thành công (PR 3 của #1312 đã merge).
- **Xong khi:** các PR theo kế hoạch đã duyệt đều merge; feature-status.md ghi «Tích hợp & theo dõi» là đã chạy.

```
Nhiệm vụ: đưa «Tích hợp & Theo dõi» từ thiết kế thành chạy thật. Nguồn duy nhất, đọc hết trước khi làm:
 - docs/adr/ADR-22-first-party-tracking.md (Draft: collector first-party → hàng đợi → gửi máy chủ Meta CAPI / GA4 MP + Enhanced Conversions / TikTok Events API; bảng site_integrations có secret_enc; Consent Mode v2 + lưu bản ghi đồng ý; gắn gclid/fbclid/ttclid + utm vào form_submissions; danh sách test-first),
 - docs/tracking_integrations_spec.md (§7 các điểm COUNCIL còn mở), docs/tracking_storefront_impl.md, docs/adr/ADR-21-csp-nonce-cookieless.md,
 - bảng canvas project/c-integrations-panel.dc.html (nhúng ở Cài đặt › Tích hợp & Theo dõi của 01-khung-quan-tri).
Hiện trạng main: chỉ có xác minh Google Search Console / Bing / Facebook (app/Modules/Admin/Livewire/IntegrationsSettings.php); đếm lượt bấm nút liên hệ đã có (Storefront ContactClickCounter, sự kiện contact_click). Xem docs/notes/feature-status.md.
Bước 1 — COUNCIL (comment đề xuất vào #1387 rồi dừng chờ owner): ADR-22 đang Draft và ghi «Deferred cho An Vinh»; owner 08/12/2026 23:54 ưu tiên theo dõi chuyển đổi cho các website như An Vinh → trình đề xuất chấp nhận ADR-22, bỏ Deferred, chốt các mục §7 của spec (dedup event_id, consent theo nhóm, preview không bắn, tag health, sGTM tự host hay dịch vụ, nơi lưu sự kiện ngoài Postgres OLTP), kèm kế hoạch PR mỗi PR một việc.
Sau khi duyệt, thứ tự gợi ý: site_integrations + RLS + secret mã hóa + màn port 1:1 → partial storefront + CSP theo công cụ bật + consent (đối chiếu Luật Bảo vệ dữ liệu cá nhân 91/2025/QH15 và Nghị định 356/2025/NĐ-CP — đã thay Nghị định 13/2023 từ 01/01/2026; đồng ý phải lưu được để kiểm chứng thời điểm và nội dung) → collector + fan-out máy chủ → attribution lead → webhook CRM có ký HMAC + thử lại → khung chat nhúng.
Hiệu năng: mặc định không thẻ nào bật; job cwv (LCP ≤ 1.5s, JS ≤ 30KB của mình) phải xanh trên trang đo; đo thêm một lần khi bật GA4 + Meta Pixel và báo con số.
Bảo mật: mọi dữ liệu theo site_id + RLS; khóa bí mật không ra trình duyệt; settings.manage cho mọi thao tác ghi; Livewire public method authorize + validate; collector giới hạn tốc độ/kích thước/schema.
Lưu ý canvas: bảng thiết kế còn ghi «Nghị định 13/2023» — khi port, ghi theo luật hiện hành và báo owner chỗ lệch (không tự sửa canvas).
Khi phần chạy phía trình duyệt + gửi máy chủ hoạt động trên main: cập nhật feature-status.md; owner cho phép sửa canvas đúng 2 chỗ: bỏ «soon» của ô «Đo chuyển đổi, quảng cáo bám đuổi» trong project/c-bang-gia-cong-khai.dc.html và của dịch vụ adsetup trong project/ai-quota.js (đổi PR_TRACE.track.st thành 'live'). Không sửa gì khác trên canvas.
Chờ owner quyết: phần nâng cao (gửi từ máy chủ, tên miền theo dõi riêng, webhook CRM) miễn phí hay bán thêm ~99.000 ₫/tháng — làm khóa tính năng riêng tracking.server_side để bật/tắt được cả hai cách.
```

