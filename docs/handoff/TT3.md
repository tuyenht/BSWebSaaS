# Phòng BSWebSaaS-TT3

Chạy bằng `/bs:phong TT3`. Lệnh đó đọc `docs/handoff/chung.md` + file này trên `origin/main` mới nhất, kiểm điều kiện từng việc theo đúng lệnh ghi dưới đây, rồi làm việc đầu tiên đủ điều kiện mà chưa xong.

## Việc 1. Nghiệm thu website An Vinh

- **Issue:** #1388 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** đã comment báo cáo cuối vào #1388 (bảng vấn đề + số đo). **09/12: XONG** (báo cáo 08/12 17:53 UTC). #1320 do PR #1323 của phòng Design đóng; TT3 không chờ PR đó, chỉ đo lại trang bài viết khi phòng Design báo #1323 đã merge.

```
Nhiệm vụ: rà toàn diện website An Vinh (site thật đầu tiên) để đảm bảo chạy tốt, quản trị đủ, nhanh nhất, dễ theo dõi chuyển đổi và tương tác khách — owner ưu tiên việc này trước các màn hình chờ thiết kế.
Địa chỉ website: front-end hiện tại av1.baoson.net (nếu An Vinh đã có tên miền chính thức đang chạy thì dùng tên miền đó, ghi rõ đã đo trên địa chỉ nào). Gộp 2 issue P0 đang mở: #1320 (trang chi tiết bài viết: hỗ trợ tiếp cận 97 → sửa và thêm vào cổng cwv) và phần backend của #1321 (phần giao diện thuộc phòng Design). Làm: (a) đo các trang chính (trang chủ, sản phẩm, danh mục, tin tức, liên hệ, báo giá): node scripts/storefront/seo-audit.mjs <url>; tap-check (scripts/storefront/tap-check.mjs, cần --chrome, chạy trong container dự án — không cài gì lên host, CLAUDE.md §7); Lighthouse/axe lấy từ job cwv của CI (in «Print Lighthouse measurements»), trang ngoài bộ đo sẵn thì đo thêm và dán số; (b) đối chiếu từng tính năng An Vinh dùng (Website doanh nghiệp + Sản phẩm + Tuyển dụng + Nhận báo giá kèm tệp + 3 ngôn ngữ) với feature-status.md — cái nào «một phần» thì nêu việc cụ thể để thành ✅; (c) luồng khách: bấm gọi/Zalo, gửi báo giá kèm tệp CAD, thư báo, hộp thư khách, tải Excel — chạy thử đầu cuối trên dev (không gửi biểu mẫu thử lên website thật của khách); (d) quản trị: soạn bài/sản phẩm/bản dịch AI, duyệt, menu, chuyển hướng.
Không ssh/không đụng prod; bước cần server thì mở issue nhãn server-task (CLAUDE.md §8 bước 8).
Báo cáo: bảng vấn đề xếp theo mức ảnh hưởng tới khách (tốc độ, chuyển đổi, SEO, quản trị), mỗi dòng có bằng chứng đo và PR sửa (session tier nếu không đụng migration/§2) hoặc issue.
```

## Việc 2. Email báo khách mới qua hàng đợi + nút mở khách

- **Issue:** #1393 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** PR merge (owner tier); email gửi qua Horizon trong bối cảnh site, có nút mở đúng khách trong quản trị; test chứng minh request gửi biểu mẫu không chờ SMTP.

```
Làm issue #1393 theo báo cáo nghiệm thu #1388 mục 8. NewLeadNotification implements ShouldQueue, job chạy trong bối cảnh site (tenancy, RLS) — kiểm cô lập A/B; link mở khách dùng mã/khóa không lộ bigint id (§2.4).
```

## Việc 3. Thư xác nhận cho khách đã gửi biểu mẫu

- **Issue:** #1388 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `git grep -q ShouldQueue origin/main -- app/Modules/Forms/Notifications/NewLeadNotification.php` thành công (việc 2 đã merge).
- **Xong khi:** PR merge; feature-status cập nhật.

```
Khuyến nghị của phiên điều phối (owner 09/12: làm theo khuyến nghị, owner đổi trong issue nếu muốn): gửi qua hàng đợi; nội dung ngắn «Đã nhận yêu cầu của bạn, chúng tôi sẽ liên hệ trong giờ làm việc» + tên, điện thoại của website; KHÔNG chép lại nội dung khách gửi (tránh bị lợi dụng gửi thư rác qua website); tối đa 1 thư cho mỗi địa chỉ email mỗi 10 phút và chỉ khi biểu mẫu qua chống spam; bật/tắt theo từng website, mặc định bật; đa ngôn ngữ theo ngôn ngữ trang khách gửi.
```

## Việc 4. Tải danh sách khách mở đúng bằng Excel tiếng Việt

- **Issue:** #1394 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** Đã kiểm trên Excel thật (hoặc LibreOffice vi-VN) có ảnh chụp; PR merge nếu cần sửa.

```
Làm issue #1394: kiểm trước, sửa sau. Nếu dồn cột: chọn cách ít rủi ro nhất (dấu ; theo vùng, hoặc xuất .xlsx thật) — nêu lựa chọn + lý do trong issue rồi làm.
```

## Việc 5. «Dịch bằng AI» cho sản phẩm

- **Issue:** #1391 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** PR merge (owner tier: hạn mức AI); dùng chung TranslatesWithAi và trừ hạn mức như bài viết; test hết hạn mức.

```
Lưu ý 11/12/2026: trên main, Catalog Editor đã dùng TranslatesWithAi (bản nháp theo ngôn ngữ, ProductTranslationDraft) nhưng #1391 còn mở và feature-status vẫn ghi «sản phẩm chưa có». Kiểm trước: đủ chưa (trừ hạn mức, hết hạn mức, đăng lên) — đủ thì cập nhật feature-status, comment bằng chứng và đóng #1391; thiếu thì làm phần thiếu.
Làm issue #1391: dùng lại TranslatesWithAi / TextTranslator (không gọi thẳng nhà cung cấp), trừ ai.words_monthly như bài viết; giao diện nút theo đúng bảng canvas 09-san-pham-trinh-sua (port 1:1; nếu bảng thiếu trạng thái thì ghi vào issue).
```

## Việc 6. Ảnh điện thoại: thêm bậc rộng 768

- **Issue:** #1392 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** PR merge (owner tier); bước deploy Worker mở issue nhãn server-task (CLAUDE.md §8 bước 8); đo lại LCP trang bài viết An Vinh sau khi lên prod.

```
Làm issue #1392 theo báo cáo #1388 mục 5. Không tự deploy; bước nào cần prod thì issue server-task.
```

## Việc 7. Form ứng tuyển cho trang tuyển dụng

- **Issue:** #1388 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `git grep -q ShouldQueue origin/main -- app/Modules/Forms/Notifications/NewLeadNotification.php` thành công (việc 2 đã merge).
- **Xong khi:** Form «Ứng tuyển» nhận CV PDF/Word, có tự xóa CV theo thời hạn; PR merge; feature-status «Tuyển dụng» đổi trạng thái.

```
Báo cáo #1388 mục 7. Khuyến nghị của phiên điều phối (không phải tư vấn luật; owner đổi trong issue nếu muốn): giữ CV mặc định 6 tháng kể từ ngày nhận, mỗi website chỉnh được 3–24 tháng; ô đồng ý ghi rõ mục đích (tuyển dụng), thời hạn giữ và cách yêu cầu xóa, theo Luật Bảo vệ dữ liệu cá nhân 91/2025/QH15 + Nghị định 356/2025/NĐ-CP; lưu bản ghi đồng ý (thời điểm + nội dung); job tự xóa CV quá hạn chạy hằng ngày (cả tệp trên R2); bật loại tệp CV (kiểm chữ ký byte §2.5). Màn hình: dùng bảng biểu mẫu sẵn có 15-bieu-mau; phần chưa có bảng ghi «⏸ chờ owner thiết kế».
```

## Việc 8. Mục «Văn bản»

- **Issue:** #1381 (báo cáo bằng comment vào đây). Quyết định cuối của owner: 17/12/2026 21:50 (bình luận chốt trong #1381).
- **Bản vẽ:** canvas 1797519124-a7d9, vẽ trong Admin Shell: bảng 01 (menu `legal_documents`), 05 (danh sách, `contentType=legal_documents`), 07 (trình soạn, `kind=legal_documents`), 10 (Loại văn bản, `section=legal_documents`); trang website ở `c-van-ban-tai-lieu-ung-tuyen` mục 5a–5g. Port 1:1, không tự dựng UI khác.
- **Xong khi:** phần máy «tệp văn bản và danh sách» (#1381, bình luận 23/12, phương án C `mediables` nhóm `document_file`) và PR 2 đã merge, guardrails + CI xanh. PR 3 (trang website) do phòng Design làm (owner 24/12).
- **Thứ tự (owner 24/12):** Văn bản đã chậm 6 ngày → sau PR đang làm dở, việc này đứng TRƯỚC các việc mới khác của phòng: phần máy tệp văn bản → PR 2 màn quản trị. Ngay khi phần máy tệp văn bản lên `main`, comment vào #1381 «document_file đã có trên main (<sha>)» để phòng Design làm bước 2 của PR 3.

```
PR 1 — sửa PR #1729 (migration 2139 chưa phát hành, sửa thẳng; tầng owner: review Opus + Fable 5.2):
  a) doc_number, issued_on, issuer cho NULL (bản nháp chưa đủ); khoá duy nhất giữ nguyên (NULL tự bỏ qua).
  b) validity CHECK IN ('in_force','partial','expired'); «Chưa có hiệu lực» không lưu, suy ra khi effective_on > hôm nay theo SiteTime.
  c) Chuẩn hoá khi lưu: btrim + gộp khoảng trắng liên tiếp cho số hiệu, cơ quan; thêm CHECK không có hai khoảng trắng liền.
  d) Kiểm trùng ở MỌI lần lưu (cả nháp), gồm văn bản ở Thùng rác; câu báo có «… đang ở Thùng rác».
  e) Bắt buộc đủ loại, số hiệu, ngày ban hành, cơ quan, trích yếu ở CẢ 3 đường lên website: Đăng, hẹn giờ (PublishDueEntries — thiếu thì không đăng, báo người soạn), duyệt qua quy trình (đích is_published). Test cho từng đường. Khi #1176 (PublishChecklist) merge thì chuyển luật này vào đó.
  f) issued_on không sau hôm nay (SiteTime); effective_on trước issued_on được phép (hồi tố).
PR 2 — màn quản trị theo bảng 01/05/07/10:
  - Menu Văn bản → Thêm mới · Danh sách · Loại văn bản; tắt sections.legal_documents = ẩn hẳn, vào thẳng địa chỉ như không tồn tại.
  - Chữ «chuyên mục» → «loại văn bản» trong mục này bằng khoá ngôn ngữ theo mục (sections.legal_documents.taxonomy*), không thêm cột/meta.
  - Loại có sẵn (seeder idempotent, chỉ khi mục chưa có loại): Luật, Nghị định, Thông tư, Nghị quyết, Quyết định, Chỉ thị, Kế hoạch, Công văn, Thông báo, Quy chế, Điều lệ.
  - Danh sách: hàng lọc tối đa 4 nút (thứ tự FPRI ở bảng 05) + «Lọc thêm», áp chung mọi danh sách; lọc Năm/Cơ quan/Hiệu lực KHÔNG có số đếm (ADR-18); Loại giữ số đếm (taxonomies.items_count); sắp mặc định ngày ban hành mới trước, keyset (site_id, issued_on DESC, entry_id); ô tìm: chữ đầu là tên loại → lọc loại + phần còn lại tìm trong từ của số hiệu và trích yếu.
  - Trình soạn: thẻ «Thông tin văn bản» + «Tệp văn bản» (mediables collection riêng, sort_order: tệp chính rồi phụ lục); chỉ PDF và ảnh (JPG/PNG/WebP) ≤ 10 MB — dùng đúng đường tải tệp hiện có, KHÔNG mở DOCX/XLSX; đủ các trạng thái tệp trên bảng 07 (Tweak «Văn bản: trạng thái tải tệp»).
  - Loại văn bản: không chuyển sang mục khác; xoá loại còn văn bản thì phải chuyển sang loại khác (không «Bỏ gắn»).
PR 3 — **(owner 24/12: CHUYỂN SANG PHÒNG Design, việc 14 của Design.md; TT3 không làm, chỉ trả lời câu hỏi về phần máy)** — trang website theo mục 5a–5g: form lọc GET không cần JS; trang lọc/tìm noindex,follow + canonical; PDF xem bằng iframe của trình duyệt, URL R2 ký ngắn hạn, Content-Disposition inline chỉ cho PDF đã kiểm magic bytes, CSP frame-src + sandbox; ảnh hiện thẳng; bộ nhớ đệm hết hạn lúc 0 giờ (SiteTime); dán số Lighthouse/axe (§6).
Kiểm thử: như cũ + nháp thiếu trường, partial, trùng với văn bản ở Thùng rác, 3 đường đăng, ẩn theo gói, tìm «Quyết định số 15» / «QĐ 15/2026».
```

## Việc 9. Dung lượng lưu trữ tính cả nội dung

- **Issue:** #1383 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `git grep -lq legal_document_details origin/main -- database/migrations` thành công (việc 8 đã merge).
- **Xong khi:** owner đã duyệt bảng đếm + cách chặn; PR merge.

```
Nhiệm vụ: làm theo issue #1383: bộ đếm theo site_id (media_bytes + content_bytes), cộng/trừ nguyên tử trong cùng giao dịch ghi (UPDATE … SET x = x + ?), lệnh storage:reconcile hằng đêm theo lô keyset, khi vượt media.storage_mb: chặn tải tệp mới bằng thông báo lời thường; KHÔNG chặn lưu chữ (chữ < 1% dung lượng, chặn sẽ làm khách không sửa được bài) — đây là điều chỉnh so với issue, ghi rõ trong COUNCIL để owner duyệt; email báo ở 80% và 95%. Trình COUNCIL phần bảng (D6 hay tenant+RLS) và điểm nóng ghi đồng thời trước khi migration.
Kiểm thử: tạo/sửa/xóa mềm/xóa vĩnh viễn cộng trừ đúng, reconcile khớp, chặn đúng ngưỡng, không tăng Query Budget ở trang lưu, cô lập A/B. Merge tier: owner.
```


## Việc 10. Đăng ký và tạo website đầu tiên — phía khách (dòng 161)

- **Issue:** #1312 (báo cáo bằng comment vào đây; mở issue con nếu cần)
- **Điều kiện bắt đầu:** `git grep -lq QuoteSiteComposition origin/main -- app` thành công (máy chủ tính giá của #1312 đã merge).
- **Xong khi:** luồng /dang-ky chạy hết cho gói Dùng thử và gói trả phí trên website đo; PR merge theo tầng owner.

```
Bảng thiết kế (owner yêu cầu vẽ, canvas bản 1797094423-2ea5): project/c-dang-ky-tao-website.dc.html — 4 bước: tạo tài khoản → xác minh email → website đầu tiên → (gói trả phí) bước «Xác nhận và thanh toán» dùng lại nguyên của c-tao-website-chon-goi. Port 1:1.
Đây là §2 (đăng ký, mật khẩu, mã xác minh, chống lạm dụng) + tiền: COUNCIL, comment đề xuất + 1 khuyến nghị vào #1312 rồi làm; PR tầng owner, review Opus + Fable 5.2.
 - /dang-ky?goi={code}&ky={month|year}: khóa gói từ Bảng giá, mặc định Dùng thử; giá luôn do QuoteSiteComposition tính lại.
 - Tài khoản: Argon2id + pepper (§2.6); đăng nhập Google dùng lại luồng «Đăng nhập nhanh và liên kết tài khoản»; email trùng → mời đăng nhập/lấy lại mật khẩu, không lộ thêm thông tin; ô điều khoản bắt buộc, ô tin khuyến mại không bắt buộc, cả hai trống sẵn; lưu thời điểm + phiên bản điều khoản đã đồng ý.
 - Xác minh email (owner 12/12/2026 23:52: «Trước mắt dùng email OTP thay cho SMS OTP tốn kém»): hợp đồng Shared\Contracts\OtpSender, bản chạy đầu là EmailOtpSender (Mailable qua hàng đợi, thư 2f trên bảng); Zalo/SMS để sau, chỉ thêm lớp mới, không sửa màn. Mã 6 số lưu dạng băm, hạn 10 phút, gửi lại sau 60 giây, tối đa 5 thư/email/ngày, sai 5 lần khóa 15 phút. Đăng nhập Google bỏ qua bước này (email Google đã xác minh). Số điện thoại vẫn hỏi ở bước 1, chưa xác minh.
 - Một website dùng thử cho mỗi email và mỗi số điện thoại (so dạng chuẩn hóa: email citext, bỏ dấu chấm và phần +… với Gmail; số điện thoại dạng E.164); chặn tên miền email dùng một lần (danh sách trong repo, cập nhật được). Ghi rõ trong COUNCIL: email dễ tạo hơn số điện thoại nên lớp chặn yếu hơn; đề xuất ngưỡng báo động (số website dùng thử mới/ngày, tỉ lệ website bỏ trống) để biết lúc cần bật lại xác minh số điện thoại.
 - Chống máy: kiểm tra ẩn (Turnstile hoặc tương đương, COUNCIL chọn), giới hạn đăng ký theo IP/giờ.
 - Website đầu tiên: tên miền con tự gợi ý từ tên website, kiểm trùng (citext), chép giao diện mẫu; tạo website chạy trong hàng đợi, màn tiến độ (mục 4a), lỗi giữa chừng giữ tài khoản và cho thử lại (4c), idempotent.
 - Test: luồng đầy đủ trial + trả phí, email trùng, email hoặc số đã dùng thử, email dùng một lần, Gmail có dấu chấm/+, mã sai/hết hạn/khóa, tên miền con trùng, cô lập A/B, Query Budget.
Không thiết kế màn hình; chỗ bảng thiếu ghi «⏸ chờ owner thiết kế».
```

## Việc 11. Port các bảng canvas vẽ ngày 18/12 (owner 18/12/2026 17:06)

- **Issue:** #1783, #1818, #1809, #1810, #1804, #1822 (báo cáo bằng comment vào từng issue)
- **Điều kiện bắt đầu:** ngay; port theo bản canvas mới nhất (`chung.md`).
- **Xong khi:** mỗi issue có PR đã merge theo đúng tầng, hoặc comment ghi rõ đang chờ gì.

```
Thứ tự (lỗi mất dữ liệu và mất khách trước):
1) #1783 — LỖI MẤT CHỮ trong code đã gộp (#1798): chuyển bài xong, bsLeaveTo bỏ cờ chưa lưu rồi mở lại trang → chữ đang gõ mất không hỏi. Sửa: khoá nút «Chuyển bài» khi còn chữ chưa lưu (giao diện) + máy từ chối moveToSection khi form chưa lưu. Câu lỗi lấy nguyên văn entries.move.err_* (bảng đã khớp).
2) #1818 — số «thư rác chưa xem lại» (bộ đếm theo website + mốc đã xem theo thành viên, không COUNT sống), dải báo ở tab «Tất cả» và «Mới», nhãn «Mới vào» khi mở tab Thư rác, báo động nền tảng khi 10 liên hệ gần nhất của một website đều vào thư rác. Liên hệ «Bị giữ lại» tính vào số này khi cờ của TT2 (#1760) có trên main; trước đó chỉ tính thư rác do bộ lọc.
3) #1809 — thời hạn giữ CV (bắt buộc, lưu theo từng liên hệ lúc nhận, tự xoá, chặn ở máy chủ khi ô CV chưa có thời hạn); căn cứ Luật 91/2025/QH15 Điều 25 khoản 1 điểm c đã ghi trên bảng.
4) #1804 — chép khối «18/12 (#1804)» cuối project/auth.css vào public/assets/css/auth.css (nút đăng nhập nhanh tự xuống hàng, lề phải ô 48px, hàng ngôn ngữ 44px chữ trắng đặc); đo lại 320/390 đủ 4 mức cỡ chữ; thêm cặp màu hàng ngôn ngữ vào scripts/contrast-check.mjs.
5) #1810 — phân trang Văn bản chỉ «← Trang trước / Trang sau →»; câu «hết hiệu lực một phần» khi bài không có nội dung.
6) #1822 — «Sau khi khách gửi» ở bảng 15.
```
