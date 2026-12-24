# Nhật ký vận hành (ops log)

> Ghi các thao tác vận hành ở tầng **máy chủ / hạ tầng** không thuộc code repo: cài/gỡ gói hệ thống,
> thay đổi thủ công trên host, sự cố + cách xử lý. Quy trình lặp lại nằm ở `docs/runbooks/`; file này
> là NHẬT KÝ theo thời gian (mới nhất trên cùng). Dev và prod dùng chung **một máy chủ** (từ 24/12/2026 là máy mới, xem mục đầu tiên).
> Ràng buộc cài/gỡ gói hệ thống: xem `CLAUDE.md` §7 (Host safety).

## 2026

### 2026-12-24 — Chuyển dev, prod và các phòng Claude sang máy chủ mới (anh Tuyền chạy bước chốt)

- **Đã làm:** chép mã, dữ liệu, ảnh Docker, cấu hình hệ thống và lịch chạy sang máy mới; đường dẫn và tên container giữ nguyên nên lệnh trong các runbook không đổi.
- **Website đóng:** 10:02:51–10:03:51. Số dòng của 164 bảng khớp trước và sau khi chuyển.
- **Đã kiểm trên máy mới:** trang chủ và trang đăng nhập của năm tên miền, chứng chỉ, đăng nhập máy chủ thư, kho R2, hàng đợi, lịch chạy, công cụ sao lưu.
- **Máy cũ:** không bật lại website ở đó, dữ liệu của nó dừng ở 10:02. Các mục bên dưới có địa chỉ `103.82.27.129` là ghi chép của máy cũ.

### 2026-12-16 — Máy chủ ì 3 giờ vì trần `MemoryHigh`; bỏ trần mềm, giữ trần cứng (anh Tuyền chạy)

- **Sự cố:** 20:15–23:13 các phòng Claude báo offline, SSH vào rất lâu; anh khởi động lại máy lúc 23:15. Số liệu (sar `sa16`, journal lần khởi động trước): CPU nhân hệ thống ~70% suốt 3 giờ, đĩa `vda` bị đọc 1,27 GB/s, tải 80–110 trên 6 lõi, swap gần như không dùng thêm, toàn máy vẫn còn ~3 GB RAM. Không có dòng OOM, lỗi đĩa hay tác vụ kẹt; journal vẫn ghi từng phút.
- **Nguyên nhân:** các phòng đã chạy 13 ngày và phình tới ~3 GB, đúng trần `MemoryHigh=3G` của mỗi phòng; swap của `claude-rooms.slice` đầy đúng trần 512M. Quá `memory.high`, kernel không OOM-kill mà hãm mọi tiến trình trong nhóm và đọc lại trang tệp liên tục, nên cả máy (kể cả prod) chậm theo.
- **Đã làm** (`plans/tools/host-memory-guard.sh --apply`, anh chạy 16/12 ~23:5x; sao lưu ở `/root/backup-memguard-261216`):
  - `claude-rooms.slice`: bỏ `MemoryHigh`, swap 512M → 2G, giữ `MemoryMax` 6G.
  - `bsweb-test.slice` và `user.slice`: bỏ `MemoryHigh`, giữ trần cứng và swap như cũ.
  - Mỗi phòng đang chạy và launcher `~/.local/bin/claude-room`: bỏ `MemoryHigh=3G`, swap 256M → 1G, giữ `MemoryMax=3500M`.
  - Lưu bằng `systemctl set-property` (`/etc/systemd/system.control/<slice>.d/50-Memory*.conf`). Đã kiểm: `memory.high` của cả ba nhóm và bốn phòng đều là `max`.
- **Hệ quả:** khi một phòng đầy bộ nhớ, kernel tắt riêng phòng đó trong vài giây thay vì làm cả máy ì; hội thoại vẫn còn, mở lại bằng `cc TÊN`. Không đặt lại `MemoryHigh` khi chưa có bộ giết theo áp lực bộ nhớ (systemd-oomd chưa cài).
- **Gỡ:** `bash plans/tools/host-memory-guard.sh --rollback`.

### 2026-12-01 — Đổi hộp prod sang PHP 8.5.13, FrankenPHP 1.13.6 (PR #1146)

- **Việc:** `23:02–23:03 (+07)` — chủ dự án chạy `plans/tools/runtime-php8513-prod-261130.sh` (có ghim commit). Prod `c67bdc3a` → `1aba67b7`; app, horizon, scheduler chạy hộp `bsweb/app:prod` = `5f291d7e7708`.
- **ini đổi:** `zend.exception_ignore_args` 0 → 1, `fatal_error_backtraces` 1 → 0, `session.upload_progress.enabled` 1 → 0.
- **Hậu kiểm:** log của script không có lỗi app mới; 17 trang khách, `/admin/login`, `/sitemap.xml` và trang đăng nhập `website.baoson.net` → 200. Chưa kiểm: đăng nhập quản trị sau lượt, thời gian 502 thật.
- **Lùi:** `bash plans/tools/runtime-php8513-prod-261130.sh rollback` (chưa chạy thử trên prod). Nếu đã có bản phát hành sau đó thì lùi bằng engine deploy trước, vì lệnh này chỉ trả hộp. Hộp cũ: `bsweb/app:prod-prev` = `24bf541bd6fe`; hộp trước nữa: `bsweb/app:prod-prev-261128` = `9cfc18f2f146`.
- **Log:** `plans/reports/runtime-php8513-prod-261130-run-20261201-230242.log`.

### 2026-11-29 — Đổi hộp prod có thêm qpdf 12.2.0-1 (PR #1064)

- **Việc:** `06:18 (+07)` — chạy `plans/tools/runtime-qpdf-prod-261127.sh`. Prod `a7524b07` → `71293367`; hộp `9cfc18f2f146` → `24bf541bd6fe`.
- **Log:** `plans/reports/runtime-qpdf-prod-261127-run-20261129-061756.log`. (Ghi bổ sung ngày 01/12 theo nhật ký này.)

### 2026-11-26 — Máy phục vụ tệp files.baoson.net: chuyển hướng 301 từ thư mục cũ về mã website

- **Việc:** chủ dự án chạy `plans/tools/deploy-media-worker.sh` (Cloudflare Worker, PR #994), bản Worker `644e9428`. Địa chỉ cũ `files.baoson.net/an-vinh/…` và `…/co-khi-chinh-xac-an-vinh/library/…` trả 301 về `/{mã website}/{tệp}` khi bản chép ở chỗ mới có cùng ETag và cỡ; kiểm và 301 đều lưu 5 phút ở Cloudflare.
- **Kiểm:** `plans/tools/check-media-worker.sh` 22/22 dòng đạt. Sau deploy prod d2d06955 (#996): 60/60 địa chỉ tệp trên 16 trang av1 nằm dưới `zpvjzx/` và trả 200.
- **Quay lại:** `wrangler rollback` về bản trước trong `deploy/media-worker` (docs/runbooks/media-worker-deploy.md).

### 2026-11-19 — Ổ đĩa máy chủ đầy 96%: dọn, mở rộng bước dọn đêm, cảnh báo trong thư tổng hợp

- **Sự cố (18/11 23:4x):** deploy prod dừng ở bước 0 vì ổ sao lưu còn 4 GB (cần 5 GB); `/` dùng 92/96 GB. Prod vẫn chạy bản cũ, không mất dữ liệu.
- **Nguyên nhân (đo):** công cụ kiểm màn hình chuyển sang Google Chrome; mỗi lần chạy để lại một hồ sơ tạm khoảng 170 MB (`/tmp/*shot-*`, `.chrome-*`, `prof-*` trong `plans/` và thư mục tạm của các phiên) mà bước dọn đêm (chỉ biết thư mục của Chromium bản snap) không thấy: 166 hồ sơ, 8,2 GB. Ảnh đo trong `plans/` không có hạn lưu (8 GB cũ hơn 14 ngày). `plans/reports/d1-261019` gồm 353 bản chép trọn bản thiết kế (91% trùng). Ổ dữ liệu ẩn danh của container đo K116 (14/11) còn sót, 6,2 GB. 6 Chrome mồ côi (cha đã chết) chạy tới gần 4 ngày.
- **Đã làm (owner duyệt 19/11):** owner xoá ổ K116 và chạy `plans/tools/cleanup-disk-261119.sh apply` (ảnh cũ, hồ sơ tạm, 7 image không dùng); AI tắt 6 Chrome mồ côi; gộp tệp trùng bằng liên kết cứng trong các thư mục đo không ai ghi quá 7 ngày (`plans/tools/dedupe-frozen-261119.py`: 100.738 tệp, 10 GB, không tệp nào đổi nội dung). Ổ: 4,4 GB trống → 39 GB (60%).
- **Thay đổi trên host:** `/usr/local/sbin/bsweb-daily-housekeeping` (chạy 04:15 hằng ngày) thêm mục 1b: tắt Chrome chạy ẩn của root có cha là init quá 2 giờ (giữ trình duyệt của agent-browser); xoá hồ sơ Chrome (thư mục có `Local State`) trong `/tmp` và `plans/` không trình duyệt nào dùng và không đổi trong 24 giờ; xoá ảnh/video đo cũ hơn 14 ngày trong `plans/reports` và `plans/design-canvas/checks`; chỉ liệt kê (không xoá) ổ dữ liệu Docker ẩn danh không dùng. `DRY_RUN=1` để chạy thử. Bản trước: `/root/bsweb-daily-housekeeping.bak-261119`. Gỡ: chép bản trước đè lên.
- **Cảnh báo:** thư tổng hợp 08:00 (`monitoring:summary`) ghi dòng ổ đĩa khi ổ chứa mã nguồn của app (ở máy này chính là `/`) dùng từ 85% (`monitoring.disk.warn_percent`), kể cả ngày không có lỗi.
- **Lưu ý:** tệp trong thư mục đã gộp là liên kết cứng; sửa tại chỗ một tệp sẽ đổi mọi bản trùng của nó (các thư mục này là lưu trữ, không sửa).

### 2026-11-14 — Máy chủ ảnh files.baoson.net chuyển sang HTTP/3 (Cloudflare, không đổi code)

- **Vì sao:** av1 dùng HTTP/3 ngay lần xem đầu (bản ghi DNS HTTPS `alpn=h3,h2`), còn `files.baoson.net` chỉ `h2`, vì nó vẫn là tên miền công khai của R2 (R2 không quảng bá h3), Worker `baoson-media` chỉ nằm đè lên qua route. Đo netem 150 ms/1,6 Mbit, Chrome, 7 lần: LCP trung vị 2264 → 2064 ms khi máy chủ ảnh có h3. Chủ dự án duyệt làm theo khuyến nghị (audit Fable 5.2 + Opus 5.5, 14/11).
- **Đổi gì (11:26:35 → 11:26:37 +07):** gỡ tên miền công khai `files.baoson.net` khỏi bucket `baoson-media` → tạo bản ghi `AAAA 100::` proxied, comment "media host: Worker baoson-media serves it (HTTP/3)…". Route `files.baoson.net/*` → `baoson-media` giữ nguyên. Quãng không phân giải 1–2 s (nhật ký ghi theo giây: gỡ 11:26:35, ảnh đầu tiên 200 lúc 11:26:36). Bucket giờ chỉ còn Worker đọc (đúng bước 2 runbook, trước đây chưa làm).
- **Kiểm sau:** ảnh `?w=640` 200 `image/avif` 15 086 B, ảnh gốc 200, HEAD 200, Range 206, `w=999` → 400, `alpn=h3,h2`; Chrome thật: lần xem thứ hai đã `h3`.
- **Đo lại 13:2x cùng ngày:** Chrome mới tinh (không QUIC ép buộc), 20 lần xem đầu trang chủ av1: 19 lần ảnh đi `h3`, 1 lần `h2` kết nối riêng; trong 10 lần đếm kỹ, 9 lần ảnh đi chung kết nối h3 với av1, 1 lần một kết nối h3 riêng. Lighthouse mobile trên prod, URL thường, 5 lần mỗi trang, LCP trung vị: trang chủ 2099 ms (13/11: 2159 ms, 1 lần), `/tin-tuc` 2132 ms, `/lien-he` 2209 ms, điểm 97–99. Lighthouse không thấy khác biệt đáng kể; mức 2264 → 2064 ms ở trên chỉ có trong phép đo netem. Worker `baoson-media` (GraphQL, 07–14/11): 133–15 227 lượt/ngày, 0 lỗi; route đặt *fail closed* (từ trước lần chuyển).
- **Diễn tập trước:** host tạm `h3probe.baoson.net` (bản ghi + route, PASS rồi tự xoá); gắn/gỡ tên miền R2 trên host tạm (gắn 196 s tới SSL active, gỡ xoá bản ghi sau 3 s). SOA min TTL 1800 không đổi được trên gói này ("Custom SOA records are not available").
- **Worker 13:54 → 13:57 +07 (PR #663) rồi quay lại:** bản giữ 5 phút cho ảnh thay thế coi ảnh không có `Cf-Resized: internal=ok` là chưa thu nhỏ. Đo thật: nhiều ảnh đã thu nhỏ (avif 15 KB, ảnh gốc 71 KB) về qua Worker không có header này, nên nhận 5 phút thay vì 1 năm. `wrangler rollback` về bản 10/11 (`0f9c8c7e`) sau 3 phút; đo lại 12 trên 12 ảnh được giữ một năm, kiểm Worker 20/20 PASS. Ảnh vẫn hiện suốt lúc đó. Bản sửa tiếp: chỉ lỗi rõ (mã lỗi, `err=`, không phải ảnh) mới giữ 5 phút.
- **Worker 14:15 +07 (PR #664, bản `fa87199a`):** thiếu `Cf-Resized` không còn bị coi là lỗi. Đo thật lúc lên: 24 trên 24 ảnh thu nhỏ (4 ảnh × cỡ 640/1280 × 3 kiểu Accept) giữ một năm; đo lại 15:40 vẫn 24/24, các cỡ ngoài danh sách (1920) trả 400 đúng. Ý "định dạng trả về giống ảnh gốc thì coi là chưa thu nhỏ" bị loại: ảnh gốc không lớn hơn cỡ xin được Cloudflare trả nguyên (84.702 byte = ảnh gốc), quy tắc đó sẽ bắt nhầm ảnh đúng.
- **Quay lại:** gỡ bản ghi AAAA 100:: có comment trên, gắn lại tên miền công khai cho bucket (mất ~3–4 phút tới SSL active). Kịch bản dùng cho lần này nằm ở thư mục nháp của phiên (không đưa vào repo vì chứa đường dẫn token máy chủ); bước tay ở `docs/runbooks/media-worker-deploy.md` §2.
- **Token:** token DNS của chủ dự án (`/root/.config/bswebsaas/cf-dns-token`, 600) + token R2/route trong môi trường app dev. Nên thu hồi token DNS khi không còn dùng; nên tách token chỉ-purge cho app (token app hiện sửa được route Worker).

### 2026-11-13 — Cài gói `unzip`

- **Owner yêu cầu trong phiên (13/11, "cài unzip vào máy này đi").**
- **Đã làm:** `apt-get install -y unzip` (bản `6.0-28ubuntu4.1` từ kho Ubuntu). Hậu kiểm: `unzip -v` → `UnZip 6.00 of 20 April 2009, by Debian`.
- **Gỡ:** `apt-get remove -y unzip`.

### 2026-10-29 — Gỡ ClaudeKit khỏi cấu hình Claude Code (quay lại được); MEMORY.md tiếng Anh

- **Owner duyệt trong phiên (29/10, "Làm cả hai"):** gỡ bộ ClaudeKit khỏi `~/.claude` của root theo cách quay lại được. Lý do: 0 lần dùng skill của kit trong 30 ngày; tốn khoảng 8K token mỗi phiên và mỗi tác tử phụ; `scout-block` chặn `vendor/bin/pest`, `phpstan` và `pint`; `session-init` chèn thông tin sai ("monorepo, pnpm").
- **Đã làm:**
  - sao lưu `settings.json`, `metadata.json`, `.ck.json`, `CLAUDE.md`, `rules/`, `agents/` vào `~/.claude/backup-ck-261029/pre/`;
  - gỡ 12 hook của kit khỏi `settings.json`; giữ `review-loop.py`, `claude-context-reminder`, `claude-helper-gate-v2`, hook làm mới hạn mức và `statusline.cjs`;
  - thêm `permissions.deny` cho Read, dạng tuyệt đối `//**/…` (phủ cả ổ đĩa, gồm `.env` của bản prod): `.env*`, `*.pem`, `*.key`, `~/.ssh/**`, `.credentials.json`, `~/.claude.json` và `~/.bashrc`. Đã thử với tệp giả: dạng `**/…` chặn trong thư mục dự án; dạng `//**/…` chặn được cả ở `/opt/bswebsaas/` (ngoài dự án). Việc dạng `**/…` không phủ ngoài dự án là theo tài liệu Claude Code; phép thử trực tiếp bị bộ phân loại an toàn từ chối, vì nó không cho nới luật chặn, kể cả để thử. Đọc lại nhật ký 30 ngày: không có lần Read nào vào `.env` thật. Thư mục scratchpad riêng của phiên được Claude Code miễn trừ;
  - `mv` (không xóa) 13 tác tử, 6 tệp luật, 96 mục trong `skills/` (84 skill, các tệp phụ và `.venv`), 20 mục trong `hooks/` (13 tệp hook và 7 thư mục / tệp dữ liệu), thư mục trống `agent-memory/researcher`, `output-styles`, `scripts`, `.ckignore` và `session-states` sang `~/.claude/backup-ck-261029/moved/` (507 MB);
  - chuyển luật của owner trong tệp kit sang `~/.claude/CLAUDE.md`, mục "Decisions and reviews";
  - tạo tác tử `~/.claude/agents/reviewer.md` thay `code-reviewer`; hook review-loop nhận tên có chữ "review".
- **Giữ nguyên:**
  - `hooks/lib/` và `.ck.json`, vì thanh trạng thái và hook hạn mức cần chúng; `metadata.json` giữ để quay lại (không tệp nào đang đọc nó);
  - `agents/export-checker.md`;
  - `rules/model-routing.md`, `rules/design-quality-bar.md`;
  - `skills/synced`;
- **Gỡ gói npm toàn cục (owner duyệt riêng, 29/10):** `npm rm -g claudekit-cli` (bản 4.4.0, gỡ 206 gói, gồm lệnh `/usr/bin/ck`). Hậu kiểm: `which ck` không còn kết quả; `npm ls -g` không còn claudekit. Cài lại: `npm i -g claudekit-cli@4.4.0`.
- **Hậu kiểm:** `settings.json` là JSON hợp lệ; cả 7 đường dẫn hook đều tồn tại; `statusline.cjs` hiện được ô 5 giờ / tuần; hook hạn mức thoát mã 0; `review-loop.py` biên dịch được. Không mã dự án nào trỏ tới tệp đã chuyển. Còn lại vô hại: khoảng 75 mục `skillOverrides` trong `.claude/settings.local.json` của dự án ghi tên skill đã gỡ. Soát độc lập (Opus, chỉ đọc) xác nhận các điểm trên. Theo kết quả soát: sửa dòng nhắc trong `review-loop.py` (trước nhắc `bk-review`, không có trên máy) để trỏ tới tác tử `reviewer`, bản cũ ở `pre/review-loop.py.bak`; bổ sung 4 luật còn sót vào `~/.claude/CLAUDE.md`.
- **Đường lùi** (`B=~/.claude/backup-ck-261029`):
  1. chép `$B/pre/settings.json` và `$B/pre/CLAUDE.md` về `~/.claude/`, rồi thêm lại khối `permissions.deny` (bản `pre` không có khối này);
  2. với `agents`, `rules`, `skills`, `hooks`: `mv $B/moved/<thư mục>/* $B/moved/<thư mục>/.[!.]* ~/.claude/<thư mục>/`. Không `mv` cả thư mục, vì thư mục đích vẫn còn và không trống;
  3. `mv $B/moved/{output-styles,scripts,.ckignore,session-states} ~/.claude/`;
  4. các dòng quyền đã bỏ nằm ở `$B/pre/settings.local.removed-allow.txt`; `review-loop.py` cũ ở `$B/pre/review-loop.py.bak`;
  5. cài lại `npm i -g claudekit-cli@4.4.0`. Cách khác: cài lại gói rồi chạy `ck init -g` (ghi đè `settings.json`).
- **MEMORY.md của dự án:** viết lại chỉ mục bằng tiếng Anh, chia nhóm (17,8K ký tự; Claude Code nạp tối đa 25K). 3 mục đã có bản thay thế được chuyển sang `ARCHIVE.md`. Bản cũ ở `~/.claude/backup-ck-261029/memory-index/MEMORY.md.bak`.
- **Chặn đọc bản sao cấu hình (owner duyệt, 29/10):** thêm `Read(~/.claude/settings.json.bak*)` và `Read(~/.claude/backup-*/**/settings.json)`, vì các bản sao còn khối `env` chứa token. Đã thử với tệp giả: bị chặn.
- **Dọn thêm:** bỏ 10 quyền `Bash(ck …)` trong `~/.claude/settings.local.json` (`ck init *` được duyệt sẵn có thể cài lại kit) và quyền chạy python của `.venv` kit trong `.claude/settings.local.json` của dự án.
- **Đo ngay sau khi gỡ (29/10 22:49):** phiên mới không tương tác (`claude -p "Reply with the single word OK" --max-turns 1`), ngữ cảnh ở bước đầu trên Haiku là 49,6K token; cùng phép đo ngày 08/10 là 62,5K. Trên Sonnet là 48,8K.
- **Theo dõi:** các phiên đang chạy nhận cấu hình hook mới ngay (nhật ký hook sau 15:13 UTC chỉ còn hook hạn mức). Ngày 31/10–01/11, đo lại bằng `cc-usage 7` và số token ở bước đầu phiên.

### 2026-10-27 — Ổ đĩa 99%: dọn 27,3 GB đồ đo cũ; cài image Playwright (WebKit + Firefox)

- **Sự cố:** lúc 08:1x +07, `/` đã dùng 95G / 96G (99%), còn khoảng 1,7 GB, trên máy dùng chung với prod. Phần lớn là ảnh chụp và bản giải nén thiết kế của các lượt đo cũ trong `plans/reports/d1-261019/` (38 GB).
- **Xử lý (owner chọn cách A trong phiên):** xóa các tệp cũ hơn 3 ngày, giữ báo cáo, số liệu, script và giàn đo đang dùng. Lấy lại 27,3 GB, ổ còn 70%. Chi tiết: `plans/reports/disk-cleanup-261027-0820-d1-261019-old-shots-report.md`.
- **Cài thêm (owner duyệt 27/10 08:17):** image Docker `mcr.microsoft.com/playwright:v1.64.0-noble` (3,59 GB), dùng để đo giao diện trên WebKit (gần Safari) và Firefox. Không cài gói hệ thống nào lên host. Gỡ: `docker rmi mcr.microsoft.com/playwright:v1.64.0-noble`.
- **Theo dõi:** `df -h /`. Thư mục đo mới cộng thêm khoảng 0,6–0,8 GB mỗi đợt; dọn định kỳ đồ đo cũ hơn 7 ngày.

### 2026-10-09 — Tắt dịch vụ in (đóng cổng 631); lệnh đo mức dùng và lệnh vào phòng

- **Dịch vụ in (08/10 22:17 +07, owner duyệt trong phiên):** bản snap `cups` (đi kèm Chromium dùng để kiểm màn hình) nghe cổng 631 trên mọi địa chỉ của máy; máy không in gì. Thao tác: `snap stop --disable cups`. Chọn tắt thay vì gỡ, vì gỡ thì snapd cài lại nó cho Chromium.
- **Hậu kiểm:** `ss -tlnH 'sport = :631'` không còn dòng nào; `snap services cups` báo cả hai dịch vụ `disabled` / `inactive` (xem lại 09/10 11:20: vẫn vậy); Chromium kiểm màn hình vẫn mở được; website prod vẫn trả lời. Quay lui: `snap start --enable cups`.
- **Theo dõi:** sau mỗi lần snap tự cập nhật, xem lại `snap services cups`.
- **Thêm trên host 09/10 (owner duyệt):**
  - `/root/.local/bin/cc-usage` — in mức dùng Claude Code theo ngày, theo dự án và theo phòng, đọc từ nhật ký hội thoại trên máy (chỉ đọc số token). Gỡ: xoá tệp.
  - `/root/.local/bin/claude-room` (lệnh `cc`): khi mở lại một phòng thì chọn hội thoại mới nhất mang tên phòng đó, để sau `/clear` không mở nhầm hội thoại cũ. Bản trước: `claude-room.bak-20261009` cùng thư mục.
  - `/root/.local/bin/claude-context-reminder` — nhắc khi hội thoại dài hoặc nghỉ lâu. **Chưa đăng ký** vào cấu hình: việc đăng ký do owner làm. Gỡ: xoá tệp.
  - Chỉ dẫn cấp người dùng của Claude Code (`~/.claude/CLAUDE.md`, `~/.claude/rules/model-routing.md`): thêm phần giữ hội thoại gọn và một dòng chọn mô hình. Bản trước: các tệp `.bak-20261009` cùng thư mục.

### 2026-10-08 — Nâng RAM 8 → 12 GB, khởi động lại máy lần đầu kể từ 17/07; công cụ dọn dẹp và lệnh vào phòng

- **Lý do:** từ khi có Chrome của designbot và trình duyệt kiểm màn hình, nhu cầu bộ nhớ lúc đỉnh lên khoảng 11 GB trên máy 8 GB (đêm 07/10 chỉ còn trống 127 MB, swap 2 GB đầy; ngày 08/10 dùng 3,5 GB swap). CPU không nghẽn (bận trung bình 6–20% mỗi ngày, mẫu 10 phút cao nhất 64%), giữ 6 nhân.
- **Nâng (owner, khoảng 17:00 +07):** RAM 8 → 12 GB tại nhà cung cấp, máy khởi động lại. Trước đó đã kiểm: 7 dịch vụ prod đặt `unless-stopped`, ảnh còn đủ, Docker bật cùng máy.
- **Hậu kiểm 17:06:** `free` 11.960 MB, swap 0 / 6 GB; 7 dịch vụ prod tự lên, 4 dịch vụ có kiểm sức khoẻ đều `healthy`; `/` → 200, `/lien-he` → 200, `/up` → 200; dịch vụ dev lên (`bsweb_dev_horizon` vẫn báo `unhealthy` như trước, do phép kiểm của nó). `/tmp` tự sạch khi khởi động: ổ từ 42 GB xuống 29 GB đã dùng.
- **Phát hiện về ổ:** trình duyệt kiểm màn hình (Chromium bản snap, chạy ẩn) để lại một hồ sơ tạm mỗi lần mở trong `/tmp/snap-private-tmp/snap.chromium/tmp/` — 12 GB sau 5 ngày, 3–5 GB mỗi ngày có kiểm. Luật dọn `/tmp` của hệ thống không tới được thư mục này (`/usr/lib/tmpfiles.d/snapd.conf` loại trừ nó).
- **Thêm trên host (owner duyệt 08/10):**
  - `/usr/local/sbin/bsweb-daily-housekeeping` — xoá hồ sơ tạm nói trên khi quá 2 ngày; lưu lịch sử các tệp chỉ dẫn của Claude Code (chỉ trên máy). **Chưa đặt lịch chạy**: việc đặt lịch do owner làm. Gỡ: xoá tệp này và dòng lịch tương ứng.
  - `/root/.local/bin/ccd` — lệnh vào phòng tmux của tài khoản `designbot`. Gỡ: xoá tệp.
  - `/root/.local/bin/claude-room` (lệnh `cc`): khớp đúng tên phòng tmux (`-t "=tên"`), và gõ lại lệnh mở Claude khi phòng còn mà shell của phòng không chạy gì. Bản trước: `claude-room.bak-20261008` cùng thư mục.
- **Theo dõi:** 12 GB chỉ dư khoảng 1 GB so với đỉnh đã đo; mỗi lúc chỉ một trình duyệt kiểm màn hình. Xét nâng 16 GB nếu trong 7 ngày swap dùng quá 1 GB hoặc bộ nhớ trống dưới 1,5 GB.

### 2026-10-07 — Thêm 4 GB swap (`/swapfile2`) vì tab Chrome của designbot bị tắt do hết bộ nhớ

- **Sự cố:** tab Claude Design của designbot hiện "Aw, Snap! Error code: 9". Nhật ký kernel ghi `Out of memory: Killed process … (chrome)`, UID 1000 = `designbot`. Hôm nay bị 5 lần: 00:40, 02:27, 05:23, 06:48, 23:24. RAM riêng của tab lúc bị tắt là 3,3–4,4 GB. Lúc đó swap 2 GB đã dùng 1,5 GB; dev, prod và các phiên Claude dùng thường trực khoảng 2 GB.
- **Thao tác:** `23:5x (+07)`, owner duyệt trong phiên ("thêm swap").
  - `fallocate -l 4G /swapfile2 && chmod 600 /swapfile2 && mkswap /swapfile2 && swapon /swapfile2`
  - Thêm dòng `/swapfile2 none swap sw 0 0` vào `/etc/fstab` (bản sao lưu `/etc/fstab.bak-20261007`), rồi `systemctl daemon-reload`.
  - Không `swapoff` tệp cũ, vì làm vậy sẽ đẩy 1,5 GB đang ở swap về RAM. Giữ `vm.swappiness=10`. Không khởi động lại dịch vụ nào.
- **Sau thao tác:** swap tổng 6 GB (`/swapfile` 2 GB + `/swapfile2` 4 GB); ổ `/` còn khoảng 60 GB trống.
- **Gỡ:** `swapoff /swapfile2 && rm /swapfile2`, rồi xóa dòng `/swapfile2` trong `/etc/fstab`.

### 2026-10-06 — Cài màn hình ảo + Google Chrome cho "designbot" (thử cho Claude Code điều khiển Claude Design)

- **Cài:** `2026-10-06 ~13:55 (+07)` — owner chạy `bash /root/designbot-setup.sh` (Claude Code soạn; lệnh cài trực tiếp của Claude Code bị bộ kiểm soát quyền chặn). Owner duyệt trong phiên: "cài tự động cho tôi mọi thứ phù hợp".
- **Gói:** 41 gói mới cho `xvfb openbox x11vnc fonts-noto-core fonts-noto-cjk` + `google-chrome-stable` 154.0.8037.97 và `fonts-liberation` từ nguồn apt Google (`/etc/apt/sources.list.d/google-chrome.list`, khóa `/etc/apt/keyrings/google-chrome.gpg`). **0 gói nâng cấp, 0 gỡ** (script tự dừng nếu có); bỏ `dbus-x11` vì nó kéo nâng cấp 7 gói dbus. `NEEDRESTART_SUSPEND=1` — không dịch vụ nào khởi động lại. ~684 MB đĩa.
- **Người dùng:** `designbot` (không sudo). Chrome + Claude Code (2.1.291, `~/.local/bin`) chạy dưới user này; `~/desk-start.sh` / `~/desk-stop.sh` bật/tắt Xvfb `:99` + openbox + x11vnc (chỉ `127.0.0.1:5901`, mật khẩu ở `/root/designbot-vnc-password.txt` 600) + Chrome (`~/chrome-profile`).
- **Hậu kiểm:** container prod giữ nguyên thời gian chạy (app 8 ngày, pg 2 tháng) — không restart; cổng 5901 chỉ nghe localhost.
- **Gỡ:** `apt-get remove google-chrome-stable xvfb openbox x11vnc fonts-noto-core fonts-noto-cjk && rm /etc/apt/sources.list.d/google-chrome.list /etc/apt/keyrings/google-chrome.gpg && userdel -r designbot` (không `autoremove` — chỉ đúng bộ đã cài).
- **Còn chưa biết:** tiện ích Claude in Chrome có thao tác được trên claude.ai không — thử sau khi owner đăng nhập qua VNC. Không chạy được thì gỡ theo dòng trên.

### 2026-10-05 — Deploy #161–#175 (sửa CMS + nút quản trị, gói và ghi đè tính năng theo website, 301 tên miền `private`)

- **Deploy:** `13:38 (+07)`, owner chạy. Prod `1b34c7c` → `57dc5ea` (28 commit).
  - Không có migration. Không đổi config, routes, dependency.
  - Dump: `prod-predeploy-1b34c7c-20261005-063832.sql.gz`.
- **Gồm:**
  - Sửa CMS và màn quản trị (#167–#174): nút viết dưới dạng component bấm được trở lại (Tắt 2 lớp, Ngắt MXH, Xóa ghi đè email) · thao tác hàng loạt chỉ chạm đúng các dòng của tab đang mở ("Xóa vĩnh viễn" không còn xóa bài đang hiển thị) · gửi duyệt cần quyền sửa chính bài đó, không đăng hay gửi duyệt từ Thùng rác, xét bài dưới khóa dòng · bộ hẹn giờ chỉ đăng bài còn đến hạn · bài bị trả về chỉ giao cho người gửi duyệt được · giờ hiển thị theo múi giờ website · component quản trị chỉ còn tiền tố `<x-bs-admin::…>`.
  - Tên miền (#162): 301 về tên chính trả `Cache-Control: private, max-age=3600` (trước là `public`).
  - Gói + ghi đè tính năng theo website, chỉ backend, chưa có màn (#163, #165, #175): lệnh `site:feature` và `platform:plan`; công tắc "Lời mời nâng gói" mặc định tắt.
  - Docs và gói prompt thiết kế (#161, #164, #166, #169).
- **Trước deploy:** CI của main xanh ở `57dc5ea`. QA cục bộ 1733 test.
- **Hậu kiểm:**
  - Script: `/` 200 · `/lien-he` 200 · `/admin/login` 200 · `/admin` 302 · qua Caddy `https://av1.baoson.net/` 200 · 0 dòng lỗi trong log 10 phút.
  - `https://giuonggapdep.com/lien-he` → 301 `https://av1.baoson.net/lien-he`; header `cache-control: max-age=3600, private`.
  - `site:feature av1.baoson.net` in đủ 6 tính năng, chưa có giá trị riêng nào; `platform:plan` in "Upgrade invitation: off", chưa có gói nào.
  - Chưa kiểm bằng tay trên trình duyệt: các nút đã sửa ở #172 và thao tác hàng loạt ở #173.

### 2026-10-03 — Deploy #158–#159 (giữ `www` chờ trỏ + báo khi tên miền gặp vấn đề)

- **Deploy:** `15:51 (+07)`, owner chạy. Prod `8089e28` → `1b34c7c`.
  - Migration `2033_01_01_000000_add_domain_notification_kinds` (8 ms): thêm `system.domain_problem` và `security.domain_taken_over` vào CHECK `site_notifications.kind`.
  - Dump: `prod-predeploy-8089e28-20261003-085125.sql.gz`.
- **Gồm:** #158 cách viết chưa trỏ được giữ khi cách viết kia đang chạy (trước đó bị xoá sau 7 ngày, không thêm lại được) · #159 người quản lý tên miền của website được báo bằng chuông + mail (hỏng, còn 7 ngày, đã ngừng, bị lấy lại; khỏi lại và dòng chờ bị xoá chỉ báo chuông) · #156 script thử tải báo rõ bước lỗi · #157 docs.
- **Trước deploy:** CI của main xanh ở `1b34c7c`. QA cục bộ 1642 test. #159 được rà soát độc lập (Opus, chỉ đọc), các lỗi tìm ra đã sửa trong cùng PR.
- **Hậu kiểm:**
  - Script: `/` 200 · `/lien-he` 200 · `/admin/login` 200 · `/admin` 302 · qua Caddy `https://av1.baoson.net/` 200 · 0 dòng lỗi trong log 10 phút.
  - CHECK mới có đủ 2 loại và đã VALIDATE; `event:list` có `TellSiteAboutDomain` (hàng đợi) nghe `DomainNeedsAttention`.
  - Website An Vinh có 1 người giữ quyền `domains.manage` (người sẽ nhận thông báo).
  - `giuonggapdep.com` và `www.giuonggapdep.com` vẫn 301 về `av1.baoson.net` giữ đường dẫn và tham số.

### 2026-10-03 — Deploy #155 (có `www` / không `www`: chỉ một cách viết chạy, cách kia chuyển 301) + hoàn tất `www.giuonggapdep.com`

- **Deploy:** `12:18 (+07)`, owner chạy. Prod `e32e138` → `8089e28`.
  - Migration `2032_01_01_000000_add_redirect_flag_to_domains` (11 ms): thêm `domains.is_redirect` + 2 CHECK; tự đánh dấu `www.giuonggapdep.com` là cách viết chuyển hướng.
  - Script tự restart PgBouncer sau migration; `PermissionRegistry` không đổi.
  - Dump: `prod-predeploy-e32e138-20261003-051837.sql.gz`.
- **Trước deploy:** CI của main xanh ở `8089e28`. QA cục bộ 1623 test. Bài thử tải Octane đạt (lần chạy đầu dừng ngay sau `migrate:fresh`; restart PgBouncer rồi chạy lại thì đạt — #156 làm script báo rõ bước nào lỗi).
- **Hậu kiểm (script):** `/` 200 · `/lien-he` 200 · `/admin/login` 200 · `/admin` 302 · qua Caddy `https://av1.baoson.net/` 200 · 0 dòng lỗi trong log 10 phút.
- **Hoàn tất `www` (`12:33`, owner chạy `site:domain … check` rồi `https`):**
  - Lệnh kiểm xác minh cả hai cách viết một lượt; lệnh HTTPS chỉ xin chứng chỉ cho `www` (tên gốc đã có).
  - Chứng chỉ Let's Encrypt cho `www.giuonggapdep.com` cấp ngay, hiệu lực 03/10/2026 → 01/01/2027; `ssl_status` = `active`.
  - `http://www.giuonggapdep.com/lien-he?a=1` → 308 (Caddy) → `https://www.giuonggapdep.com/lien-he?a=1` → **301 thẳng** `https://av1.baoson.net/lien-he?a=1` (trang công khai đi một bước tới tên chính của website), `Cache-Control: max-age=3600, public`, HSTS `max-age=2592000`.
  - `https://www.giuonggapdep.com/admin/login` → 301 `https://giuonggapdep.com/admin/login` (khu quản trị về cách viết đang chạy, không về tên chính).
- **Còn lại:** `giuonggapdep.com` vẫn là tên miền thử — gỡ bằng `site:domain av1.baoson.net remove giuonggapdep.com` khi không dùng nữa (gỡ cả hai cách viết).

### 2026-10-03 — Tên miền riêng đầu tiên chạy thật trên prod (`giuonggapdep.com`, gắn thử vào An Vinh)

- **Thao tác:** `00:47–00:48 (+07)`, owner chạy lệnh `site:domain` trên `bsweb_prod_app`: gắn → kiểm → bật HTTPS. Không đặt làm tên miền chính.
- **DNS của tên miền** (máy chủ DNS `dns1/dns2.baoson.net`): tên gốc → `103.82.27.129` (trùng `website.baoson.net`); `www` → CNAME `website.baoson.net`; không có CAA.
- **Kết quả (đọc từ prod):**
  - Xác minh tự động đạt ngay khi kiểm.
  - Chứng chỉ Let's Encrypt cấp qua Caddy on-demand trong 7 giây (job `IssueDomainCertificate` DONE), hiệu lực 02/10 → 31/12/2026. Không cần đặt `CUSTOM_DOMAIN_TLS_ENDPOINT`: container tự gọi được địa chỉ công khai của máy chủ.
  - `http://giuonggapdep.com/` → 308 sang HTTPS (Caddy) → 301 sang `https://av1.baoson.net/` giữ nguyên đường dẫn và tham số; `/admin/login` mở tại chỗ (200), không bị chuyển.
  - HSTS trên tên miền khách: `max-age=2592000`; trên `av1.baoson.net` giữ `max-age=31536000; includeSubDomains`.
  - Nhật ký có đủ 3 dòng `tenancy.domain.attached` / `verified` / `https_requested`. 0 dòng lỗi trong log app và Horizon.
- **Còn lại:** `www.giuonggapdep.com` đã gắn nhưng chưa kiểm + chưa bật HTTPS (mở bằng HTTPS sẽ lỗi bắt tay cho tới khi làm; để nguyên thì dòng chờ tự xoá sau 7 ngày). Đây là tên miền thử — gỡ bằng `site:domain av1.baoson.net remove giuonggapdep.com` khi không dùng nữa.

### 2026-10-02 — Deploy lô #142–#152 (backend tên miền riêng, chưa có màn)

- **Deploy:** `23:52 (+07)`, owner chạy. Prod `1dc066c` → `e32e138`. Gồm:
  - #143: migration `2030_01_01_000000_add_verification_and_https_state_to_domains` (21 ms) — thêm cột xác minh / HTTPS / cách trỏ, đánh dấu tên miền phụ nền tảng là đã xác minh, 3 index duy nhất.
  - #145: migration `2031_01_01_000000_let_sites_wait_for_the_same_domain` (2 ms) — bỏ ràng buộc duy nhất cũ trên `hostname`.
  - #144 một chỗ phân giải host → website (chỉ tên đã xác minh, có cache) · #146 bật HTTPS + tên miền chính + `domains:recheck` hằng ngày · #148 cổng quyền + nhật ký · #149 chuyển 301 về tên miền chính · #151 HSTS theo loại tên miền · #152 sửa sau rà soát độc lập · #147 sửa khoá Pest · còn lại là docs.
  - Script tự restart PgBouncer sau migration. `PermissionRegistry` không đổi nên không chạy `rbac:sync`.
  - Dump: `prod-predeploy-1dc066c-20261002-165243.sql.gz`.
- **Trước deploy:**
  - CI của main xanh ở `e32e138`.
  - QA cục bộ: 1603 test.
  - Bài thử tải Octane trên nhánh #149: 200 + 200 lượt xen kẽ hai site, không lộ dữ liệu.
  - Prod chỉ có một dòng `domains` (`av1.baoson.net`, tên miền phụ, tên chính); không website nào có hai tên chính.
- **Hậu kiểm (23:53):**
  - `/` 200 · `/lien-he` 200 · `/admin/login` 200 · `/admin` 302 · qua Caddy `https://av1.baoson.net/` 200 · 0 dòng lỗi trong log 10 phút.
  - `av1.baoson.net` đã được đánh dấu xác minh; đủ 3 index mới.
  - `/caddy/ask`: `av1.baoson.net` 200, tên chưa gắn 404. Host lạ 404.
  - HSTS trên `av1.baoson.net` giữ `max-age=31536000; includeSubDomains`; không có `X-Robots-Tag` (công tắc `NOINDEX_PLATFORM_SUBDOMAINS` chưa bật).
  - `domains:recheck` có trong lịch (00:00 hằng ngày theo giờ container).
- **Trạng thái tính năng:** ngủ. Chưa có màn; chỉ lệnh `site:domain` gắn được tên miền. Cấp chứng chỉ thật cho tên miền khách chưa từng chạy — lần gắn đầu tiên dùng một tên miền thử. `.env` prod chưa đặt `CUSTOM_DOMAIN_TARGET` (mặc định = `PLATFORM_HOST`).
- **Sự cố trên dev trong ngày:** hai lượt Pest chồng nhau treo 4 giờ (lượt chờ khoá chặn `CREATE INDEX CONCURRENTLY` của lượt đang chạy), chặn mọi lượt Pest trên máy. Owner dừng hai container; #147 sửa cách chờ khoá, đã kiểm lại bằng hai lượt chồng nhau.

### 2026-10-01 — Deploy lô #135–#137 (lõi đăng nhập dưới tên khách, chưa có nút ở console)

- **Deploy:** `16:12 (+07)`, owner chạy. Prod `ff75886` → `1dc066c`. Gồm:
  - #135: 2 migration chỉ thêm, đều xong dưới 5 ms. `2028_01_01_000000_add_impersonator_to_audit_logs` thêm 2 cột nullable. `2029_01_01_000000_add_support_sign_in_notification_kind`: CHECK `NOT VALID` → `VALIDATE`.
  - #136: kết nối hộp thư gửi của site cần quyền `settings.manage`.
  - #137: lõi đăng nhập dưới tên thành viên, thêm quyền `platform.sites.impersonate`.
  - Còn lại là commit docs.
  - Script deploy lần đầu tự restart PgBouncer sau migration và tự chạy `rbac:sync`: 36 quyền, 3 vai trò nền tảng.
  - Dump: `prod-predeploy-ff75886-20261001-091207.sql.gz`.
- **Trước deploy:**
  - CI của main xanh.
  - QA cục bộ trên mã đã gộp #136 + #137: 1436 test.
  - Bài thử tải Octane có thêm nhánh phiên hỗ trợ: 200 + 200 lượt xen kẽ hai site, không lộ dữ liệu.
- **Hậu kiểm:**
  - `/`, `/lien-he` (có ô đồng ý), `/admin/login` → 200; `/admin` → 302; qua Caddy → 200.
  - `audit_logs.impersonator_id/_label` có mặt; CHECK loại thông báo mới đã validate; quyền mới có trong `permissions`; 0 index INVALID.
  - Log app + horizon 0 lỗi, không có lỗi "cached plan".
  - Khách chưa thấy gì mới: chưa có nút cấp link ở console (PR3 chờ thiết kế D3-2/D4-1).

### 2026-09-30 — Deploy lô #124–#130 (thay đổi chờ duyệt, còn trơ) + siết cấu hình auto-mode

- **Deploy:** `15:30 (+07)` — prod `a1bc675` → `ff75886` (23 commit: gói prompt thiết kế + nguồn thiết kế #124/#130 · test #125 · C5 PR1–3 #126–#128 = bảng + action cho thay đổi chờ duyệt, chưa nối vào trình soạn · docs #123 #129). 2 migration chỉ thêm: `2026_01_01_000000_create_entry_drafts_table` (26 ms) · `2027_01_01_000000_add_target_to_workflow_log` (5 ms, DEFAULT hằng số + CHECK `NOT VALID` → `VALIDATE`). Dump: `prod-predeploy-a1bc675-20260930-083043.sql.gz`. Rà phản biện C5 trước deploy: 0 critical/high; lỗi medium M1 đã sửa ở `668d3b0`.
- **Hậu kiểm:** `/` `/lien-he` (có ô đồng ý) `/admin/login` → 200, `/admin` → 302, qua Caddy → 200; 30/30 địa chỉ sitemap → 200; `entry_drafts` bật RLS + FORCE, 1 policy; `workflow_log_target_check` đã validate; 0 index INVALID; log app + horizon 0 lỗi, `laravel.log` không có dòng mới.
- **Cấu hình auto-mode (owner, 13:41):** `~/.claude/settings.json` cấp user — thêm 3 luật soft_deny (đổi máy chủ chung · thao tác prod ngoài đọc · xoá sạch DB dev dùng chung) + 1 hard_deny (huỷ dữ liệu prod), viết lại 5 mục môi trường; sao lưu `settings.json.bak-automode-20260930-134106`.

### 2026-09-28 — Deploy 3 lần (Q14 · lịch sử phiên bản · index tra FK) + dọn phiên Claude nhàn rỗi

- **Máy chủ (sáng):** swap đầy (2042/2047 MB) vì 12 phiên Claude nhàn rỗi trong tmux (~3,2 GB, mỗi phiên kèm 1 container `boost:mcp`). Owner cho đóng hết, chỉ giữ phiên đang làm → RAM dùng 5,3 → 2,4 GB, swap 2,0 → 0,7 GB. Prod không bị đụng.
- **Deploy 1:** `10:30 (+07)` — prod `0cd245e` → `d9eded6` (6 commit: 5 tài liệu + module tính năng đọc qua `Tenancy\Context`), 0 migration. Dump: `prod-predeploy-0cd245e-20260928-033043.sql.gz`. Hậu kiểm: 30/30 địa chỉ trong sitemap → 200, log 0 lỗi.
- **Deploy 2:** `14:18 (+07)` — prod `d9eded6` → `405afac` (2 commit: lưu trang hẹn giờ/riêng tư #117 + lịch sử phiên bản #118). 1 migration `2023_01_01_000000_create_entry_revisions_table` (34 ms, chạy bằng `pgsql_admin`). Dump: `prod-predeploy-d9eded6-20260928-071835.sql.gz`. Dữ liệu: `cms:snapshot-published` ghi 20 bản gốc, khớp 20 bản dịch đang công khai (1 site, 0 lỗi).
- **Hậu kiểm deploy 2:** `/` `/lien-he` (có ô đồng ý) `/admin/login` → 200, `/admin` → 302, qua Caddy → 200; 30/30 địa chỉ sitemap → 200; log app + horizon 0 lỗi; `entry_revisions` bật RLS + FORCE; `cms:prune-revisions` chạy 00:00 hằng ngày.
- **Script deploy (bản cục bộ):** lệnh rollback chỉ gỡ ô đồng ý khi quay về code trước `bfaf682` — trước đó nó luôn gỡ, kể cả khi code đích vẫn hỗ trợ ô này (bắt buộc về pháp lý); thêm bước `cms:snapshot-published` khi lệnh có trong bản mới. Rollback về `d9eded6` không cần khôi phục dump (lô chỉ thêm bảng).
- **Deploy 3:** `23:47 (+07)` — prod `405afac` → `a1bc675` (5 commit: ops-log #119 · index tra FK #120 · bỏ index trùng #121 · Pint + rules #122). 2 migration chỉ đụng index, chạy bằng `pgsql_admin`: `2024_01_01_000000_add_foreign_key_lookup_indexes` (34,69 ms — 15 index `CONCURRENTLY`, 8 partial) · `2025_01_01_000000_drop_duplicate_prefix_indexes` (6,55 ms — bỏ 4 index trùng tiền tố). Dump: `prod-predeploy-405afac-20260928-164724.sql.gz`. Lệnh dữ liệu idempotent: 0 thay đổi.
- **Hậu kiểm deploy 3:** `/` `/lien-he` (có ô đồng ý) `/admin/login` → 200, `/admin` → 302, qua Caddy → 200; 15/15 index mới hợp lệ, 0 index trùng còn lại, 0 index INVALID, 2 migration ở batch 15; 30/30 địa chỉ sitemap → 200; log container app/horizon/scheduler 0 dòng lỗi. Rollback chỉ cần code (index mới vô hại; 4 index đã bỏ vốn thừa) — không cần dump.
- **Log app prod:** kênh `stack → single` = `storage/logs/laravel.log` (app ghi được); dòng cuối 03/08 ⇒ 8 tuần không có warning/lỗi. Hậu kiểm log xem cả file này lẫn `docker logs`.

### 2026-09-27 — Deploy lô #94–#113 + diễn tập khôi phục lần đầu

- **Deploy:** `23:29 (+07)` — owner chạy script deploy có ghim SHA: prod `9daf094` → `0cd245e` (33 commit, 0 migration, không đổi dependency). Dump trước deploy: `/opt/bswebsaas/db-backups/prod-predeploy-9daf094-20260927-162912.sql.gz`. Dữ liệu: ô đồng ý thêm vào 1 form liên hệ (`forms:sync-contact-fields`), 7 chuyên mục được ghi `path` (`cms:rebuild-taxonomy-paths`).
- **Hậu kiểm:** `/`→200, `/lien-he`→200 (có ô đồng ý), `/tin-tuc`→200, `/admin`→302, `/admin/login`→200; log app 0 dòng lỗi; Horizon chạy.
- **Lần preflight đầu (23:22) dừng:** tra CI của commit (`gh run list --commit`) trả rỗng dù CI đã xanh; cùng lệnh chạy lại vài phút sau ra `completed:success`. Nguyên nhân chưa xác định (không tái hiện được); prod không bị đụng. Script deploy giờ in lỗi thật của `gh` và thử lại 3 lần.
- **Diễn tập khôi phục lần đầu:** `23:30 (+07)` — owner chạy tay `scripts/restore-drill-prod-db.sh` trên bản prod: đạt (chi tiết: `runbooks/prod-db-backup-restore.md` §9). Log `/var/log/bsweb-restore-drill.log` (600).
- **Crontab (owner, 23:4x):** backup `15 3 * * *` chạy từ `/opt/bswebsaas/prod/scripts/` (đọc `.env` prod — đủ 6 biến bắt buộc) + diễn tập `45 4 1 * *` → `/var/log/bsweb-restore-drill.log` (runbook §3); dòng cũ chạy script từ `dev/` đã bỏ.
- **Tạo lại container (owner, 23:5x):** `docker compose up -d` trong bản prod — app/horizon/scheduler chạy `bsweb/app:prod` (`e00aba…`, PHP 8.5.7), PgBouncer theo digest; valkey/pg/caddy không đổi. Hậu kiểm: app + horizon healthy, 0 restart; `/` `/lien-he` (có ô đồng ý) `/tin-tuc` `/admin/login` → 200, `/admin` → 302; log 0 lỗi. Build cũ `da1e043…` đã không còn trong kho image từ trước (không giữ được làm đường lùi); đường lùi = `bsweb/app:prod` hiện tại, cùng runtime đã đo.
- **Giám sát (owner):** healthchecks.io 2 check (backup đêm `15 3 * * *` grace 2h · diễn tập `45 4 1 * *` grace 1 ngày, múi `Asia/Ho_Chi_Minh`), URL trong `.env` prod (`BACKUP_`/`RESTORE_HEALTHCHECK_URL`, script host tự đọc); diễn tập chạy lại 23:52 để thử ping — đạt, không có cảnh báo ping. UptimeRobot cho av1.baoson.net + website.baoson.net.
- **Backup đêm đầu từ bản prod (28/09 03:15 +07):** upload `db-bswebsaas-20260927-201501.sql.gz`, prune giữ 12 / xoá 2 (bản 23/08 quá 35 ngày; bản 19/09 là bản thừa trong tuần ISO của 20/09 — đúng chính sách §5), không có cảnh báo ping healthcheck.

### 2026-09-25 — Cài rồi gỡ ImageMagick (công cụ đo một lần cho PR #92)

- **Cài:** `2026-09-25 11:48 (+07)` — `apt-get install -y imagemagick` trên host `103.82.27.129`, kéo theo tổng **38 gói** (1 chính + 37 phụ thuộc).
- **Lý do:** pixel-diff before/after cho PR #92 (AA màu + focus) — dùng `compare` / `identify` / `convert` để chứng minh thay đổi navy→accent KHÔNG đổi light-mode. Công cụ đo một lần, **không** phải phụ thuộc của app (app chạy trong container, không có extension `imagick`; composer/config không tham chiếu ImageMagick).
- **Gỡ:** `2026-09-25 17:16 (+07)` — `apt-get remove -y <38 gói>` (KHÔNG `autoremove`, chỉ đúng bộ đã cài). Mô phỏng `apt-get -s remove` + thực tế đều gỡ đúng 38 gói: **docker-ce không bị đụng** (bản đang cài không phụ thuộc `libltdl7`; tên xuất hiện trong `apt-cache rdepends` chỉ là cross-version artifact), `fontconfig-config` vẫn thoả nhờ `fonts-dejavu-core` đã cài. Giải phóng ~99.9 MB.
- **Hậu kiểm:** dpkg còn 0/38 gói; `convert`/`compare`/`identify` biến mất; docker daemon + prod containers Up/healthy; `/`→200, `/lien-he`→200, `/admin`→302, `/admin/login`→200; app/horizon 0 lỗi.
- **38 gói:** `fonts-droid-fallback`, `fonts-noto-mono`, `fonts-urw-base35`, `ghostscript`, `imagemagick`, `imagemagick-6-common`, `imagemagick-6.q16`, `libdjvulibre-text`, `libdjvulibre21`, `libfftw3-double3`, `libfontenc1`, `libgs-common`, `libgs10`, `libgs10-common`, `libidn12`, `libijs-0.35`, `libimath-3-1-29t64`, `libjbig2dec0`, `libjxr-tools`, `libjxr0t64`, `liblqr-1-0`, `libltdl7`, `libmagickcore-6.q16-7-extra`, `libmagickcore-6.q16-7t64`, `libmagickwand-6.q16-7t64`, `libnetpbm11t64`, `libopenexr-3-1-30`, `libopenjp2-7`, `libpaper-utils`, `libpaper1`, `libraw23t64`, `libwebpdemux2`, `libwebpmux3`, `libwmflite-0.2-7`, `netpbm`, `poppler-data`, `xfonts-encodings`, `xfonts-utils`.
- **Rút ra → `CLAUDE.md` §7 (Host safety):** không cài/gỡ gói hệ thống trên host chung khi chưa được owner duyệt; công cụ đo phải nằm trong repo hoặc container.

## 2026-11-20 23:0x (+07) — cài `ffmpeg` trên host (anh Tuyền duyệt)

- **Lệnh:** `apt-get install -y ffmpeg` (bản 6.1.1-3ubuntu5, Ubuntu noble).
- **Duyệt:** anh Tuyền nhắn 20/11 trong phiên: «nếu cần thiết thì cho phép máy chủ cài ffmpeg».
- **Lý do:** trích khung hình từ video quay màn hình admin của anh (.mp4 H.264) để tìm lỗi chuyển trang chậm. Bản ffmpeg kèm Playwright là bản rút gọn, không mở được mp4.
- **Gỡ:** `apt-get remove -y ffmpeg`, rồi xem `apt-get -s autoremove` trước khi dọn các thư viện đi kèm.

## 2026-11-22 08:0x (+07) — trần RAM cho dev và test sau sự cố hết RAM 21/11

- **Sự cố:** 21/11 04:46:58 một bài đo tải (8 tiến trình con fork, mỗi tiến trình nạp danh mục quyền của 2000 site) chạy trên stack thử không có trần RAM. 04:48–04:50 RAM đầy 12 GB và swap 3,6 GB. Kernel OOM killer giết Chrome, PHP, `user@0.service` (systemd giết luôn mọi tiến trình con) và các phiên Claude trong tmux. Cả 3 phòng chết. 22/11 07:52 máy được khởi động lại. Việc dọn dẹp 04:15 không liên quan: nó không giết tiến trình nào, và RAM lúc 04:30–04:40 vẫn bình thường (3,2 GB). Bằng chứng: `journalctl -b -1 -k` (Out of memory: Killed process), `sar -r -f /var/log/sysstat/sa21`.
- **Đã làm (chỉ dev, prod không đổi):**
  - `docker-compose.override.yml` trong cây dev (git-ignored; prod là checkout riêng, không đọc tệp này): trần app 6 GB, horizon 1 GB, scheduler 512 MB, postgres 2 GB, pgbouncer 256 MB, valkey 512 MB, cùng `cgroup_parent: bsweb-test.slice`. Container đang chạy nhận trần ngay bằng `docker update`, không khởi động lại. Đo: PHPStan đầy đủ đạt đỉnh 2,4 GB trong trần 6 GB.
  - `plans/tools/pest-scratch.sh`: trần app 4 GB (`SCRATCH_MEM` để đổi), pg 2 GB, valkey 1 GB, pgbouncer 256 MB, cùng nhóm `bsweb-test.slice`. Đã chạy thử, đạt.
- **Anh đã chạy 22/11 08:3x** (bộ chặn không cho AI sửa systemd của máy chủ). Kết quả: `bsweb-test.slice` có memory.max 6 GB, high 5 GB, swap 2 GB; `user.slice` có max 8 GB, high 7 GB. Tệp nằm ở `/etc/systemd/system/bsweb-test.slice` và `/etc/systemd/system/user.slice.d/50-bsweb-memory.conf`, nên giữ được qua lần khởi động lại. Các container dev đã chạy từ trước chỉ vào nhóm này khi được tạo lại; trong lúc chờ, mỗi container vẫn có trần riêng. Lệnh đã chạy: `bash /opt/bswebsaas/dev/plans/tools/host-memory-guard-261122.sh`. Lệnh này đặt `bsweb-test.slice` (cả dev lẫn test) tối đa 6 GB và `user.slice` (các phòng Claude, shell, Chrome) tối đa 8 GB. Prod không có trần. Chỉ ghi tệp cấu hình systemd, không cài gói.
- **Gỡ:**
  - Phần máy chủ: chạy lại script trên, thêm `undo`.
  - Phần dev: xoá `docker-compose.override.yml` rồi chạy `docker compose up -d`. Bỏ các dòng `--memory`, `mem_limit`, `cgroup` trong `pest-scratch.sh`.

## 2026-12-16 17:xx–18:4x (+07): An Vinh switches to its own domain ckanvinh.vn

- **Done:** in An Vinh's admin, `ckanvinh.vn` and `www.ckanvinh.vn` were added, verified (DNS-only A record to 103.82.27.129), given a Let's Encrypt certificate through Caddy on-demand, and set as the primary.
  - `av1.baoson.net` and `www.ckanvinh.vn` now 301 to `https://ckanvinh.vn/…`, keeping the path; `http://` gives 308.
  - The admin still runs at `av1.baoson.net/admin`.
- **Checked 18:4x:**
  - 59/59 sitemap pages return 200.
  - 0 occurrences of `av1.baoson.net` in page HTML.
  - canonical, og, hreflang, sitemap and robots all use `ckanvinh.vn`.
  - Images come from `files.baoson.net`, which does not depend on the site domain.
  - Microsoft 365 DNS records (DKIM, autodiscover) are DNS-only.
- **Temporary host change (owner ran it with `!` 16/12):** `resolvectl dns ens3 203.119.73.106 8.8.8.8 && resolvectl flush-caches`.
  - The ISP resolver (117.122.125.106) kept the old Vinahost NS delegation in its cache, so the domain check kept saying "not pointed".
  - The change is not persistent: it reverts on reboot.
  - The permanent fix is in the app: PR #1605 reads DNS from the authoritative servers. Once it is deployed, the check no longer depends on the host resolver.
  - Undo by hand: `resolvectl revert ens3`.
  - Gone since the host reboot of 16/12 23:15. Checked 17/12: `resolvectl dns ens3` lists 203.119.73.106, 117.122.125.106 and 8.8.8.8, the host's own list, and the current server is the ISP's 117.122.125.106. Release 67 (#1605, live 17/12) still reads ckanvinh.vn as pointed through the authoritative servers, so nothing depends on the temporary change and no revert is needed.
- **Left for the owner** (row 203 in `plans/viec-cua-anh.md`):
  - submit `ckanvinh.vn` to Search Console and Bing;
  - check Cloudflare Web Analytics;
  - send one test form;
  - delete the old Vinahost DNS zone.
