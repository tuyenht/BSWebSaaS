# ADR‑22 — First‑party collector + fan‑out server‑side + Consent Mode v2 + `site_integrations`

- **Trạng thái:** **Chấp nhận (Accepted) 09/12/2026 cho website thu khách liên hệ (brochure)** — owner 08/12 23:54 ưu tiên theo dõi chuyển đổi; hội đồng và kế hoạch PR ở issue #1387. Phần thương mại (Quyết định 6) vẫn dự phòng, không dựng. Các điểm chốt khi hiện thực: mục «Chốt 09/12/2026» bên dưới; chỗ nào khác các Quyết định 1–5 thì mục đó thắng.
- **Hiện thực:** từ 09/12/2026 theo kế hoạch PR ở #1387. tracking‑domain suy từ `config('tenancy.base_domains')` (zero hardcode).
- **Liên quan:** ADR‑04 · ADR‑21 (CSP/nonce) · Forms/Turnstile · RLS đa tenant. **Nguồn spec:** `docs/tracking_integrations_spec.md`, `docs/tracking_storefront_impl.md`.

## Bối cảnh
- Re‑marketing đa nền tảng (Meta/Google/TikTok) cần né adblock/ITP + sống khi 3p‑cookie chết. Đa tenant **cách ly tuyệt đối** (pixel/audience/consent per `site_id` + RLS). VN Luật Bảo vệ dữ liệu cá nhân 91/2025/QH15 + Nghị định 356/2025/NĐ-CP (hiệu lực 01/01/2026, thay Nghị định 13/2023) + GDPR: tag marketing chỉ fire **sau đồng ý**.
- `CatalogMode` = **brochure** (An Vinh, lead‑gen — ẩn giá/đặt hàng) / **commerce** (P2). Tracking hỗ trợ cả hai.

## Quyết định
1. **Collector first‑party** (`/_e` hoặc `sgtm.<PRIMARY_BASE>`) → **queue Valkey/Horizon** → **fan‑out server‑side** (Meta CAPI · GA4 MP/Enhanced Conversions · TikTok Events API) với **token giữ server**, **hash PII SHA‑256**, **event_id** dedup client↔server. Client chỉ 1 beacon first‑party (~6–8KB) + bắt click‑id (`gclid/fbclid/ttclid`).
2. **`site_integrations(site_id, provider, enabled, public_id, secret_enc, position, strategy, consent_category, updated_at)`** — `secret_enc` **mã hoá at‑rest, không lộ client**; RLS. ADR‑21 đọc CSP động từ đây.
3. **Consent Mode v2** (4 tín hiệu `ad_storage/analytics_storage/ad_user_data/ad_personalization`) + **consent record** + banner **đa ngôn ngữ theo locale** (deliverable riêng) + tôn trọng **GPC/DNT**. Nhóm marketing chờ đồng ý; analytics có thể chạy sớm (per nhóm).
4. **Attribution lead:** `gclid/fbclid/ttclid` + `utm_*` (first+last touch) đính vào `form_submissions` (cột riêng có index **hoặc** `data.attribution` JSONB shape chuẩn) → **Offline Conversion Upload** (cấu hình trạng thái lead nào = chuyển đổi).
5. **Storefront:** MỘT Blade partial `theme::partials.tracking` (khe `head/body_start/body_end`) + `strategy` (ADR‑21). Hardening `/_e` (rate‑limit/size/schema/CORS); **retry + Dead‑Letter + idempotency** theo `event_id`; **preview không bắn tracking**.
6. **Commerce (P2 — dự phòng schema, KHÔNG dựng GĐ1):** event item‑level (`view_item/add_to_cart/purchase…`), `value+currency=VND integer`, **`purchase` từ ĐƠN HÀNG server** (authoritative, dedup `order_id`); feed catalog khớp `product_grid` IDs.

## [COUNCIL] Thay đổi
- **Schema:** `site_integrations` (+RLS, secret mã hoá at‑rest); attribution trên `form_submissions`.
- Collector endpoint + queue fan‑out jobs + event‑name mapping table (schema chung → tên riêng mỗi nền tảng).
- Consent store (Consent Mode v2). Hạ tầng **sGTM** (Cloud Run vs tự host — chi phí). **Analytics store tách Postgres OLTP** (event không ghi OLTP realtime).
- **White‑label:** brand/tên miền nền tảng = **config** (`platform.name`, `sgtm.<PRIMARY_BASE>` suy động) — **zero hardcode** `baoson.net`. Claude Code tra key sẵn có (`BASE_DOMAINS`/`config('tenancy.*')`), không tạo hằng mới.

## Hệ quả
- **+** Đo lường bền cookieless; cách ly tenant; re‑marketing đa kênh; offline conversion cho lead‑gen; CWV giữ ≤30KB/LCP≤1.5s nhờ server‑side.
- **−** Hạ tầng nặng (collector/queue/sGTM/analytics store/consent); nhiều COUNCIL → **hoãn sau An Vinh brochure**.

## Test‑first (Pest)
- `SiteIntegrationsRlsTest` — RLS cách ly; `secret_enc` không trả client.
- `ConsentGatingTest` — marketing bị chặn trước đồng ý; Consent Mode v2 set 4 tín hiệu.
- `EventDedupTest` — `event_id` chống đếm đôi client↔server.
- `LeadAttributionTest` — click‑id/utm lưu vào `form_submissions`; offline‑conversion mapping theo trạng thái lead.
- `CollectorHardeningTest` — rate‑limit/size/schema/CORS; re‑validate config server (id regex, webhook scheme, provider allow‑list).
- `PreviewNoTrackingTest` — admin preview không bắn event.

## Chốt 09/12/2026 (hội đồng #1387, bản 3)
1. **Không sGTM.** Collector là route `POST /_e` trên chính tên miền của website (kiểu `/_view`, `/_click`: không phiên, không CSRF) → hàng đợi Valkey/Horizon → job gửi Meta CAPI / GA4 MP / TikTok Events API. Không có tên miền theo dõi riêng (CNAME); bảng thiết kế có ô này, khi port bỏ và ghi là chỗ lệch.
2. **Không kho sự kiện.** Sự kiện không ghi Postgres. Sức khỏe đếm trong Valkey; mỗi ngày gộp một dòng `tracking_daily_stats(site_id, provider, day, sent, failed)`.
3. **Collector chỉ nhận lượt xem/bấm.** Từ chối tên sự kiện khách liên hệ/chuyển đổi và mọi trường dữ liệu cá nhân. Origin đúng host, ≤ 4 KB, danh sách tên sự kiện, giới hạn tốc độ theo IP + website, trả 204.
4. **Sự kiện khách liên hệ chỉ gửi từ máy chủ** (FormSubmissionController). Lý do: trang sau khi gửi biểu mẫu mang cookie phiên nên không in thẻ trình duyệt (SiteEmbedCode). Nguồn gắn từ cookie first-party mà request mang theo (`_ga`/`_ga_<id>`, `_fbp`/`_fbc`, `_ttp`) và trạng thái đồng ý; không có thì không gửi nền tảng đó. `event_id` chung cho pixel và API (Meta, TikTok tự gộp); máy chủ chặn gửi lại bằng `SETNX` 48 giờ. Dữ liệu cá nhân băm SHA-256 trước khi vào hàng đợi; job gọi API ngoài transaction.
5. **Đồng ý:** nhóm cần thiết / đo lường / quảng cáo / chức năng. Thẻ đo lường Google chạy Consent Mode v2 mặc định `denied`; thẻ quảng cáo chế độ cơ bản (không tải trước khi đồng ý). Kiểm đồng ý và GPC trong trình duyệt (trang được cache ở edge). Bản ghi kiểm chứng: `consent_notices` (bản chụp nội dung banner theo locale, version) + `consent_records` (lựa chọn, GPC, nguồn, thời điểm); thu quyền UPDATE, DELETE chỉ cho dòng quá 36 tháng (policy RLS restrictive). «Tắt hỏi» chỉ miễn hỏi cho đo lường không định danh, có xác nhận + nhật ký kiểm toán. Banner trên website khách: chờ owner thiết kế.
6. **`site_integrations`:** `secret_enc` mã hóa bằng `SecretCipher`, `secret_last4`; `position/strategy/consent_category` lấy từ registry công cụ trong mã, không lưu theo dòng. Thiết lập cấp website ở `site_settings` nhóm `tracking`. Khóa bí mật không vào thuộc tính Livewire, cache hay payload job.
7. **Khóa gói:** `tracking.integrations` (mọi gói; gồm gửi sự kiện khách liên hệ từ máy chủ) và **`tracking.server_side`** (bản sao máy chủ cho lượt xem/bấm, sức khỏe + gửi thử, webhook CRM, báo chuyển đổi offline) — miễn phí hay bán thêm do cấu hình gói.
8. **Attribution:** bảng `lead_attributions` (cột thật cho click-id, first/last touch JSONB, đồng ý quảng cáo lúc gửi), không nhét vào `form_submissions.data`. Báo «khách đã chốt» lên nền tảng để sau: cần trạng thái mới cho khách liên hệ (bảng thiết kế chưa có) và OAuth Google Ads.
9. **Webhook CRM:** HMAC-SHA256 + mốc thời gian, thử lại, chặn SSRF (https, ghim IP đã phân giải, chặn dải nội bộ/link-local/metadata, không theo chuyển hướng, giới hạn thời gian/kích thước); gửi `ulid`, không gửi id số.

## Phụ thuộc
ADR‑21 (CSP; nonce và `spatie/laravel-csp` đã bỏ — xem ADR-21 mục «Chốt 09/12/2026»).
