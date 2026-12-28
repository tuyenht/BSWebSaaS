# Phòng BSWebSaaS-TT2

Chạy bằng `/bs:phong TT2`. Lệnh đó đọc `docs/handoff/chung.md` + file này trên `origin/main` mới nhất, kiểm điều kiện từng việc theo đúng lệnh ghi dưới đây, rồi làm việc đầu tiên đủ điều kiện mà chưa xong.

## Việc 1. Tích hợp & theo dõi (ADR-22)

- **Issue:** #1387 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** làm ngay. Bước 1 đã xong (đề xuất bản 3 ở #1387); phần viết mã theo khuyến nghị của đề xuất, không chờ duyệt (owner 09/12). PR nào sửa `FeatureRegistry.php` khi #1395 (billing, #1312) còn mở thì dựng xong rồi rebase sau khi #1395 merge, không thêm trùng khóa `tracking.integrations`/`trial.readonly`.
- **Xong khi:** các PR theo kế hoạch đã duyệt đều merge; feature-status.md ghi «Tích hợp & theo dõi» là đã chạy.

```
Nhiệm vụ: đưa «Tích hợp & Theo dõi» từ thiết kế thành chạy thật. Nguồn duy nhất, đọc hết trước khi làm:
 - docs/adr/ADR-22-first-party-tracking.md (Draft: collector first-party → hàng đợi → gửi máy chủ Meta CAPI / GA4 MP + Enhanced Conversions / TikTok Events API; bảng site_integrations có secret_enc; Consent Mode v2 + lưu bản ghi đồng ý; gắn gclid/fbclid/ttclid + utm vào form_submissions; danh sách test-first),
 - docs/tracking_integrations_spec.md (§7 các điểm COUNCIL còn mở), docs/tracking_storefront_impl.md, docs/adr/ADR-21-csp-nonce-cookieless.md,
 - bảng canvas project/c-integrations-panel.dc.html (nhúng ở Cài đặt › Tích hợp & Theo dõi của 01-khung-quan-tri).
Hiện trạng main: chỉ có xác minh Google Search Console / Bing / Facebook (app/Modules/Admin/Livewire/IntegrationsSettings.php); đếm lượt bấm nút liên hệ đã có (Storefront ContactClickCounter, sự kiện contact_click). Xem docs/notes/feature-status.md.
Bước 1 — COUNCIL (comment đề xuất vào #1387 rồi làm luôn theo khuyến nghị): ADR-22 đang Draft và ghi «Deferred cho An Vinh»; owner 08/12/2026 23:54 ưu tiên theo dõi chuyển đổi cho các website như An Vinh → trình đề xuất chấp nhận ADR-22, bỏ Deferred, chốt các mục §7 của spec (dedup event_id, consent theo nhóm, preview không bắn, tag health, sGTM tự host hay dịch vụ, nơi lưu sự kiện ngoài Postgres OLTP), kèm kế hoạch PR mỗi PR một việc.
Sau khi duyệt, thứ tự gợi ý: site_integrations + RLS + secret mã hóa + màn port 1:1 → partial storefront + CSP theo công cụ bật + consent (đối chiếu Luật Bảo vệ dữ liệu cá nhân 91/2025/QH15 và Nghị định 356/2025/NĐ-CP — đã thay Nghị định 13/2023 từ 01/01/2026; đồng ý phải lưu được để kiểm chứng thời điểm và nội dung) → collector + fan-out máy chủ → attribution lead → webhook CRM có ký HMAC + thử lại → khung chat nhúng.
Hiệu năng: mặc định không thẻ nào bật; job cwv (LCP ≤ 1.5s, JS ≤ 30KB của mình) phải xanh trên trang đo; đo thêm một lần khi bật GA4 + Meta Pixel và báo con số.
Bảo mật: mọi dữ liệu theo site_id + RLS; khóa bí mật không ra trình duyệt; settings.manage cho mọi thao tác ghi; Livewire public method authorize + validate; collector giới hạn tốc độ/kích thước/schema.
Lưu ý canvas: bảng thiết kế còn ghi «Nghị định 13/2023» — khi port, ghi theo luật hiện hành và báo owner chỗ lệch (không tự sửa canvas).
Khi phần chạy phía trình duyệt + gửi máy chủ hoạt động trên main: cập nhật feature-status.md; owner cho phép sửa canvas đúng 2 chỗ: bỏ «soon» của ô «Đo chuyển đổi, quảng cáo bám đuổi» trong project/c-bang-gia-cong-khai.dc.html và của dịch vụ adsetup trong project/ai-quota.js (đổi PR_TRACE.track.st thành 'live'). Không sửa gì khác trên canvas.
Chờ owner quyết: phần nâng cao (gửi từ máy chủ, tên miền theo dõi riêng, webhook CRM) miễn phí hay bán thêm ~99.000 ₫/tháng — làm khóa tính năng riêng tracking.server_side để bật/tắt được cả hai cách.
```

## Việc 2. Chuyển nhà bằng MCP + AI (owner 11/12/2026)

- **Issue:** #1484 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay. Phần tracking còn lại đang chờ owner thiết kế (#1387), nên việc này làm song song; không sửa cùng tệp với PR tracking đang mở.
- **Xong khi:** như mục «Xong khi» của #1484.

```
Làm issue #1484 theo đúng thứ tự trong issue. Nguồn: product-direction §4 (owner duyệt 11/12/2026 mục 3, 5, 6) và dòng «Chuyển nhà bằng AI» ở đầu tệp đó. Bước 1 (lõi nhập) và 2 (MCP) là COUNCIL §2: comment đề xuất + 1 khuyến nghị vào #1484 rồi làm luôn; PR tầng owner, review Opus + Fable 5.2. Lõi chỉ tạo bản nháp, qua Policy + RLS + quy trình duyệt, chống trùng, nhật ký; token MCP gắn một website, quyền tối thiểu, thu hồi được. Thí điểm SGC rồi CPE chỉ trên website chạy thử, không đụng website thật của khách và không đụng prod (bước cần server: issue server-task, CLAUDE.md §8 bước 8). Không thiết kế màn hình; giao diện website khách mức 2–3 không phải việc của phòng.
```

## Việc 3. Thanh đồng ý cookie trên website khách + bỏ Messenger Chat (owner 12/12/2026 23:08)

- **Issue:** #1387 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay, **làm trước Việc 2** (đây là chỗ chặn quảng cáo bám đuổi lớn nhất). Việc 2 đang có PR mở thì xong PR đó rồi chuyển sang việc này.
- **Xong khi:** các PR dưới đây merge; trên website đo, khách chưa chọn thì Google Ads/Meta/TikTok không chạy, bấm «Đồng ý tất cả» thì chạy ngay không cần tải lại trang; job cwv xanh.

```
Bảng thiết kế (owner yêu cầu vẽ, canvas bản 1797092302-f2d4): project/c-dong-y-cookie.dc.html. Port 1:1, không thêm bớt giao diện.
Backend đã có trên main, dùng lại, không viết lại: app/Modules/Storefront/Tracking/Consent/ (ConsentCookie «__Host-bs_consent» `v2.<analytics><ads><functional>.<locale>:<version>[~…]` (tối đa 8 câu trả lời; chỉ host đó, Secure, Path=/, không Domain nên cần HTTPS; trang HTTPS không đọc «bs_consent» thường và xoá bản của chính host. Trang HTTP thường — tên miền riêng của khách khi chưa bật HTTPS, nơi trình duyệt bỏ cookie `__Host-` — ghi và đọc «bs_consent» thường, chỉ host đó (không Domain, không Secure); máy chủ chỉ đọc tên này khi request không qua HTTPS (`isSecure()` theo trusted proxy hiện có) và «bs_consent» là bản cookie consent duy nhất (đếm chung cả hai tên: trên HTTP một bản `__Host-` chỉ có thể là cookie cài cắm, nên có nó là không có lựa chọn); qua HTTPS chỉ đọc `__Host-`, đúng một bản; Cookie header dài hơn 8192 byte thì không đọc gì. Nhánh HTTP này chỉ dành cho tên miền riêng của khách, không bao giờ cho subdomain nền tảng: ở đó máy chủ (`ResolvedHost::isPlatformSubdomain`) chỉ đọc `__Host-` kể cả khi request là HTTP, và trang in cờ `"s":1` trong cấu hình để island luôn dùng `__Host-` kể cả trên `http:`. Hiện trên prod nhánh này không chạm tới được: origin trả 308 cho mọi request HTTP sang HTTPS), ConsentNotices theo site × ngôn ngữ × phiên bản, ConsentRecord, RecordConsent POST /_consent), IntegrationsSettings.consent_mode, GoogleTag (INIT mặc định denied, gads giữ chờ consent update).
PR A — storefront (tầng owner vì §2 + quyền riêng tư; review Opus + Fable 5.2):
 - Partial Blade thanh (mục 1–2 bảng) + hộp Cài đặt cookie (mục 3) + liên kết «Cài đặt cookie» ở chân trang mọi mẫu (mục 4); đảo Alpine ≤ 6 KB gzip, nạp sau nội dung; thanh position:fixed (CLS 0); hộp là dialog modal có giữ focus, Esc/X đóng không đổi gì; ba nút cùng cỡ; không ô đánh dấu sẵn; không nút X trên thanh.
 - Chỉ hiện khi website bật ít nhất một công cụ cần xin phép và consent_mode ≠ off; nhóm không có công cụ thì ẩn; dòng «Đang dùng» lấy từ công cụ đã bật.
 - Bấm chọn: ghi cookie __Host-bs_consent (trang HTTP: bs_consent chỉ host đó), POST /_consent (source banner|settings|withdraw, gpc), gọi gtag('consent','update',…) đủ 4 tín hiệu Consent Mode v2, nhả gads đang giữ; Meta Pixel / TikTok Pixel chỉ in sau khi Quảng cáo = bật, dùng chung event_id với gửi máy chủ.
 - GPC/DNT: mục Quảng cáo khóa tắt, hiện dòng giải thích (mục 3b). Hỏi lại khi phiên bản thông báo đổi hoặc sau 12 tháng.
 - Câu chữ mặc định vi + en trong lang/*.json; website đã xuất bản bản riêng thì lấy từ ConsentNotices::current().
 - Test: ConsentGatingTest (chưa chọn → không in thẻ quảng cáo; đồng ý → in; GPC → không), Query Budget trang chủ không tăng, axe 0 lỗi, tap-check, asset-budget.
PR B — quản trị (mục 5 bảng): khối «Thông báo cookie» trong Tích hợp & theo dõi: sửa theo ngôn ngữ, xem trước, dịch AI qua TextTranslator, «Xuất bản bản mới» gọi ConsentNotices::publish (settings.manage), danh sách phiên bản; tỉ lệ lượt chọn 30 ngày đọc từ bảng tổng hợp theo ngày (bảng mới = COUNCIL, comment đề xuất vào #1387 rồi làm). Màn chưa có trên shell thì nhúng như các khối khác của c-integrations-panel.
PR C — dòng 176 (owner duyệt 12/12/2026 23:27 «Ok đồng ý xoá»): bỏ «Facebook Messenger Chat» khỏi danh mục công cụ (Meta đã ngừng plugin chat). Website đã lưu Page ID: không in script nữa, chuyển Page ID thành kênh Messenger (m.me/<Page ID>) của Nút liên hệ nổi nếu kênh đó đang trống, ghi Audit, hiện thông báo một lần trong Tích hợp & theo dõi «Facebook đã ngừng khung chat Messenger; đã chuyển sang nút Messenger trong Nút liên hệ nổi». Không sửa canvas c-integrations-panel (dòng messenger còn trên bảng: báo owner trong danh sách việc).
Không thiết kế màn hình; chỗ bảng thiếu ghi «⏸ chờ owner thiết kế».
```

## Việc 4. Port các bảng canvas vẽ ngày 18/12 (owner 18/12/2026 17:06)

- **Issue:** #1812, #1780, #1760, #1763, #1762, #1742, #1740 (báo cáo bằng comment vào từng issue)
- **Điều kiện bắt đầu:** ngay; port theo bản canvas mới nhất (`chung.md`).
- **Xong khi:** mỗi issue có PR đã merge theo đúng tầng, hoặc comment ghi rõ đang chờ gì.

```
Thứ tự (lỗi người dùng gặp thật trước):
1) #1812 — bước 2 đăng nhập sau khi khóa truy cập không dùng được (owner gặp trên điện thoại 18/12): câu báo nói cả «máy chưa có khóa», ô mã lên trên làm nút chính, «Thử lại khóa truy cập» thành nút phụ. §2 → tầng owner.
2) #1780 — đổi email 3 bước (xác nhận là bạn ở giữa), lời lỗi nguyên văn lang. §2 → tầng owner.
3) #1760 — liên hệ «Bị giữ lại»: nhãn riêng, «Đưa vào hộp thư», câu «tệp không được giữ». Cờ phân biệt «bị giữ» với «thư rác» là schema → COUNCIL (đề xuất + 1 khuyến nghị trên issue rồi làm). Phòng TT3 (#1818) cần cờ này để tính liên hệ bị giữ vào số báo «chưa xem lại» — comment cho TT3 khi cờ đã có trên main.
4) #1763 — các trạng thái khối «Thông báo cookie» (mục 5b bảng cookie).
5) #1762 (60 lần/phút), #1742 (3 mức nhắc mã khôi phục, thêm .auth-alert--warn vào auth.css), #1740 (ổ khoá + nút mắt + «← Quay lại đăng nhập»).
```
