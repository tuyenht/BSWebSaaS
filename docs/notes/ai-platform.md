# Bộ AI — lớp quản lý chung (đặc tả, CHỜ OWNER DUYỆT)

> Trạng thái: **đề xuất** (06/12/2026). Phần có schema là COUNCIL (CLAUDE.md §10.1); chưa code gì
> ngoài tính năng dịch đã có. Nối tiếp design §20 (ADR-08: provider-agnostic, `ai_credit_ledgers`,
> `ai_prompt_templates`, hàng đợi Horizon). Nguồn UI: canvas — `ai-quota.js` (bảng gói, hai sổ),
> board «Gói & mức dùng», «Trợ lý viết nội dung v2», ô «Gợi ý tiêu đề & mô tả», «Tạo 1 ảnh AI».

## 1. Mục tiêu

Một chỗ để: thêm/đổi nhà cung cấp và model **không deploy lại tính năng**; biết **giá vốn thật** của
từng lần gọi; trừ hạn mức của khách **một cách thống nhất** (giữ trước → gọi → chốt/hoàn); đổi sang
model rẻ hơn **chỉ khi chất lượng đã được chứng minh**. Thứ tự ưu tiên: chất lượng → chi phí.

## 2. Hiện trạng (as-built 06/12)

| Tính năng (canvas) | Backend |
|---|---|
| Dịch trang «Dịch sang N ngôn ngữ» | ✅ `EntryAiTranslation` + `AiWordQuota` (sổ từ, bảng `ai_word_usage`), Anthropic haiku qua `Shared\Contracts\TextTranslator` |
| Gợi ý tiêu đề & mô tả Google | ❌ |
| Tạo ảnh AI (sổ ảnh, số phương án theo gói) | ❌ |
| Trợ lý viết nội dung v2 (đọc trang tìm kiếm + bài xếp trên) | ❌ |
| Gói & mức dùng (hai sổ, mua thêm có hạn dùng, nhật ký trừ, «đủ khoảng N…» theo mức dùng 30 ngày) | ❌ (chỉ có 1 sổ từ, 20.000/tháng) |

## 3. Giá vốn — ước tính để chọn hướng (đã tra 06/12; đo thật sau P1)

| Việc | Model hợp lý | Giá vốn ước tính | Ghi chú |
|---|---|---|---|
| Dịch / SEO / nhãn (chữ ngắn) | Claude Haiku 4.5 ($1/$5 per MTok) → Haiku 5.5 ($0.10/$0.50) nếu đạt eval | 60.000 từ/tháng ≈ 0,6 USD (4.5) · ≈ 0,06 USD (5.5) | Tiếng Việt ~1,6 token/từ; bản dịch dài hơn ~15% |
| Viết bài dài | Claude Sonnet ($2/$10 với 5.5) | ≈ 0,1 USD/bài + phí tìm kiếm | Chất lượng quyết định |
| Tìm kiếm cho trợ lý viết | Gemini grounding (5.000 lượt/tháng miễn phí, rồi $14/1.000) hoặc OpenAI web search ($10/1.000) | ≈ 1–1,4 cent/lượt | |
| Ảnh | GPT Image 2 medium (~$0.05) hoặc Nano Banana 2 1K (~$0.067) | Gói Cơ bản 20 lượt ≈ 1–1,3 USD | Khoản lớn nhất |

**Kết luận:** giá vốn AI một website dùng hết gói Cơ bản (490.000đ) ước ~2 USD, chủ yếu ở ảnh. Đủ biên
để dùng model chất lượng cho chữ; tối ưu chi phí tập trung ở **ảnh và tìm kiếm**, không ở model chữ.
Không đưa nội dung của khách qua nhà cung cấp không có cam kết không huấn luyện + điều khoản xử lý dữ
liệu rõ ràng (vì vậy DeepSeek: loại cho nội dung khách — rủi ro pháp lý, không phải giá).

## 4. Thiết kế

### 4.1 Gọi theo VIỆC, không theo nhà cung cấp
- `Shared\Ai\AiTask` (enum TitleCase): `Translate`, `SeoPair`, `Label`, `Rewrite`, `WritePost`, `Image`, `Research`.
- Mỗi năng lực một contract ở `Shared\Contracts` (đã có `TextTranslator`; thêm `TextWriter`,
  `ImageGenerator`, `WebResearcher` khi tính năng tương ứng được làm — không làm trước).
- `Shared\Ai\TaskRouter`: việc → danh sách `provider:model` theo thứ tự (chính + dự phòng), đọc từ
  `config/bs-ai.php` `routes` (đổi bằng `.env`, không deploy code). Dùng failover sẵn có của
  `laravel/ai`. Màn console để nhân viên chỉnh tuyến: **chờ thiết kế** → giai đoạn đầu chỉ config.

### 4.2 Đo mọi lần gọi (P1 — COUNCIL)
`ai_usage_events` — bảng website (`site_id` + RLS FORCE, fail-closed), chỉ thêm (append-only):
`id bigint identity` · `site_id` FK CASCADE · `task varchar CHECK` · `provider varchar` · `model varchar`
· `status varchar CHECK (ok|failed|refused)` · `input_tokens int` · `output_tokens int` · `images smallint`
· `search_calls smallint` · `cost_micro_usd bigint` (số nguyên, D5 tinh thần) · `book varchar CHECK
(words|images)` · `units_charged int` · `user_id` FK SET NULL · `created_at timestamptz`.
Index `(site_id, created_at)` + BRIN `created_at`. Ứng viên chia bảng RANGE theo thời gian (như
`audit_logs`) — chỉ khi chạm ngưỡng ADR-18. Nhật ký «Các lần trừ gần nhất» của canvas đọc từ đây.

`ai_model_prices` — bảng nền tảng (D6, không RLS): `provider, model, input_micro_usd_per_mtok,
output_micro_usd_per_mtok, image_micro_usd, search_micro_usd, effective_from timestamptz`. Giá vốn tính
lúc gọi theo bảng này; lệnh `ai:prices` nạp/sửa (chưa có màn).

### 4.3 Hai sổ hạn mức + phần mua thêm (P2 — COUNCIL, theo canvas)
- `ai_credit_ledgers` (tên đã có ở §20): site × tháng × sổ (`words|images`) → `used`. Thay
  `ai_word_usage` theo expand-contract: tạo bảng mới → chép → đổi code → bỏ bảng cũ ở bản sau.
- `ai_credit_lots`: phần mua thêm (`book, amount, remaining, expires_at`), trừ theo thứ tự hết hạn sớm
  trước; trừ hạn mức tháng trước, lô mua thêm sau (theo canvas «Gói tháng / Đã mua thêm»).
- Một đường trừ cho mọi việc: **giữ trước → gọi → chốt / hoàn** (như dịch đang làm), atomic, không
  đọc-rồi-ghi (D15). Số theo gói đọc `FeatureRegistry` (`ai.words_monthly`, thêm `ai.images_monthly`,
  `ai.image_variants`).

### 4.4 Chất lượng trước khi đổi model — bộ đối chiếu
- `tests/Fixtures/ai-eval/<task>/` : mẫu thật của An Vinh (vi→en/ja/zh, cặp SEO, đoạn viết lại).
- Lệnh `ai:eval {task} --models=a,b` chạy trên máy chủ (cần khoá → issue `server-task`), xuất báo cáo:
  giá vốn, độ trễ, chấm theo thang tiêu chí (một model mạnh chấm + owner đọc mẫu).
- Quy tắc: đổi tuyến mặc định chỉ khi model mới ≥ model cũ về chất lượng và owner duyệt; đổi dòng ghim
  model ở CLAUDE.md §1 là quyết định của owner.

### 4.5 Bảo vệ
- Trần chi tiêu ngày theo nhà cung cấp (`bs-ai.budget.daily_usd`) đọc từ `ai_usage_events`; vượt → việc
  đó tạm dừng, báo nhân viên nền tảng. Trần ở Console nhà cung cấp là lớp cuối.
- Công tắc tắt từng việc; giới hạn chạy đồng thời (đã có cho dịch) áp cho mọi việc.
- Việc hàng loạt (dịch cả website, ảnh nhiều phương án) → hàng đợi Horizon + Batch API (rẻ ~50%).
- Câu quyền riêng tư nêu **đúng nhà cung cấp của tuyến đang dùng**, không viết cứng «Anthropic».

## 5. Phân kỳ

| Kỳ | Nội dung | Loại |
|---|---|---|
| P0 | `AiTask` + `TaskRouter` đọc config (dịch chuyển sang, hành vi không đổi) · câu quyền riêng tư theo nhà cung cấp · `ai:eval` + mẫu An Vinh cho dịch | ACT (không schema) |
| P1 | `ai_usage_events` + `ai_model_prices` + ghi mọi lần gọi + trần chi tiêu ngày | COUNCIL |
| P2 | `ai_credit_ledgers` + `ai_credit_lots` (hai sổ, mua thêm) thay `ai_word_usage` — backend của «Gói & mức dùng» | COUNCIL |
| P3 | Tính năng theo board: Gợi ý SEO → Ảnh AI → Trợ lý viết v2 (mỗi cái port 1:1 + eval riêng) | ACT trong phạm vi đã duyệt |

## 6. Phương án đã loại
- Gói router bên thứ ba / proxy ngoài: thêm phụ thuộc, khoá và dữ liệu đi qua bên thứ ba.
- Gắn cứng nhà cung cấp theo tính năng: không đổi được, không đo được giá vốn.
- Quy đổi chung «tín dụng AI» cho chữ và ảnh: canvas đã chốt hai sổ riêng.
- Khách tự gắn khoá AI (BYOK): để sau, khi có khách yêu cầu.
- Chọn model rẻ nhất mặc định: trái thứ tự chất lượng → chi phí.

## 7. Tiêu chí nghiệm thu (mỗi kỳ)
- P0: đổi model dịch chỉ bằng `.env`; test fake agent xanh; `ai:eval translate` in báo cáo trên mẫu.
- P1: mọi lần gọi (kể cả lỗi/từ chối) có đúng 1 dòng; giá vốn khớp bảng giá; RLS fail-closed có test;
  Query Budget không đổi trên màn soạn.
- P2: không bao giờ vượt hạn mức khi hai yêu cầu chạy đua (test concurrency); lô hết hạn không bị trừ;
  số «đủ khoảng N…» tính từ mức dùng 30 ngày như canvas.
