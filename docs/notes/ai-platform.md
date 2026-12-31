# Bộ AI — lớp điều phối tập trung (đặc tả; owner duyệt hướng 06/12 — P1/P2 vẫn COUNCIL từng migration)

> Trạng thái: **đề xuất** (06/12/2026, sửa lần 2 theo yêu cầu owner 14:24). Phần có schema là COUNCIL
> (CLAUDE.md §10.1); chưa code gì ngoài tính năng dịch đã có. Nối tiếp design §20 (ADR-08:
> provider-agnostic, `ai_credit_ledgers`, `ai_prompt_templates`, hàng đợi Horizon). Nguồn UI phía khách:
> canvas — `ai-quota.js`, board «Gói & mức dùng», «Trợ lý viết nội dung v2», «Gợi ý tiêu đề & mô tả»,
> «Tạo 1 ảnh AI». Màn console điều phối AI: board `c-dieu-phoi-ai` (mở từ Khung, menu «Điều phối AI», quyền `platform.ai.manage` / `platform.ai.view`).

## 0. Yêu cầu của owner (06/12)

1. **Khách chỉ mua gói và dùng.** Không thấy tên nhà cung cấp, model, khoá, cấu hình. Họ thấy đúng hai
   đơn vị của canvas: «từ AI» và «lượt tạo ảnh», cùng câu báo bằng lời thường.
2. **Mọi cấu hình do Bảo Sơn làm** trong console nền tảng: thêm/bỏ nhà cung cấp, khoá API, model, việc nào
   dùng model nào, giá vốn, trần chi tiêu. Không phải sửa `.env` hay deploy để đổi.
3. **Nhà cung cấp khác nhau về năng lực**: có cái làm đủ (chữ + ảnh + tìm kiếm), có cái chỉ chữ hoặc chỉ ảnh.
   Hệ thống chọn **model phù hợp với từng việc**, chất lượng trước, chi phí sau.
4. **Vận hành được**: biết giá vốn và lãi theo gói, phát hiện sự cố, tự chuyển dự phòng, có trần chi tiêu.

## 1. Hiện trạng (as-built 06/12)

| Tính năng (canvas) | Backend |
|---|---|
| Dịch trang «Dịch sang N ngôn ngữ» | ✅ `EntryAiTranslation` + `AiWordQuota` (bảng `ai_word_usage`), Anthropic haiku qua `Shared\Contracts\TextTranslator`; model đọc từ cấu hình máy chủ, khoá theo mục «Khoá của một lần gọi» (§2.3) |
| «Gợi ý tiêu đề & mô tả» (thẻ Google của màn soạn) | ✅ `AiSeoRun` + `AiGateway::suggestSeo()`, Anthropic haiku qua `Shared\Contracts\SeoSuggester`; xem trước, bấm «Dùng gợi ý này» mới điền; giữ 45 từ, trừ đúng số từ của cặp nhận được |
| Gợi ý tiêu đề & mô tả Google · Tạo ảnh AI · Trợ lý viết v2 · Gói & mức dùng (2 sổ, mua thêm) | ❌ |
| Console nền tảng: quản lý nhà cung cấp / model / tuyến / giá vốn (board `c-dieu-phoi-ai`) | ❌ |

## 2. Mô hình — bốn lớp, khách chỉ chạm lớp 4

```
Lớp 1  NHÀ CUNG CẤP   ai_providers      (khoá mã hoá, chính sách dữ liệu, trần chi tiêu, sức khoẻ)
Lớp 2  MODEL          ai_models         (năng lực, hạng chất lượng, giá vốn có ngày hiệu lực)
Lớp 3  TUYẾN THEO VIỆC ai_task_routes   (việc → model chính + dự phòng, tham số, ghi đè theo gói)
Lớp 4  GÓI & SỔ       FeatureRegistry + ai_credit_ledgers/lots  (từ AI, lượt ảnh — thứ khách mua)
        └── mọi lần gọi ghi ai_usage_events (giá vốn thật, đơn vị đã trừ, kết quả)
```

### 2.1 Việc (task) — danh mục cố định trong code
`Shared\Ai\AiTask` (enum TitleCase), mỗi việc khai **năng lực cần** và **sổ trừ**:

| Việc | Năng lực cần | Sổ | Tính năng canvas |
|---|---|---|---|
| `Translate` | `text` | từ | Dịch trang |
| `SeoPair` | `text` | từ | Gợi ý tiêu đề & mô tả |
| `Label` · `Rewrite` · `EmailTemplate` | `text` | từ | Dịch nhãn, viết lại đoạn, mẫu email |
| `WritePost` | `text_long` (+ `web_search` cho bước nghiên cứu) | từ | Trợ lý viết v2 |
| `Research` | `web_search` | (gộp vào WritePost) | Đọc trang tìm kiếm + bài xếp trên |
| `ImageGenerate` | `image_gen` | ảnh | Tạo 1 ảnh AI |

Thêm việc mới = thêm một case + contract + test (cần code). Thêm **nhà cung cấp / model / đổi tuyến** = thao tác
trong console (không cần code), miễn là nhà cung cấp thuộc các driver `laravel/ai` hỗ trợ (Anthropic, OpenAI,
Gemini, xAI, Groq, OpenAI-compatible…). Khoá lưu trong DB **không** đi qua provider dựng lúc chạy của SDK (`AiManager::build()`): `AiManager` là singleton,
giữ lại mọi provider đã dựng. `Shared\Ai\AiProviderCall` tạo provider cho đúng một lần gọi rồi bỏ (§2.3).

### 2.2 Dữ liệu (COUNCIL — trình migration riêng trước khi code)

Bảng nền tảng (D6, không RLS, chỉ console đọc/ghi):
- `ai_providers`: `id`, `ulid`, `name`, `driver varchar CHECK`, `base_url null`, `org_ref varchar` (mã tổ chức đọc
  từ khoá đầu tiên; mọi khoá phải cùng tổ chức), `status CHECK
  (active|paused|retired)`, `no_training bool`, `dpa_signed_at timestamptz null`, `data_region varchar`,
  `daily_budget_micro_usd bigint`, `created_at/updated_at timestamptz`.
- `ai_provider_keys`: `provider_id` FK CASCADE, `label`, `scope varchar` (workspace/project), `purpose CHECK
  (interactive|batch|any)`, `key_encrypted text` (mã hoá bằng khoá cài đặt — **không xem lại được, chỉ thay**),
  `last4`, `status CHECK (active|off)`, `created_at/updated_at timestamptz`. Nhiều khoá để tách việc, xoay khoá không
  gián đoạn, theo dõi chi phí — **không** để nhân giới hạn tốc độ (giới hạn tính theo tổ chức).
- **Kênh** (owner 06/12 muốn nhiều nguồn chạy song song): một model có thể có nhiều kênh — `ai_model_channels`
  (`model_id`, `provider_id`, `model_ref` theo kênh) — ví dụ Claude qua Anthropic + AWS Bedrock + Google Vertex,
  OpenAI qua Azure. Mỗi kênh có giới hạn tốc độ riêng, hợp lệ; bộ điều phối chia đều phần việc cho các kênh còn chạy.
  Driver Bedrock/Vertex/Azure cần kiểm `laravel/ai` có hỗ trợ trước P1 (chưa kiểm). Hồ sơ chuyển dữ liệu ra nước ngoài
  phải ghi thêm mỗi kênh.
- **Tổ chức thứ hai của cùng nhà cung cấp**: chỉ thêm được thành nhà cung cấp riêng, kèm xác nhận «dùng hợp lệ theo
  điều khoản» ghi nhật ký kiểm toán. Căn cứ: điều khoản OpenAI cấm «circumvent any rate limits»; Usage Policy của
  Anthropic cấm «create multiple accounts to avoid detection» và «bypass … restrictions … established within our
  products» (không có câu riêng về giới hạn tốc độ — owner/luật sư đọc lại). Rủi ro: bị khoá mọi tổ chức liên quan.
- `ai_models`: `provider_id` FK, `model varchar`, `capabilities varchar[]` (CHECK trong danh mục),
  `quality_tier smallint`, `status CHECK`, `notes`.
- `ai_model_prices`: `model_id` FK, `input_micro_usd_per_mtok`, `output_micro_usd_per_mtok`,
  `image_micro_usd`, `search_micro_usd` (bigint), `effective_from timestamptz` — giá theo ngày, không sửa đè.
- `ai_task_routes`: `task varchar CHECK`, `plan_id null` (ghi đè cho một gói; null = mặc định), `position
  smallint` (1 = chính, 2.. = dự phòng), `model_id` FK, `params jsonb` (max token, chất lượng/kích thước ảnh,
  nhiệt độ — chỉ tham số gửi đi, không lọc trong SQL), `share_pct smallint null` (chia lưu lượng để thử A/B).
- `ai_eval_runs`: kết quả bộ đối chiếu (task, model, điểm, giá vốn, độ trễ, người duyệt).

Bảng website (`site_id` + RLS FORCE, fail-closed):
- `ai_usage_events` (chỉ thêm): `site_id`, `task`, `model_id`, `status CHECK (ok|failed|refused|fallback)`,
  `input_tokens`, `output_tokens`, `images`, `search_calls`, `cost_micro_usd bigint`, `book CHECK
  (words|images)`, `units_charged int`, `user_id` SET NULL, `created_at timestamptz`. Index `(site_id,
  created_at)` + BRIN `created_at`; ứng viên chia bảng theo thời gian khi chạm ngưỡng ADR-18.
  Console đọc lần gọi của mọi website chỉ qua bốn hàm `ai_usage_log_page / _costs / _counts / _waits`
  (migration `2173_01_01_000000`: chủ `ai_owner`, tối đa 31 ngày và 1.000 dòng mỗi lần; giá vốn ở hàm riêng), do
  `AiCallLog` hỏi quyền trước mỗi lần gọi; index `(created_at, id)` ở `2173_01_01_000100` (tăng dần vì nhật ký chỉ ghi thêm; danh sách đọc ngược).
  Bảng còn giữ **lần gọi của chính nền tảng** (dịch tên gói, `2204_01_01_000000`): `site_id` và `tenant_id` cùng NULL,
  không gói, không sổ, 0 đơn vị (CHECK). Policy của website không bao giờ khớp dòng này nên không website nào đọc hay
  ghi được. Chỉ hàm `ai_usage_settle_platform` ghi (`AiUsageLedger::settlePlatform`); hàm từ chối (`AIPLT`) khi đang ở
  ngữ cảnh website. Giá vốn cộng vào dòng tháng không có khách của `ai_usage_monthly` và vào `ai_usage_daily`. Lỗi 5 lần
  trong một giờ thì tạm dừng như website; người vận hành gỡ bằng `ai:unpause --platform --reason="…"`.
- `ai_credit_ledgers` (site × tháng × sổ → `used`) + `ai_credit_lots` (mua thêm: `amount`, `remaining`,
  `expires_at`) thay `ai_word_usage` theo expand-contract.

Tổng hợp cho console (không đếm sống bảng lớn, ADR-18): `ai_usage_daily` (ngày × nhà cung cấp × model × việc
× gói → số lần, giá vốn, đơn vị bán) cập nhật cùng giao dịch ghi event.

### 2.3 Bộ điều phối (`Shared\Ai\AiGateway`)
Mỗi lần gọi đi đúng một đường:
1. **Quyền & gói**: website có tính năng AI không (FeatureRegistry) → không thì nút ẩn/khoá như canvas.
2. **Giữ hạn mức** ở sổ của việc (atomic, D15) → hết thì báo lời thường, không gọi.
3. **Chọn tuyến**: tuyến của gói (nếu có) hoặc mặc định → lọc model `active`, nhà cung cấp `active`, đủ năng
   lực, **chưa chạm trần chi tiêu ngày**, **mạch không ngắt** (nhà cung cấp lỗi liên tiếp thì tạm bỏ qua vài
   phút) → thử lần lượt, lỗi tạm thời (quá tải, hết hạn mức phía nhà cung cấp, mạng) thì sang dự phòng; lỗi
   nội dung (từ chối, vượt độ dài) thì không thử tiếp. Cụ thể (board `c-dieu-phoi-ai`, thẻ «Chuyển dự phòng tự
   động»): thử lại 1 lần sau 1 giây trên cùng model với lỗi tạm thời → sang dự phòng kế tiếp khi vẫn lỗi / quá
   thời gian chờ của việc (đặt theo việc) / quá tải / chạm trần ngày / nhà cung cấp tạm dừng → ngắt mạch 5 lỗi
   trong 1 phút thì bỏ qua 2 phút. Mỗi việc phải có model của **ít nhất hai nhà cung cấp** (console chặn lưu nếu
   thiếu). Dự phòng chỉ dùng model có điểm đối chiếu ≥ ngưỡng (mặc định 85). Hết đường mới báo khách, không trừ.
   **Bảo vệ lãi**: cộng giá vốn tháng của cả thuê bao; chạm `trần = phần thu cho AI × (1 − lãi tối thiểu) −
   giá vốn dùng hết hạn mức bằng model tiết kiệm` thì mọi việc của thuê bao chạy model tiết kiệm (rẻ nhất đạt
   ngưỡng). Gói Miễn phí luôn chạy model tiết kiệm.
4. **Chốt**: ghi `ai_usage_events` (giá vốn từ `ai_model_prices` hiệu lực lúc gọi), trừ thật số đã dùng, hoàn
   phần dư — tất cả trong một savepoint như dịch đang làm.
5. Việc dài/hàng loạt (dịch cả website, ảnh nhiều phương án, viết bài có nghiên cứu) → hàng đợi Horizon; ưu
   tiên Batch API khi khách không chờ.
6. **Song song & tốc độ** (board, thẻ «Tốc độ & chạy song song»): một lần bấm chia thành phần (mỗi ngôn ngữ / khối
   dài / phương án ảnh) chạy cùng lúc, tối đa `parts` phần; mỗi website tối đa `site` lượt cùng lúc (thay
   `AI_TRANSLATE_CONCURRENT` mặc định 1 hiện nay); giữ mỗi nhà cung cấp dưới `head`% giới hạn đọc từ header trả về,
   phần dư sang nhà cung cấp kế trong tuyến thay vì chờ; hai hàng Horizon `ai-interactive` (trước) và `ai-batch`
   (khoá purpose=batch, Batch API); phần xong đẩy về trình sửa ngay (tiến độ «2/4 ngôn ngữ», board 07). Giữ/trừ hạn
   mức **theo phần** (giữ cả lần, chốt từng phần xong, hoàn phần chưa chạy) — khách hủy giữa chừng giữ bản đã xong và chỉ
   trừ phần đó; hiện `EntryAiTranslation` giữ/hoàn theo cả lần nên cần sửa ở P0. Gửi kép cho việc ngắn
   tắt mặc định, khi bật thì tính +5% giá vốn vào kiểm lãi.

**Khoá của một lần gọi** (`Shared\Contracts\AiKeySource`, bản của console: `Admin\Support\Ai\StoredAiKeys`), theo dòng
`ai_providers` có `driver` trùng tên nhà cung cấp trong `bs-ai.<việc>.provider`:

| Trạng thái | Khoá dùng |
|---|---|
| Chưa có dòng nhà cung cấp | Cấu hình máy chủ (`config/ai.php`) |
| Tạm dừng hoặc đã bỏ | Không gọi, kể cả khi máy chủ có khoá |
| Đang chạy, chi phí trong ngày (UTC) đã chạm trần `daily_budget_micro_usd` | Như tạm dừng, tới hết ngày UTC; phần đang chạy dở được chạy xong. Trần trống: không giới hạn. Lượt gọi bằng khoá máy chủ chỉ được tính khi `driver` có đúng một dòng, dòng đó không có địa chỉ riêng và có đúng một kênh cho model của việc. Lượt gọi bằng khoá lưu mà không rõ kênh được tính theo khoá; xoá khoá thì phần đó không còn được tính |
| Đang chạy, chưa từng đưa khoá nào vào dùng | Cấu hình máy chủ |
| Đang chạy, có khoá lưu | Khoá đang bật, chưa thu hồi, chưa hết hạn; **cũ nhất** trong loại `any`/`interactive`, hết mới tới `batch` |
| Có khoá lưu nhưng không khoá nào dùng được | Không gọi, không quay về cấu hình máy chủ |
| Nhiều dòng cùng `driver` | Các dòng đang chạy và chưa chạm trần dùng chung khoá; cấu hình máy chủ chỉ dùng khi mọi dòng đều như vậy và chưa dòng nào có khoá lưu |
| Khoá không giải mã được | Báo lỗi hệ thống (không kèm khoá), việc hỏng như một lỗi tạm thời |

- Chọn khoá cũ nhất để thêm một khoá không đổi gì tới khi tắt khoá cũ. Khoá chờ lưu (vừa thêm, chưa bấm «Lưu») là `off`
  với `revoked_at = created_at`: database không trả bản mã của nó, và nó không được tính là khoá đã lưu.
- Khoá được đọc và giải mã cho từng lần gọi, gửi tới `base_url` của nhà cung cấp (trống: địa chỉ gốc của hãng), rồi bỏ.
- «AI có bật không» (`AiGateway::enabled()`) hỏi nhiều lần nên đọc trạng thái (không có khoá) trong cache tối đa 60 giây;
  ai ghi `ai_providers`/`ai_provider_keys` phải gọi `StoredAiKeys::changed()`, cache bị bỏ sau khi commit.

### 2.4 Chọn model: chất lượng trước, rồi chi phí
- Mỗi việc có **bộ đối chiếu** (`tests/Fixtures/ai-eval/<task>/`, mẫu thật An Vinh vi→en/ja/zh, cặp SEO,
  đoạn viết lại, mô tả ảnh sản phẩm). Lệnh `ai:eval` chạy trên máy chủ (issue `server-task`), lưu
  `ai_eval_runs`; console hiện bảng so: điểm chất lượng · giá vốn · độ trễ.
- Một model chỉ được làm **model chính** của một việc khi đạt ngưỡng chất lượng của việc đó và owner duyệt;
  trong các model đạt, chọn cái rẻ hơn. Model mới có thể chạy thử qua `share_pct` (ví dụ 10%) trước khi lên chính.
- Gói cao có thể dùng tuyến tốt hơn (ví dụ ảnh chất lượng cao, nhiều phương án) — ghi đè theo `plan_id`.

### 2.5 Viết bài (`WritePost`) — phần lõi và bản nháp chạy nền đã có, đang tắt, chưa có màn hình
- **Có trong code**: contract `Shared\Contracts\PostWriter` (bản Anthropic `Shared\Ai\AnthropicPostWriter`; tắt hoặc
  thiếu khoá thì là `NoPostWriter`), ba bước: `outline` (dàn ý 3–12 mục, mỗi mục 20–1.200 từ, tổng số từ lệch tối đa 10%), `section` (một
  mục, trả về khối có kiểu), `finish` (3 tiêu đề + 1 mô tả ngắn). Mỗi bước là một lần gọi, thêm tối đa một lần sửa.
  Mục tóm tắt và mục điểm chính (`PostExtra::sumsUp`) viết sau cùng, gửi kèm bản rút gọn của bài (`digest`); viết lại một
  mục thì gửi kèm đoạn đang có (`replaced`). Hai thứ này không làm chứng cho con số nào.
  Qua điều phối: `AiGateway::writeOutline` / `writeSection` / `finishPost`. **Chưa có** màn hình, đường dẫn.
- **Bản nháp chạy nền** (`Admin\Support\Ai\AiPostDrafts`, bảng `ai_post_drafts`): mỗi người, mỗi bài, mỗi ngôn ngữ một
  bản; không ghi gì vào bài. Mỗi bước là một job `Admin\Jobs\WritePostStep` trên kết nối `redis-ai`, hàng đợi `ai`,
  supervisor `supervisor-ai` (`retry_after` 360 > thời gian chạy tối đa 300 > khoá slot 265 giây). Lúc gọi AI không mở
  giao dịch cơ sở dữ liệu nào. Chữ và số từ trừ được ghi trong cùng một giao dịch.
  - `run` tăng mỗi lần bắt đầu, dừng, viết tiếp, sửa dàn ý; job của lần cũ không ghi, không trừ. Riêng «dừng»: mục đang
    viết dở vẫn được giữ và trừ, trừ khi khách làm việc khác với bản đó trước khi nó về.
  - Chưa tới lượt thì xếp lại sau khoảng 10 giây, tối đa 30 phút. Bước chết giữa chừng hiện là lỗi, viết tiếp từ mục đầu
    tiên chưa có. Bảy ngày không đổi thì `ai:purge-drafts` xoá.
  - Hai người cùng website thay phiên nhau từng bước. Hàng đợi dài (quá khoảng 34 phút chưa tới lượt) làm bản đang chờ
    hiện là lỗi: trước khi mở bán rộng, theo dõi thời gian chờ của `redis-ai:ai` (Horizon báo từ 900 giây) và tăng số
    worker cùng lúc với số slot toàn nền tảng (`AI_WRITE_POST_PLATFORM`).
  - **Giá**: dàn ý 120 từ AI; mỗi mục bằng số từ viết ra × 6, không quá số đã giữ; tiêu đề và mô tả không tính. Muốn bắt
    đầu viết phải còn đủ từ cho mọi mục chưa viết (`AiPostDrafts::estimate`).
  - **Ai dùng được**: gói có `ai.write_post` (mặc định tắt), người sửa được bài đó; không dùng cho trang và mục Văn bản.
- **Bật**: cần cả khoá của nhà cung cấp và `AI_WRITE_POST_ENABLED=true` (`config/bs-ai.php`, `write_post`; giới hạn độ dài
  từng ô nằm ở `limits`, vượt thì từ chối kèm tên ô và con số, không tự cắt).
- **Kiểm câu trả lời** (`Shared\Ai\Content\PostAnswerReader`): sai khuôn, có HTML / Markdown, địa chỉ web khách không
  đưa, sai ngôn ngữ, nhắc tên dịch vụ AI (trừ khi khách viết về nó), nguồn không phải của khách → sửa một lần rồi báo lỗi, không đưa ra.
- **Con số chỉ được đánh dấu, không bao giờ gọi sửa** (`PostFigures`): con số, giá, năm, số điện thoại không có trong dữ liệu
  của khách, và **mọi** chứng nhận, tiêu chuẩn (dù khách có nhắc hay không), được trả kèm đúng cụm từ ở `toRead` để người
  đọc xem lại. Dấu này không gọi AI thêm lần nào, không nói với AI, không dùng để chọn giữa hai câu trả lời. Không có dấu
  chỉ khi dữ liệu của khách có đúng giá trị **và** đúng đơn vị theo một cách đọc chắc chắn («1,5 triệu» = «1.500.000 đồng»,
  «8h30» = «8 giờ 30 phút»); còn phân vân thì đánh dấu, nên có lúc dấu nằm ở con số đúng của khách. Phần kiểm này chỉ giúp
  người đọc, không biết hết mọi cách viết; những gì chưa đọc được ghi ở đầu lớp `PostFigures`.
- **Khách sửa dàn ý**: gọi `PostOutline::edited(dàn ý AI trả về, dàn ý khách để lại)`; chỉ chữ khách tự viết (`own` của
  từng mục) làm chứng cho con số, chữ AI viết thì không. Câu khách sửa được giữ nguyên, trừ con số và số đếm AI đã viết:
  chỗ đó thành «…», nên bài viết nhắc lại con số ấy thì có dấu.
- **Lưu để chạy tiếp**: `toStorage()` / `fromStorage()` của đề bài, dàn ý, mục đã viết và phần kết; sai khuôn thì ném
  `PostStorageException`. `payload()` là phần gửi cho AI, không dùng để lưu.
- **Mỗi bước một slot**: khoá của slot giữ tối đa 265 giây, từ giữ tối đa 385 giây (với `timeout` 90, `budget` 150), nên
  chạy trong hàng đợi có thời gian chờ dài hơn, không chạy trong một request.
- **Đo trước khi bật**: `php artisan ai:eval write_post` viết trọn bài cho 10 đề bài của công ty ví dụ
  (`tests/Fixtures/ai-eval/write_post`), in số từ, token, giá vốn, con số cần đọc lại và bước lỗi, mỗi bài một dòng
  ngay khi xong; chỉ cần khoá. Lệnh báo số bài và số lần gọi tối đa rồi hỏi trước khi chạy; chạy bằng script thì thêm
  `--force`.

### 2.6 Sửa đoạn văn và câu hỏi kiểm bài (`Shared\Contracts\TextEditor`)

Mặc định tắt, chưa có màn hình. Hai việc, hai công tắc riêng, cùng cần khoá của nhà cung cấp:

- **Sửa đoạn** (`AiGateway::editText`, việc `rewrite`, `AI_REWRITE_ENABLED=true`): một chỉ dẫn trong danh sách đóng
  `EditInstruction` cho một số đoạn có đánh số. Đoạn không được hỏi thì bỏ; thẻ HTML phải đúng như đoạn gốc, không thêm
  liên kết hay ảnh; không được làm mất con số, chứng nhận, ô trống cần điền (`{{ten}}`) của đoạn gốc, trừ hai chỉ dẫn
  `answer_reader` và `call_to_action`: chỗ mất được trả kèm ở `lost`; con số mới ở `toRead`.
  Thứ, ngày trong tháng, tháng, quý và số thứ tự viết bằng chữ («thứ ba», «mùng chín», «tháng năm», «quý hai», «Monday», «September») thêm vào hay mất đi đều được nhận và luôn được báo ở `toRead` hoặc `lost` để người dùng đọc lại (so theo số lần có mặt: hai ngày đổi chỗ cho nhau thì không báo); chỉ khi một ngày tháng không thể hiểu khác bị đổi («ngày 5 tháng chín», «tháng năm năm 2026», «thứ hai, ngày 5/10», «quý II», «tháng giêng», «tháng chạp») thì câu trả lời mới bị từ chối. Số từ tính trên cả câu trả
  lời, gồm cả lần hỏi lại. Đoạn sai được hỏi lại một lần, vẫn sai thì để nguyên (`left`), các đoạn khác không bị ảnh hưởng.
- **Câu hỏi kiểm bài** (`AiGateway::checkText`, việc `check`, `AI_CHECK_ENABLED=true`): câu hỏi nào chưa được trả lời,
  đoạn nào lạc, lời kêu gọi có thật không. Câu trả lời chỉ gồm mã đóng và số thứ tự. Miễn phí với khách; giá vốn vẫn ghi
  sổ, dưới tên `rewrite` vì sổ không có tên `check` (`AiTask::recordedAs`).
- **Học văn phong của website** (`AiGateway::learnVoice`, việc `learn_voice`, `AI_LEARN_VOICE_ENABLED=true`): đọc phần đầu của
  tối đa 5 bài đã đăng, chỉ trả về mã trong danh sách đóng `VoiceManner`. Miễn phí với khách, mỗi website 5 lần một ngày
  (`AiVoiceRuns`); giá vốn vẫn ghi sổ, dưới tên `write_post`. Kết quả nằm ở dòng cài đặt `ai`/`voice` (`AiSiteVoice`).
- **Giá**: số từ trả về được dùng (đếm như sổ từ AI: `Shared\Ai\AiWords`) × 6 (`words_per_word`), không quá số đã giữ trước khi gọi. Giữ nguyên, bị từ chối, lỗi:
  0 từ. Nơi gọi làm gì trong một giao dịch: xem đầu lớp `AiGateway`.
- **Mỗi việc một slot riêng**: 1 mỗi website, 1 toàn nền tảng.
- **Đo trước khi bật**: `php artisan ai:eval rewrite` (10 bài của công ty ví dụ, `tests/Fixtures/ai-eval/rewrite`), in
  token, giá vốn, số từ khách trả và số đoạn bị từ chối theo từng chỉ dẫn; hỏi trước khi chạy như `write_post`.

### 2.7 Lượt sửa và kiểm chạy nền (`Admin\Support\Ai\AiTextRuns`, bảng `ai_text_runs`)

Mặc định tắt cùng hai công tắc của 2.6, chưa có màn hình. Mỗi người, mỗi nội dung (bài, trang hoặc bản nháp của khung
viết), mỗi ngôn ngữ, mỗi loại (`edit`, `check`) giữ lượt mới nhất; bảy ngày không đổi thì `ai:purge-drafts` xoá.

- Một lượt gồm nhiều việc (`AiTextJob`), mỗi việc cắt thành phần vừa một lần gọi (`AiTextPlan`), mỗi phần là một job
  `EditTextStep` trên hàng đợi `ai`. Một phần hỏng thì chỉ phần đó hỏng, các phần khác vẫn chạy.
- **Giá**: báo trước số tối đa; trừ khi chữ mới được lưu, đúng số từ của các đoạn lưu được × 6, trong cùng giao dịch.
  Chữ mới đã đọc được từ lúc đó, nên trả lại chữ cũ **không hoàn từ**; giữ, trả lại, đưa vào biểu mẫu không trừ thêm.
- Đoạn biểu mẫu sẽ từ chối, hoặc người đọc thấy y như cũ, thì không lưu, không trừ. Quyền, gói, Thùng rác được hỏi lại
  ngay trước lúc lưu: không còn được sửa thì không lưu, không trừ. Lúc đưa vào biểu mẫu, đoạn đã bị sửa sau đó được để nguyên và nêu tên.
- Câu hỏi kiểm bài miễn phí, tối đa 4 lần mỗi nội dung mỗi ngày; một việc sửa đi hết
  nội dung mà không ra gì tối đa 3 lần mỗi ngày (đếm từng phần, theo từng việc). Mỗi website còn có trần
  chung mỗi ngày cho lượt gọi AI không trừ từ: 100 câu hỏi và, đếm riêng, 100 phần sửa không ra gì (`site_repeats`).
- Đoạn dài quá một lần gọi được nêu tên (`too_long`), không bỏ qua lặng lẽ.
- Bản nháp của khung viết được làm lại từ đầu là nội dung khác: lượt sửa cũ trả lời `changed`. Bản nháp sống ít nhất
  bằng lượt sửa của nó.
- **Luân phiên**: phần không có slot để lại dấu ngắn hạn trong cache (`Shared\Ai\AiTurns`); khi có người khác đợi, phần
  vừa gửi (kể cả phần đầu của một lượt mới) vào hàng đợi chậm 20 giây.
- `supervisor-ai` có ba tiến trình ở production cho bốn slot: hai viết bài, một sửa, một kiểm (kiểm có thể đợi).
- Hộp «Nâng cấp bài viết / trang» (`Livewire\Entries\AiTextUpgrade`, phần trong trình sửa `Concerns\UpgradesTextWithAi`, việc và giá
  `Support\Ai\AiTextOffer`): sửa chữ form đang giữ, trình duyệt chỉ gửi tên việc và trạng thái đã thấy; tắt `bs-ai.rewrite` thì không có hộp.
  Dừng giữa lúc một phần đang viết: lượt chạy giữ `step_started_at` của phần đó, nên trong `AiGateway::lockSeconds` hộp nói phần ấy còn về và còn trừ.

## 3. Giá vốn — ước tính để chọn hướng (tra 06/12; đo thật sau P1)

| Việc | Model hợp lý | Giá vốn ước tính |
|---|---|---|
| Chữ ngắn (dịch, SEO, nhãn) | Claude Haiku 4.5 ($1/$5 per MTok); Haiku 5.5 ($0.10/$0.50) nếu đạt đối chiếu | 60.000 từ/tháng ≈ 0,6 USD (4.5) · ≈ 0,06 USD (5.5) |
| Viết bài dài | Claude Sonnet ($2/$10 với 5.5) | ≈ 0,1 USD/bài + tìm kiếm |
| Tìm kiếm | Gemini grounding (5.000 lượt/tháng miễn phí, rồi $14/1.000) hoặc OpenAI web search ($10/1.000) | ≈ 1–1,4 cent/lượt |
| Ảnh | GPT Image 2 medium (~$0.05) · Nano Banana 2 1K (~$0.067) | Gói Cơ bản 20 lượt ≈ 1–1,3 USD |

Gói Cơ bản (490.000đ) dùng hết ước ~2 USD giá vốn AI, phần lớn ở ảnh ⇒ đủ biên để dùng model chất lượng cho
chữ; tối ưu chi phí tập trung ở ảnh và tìm kiếm.

**Quy tắc lãi (owner 06/12): lãi ≥ 30% ở mọi gói và mọi gói mua thêm, không gói nào lỗ.** Console kiểm
«bảo đảm» theo trường hợp tệ nhất: khách dồn hết từ AI vào việc tốn nhất (Viết bài + nghiên cứu ≈ 16 lần giá
mỗi từ của Dịch trang), mọi lần gọi rơi vào model đắt nhất trong tuyến kể cả dự phòng, giá đã hẹn tăng tính giá
mới. Với hạn mức hiện tại trong `ai-quota.js`, phần thu cho AI 20% và lãi tối thiểu 30%: **cả ba gói trả tiền đều
chưa bảo đảm**, và gói mua thêm 500 lượt ảnh chỉ đạt 29% nếu ảnh chất lượng Cao.
**Tự cân hạn mức gói (owner 06/12: «tự động tính toán để các gói luôn lãi > 30%, không bao giờ lỗ»):**
- Lãi tính trên **cả gói**: giá gói − chi phí ngoài AI (hạ tầng, hỗ trợ… — Quản trị nền tảng nhập mỗi gói; chưa có số
  thật nên tạm tính **thận trọng 20% giá gói**: 10k / 98k / 198k / 538k đồng) − giá vốn AI ≥ sàn (mặc định 30%). Bỏ giả định «x% giá gói cho AI».
- «Tự cân» (console, báo cáo Lãi theo gói) chọn hệ số Viết bài nhỏ nhất và hạn mức lớn nhất (không quá hạn mức gốc
  60k/20 · 200k/120 · 600k/320) sao cho khách **dùng hết hạn mức bằng model tốt nhất trong tuyến** vẫn lãi ≥ sàn
  — không phải hạ chất lượng. Thiếu thì co lượt ảnh trước (không dưới 40%), rồi mới co từ AI; giá gói quá thấp thì báo
  tăng giá. «Tự áp dụng» chạy lại khi giá model, tuyến, tỷ giá hoặc chi phí đổi; hạn mức mới hiệu lực từ kỳ gia hạn
  kế tiếp, kỳ đang chạy có trần bảo vệ. Tính cả phần miễn phí có trần (tạo lại ảnh ≤ 20%, chấm lại ≤ 3 lần/bài,
  gợi ý từ khoá ≤ 10 lượt/bài; thân bài viết lại đủ giá).
- Thuế (owner 06/12 23:30: «tính như hosting, 10%»): giá bán **đã gồm 10% VAT**, lãi tính trên doanh thu sau VAT (ô «VAT
  đã gồm trong giá bán», mặc định 10; nhập 0 nếu sau này niêm yết giá chưa gồm VAT)
  và giá vốn AI cộng **phụ phí 10%** (thuế GTGT nhà cung cấp nước ngoài mà doanh nghiệp khấu trừ/nộp thay, phí thẻ, chênh tỷ
  giá; đầu ra không chịu thuế nên thuế đầu vào không được khấu trừ).
- Kết quả (chi phí tạm 20%, VAT 10% trong giá, phụ phí AI 10%): Viết bài ×6 · Cơ bản 60k/20 (lãi thấp nhất 60%, dự kiến
  70%) · Chuyên nghiệp 200k/120 (34% / 60%) · Doanh nghiệp 450k/125 (30% / 54%, ảnh chất lượng Cao). Gói mua thêm 60–91%;
  hai gói ảnh lớn nâng lên giá sàn: Ảnh L hằng tháng 1.890.000 → 1.919.000 đ, 500 lượt ảnh mua một lần 3.900.000 →
  4.269.000 đ. Nếu niêm yết giá chưa gồm VAT: tự cân ra ×5, Doanh nghiệp 595k/125, giữ giá gói ảnh cũ. Số thật phụ thuộc chi phí ngoài AI và điểm đối
  chiếu thật — chạy lại khi có.

**Bảng giá gói mua thêm (06/12, nguồn duy nhất `ai-quota.js` → `BSAI.ADDONS` / `BSAI.TOPUPS`):** giá vốn tệ nhất
~1,06 đ/từ AI và ~2.115 đ/lượt ảnh Thường (gồm tạo lại miễn phí; chưa cộng phụ phí 10%). **Giá vốn chỉ cho giá sàn** = giá vốn ÷ (1 − lãi tối thiểu);
giá bán = max(giá sàn, giá đang bán) — không hạ giá chỉ vì giá vốn thấp. Thang đơn giá: trong gói < hằng tháng < mua một lần.

| Loại | Gói | Giá | Đơn giá | Lãi thấp nhất |
|---|---|---|---|---|
| Hằng tháng | Nội dung S / M / L — 30k / 100k / 300k từ | 149k / 449k / 1.290k đ/tháng | 4.967 / 4.490 / 4.300 đ/1.000 từ | 87 / 86 / 85% |
| Hằng tháng | Ảnh S / M / L — 30 / 100 / 300 lượt | 209k / 669k / 1.919k đ/tháng | 6.967 / 6.690 / 6.397 đ/lượt | 63 / 62 / 60% |
| Một lần (12 tháng) | 20k / 60k / 200k từ (giữ giá cũ) | 149k / 390k / 1.190k đ | 7.450 / 6.500 / 5.950 | 91 / 90 / 89% |
| Một lần (12 tháng) | 50 / 150 / 500 lượt ảnh | 490k / 1.290k / 4.269k đ | 9.800 / 8.600 / 8.538 | 74 / 70 / 70% |

Đăng ký hằng tháng không dồn sang tháng sau; thứ tự trừ: hạn mức gói → đăng ký → mua một lần (lô sắp hết hạn trước).
Console kiểm mỗi gói theo mục tiêu riêng (một lần ≥ 70%, hằng tháng ≥ 60%; dưới sàn 30% = lỗi), hiện giá sàn; «Tự áp
dụng» chỉ NÂNG giá lên giá sàn khi giá vốn tăng (cho lần mua mới), không bao giờ hạ. Nâng giá mạnh (ví dụ model ảnh
tăng giá) nên cân nhắc đổi model ảnh trong tuyến trước khi để tự nâng giá.
Giá đã gồm 10% VAT; lãi trong bảng tính trên doanh thu sau VAT và giá vốn đã cộng phụ phí 10%. Cần đối chiếu giá thị trường trước khi bán (chưa làm).

**Rủi ro đã thấy khi dựng console (suy luận từ hạn mức thật trong `ai-quota.js` + giá tra 06/12; tỉ lệ 20% giá gói
cho AI là giả định):** gói Doanh nghiệp (2.690.000đ, 320 lượt ảnh) nếu để ảnh chất lượng Cao bằng GPT Image 2 high
(~$0.21/ảnh) thì một website dùng hết ≈ 70 USD/tháng, gấp ~3 lần phần thu cho AI (≈ 538.000đ). Chuyên nghiệp ở
chất lượng Thường suýt hoà (≈ 184.000đ so với 198.000đ). ⇒ Trước khi bán: chốt tỉ lệ thu cho AI, chất lượng ảnh theo
gói và hạn mức ảnh của hai gói này. Console có cột «Một website dùng hết hạn mức» và cảnh báo «gói lỗ» để soát.

## 4. Vận hành (SaaS Admin)

| Việc | Cách làm |
|---|---|
| Phân quyền console | Chỉ **Quản trị nền tảng** thêm/sửa nhà cung cấp, khoá, tuyến; **Nhân viên thanh toán** xem giá vốn, lãi theo gói, chỉnh số hạn mức gói; **Nhân viên hỗ trợ** xem nhật ký dùng AI của một website (không thấy khoá). Mọi thay đổi ghi nhật ký kiểm toán |
| Khoá API | Mã hoá khi lưu, không hiện lại, chỉ thay; nút «Kiểm tra kết nối»; nhắc trước ngày hết hạn khoá; thu hồi = tắt nhà cung cấp, tuyến tự chuyển dự phòng |
| Sức khoẻ | Tỷ lệ lỗi, độ trễ theo nhà cung cấp/model; ngắt mạch tự động; báo (chuông + mail) khi một việc không còn tuyến nào chạy được |
| Chi phí | Trần ngày theo nhà cung cấp: báo ở 80%, chạm trần thì ngừng dùng nhà cung cấp đó tới hết ngày UTC (mục 2.3); chưa có trần tổng, chưa giữ riêng việc rẻ; báo cáo tháng: giá vốn · doanh thu gói · lãi theo gói và theo website |
| Hạn mức khách | Số theo gói trong màn Gói (FeatureRegistry), ghi đè theo website khi cần (đã có đường ghi `site:feature`); mua thêm = lô có hạn dùng |
| Bảo trì | Bảng giá model cập nhật bằng dòng mới có ngày hiệu lực; đổi model chính luôn qua đối chiếu |
| Cách tính lãi | Phần % giá gói tính cho AI và tỷ giá USD→đồng sửa ngay trong console (Quản trị nền tảng); giá gói + hạn mức đọc từ bảng gói dùng chung, không nhập lại. Lưu ở đâu (khoá cấu hình nền tảng hay bảng có ngày hiệu lực) quyết cùng P1 — COUNCIL |

## 5. Pháp lý (cần luật sư xác nhận trước khi bán)
- Gửi nội dung của khách cho nhà cung cấp AI ở nước ngoài là **chuyển dữ liệu ra nước ngoài** nếu nội dung có
  dữ liệu cá nhân. Luật Bảo vệ dữ liệu cá nhân số 91/2025/QH15 (hiệu lực 01/01/2026) và Nghị định
  356/2025/NĐ-CP quy định hồ sơ đánh giá tác động chuyển dữ liệu xuyên biên giới; mức phạt có thể tới 5% doanh
  thu. **Chưa đối chiếu điều khoản cụ thể** — cần đọc Điều 20 của Luật và các điều tương ứng của Nghị định.
- Vì vậy: chỉ dùng nhà cung cấp có `no_training` + điều khoản xử lý dữ liệu; điều khoản dịch vụ của Bảo Sơn
  nêu việc dùng «đối tác AI» và danh sách đối tác ở trang chính sách (không viết cứng một tên trong giao diện);
  không gửi dữ liệu biểu mẫu khách liên hệ cho AI.

## 6. Phân kỳ

| Kỳ | Nội dung | Loại |
|---|---|---|
| P0 | `AiTask` + `AiGateway` bọc đường dịch hiện có (vẫn đọc `.env`) · dịch nhiều ngôn ngữ chạy song song theo phần, giữ/chốt/hoàn hạn mức **theo phần** (hủy giữ bản đã xong) · `ai:eval` + mẫu dịch An Vinh · câu quyền riêng tư không viết cứng tên nhà cung cấp | ACT |
| P1 | `ai_providers` / `ai_models` / `ai_model_prices` / `ai_task_routes` + `ai_usage_events` + `ai_usage_daily`; lệnh `ai:provider` / `ai:route` để Bảo Sơn cấu hình **trước khi có màn** console; trần chi tiêu, ngắt mạch | COUNCIL |
| P2 | `ai_credit_ledgers` + `ai_credit_lots` thay `ai_word_usage` — backend của «Gói & mức dùng» | COUNCIL |
| P3 | Console điều phối AI (port 1:1 board `c-dieu-phoi-ai`) · Gợi ý SEO → Ảnh AI → Trợ lý viết v2 (mỗi cái port 1:1 + đối chiếu riêng) | ACT trong phạm vi đã duyệt |

## 7. Phương án đã loại
- Cấu hình nhà cung cấp/model trong `.env`: mỗi lần đổi phải sửa máy chủ và khởi động lại — trái yêu cầu 2.
- Gateway/proxy của bên thứ ba: khoá và nội dung khách đi qua thêm một bên, khó giải trình pháp lý.
- Gắn cứng nhà cung cấp theo tính năng: không đổi được, không đo được giá vốn.
- Một «tín dụng AI» chung cho chữ và ảnh: canvas đã chốt hai sổ riêng.
- Khách tự gắn khoá AI (BYOK): trái yêu cầu 1; để sau nếu có khách lớn đòi.
- Chọn model rẻ nhất mặc định: trái thứ tự chất lượng → chi phí.

## 8. Tiêu chí nghiệm thu
- P0: test fake agent xanh; dịch một ngôn ngữ cho kết quả như cũ; dịch N ngôn ngữ chạy song song, phần lỗi không làm hỏng
  phần xong, hủy giữa chừng chỉ trừ phần đã xong, cache sập không trừ hai lần (test); `ai:eval translate` in báo cáo trên mẫu.
- P1: thêm nhà cung cấp/đổi tuyến bằng lệnh, không deploy; mọi lần gọi (kể cả lỗi/dự phòng) có đúng một dòng
  event; khoá không bao giờ ra log/màn/issue; nhà cung cấp tắt → tuyến tự chuyển dự phòng (test); vượt trần
  ngày → dừng đúng việc (test); RLS fail-closed có test.
- P2: không vượt hạn mức khi hai yêu cầu chạy đua (test concurrency); lô hết hạn không bị trừ.
- Khách: không màn nào phía website lộ tên nhà cung cấp/model (test chuỗi hiển thị).

## Quyết định của owner cho P1 (06/12/2026, issue #1260)

| # | Quyết định | Ghi chú |
|---|---|---|
| 1 | Hạn mức AI tính theo **gói đã mua (thuê bao)**, dùng chung cho 1 hoặc nhiều website của gói | Mỗi sự kiện dùng AI vẫn ghi `site_id` để xem website nào dùng bao nhiêu |
| 2 | `ai_usage_events` chia phân vùng theo tháng ngay từ đầu (ngoại lệ ADR-18) | Đây là cách **lưu nhật ký**, không phải hạn mức. Hạn mức tháng vẫn đặt lại đầu mỗi kỳ ở bảng đếm riêng. Chia từ đầu thì xoá tháng cũ (giữ 13 tháng) chỉ là bỏ một phân vùng; chia sau khi bảng đã to phải chép lại hàng trăm triệu dòng |
| 3 | Hoãn Vertex | Chưa có driver trong `laravel/ai` 1.5 |
| 4 | Một công thức lãi: giá gói − chi phí ngoài AI − giá vốn AI | Console hiện hai số: **lãi dự kiến** (khách dùng X% hạn mức bằng model chính — ô «Mức dùng dự kiến», mặc định 50%, Quản trị nền tảng sửa được, dùng để cân giá bán) và **lãi thấp nhất — bảo đảm** (dùng hết bằng model đắt nhất, phải ≥ 30%, dùng để chặn lỗ). Với chi phí tạm 20%: dự kiến 72% / 62% / 55%; bảo đảm 62% / 38% / 30% |
| 5 | Giá gói (`price_vnd`), chi phí ngoài AI và sàn lãi lưu ở bảng `ai_plan_economics`, có ngày hiệu lực | Đổi giá giữ được lịch sử. Khi có module Billing thì chuyển giá về `plans` |
| 6 | Bedrock để sẵn trong dữ liệu kênh, chưa cần tài khoản AWS | Bật khi lưu lượng chạm 50% giới hạn tier Anthropic, hoặc khi cần một kênh Claude dự phòng thứ hai |
| 7 | Trừ từ AI **sau khi bản dịch đã ghi** (PR #1261); phần đang chạy giữ chỗ ~~trong cache~~ → **trong sổ database** | Đã làm (migration `2108_01_01_000200`): mỗi phần đang chạy giữ chỗ bằng một dòng `ai_usage_holds` có hạn (`budget` + `timeout` + 145 giây), ghi và commit ngay trên kết nối riêng trước khi gọi AI; trừ qua `ai_usage_settle()` trong cùng savepoint với bản dịch; lỗi/hủy thì nhả. Cache chỉ còn khoá chỗ chạy và ngắt mạch. Worker chết giữa chừng: dòng giữ chỗ tự hết tính khi quá hạn. Hạn mức dùng chung theo thuê bao, tháng dương lịch giờ `Asia/Ho_Chi_Minh` |
| 8 | Nút ngôn ngữ đang dịch có trạng thái «đang dịch» theo board 07 | Làm thêm vào PR #1261 |
| 9 | Thuê bao = `tenants.plan_id`; kỳ hạn mức = tháng dương lịch giờ `Asia/Ho_Chi_Minh` | Đổi khi có bảng `subscriptions` / module Billing (expand-contract) |
| 10 | `ai_plan_economics` thêm `sale_vat_bp` (mặc định 1000 = 10%, owner: tính như hosting) và `ai_cost_surcharge_bp` (mặc định 1000 = 10%) | Trần chi tiêu tính trên doanh thu sau VAT và giá vốn đã cộng phụ phí |
| 11 | `ai.words_monthly` là hạn mức **của gói đã mua** (`scope: tenant`): chỉ gói đặt số, dùng chung cho mọi website của khách; **không** ghi đè theo từng website (owner 07/12/2026, PR #1266) | Dòng `site_features` cũ của khoá này không còn được đọc; muốn cho một khách thêm từ thì đổi gói (hoặc gói mua thêm ở P2) |

| 12 | Một phần dịch mà các đoạn AI trả về chứa **chưa tới 50%** số chữ đã giữ chỗ vẫn được ghi và chỉ trừ số chữ đã dịch, nhưng **tính là một lần lỗi** vào bộ đếm tạm dừng (`ai-translate-fail:{site}`, 5 lần/giờ; không lượt thành công nào xoá được) (phòng Design theo uỷ quyền owner, 07/12/2026, PR #1266) | Không thu tiền phần khách không nhận; lượt gọi gần như trống không còn «miễn phí» với bộ đếm. Đếm sau khi request commit (rollback đã tự tính một lần) |
| 13 | Hạn mức `ai.words_monthly` theo gói (owner 08/12/2026 08:03: «Xử lý theo khuyến nghị cho tôi»): Miễn phí 5.000 · **Cơ bản 60.000** · Chuyên nghiệp 200.000 · Doanh nghiệp 450.000 từ/tháng | Bốn gói này đã được đặt một lần khi phát hành; nay mỗi gói mang số từ AI của mình trong danh mục bán hàng (`billing_items.ai_words_monthly`), không còn lệnh riêng để đặt; chưa chuyển phần dịch sang Haiku 5.5 — sau khi lên prod chạy `ai:eval` so với model hiện tại rồi owner quyết |
| 14 | Mọi lượt gọi nhà cung cấp của một phần (lượt đầu, thử lại, tự sửa) đều được cộng token và ghi giá vốn (`ai_usage_events`, `ai_usage_daily`, giá niêm yết có hiệu lực lúc gọi: `ai_model_prices`, bảng không có thì `bs-ai.prices`) dù phần đó trừ chữ, lỗi hay bị bỏ qua. Số chữ trừ của khách **không** phụ thuộc số lượt gọi (lượt tự sửa không trừ thêm chữ) | Lượt tự sửa có trừ chữ của khách hay không: **chờ owner** (khuyến nghị: không trừ — đang làm theo khuyến nghị) |
| 15 | Ghi sổ không qua giữ chỗ mà vượt hạn mức: trừ đúng phần còn lại (không âm), gắn `over_limit`, vẫn ghi đủ token và giá vốn (rà soát Opus + Fable bản 16) | Trước đây hàm từ chối và không ghi gì, nên giá vốn tháng thiếu lượt đó |
