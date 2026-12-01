# `docs/` — bản đồ tài liệu BSWebSaaS

Đọc theo thứ tự: **CLAUDE.md** (quy ước + guardrail; luật theo vùng code ở `.claude/rules/`, agent tự nạp khi đọc file khớp)
→ **`design.md`** (thiết kế hệ thống, nguồn sự thật) → **`roadmap.md`** (đang ở đâu, làm gì tiếp) → phần liên quan bên dưới.

| Đường dẫn | Là gì | Ai sửa / khi nào |
|---|---|---|
| `design.md` | Thiết kế hệ thống — nguồn sự thật. Quyết định kiến trúc = ADR ở Phụ lục A + changelog `v2.x` | Chỉ sửa khi owner chốt (COUNCIL, CLAUDE.md §10) |
| `roadmap.md` | Vị trí hiện tại + các mạch việc + việc kế tiếp | Cập nhật khi một mạch đổi trạng thái |
| `saas-starter-screen-map.md` | Sổ đăng ký màn hình SaaS Starter: thiết kế / handoff / code / prompt — thước đo "đủ 100%" | Mỗi khi nhận handoff hoặc build xong một màn |
| `notes/` | Quyết định chi tiết theo chủ đề (normative) — vd `section-style-system.md`, `data-platform-standards.md` | Theo quyết định owner |
| `notes/admin-ux-conventions.md` | Bản sao luật UX của project thiết kế (CLAUDE.md §0–§15 + LESSONS phía thiết kế) để bản port Livewire trích dẫn | Chủ sở hữu luật là project thiết kế; đồng bộ khi nhận export mới |
| `notes/design-tokens.md` | Chuẩn tên biến thiết kế (màu, cỡ chữ, khoảng cách…) cho trang quản trị và website khách: 3 tầng theo Tailwind 4, bảng tên cũ → tên mới, cách đổi tông bằng một màu (owner chốt 07/10) | Trước mọi CSS mới, khi chuyển màn thiết kế sang code |
| `adr/` | Bản chi tiết ADR-19..22 (Draft). Chỉ mục chính thức vẫn ở `design.md` | Theo từng ADR |
| `builder_v3_spec.md`, `builder_v3_section_catalog.md`, `reusable_blocks_spec.md`, `tracking_*.md`, `admin-architecture-decision.md` | Spec theo mạch (Builder v3, khối tái dùng, tracking, admin) | Theo mạch |
| `design-briefs/` | Brief và bộ prompt gửi Claude Design (đã được owner duyệt) | Khi đặt thiết kế mới |
| `design-source/` | Bản export cũ của dự án Claude Design — **chỉ là lịch sử, không phải nguồn thiết kế**. Nguồn duy nhất của giao diện quản trị là canvas thiết kế của owner (link trong skill `bs-design-canvas`, bản sao `plans/design-canvas/admin/project/`) | Không nhập thêm |
| `design_handoff_<slug>/` | Handoff thiết kế đã nhận: `.dc.html` + `README.md` — port 1:1 (CLAUDE.md §8) | Khi nhận export từ Claude Design |
| `runbooks/` | Quy trình vận hành (deploy ứng dụng prod, deploy media worker, backup/restore DB, sổ tay sự cố máy chủ một trang) | Khi quy trình đổi |
| `archive/` | Tài liệu hết vai trò, giữ làm lịch sử — KHÔNG phải nguồn sự thật | Chỉ thêm |

`plans/` (ở gốc repo) bị `.gitignore` — là **nháp cục bộ** (kế hoạch đang làm, báo cáo phiên). Thứ gì cần bền
hoặc cần Claude Design đọc được qua GitHub thì đưa vào `docs/`.

## Quy ước đặt tên
File mới dùng **kebab-case** (`admin-ux-conventions.md`). Không đổi tên hàng loạt file cũ (tránh gãy liên kết).

## Mẫu README cho một handoff thiết kế (`design_handoff_<slug>/README.md`)
1. Tổng quan — màn gì, cho ai, mục tiêu
2. File — danh sách `.dc.html` + file dùng chung
3. Mức hoàn thiện (hi-fi / lo-fi) + trạng thái dữ liệu mẫu
4. Màn & trạng thái — trống · đang tải · lỗi · không có quyền · khoá theo gói · thành công
5. Tương tác — hành vi từng nút, phím tắt, xác nhận
6. Ánh xạ dữ liệu — bảng/cột/registry thật, có `file:dòng`
7. Quyền & gói — ai thấy gì (quyền, tính năng gói)
8. Token — màu/chữ/bo/bóng đã dùng (chỉ token AdminKit)
9. Icon — tên Remix từng chỗ (build bằng inline-SVG)
10. Chuỗi cần dịch
11. Kết quả 12 tiêu chí dễ dùng (`design-briefs/saas-starter-design-first/README.md`)
12. Việc cho backend — tính năng thiết kế có mà repo chưa có (dữ liệu cần lưu · luật); backend làm theo (CLAUDE.md §8)

## Prompt tự-đứng gửi Claude Design (UI chưa có handoff — CLAUDE.md §8)
Claude Design đọc repo qua GitHub (nhánh `main`) nhưng không chạy code; prompt vẫn phải đứng một mình và gồm đủ:
1. Bối cảnh: BSWebSaaS — SaaS website builder đa tenant, đa ngôn ngữ, admin phong cách Velzon (AdminKit).
2. Màn hình/luồng cần thiết kế + mục tiêu của người dùng.
3. Đối tượng không rành công nghệ: trạng thái trống · đang tải · lỗi bằng lời thường · không ngõ cụt · mobile-first ·
   tương phản WCAG AA (CLAUDE.md §10.3 mục 6).
4. Mô hình dữ liệu thật của repo (bảng/cột/registry; không lộ id số).
5. Ràng buộc kỹ thuật: Livewire 4 + Blade + Tailwind 4, component `<x-bs-admin::*>`, icon Remix dạng inline-SVG,
   KHÔNG Bootstrap/Flux; chỉ dùng token AdminKit (`admin-architecture-decision.md`).
6. Đầu ra: prototype tương tác `.dc.html` + README theo mẫu ở trên, lưu vào `design_handoff_<slug>/`.

Trong báo cáo: đánh dấu phần "⏸ chờ design" và dán nguyên văn prompt trong một khối code để owner chuyển tay.

## Nối Claude Code ↔ Claude Design (không để vênh)
Luật: **thiết kế dẫn, backend theo** (CLAUDE.md §8). Mỗi bên chỉ ghi phần của mình, nên không bao giờ hai bên cùng sửa một chỗ.

| Chiều | Kênh | Ai ghi |
|---|---|---|
| Thiết kế → code | Canvas thiết kế của owner (link trong skill `bs-design-canvas`) và bản sao `plans/design-canvas/admin/project/` | Owner và Claude Code sửa trên canvas; Claude Code đọc khi port |
| Thiết kế → code | README `design_handoff_<slug>/` — bảng "Việc cho backend" của từng màn | Claude Code |
| Code → thiết kế | `main` trên GitHub: prompt `design-briefs/`, README handoff, mã lỗi, bảng/cột | Claude Code (owner merge) |
| Trạng thái | `saas-starter-screen-map.md` — mục "Nguồn thiết kế" | Claude Code |

Vòng nhận thiết kế (Claude Code làm, mở đầu mỗi `/bs:next` và khi owner gửi link):
1. Mở bảng của màn trên canvas trước mọi audit/prompt/build. Thiết kế đã có thì KHÔNG đặt vẽ lại và KHÔNG tự vẽ giao diện.
2. Đọc tệp của màn trên canvas bằng Artifact `read` (đường dẫn `project/<NN-…>.dc.html`) và so sha256 với bản sao trong `plans/design-canvas/admin/project/`. Khác nhau thì port theo bản trên canvas. Không lấy từ `design-source/`.
3. Cập nhật bảng "Việc cho backend" của màn; phần đổi cấu trúc dữ liệu → đặc tả COUNCIL (bàn cách làm, không bàn có làm hay không).
4. Làm backend → build giao diện 1:1 → đánh dấu ✅ trong README và sổ màn.
5. Thiết kế cần một điều backend không được phép (tách dữ liệu giữa website, bảo mật, pháp lý, danh sách rất lớn) → không tự cắt: ghi "Cần owner chốt" và hỏi owner.

Trước khi ghi lên canvas (mỗi lần đăng, từng tệp — luật đầy đủ: `.claude/rules/design-canvas.md`):
1. Lúc bắt đầu sửa, đọc tệp trên canvas bằng Artifact `read`, giữ nguyên bản đó làm **bản gốc** và ghi lại sha256. Bản sao `plans/design-canvas/admin/project/` khác canvas thì cập nhật bản sao trước.
2. Ngay trước khi đăng, đọc lại bản đang có trên canvas và so sha256 với **bản gốc** mình đã sửa (danh sách tệp của Artifact cho sẵn 32 ký tự đầu). Đọc trang chỉ để hết báo «chưa xem bản mới nhất» thì chưa phải là so.
3. Trùng thì đăng, chỉ gửi tệp đã đổi và gửi từ `plans/design-canvas/admin/project/` (cổng đăng không kiểm tệp gửi từ chỗ khác). Khác thì gộp thay đổi của mình vào bản vừa đọc, đo lại, rồi quay về bước 2.
4. Không bao giờ đăng nguyên tệp từ bản sao cũ (bản sao, `history/`, `pending-*`, bản xuất, bản của phiên khác), cũng không dùng `force` hay `overwrite_unread` để vượt qua thông báo xung đột.
5. Đăng xong, đọc lại, so sha256 với bản đã gửi rồi ghi bản đó vào `plans/design-canvas/admin/project/`.
