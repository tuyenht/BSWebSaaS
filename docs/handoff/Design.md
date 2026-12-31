# Phòng BSWebSaaS-Design

Chạy bằng `/bs:phong Design`. Lệnh đó đọc `docs/handoff/chung.md` + file này trên `origin/main` mới nhất, kiểm điều kiện từng việc theo đúng lệnh ghi dưới đây, rồi làm việc đầu tiên đủ điều kiện mà chưa xong.

## Việc 1. Phần giao diện của danh sách lệch thiết kế

- **Issue:** #1321 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** mọi dòng giao diện trong #1321 có PR đã merge hoặc ghi rõ lý do chờ. (09/12: phòng Design đã kết luận mục 1.22 khớp bảng — việc 1 xong.)

```
Nhiệm vụ: port 1:1 các bảng canvas của owner thành Blade/Livewire, theo CLAUDE.md §8 «Design leads, backend follows» và .claude/rules/design-canvas.md. Mở bảng qua skill bs-design-canvas (bản sao plans/design-canvas/admin/project/), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Không tự thiết kế, không bớt trạng thái của bảng; bảng thiếu trạng thái thì ghi vào issue và hỏi owner. Mỗi PR kèm ảnh chụp so với canvas + bằng chứng admin preview/axe/contrast (CLAUDE.md §6 Tier 2).
Phạm vi: các dòng giao diện của #1321.
```

## Việc 2. Dọn hàng đợi PR cũ đang chờ merge

- **Issue:** #1321 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** mỗi PR trong danh sách dưới đã merge, hoặc có comment ghi rõ vì sao chưa (đỏ CI, xung đột, chờ owner) và việc kế tiếp.

```
Owner 09/12/2026 cho phòng tự merge PR tầng owner theo CLAUDE.md §8 bước 9 (review Opus độc lập trên đúng head; thêm Fable 5.2 khi có bảng dữ liệu, bảo mật §2 hoặc tiền; CI xanh; cập nhật theo main; phản biện các phương án merge và chỉ merge khi «merge ngay» là khuyến nghị duy nhất còn lại; ghi các review vào thân PR).
Danh sách, làm lần lượt, mỗi lần một PR (cập nhật theo main → chờ CI → review → merge):
 1. #1323 (màu chữ thương hiệu 4.5:1 — đóng #1320; sau đó báo TT3 đo lại trang bài viết)
 2. Lô sửa lỗi P0 quản trị: #1330, #1335, #1349, #1351, #1356, #1357, #1360, #1361, #1362, #1363, #1366, #1367 (đối chiếu từng PR với bảng canvas trong review)
 3. #1324 (tốc độ danh sách bài, trang), #1274 (thẻ «Tính năng» ở chi tiết website), #1380 (CI chạy 7 phần)
 4. #1269 (FrankenPHP 1.13.6 → 1.14.1, bản minor: đọc changelog, chạy cả bộ test + cwv; đây là ảnh runtime nên cần Fable)
KHÔNG đụng: #1395 (phòng TT), #1400 và #1402 (phòng TT2) — phòng tạo PR tự merge; các PR nháp #1176, #1182, #1194, #1197, #1199.
```

## Việc 3. Giao diện 3 mục #1321 có ích cho An Vinh

- **Issue:** #1321 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay; riêng mục 2.9 (404) khi `gh api repos/tuyenht/BSWebSaaS/pulls/1367 --jq .merged` trả true.
- **Xong khi:** 3 mục có PR merge; phần máy chủ (nếu cần) phối hợp với TT3 qua comment #1321.

```
Nhiệm vụ: port 1:1 các bảng canvas của owner thành Blade/Livewire, theo CLAUDE.md §8 «Design leads, backend follows» và .claude/rules/design-canvas.md. Mở bảng qua skill bs-design-canvas (bản sao plans/design-canvas/admin/project/), đối chiếu bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd trước khi port. Không tự thiết kế, không bớt trạng thái của bảng; bảng thiếu trạng thái thì ghi vào issue và hỏi owner. Mỗi PR kèm ảnh chụp so với canvas + bằng chứng admin preview/axe/contrast (CLAUDE.md §6 Tier 2).
Phạm vi (theo báo cáo TT3 ở #1388, phần backend của #1321): 1.24 ô chọn «ảnh chia sẻ» riêng cho từng bài (cột og_image_id đã có, không cần migration); 2.9 trang 404 có ô tìm và gợi ý (đợi #1367); tùy chọn video (lặp, thanh điều khiển, tỷ lệ). Mục 1.22 đã kết luận khớp bảng, không sửa.
```

## Việc 4. Đối chiếu màn «Giá & bán hàng» do phòng TT port

- **Issue:** #1312 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `git grep -lq SavePlanComposition origin/main -- app` thành công (PR 2 của #1312, gồm cả màn này, đã merge).
- **Xong khi:** đã comment bảng đối chiếu vào #1312; lệch nào có thì có PR sửa đã merge.

```
Phòng TT port màn này trong PR 2 của #1312 (không port lại, tránh trùng). Việc của phòng Design: đối chiếu độc lập màn chạy thật với bảng project/c-gia-va-ban-hang.dc.html (mở qua skill bs-design-canvas, kiểm bản sao khớp canvas artifact b61448fc-653a-4911-9029-f9b5d165d8fd): ảnh chụp cạnh nhau, từng tab (kể cả «Dịch vụ thêm»), trạng thái rỗng/đang tải/lỗi, khổ điện thoại, admin preview + axe + contrast (CLAUDE.md §6 Tier 2). Lệch thì sửa bằng PR nhỏ riêng (port đúng bảng, không tự thiết kế); bảng thiếu trạng thái thì ghi vào issue.
Màn «Tạo website mới · chọn gói» đối chiếu theo cùng cách sau khi PR 5 của #1312 merge (`git grep -lq QuoteSiteComposition origin/main -- app`).
```

## Việc 5. Đối chiếu màn «Tích hợp & Theo dõi» do phòng TT2 port

- **Issue:** #1387 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `gh api repos/tuyenht/BSWebSaaS/pulls/1402 --jq .merged` trả `true` (phòng TT2 đã port màn này trong #1402).
- **Xong khi:** đã comment bảng đối chiếu vào #1387; lệch nào có thì có PR sửa đã merge.

```
Không port lại. Đối chiếu độc lập màn chạy thật với bảng project/c-integrations-panel.dc.html theo cùng cách việc 4. Các lệch đã khai trong #1402 (văn bản luật ghi Luật 91/2025/QH15 + Nghị định 356/2025/NĐ-CP thay Nghị định 13/2023; chưa có CNAME, webhook, «Gửi sự kiện thử» vì thuộc PR sau của TT2) là có chủ đích: chỉ xác nhận, không sửa.
```

## Việc 6. Đối chiếu thanh đồng ý cookie do phòng TT2 port

- **Issue:** #1387 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `git grep -lqi "bs_consent" origin/main -- resources/views` thành công (PR A của TT2 Việc 3 đã merge).
- **Xong khi:** đã comment bảng đối chiếu vào #1387; lệch nào có thì có PR sửa đã merge.

```
Không port lại. Đối chiếu website đo với bảng project/c-dong-y-cookie.dc.html (canvas bản 1797092302-f2d4 trở lên) theo cách việc 4: thanh máy tính và điện thoại (vi + en), thứ tự Tab, hộp Cài đặt cookie (mặc định tắt, GPC khóa Quảng cáo, Esc không đổi gì), liên kết chân trang, thông báo sau khi lưu, nút liên hệ nổi không bị che. Kèm số Lighthouse/axe/tap-check của trang có thanh.
```

## Việc 7. Đối chiếu luồng đăng ký do phòng TT3 port

- **Issue:** #1312 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** `git grep -lq "dang-ky" origin/main -- routes` thành công và PR của TT3 Việc 10 đã merge.
- **Xong khi:** đã comment bảng đối chiếu vào #1312; lệch nào có thì có PR sửa đã merge.

```
Không port lại. Đối chiếu /dang-ky với bảng project/c-dang-ky-tao-website.dc.html (canvas bản 1797094423-2ea5 trở lên): đủ các khung 1a–4c, bước 2 là xác minh email (không phải số điện thoại), thư mã đúng khung 2f, đăng nhập Google bỏ qua bước 2, Dùng thử không hiện bước Thanh toán.
```

## Việc 8. Bảng 07: ghi chú 16/12 về gộp khối chữ (owner sửa canvas 16/12/2026)

- **Issue:** mở issue mới «Bảng 07 · gộp khối chữ theo kiểu trình bày (16/12)» nếu chưa có; báo cáo vào đó.
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** đã comment đối chiếu; lệch nào có thì có PR sửa đã merge (tầng theo nội dung sửa).

```
Canvas bản 1797396263-e8c4, project/07-trinh-sua-trang.dc.html, ghi chú 16/12: chỉ gộp các khối chữ thành «Soạn thảo» khi mọi khối cùng kiểu trình bày (nền, khoảng cách, độ rộng, neo…); khác nhau thì giữ là bố cục; kiểu trình bày chung đi theo bài và được trả lại cho khối khi mở Trình dựng.
#1577 (đã merge) đã khoá «Trình dựng» khi các khối khác kiểu (StyleProps::RESERVED). Kiểm phần còn lại: khi gộp, kiểu chung có được lưu cùng bài không, và khi mở Trình dựng khối có nhận lại đúng kiểu đó không (lưu → mở lại → mở Trình dựng → so khoá kiểu). Thiếu thì sửa kèm test hồi quy trong PageProseTextOnlyTest. Không sửa canvas.
```

## Việc 9. Chân trang các màn đăng nhập không đạt tương phản AA (audit 17/12/2026)

- **Issue:** mở issue mới «Chân trang màn đăng nhập: tương phản 2,1:1» nếu chưa có; báo cáo vào đó.
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** PR merge (tầng session: sửa lỗi giao diện, không chạm §2); có số đo tương phản trước/sau.

```
public/assets/css/auth.css `.auth-footer { color: rgba(255,255,255,.4) }` trên nền xanh (#2359ce) đo được 2,1:1 (ảnh owner chụp /two-factor/challenge 17/12) — dưới mức AA 4,5:1. Áp cho mọi trang dùng layouts/auth và platform-intro. Sửa: màu chữ đạt ≥ 4,5:1 trên điểm sáng nhất của nền gradient (đo cả hai đầu gradient), liên kết tên công ty có gạch chân để phân biệt với chữ thường, giữ cỡ 12px. Không đổi bố cục. Thêm cặp màu này vào scripts/contrast-check.mjs để CI bắt lần sau (axe trong jsdom không tính được màu trên nền gradient nên đã lọt).
```

## Việc 10. Bước 2 khi đăng nhập: mỗi lúc một cách, an toàn nhất trước (owner 17/12/2026 08:48)

- **Issue:** mở issue mới «Bước 2 đăng nhập: một cách mỗi lúc, xếp theo độ an toàn» nếu chưa có; báo cáo vào đó.
- **Điều kiện bắt đầu:** ngay (độc lập với Việc 9).
- **Xong khi:** PR merge theo **tầng owner** (§2 đăng nhập: review Opus + Fable 5.2 trên đúng head); ảnh so với bảng ở đủ trạng thái dưới đây; admin preview + axe + contrast đạt.

```
Owner: «ưu tiên những phương án đã có, tốt nhất, bảo mật nhất trước rồi mới đến các phương án kém hơn».
Bảng: canvas bản 1797475042-d1c2 trở lên, project/c-buoc-2-dang-nhap.dc.html (ghi chú 17/12 trong data-dc-script). Port 1:1 vào app/Modules/Admin/resources/views/partials/step-two.blade.php + Livewire\Concerns\PasskeySecondStep / TwoFactorChallenge / EmailOtpChallenge.
Quy tắc:
 - Mỗi lúc chỉ hiện MỘT cách. Mặc định là cách an toàn nhất tài khoản đang có: khóa truy cập (có khóa cho đúng địa chỉ + trình duyệt hỗ trợ) › mã trên ứng dụng xác thực hoặc mã qua email › mã khôi phục. Không nhớ cách yếu hơn đã dùng lần trước, không thêm cookie.
 - «Dùng cách khác» mở danh sách các cách còn lại, xếp từ an toàn nhất xuống; khóa truy cập có nhãn «An toàn nhất»; mã khôi phục luôn cuối; «Quay lại <cách đang dùng>» đóng danh sách. Danh sách là các nút thật (≥ 44px), đọc được bằng bàn phím.
 - Khóa truy cập bị hủy hoặc khóa không khớp: thông báo + tự mở cách kế tiếp ngay dưới (đường «hoặc nhập mã…»), không bắt tìm. Trình duyệt không hỗ trợ: vào thẳng cách mã kèm thông báo. Tạm khóa: giữ thông báo, không cho thử.
 - Tài khoản mã qua email: có khóa truy cập thì thư chỉ gửi khi bấm «Gửi mã 6 số tới …» (như cũ); không có khóa thì thư gửi ngay khi vào bước 2 (như cũ).
 - Câu chữ theo bảng: dòng đầu thẻ = tên nơi đăng nhập, tên miền dòng riêng (chữ mono nhỏ); câu phụ khóa truy cập «Dùng vân tay, khuôn mặt, mã PIN của máy hoặc điện thoại.» (bỏ «trên máy này»); gợi ý dưới nút «Cách nhanh và an toàn nhất».
 - Không đổi: bộ đếm 5 lần sai dùng chung mọi cách, lời mời tạo khóa sau khi qua bằng mã, route, schema.
 - Owner 17/12 09:06 «khi load các form này, tự động auto focus vào ô nhập luôn»: vào màn (và sau mỗi lần đổi cách, hủy khóa truy cập) con trỏ ở sẵn ô nhập mã; lần vào màn đầu tiên mà không có ô nhập (cách khóa truy cập, nút «Gửi mã…») thì KHÔNG tự đặt vào nút; sau khi người dùng đổi cách thì con trỏ vào nút chính hoặc ô nhập của cách đó. Không dùng autofocus khi đang tạm khóa. Áp dụng cho cả email-otp-challenge và two-factor-challenge (cùng partial step-two) và trang đặt lại mật khẩu (reset-password: ô đầu tiên; hiện chưa có autofocus).
 - Owner 17/12 09:06 «tài khoản chưa bật dịch vụ nào thì không đưa ra khuyến nghị đăng nhập bằng dịch vụ đó»: chỉ liệt kê cách tài khoản ĐÃ có — khóa truy cập chỉ khi có khóa cho đúng địa chỉ; mã khôi phục chỉ khi two_factor_recovery_codes còn mã chưa dùng; chỉ còn một cách thì ẩn «Dùng cách khác». Thông báo «trình duyệt chưa dùng được khóa truy cập» chỉ hiện khi tài khoản có khóa.
 - Kiểu dáng (owner 17/12 09:25 «chưa bám sát style của chúng ta»): bảng nay dùng đúng public/assets/css/auth.css của app (bản sao project/auth.css trên canvas) và khung layouts/auth (nền gradient, logo, auth-glass, auth-title, auth-input, auth-submit, auth-step-*) — giữ nguyên các lớp đang có trong step-two.blade.php. Thêm vào auth.css các lớp mới của bảng: .auth-step-where/.auth-step-host (tên nơi đăng nhập + tên miền dòng riêng), .auth-method-head/.auth-method-list/.auth-method/.auth-method-tag (danh sách «Dùng cách khác»), và vòng focus .auth-submit:focus-visible/.auth-step-link:focus-visible. Không đổi giá trị «Golden Standard» sẵn có của auth.css. Sửa chân trang làm theo Việc 9 (bảng vẽ chữ trắng 85% + gạch chân liên kết, đo lại cho đạt AA).
 - Mọi thiết bị/trình duyệt (owner 17/12 09:33): sửa trong auth.css cho MỌI trang đăng nhập — điện thoại (< 768px) lề ngang .auth-bg 16px (thẻ 288px ở màn 320, 358px ở 390); .auth-input 16px trên điện thoại để Safari iPhone không tự phóng to khi con trỏ vào ô (đang 15px, càng quan trọng khi tự đặt con trỏ lúc vào màn); min-height:100vh trước 100dvh làm dự phòng; vùng bấm logo ≥ 44px. Kiểm: Chrome + Firefox + Safari (WebKit, Playwright) ở 320/360/390/768/1366/1920, không cuộn ngang, nút ≥ 44px, chụp ảnh từng cỡ vào PR; thử thật trên một iPhone (Safari) và một Android (Chrome) nếu có.
 - Con trỏ lúc vào màn: chỉ tự đặt khi có ô nhập; màn khóa truy cập không tự đặt vào nút (tránh vòng focus hiện sẵn khi chưa thao tác).
 - Mở/đóng danh sách «Dùng cách khác» làm ở trình duyệt (Alpine, không gọi máy chủ); chọn một cách mới gọi Livewire (switchMode / sendCode như hiện có).
 - Focus: mở danh sách → tiêu đề «Chọn cách xác minh» (tabindex=-1); đóng → nút «Dùng cách khác»; chọn cách → nút chính hoặc ô nhập của cách đó. Không dùng aria-expanded (danh sách thay chỗ phần thân).
 - Trình duyệt không hỗ trợ khóa truy cập chỉ biết được ở trình duyệt (admin-passkey.js): trang vẫn vẽ cách khóa truy cập trước, rồi đổi ngay sang cách mã kèm thông báo khi bsPasskeyStep báo không hỗ trợ; không để người dùng bấm vào nút khóa vô dụng.
Test (Pest + admin-builder kiểu JS test cho phần Alpine): mặc định đúng cách mạnh nhất theo từng tổ hợp (có/không khóa × ứng dụng/email × trình duyệt hỗ trợ/không); thứ tự danh sách; hủy khóa → hiện mã; mã khôi phục chỉ đến từ danh sách; bộ đếm chung không đổi; quyền và Query Budget như cũ; focus đúng ba trường hợp trên (kiểm bằng tay bằng bàn phím, dán ghi chú vào PR).
```

## Việc 11. Đối chiếu màn «Tên miền» với bảng 21 owner sửa ngày 17/12

- **Issue:** mở issue mới «Tên miền: đối chiếu bảng 21 bản 17/12» nếu chưa có; báo cáo vào đó.
- **Điều kiện bắt đầu:** ngay.
- **Xong khi:** đã comment bảng đối chiếu; lệch nào có thì có PR sửa đã merge (chỉ câu chữ → tầng session; đổi thời gian chờ cấp chứng chỉ → tầng owner vì là hạn mức với nơi cấp).

```
Canvas bản 1797475368-3304, project/21-ten-mien.dc.html (owner sửa sau #1605 «turn HTTPS on by itself»). Bảng nay nói: trỏ xong là xong — hệ thống tự kiểm tra, tự bật kết nối bảo mật, báo qua chuông; không còn bước bấm «Kiểm tra»/«Bật kết nối bảo mật» bắt buộc; trạng thái «Đã trỏ đúng · đang bật bảo mật»; lỗi chứng chỉ ghi «khi tên miền trỏ đúng, hệ thống sẽ tự thử lại; sửa xong, bạn cũng có thể bấm Thử lại»; Cloudflare «chuyển sang DNS only và giữ nguyên như vậy»; giới hạn thử lại «sau 60 phút» (mã hiện tại EnableHttps::RETRY_AFTER_SECONDS = 300 → 5 phút: xác nhận con số đúng theo giới hạn thật của Let's Encrypt rồi khớp mã và bảng; con số nào sai thì ghi vào issue cho owner).
Không port lại phần đã khớp; chỉ sửa chỗ lệch (lang/*.json đủ khóa theo en.json).
```

## Việc 12. Nhắc bật bảo mật sau khi đăng nhập: ba lớp, không chặn việc (owner 17/12/2026 09:23, 10:43)

- **Issue:** mở issue mới «Nhắc bật bảo mật sau đăng nhập: ba lớp» nếu chưa có; báo cáo vào đó.
- **Điều kiện bắt đầu:** sau khi PR của Việc 10 merge (cùng partial step-two; không mở hai PR cùng sửa một file). Lớp 2 và 3 (khung, Tài khoản) làm được ngay trong PR riêng.
- **Xong khi:** PR merge theo **tầng owner** (§2 đăng nhập/tài khoản: review Opus + Fable 5.2 trên đúng head); ảnh so bảng đủ trạng thái; admin preview + axe + contrast đạt.

```
Owner: «sau khi đăng nhập rồi, nếu người dùng chưa bật các tuỳ chọn nâng cao để bảo mật thì cũng nên có khuyến cáo ở đâu đó … nhưng không được làm ảnh hưởng đến các công việc của người dùng»; 10:43 «tự động xử lý theo khuyến nghị tốt nhất phù hợp».
Bảng: canvas bản 1797479382-18c7 trở lên — project/c-buoc-2-dang-nhap.dc.html (pha «offer»), project/01-khung-quan-tri.dc.html (chấm ảnh đại diện + dòng menu, prop «secTodo»), project/23-tai-khoan-cua-toi.dc.html (thẻ «Kiểm tra bảo mật», prop «codesLeftSim»).
Việc nên làm của tài khoản (một nguồn dùng chung cho cả ba lớp, xếp an toàn nhất trước):
 1. Chưa có khóa truy cập cho đúng địa chỉ (và trình duyệt hỗ trợ — chỉ biết ở trình duyệt) → «Thêm khóa truy cập».
 2. Bước 2 đang là mã qua email → «Bật ứng dụng xác thực» (mức cảnh báo).
 3. Đã bật ứng dụng xác thực mà two_factor_recovery_codes còn < 3 mã → «Tạo lại mã khôi phục» (mức cảnh báo).
 Tính từ dữ liệu sẵn có (passkeys, two_factor_*), không thêm bảng; nếu cần lưu «Để sau» theo người dùng thì đó là cột/schema → COUNCIL trước (đề xuất: dùng lại chỗ lưu offerLater/offerNoAsk hiện có nếu đủ).
Lớp 1 — sau bước 2 (PasskeySecondStep offerLater/offerNoAsk): chỉ khi vừa qua bằng MÃ (qua bằng khóa truy cập thì không nhắc). Hiện MỘT việc đầu danh sách trên, đúng câu chữ/biểu tượng/nút của bảng. Khóa truy cập: nút tạo ngay như hiện có; hai việc kia: nút đưa tới Tài khoản của tôi › Bảo mật đúng mục. «Để sau» = 7 ngày sau mới nhắc lại (nhắc không giới hạn số lần); «Không hỏi lại trên máy này» chỉ có với việc khóa truy cập (như cũ). Không còn việc → vào thẳng.
Lớp 2 — khung quản trị: chấm nhỏ trên ảnh đại diện (vàng = việc 2/3, xanh = chỉ còn việc 1) + một dòng «Bảo mật tài khoản» trong menu tài khoản kèm tên việc; aria-label nút tài khoản thêm « · 1 việc bảo mật nên làm». Ẩn khi đang xem với tư cách người khác (impersonation). Không banner, không thẻ trên tổng quan, không popup.
Lớp 3 — Tài khoản của tôi › Bảo mật: thẻ «Kiểm tra bảo mật» đứng đầu tab: chip «Tài khoản an toàn» / «N việc nên làm», danh sách theo thứ tự trên + «Thiết bị đang đăng nhập» (trung tính); làm xong việc nào thì dòng đó thành «Đã xong» và chấm ở ảnh đại diện tự mất.
Không ép bật (không chặn đăng nhập vì thiếu khóa/ứng dụng); đo tỉ lệ bật trước khi tính tới bắt buộc.
Test (Pest): danh sách việc theo từng tổ hợp (khóa có/không × ứng dụng/email × số mã khôi phục); qua bằng khóa → không nhắc; «Để sau» → không nhắc trong 7 ngày, nhắc lại sau đó; impersonation → không chấm; quyền + Query Budget không đổi (không thêm truy vấn N+1 ở khung — tính một lần mỗi request, eager).
```

## Việc 13. Port bảng 13: hai trạng thái «Chụp ảnh» (owner 18/12/2026 17:06)

- **Issue:** #1761 (báo cáo bằng comment vào đây)
- **Điều kiện bắt đầu:** ngay; port theo bản canvas mới nhất (`chung.md`). Không sửa cùng tệp với PR #1686 đang mở — làm trong PR đó nếu nó chưa merge.
- **Xong khi:** PR merge; hai trạng thái chạy đúng: máy ảnh đang bị ứng dụng khác dùng (NotReadableError/TrackStartError → câu riêng + «Thử lại»), gửi ảnh không được (dòng báo role=alert, giữ ảnh vừa chụp).

```
Port 1:1 hai trạng thái mới của khung «Chụp ảnh» ở bảng 13-chon-anh (công tắc «Máy ảnh (#1687)»: «Máy ảnh đang bận», «Gửi ảnh không được»). Câu chữ đúng như bảng.
```

## Việc 14. Trang «Văn bản» trên website khách (PR 3 của #1381, owner 24/12/2026)

- **Issue:** #1381 (báo cáo bằng comment vào đây). Chuyển từ phòng TT3 (Việc 8, PR 3) vì TT3 đang tồn nhiều PR; phần máy và màn quản trị (PR 2) vẫn của TT3.
- **Bản vẽ:** canvas `c-van-ban-tai-lieu-ung-tuyen` mục 5a–5h (5h: phân trang chỉ «← Trang trước / Trang sau →», #1810; 5g-2: «hết hiệu lực một phần» khi bài không có nội dung). Port theo bản canvas mới nhất (`chung.md`).
- **Điều kiện bắt đầu:** Bước 1 — ngay (`LegalDocumentList`, `LegalDocumentDetail`, `LegalDocumentValidity` đã có trên main từ #1729). Bước 2 — khi `git grep -n "document_file" origin/main -- app/Modules/Cms` có kết quả (phần máy tệp văn bản của TT3), hoặc TT3 đã comment điều đó vào #1381.
- **Bước 2 chuyển sang TT3 ngày 30/12/2026** (tệp văn bản trên trang website: xem, tải về, phụ lục).
- **Xong khi:** hai PR đã merge, guardrails + CI xanh, số Lighthouse/axe các trang Văn bản dán vào #1381 (§6; thêm trang danh sách và một trang chi tiết vào `.lighthouserc.cjs`).

```
Ranh giới tệp (không sửa chung tệp với TT3): Design sửa themes/default/** (mẫu danh sách + chi tiết văn bản), app/Modules/Storefront/** (route/controller/rendering trang Văn bản), khoá lang storefront.legal_documents.* (đủ en.json để lang:check xanh), .lighthouserc.cjs. KHÔNG sửa app/Modules/Cms/**, app/Modules/Admin/**, migrations, mediables — cần thêm gì ở phần máy (cột, truy vấn, quyền) thì comment vào #1381 cho TT3, không tự làm.

Bước 1 — PR 3a (tầng session nếu không chạm §2): trang danh sách + trang chi tiết theo 5a–5g, 5h: form lọc GET chạy không cần JS (loại, năm, cơ quan, tình trạng, ô tìm); trang có bộ lọc/tìm: noindex,follow + canonical về trang gốc; phân trang con trỏ của LegalDocumentList (không số trang, không tổng — ADR-18), rel=prev/next, con trỏ lạ → khối 5c; chi tiết: số hiệu, ngày ban hành, ngày hiệu lực, cơ quan, trích yếu, tình trạng («Chưa có hiệu lực» suy ra từ ngày theo SiteTime), câu «hết hiệu lực một phần» (5g / 5g-2); bộ nhớ đệm hết hạn lúc 0 giờ theo SiteTime; JSON-LD + breadcrumbs theo .claude/rules/storefront-seo.md; mục tắt theo gói (sections.legal_documents) → 404 như không tồn tại. Chỗ xem tệp để ô giữ chỗ «chưa có tệp» (5f) cho tới bước 2.
Bước 2 — PR 3b (tầng owner, §2 tải tệp: Opus + Fable 5.2): xem PDF bằng iframe của trình duyệt, URL R2 ký ngắn hạn, Content-Disposition inline CHỈ cho PDF đã kiểm magic bytes, CSP frame-src + sandbox; ảnh hiện thẳng; tệp chính rồi phụ lục theo sort_order của nhóm document_file.
Kiểm thử: lọc từng tiêu chí và kết hợp; tìm «Quyết định số 15» / «QĐ 15/2026» / «15/2026»; trang trước/sau đúng thứ tự ngày ban hành mới trước, bản nháp không lọt ra; mục tắt → 404; cô lập hai website (A không thấy văn bản của B); Query Budget cho danh sách; cwv + axe xanh.
```
