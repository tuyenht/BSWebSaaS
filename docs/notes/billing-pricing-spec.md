# Giá, gói mua thêm, bảng giá công khai và cổng thanh toán — đề xuất backend (COUNCIL #1312)

> **Trạng thái: ĐỀ XUẤT, chờ owner duyệt.** Chưa có code, chưa có migration (CLAUDE.md §10.1). Hướng đã chốt: phương án C (#1312, owner 08/12 09:33). Mô hình gói: `docs/notes/product-direction.md` §4 (owner 08/12).
> Soạn 08/12/2026. Nguồn đã đọc: CLAUDE.md §2/§3/§3.1/§5/§10; design.md §15.2, §17 (D6), §22.1, §27; ai-platform.md; mã sổ hạn mức AI (#1263/#1266); issue #1312 và mọi comment; canvas bản `1796716836-dfdf` (các bảng `c-gia-va-ban-hang`, `c-bang-gia-cong-khai`, `30-goi-tinh-nang`, `c-dieu-phoi-ai`, `c-han-ngach-ai-va-mua-them`, tệp `ai-quota.js`).

## 0. Tóm tắt một trang (viết lại sau audit 09/12 — bản hiện hành)

> **Thứ tự hiệu lực:** §13 (audit 09/12) → §12 (bổ sung 08/12) → §1–§11 (đề xuất gốc). Chỗ nào khác nhau thì mục sau cùng thắng. §1–§11 giữ làm lý do và lịch sử; các mục đã bị thay có ghi «(đã thay)» ở tiêu đề. Giá cụ thể (số tiền) **không** ghi trong tài liệu này: nguồn duy nhất là `docs/notes/product-direction.md` §4.

- **Một danh mục bán hàng trong ứng dụng** (`billing_items`): nền website, tính năng, gói chọn sẵn, gói AI mua thêm và dịch vụ.
  - Giá có ngày hiệu lực, chỉ thêm (`billing_item_prices`).
  - **Giá niêm yết là số nguyên VND CHƯA gồm VAT** (owner 08/12 23:21). VAT tính khi thu và lưu riêng; thuế suất lưu theo từng mức giá, mặc định 10%.
  - Tên và lợi ích theo ngôn ngữ (`billing_item_translations`), trạng thái bản gốc / AI dịch / đã duyệt.
  - Gói = 1 nền + tính năng × số lượng (`billing_plan_items`); `plan_features` của gói được sinh ra từ đó. Gói tùy chỉnh và bậc giảm giá dùng chung bảng luật giảm giá có ngày hiệu lực (`billing_discount_rules`, §13.4).
- **Mỗi website một gói** (`sites.plan_id`; `subscriptions` + `subscription_items`). Trả năm tính 10 tháng (`yearly_months`, mặc định theo product-direction). Gói tùy chỉnh do máy chủ tính giá (`QuoteSiteComposition`, §12.8).
- **Gói Dùng thử** (§12.9, §12.12): tính năng cơ bản dùng thật có giới hạn, tính năng nâng cao chỉ xem; tên miền con, noindex, quảng cáo nền tảng từ ngày 16, 1 dùng thử / email đã xác minh (số điện thoại chỉ được ghi lại, chưa xác minh nên không chặn ai).
- **AI:** hạn mức cộng dồn ở tài khoản; gói AI mua một lần thành lô 12 tháng (`ai_credit_lots`), trừ trong hàm sổ (§3).
- **Thu tiền giai đoạn 1 = `SelfGateway`:** chuyển khoản / VietQR, nội dung là mã đơn; nhân viên xác nhận «đã nhận tiền» trong ứng dụng. Không đồng bộ gì với WHMCS. Mỗi lần thu được áp dụng đúng một lần.
- **Hóa đơn điện tử giai đoạn 1:** hàng đợi «yêu cầu xuất hóa đơn»; nhân viên xuất tay trên Bkav eHoadon rồi nhập số hóa đơn và mã tra cứu. Giai đoạn 2 nối API Bkav.
- **Giá sàn:** chi phí biên các tính năng + giá vốn AI × 1,5, so trên giá chưa VAT. Chặn ở Action.
- **Tăng giá cho khách đang dùng:** báo trước 15 ngày (cài đặt), áp từ kỳ gia hạn.
- **Ngoại lệ RLS** cho `subscriptions` và `billing_checkouts`: owner đã ký 08/12 16:11 (§12.7).
- **Trang `/bang-gia`:** SSR, cache, JSON-LD Offer với `valueAddedTaxIncluded=false`, canonical, hreflang, tắt thì 404.
- **Kế hoạch PR hiện hành:** §13.6. **Việc còn chờ owner:** §13.8.

---

## 1. Hội đồng (§10.2)

| Chuyên gia | Phương án | Đánh đổi chính |
|---|---|---|
| **DBA / Postgres** | Một danh mục chung `billing_items` + bảng giá theo ngày hiệu lực, chỉ thêm. Thuê bao và lần thu là bảng nền tảng (D6) có `tenant_id`/`site_id`, giống `ai_usage_monthly`. Đếm khách bằng bộ đếm, không `COUNT(*)`. | Bảng D6 có `site_id` mà không có RLS. Khách chỉ được đọc qua một đường đọc lọc theo khách hàng. |
| **Bảo mật** | Thuê bao và lần thu là bảng website (`site_id` + RLS FORCE). Console nền tảng và webhook đọc qua hàm SECURITY DEFINER. | Mọi danh sách, bộ đếm của console và cả webhook (chưa biết website khi nhận) cần hàm definer riêng. Thêm nhiều SQL đặc quyền, chậm làm. Thuê bao AI cấp tài khoản không có `site_id` để gắn RLS. |
| **Laravel** | Mỗi loại một bảng giá (`plan_prices`, `addon_prices`, `feature_prices`) và mỗi loại một model Eloquent đơn giản. | Lịch đổi giá, luật báo trước, lịch sử, hủy lịch và bản dịch bị chép ba lần. Ba đường ghi giá, ba bộ test. |
| **Thanh toán / kế toán** | Để WHMCS chạy thuê bao: sản phẩm, hóa đơn định kỳ và tính phần chênh nằm trong WHMCS; ứng dụng chỉ chép trạng thái về. | Giá nằm ở hai nơi, trái phương án C. Danh mục API WHMCS chỉ có `AddProduct`, không có `UpdateProduct` (developers.whmcs.com/api/api-index, đọc 08/12), nên lịch đổi giá không đẩy sang được. Bản tự chứa sau này phải làm lại hết. |

**Tranh luận và hội tụ:**
- DBA và Laravel tranh nhau về một bảng giá chung hay mỗi loại một bảng. Lịch đổi giá trên canvas giống nhau cho gói và gói mua thêm (cùng hộp «Đổi giá», `c-gia-va-ban-hang` G:530-570, dùng chung `d.isAddon`), nên một bảng chung thắng.
- Bảo mật lo dữ liệu tiền của khách lộ chéo. Điểm này được giải bằng ba lớp:
  - **Ghi:** bảng tiền chỉ ghi qua Action nền tảng, có quyền và Audit. Riêng hàm sổ AI có `ai_owner`.
  - **Đọc phía khách:** đi qua một lớp đọc duy nhất, lọc theo khách hàng của thành viên đang đăng nhập. Một arch test cấm truy vấn trực tiếp các bảng này từ module khác.
  - **Webhook:** không áp dụng nội dung gửi tới; luôn hỏi lại cổng.
  Tiền lệ cho bảng D6 có `site_id`: `sites`, `domains` (design.md:510) và sổ AI theo `tenant_id`.
- Chuyên gia thanh toán nhận rằng WHMCS vẫn có ích: giữ khách (client), hóa đơn, ghi nhận tiền chuyển khoản và đối soát, những thứ Bảo Sơn đang vận hành. Chỉ bỏ phần WHMCS giữ giá và chạy thuê bao.

**KHUYẾN NGHỊ (một):** danh mục chung + giá theo ngày hiệu lực chỉ thêm (DBA); thuê bao và lần thu ở D6 với một đường ghi và một đường đọc (DBA, cộng các chốt của Bảo mật); WHMCS là cổng hóa đơn và thu tiền sau hợp đồng `BillingGateway`; hóa đơn điện tử qua hợp đồng `EInvoiceIssuer` riêng.

**Phương án bị loại:**
1. Mỗi loại một bảng giá: chép ba lần logic lịch, báo trước và lịch sử.
2. Thuê bao và lần thu dưới RLS: console và webhook phải đọc chéo website, thuê bao AI cấp tài khoản không có `site_id`, cần nhiều hàm definer hơn mà không thêm bảo vệ đáng kể so với đường ghi duy nhất cộng kiểm lại với cổng.
3. WHMCS chạy thuê bao và giữ giá: giá hai nơi, không đổi giá được qua API, trái phương án C.
4. Giữ giá ở `ai_plan_economics.price_vnd`: trộn kinh tế AI với danh mục bán; không có gói mua thêm, bản dịch hay cách áp cho khách đang dùng. Chính ai-platform.md:245 đã ghi giá sẽ chuyển khỏi bảng này khi có module Billing (ở đó ghi chuyển về `plans`; đề xuất này chuyển về `billing_item_prices`, vì giá có lịch và có nhiều loại mặt hàng).
5. Bảng giá dạng JSONB trong `plans.meta`: trái luật «graduation» (giá được lọc, sắp xếp, có ràng buộc).
6. Cộng lô AI bằng job chạy sau: phá thứ tự trừ và tính đúng một lần. Phải trừ trong cùng hàm, cùng giao dịch với `ai_usage_settle`.

---

## 2. Mục 1 — Schema

### 2.1 Kiểm lại danh sách D6 (design.md:510)
- **Có trong D6:** `tenants`, `tenant_history`, `plans`, `ai_plan_economics`, `ai_usage_monthly`, `ai_usage_daily`…
- **Thiếu, cần bổ sung khi sửa §17 (sai lệch tài liệu, không phải quyết định mới):** `plan_features`. Bảng này là bảng nền tảng không có `site_id` (migration 2016:44-49), có trong mã nhưng không có trong dòng D6.
- **design.md:466** liệt kê `subscriptions, invoices, ai_credit_ledgers` chỉ bằng tên, chưa có cột. Đề xuất dưới đây thay danh sách đó như sau:
  - `subscriptions` giữ tên;
  - `invoices` không thành bảng ở giai đoạn đầu: hóa đơn nằm ở cổng và ở nhà cung cấp hóa đơn điện tử, ứng dụng giữ `billing_checkouts` và `einvoices` (tham chiếu);
  - `ai_credit_ledgers` đã được thay bằng `ai_usage_monthly` (đã xây), còn `ai_credit_lots` là bảng mới ở dưới.
- **Không tạo trùng:**
  - `plans` giữ làm danh mục gói;
  - `plan_features` giữ làm quyền lợi của gói;
  - `site_features` giữ làm ghi đè;
  - `tenant_history` giữ làm lịch sử đổi gói;
  - `platform_settings` giữ làm nơi lưu cấu hình trang bảng giá;
  - `ai_plan_economics` giữ các tham số kinh tế AI. Riêng cột `price_vnd` và `sale_vat_bp` sẽ bỏ ở bước contract (§8): thuế suất chỉ còn một nguồn là dòng giá, và `AiSpendCeiling` (đang đọc `sale_vat_bp`) chuyển sang đọc `vat_rate_bp` của dòng giá đang áp.

### 2.2 Bảng mới (tất cả D6: không `site_id` + RLS, trừ chỗ ghi rõ)

Quy ước chung cho mọi bảng dưới đây:
- Khóa chính bigint identity (D2). Thêm `ulid` cho thứ lộ ra ngoài.
- Tiền là `bigint` VND nguyên (D5). Thời gian là `timestamptz` (D11). Trạng thái là `varchar` + `CHECK` (D13).
- `created_at`/`updated_at` (D9).
- Chỉ ghi qua một Action. Quyền `platform.billing.manage` cho người ghi; hệ thống (webhook, lệnh theo lịch) ghi qua cùng Action với tác nhân hệ thống.
- `Audit::recordOrFail` trong cùng giao dịch.

**a) `billing_items`: mặt hàng bán**

| Cột | Kiểu | Ghi chú |
|---|---|---|
| `id` | bigint identity | |
| `code` | citext UNIQUE | khóa ổn định, không đổi (`plan.biz`, `feature.lang`, `ai.words.wm`, `service.move`); dùng trong URL `/dang-ky?goi=` và dòng hóa đơn, không lộ id |
| `kind` | varchar(12) CHECK IN (`plan`,`feature`,`ai_pack`,`service`) | |
| `plan_id` | bigint NULL UNIQUE FK `plans` RESTRICT | bắt buộc khi `kind='plan'` |
| `parent_item_id` | bigint NULL FK `billing_items` RESTRICT | mức giá của một dịch vụ (§13.10): mỗi mức là một mặt hàng con, một tầng; dòng cha giữ chữ, không có giá («Từ» = mức rẻ nhất) |
| `units` | int NULL CHECK > 0 | chỉ gói AI: số từ hoặc số ảnh mỗi lần mua (30.000 từ, 50 ảnh). Tính năng cấp gì thì ghi ở `billing_item_grants` (a2) |
| `book` | varchar(6) NULL CHECK IN (`words`,`images`) | bắt buộc khi `kind='ai_pack'` |
| `recurrence` | varchar(8) CHECK IN (`monthly`,`once`) | gói và đăng ký AI là `monthly` (gói có thêm lựa chọn trả năm); lô AI và dịch vụ là `once` |
| `valid_months` | smallint NULL CHECK 1..36 | lô AI mua một lần: 12 |
| `scope` | varchar(8) CHECK IN (`site`,`account`) | gói và tính năng: `site`; gói AI: `account` (cộng dồn) |
| `is_sold` | bool | «Đang bán» / «Ngừng bán» (với gói thì đồng bộ với `plans.is_active`, xem dưới) |
| `is_coming_soon` | bool | «Sắp có» / «Sắp mở bán» |
| `is_quote_only` | bool | dịch vụ báo giá riêng (chuyển nhà, biên dịch viên duyệt, bản chạy độc lập), gói Đại lý. Với khách đặt trực tuyến, gói có cờ này như gói đã ngừng bán: không bán như một gói, và một gói tùy chỉnh gồm đúng nó hoặc nhiều hơn thì tính theo từng tính năng. Chỉ nhân viên chuyển tay website lên gói đó, theo giá trong bảng giá |
| `is_recommended` | bool | «Gợi ý chọn» trong từng nhóm loại × sổ (Action giữ đúng một) |
| `is_included_everywhere` | bool | tính năng miễn phí ở mọi gói (§12.1) |
| `composition_role` | varchar(16) NOT NULL DEFAULT `'other'` CHECK IN (`base`,`task`,`other`); chỉ `kind='feature'` được khác `other` | vai trò trong gói tùy chỉnh: `base` = nền website (đúng một), `task` = mỗi đơn vị là một «việc» khi tính bậc giảm, `other` = phần còn lại (§13.4 mục 8; migration 2126) |
| `discount_group` | citext NULL FK `billing_discount_groups` RESTRICT | §13.4 |
| `ai_words_monthly`, `ai_images_monthly` | int NULL CHECK ≥ 0 | chỉ dòng gói (§13.4 mục 3) |
| `sort_order` | int | |
| `created_at`, `updated_at` | timestamptz | |

- CHECK nhất quán theo `kind`:
  - `(kind='plan') = (plan_id IS NOT NULL)`;
  - `(kind='ai_pack') = (book IS NOT NULL AND units IS NOT NULL)`;
  - `kind='ai_pack' OR units IS NULL`;
  - `kind='plan' OR (ai_words_monthly IS NULL AND ai_images_monthly IS NULL)`;
  - `parent_item_id IS NULL OR (kind='service' AND parent_item_id <> id)` (một tầng: Action giữ);
  - `(recurrence='once' AND kind='ai_pack') = (valid_months IS NOT NULL)`;
  - `kind<>'plan' OR (recurrence='monthly' AND scope='site')`; `kind<>'ai_pack' OR scope='account'`. (Dịch vụ được phép `monthly`: «Đăng bài và sản phẩm mới» có hợp đồng tháng — §13.4.)
- Luật chéo bảng mà CHECK không làm được do Action giữ, có test riêng: `yearly_months` chỉ có trên giá của mặt hàng `plan` (`SchedulePrice`); `subscriptions.kind` và `cycle='yearly'` phải khớp mặt hàng (`OpenCheckout`, `ApplyPaidCheckout`).
- Với gói, «Đang bán» chỉ có một nguồn là `plans.is_active` (đã có, `SavePlan`). Cột `billing_items.is_sold` của dòng gói được Action ghi theo, không sửa riêng.
- Index: UNIQUE `code`; UNIQUE `plan_id`; `(kind, sort_order, id)`; `(parent_item_id) WHERE parent_item_id IS NOT NULL`; `(discount_group) WHERE discount_group IS NOT NULL`. Bảng nhỏ, chừng vài chục dòng.

**a2) `billing_item_grants`: một đơn vị mặt hàng cấp gì** (§13.10)

| Cột | Kiểu | Ghi chú |
|---|---|---|
| `item_id` | FK `billing_items` CASCADE | |
| `feature_key` | varchar(64) | khóa FeatureRegistry |
| `value` | jsonb CHECK boolean hoặc số nguyên ≥ 0 | cùng dạng `plan_features.value` |

- PK `(item_id, feature_key)`. Một tính năng có thể cấp nhiều khóa hoặc không khóa nào («SEO» bán như một dòng, không phải công tắc).
- `plan_features` của gói = giới hạn cộng `value × qty` của thành phần, công tắc lấy OR; **grant ghi trên chính dòng gói là giá trị cố định của gói và thắng tổng thành phần** (gói Miễn phí: 300 MB, 2 tài khoản). `SavePlanComposition` (PR 2) giữ luật này.
- Tính năng mua thêm giữ khóa gốc; PR 3 đổi sang `*.extra` khi khách mua lẻ. `locales.extra` không dùng được trong gói (`plans => false`): trong thành phần gói nó thành `locales.max` (PR 2/3).

**b) `billing_item_prices`: giá theo ngày hiệu lực (chỉ thêm)**

| Cột | Kiểu | Ghi chú |
|---|---|---|
| `id` | bigint identity | |
| `item_id` | FK `billing_items` RESTRICT | |
| `effective_from` | timestamptz | ≥ thời điểm lưu; tăng giá cho khách đang dùng thì ≥ lúc lưu + N ngày (§5) |
| `price_vnd` | bigint CHECK ≥ 0 | **chưa gồm thuế** (owner 08/12 23:21, §12.11): theo tháng nếu `monthly`, theo lần nếu `once` |
| `yearly_months` | smallint NULL CHECK BETWEEN 9 AND 12 | «Trả trước 12 tháng chỉ tính» (G:530-570); NULL với `once` |
| `tax_code` | varchar(8) CHECK IN (`vat`,`exempt`,`none`) | `vat` = có thuế suất; `exempt` = không chịu thuế (KCT); `none` = không kê khai, tính thuế |
| `vat_rate_bp` | smallint CHECK 0..2000 | phần vạn: 1000 = 10%, 800 = 8%; CHECK `tax_code='vat' OR vat_rate_bp=0` |
| `apply_to` | varchar(8) CHECK IN (`renewal`,`new_only`) | «Từ kỳ gia hạn sau ngày áp dụng» / «Chỉ khách mua mới» |
| `floor_vnd` | bigint NULL | giá sàn lúc lưu (bản chụp để soát) |
| `notice_days` | smallint NULL | số ngày báo trước đã áp lúc lưu (bản chụp) |
| `notified_at` | timestamptz NULL | lúc đã gửi xong email báo giá |
| `reason` | varchar(16) CHECK IN (`manual`,`floor_raise`) | `floor_raise` = Điều phối AI «Tự áp dụng» nâng lên giá sàn (A:421), chỉ cho khách mua mới |
| `created_by` | FK users SET NULL | NULL = hệ thống |
| `created_at` | timestamptz | |
| `cancelled_at`, `cancelled_by` | NULL | «Hủy lịch này»: chỉ được đặt khi `effective_from > now()` |

- **Chỉ thêm:**
  - `app_user` có SELECT và INSERT;
  - UPDATE chỉ trên hai cột `cancelled_at` và `cancelled_by`, cấp theo từng cột;
  - một trigger từ chối hủy dòng đã có hiệu lực;
  - không có DELETE.
  Đây là cùng kiểu với `ai_model_prices` và `ai_plan_economics` (migration 2107).
- **Giá đang áp** = dòng mới nhất chưa hủy có `effective_from ≤ now()`. **Lịch** = các dòng tương lai chưa hủy. Mỗi mặt hàng chỉ có một lịch chờ (G:665-677): Action khóa dòng mặt hàng rồi kiểm.
- **Lịch sử** = mọi dòng, kèm trạng thái suy ra: «Đã áp dụng», «Đã hẹn», «Đã hủy».
- Index: UNIQUE `(item_id, effective_from) WHERE cancelled_at IS NULL`; `(item_id, effective_from DESC, id DESC)`.
- **Thuế:**
  - Giá trước thuế = `price_vnd`. Tiền thuế tính **một lần cho mỗi thuế suất** trên tổng giá trước thuế của lần thu, `round(Σ net × vat_rate_bp / 10000)`, làm tròn nửa lên. Phải trả = trước thuế + thuế (§12.11, §13.1, §13.4.9).
  - Ba con số này được chụp vào từng lần thu (§2.2 e), không tính lại về sau.
  - Đổi thuế suất là thêm một dòng giá mới.

**c) `billing_item_translations`: tên và lợi ích theo ngôn ngữ**

Mẫu `*_translations` của repo.

| Cột | Kiểu | Ghi chú |
|---|---|---|
| `id` | bigint identity | |
| `item_id` | FK CASCADE | |
| `locale` | varchar(12) | |
| `name` | varchar(80) | Action giữ 40 với gói và tính năng (G:476); tên mức dịch vụ tiếng Anh trên canvas dài tới 62 |
| `fit` | varchar(160) NULL | «Phù hợp với»; Action giữ 90 với gói và tính năng |
| `benefits` | text[] | 3..12 dòng với gói (Action kiểm); CHECK `cardinality(benefits) BETWEEN 0 AND 12` vì gói mua thêm và dịch vụ có thể không có lợi ích |
| `status` | varchar(10) CHECK IN (`source`,`ai_draft`,`approved`) | «Bản gốc» / «AI dịch · chờ duyệt» / «Đã duyệt»; «Chưa dịch» = không có dòng |
| `approved_by` | FK users SET NULL | |
| `approved_at` | timestamptz NULL | |
| `created_at`, `updated_at` | timestamptz | |

- UNIQUE `(item_id, locale)`. Đúng một dòng `source` cho mỗi mặt hàng: partial UNIQUE `(item_id) WHERE status='source'`.
- **Khách chỉ thấy** bản `source` hoặc `approved`. Ô còn lại hiện bằng bản gốc (G:478, P:158).
- **Sửa bản gốc** thì các bản dịch đã duyệt của mặt hàng đó quay về `ai_draft`, cùng giao dịch. Việc này dùng trạng thái đã có trên bảng, không thêm giao diện.
- **«Dịch bằng AI»** đi qua `TextTranslator`/`AiGateway`. Hàm sổ của website đòi ngữ cảnh website (`ai_usage_context` báo AINOS nếu thiếu), nên việc dịch danh mục ghi sổ bằng ngữ cảnh tính tiền riêng của nền tảng: xem §8.
- **Trạng thái «Chưa dịch» và «Bản gốc»** suy ra được, không lưu dòng rỗng.

**d) `billing_item_counters`: bộ đếm cho «Khách đang dùng» và «Đang đăng ký»** (§3.1: không đếm sống)

Cột: `item_id` PK FK, `active_count` int CHECK ≥ 0, `updated_at`.
- Đếm website đang ở gói (kể cả gói Miễn phí) hoặc thuê bao đang chạy của mặt hàng.
- Sửa trong cùng giao dịch với mọi thay đổi trạng thái thuê bao hoặc `sites.plan_id`.
- Có lệnh đối soát qua hợp đồng `CounterReconciler` đã có.
- «Doanh thu thay đổi mỗi tháng» (G:560-568) = chênh giá × `active_count`, khớp nhãn «khi mọi khách gia hạn».

**e) Thuê bao và tiền**

> **Ngoại lệ §2 cần owner ký:** `subscriptions` và `billing_checkouts` có cột `site_id` nhưng **không có RLS**.
> - Hiện D6 chỉ cho `sites`, `domains`, `reserved_site_codes` làm ngoại lệ (design.md:510), và `RlsCoverageTest` (tests/Feature/Tenancy/RlsCoverageTest.php:31) sẽ đỏ với bảng mới.
> - PR4 thêm hai bảng vào danh sách loại trừ của test, kèm lý do viết trong chú thích, theo đúng cách các dòng `domains` và `audit_logs` đang làm.
> - Lý do của ngoại lệ:
>   - console và webhook đọc chéo website;
>   - thuê bao AI cấp tài khoản không có website;
>   - bảng chỉ ghi qua Action nền tảng;
>   - phía khách chỉ đọc qua lớp đọc lọc theo khách hàng.
> - Vì đây là thay đổi quy tắc cô lập dữ liệu, PR4 qua review Fable 5.2 và cần chữ ký của owner (câu (c), §11).
> - Phương án thay thế nếu owner không ký: bỏ `site_id` khỏi hai bảng, đặt `site_id` vào một bảng nối riêng có RLS. Cách này thêm một phép join ở mọi đường đọc.

`billing_accounts`: khách ↔ cổng.

| Cột | Ghi chú |
|---|---|
| `id`, `tenant_id` FK RESTRICT | |
| `gateway` varchar(16) CHECK IN (`whmcs`,`self`) | |
| `gateway_client_ref` varchar(64) | |
| `buyer_kind` CHECK IN (`person`,`company`) | |
| `buyer_name`, `tax_code` (MST) NULL, `address` NULL, `invoice_email` citext | |
| `created_at`, `updated_at` | |

- UNIQUE `(tenant_id, gateway)`; UNIQUE `(gateway, gateway_client_ref)`.
- Dữ liệu cá nhân chỉ gồm những gì hóa đơn bắt buộc.

`subscriptions`

| Cột | Ghi chú |
|---|---|
| `id`, `ulid` | mã tham chiếu với khách và cổng |
| `tenant_id` FK RESTRICT | |
| `site_id` NULL FK `sites` RESTRICT | NULL chỉ với `scope='account'` (gói AI tháng) |
| `item_id` FK RESTRICT, `kind` | `kind` chép từ mặt hàng, không đổi |
| `quantity` int CHECK > 0 | |
| `cycle` CHECK IN (`monthly`,`yearly`) | |
| `price_id` FK `billing_item_prices` RESTRICT | giá đang giữ cho kỳ này |
| `status` CHECK IN (`pending`,`active`,`past_due`,`cancelled`,`expired`) | |
| `current_period_start`, `current_period_end` | timestamptz |
| `cancel_at_period_end` bool | khách không đặt dừng được khi cam kết còn chạy quá kỳ này (`committed`, như hạ gói); nhân viên thì được |
| `next_item_id` NULL, `next_cycle` NULL | hạ gói hoặc đổi chu kỳ ở kỳ sau |
| `ends_unpaid_at` NULL | timestamptz; ngày đã báo với khách là gói sẽ kết thúc nếu chưa trả tiền gia hạn; chỉ có khi `past_due`. Chỉ dời muộn hơn, khi thư nhắc đi trễ. Gói thật sự kết thúc 7 ngày sau ngày này (thời gian nhân viên xác nhận tiền). Từ ngày đó trở đi mà khách không trả được thì rút lại (NULL) và hứa ngày mới khi trả được |
| `ending_reminded_at` NULL | timestamptz; lúc thư báo trước ngày đó (thư nhắc, hoặc thư đầu khi ngày đã gần) được đưa vào hàng đợi. NULL: thư chưa đi, gói chưa được kết thúc |
| `created_at`, `updated_at` | |

- Index:
  - partial UNIQUE `(site_id) WHERE kind='plan' AND status IN ('pending','active','past_due')`: một website có một gói;
  - `(tenant_id, status, id)`;
  - `(status, current_period_end, id) WHERE status IN ('active','past_due')` cho lệnh gia hạn;
  - FK index cho `item_id` và `price_id`.

`billing_checkouts`: mỗi lần thu tiền.

| Cột | Ghi chú |
|---|---|
| `id`, `ulid` | khóa idempotent gửi sang cổng |
| `tenant_id`, `site_id` NULL, `subscription_id` NULL | |
| `purpose` CHECK IN (`new`,`renew`,`upgrade`,`addon`,`topup`,`service`) | |
| `item_id`, `quantity`, `cycle` NULL, `price_id` NULL | `price_id` NULL khi báo giá riêng |
| `amount_vnd` bigint CHECK ≥ 0 | |
| `net_vnd`, `vat_vnd`, `tax_code`, `vat_rate_bp` | CHECK `net_vnd + vat_vnd = amount_vnd` |
| `status` CHECK IN (`open`,`paid`,`expired`,`cancelled`) | |
| `gateway`, `gateway_ref` NULL | giai đoạn 1: mã giao dịch ngân hàng đã chuẩn hóa (§13.2); giai đoạn 2: mã của cổng |
| `pay_url` NULL, `expires_at`, `paid_at` NULL, `applied_at` NULL | |
| `created_by` NULL, `created_at`, `updated_at` | |
| `opened_xact` xid8 | giao dịch đã mở lần thu (migration 2124): trigger kiểm đặt lúc tạo lần thu (`pg_current_xact_id()`, cùng `created_at = now()`), rồi giữ nguyên; dòng của lần thu chỉ thêm được trong chính giao dịch đó. Khóa ngoại của dòng vẫn lấy FOR KEY SHARE trên lần thu; không có khóa dòng riêng cho từng dòng. |

- UNIQUE `(gateway, gateway_ref)`.
- Index `(tenant_id, created_at DESC, id DESC)`; `(status, expires_at) WHERE status='open'`.
- **Áp dụng đúng một lần** (D15): `UPDATE … SET status='paid', paid_at=…, applied_at=now() WHERE id=? AND status IN ('open','expired') AND applied_at IS NULL`.
  - Nếu câu này trả về 0 dòng, đọc lại dòng: đã `applied_at` thì là `duplicate`.
  - Nếu dòng là `cancelled` mà cổng báo **đã trả** thì ghi `billing_events.outcome='needs_review'` và báo nhân viên xử lý tay (hoàn tiền hoặc áp dụng). Không bao giờ coi tiền đã thu là trùng.
  - Một khoản chuyển khoản đến muộn vào lần thu `expired` vẫn được áp dụng.
  - Trước khi chuyển một lần thu sang `expired` hoặc `cancelled`, lệnh gọi `cancelCheckout` ở cổng để hóa đơn WHMCS cũng bị hủy.

`billing_events`: hộp thư webhook. **Giai đoạn 2** (§13.2), không tạo ở giai đoạn 1.

| Cột | Ghi chú |
|---|---|
| `id`, `gateway`, `event_ref` varchar(80), `kind` varchar(32) | |
| `payload` jsonb | chỉ số tham chiếu, không chứa dữ liệu cá nhân |
| `received_at`, `processed_at` NULL, `outcome` CHECK IN (`applied`,`duplicate`,`ignored`,`needs_review`,`failed`), `error_code` NULL | |

- UNIQUE `(gateway, event_ref)`.
- Index `(received_at)` BRIN, vì bảng chỉ thêm.
- Ứng viên chia RANGE theo thời gian khi chạm ngưỡng của §3.1, đo trước rồi mới chia.

`einvoices`: tham chiếu hóa đơn điện tử. Thuộc PR4; cột hiện hành ở §13.3.

| Cột | Ghi chú |
|---|---|
| `id`, `checkout_id` UNIQUE FK RESTRICT | |
| `provider` varchar(16), `provider_ref` varchar(80) | |
| `series` (ký hiệu), `number` NULL | |
| `status` CHECK IN (`requested`,`issued`,`failed`) | |
| `issued_at` NULL | |
| `xml_key` NULL | bản XML trên R2 riêng tư, thời hạn giữ: design.md §27 ghi 7 năm, Luật Kế toán có thể đòi 10 năm; cần kế toán xác nhận rồi sửa §27 theo, §11 |
| `lookup_url` NULL, `created_at`, `updated_at` | |

`ai_credit_lots`: lô AI mua một lần. Cùng khu vực với sổ AI: chỉ hàm `ai_owner` ghi; `app_user` chỉ SELECT.

| Cột | Ghi chú |
|---|---|
| `id`, `ulid`, `tenant_id` | |
| `book` CHECK IN (`words`,`images`) | |
| `units_total` int CHECK > 0 | |
| `units_left` int CHECK `0 ≤ units_left ≤ units_total` | |
| `expires_at` timestamptz | |
| `checkout_id` UNIQUE | một lần thanh toán cho đúng một lô |
| `created_at` | |

- Index `(tenant_id, book, expires_at, id) WHERE units_left > 0`.

**f) Thay đổi trên bảng đã có (expand-contract)**
- `sites.plan_id` bigint NULL FK `plans` RESTRICT. Index `(plan_id) WHERE deleted_at IS NULL`. Đây là nguồn mới của Entitlement.
  - Lấy dữ liệu ban đầu từ `tenants.plan_id`.
  - Một thời gian `ChangeCustomerPlan` ghi cả hai.
  - Sau cùng `tenants.plan_id` bị bỏ (PR9).
- `plans`: thêm `is_free` bool, cho luật gói Miễn phí.

### 2.3 Đường ghi duy nhất

| Bảng | Action duy nhất | Quyền |
|---|---|---|
| `billing_items` | `Billing\Actions\SaveItem` | `platform.billing.manage` |
| `billing_item_prices` | `SchedulePrice`, `CancelScheduledPrice`; `RaiseToFloor` (hệ thống, «Tự áp dụng» của Điều phối AI) | `platform.billing.manage` |
| `billing_item_translations` | `SaveItemText`, `ApproveItemText`, `TranslateItemTexts` (job) | `platform.billing.manage` |
| trang bảng giá (`platform_settings` nhóm `price_page`) | `SavePricePage` | `platform.billing.manage` |
| `subscriptions`, `billing_checkouts`, `sites.plan_id`, bộ đếm | `OpenCheckout`, `ApplyPaidCheckout` (đường áp dụng duy nhất), `ChangeSitePlan`, `RenewDue` (lệnh) | khách: Policy của website + chủ tài khoản; nhân viên: `platform.billing.manage`; hệ thống: tác nhân hệ thống |
| `billing_accounts` (thông tin người mua) | `SaveBillingAccount` (dựng người mua bằng `BillingCustomer::forEntry()`; arch test `BillingAccountWriterTest` giữ nó là đường ghi duy nhất) | `platform.billing.manage`; form của khách đến cùng màn hình của nó |
| `billing_events` | `ReceiveGatewayEvent` | chữ ký của cổng |
| `ai_credit_lots` | hàm `ai_credit_grant` (gọi từ `ApplyPaidCheckout`) và phần trừ trong `ai_usage_settle` | `ai_owner` |

- Nhân viên hỗ trợ chỉ được xem (canvas G:259-262): quyền `platform.billing.view` (vai trò `support` chỉ có quyền xem; vai trò `billing` có cả xem và `platform.billing.manage`), kiểm bằng `BillingAccess::authorizeView()`.
- Phía website: quyền `billing.manage` («Thanh toán») để xem đơn, hóa đơn điện tử và trả tiền cho website. Mặc định chỉ chủ website có (mẫu `owner`); mẫu `admin` không có (`PermissionRegistry::ADMIN_EXCLUDED`); chủ giao được cho người khác trong «Nhóm quyền». Đọc qua `Billing\Support\CustomerBilling` (lọc `tenant_id` và `site_id` của website hiện tại, hóa đơn chỉ qua lần thu của nó) sau `CustomerBillingPolicy`. Một lối đọc qua website khác: `waitingOrder()` cho đúng chủ tài khoản xem đơn và cách trả của website cùng khách đang chờ khoản đầu, vì admin của website đó có thể đang đóng. `rbac:sync` lúc triển khai thêm quyền cho các vai trò chủ website đã có, không cần migration.

### 2.4 Entitlement sau khi đổi
- **Thứ tự đọc:** ghi đè của website (`site_features`) → gói của **website** (`sites.plan_id` → `plan_features`) → mặc định.
- **Tính năng mua thêm theo website** (+1 ngôn ngữ, +1 tên miền, +5 GB) ghi vào các khóa `*.extra` của `site_features`. Đây đúng là mẫu `locales.extra` đã có (`Entitlement.php:125`: phần mua cộng vào gói, không thay). `ApplyPaidCheckout` và lệnh gia hạn là người ghi duy nhất của các khóa `*.extra`; giá trị = tổng số lượng các thuê bao tính năng đang chạy. Nhân viên tặng thêm thì ghi khóa `*.gift` riêng (hiện có `locales.gift`), cộng vào cùng tổng; ghi tay vào `*.extra` bị từ chối (`bought_only`), và một dòng `*.extra` không do gói đã trả tiền ghi làm lần áp gói dừng lại (`bought_foreign`) cho tới khi lệnh một lần `billing:move-gift-languages` chuyển nó sang `*.gift`.
- **`sites.max`:** với «1 gói = 1 website», số website do số gói quyết định. Khóa này chỉ còn dùng cho gói Đại lý. Thêm khóa tài khoản `sites.free_max` (mặc định 1) để chặn lạm dụng gói Miễn phí. Mặc định này cần owner chốt.
- **Hạn mức AI tài khoản:** đổi khóa `ai.words_monthly` và `ai.images_monthly` sang kiểu «cộng dồn». Giá trị = tổng giá trị gói của mọi website `active` của khách + tổng gói AI tháng đang chạy (§3).
  - **Đã làm (PR 3, bước 3c–3d, theo khuyến nghị 1–3 trên #1312):** hai khóa là `pooled` trong FeatureRegistry, Entitlement đọc bằng một câu SQL gộp theo khách (`Entitlement::poolExpression`). Website `active`, không trong thùng rác, được nhóm theo gói nó mang (`sites.plan_id`, không có thì gói của khách). Gói có công tắc nội bộ `ai.quota_per_website` bật (mọi gói dựng từ danh mục, trừ Dùng thử) cộng giá trị **một lần cho mỗi website active**. Gói khác (gói cũ chưa dựng từ danh mục, gói Dùng thử, hoặc không có gói: mặc định) cộng **một lần cho mỗi khách**, dù bao nhiêu website mang nó. Khách không có website active nào: tính gói của khách một lần. Không có ghi đè theo website. Mặc định: từ AI = `bs-ai.words_monthly` (20.000), ảnh AI = 0 (chưa có chỗ nào tiêu lượt ảnh). Phần «gói AI tháng đang chạy» chưa có: vào PR6.

---

## 3. Mục 2 — Nối với sổ hạn mức AI (#1266)

Hiện trạng đã kiểm:
- Sổ cộng dồn theo `tenant_id` (`ai_usage_monthly`, UNIQUE `(tenant_id, period)`).
- Kỳ là tháng dương lịch giờ Việt Nam.
- Hạn mức **do bên gọi truyền vào** (`p_limit` của `ai_usage_hold` và `ai_usage_settle`, migration 2108_000200:229-252).
- Chưa có bảng lô và chưa có thứ tự trừ.

Đề xuất:
1. **Hạn mức tháng** (truyền làm `p_limit`) = Σ giá trị AI của gói ở mọi website đang hoạt động + Σ (units × quantity) của các gói AI tháng `active` trong tháng đó. Tính bằng một truy vấn gộp theo `tenant_id`. Phần gói đã làm theo §2.4 (gói cũ và Dùng thử tính một lần cho mỗi khách); phần gói AI tháng vào PR6.
2. **Lô mua một lần không bao giờ do bên gọi truyền vào.** `ai_usage_monthly` thêm hai cột `words_from_lots`, `images_from_lots` (bigint, CHECK ≥ 0, mặc định 0): phần đã dùng trong tháng được trả bằng lô. Đây là thay đổi trên bảng sổ đã có, đi cùng PR6.
   - **Phần đã dùng trong hạn mức tháng** = `used − from_lots`.
   - **Còn được dùng** = `max(0, hạn_mức_tháng − (used − from_lots))` + `Σ units_left` của lô còn hạn.
     - Không cộng thẳng `Σ units_left` vào `p_limit`, vì phần đã trừ vào lô sẽ bị tính hai lần (một lần trong `used`, một lần đã rời khỏi `units_left`).
   - **Phần trừ vào lô** của một lần ghi x đơn vị = `min(Σ units_left còn hạn, max(0, used_trước + x − hạn_mức_tháng − from_lots_trước))`. Sau đó cộng phần này vào `from_lots`.
     - Lô sắp hết hạn trừ trước: `ORDER BY expires_at, id FOR UPDATE`.
     - Lệnh trừ theo dạng nguyên tử `UPDATE … SET units_left = units_left - x`, có CHECK ≥ 0 (D15).
   - **Hạn mức tháng đổi giữa tháng** (nâng gói, website ngừng, đăng ký AI bắt đầu hoặc kết thúc): công thức trên vẫn đúng vì nó đọc `from_lots` đã lưu, không suy lại. Phần đã trừ vào lô trước đó **không được hoàn** khi hạn mức tăng; câu này ghi rõ trong Hỏi đáp của màn Hạn ngạch AI.
   Nhờ vậy thứ tự **gói → đăng ký tháng → lô sắp hết hạn trước** (ai-platform.md:178) đúng: gói và đăng ký tháng đều cấp lại theo tháng nên gộp làm một mức, và lô chỉ bị chạm khi đã vượt mức đó.
   - **Giữ chỗ (hold) và lô:**
     - Một hold sống tới `p_seconds` (tối đa 3600 s), và lần quyết toán đi qua hold không kiểm lại giới hạn (2108_000200:191).
     - Vì vậy, lúc giữ chỗ chỉ tính lô có `expires_at > now() + p_seconds`.
     - Lúc quyết toán, chỉ trừ phần lô **còn lại thật**. Phần thiếu (lô hết hạn hoặc đã bị một lần khác trừ) được ghi cờ như `over_limit`, **không bao giờ báo lỗi**, vì nhà cung cấp AI đã tính tiền lần gọi đó (2108_000200:41-45).
3. **Gói tháng không dồn:** kỳ là tháng, cấp lại ngày 1 (H:636-641). **Gói trả năm** vẫn cấp hạn mức AI theo từng tháng dương lịch.
4. **Gói AI đăng ký tháng mua giữa tháng:**
   - Trả đủ giá, nhận đủ gói cho tháng hiện tại, gia hạn vào ngày 1 tháng sau.
   - Thứ khách mua là số từ, không phải số ngày, nên không có kẽ hở trả ít nhận nhiều.
   - Hủy thì dừng ở cuối tháng.
5. **Lô mua một lần:** `expires_at` = lúc thanh toán được xác nhận + `valid_months` (12) tháng.
6. **Idempotent và chỉ sau khi có tiền:**
   - Hàm chỉ nhận **một tham số**: `ai_credit_grant(p_checkout_ulid)`. Nó tự đọc lần thu, đòi `status='paid'` và `purpose='topup'`, rồi lấy `tenant_id`, `book`, `units × quantity` và `valid_months` từ lần thu và mặt hàng. `ai_owner` được cấp SELECT trên `billing_checkouts` và `billing_items`.
     - Như vậy mã ứng dụng không thể tự tạo lô bằng cách truyền số đơn vị.
     - Hàm không cần ngữ cảnh website (webhook chạy trên platform host, lần thu `topup` có `site_id` NULL).
   - Chỉ `ApplyPaidCheckout` gọi hàm này, và chỉ sau khi lần thu đã chuyển sang `paid` bằng câu cập nhật có điều kiện.
   - `INSERT … ON CONFLICT (checkout_id) DO NOTHING` bảo đảm webhook đến hai lần vẫn chỉ ra một lô.
   - Gói AI tháng chỉ tính vào hạn mức khi thuê bao `active` và kỳ đã trả bao trùm tháng đó.
7. **Hiển thị** «Hạn mức gói còn» / «Mua thêm còn» / danh sách lô (H:510-511) đọc từ `ai_usage_pool()` + `ai_credit_lots`. Không cần bảng mới.
8. **Gói Miễn phí không mua thêm được** (H:691): `OpenCheckout` từ chối khi mọi website của khách đều ở gói `is_free`.

---

## 4. Mục 3 — Giá sàn

- Hợp đồng mới `Shared\Contracts\PriceFloor::floorFor(string $itemCode, CarbonImmutable $at): ?int` trả giá sàn tính theo tháng (gói và gói tháng) hoặc theo lần (mua một lần). NULL nghĩa là «Không áp dụng».
- Bên cài đặt nằm ở khu Điều phối AI (`Admin\Support\Ai`). Dùng hợp đồng để module Billing không phụ thuộc Admin: Admin dùng Billing, nên gọi ngược sẽ thành vòng (CLAUDE.md §5).
- **Công thức theo Điều phối AI** (ai-platform.md:149-180; A:421, 686, 695):
  - **Gói:** (chi phí ngoài AI + giá vốn AI khi dùng hết hạn mức × (1 + phụ phí)) ÷ (1 − lãi tối thiểu), không cộng VAT vì giá niêm yết chưa gồm thuế (§12.11); `vat_rate_bp` của dòng giá chỉ dùng khi lập lần thu (không dùng `ai_plan_economics.sale_vat_bp`; xem §2.1).
  - **Gói AI:** giá vốn tệ nhất ÷ (1 − mục tiêu: một lần 70%, tháng 60%); không cộng VAT (§12.11).
  - **Tính năng lẻ:** chi phí biên × 1,1 (G:684-685).
  - Chi phí ngoài AI của gói và chi phí biên của tính năng hiện nằm ở `ai_plan_economics.other_cost_vnd` (theo gói) và ở số liệu thiết kế. Chi phí theo tính năng cần chỗ lưu: thêm `billing_item_costs (item_id, effective_from, cost_vnd, created_by)`, chỉ thêm, ghi dưới `platform.ai.manage`.
- **Chặn hai lớp:**
  - Action `SchedulePrice` gọi `PriceFloor` lúc lưu, từ chối `price_vnd < floor`. Giá năm so theo tháng: `price × yearly_months / 12 < floor` cũng bị chặn (G:656). Nhờ vậy giao diện, dòng lệnh và API cùng bị chặn.
  - Giao diện hiện lỗi `floor` (G:827) trước khi gửi.
  - Mọi lần lưu chụp `floor_vnd` vào dòng giá để soát lại sau.
- **Giá sàn tăng về sau** (giá vốn AI tăng): «Tự áp dụng» thêm dòng giá `reason='floor_raise'`, `apply_to='new_only'`. Chỉ nâng, không hạ (A:421). Khách đang dùng không bị tăng ngầm.

---

## 5. Mục 4 — Luật đổi giá (số ngày: đã thay bởi §12.7 — 15 ngày)

- **N = `billing.price_increase_notice_days`** (cài đặt nền tảng, mặc định 30, chờ owner chốt ở câu (a)). Số N được chụp vào `notice_days` của từng dòng giá.
- **Tăng giá với `apply_to='renewal'` và đang có khách** (`active_count > 0`):
  - `effective_from ≥ lúc lưu + N ngày`, nếu không thì lỗi `notice` (G:827).
  - Lưu xong thì xếp hàng email báo giá cho mọi khách có thuê bao giữ giá cũ của mặt hàng. Khi gửi xong thì ghi `notified_at`.
  - Hủy lịch sau khi đã báo thì gửi email «giá giữ nguyên» (toast G:789).
- **Giảm giá, hoặc `apply_to='new_only'`:** áp từ bất cứ ngày nào kể cả hôm nay, không cần báo trước.
- **Áp cho khách đang dùng:**
  - Giá của kỳ mới là dòng `renewal` mới nhất có `effective_from ≤ current_period_end` (ngày bắt đầu kỳ mới) và mới hơn giá thuê bao đang giữ. Nếu không có dòng như vậy thì giữ giá cũ. Lần thu gia hạn mở sớm N₂ ngày vẫn dùng giá tại `current_period_end`.
  - **Khách mua giữa lúc lưu và lúc áp:** trang thanh toán và email xác nhận ghi rõ giá mới cùng ngày áp, coi như đã báo trước. `OpenCheckout` đọc lịch chờ của mặt hàng để làm việc này.
  - Dòng `new_only` không bao giờ đổi giá khách cũ: giá của họ được giữ mãi cho tới khi họ đổi gói.
  - Kỳ đã trả giữ nguyên giá cũ (Hỏi đáp số 5, P:161).
- **Không cần lệnh «áp giá».** Giá đang áp được suy ra từ `effective_from`. Lệnh theo lịch chỉ làm ba việc:
  - `billing:renew`, hằng giờ: mở lần thu gia hạn trước hạn N₂ ngày (mặc định 7, là cài đặt), hủy và mở lại khi giá đổi;
  - `billing:roll`, 15 phút một lần: sang kỳ mới khi đã trả, kết thúc khi khách đã chọn dừng, còn lại là `past_due`. Khi khách trả được đơn gia hạn thì hứa ngày kết thúc: 14 ngày sau khi hết kỳ (`billing.past_due_days`), ít nhất 3 ngày sau khi báo. Gửi thư lúc quá hạn và nhắc trước 3 ngày; thư nhắc đi trễ thì ngày dời theo, luôn còn ít nhất 3 ngày. Thư chưa vào được hàng đợi thì lượt sau gửi lại, và gói không kết thúc khi chưa có thư nêu ngày đó. Gói `expired` 7 ngày sau ngày đã báo nếu vẫn chưa trả (`RollPeriod::STAFF_DAYS`, thời gian nhân viên xác nhận tiền chuyển trước ngày đó; thư không nhắc tới; tiền được xác nhận trong 7 ngày này vẫn gia hạn), website về gói chung của khách, dữ liệu còn nguyên. Đơn gia hạn bị thay bằng đơn khác thì ngày đã báo được rút lại và khách nhận thư mới nêu mã đơn mới. Không kết thúc khi khách không trả được (đơn chờ nhân viên định giá, kỳ sau 0 đ, chưa mở được đơn, đang tắt thanh toán, chưa đặt tài khoản nhận tiền), không có địa chỉ email dùng được, hoặc tiền đã về đang chờ nhân viên: từ ngày đã báo, lời hứa được rút lại (ghi audit, lệnh nêu tên gói kèm lý do một lần), và khi khách trả được thì hứa ngày mới, ít nhất 3 ngày sau, kèm thư mới. Tiền về sau khi gói kết thúc chờ nhân viên xử lý;
  - `billing:notify-prices`: gửi lại email báo giá nếu lần trước lỗi.
  Lệnh chạy được cả bằng tay mà không đụng nhau (khóa theo dòng).
- **Giá năm** = `price_vnd × yearly_months`, là số nguyên. «Giảm x%» = `1 − yearly_months/12`, chỉ để hiển thị. Thuế tính trên tổng năm, không tính trên từng tháng rồi cộng, để tránh lệch làm tròn.

---

## 6. Mục 5 — `Shared\Contracts\BillingGateway` (và `EInvoiceIssuer`) (phần WHMCS và webhook: đã thay bởi §12.7 và §13.2)

```php
interface BillingGateway
{
    public function key(): string;                                   // 'whmcs' | 'self'
    public function ensureCustomer(BillingCustomer $customer): string; // idempotent theo ulid khách hàng → mã client
    public function openCheckout(CheckoutRequest $request): CheckoutSession; // idempotent theo ulid lần thu
    public function cancelCheckout(string $gatewayRef): void;
    public function readEvent(array $headers, string $body): ?GatewayEvent;  // kiểm chữ ký; null = từ chối
    public function fetchPayment(string $gatewayRef): PaymentState;  // hỏi lại cổng: trạng thái, số tiền đã trả, lúc trả, mã giao dịch
    public function paidSince(CarbonImmutable $since, ?string $cursor): PaymentPage; // đối soát
}

interface EInvoiceIssuer
{
    public function issue(EInvoiceRequest $request): EInvoiceResult; // idempotent theo ulid lần thu
    public function status(string $providerRef): EInvoiceResult;
}
```

- **`CheckoutRequest`** gồm:
  - ulid lần thu và mã client;
  - các dòng: mã mặt hàng, mô tả theo ngôn ngữ của khách, số lượng, tiền sau thuế, `tax_code`, `vat_rate_bp`, tiền trước thuế và tiền thuế;
  - hạn trả và đường dẫn quay lại.
  Mọi số tiền là `int` VND.
- **Không có `syncCatalog`.** Danh mục và giá chỉ nằm trong ứng dụng; mỗi hóa đơn mang sẵn dòng tiền cụ thể (`CreateInvoice` với `itemamountX`). WHMCS không đổi giá sản phẩm qua API được (chỉ có `AddProduct`), nên đồng bộ giá vừa không cần vừa không làm được.
  - Câu toast trên canvas «Giá và tên mới đã gửi sang cổng thanh toán» (G:821) vì thế **cần owner sửa thiết kế**. Câu gợi ý: «Đã lưu. Bảng giá công khai cập nhật trong vài phút; khách mua mới thấy giá mới từ ngày áp dụng.»
- **Đổi gói giữa kỳ** (`ChangeSitePlan`, thay `ChangeCustomerPlan` ở mức website):
  - **Nâng gói:** tính phần chênh = (giá kỳ của gói mới − giá kỳ của gói cũ) × số giây còn lại / số giây của kỳ, số nguyên VND làm tròn nửa lên, không âm.
    - Cùng chu kỳ: dùng giá kỳ của chu kỳ đó. Đổi từ tháng sang năm: không tính phần chênh; kỳ năm mới bắt đầu ngay, phần còn lại của kỳ tháng được trừ vào tiền năm theo cùng công thức.
    - Thuế của phần chênh: tính theo `tax_code`/`vat_rate_bp` của giá gói mới. Nếu hai giá khác loại thuế, lần thu có hai dòng (trừ phần còn lại của gói cũ theo thuế cũ, cộng gói mới theo thuế mới).
    - `fetchPayment` đòi tiền tệ VND; khác VND thì `needs_review`. Ứng dụng mở lần thu `upgrade`; khi đã trả, `ApplyPaidCheckout` đổi `sites.plan_id`, ghi `tenant_history` và đổi thuê bao.
    - Hạn mức AI mới có ngay trong tháng.
    - Kỳ cũ giữ nguyên ngày hết hạn.
    - Khớp Hỏi đáp số 3 (P:161).
  - **Hạ gói:** ghi `next_item_id`. Lệnh gia hạn áp ở kỳ sau.
  - **Nhân viên đổi gói tay** (tặng, sửa sai): `ChangeSitePlan` có lý do và Audit, không qua thu tiền. Cách này giữ đúng như `ChangeCustomerPlan` hiện nay.
- **Webhook:**
  - WHMCS không có webhook tự ký. Hook là mã PHP chạy trong WHMCS. Ta đặt một tệp hook nhỏ của ta, đặt ở `deploy/whmcs/`, không đóng gói mã WHMCS. Trên `InvoicePaid`, tệp này POST `{event_ref, invoiceid}` tới `https://{platform_host}/billing/hooks/whmcs`, kèm `X-Signature: HMAC-SHA256(secret, timestamp + "." + body)` và `X-Timestamp`.
  - **Phía ứng dụng:**
    1. So chữ ký bằng phép so sánh thời gian hằng, từ chối nếu `timestamp` lệch quá 5 phút.
    2. Ghi `billing_events`. Trùng `event_ref` thì trả `duplicate`, HTTP 200.
    3. **Gọi `fetchPayment()` hỏi lại WHMCS**, áp dụng chỉ khi trạng thái Paid và số tiền đã trả ≥ `amount_vnd`.
    4. Gọi `ApplyPaidCheckout`.
    Nội dung gửi tới không bao giờ được tin; lộ khóa ký cũng không tạo ra tiền giả.
  - Lệnh `billing:reconcile` (10 phút) gọi `paidSince` để bắt hook bị lỡ.
  - Route nằm trên `platform_host`, ngoài middleware website, không CSRF, có giới hạn tần suất.
- **Ánh xạ khách ↔ client WHMCS:** `billing_accounts` (UNIQUE `(tenant_id, gateway)`). `ensureCustomer` gửi `AddClient` với ulid khách hàng trong trường tùy chỉnh để tìm lại được, không tạo trùng.
- **Gọi WHMCS chỉ qua API** (`identifier` + `secret`, quyền «API Access», developers.whmcs.com/api/authentication). Khóa nằm ở `.env`, không trong repo. Giới hạn IP: chưa kiểm được trên bản WHMCS đang chạy.
- **Dịch vụ thu một lần:**
  - Chuyển nhà, biên dịch viên duyệt và bản chạy độc lập là mặt hàng `service`.
  - Có giá niêm yết thì khách tự mua. Có `is_quote_only` thì nhân viên mở lần thu `service` với số tiền báo giá; Action này ghi Audit.
  - Giấy phép của bản chạy độc lập vẫn do WHMCS Software Licensing cấp (ADR-13).
- **Xuất dữ liệu Excel + ZIP miễn phí:** không đi qua thanh toán. Khóa `export.self_service` bật cho mọi gói. Ô «Cho khách tự xuất dữ liệu» theo từng gói (S:459) vì thế **cần owner sửa thiết kế** (bật cho mọi gói, hoặc bỏ ô).
- **Bản tự chứa sau này** (VietQR + đối soát ngân hàng + hóa đơn điện tử) cài đặt cùng hai hợp đồng. Bảng `billing_*` không đổi.

---

## 7. Mục 6 — Trang `/bang-gia`

- **Nơi chạy:** route nền tảng trên tên miền gốc (cấu hình `billing.price_page_host`, white-label), không có ngữ cảnh website. Trang chỉ đọc bảng D6 nên không đụng RLS.
  - Cần kiểm trước khi làm: bảng 20b «Giới thiệu nền tảng» chạy trên host nào. Nếu đó là một website khách bình thường thì đặt trang thành route hệ thống của website ấy và dựng đường dẫn qua PathBuilder (`/bang-gia`, `/en/pricing` qua `routes`).
- **SSR Blade:**
  - Có cả giá tháng và giá năm trong HTML. Nút Tháng/Năm là một đảo Alpine chỉ chuyển ẩn/hiện, dưới 1 KB, nên tổng JS vẫn ≤ 30 KB.
  - Đọc gói, giá, bản dịch và tính năng bằng các truy vấn nạp trước, có test Query Budget.
- **Cache toàn trang theo ngôn ngữ.**
  - Khóa có số phiên bản, tăng sau mỗi lần ghi danh mục (sự kiện `CatalogChanged`).
  - TTL = min(1 giờ, thời gian tới `effective_from` gần nhất trong tương lai), nên giá hẹn lên đúng giờ mà không cần job xóa cache.
- **SEO** (P:202, `.claude/rules/storefront-seo.md`):
  - `<title>` «Bảng giá — {brand}», meta description, canonical tự trỏ, hreflang cho các ngôn ngữ trang có.
  - JSON-LD `Product` + `Offer` cho mỗi gói: `price`, `priceCurrency=VND`, `PriceSpecification.valueAddedTaxIncluded=false` (§13.1), `priceValidUntil` = ngày trước lịch đổi giá kế tiếp (nếu có).
  - Ô chưa duyệt hiện bản tiếng Việt, đúng như bảng.
- **Tắt trang:** trả HTTP **404** kèm `noindex` (G:497 và brief). Thân trang dùng câu của bảng P (P:103-105) để khách vẫn có lối liên hệ.
  - Hai bảng đang nói hai cách (P vẽ trang «Đang cập nhật», ghi chú SEO và G nói 404). Cách trên giữ cả hai; ghi để owner biết, không cần sửa bảng.
- **Nút:**
  - «Chọn gói» trỏ tới `/dang-ky?goi={code}&ky={month|year}`. Luồng đăng ký chưa có, thuộc P1 riêng.
  - «Nhận báo khi mở bán» và «Liên hệ tư vấn» (`ent = talk`) trỏ tới `/lien-he?goi={code}`.

---

## 8. Mục 8 — Kế hoạch PR (đã thay bởi §13.6)

| PR | Nội dung | Tầng merge | Review |
|---|---|---|---|
| 1 | Migration danh mục: `billing_items`, `billing_item_prices`, `billing_item_translations`, `billing_item_costs`, `billing_item_counters`, `plans.is_free`; tạo sẵn mặt hàng cho các gói đang có; chép giá từ `ai_plan_economics.price_vnd` | owner | Opus |
| 2 | Action danh mục, giá, bản dịch, trang bảng giá + `PriceFloor` + port màn «Giá & bán hàng» 1:1 từ canvas | owner (tiền) | Opus + Fable |
| 3 | `sites.plan_id` (expand, dữ liệu ban đầu, ghi kép); Entitlement đọc theo website; khóa AI kiểu cộng dồn; `sites.free_max` | owner | Opus + Fable (Entitlement, nhiều website) |
| 4 | Migration `billing_accounts`, `subscriptions`, `billing_checkouts`, `billing_events` + hợp đồng `BillingGateway` + bản giả cho test | owner | Opus + Fable |
| 5 | Bản WHMCS + webhook + `billing:reconcile` + tệp hook `deploy/whmcs/` + `ApplyPaidCheckout`, `ChangeSitePlan`, `billing:renew`; mua lô AI (`topup`) bị khóa cho tới PR6 | owner | Opus + Fable |
| 6 | `ai_credit_lots` + `ai_credit_grant` + sửa `ai_usage_hold`/`ai_usage_settle` để cộng và trừ lô | owner | Opus + Fable (sổ tiền) |
| 7 | Trang `/bang-gia` + đo CWV/axe như §6 | session nếu không đụng tiền | Opus |
| 8 | `EInvoiceIssuer` + bản nối nhà cung cấp + `einvoices` (sau câu (b)) | owner | Opus + Fable |
| 9 | Contract: bỏ `tenants.plan_id`, `ai_plan_economics.price_vnd` và `sale_vat_bp`, khóa `sites.max` ngoài gói Đại lý | owner | Opus |

- **Migration:**
  - Đánh số từ tầng 2110 trở đi, sau khi `ls database/migrations | tail` trên `origin/main`.
  - Index tạo `CONCURRENTLY` (migration không bọc giao dịch).
  - Mỗi migration có `down()` gỡ sạch bảng mới.
  - Hàm sổ đổi theo kiểu tạo bản mới rồi đổi tên, giữ được bản cũ để lùi, như 2108_000200 đã làm.
- **Đường lùi khi chạy:**
  - Công tắc nền tảng `billing.checkout_enabled` (mặc định tắt) ẩn nút mua.
  - Entitlement đọc kép có lối quay về `tenants.plan_id` cho tới PR9.
  - Thanh toán lỗi thì thuê bao giữ nguyên trạng thái cũ, vì chỉ `ApplyPaidCheckout` đổi trạng thái.

**Ngữ cảnh tính tiền của nền tảng (đã chốt ở PR dịch tên gói, #2540):**
- Lần gọi AI dịch danh mục là chi phí của nền tảng: không thuộc website hay khách nào, không trừ chữ của ai.
- Ghi qua một hàm riêng `ai_usage_settle_platform` (migration `2204_01_01_000200`); hàm từ chối (`AIPLT`) khi đang ở ngữ cảnh website. `ai_usage_settle` không đổi.
- `ai_usage_events` giữ lần gọi với `site_id` và `tenant_id` cùng NULL, 0 đơn vị; `ai_usage_monthly` có một dòng mỗi tháng với `tenant_id` NULL, chỉ có giá vốn và số lần gọi; `ai_usage_daily` cộng như mọi lần gọi.
- Quyền hỏi ở ứng dụng trước khi gọi: `platform.billing.manage`. Lần gọi lỗi vẫn ghi giá vốn; không ghi được sổ thì không trả bản dịch.
- Lỗi 5 lần trong một giờ thì nút tạm dừng cho tới hết giờ đó; người vận hành gỡ sớm bằng `ai:unpause --platform --reason="…"`, có ghi nhật ký.

**Danh sách test (Pest, trừ chỗ ghi khác):**
1. Tiền là số nguyên:
   - mọi cột tiền là `bigint`;
   - tính trước thuế và tiền thuế làm tròn nửa lên, `net + vat = amount`, với 10%, 8%, 0% và `exempt`.
2. CHECK của DB:
   - `yearly_months` ngoài 9..12 bị từ chối;
   - `tax_code='exempt'` mà `vat_rate_bp>0` bị từ chối;
   - `units_left` âm hoặc vượt `units_total` bị từ chối;
   - CHECK nhất quán của `kind`;
   - một gói cho mỗi website (partial UNIQUE).
3. Chỉ thêm: `app_user` không UPDATE được `price_vnd`, không DELETE dòng giá, không hủy dòng đã có hiệu lực.
4. Giá sàn:
   - dưới sàn bị từ chối ở Action, trên giao diện và trong dòng lệnh;
   - giá năm quy về tháng dưới sàn bị từ chối;
   - `floor_raise` chỉ ghi `new_only` và chỉ nâng.
5. Báo trước N ngày (gồm: khách mua sau lúc lưu được báo ở trang thanh toán; giá gia hạn lấy tại `current_period_end`):
   - tăng giá `renewal` có khách mà ngày áp < lúc lưu + N thì bị từ chối;
   - đúng N ngày thì qua;
   - giảm giá và `new_only` qua ngay;
   - email được xếp hàng cho đúng khách;
   - hủy lịch gửi email «giá giữ nguyên».
6. Áp giá khi gia hạn: lấy `renewal` mới nhất ≤ ngày gia hạn; `new_only` không chạm khách cũ; kỳ đã trả giữ giá cũ.
7. Cộng sổ đúng một lần:
   - webhook đến hai lần, và webhook cùng lúc với `reconcile`, cho ra đúng một lô và một lần áp dụng (test Concurrency);
   - lô không ra khi `fetchPayment` báo chưa trả, trả thiếu hoặc khác VND;
   - lần thu `expired` được trả muộn vẫn áp dụng; lần thu `cancelled` được trả thành `needs_review`, không thành `duplicate`;
   - `ai_credit_grant` từ chối lần thu chưa `paid` hoặc không phải `topup`; `app_user` không gọi được hàm với số đơn vị tự chọn.
8. Thứ tự trừ AI:
   - gói và đăng ký tháng trước, lô sắp hết hạn trước;
   - lô hết hạn không tính;
   - tháng mới cấp lại;
   - gói trả năm vẫn cấp theo tháng;
   - không tính lô hai lần: hạn mức 100, lô 50, đã dùng 120 → còn đúng 30;
   - hạn mức tháng đổi giữa tháng (nâng gói, website ngừng) không làm sai `from_lots`;
   - lô hết hạn giữa lúc giữ chỗ và lúc quyết toán: quyết toán không báo lỗi, phần thiếu được gắn cờ;
   - test SQL trên hàm định nghĩa thật.
9. Đổi gói giữa kỳ:
   - phần chênh tính đúng với kỳ tháng và kỳ năm, giữa kỳ và sát cuối kỳ, đổi tháng → năm, hai giá khác loại thuế;
   - nâng gói đổi `sites.plan_id` chỉ sau khi trả;
   - hạ gói áp ở kỳ sau;
   - nhân viên đổi tay có Audit.
10. Webhook:
    - chữ ký sai, timestamp cũ và thân bị sửa đều cho 401 và không ghi gì;
    - `event_ref` trùng cho 200 `duplicate`;
    - thứ tự sự kiện đảo không làm hỏng trạng thái.
11. Quyền:
    - mọi Action danh mục cần `platform.billing.manage`;
    - vai trò hỗ trợ chỉ xem;
    - thành viên một khách không đọc được thuê bao, lần thu của khách khác (lớp đọc lọc theo khách);
    - arch test cấm truy vấn `billing_*` ngoài module Billing.
12. Bản dịch:
    - khách chỉ thấy `source`/`approved`;
    - sửa bản gốc đưa bản đã duyệt về `ai_draft`;
    - «Dịch bằng AI» đi qua `TextTranslator` (bản giả trong test).
13. Trang `/bang-gia`:
    - SSR có JSON-LD hợp lệ, canonical và hreflang;
    - tắt trang trả 404 kèm `noindex`;
    - cache hết hạn đúng lúc giá hẹn có hiệu lực;
    - Query Budget;
    - JS ≤ 30 KB (asset-budget).
14. Bộ đếm: `active_count` khớp sau mọi đường đổi; lệnh đối soát sửa được lệch.
15. Entitlement:
    - đọc theo website;
    - `*.extra` cộng vào gói, không thay;
    - hạn mức AI cộng dồn qua nhiều website của cùng khách.

---

## 9. Mục 7 — Đoạn sửa design.md §27 (đã thay bởi §13.7)

> **§27 Billing.**
> - Danh mục bán hàng (gói, tính năng mua lẻ, gói AI mua thêm, dịch vụ thu một lần) và giá theo ngày hiệu lực nằm **trong ứng dụng**: `billing_items`, `billing_item_prices` (chỉ thêm, giá nguyên VND đã gồm thuế, thuế suất lưu theo từng mức giá), `billing_item_translations`. Đây là nguồn duy nhất của giá.
> - Mỗi website một gói (`sites.plan_id`, `subscriptions`). Hạn mức AI cộng dồn theo khách hàng.
> - Thu tiền và hóa đơn đi qua `Shared\Contracts\BillingGateway`, giai đoạn đầu nối WHMCS. WHMCS chỉ giữ client, hóa đơn và ghi nhận tiền, **không giữ giá và không chạy thuê bao**.
> - Hóa đơn điện tử đi qua `Shared\Contracts\EInvoiceIssuer`.
> - Webhook có chữ ký; trạng thái luôn được hỏi lại cổng trước khi áp dụng. Mỗi lần thu được áp dụng đúng một lần.
> - Bản tự chứa (VietQR + đối soát + hóa đơn điện tử) cài đặt cùng hai hợp đồng.

Kèm theo:
- §17 D6: thêm `plan_features` (sửa sai lệch tài liệu), các bảng `billing_*`, `subscriptions` và `ai_credit_lots`;
- design.md:466: thay danh sách tên cũ;
- ai-platform.md:245: giá chuyển sang `billing_item_prices`.

**ADR mới (đề xuất ADR-24): «Danh mục và giá trong ứng dụng; cổng thanh toán chỉ thu tiền».** Lý do và phương án bị loại: §1 ở trên. Đây là quyết định khó đảo (schema tiền và hợp đồng cổng), nên cần một ADR.

---

## 10. Việc canvas còn theo mô hình cũ hoặc thiếu (đã xử lý phần lớn, xem §12.4 và §13.5)

1. **Còn «nhiều website trên một gói»:**
   - `ai-quota.js`:144-147 (`sites.max` 1/3/8/20);
   - `30-goi-tinh-nang` S:575 «Số website tối đa … tính cho cả khách hàng»;
   - `c-han-ngach-ai-va-mua-them` H:101 «mọi website của khách theo gói này», H:541 «Số website … mọi website tính chung», H:112 và H:555 nút «Tạo website mới» theo cùng gói, H:468 tùy chọn gói cũ free/basic/pro/ent.
2. **Gói Miễn phí trên canvas** dùng tên miền phụ, không cần thẻ (P:160, ai-quota.js:200, 219 `custom_domains.max = 0`). Như vậy là trái mô hình đã chốt: phải gắn tên miền riêng mới được công khai, và phải xác minh số điện thoại.
3. **Chưa có trên bảng nào:**
   - tên miền chuyển hướng tính theo website;
   - ba dịch vụ thu một lần (chuyển nhà, biên dịch viên duyệt, bản chạy độc lập);
   - gói Đại lý và gói Tổ chức.
4. **Tên gói trên canvas** là gói ngành (free/lpk/biz/ind/exp/assoc), khác sáu tên trong product-direction §4. Schema không phụ thuộc tên (tên là dữ liệu), nhưng bảng và bảng giá cần một bộ tên thống nhất.
5. **Câu toast «đã gửi sang cổng thanh toán»** (G:821): xem §6.
6. **Ô «Cho khách tự xuất dữ liệu» theo gói** (S:459): xuất dữ liệu đã chốt là miễn phí cho mọi gói.
7. **Lệch nhỏ trong bảng:**
   - điều kiện duyệt bản dịch ghi «3–6 dòng» (G:~873), còn nhãn ghi «3 đến 12» (G:476);
   - lãi tối thiểu mặc định 50% (A:702), còn quy tắc ghi ≥ 30% (ai-quota.js:19);
   - hạn mức gói Doanh nghiệp ở H khác ai-quota.js:15.

**Sai lệch giữa các tài liệu, gỡ cùng lúc khi sửa §27:**
1. `sites.max` (nhiều website trên một gói, design.md:1031) trái với «1 gói = 1 website» (product-direction §4). Xử lý: §2.4.
2. Khóa gói cũ `mien-phi`/`co-ban`/`chuyen-nghiep`/`doanh-nghiep` và giá 490k/990k/2,69 triệu trong ai-platform.md khác sáu gói mới. Xử lý: tên và giá là dữ liệu của danh mục, sửa tài liệu cho khớp.
3. Giá nằm ở đâu: ai-platform.md:245 hẹn chuyển giá khỏi `ai_plan_economics`. Xử lý: `billing_item_prices` (§2.2 b).
4. `ai_credit_ledgers`/lô trong design.md:466 so với `ai_usage_*` đã xây. Xử lý: §2.1 và §3.
5. Trả năm so với hạn mức AI cấp lại hằng tháng. Xử lý: §3 mục 3.
6. roadmap.md:86 ghi `sites.max` chưa merge, còn design.md:1031 ghi đã xây. Cần kiểm lại một lần khi sửa.

**PR #1274 (đang mở, tab «Tính năng» của website):** không xung đột schema. Ô «Lý do» của tab đó cần cột mới trên `site_features`, nên gộp vào PR3 (Entitlement theo website) thay vì mở migration riêng.

**Quyền:** đã kiểm `platform.billing.manage` có trong mã (`Admin/Support/Plans/PlanAccess.php:23`, `PlatformPlans.php:218`). Vai trò nền tảng `support` hiện chưa có quyền xem riêng cho giá, nên quyền `platform.billing.view` ở §2.3 là quyền mới.

---

## 11. Câu hỏi cho owner (đã trả lời 08/12, xem §12.7)

**(a) Báo trước bao nhiêu ngày khi tăng giá cho khách đang dùng?**
- **30 ngày (khuyến nghị):** khớp bảng (G:659, G:850) và câu Hỏi đáp số 5; đủ cho khách trả tháng gặp ít nhất một kỳ gia hạn trước khi giá mới áp. Không phải sửa gì thêm.
- **Số khác (vd 15 hoặc 60):** đây chỉ là cài đặt `billing.price_increase_notice_days`. Câu lỗi `notice` và gợi ý trên bảng đã đọc số từ biến, nên chỉ đổi mặc định. Nếu chọn trên 30 thì khách trả năm vẫn đúng, vì giá chỉ đổi lúc gia hạn.
- Cần biết thêm (không chặn): có cần báo lần hai (vd 7 ngày trước khi gia hạn) không. Mặc định không.

**(b) WHMCS hiện có xuất hóa đơn điện tử đúng quy định không, qua nhà cung cấp nào?**
Tra cứu 08/12, nguồn chính thức chưa mở được:
- Nghị định 254/2026/NĐ-CP ban hành 30/06/2026, hiệu lực 01/07/2026, thay Nghị định 123/2020 (đã sửa bởi 70/2025). Thông tư 91/2026/TT-BTC thay Thông tư 32/2025. Theo EY, ey.com/vi_vn, trang về NĐ 254/2026; văn bản gốc chưa đọc được (thuvienphapluat trả 403).
- Không tìm thấy module WHMCS nào nối hóa đơn điện tử Việt Nam. Module e-invoice duy nhất trên marketplace là chuẩn ZUGFeRD của Đức.
Hai nhánh:
- **Nếu WHMCS đã xuất được, qua nhà cung cấp X:** PR8 chỉ đọc lại số và ký hiệu hóa đơn từ WHMCS (`EInvoiceIssuer` bản «qua cổng»), không gọi nhà cung cấp trực tiếp. Không cần thêm hợp đồng với ai.
- **Nếu không (khả năng cao theo tra cứu):** `EInvoiceIssuer` nối thẳng tới nhà cung cấp mà Bảo Sơn đang dùng cho hóa đơn hosting (VNPT, Viettel S-Invoice, MISA meInvoice, BKAV…), để giữ một dãy ký hiệu và một hợp đồng. Hóa đơn phát sinh ngay khi `ApplyPaidCheckout` áp dụng, idempotent theo ulid lần thu.
  - Nếu nhà cung cấp đó không có API công khai thì phương án dự phòng là SePay eInvoice API. API này có `reference_code` chống trùng (trả 409 khi trùng) và có sandbox.
  - Cần anh cho biết tên nhà cung cấp hiện tại.

**(c) Ký ngoại lệ RLS cho `subscriptions` và `billing_checkouts`** (bảng có `site_id`, không có RLS; xem §2.2 e)?
- **Ký (khuyến nghị):** làm như §2.2 e. Bảng chỉ ghi qua Action nền tảng, và có arch test cấm đọc trực tiếp ngoài module Billing.
- **Không ký:** đưa `site_id` sang một bảng nối có RLS. An toàn ngang, nhưng mọi danh sách của console phải join thêm một bảng và cần hàm definer cho webhook.

**(d) Bỏ việc «đồng bộ danh mục và giá» sang WHMCS?** Brief yêu cầu việc này; đề xuất bỏ (§6).
- Danh mục API WHMCS (developers.whmcs.com/api/api-index, đọc 08/12) chỉ có `AddProduct`, không có lệnh sửa giá sản phẩm. Mỗi hóa đơn đã mang sẵn dòng tiền cụ thể.
- **Đồng ý (khuyến nghị):** không cần thêm gì.
- **Vẫn muốn WHMCS hiển thị giá:** nhân viên nhập tay giá trong WHMCS, chỉ để tham khảo. Ứng dụng không bao giờ đọc giá từ WHMCS.

**Cần kế toán hoặc tư vấn thuế xác nhận** (không chặn schema, vì thuế suất lưu theo từng mức giá):
- Thuê bao website có thuộc «dịch vụ phần mềm» không chịu thuế (Luật 48/2024 Điều 5 khoản 21) không, hay chịu 10% như hosting (owner 06/12)?
- Mức 8% có áp tới 31/12/2026 không?
- Hóa đơn có mã hay không mã? Thời hạn lưu trữ?

---

## Phụ lục — nguồn dữ kiện

Bản gom dữ kiện có dẫn `file:dòng` (thư mục `plans/` cục bộ, không đưa lên repo):
- `council-1312-docs-facts.md`
- `council-1312-code-facts.md`
- `council-1312-canvas-facts.md`
- `council-1312-einvoice-whmcs-facts.md`

Ký hiệu bảng canvas dùng trong văn bản này:
- G = `c-gia-va-ban-hang`
- P = `c-bang-gia-cong-khai`
- S = `30-goi-tinh-nang`
- A = `c-dieu-phoi-ai`
- H = `c-han-ngach-ai-va-mua-them`

---

## 12. Bổ sung sau audit 08/12/2026 (giá tính trên đầu tính năng — owner chốt cùng ngày)

> Số tiền ghi trong §12 là bản chụp chiều/tối 08/12 và một số đã đổi (ví dụ Duyệt nhiều cấp, +1 ngôn ngữ). Giá hiện hành chỉ ở product-direction §4; chỗ nào §12 khác §13 thì §13 thắng.

Đề xuất ở trên viết trước quyết định «giá tính trên đầu tính năng» (product-direction §4, PR #1334, canvas 1796718731-c683). Các mục dưới đây **thay** chỗ tương ứng; phần còn lại giữ nguyên.

**12.1 Thành phần gói (bổ sung §2.2).** Gói theo ngành = 1 nền website + tính năng × số lượng. Thêm bảng D6:

| Cột | Kiểu | Ghi chú |
|---|---|---|
| `id` | bigint identity | |
| `plan_item_id` | FK `billing_items` (kind=`plan`) CASCADE | |
| `feature_item_id` | FK `billing_items` (kind=`feature`) RESTRICT | |
| `qty` | smallint CHECK 1..20 | ví dụ +3 ngôn ngữ |
| UNIQUE `(plan_item_id, feature_item_id)` | | index đầu bằng `feature_item_id` cho đường xóa (§3.1) |

- `plan_features` của gói **được sinh** từ thành phần (cộng `value × qty` của `billing_item_grants` cho khóa giới hạn, OR cho khóa bật/tắt, grant trên dòng gói thắng — §2.2 a2) bởi Action `SavePlanComposition`, trong cùng giao dịch. Không sửa `plan_features` của gói tay.
- AI kèm gói: thêm cột `ai_words_monthly`, `ai_images_monthly` (int CHECK ≥ 0) trên dòng `billing_items` kind=`plan`; cộng dồn vào `ai.words_monthly` ở cấp tài khoản như §3.
- Tính năng bật/tắt (Tin tức, Duyệt nhiều cấp…) cũng là `kind='feature'`; khóa nó cấp nằm ở `billing_item_grants` (§13.10). Mục nội dung dùng `content_sections`/chuyên mục + mẫu của `post` — **không** thêm `entries.type`.

**12.2 Luật giá gói (thay §4 phần «Gói»).**
- `SchedulePrice` cho gói chặn khi `price_vnd ≥ Σ giá lẻ hiện hành của thành phần` (gói phải rẻ hơn mua lẻ) và cảnh báo khi ưu đãi ngoài 10–35%.
- **Giá sàn gói = (Σ chi phí biên các tính năng × qty + giá vốn AI kèm gói × 1,5)**, không nhân (1 + VAT) vì giá niêm yết chưa gồm thuế (§12.11). Không còn «÷ (1 − lãi tối thiểu)» cho cả gói: owner 08/12 bỏ tỷ lệ lãi cố định cho phần nhà tự làm.
- **Gói AI:** sàn = giá vốn tệ nhất × 1,5 (giá chưa thuế, §12.11) (lãi ≥ 50% trên vốn), mục tiêu × 1,7–2. Bỏ «÷ (1 − 70%/60%)»: công thức đó là sàn cao hơn quyết định của owner, sẽ chặn việc hạ giá hợp lệ.
- **Tính năng lẻ:** sàn = chi phí biên (giá chưa thuế, §12.11).
- Chi phí biên theo tính năng lưu ở `billing_item_costs` như §4 đã đề xuất.

**12.3 Khóa FeatureRegistry.** Dùng lại `locales.extra` (mua thêm ngôn ngữ), `ai.words_monthly`, `module.catalog`, `module.contacts`. Khóa mới đề xuất: `site.pages_max`, `sections.{news,services,projects,jobs,documents}`, `forms.attachments`, `contact.floating`, `contact.chat`, `tracking.integrations`. **`forms.attachments` khóa một tính năng đã chạy** (ô tệp trong biểu mẫu, 23/11): migration phải đặt `site_features` = true cho mọi website đang có biểu mẫu chứa ô tệp trước khi khóa có hiệu lực (giữ quyền cho khách cũ).
- **Đã thêm ở PR 3 bước 3d (khuyến nghị 4–5 trên #1312):** `ai.images_monthly` (limit, khách, cộng dồn, mặc định 0); `site.pages_max` (limit, website, mặc định 1); `sections.{news,services,projects,jobs,documents}`, `module.catalog`, `module.contacts`, `contact.floating`, `tracking.integrations` (công tắc, website, mặc định tắt). Chỉ khai báo: chưa mã nào đọc, trừ `module.catalog`, `site.pages_max` và năm khóa `sections.*`: phần ghi đọc qua `PlanWrites`, sau công tắc mã `config/tenancy.php` `writes_by_plan` (đang tắt, bật sau bản phát hành chạy lại lệnh giữ quyền `billing:keep-existing-features` với `--key=` cho cả bảy khóa: `module.catalog`, `site.pages_max`, `sections.news`, `sections.services`, `sections.projects`, `sections.jobs`, `sections.documents`). Khi bật: gói không có Sản phẩm thì sản phẩm giữ nguyên, chỉ xem, chuyển vào Thùng rác và xóa vĩnh viễn được; đủ số trang riêng thì không thêm trang mới, trang đã có giữ nguyên và vẫn sửa được; gói không có một mục nội dung thì bài trong mục giữ nguyên, chỉ xem, gỡ khỏi website, chuyển sang mục khác, chuyển vào Thùng rác và xóa vĩnh viễn được, không thêm, sửa, đăng hay khôi phục (`SectionWrites`); bài hoặc sản phẩm lỡ chuyển vào Thùng rác thì trong 10 phút vẫn lấy lại được, đúng trạng thái cũ (`PlanWrites::UNDO_MINUTES`) (bài hẹn giờ từ trước đến giờ thì về bản nháp và báo người viết; website vẫn hiện bài đã đăng, phần ẩn chưa làm). Mục nào thuộc khóa nào do mã mục (`content_sections.key`) quyết định, không do tên hay đường dẫn; mục có mã khác không bị giới hạn. Trang riêng tính cả Thùng rác, không tính Trang chủ, trang Liên hệ của website và 10 trang pháp lý đầu tiên (`PageCap`). Khách cũ giữ quyền đang dùng: lệnh một lần `billing:keep-existing-features` ghi bật / `site.pages_max` = 999.999.999 cho mọi gói chưa dựng từ danh mục và ghi đè website cho website không có gói (lý do trong lịch sử khách). Lệnh `billing:rederive-plans` dựng lại bảng các gói đã dựng từ danh mục. Chưa thêm: `sections.legal_documents` (sắp có, COUNCIL riêng), `forms.cv` (COUNCIL riêng), `trial.*` và `seo.indexable` (bước 3f). Vì vậy gói «Dùng thử» vẫn bị từ chối khi dựng (các khóa `trial.*`, `seo.indexable`) cho tới 3f.
- **Đã thêm ở PR 3 bước 3e (phương án B của câu 6 trên #1312):** `forms.attachments` (công tắc, website, mặc định tắt) — khóa đầu tiên có mã kiểm. Việc kiểm nằm sau công tắc mã `config/forms.php` `attachments_by_plan` (không đọc từ env): bản phát hành đưa khóa vào (bản 32) để công tắc tắt, mọi website nhận bản vẽ và ảnh như trước; **công tắc đã bật** (PR bật công tắc, sau khi bản 32 với lần chạy giữ quyền dưới đây đã lên prod). Khi bật, khóa tắt thì ô «Tệp đính kèm» loại bản vẽ (`cad`) và ảnh (`img`) không hiện và không nhận trên website; ô đã có giữ nguyên (ẩn, không xóa, như §12.10). Riêng việc **thêm** ô bản vẽ/ảnh mới trong «Biểu mẫu» (thêm ô, đổi ô sang loại nó chưa từng có, ô bản vẽ của mẫu «Báo giá», `SaveForm` với ô mới) theo khóa của gói ngay từ bản phát hành 3e, dù công tắc tắt (`FormFieldTypes::addableFileKinds`); ô website đã có giữ loại của nó. Vậy khi công tắc tắt không website nào được thêm miễn phí ô mà gói không cho. Loại `cv` vẫn chỉ do cấu hình nền tảng quyết (`config/forms.php` `file_kinds`). Không dùng migration (số 2116 để trống): `billing:keep-existing-features` thêm `forms.attachments` vào các khóa giữ quyền; với cờ `--in-use` (bản phát hành đưa khóa vào và bản phát hành bật công tắc, xem dưới), trước hết ghi bật làm giá trị riêng cho website (cả trong thùng rác) có biểu mẫu chứa ô tệp loại bản vẽ hoặc ảnh: lần chạy của bản 32 ghi cho mọi website như vậy dù ở gói nào; từ PR bật công tắc, lệnh chỉ ghi cho **website không gói** (không gói riêng, khách cũng không gói; đọc lại dưới khóa của khách), kể cả website đang giữ giá trị giữ quyền tạm của website không gói; giá trị này mang lý do riêng nên đổi gói không bỏ nó. Lần chạy không có cờ không cấp giá trị vĩnh viễn này. Gói «Doanh nghiệp + Sản phẩm» dựng được từ 3e.
  - **Bản phát hành đưa 3e vào đã kiểm việc thêm ô mới:** cho tới khi lần chạy giữ quyền sau reload xong, thêm ô bản vẽ/ảnh mới có thể bị từ chối (không mất dữ liệu, ô đã có vẫn nhận tệp). Sau bản đó, ba nhóm không thêm được ô bản vẽ/ảnh mới cho tới khi staff gán gói có khóa hoặc đặt giá trị cho website (cố ý, trạng thái cũ): website mới của khách không gói, khách trên gói làm tay tạo sau bản phát hành, khách bị chuyển về «không gói». Website và dữ liệu đã có không bị ảnh hưởng.
  - **Bản phát hành bật `attachments_by_plan` phải chạy `billing:keep-existing-features --in-use --key=forms.attachments` hai lần: là ONEOFFS_PRE (trước reload) và lại sau reload.** Lý do: trong lúc công tắc tắt, website không gói có thể đã thêm ô bản vẽ/ảnh dưới giá trị giữ quyền tạm (3d); giá trị đó mất khi khách mua gói, nên phải chuyển thành giá trị riêng, rồi chạy lại để phủ những gì thêm trong lúc chạy. **Luật cấp (hàng rào):** lượt `--in-use` chỉ cấp giá trị vĩnh viễn cho website **không gói** đang có ô bản vẽ/ảnh (chưa có giá trị, hoặc chỉ có giá trị giữ quyền tạm — giá trị đó được nhận làm của website). Website đang ở một gói, dù gói cấp khóa hay không, không nhận gì: ô thêm nhờ gói vẫn do gói quyết, hạ xuống gói không có khóa thì ô bị ẩn (không xóa), về lại gói có khóa thì hiện lại. Giá trị vĩnh viễn bản 32 đã ghi giữ nguyên. Chạy lại không ghi thêm (bản xem trước về 0).
  - **Cửa sổ rủi ro và cổng của bản phát hành:** worker khởi động lại sau 500 yêu cầu chạy mã mới trước reload, nên từ lúc có mã mới đã kiểm khóa. Hôm nay mọi website có ô bản vẽ/ảnh đều đọc được khóa là bật (giá trị vĩnh viễn, giá trị giữ quyền tạm của website không gói, gói cũ có khóa từ bản 32, gói có khóa), trừ website đã đổi sang gói không có khóa, website không gói chưa có giá trị, hoặc staff đặt tắt: chỉ nhóm này mất ô khi bật (website không gói chưa có giá trị chỉ mất trong cửa sổ, tới khi lần chạy cho nó giá trị; các website khác của nhóm mất luôn). Lần chạy trước reload không che cửa sổ cho ai khác: nó chỉ chuyển giá trị tạm thành vĩnh viễn trước khi khách mua gói làm mất giá trị tạm. Release file phải đếm nhóm này và dừng nếu khác 0 ở bước 0 và bước 3, rồi kiểm lại sau cả hai lần chạy: `ATTACH_AT_RISK_SQL` = số website (cả thùng rác) có ô tệp không phải `cv` mà `coalesce(giá trị riêng, giá trị của gói coalesce(s.plan_id, t.plan_id))` khác `true`, kỳ vọng 0; sau mỗi lần chạy thêm số website không gói có ô bản vẽ/ảnh chưa có giá trị vĩnh viễn, kỳ vọng 0. Khác 0 thì liệt kê và quyết từng website (staff đặt giá trị kèm lý do, hoặc owner chấp nhận ẩn), không nới lượt `--in-use`. Không cần mã đọc tạm cho phép ô cũ.
  - Website dùng thử chuyển lên gói biz hoặc lpk: gói Dùng thử (từ 3f) có cùng thành phần với gói ind nên cấp `forms.attachments` (cùng `module.catalog`, `sections.documents`), còn biz và lpk không cấp. Website dùng thử có khóa nhờ gói nên hàng rào không cấp giá trị vĩnh viễn: lên biz/lpk thì ô bản vẽ/ảnh đã thêm bị ẩn (không xóa), như sản phẩm của `module.catalog`; xem trước đổi gói hiện khóa này từ bật sang tắt; lên ind/shop thì giữ; muốn giữ trên biz/lpk thì mua thêm tính năng `feature.rfq`. Cấp vĩnh viễn cho website dùng thử sẽ biến gói miễn phí thành đường lấy tính năng trả tiền.
  - Ghi đè giữ quyền của website không gói chỉ sống tới khi khách có gói: khi khách đang không gói được đặt lên một gói (`ChangeCustomerPlan`), mọi ghi đè giữ quyền của các website của khách (dòng lịch sử mới nhất của khóa đó mang lý do giữ quyền, giá trị chưa đổi) bị bỏ trong cùng giao dịch, mỗi giá trị một dòng lịch sử, để gói mua quyết định. Ghi đè staff đặt tay (lý do khác, hoặc đặt sau) ở lại.
  - **Bản phát hành đầu tiên bắt đầu kiểm (enforce) một khóa trong số này phải chạy lại `billing:keep-existing-features` (giới hạn bằng `--key=` các khóa nó bắt đầu kiểm) như ONEOFF riêng của bản đó**, trước khi mã kiểm khóa chạy. Lần chạy đầu không phủ những gì đến sau nó: gói làm tay tạo sau bản phát hành thêm các khóa, website mới của khách không gói (`ProvisionSite`), khách bị staff chuyển về «không gói». Release file của bản đó phải ghi rõ ai **cố ý bị loại**: khách trên gói dựng từ danh mục (nhận giá trị danh mục, lệnh không chạm), và `ai.images_monthly` (không giữ, mặc định 0).
  - **Mọi lượt `--in-use` sau này (khóa mới có mã kiểm) dùng lại bộ cổng của bản phát hành 34** (`scripts/deploy/releases/8d0c2b1d-f451e513.sh`, các biến `ATTACH_*`), không viết lại từ đầu:
    - trước migrate (`release_check`):
      - website sẽ mất ô mà chưa ai quyết = 0. Staff đặt tắt, có người ghi trong dòng lịch sử mới nhất của đúng website và khóa đó, được xem là đã quyết và chỉ in ra kèm danh sách;
      - khe hở «ô thêm khi còn gói, rồi khách bị chuyển về không gói» = 0, đếm bằng `created_at` của ô so với lần đổi về «không gói» gần nhất;
      - gói làm tay thiếu khóa mà `--key` sẽ bật = 0;
    - sau mỗi lượt: website không gói chưa có giá trị vĩnh viễn = 0 (chạy lại lượt đó một lần trước khi dừng).

    Bài học của bản 34: bước «staff đặt tắt để từ chối» phải được cổng tính là đã quyết, nếu không cổng không bao giờ về 0.
- **Đã thêm ở PR 3 bước 3f (§12.9, §12.12):** `seo.indexable` (công tắc, website, mặc định **bật**), `trial.entries_max`, `trial.products_max`, `trial.form_submissions_monthly` (giới hạn, website, mặc định 999.999.999 = không giới hạn), `trial.ads_after_days` (giới hạn, website, mặc định 999.999.999 = không bao giờ hiện quảng cáo; số nhỏ hơn là ít hơn cho khách như mọi giới hạn), `trial.footer_notice`, `trial.readonly` (công tắc, website, mặc định tắt). Chỉ khai báo: chưa mã nào đọc, nên website dùng thử chưa bị gắn noindex (trang, robots.txt, sitemap vẫn theo cài đặt «Cho Google tìm thấy website» của website). Khác luật 3d: chỉ gói Dùng thử cấp các khóa này, nên mặc định của mỗi khóa là điều mọi website đang có hôm nay; gói cũ, gói dựng từ danh mục và website không gói giữ nguyên câu trả lời mà không cần ghi gì, `billing:keep-existing-features` không thêm khóa nào. Gói «Dùng thử» dựng được từ 3f; `billing:rederive-plans` ghi bảng của nó khi chưa ai ở trên gói. `trial.readonly` và `trial.footer_notice` mang thuộc tính `restricts` của FeatureRegistry: bật mới là bớt quyền của khách, nên `PlanComposition::lost()` (rederive từ chối bật chúng trên gói đang có khách, cho phép tắt), xem trước đổi gói (bật = «Mất», tắt = «Thêm») và cảnh báo hạ mức của hộp «Ghi đè» website đều tính theo chiều ngược; dòng tóm tắt của thẻ gói ở «Gói & tính năng» bỏ qua bảy khóa này cho tới khi owner có chữ cho chúng (hàng 154), bảng tính năng vẫn liệt kê chúng. **Khóa 3f không cần lần chạy giữ quyền nào**, kể cả ở bản phát hành đầu tiên kiểm một khóa 3f: `billing:keep-existing-features` không giữ khóa 3f (`--key=` với khóa 3f báo «Not a kept key»), quy tắc chạy lại ở trên chỉ áp cho khóa 3d/3e. Mã đọc `trial.ads_after_days` phải coi 999.999.999 là «không bao giờ», không cộng số ngày đó vào `sites.created_at` (tràn ngày). Trước khi mã đầu tiên đọc `trial.readonly` hoặc `trial.footer_notice`: `PlanComposition::derive()` hiện gộp công tắc của các thành phần bằng phép OR, nên một thành phần (hay mục «có trong mọi gói») cấp khóa `restricts` sẽ áp hạn chế lên cả gói; bước đó phải chỉ nhận khóa `restricts` từ quyền riêng của gói (hôm nay chỉ gói Dùng thử cấp chúng, màn giá không sửa được quyền cấp của mục, và `lost()` từ chối gói đang có khách).
- **Đọc giới hạn dùng thử (13/12/2026, #1312):** `TrialRules` (Tenancy) đọc các khóa qua Entitlement cho website đang mở. Trang và bài viết (`trial.entries_max`), sản phẩm (`trial.products_max`): lần lưu đầu của trình soạn và «Nhân bản» bị từ chối khi đã đủ, đếm cả Thùng rác (như dung lượng media); website đã có nhiều hơn (gói trả tiền quay về dùng thử) giữ nguyên, chỉ không thêm mới. Dung lượng (`media.storage_mb`): website dùng thử bị từ chối tải lên quá phần còn lại dù công tắc nền tảng `media.storage_enforce` đang tắt. Tài khoản (`users.max`): `SiteHeadcount` như mọi gói. `seo.indexable` tắt: mọi trang `noindex`, robots.txt đóng, không có sitemap, cài đặt «Cho Google tìm thấy website» của website giữ nguyên (đọc cùng một truy vấn cài đặt, không thêm truy vấn). `adsFrom()` = `sites.created_at` + `trial.ads_after_days`, 999.999.999 (hay số ngày quá mọi lịch) là «không bao giờ»; khối quảng cáo đứng trên chân trang website từ ngày đó (`TrialNotices`; công tắc và địa chỉ: `config/signup.php`, `trial_ad`). `PlanComposition::derive()` chỉ nhận khóa `restricts` từ quyền riêng của gói. Khách liên hệ (`trial.form_submissions_monthly`, #1821): quá giới hạn trong tháng, khách liên hệ vẫn được lưu và hiện trong «Khách liên hệ», chỉ thư báo cho chủ website không gửi; tháng tính theo múi giờ của website, đếm cả Thùng rác, không đếm thư rác; lúc gửi, thư báo của website dùng thử chỉ đến email đã xác minh của thành viên website (`TrialLeadMails`, `NotifyRecipients`); thông báo trong trang quản trị chờ owner thiết kế (canvas-request #1820). `trial.footer_notice`: dòng «Đang dùng thử website từ …» ở cuối chân trang (`TrialNotices`). Chưa đọc: `trial.readonly`.

**12.4 Mục §10 đã xử lý trên canvas (1796716836 → 1796718731).**
- Mỗi gói một website: `sites.max = 1` cho 6 gói ngành; bảng 30 và «Hạn ngạch AI» đổi chữ «gói thuộc khách hàng» thành «mỗi website một gói»; nút «Tạo website mới» báo cần chọn gói riêng.
- ~~Gói Miễn phí: công khai khi gắn tên miền riêng…~~ Đã thay bởi §12.9: gói Dùng thử chạy trên tên miền con, `custom_domains.max = 0`, noindex, quảng cáo nền tảng từ ngày 16; muốn gắn tên miền riêng thì mua gói.
- Tên miền chuyển hướng ghi trong nền website; ba dịch vụ thu một lần và gói Đại lý có trên «Giá tính năng» và `/bang-gia` (báo giá riêng). Gói Tổ chức = gói «Hiệp hội · tổ chức».
- Tên gói: sáu gói ngành, product-direction §4 đã cập nhật (#1334).
- Toast «đã gửi sang cổng thanh toán» đã bỏ; ghi chú nói rõ cổng chỉ thu tiền và xuất hóa đơn.
- «Cho khách tự xuất dữ liệu» trên bảng 30: thành «Mọi gói», không còn công tắc.
- «3–6 dòng» → «3–12 dòng»; chú thích «lãi ≥ 30%» trong ai-quota.js đổi theo quy tắc mới.
- Còn lại cho owner: luồng «Tạo website mới» khi website thứ hai cần gói riêng (màn chọn gói lúc tạo) chưa có bảng.

**12.5 Kiểm chứng dữ kiện pháp lý (08/12).**
- Nghị định 254/2026/NĐ-CP ngày 30/6/2026, hiệu lực 01/7/2026, thay NĐ 123/2020 và NĐ 70/2025: khớp EY, Crowe, MISA và công văn 4831/CT-CS của Cục Thuế (qua thuvienphapluat). Vẫn nên đọc văn bản gốc trước khi viết `EInvoiceIssuer`.
- Luật Thuế GTGT 48/2024, Điều 5 khoản 21 (không chịu thuế) có nhắc sản phẩm và dịch vụ phần mềm theo nhiều nguồn; việc **thuê bao website SaaS có thuộc «dịch vụ phần mềm» hay là dịch vụ lưu trữ chịu 10%** vẫn phải kế toán/cơ quan thuế xác nhận. Canvas đang ghi 10% (owner 06/12: tính như hosting); `tax_code` theo từng giá giữ được cả hai khả năng.

**12.6 Tiện ích miễn phí ở mọi gói (owner 08/12, sau §12.1).**
- Tích hợp & theo dõi, biểu mẫu + hộp thư, nút liên hệ nổi, SEO, xuất dữ liệu là mặt hàng `kind='feature'` có giá 0 và cờ `is_included_everywhere`.
- `SavePlanComposition` cấp các khóa này cho **mọi** gói, kể cả Dùng thử: `tracking.integrations`, `module.contacts`, `contact.floating`. Không tính vào «tổng giá lẻ», nhưng có tính vào giá sàn qua chi phí biên. Riêng `tracking.integrations`: gói Dùng thử tự ghi `false` trong quyền riêng của gói (`trial_overrides` của `billing-catalog.json`, thắng mục «có trong mọi gói»), vì mã nhúng/theo dõi chỉ mở ở gói trả phí (§12.12, #1758). Tắt khóa này thì không bật, lưu, thử hay in công cụ theo dõi hay «Mã nhúng thêm» nào và không gửi khách liên hệ sang công cụ nào; công cụ và mã nhúng đã lưu được giữ nguyên (chỉ được tắt), đúng luật hạ gói §12.10. Cài đặt đã seed trước: `billing:fill-catalog-defaults` thêm quyền riêng này cho mục gói Dùng thử (chỉ khóa trong `TRIAL_GRANTS`, không đụng khóa đã có), rồi `billing:rederive-plans --lower=tracking.integrations` ghi lại bảng gói kể cả khi đã có khách (`--lower` chỉ nhận khóa trong `RederivePlans::LOWERABLE`).
- Gói chỉ có một nền website (Landing bán hàng 129k) được phép bán **đúng** giá nền: luật «rẻ hơn tổng giá lẻ» bỏ qua khi thành phần chỉ có một dòng nền.
- Tính năng sắp có mới: `module.orders` (Giỏ hàng & đơn hàng, 149k) và `orders.coupons` (Mã giảm giá, 39k) cho gói «Cửa hàng trực tuyến» 479k. Gói có tính năng `is_coming_soon` thì không mở bán (`is_sold` không bật được) cho tới khi tính năng có.
- Bảng giá hiện hành: product-direction §4 (PR #1338).

**12.7 Owner trả lời §11 (08/12/2026) — thay phần tương ứng ở trên.**
- **(a) Báo trước 15 ngày** khi tăng giá cho khách đang dùng. Là cài đặt nền tảng (mặc định 15), `SchedulePrice` đọc từ đó.
- **(b) Hóa đơn điện tử:** WHMCS chưa xuất; Bảo Sơn đang xuất tay qua **Bkav eHoadon**. `EInvoiceIssuer` giai đoạn 1 = `ManualBkavIssuer`: mỗi lần thu đã xác nhận sinh một **yêu cầu xuất hóa đơn** (người mua, MST, dòng hàng, VAT 10%, mã đơn) trong hàng đợi của nhân viên thanh toán; nhân viên xuất trên Bkav rồi nhập **số hóa đơn + mã tra cứu** vào ứng dụng (ghi Audit), ứng dụng email cho khách. Giai đoạn 2: `BkavEInvoiceIssuer` gọi API của Bkav (cần owner xin tài liệu tích hợp từ Bkav).
- **(c) Ngoại lệ RLS — owner đã ký ngày 08/12/2026 (16:11), theo mẫu `audit_logs`.** `subscriptions` và `billing_checkouts` là dữ liệu của **nền tảng về khách** (như `audit_logs`, `plans`, `sites`): bảng D6, không RLS, `site_id` chỉ để tham chiếu. Bù bằng: (1) chỉ module Billing đọc/ghi, arch test cấm mọi module khác và mọi Livewire phía website truy vấn trực tiếp; (2) màn «Gói của tôi» phía website đọc qua một Action lọc `site_id = website hiện tại` + Policy, có test chéo hai website; (3) không có endpoint nào nhận id thô (dùng `ulid`/mã đơn). Phương án loại: thêm «chế độ nền tảng» bỏ qua RLS bằng một biến phiên (tạo một cửa sau dùng chung cho mọi bảng); tách bảng nối có RLS (thêm join mà không thêm an toàn, vì console vẫn phải đọc chéo).
- **(d) Không đồng bộ gì với WHMCS.** WHMCS quản lý độc lập; sau này Bảo Sơn làm công cụ thay WHMCS. `BillingGateway` giai đoạn 1 = `SelfGateway`: chuyển khoản / VietQR với nội dung là mã đơn, nhân viên xác nhận «đã nhận tiền» trong ứng dụng (Action có Audit, idempotent). Bỏ webhook WHMCS khỏi kế hoạch PR; `billing_accounts.gateway` giữ CHECK (`whmcs`,`self`) để thay cổng sau không đổi schema.
- **Thuế:** VAT **10%** (owner 08/12). `tax_code='vat'`, `vat_rate_bp=1000` mặc định; vẫn lưu theo từng giá.
- **Màn «Tạo website mới · chọn gói»** đã có trên canvas (1796720885-bb79): 3 bước (website mới → chọn gói + tính năng thêm → xác nhận và thanh toán), gợi ý gói theo lĩnh vực, tự gợi ý gói rẻ hơn khi mua lẻ vượt giá gói, chưa trả sau 7 ngày thì về gói Dùng thử, giữ dữ liệu.

**12.8 Gói tùy chỉnh (owner 08/12/2026 chiều) — COUNCIL, chờ owner duyệt phần lược đồ.**
- **Luật giá** (canvas `ai-quota.js › PRICING.quote`, cùng một hàm cho màn «Tạo website mới · chọn gói» và bảng giá):
  - Bậc giảm theo số việc chọn (không tính thêm trang / tên miền / dung lượng; mỗi ngôn ngữ = 1 việc): 2 → 5%, 3 → 8%, 5 → 12%, ≥ 7 → 15%. Luôn thấp hơn ưu đãi gói chọn sẵn (18–24%).
  - Giá = min(Σ giá lẻ × (1 − bậc), min trên các gói chọn sẵn nằm trọn trong lựa chọn của (giá gói + phần thêm × (1 − bậc của phần thêm))); trùng đúng một gói → giá gói.
  - Làm tròn XUỐNG tới số tận cùng 9.000 ₫. Không thấp hơn giá sàn §12.2. Kiểm 4.000 cấu hình ngẫu nhiên: 100% tận cùng 9.000, không vượt giá lẻ, lãi gộp thấp nhất 79%.
  - AI kèm: theo gói chọn sẵn được dùng để tính giá; không có thì 5.000 từ + 1.000/việc, 5 ảnh + 1/việc.
- **Máy chủ tự tính giá** (Action `QuoteSiteComposition`), không tin số tiền từ trình duyệt; mã đơn (billing_checkouts) lưu bản chụp thành phần + giá đã tính + phiên bản bảng giá.
- **Lược đồ đề xuất:** `site_subscription_items (id, site_subscription_id FK CASCADE, feature_item_id FK RESTRICT, qty smallint CHECK 1..20, site_id + RLS)` — thành phần thực tế của từng website, `site_features` sinh từ đây như `SavePlanComposition`. Bậc giảm lưu ở cấu hình nền tảng (D6) `billing.custom_tiers` để owner chỉnh qua lịch đổi giá §12.2 (báo trước 15 ngày).
- **Thêm/bớt việc khi website đang chạy:** giá mới = `quote(thành phần mới)`; thêm việc thu phần chênh theo số ngày còn lại của kỳ; bớt việc có hiệu lực từ kỳ sau. Chưa có màn hình cho việc này — chờ owner thiết kế.

**12.9 Gói Dùng thử (owner 08/12/2026, thay §12.7 phần tương ứng).** Phần cơ bản của «Website doanh nghiệp + Sản phẩm» dùng thật, phần nâng cao chỉ xem (owner 08/12 22:54, chi tiết §12.12); giới hạn: `media.storage_mb = 300`, `users.max = 2`, 1 ngôn ngữ, AI 2.000 từ · 2 ảnh. Chi phí tệ nhất ước ~50k/website/tháng → bắt buộc xác minh ~~SĐT~~ email (owner 12/12/2026 23:52: «Trước mắt dùng email OTP thay cho SMS OTP tốn kém»; một website dùng thử cho mỗi email đã xác minh, chặn email dùng một lần; luật «mỗi số điện thoại» chỉ áp dụng khi số được xác minh, hiện số chỉ được ghi lại), tạm dừng sau 60 ngày không đăng nhập, nút báo vi phạm. Tên miền con do nền tảng cấp, không thời hạn, `custom_domains.max = 0`. Khóa FeatureRegistry mới: `trial.ads_after_days` (limit, gói dùng thử = 15), `trial.footer_notice` (boolean), `seo.indexable` (boolean, mặc định true; gói dùng thử = false → `noindex` + loại khỏi sitemap). Mốc 15 ngày tính từ `sites.created_at` (timestamptz). Khối quảng cáo nền tảng: render phía máy chủ, không JS bên thứ ba, giữ chỗ cố định để CLS = 0, nằm trong ngân sách JS 30KB; nội dung quảng cáo do nền tảng quản lý ở cấu hình D6. **Chờ owner thiết kế** khối quảng cáo và dòng chân trang trên canvas. Điều khoản sử dụng phải ghi việc hiện quảng cáo trên website dùng thử (owner soạn). Giá (owner 08/12 tối): Duyệt nhiều cấp 299k, Nhóm quyền 499k — tùy chọn nâng cao, không nằm sẵn trong gói nào; Biểu mẫu hỏi giá 129k. Gói (owner 08/12 tối, bản cuối): một thang xếp tầng — Trang giới thiệu 129k → Website doanh nghiệp, tổ chức 299k → + Sản phẩm 499k (`parent: biz`) → + Đặt hàng 649k (`parent: ind`, sắp có) → + Thanh toán (sau). Ngôn ngữ, phân quyền, duyệt nhiều cấp, «Văn bản, quy định» (199k, `module.legal_documents`, sắp có), Tuyển dụng… là tiện ích chọn thêm.

**12.10 Khớp tiện ích với khóa quyền trên main (đối chiếu FeatureRegistry 08/12/2026).**
- `users.max` (đã chặn mời thành viên): nền một trang 2, nền nhiều trang 10 (= mặc định hiện tại, khách cũ không đổi), Dùng thử 2; tiện ích «Thêm 10 tài khoản quản trị» 99k/10 tài khoản.
- Ngôn ngữ mua thêm ghi vào `locales.extra` (registry: `plans => false`, chỉ là tiện ích), không cộng vào `locales.max` của gói.
- Duyệt một cấp không bị khóa (luồng chờ duyệt có sẵn); `workflow.editorial` chỉ khóa cấu hình duyệt nhiều bước (WorkflowSettings) = tiện ích Duyệt nhiều cấp. `rbac.custom_roles` + `rbac.category_scopes` = tiện ích Nhóm quyền.
- `permalinks.custom` (mặc định bật) và chuyển hướng nội bộ thuộc nhóm miễn phí; `redirects.external` vẫn tắt, chưa bán.
- **Hạ gói / bỏ tiện ích (chưa có luật, cần chốt):** đề xuất nội dung giữ nguyên nhưng ẩn khỏi website và chỉ đọc trong quản trị; tài khoản vượt `users.max` giữ quyền đọc, không mời thêm; ngôn ngữ bỏ đi chuyển sang nháp.
- Dịch vụ «Dựng website trọn gói» (thu một lần, báo giá theo khối lượng) đứng trước phí tháng; mốc owner: website làm một lần ~35 triệu.

**12.11 Owner 08/12/2026 23:21 — mọi giá niêm yết CHƯA gồm VAT (thay §12.7 «Thuế» và quyết định 06/12 «giá đã gồm VAT»).**
- `billing_item_prices.price_vnd` là giá **trước thuế**. Lần thu (`billing_checkouts`) lưu `net_vnd` = tổng giá trước thuế, `vat_vnd` = `round(net_vnd × vat_rate_bp / 10000)`, `amount_vnd` = `net_vnd + vat_vnd` (CHECK giữ nguyên). VietQR và hóa đơn lấy `amount_vnd`.
- Bảng giá, màn chọn gói, email báo giá ghi «chưa gồm 10% VAT»; màn xác nhận hiện 3 dòng: cộng trước VAT · VAT 10% · phải trả. JSON-LD `Offer` khai `priceSpecification.valueAddedTaxIncluded=false`.
- Giá sàn, lãi, so «gói rẻ hơn mua lẻ» đều tính trên giá trước thuế (không còn ÷ 1,1).
- Phần chênh khi nâng gói: tính trước thuế, rồi cộng thuế theo `vat_rate_bp` của giá gói mới.
- **Owner 08/12/2026 23:55 (kế toán):** dịch vụ thuê bao cloud tính **VAT 10%** → `tax_code='vat'`, `vat_rate_bp=1000` cho gói, tính năng mua thêm, gói AI. Vẫn lưu thuế suất theo từng dòng giá, nên nếu sau này có mặt hàng không chịu thuế chỉ đổi trên dòng đó.

**12.12 Dùng thử: cơ bản dùng thật, nâng cao chỉ xem (owner 08/12/2026 22:54, thay phần «đủ tính năng» ở §12.9).**
- Dùng thật: trang, tin tức, dịch vụ, dự án, sản phẩm (`trial.entries_max` 30, `trial.products_max` 30), biểu mẫu (`trial.form_submissions_monthly` 50), giao diện mẫu, logo, màu; 300 MB; 2 tài khoản; 1 ngôn ngữ.
- Chỉ xem, không lưu (`trial.readonly`): tên miền riêng, thêm ngôn ngữ, duyệt nhiều cấp, nhóm quyền, mã nhúng/theo dõi, chuyển hướng ngoài, nhập từ website cũ. Xuất dữ liệu vẫn mở.
- Chống lạm dụng: tên miền dùng thử khác tên miền thương hiệu (đăng ký Public Suffix List), 1 dùng thử / email đã xác minh (số điện thoại chưa xác minh thì chỉ được ghi lại, không chặn ai), không cho trường mật khẩu/thẻ trong biểu mẫu, nút báo vi phạm, noindex. Các khóa `trial.*` là ĐỀ XUẤT, chờ COUNCIL cùng #1312.

---

## 13. Audit 09/12/2026 (đối chiếu với product-direction §4 tới #1376, canvas 1796747008-ce57 và mã trên `main`)

**12.13 Owner duyệt toàn bộ mục A (08/12/2026 23:54).**
- PR này (đặc tả thanh toán) được merge.
- Issue #1381 (mục «Văn bản», bảng phụ `legal_document_details`, chặn trùng cơ quan + số hiệu + năm) được duyệt.
- **Dung lượng lưu trữ tính cả nội dung:** duyệt. Bộ đếm byte theo `site_id` cộng/trừ trong cùng giao dịch ghi + tổng `media.size`, reconcile hằng đêm (issue riêng).
- **Giới hạn dùng thử:** 30 bài, 30 sản phẩm, 50 lượt biểu mẫu/tháng (`trial.*`, §12.12).
- **Hạ gói / bỏ tiện ích (§12.10):** duyệt đúng đề xuất — nội dung giữ nguyên nhưng ẩn khỏi website và chỉ đọc trong quản trị; tài khoản vượt `users.max` giữ quyền đọc, không mời thêm; ngôn ngữ bỏ đi chuyển sang nháp. Không xóa dữ liệu.
- **Tách `forms.cv` khỏi `forms.attachments`:** duyệt (hồ sơ ứng tuyển là khóa riêng của tính năng Tuyển dụng).
- **Thiết kế giao diện riêng:** từ 4.990.000 ₫.


Hội đồng: DBA · Laravel · Thanh toán/kế toán · Bảo mật. Mỗi mục ghi: vấn đề → phương án chọn (lý do) → tiêu chí kiểm. Phương án bị loại ghi một dòng.

**13.1 Giá niêm yết CHƯA gồm VAT** (product-direction §4, owner 08/12 23:21: «mọi giá niêm yết (gói, tính năng, dịch vụ) CHƯA gồm 10% VAT — thay quyết định 06/12 và 08/12»; canvas G «Luật giá» và P JSON-LD đã theo).
- Chọn: `price_vnd` = giá niêm yết **chưa thuế**.
  - Tiền thuế = `round(Σ giá trước thuế cùng thuế suất × vat_rate_bp / 10000)`, làm tròn nửa lên, tính một lần cho mỗi thuế suất của lần thu (§12.11, §13.4.9). Phải trả = giá + thuế.
  - Trả năm: giá năm = `price_vnd × yearly_months`, rồi tính thuế trên tổng năm.
  - `billing_checkouts` giữ nguyên `net_vnd + vat_vnd = amount_vnd`. VietQR lấy `amount_vnd`.
  - Giá sàn và lãi tính trên giá chưa thuế (NETF = 1). Vì vậy bỏ «× (1 + VAT)» trong §12.2.
  - JSON-LD: `valueAddedTaxIncluded=false`.
- Loại:
  - Giữ giá gồm thuế rồi tách ngược: trái quyết định mới, và làm tròn ngược sinh lệch 1 đồng.
  - Lưu cả hai số: hai nguồn cho một giá.
- Kiểm: test tiền với 10%, 8%, 0% và `exempt` cho ra `net + vat = amount`; giá năm tính thuế một lần trên tổng; JSON-LD có `false`.

**13.2 Thu tiền giai đoạn 1 = `SelfGateway`** (owner (d) 08/12; §12.7). Phần WHMCS ở §6 và §8 không còn làm.
- Chọn: Action `ConfirmPayment(checkout_ulid, received_vnd, bank_ref)`, nhân viên bấm trong ứng dụng.
  - Cần quyền `platform.billing.manage`.
  - `received_vnd ≥ amount_vnd`, nếu không thì từ chối.
  - Nhân viên nhập bắt buộc **thời điểm nhận tiền** (giờ ghi có trên sao kê ngân hàng), ghi vào `paid_at`. Không được sau lúc này, không được trước phút mở đơn (khi chuyển khoản sang đơn khác thì tính phút mở của đơn sớm hơn). Mọi phép thử «trả trong hạn» (đổi gói còn hợp) so với thời điểm này, không so với lúc bấm xác nhận. `applied_at` vẫn là lúc áp dụng.
  - `bank_ref` được **chuẩn hóa** (bỏ khoảng trắng, viết hoa) rồi ghi vào `gateway_ref` **trong cùng câu cập nhật có điều kiện**: `UPDATE … SET status='paid', gateway_ref=?, received_vnd=?, paid_at=…, applied_at=now() WHERE id=? AND status IN ('open','expired') AND applied_at IS NULL`. Có UNIQUE `(gateway, gateway_ref)`: **một khoản chuyển không xác nhận được hai đơn**, và bấm lại với mã khác không ghi đè được đơn đã áp dụng.
  - Thêm cột `received_vnd` bigint NULL CHECK ≥ 0 trên `billing_checkouts`. Phần trả thừa (`received_vnd − amount_vnd`) hiện trong hàng đợi của nhân viên để hoàn, không tự cộng vào đâu.
  - Đơn `cancelled` mà khách vẫn chuyển tiền: từ chối xác nhận, ghi Audit và đưa vào hàng đợi «cần xử lý tay» (giai đoạn 1 chưa có `billing_events`). Hai khoản chuyển cho một đơn, hoặc một khoản cho hai đơn: nhân viên xử lý tay (hoàn tiền hoặc mở đơn mới), ứng dụng không tự tách hay gộp.
  - Ghi Audit; phần áp dụng (`ApplyPaidCheckout`) chạy như §13.4.7.
- `billing_events`, tệp hook WHMCS và `billing:reconcile` **hoãn sang giai đoạn 2**, khi có cổng tự động (biến động số dư ngân hàng hoặc công cụ thay WHMCS). Giai đoạn 1 không tạo bảng `billing_events` (YAGNI). Hợp đồng `BillingGateway` giữ nguyên để thay cổng không đổi schema.
- Loại:
  - Đối soát sao kê tự động ngay giai đoạn 1: cần hợp đồng với ngân hàng hoặc dịch vụ trung gian, chưa có quyết định.
  - Quyền riêng «xác nhận tiền»: chưa có yêu cầu tách người.
- Kiểm:
  - cùng `bank_ref` cho hai đơn thì lần thứ hai bị từ chối, kể cả khi gõ khác khoảng trắng hoặc chữ hoa/thường;
  - bấm lại với mã khác trên đơn đã áp dụng không đổi `gateway_ref`;
  - nhận thiếu bị từ chối;
  - bấm hai lần chỉ áp dụng một lần (test Concurrency);
  - người không có quyền nhận 403.

**13.3 Hóa đơn điện tử giai đoạn 1 = hàng đợi xuất tay qua Bkav** (§12.7 b). Bảng `einvoices` của §2.2 e làm luôn hàng đợi:
- `status` `requested → issued`;
- `provider_ref` **NULL** (chưa có khi mới tạo yêu cầu);
- thêm `kind` CHECK IN (`original`,`replacement`,`adjustment`) và `replaces_id` NULL FK tự trỏ RESTRICT, để xuất hóa đơn thay thế hoặc điều chỉnh. Partial UNIQUE `(checkout_id) WHERE kind='original'` thay cho UNIQUE `checkout_id`;
- thêm `issued_by` (FK users SET NULL), `lookup_code` varchar(40) NULL (giữ `lookup_url` NULL) và `buyer_snapshot` jsonb (tên, MST, địa chỉ, email lúc mua: chỉ dữ liệu hóa đơn bắt buộc);
- `number` và `lookup_code` do nhân viên nhập, ghi Audit; ứng dụng gửi email cho khách.
- Thời hạn giữ `buyer_snapshot`: theo design.md §27 (hóa đơn giữ 7 năm) cho tới khi kế toán xác nhận khác (§13.8 mục 4).
- Kiểm: mỗi lần thu đã trả có đúng một hóa đơn gốc; nhập số cho hóa đơn đã `issued` thì từ chối; hóa đơn thay thế phải trỏ tới một hóa đơn gốc đã `issued`.

**13.4 Sửa schema trong §12** (cùng bảng, không thêm ngoại lệ):
1. Bảng thành phần gói của §12.1 chưa có tên → **`billing_plan_items`** (khớp comment #1312).
2. §12.8 `site_subscription_items (… site_id + RLS)` sai hai chỗ:
   - tên bảng cha là `subscriptions`;
   - bảng cha đã miễn RLS (owner ký), nên bảng con có RLS thì console nền tảng đọc thành phần sẽ bị chặn (fail-closed khi không có ngữ cảnh website).
   → **`subscription_items (id, subscription_id FK CASCADE, feature_item_id FK RESTRICT, qty smallint CHECK 1..20)`**, UNIQUE `(subscription_id, feature_item_id)` (index này dẫn đầu bằng `subscription_id` cho đường xóa CASCADE, §3.1) và index `(feature_item_id)` cho kiểm RESTRICT; **không có `site_id`** (website suy từ bảng cha). Đây là bảng D6 thường như `plan_features`, nên không cần mở rộng ngoại lệ RLS đã ký.
3. AI kèm gói (§12.1): hai cột `ai_words_monthly`/`ai_images_monthly` trên `billing_items` là **đầu vào**; `plan_features` là đầu ra do `SavePlanComposition` sinh, nên chỉ có một nguồn. Khóa `ai.images_monthly` **chưa có** trong FeatureRegistry (trên main chỉ có `ai.words_monthly`): thêm ở PR Entitlement. (Đã thêm ở PR 3 bước 3d.)
4. Bậc giảm giá dùng một bảng chung thay cho cấu hình `billing.custom_tiers` của §12.8. Lý do: owner muốn đổi bậc qua lịch đổi giá có báo trước 15 ngày, mà cấu hình thì không có ngày hiệu lực hay lịch sử.
   - **`billing_discount_groups`** (D6, nhỏ): `key` citext PK (`custom_pack`, `content_updates`…), `min_order_qty` smallint NULL CHECK ≥ 1 («đặt tối thiểu 3 mục/lần», tính chung mọi mặt hàng trong nhóm), `created_at`.
   - `billing_items` thêm `discount_group` citext NULL FK `billing_discount_groups` RESTRICT: bài, sản phẩm và các phụ phí ngôn ngữ cùng nhóm `content_updates` nên «từ 10 mục» đếm chung.
   - **`billing_discount_rules`** (D6, chỉ thêm như `billing_item_prices`):
     - `id`, `group_key` FK `billing_discount_groups` RESTRICT;
     - `basis` CHECK IN (`task_count`,`quantity`,`commitment_months`,`cap`), `min_value` smallint CHECK ≥ 0, `discount_bp` smallint CHECK 0..5000;
     - `effective_from`, `apply_to`, `created_by`, `cancelled_at`, `created_at`.
     - Cách cộng, cố định trong Action `QuoteSiteComposition`/`QuoteOrder`: trong cùng `basis` lấy bậc cao nhất đạt được; giữa các `basis` thì cộng; dòng `basis='cap'` là trần của cả nhóm.
     - Ví dụ luật owner 23:15–23:18: `quantity` 10 → 500, `quantity` 30 → 1000, `commitment_months` 12 → 500, `cap` → 1500. Gói tùy chỉnh: `task_count` 2/3/5/7 → 500/800/1200/1500.
   - `subscriptions` thêm `commitment_months` smallint NULL CHECK BETWEEN 1 AND 36 và `commitment_ends_at` timestamptz NULL, để luật `commitment_months` có chỗ đọc.
   - **Phiên bản bảng giá:** bộ đếm `billing.catalog_version` (cài đặt nền tảng) tăng sau mỗi lần ghi giá hoặc luật; lần thu lưu số này (`pricing_version`).
   - Phụ phí ngôn ngữ (+ bản tiếng Anh, + bản Trung/Nhật/Hàn) là mặt hàng `service` riêng trong nhóm, không cần cột mới.
   - Loại:
     - cấu hình JSON: không có lịch và lịch sử;
     - mỗi loại giảm một bảng: chép logic lịch ba lần, cùng lý do loại ở §1;
     - trần ghi trên từng dòng luật: không rõ trần áp cho dòng nào.
   - Kiểm:
     - 35 mục + hợp đồng 12 tháng → 15% (10 + 5, đúng trần); 35 mục không hợp đồng → 10%;
     - đơn 2 mục trong nhóm `content_updates` bị từ chối;
     - đổi bậc làm tăng giá gia hạn của khách cũ thì phải báo trước 15 ngày;
     - lần thu ghi đúng `pricing_version`.
5. Bỏ CHECK «dịch vụ chỉ thu một lần» (§2.2 a), vì dịch vụ cập nhật nội dung có hợp đồng tháng. Đã sửa tại chỗ.
6. Tên miền và email Google (product-direction, owner 22:26): giai đoạn 1 là mặt hàng `is_quote_only`.
   - Tên miền ghi «theo bảng giá» và trỏ tới bảng giá chung của Bảo Sơn (cấu hình URL).
   - Email hiện giá «từ» và «trả theo năm»; bán qua yêu cầu liên hệ, nhân viên làm tay.
   - Không thêm chu kỳ «chỉ trả năm» vào schema cho tới khi bán thẳng trong ứng dụng (YAGNI).
7. Ghi `site_features` từ việc thu tiền:
   - `ApplyPaidCheckout` chạy trên host nền tảng (không có ngữ cảnh website), còn `site_features` có RLS.
   - Vì vậy phần ghi `*.extra` và `site_features` sinh từ `subscription_items` chạy trong `$tenancy->enter($siteId, …)`, đúng mẫu đang dùng ở `Admin/Support/SiteFeatures.php:68` → `OverrideSiteFeature`.
   - **Câu cập nhật có điều kiện (áp dụng đơn) và mọi lần ghi tính năng nằm trong CÙNG một closure của `enter()`.** Lý do: `enter()` không ném lỗi khi một câu lệnh bên trong hỏng; nó rollback, ghi cảnh báo rồi trả kết quả của closure như thường (`Tenancy.php`, chú thích đầu lớp và khối `catch (TenantTransactionAborted …)`). Nếu tách ra, đơn có thể đã «áp dụng» mà tính năng không được cấp. Closure trả cờ thành công; `ConfirmPayment` kiểm cờ, nếu sai thì báo lỗi cho nhân viên và đơn vẫn chưa áp dụng (bấm lại được).
   - Kiểm: test ghi tính năng sau xác nhận tiền, chạy với `tenancy.assert=strict`; test ép một câu ghi tính năng hỏng → đơn vẫn `applied_at IS NULL`, nhân viên thấy lỗi.
8. Giá sàn của gói tùy chỉnh:
   - product-direction ghi «lãi gộp sàn 60%»; canvas (`ai-quota.js` PRICING.quote) chỉ dùng sàn §12.2.
   - Chọn: **chặn** khi giá dưới sàn §12.2 **hoặc** lãi gộp dưới 60%. Lý do: «lãi gộp sàn 60%» là quyết định của owner (product-direction §4, đoạn Gói tùy chỉnh); không đổi quyết định đó thành cảnh báo. Lượt kiểm 4.000 cấu hình cho lãi thấp nhất 79%, nên luật này hiện không chặn cấu hình nào.
   - Canvas `ai-quota.js` PRICING.quote chưa có luật 60%: ghi ở §13.5.
   - **Đã làm ở PR 5 bước 5e** (`QuoteSiteComposition`, `QuoteOrder`; quyết định trên #1312, comment 7609948702 và 7610894304):
     - **Vai trò** = cột `billing_items.composition_role` (migration 2126): `base` là nền website (`lp`, `intro`; canvas `ai-quota.js`:184-185, :195-196), `task` là tính năng được đếm theo luật `units()` của canvas (`ai-quota.js`:373: mọi tính năng khách chọn, trừ nền và phần thêm dung lượng `pg10`, `dom`, `gb`, `usr`; mỗi ngôn ngữ thêm là một việc), `other` là phần còn lại (phần thêm dung lượng, tính năng có ở mọi gói). Ghi trong `billing-catalog.json` (`composition_role` từng tính năng, lý do ở `composition_role_rule`); seeder ghi khi cài mới; cài đặt cũ chạy lệnh một lần `billing:fill-catalog-defaults` (chỉ đổi `other` → giá trị trong json, giữ vai trò nhân viên đã đặt, chạy lại không đổi gì). Bậc giảm là các dòng `task_count` của nhóm `custom_pack`, áp cho cả thành phần.
     - **Đúng một nền:** thành phần không có nền, có hai nền, hoặc hai đơn vị của một nền bị từ chối (`one_base`, lời dễ hiểu), trước cả việc so với gói chọn sẵn.
     - **Bậc trong bản chụp:** `composition.discount_bp` ghi bậc của đường giá được chọn: đi qua gói thì là bậc của phần thêm trên gói (0 khi phần thêm không tới bậc nào), không phải bậc của đường giá lẻ.
     - **Cam kết:** `commitment_months` là 0/không có (không cam kết), hoặc đúng một bậc `commitment_months` (từ 1 tháng) mà nhóm của thành phần hoặc đơn có, tối đa 36; số khác bị từ chối (`invalid`). Danh mục seeder: gói tùy chỉnh chưa có bậc cam kết nào nên mọi cam kết > 0 bị từ chối; đơn đăng bài chỉ nhận 12 tháng. Bậc trên một cơ sở mà báo giá không đưa ra (như `commitment_months` khi không cam kết, hay `quantity` với gói tùy chỉnh) không bao giờ áp, kể cả bậc từ 0.
     - **Phiên bản bảng giá** tăng ở mọi lần ghi có thể đổi một báo giá, là dòng khóa cuối cùng: giá (`SchedulePrice`), giá vốn (`RecordItemCost`), thành phần gói (`SavePlanComposition`), sửa mặt hàng có thay đổi (`SaveItem`; tạo mới không tăng vì chưa có giá hay giá vốn), mở hoặc đóng bán một gói (`KeepPlanItemInStep`), bậc giảm, `billing:ai-costing` và lệnh một lần. Báo giá đọc lại khi phiên bản đổi giữa chừng.
     - **Giá vốn AI** = cài đặt nền tảng `billing` / `ai_costing` (số nguyên): `word_micro_vnd` 1 060 000 (1,06 ₫/từ; từ 1), `image_vnd` 2 115 (từ 1), `fee_multiplier_bp` 11 000 (× 1,1; từ 10 000 đến 30 000), AI kèm gói tùy chỉnh `base_words` 5 000 + `words_per_task` 1 000, `base_images` 5 + `images_per_task` 1 (canvas `ai-quota.js`:325, :358, :390). Seeder và lệnh một lần chỉ thêm khi chưa có; nhân viên đổi bằng `billing:ai-costing` (ghi Audit, tên `console`, nâng phiên bản bảng giá). Thiếu hoặc đọc không được → gói tùy chỉnh bị từ chối với lý do dễ hiểu; gói chọn sẵn vẫn bán.
     - **Giá** = max(tốt nhất, min(sàn làm tròn lên số tận cùng 9.000, giá lẻ làm tròn xuống)); «tốt nhất» như §12.8, AI kèm = lớn nhất của mặc định và AI của mọi gói chọn sẵn nằm trọn trong lựa chọn. **Từ chối** khi giá đó vẫn dưới sàn §12.2 (chi phí biên + AI × 1,5) **hoặc** lãi gộp dưới 60% với chi phí = chi phí biên + giá vốn AI (đã gồm phí × 1,1, không × 1,5). Hai luật khớp nhau: lãi ≥ 60% kéo theo giá ≥ sàn (chi phí + AI ≤ 0,4 × giá ⇒ chi phí + 1,5 × AI ≤ 0,6 × giá), nên sàn chỉ còn là lý do đọc được khi giá rất thấp; và việc nâng giá lên sàn của canvas hầu như không cứu được giá nào: giá bằng sàn có lãi chỉ khoảng 0,5 × AI ÷ giá, dưới 60% trừ khi phần làm tròn lên đủ lớn.
     - Chi phí biên gồm cả tính năng có ở mọi gói (như sàn của gói chọn sẵn, `CatalogPriceFloor`), canvas chỉ cộng tính năng khách chọn: số kiểm vì thế thấp hơn một chút. Lượt kiểm 4.000 cấu hình trên danh mục seeder (gói lpk/biz/ind mở bán): không cấu hình nào bị từ chối, 100% tận cùng 9.000, không vượt giá lẻ, lãi gộp thấp nhất ≈ 75% (canvas ghi 79%).
     - Gói tùy chỉnh chỉ trả theo tháng; trả năm là ưu đãi của gói chọn sẵn (`yearly_months`), trừ khi thành phần trùng đúng một gói.
     - Báo giá 5e chỉ dành cho bán mới hoặc đổi gói: mọi dòng giá và bậc đang hiệu lực đều áp cho khách mới, bất kể `apply_to`. Gia hạn không đi qua báo giá; luật gia hạn (giữ giá đang giữ trừ khi có dòng `renewal` mới hơn hiệu lực tại `current_period_end`; mặt hàng đã ngừng bán mới vẫn gia hạn; gói tùy chỉnh giữ số tiền đang giữ, không tính lại; không bao giờ tăng giá âm thầm) làm ở bước gia hạn (§5).

9. **Dòng của lần thu.** Một dòng `billing_checkouts` chỉ chứa được một mặt hàng, trong khi gói tùy chỉnh, đơn đăng bài và nâng gói có nhiều dòng. Thêm **`billing_checkout_lines`** (D6, chỉ thêm):
   - `id`, `checkout_id` FK CASCADE, `item_id` FK RESTRICT, `quantity` int CHECK > 0, `unit_price_vnd`, `discount_vnd`, `net_vnd`, `tax_code`, `vat_rate_bp`;
   - CHECK `net_vnd = unit_price_vnd × quantity − discount_vnd` và `net_vnd ≥ 0`;
   - index `(checkout_id, id)`.
   - **VAT tính một lần cho mỗi thuế suất** trên tổng `net_vnd` của các dòng cùng thuế suất (khớp §12.11 và mẫu hóa đơn GTGT ghi tiền thuế theo thuế suất); dòng không lưu tiền thuế riêng. Giai đoạn 1 nhân viên lập hóa đơn Bkav từ đúng các số này, nên số VietQR và hóa đơn khớp. Cách Bkav tự làm tròn khi nối API (giai đoạn 2): chưa kiểm, kiểm ở PR đó.
   - `billing_checkouts` giữ các cột tổng (`net_vnd`, `vat_vnd`, `amount_vnd`) làm bản chụp; bỏ `item_id`/`quantity`/`price_id` khỏi bảng đầu (chuyển xuống dòng). Thêm `pricing_version` và `composition` jsonb (bản chụp thành phần gói tùy chỉnh, chỉ để đối chiếu, không lọc theo).
   - Kiểm: `net_vnd` đầu = Σ dòng; đơn có dòng 10% và dòng `exempt` tính thuế riêng từng thuế suất; `net + vat = amount`.

**13.5 Canvas còn lệch** (đọc bản 1796747008-ce57 ngày 09/12, **cần owner sửa thiết kế**, phòng Design không tự sửa):
- `ai-quota.js`:155-160 `PLAN_FEATURES` còn bốn gói cũ free/basic/pro/ent với `sites.max` 1/3/8/20 (khối «ĐỀ XUẤT của thiết kế»).
- `c-gia-va-ban-hang` dòng ~385: «Giá sàn = chi phí biên … (đã gồm VAT)», trái với giá chưa VAT.
- `c-gia-va-ban-hang` ghi chú ~857-858: «giai đoạn đầu WHMCS» và «đồng bộ giá sang cổng», trái với câu (d).
- `ai-quota.js` PRICING.quote chưa chặn lãi gộp dưới 60% của gói tùy chỉnh (§13.4.8).
- Còn thiếu bảng thiết kế: khối quảng cáo và dòng chân trang của gói Dùng thử (§12.9); màn thêm/bớt việc khi website đang chạy (§12.8); màn «Thanh toán & hóa đơn» của khách và hàng đợi «xác nhận tiền / xuất hóa đơn» của nhân viên (§13.2, §13.3).

**13.6 Kế hoạch PR hiện hành** (thay §8; mỗi PR một việc; migration từ tầng kế tiếp trên `main`, expand-contract):

| PR | Nội dung | Tầng | Review |
|---|---|---|---|
| 1 | Danh mục: `billing_items` (+ `discount_group`, `is_included_everywhere`, cột AI, `parent_item_id`), `billing_item_grants`, `billing_discount_groups`, `billing_item_prices`, `billing_item_translations`, `billing_item_costs`, `billing_item_counters`, `billing_plan_items`, `billing_discount_rules`, `plans.is_free`; mặt hàng ban đầu cho các gói đang có (không chép giá, §13.10); seeder theo canvas | owner | Opus |
| 2 | Action danh mục, giá, bản dịch, thành phần gói (`SavePlanComposition`), `PriceFloor`, luật giảm giá; port màn «Giá & bán hàng» 1:1 | owner (tiền) | Opus + Fable |
| 3 | `sites.plan_id` (expand, ghi kép); Entitlement đọc theo website; AI cộng dồn; khóa mới (`ai.images_monthly`, `site.pages_max`, `sections.*`, `forms.attachments` giữ quyền cho khách đang dùng, khóa `trial.*` của §12.9 và §12.12); cột «Lý do» của #1274 | owner | Opus + Fable |
| 4 | `billing_accounts`, `subscriptions` (+ `commitment_months`), `subscription_items`, `billing_checkouts` (+ `received_vnd`, `pricing_version`), `billing_checkout_lines`, `einvoices`; hợp đồng `BillingGateway` + `EInvoiceIssuer`; danh sách loại trừ của `RlsCoverageTest` (ngoại lệ đã ký) + arch test chỉ module Billing chạm các bảng này. **Tiến độ:** 4a (`billing_accounts`, `subscriptions`, `subscription_items`, trigger kiểm, arch test `BillingMoneyTablesChokepointTest`, loại trừ `subscriptions`) — migration 2121; 4b (`billing_checkouts`, `billing_checkout_lines`, trigger kiểm trạng thái và dòng, trigger kiểm tổng lúc commit, loại trừ `billing_checkouts`) — migration 2122; 4c (`einvoices`, trigger kiểm hóa đơn: chỉ cho lần thu đã trả, thay thế hoặc điều chỉnh một hóa đơn đã xuất cùng lần thu, không nhập lại số của hóa đơn đã xuất) — migration 2123; 4d (hợp đồng `BillingGateway`, `EInvoiceIssuer`, giá trị `Shared\Billing` + `VatMath` cùng bộ số với trigger kiểm tổng, bản giả cho test, design.md §27 + ADR-24) — không migration | owner | Opus + Fable |
| 5 | `SelfGateway` + VietQR theo mã đơn + `ConfirmPayment` + `ApplyPaidCheckout` + `ChangeSitePlan` + `QuoteSiteComposition` + `billing:renew` + hàng đợi Bkav thủ công; mua lô AI bị khóa tới PR6 | owner | Opus + Fable |
| 6 | `ai_credit_lots` + cột `*_from_lots` + `ai_credit_grant(checkout_ulid)` + sửa `ai_usage_hold`/`ai_usage_settle` | owner | Opus + Fable |
| 7 | Trang `/bang-gia` + đo CWV/axe | session nếu không đụng tiền | Opus |
| 8 | Contract: bỏ `tenants.plan_id`, `ai_plan_economics.price_vnd`/`sale_vat_bp` | owner | Opus |
| sau | Giai đoạn 2: cổng tự động + `billing_events` + webhook có chữ ký; `BkavEInvoiceIssuer` qua API | owner | Opus + Fable |

Màn hình chỉ làm khi đã có bảng của owner. Thiếu bảng thì backend + test trước, giao diện ghi «⏸ chờ owner thiết kế».

**Test bổ sung** (cộng vào danh sách §8):
- tiền chưa VAT (13.1);
- xác nhận tiền: `bank_ref` trùng, nhận thiếu, bấm đôi, không quyền (13.2);
- hàng đợi hóa đơn (13.3);
- `billing_discount_rules`: bậc, trần, báo trước (13.4.4);
- `subscription_items` đọc được từ console mà không cần ngữ cảnh website (13.4.2);
- ghi `site_features` trong `enter()` với `assert=strict` (13.4.7).

Bỏ khỏi danh sách: test webhook WHMCS, `fetchPayment`, `billing:reconcile` (chuyển sang giai đoạn 2).

**13.7 Đoạn sửa design.md §27 (thay §9):**
> **§27 Billing.**
> - Danh mục bán hàng và giá theo ngày hiệu lực nằm **trong ứng dụng** (`billing_items`, `billing_item_prices` chỉ thêm, `billing_item_translations`, `billing_plan_items`, `billing_discount_rules`) và là nguồn duy nhất của giá. Giá niêm yết là số nguyên VND **chưa gồm VAT**; thuế suất lưu theo từng mức giá; VAT tính khi thu.
> - Mỗi website một gói (`sites.plan_id`, `subscriptions`, `subscription_items`). Hạn mức AI cộng dồn theo khách hàng.
> - Thu tiền qua `Shared\Contracts\BillingGateway`. Giai đoạn 1 là chuyển khoản / VietQR có nhân viên xác nhận, mỗi lần thu áp dụng đúng một lần. **Không đồng bộ với WHMCS**: WHMCS quản lý độc lập.
> - Hóa đơn điện tử qua `Shared\Contracts\EInvoiceIssuer`: giai đoạn 1 xuất tay trên Bkav eHoadon từ hàng đợi trong ứng dụng.
> - `subscriptions` và `billing_checkouts` là bảng D6 có `site_id` tham chiếu, miễn RLS theo mẫu `audit_logs` (owner ký 08/12/2026), chỉ module Billing chạm tới.

Kèm theo:
- §17 D6 thêm `plan_features` (sai lệch tài liệu) cùng các bảng `billing_*`, `subscriptions`, `subscription_items` và `ai_credit_lots`;
- ADR-24 «Danh mục và giá trong ứng dụng; cổng thanh toán chỉ thu tiền» với nội dung như trên.

**13.8 Việc còn chờ owner** (các câu (a)–(d) đã trả lời) — **owner 08/12/2026 23:54 duyệt mục 1, 2; 23:55 trả lời mục 4 (VAT 10%), xem §12.13:**
1. **Duyệt phần lược đồ** ở §12.1, §12.8 và §13.4: `billing_plan_items`, `subscription_items`, `billing_discount_groups` + `billing_discount_rules`, `billing_checkout_lines`, các cột thêm (`commitment_months`, `received_vnd`, `pricing_version`, `discount_group`) và khóa `ai.images_monthly`. §12.8 đã ghi «chờ owner duyệt phần lược đồ».
2. **Luật hạ gói / bỏ tiện ích** (§12.10, «chưa có luật, cần chốt»). Đề xuất của §12.10 vẫn là khuyến nghị.
3. **Các bảng thiết kế còn thiếu và chỗ lệch** ở §13.5.
4. **Kế toán:** gói phần mềm có thuộc diện không chịu VAT không (Luật 48/2024/QH15, Điều 5, khoản 21). Câu này không chặn schema.

**13.9 Ngoài phạm vi #1312, mỗi việc cần một COUNCIL riêng** (product-direction 08/12 tối):
- đo dung lượng gồm cả nội dung (bộ đếm byte theo `site_id`);
- mục «Văn bản» (`sections.legal_documents`, bảng phụ 3 trường);
- khóa `forms.cv`;
- chỗ lưu số điện thoại đã xác minh nếu sau này xác minh số và thêm luật «1 dùng thử / số điện thoại» (hiện chỉ tính theo email, §12.12): một bảng nền tảng mới, có dữ liệu cá nhân, nên cần COUNCIL riêng. Các khóa `trial.*` và giới hạn 30 bài / 30 sản phẩm / 50 lượt biểu mẫu thì đã nằm trong §12.12 và đi cùng #1312 (PR3).
Đề xuất này không thiết kế các việc trên, chỉ để chừa chỗ: chúng là khóa Entitlement và bảng riêng, không đụng bảng tiền.

**13.10 Chốt schema PR 1 (09/12/2026, #1312 comment 7525578988; owner ký khi duyệt PR).** Ba chỗ spec thiếu khi viết migration:
1. **Tính năng cấp gì → bảng `billing_item_grants`** (§2.2 a2), bỏ `billing_items.feature_key`. Lý do: canvas có tính năng cấp nhiều khóa (`reg`), tính năng không khóa (SEO), và gói Miễn phí có giới hạn riêng nhỏ hơn tổng thành phần. Loại: một cột `feature_key` (không chứa được nhiều khóa); `meta` JSONB (khóa được lọc và cộng → luật «graduation»).
2. **Mức giá dịch vụ → `parent_item_id`** (§2.2 a). Lý do: «Làm website» có 3 mức, «Chuyển nhà» và «Duyệt bản dịch» có mức báo giá riêng, «Cập nhật nội dung» có 5 đơn giá; mỗi mức cần giá theo ngày hiệu lực và dòng hóa đơn riêng. Loại: một mảng giá trên dòng cha (mất lịch giá theo mức).
3. **Độ dài chữ:** `name` varchar(80), `fit` varchar(160) (§2.2 c); Action giữ 40/90 của bảng với gói và tính năng. Chữ canvas được chép nguyên. Gói Miễn phí trên canvas có «Phù hợp» 98 ký tự (> 90): việc của owner trên canvas.
4. **Bổ sung theo quy ước:** `billing_item_costs` có `id`, `created_at`, chỉ thêm (không UPDATE/DELETE cho `app_user`); `billing_discount_rules` có `cancelled_by` và UNIQUE `(group_key, basis, min_value, effective_from) WHERE cancelled_at IS NULL`.
   - Trigger chung của giá, chi phí, luật giảm giá: app không thêm được dòng bắt đầu quá 5 phút trong quá khứ (chừa lệch đồng hồ; chỉ vai trò đặc quyền, tức dữ liệu cài đặt, được); dòng mới không được đã hủy hay đã báo; chỉ hủy được dòng chưa có hiệu lực, một lần; `notified_at` của giá ghi được một lần (app có quyền UPDATE cột này); giờ hủy và giờ báo do đồng hồ cơ sở dữ liệu ghi; `created_by`/`cancelled_by` chỉ về NULL khi tài khoản đó đã bị xóa (khóa ngoại SET NULL), kể cả trên dòng đã hủy; mọi sửa khác bị từ chối.
   - Mặt hàng giữ `code` (cả chữ hoa/thường), `kind`, `plan_id`, `book`, `units`, `recurrence`, `valid_months`, `scope`, `parent_item_id` (trigger): đổi những thứ đó là một mặt hàng mới. `discount_group` còn sửa được (chờ owner quyết: đổi nhóm là đổi mức giảm ở kỳ sau mà không có dòng giá theo ngày). `book` chỉ có trên gói AI (CHECK). Giá trị grant ≤ 2.147.483.647.
5. **Không chép giá từ `ai_plan_economics.price_vnd`** (khác hàng PR 1 của §8): số đó được nhập là giá ĐÃ gồm thuế (06/12), còn giá niêm yết nay chưa gồm thuế (§12.11). Mặt hàng gói tạo cho gói đang có thì chưa có giá, nên chưa bán được cho tới khi nhân viên đặt giá; gói lấy từ canvas có giá do seeder ghi.
6. **Seeder `BillingCatalogSeeder`** (ghi bằng `pgsql_admin`) chép canvas `project/ai-quota.js` (bản 1796749679-852e, sha256 ghi trong `database/seeders/data/billing-catalog.json`): gói, tính năng, gói AI, dịch vụ, luật giảm giá, chữ vi (`source`) và en (`approved`, chữ của owner). Chỉ thêm cái còn thiếu; chạy lại không đổi gì nhân viên đã sửa.
   - Chạy trên prod bằng dịch vụ `migrate` (chỉ dịch vụ đó có mật khẩu vai trò đặc quyền), trong release ONEOFF có owner duyệt: `docker compose --profile ops run --rm --no-deps migrate php artisan db:seed --class=BillingCatalogSeeder --force`.
   - Gói đã có cùng khóa thì để nguyên cùng mặt hàng của nó (báo một dòng). Prod dùng khóa khác (`mien-phi`, `co-ban`, `chuyen-nghiep`, `doanh-nghiep`), nên trên prod seeder thêm 5 gói canvas **bên cạnh**; ghép gói cũ với gói canvas là việc của owner ở PR 2.
   - **Gói cũ (owner 28/12/2026):** «xoá hẳn cả 5 gói cũ đi … coi như chưa tồn tại». Khách đã chuyển sang gói canvas; migration `2145_01_01_000000_remove_the_first_price_list` xoá năm gói cũ cùng mặt hàng, lịch sử và nhật ký nhắc tới chúng.
   - Gói canvas tạo ra ở trạng thái **chưa bán** (`plans.is_active=false`) cho tới khi `SavePlanComposition` (PR 2) sinh `plan_features`; bán trước thì khách chỉ nhận giá trị mặc định.
   - Gói giữ một tính năng chưa làm («Đặt hàng», «Mã giảm giá») thì «Sắp mở bán». Gói AI mua một lần không có tên trên canvas: tên tạm «20.000 từ AI», «50 lượt tạo ảnh».
   - Chưa chép: mô tả tính năng (`can`, `note`, dài tới 217 ký tự, quá cột `fit`) và đơn vị hiển thị của mức giá («/ bài»); PR 2 chốt chỗ lưu khi port màn. «Tên miền» (báo giá, «theo năm») ghi `monthly` vì schema chưa có chu kỳ năm (§13.4 mục 6).
7. **PR 1 chưa có người ghi:** bộ đếm «Khách đang dùng» (chỉ đếm một lần lúc migrate), `is_sold`/`sort_order` của dòng gói khi `SavePlan`/`ReorderPlans` đổi, mặt hàng cho gói tạo sau khi deploy. PR 2 làm các Action đó **kèm lệnh đối soát** bộ đếm (§2.2 d) trước khi màn nào đọc chúng. Riêng «Hoàn tác» bản sao gói đã xóa cả mặt hàng trơn của bản sao (bản sao có giá thì báo đang dùng).

**13.11 Owner duyệt 11/12/2026 17:20 — dữ liệu giá đổi (canvas 1796984631-7d8a; chi tiết product-direction §4 cùng ngày).**
- **Giá bậc theo số lượng:** `locales.extra` đơn vị đầu 199.000 ₫, từ đơn vị thứ hai 149.000 ₫/tháng (canvas: `priceNext` + `PRICING.featPrice(f, n)`; `retail` và báo giá dùng hàm này). Trên `main`: báo giá máy chủ (#1476 `QuoteSiteComposition`) phải cho kết quả trùng canvas. Lưu ở đâu là việc của phòng TT: dùng lại `billing_discount_rules` (bậc) nếu biểu diễn được «từ đơn vị thứ hai» mà không đổi nghĩa luật giảm giá; nếu phải thêm cột vào `billing_item_prices` thì COUNCIL (#1312).
- **Khóa grant của ngôn ngữ:** dịch AI lần đầu 50.000 chữ mỗi ngôn ngữ thêm (trước 20.000); 5.000 chữ/tháng giữ nguyên.
- **Dịch vụ «Chuyển website cũ»** (đã thay bằng §13.12): mức 3,99 / 6,99 / 14,99 tr / báo giá; dòng «không phải WordPress +3 tr» và «trả trước 12 tháng −1 tr» là điều chỉnh của đơn dịch vụ, không phải mặt hàng con có giá riêng. Đang «sắp có». Ưu đãi khách cũ (miễn phí hoặc −50%, hạn 30/06/2027) không có trên bảng giá công khai: nhân viên áp khi lập đơn, ghi lý do.
- **Dịch vụ «Thiết kế giao diện riêng»:** giá giữ từ 4,99 tr; mô tả đổi (2 phương án, 2 vòng sửa, làm bằng khối của nền tảng).
- **Tuyển dụng, Thư viện tài liệu:** giá giữ; mô tả ghi rõ phần sắp có.

**13.12 Owner duyệt 11/12/2026 19:51 — phí chuyển theo số mục và chương trình khuyến mại** (product-direction §4 cùng giờ; canvas 1796993575-6d50).
- **Phí chuyển:** dòng dịch vụ `move` gồm phí khởi tạo 990.000 ₫ (đã gồm 100 mục) + đơn giá theo bậc số lượng: mục 101–1.000 giá 3.000 ₫, mục 1.001–5.000 giá 2.000 ₫, trên 5.000 báo giá; hệ số 2 cho website cũ không phải WordPress. Dùng chung cơ chế «đơn giá theo bậc số lượng» với ngôn ngữ thêm (§13.11, phòng TT việc 2) — một cơ chế, không làm hai.
- **Miễn khi trả trước** (owner 11/12/2026 20:09, thay bản 19:51): đơn chuyển đi kèm kỳ thuê website trả trước 12 tháng (dòng gói có `yearly_months`, đã thu tiền) thì phí khởi tạo = 0 và 200 mục đầu = 0. Trả theo tháng, kể cả có `commitment_months`, tính đủ phí. Không có khoản trả lại khi hủy sớm. Nếu nhân viên hoàn tiền một kỳ trả năm (spec chưa có luật hoàn tiền kỳ trả năm; hiện chỉ xử lý tay), số hoàn trừ giá niêm yết của phần chuyển đã miễn, ghi lý do trên đơn hoàn. Trên bảng giá ghi «Trả năm (trả trước 12 tháng thuê website)» cho khớp lựa chọn «Trả năm · tính 10 tháng» ở màn chọn gói.
- **Khuyến mại** (issue COUNCIL riêng của phòng TT): bảng dùng chung toàn nền tảng (D6) cho chương trình, mã, lượt dùng; lượt dùng chỉ ghi thêm, chụp lại ưu đãi lúc dùng; đếm lượt và trừ ngân sách nguyên tử; một mã mỗi đơn; trần giảm giá cấu hình (mặc định 50%); quyền `platform.billing.manage`, mã lớn cần owner duyệt; nhật ký Audit. Không dùng chung bảng `coupons` của cửa hàng khách.
  - **Đã có:** sáu bảng `billing_promotion*` (migration 2140) và các Action lập, gửi, duyệt/từ chối, dừng, thêm/bớt khách trong danh sách (`SavePromotion`, `SubmitPromotion`, `DecidePromotion`, `StopPromotion`, `AddPromotionAccounts`, `RemovePromotionAccount`). Trạng thái: nháp → chờ duyệt hoặc đã duyệt → đã dừng (dừng là hết hẳn); điều kiện chỉ sửa khi là nháp, sửa bản chờ duyệt hay bị từ chối thì về nháp. Chương trình đã duyệt mà không đặt số lượt hay ngân sách thì không thêm khách được nữa: danh sách là giới hạn duy nhất của nó.
  - **Khi nào phải duyệt** (`config/billing.php` `promotions`): có mức giảm trên 50 %, ngân sách trên 50.000.000 ₫, hoặc không đặt ngân sách. Đúng 50 % và đúng 50.000.000 ₫ thì chạy ngay. Mức giảm bằng số tiền được tính như mức trần (`ceiling_bp`), vì đó là phần lớn nhất nó có thể giảm. Người duyệt là quản trị viên cấp cao không tạo, không gửi và không phải người lưu điều kiện lần cuối của chương trình đó; cả Action lẫn cơ sở dữ liệu đều kiểm. Giảm trên mức trần (50 %) phải ghi căn cứ pháp lý khi duyệt. Các ngưỡng này xét riêng cho từng chương trình.
  - **Tính tiền** (`PromotionPricing`, migration 2141_01_01_000000 và 2141_01_01_000100): chỉ đơn gói đầu tiên và đơn dịch vụ nhận mã, mỗi đơn một mã; gia hạn, nâng gói và mua thêm thì không. Khuyến mại tính trên số tiền trước thuế còn lại sau mọi mức giảm của bảng giá, làm tròn một lần, rồi mới tính thuế. Giảm theo phần trăm mà chưa ghi căn cứ pháp lý thì không vượt mức trần `ceiling_bp` của ngày mở đơn (làm tròn xuống), dù có người duyệt hay không; đã ghi căn cứ pháp lý thì theo đúng số phần trăm đã duyệt. `approval_over_bp` chỉ quyết định ai duyệt lúc gửi, không đổi phần trăm của chương trình đang chạy. Giảm bằng số tiền không vượt `ceiling_bp` của phần được giảm; chương trình không cần duyệt thì cũng không vượt `approval_over_bp`. Thiếu số trong cấu hình thì phần giảm theo số đó bằng 0. «Không cần duyệt» đọc từ `needs_approval`, nên xóa tài khoản người duyệt không đổi giá. Gói sau giảm không thấp hơn giá vốn AI của kỳ đó (trả năm tính 12 tháng); gói có AI mà chưa có giá vốn thì mã không áp được. Bộ tính năng của gói tùy chỉnh giữ giá trước khuyến mại, nên kỳ gia hạn trở về giá đủ. Nâng gói giữa kỳ đầu đã mua bằng khuyến mại thì phần còn lại của gói cũ tính theo giá trước khuyến mại: khách giữ khoản đã được giảm, và tổng lợi không bao giờ vượt khoản đó.
  - **Lượt và ngân sách:** giữ ngay khi mở đơn, trong cùng giao dịch; thiếu lượt hoặc thiếu ngân sách thì cả đơn không được tạo. Đơn hủy (mọi đường) trả lại đủ lượt và tiền đúng một lần; đơn hết hạn vẫn giữ vì khoản chuyển tới muộn còn trả được. Đơn dịch vụ có dùng mã tự hủy khi đã qua 7 ngày nhận tiền muộn (đến hết ngày thứ 7 theo giờ Việt Nam) và 3 ngày để nhân viên xác nhận. Mã không dùng được bị giới hạn số lần nhập theo người và theo khách (`code_attempts`, `code_window_seconds`).
  - **Thu lại khi hoàn tiền** (`TakeBackPromotion`, `PromotionRefund`): chỉ đơn đã thanh toán. Tính **theo từng dòng của đơn**: tiền hoàn của một dòng = số đã trả trước thuế cho dòng đó × phần được hoàn, và cùng tỷ lệ đó của khoản khuyến mại **của chính dòng đó** được thu lại, cộng về ngân sách; dòng không được khuyến mại thì hoàn theo số đã trả và không thu lại gì. Lượt dùng không trả lại. Mỗi lần ghi, nhân viên nêu **mọi dòng của đơn** (theo số thứ tự trên đơn) với **tổng phần đã hoàn** của dòng tính đến lần này (lần đầu 5/12 tháng, lần sau 7/12; dòng chưa hoàn ghi 0/12); thiếu dòng nào thì không ghi gì và báo rõ, không tự coi là chưa hoàn. Tổng thu lại = tổng các phần của từng dòng, mỗi dòng làm tròn một lần, trừ khoản đã thu lại trước đó, nên hoàn nhiều lần vẫn thu lại đúng bằng khoản đã giảm, không hơn. Người ghi gửi kèm số đã thu lại mà họ đang thấy; số đó đã đổi thì không ghi gì. Số tiền hoàn trả về **chưa trừ phí khởi tạo đã miễn** khi hoàn một kỳ trả năm (mục «Miễn khi trả trước» ở trên và §13.13): người hoàn tiền tự trừ. Thao tác này chỉ ghi sổ: không chuyển tiền, không gọi cổng thanh toán.
  - **Đối soát** (`billing:reconcile-promotions`): mỗi đêm đếm lại lượt và tiền của từng chương trình từ các lượt đã ghi, báo chỗ lệch trong log, không tự sửa; người vận hành xem rồi chạy với `--fix` (thêm mã ulid để chỉ xử lý một chương trình). Mỗi chương trình được `--fix` sửa có một dòng nhật ký Audit (`billing.promotion.recounted`: lượt và tiền trước và sau), ghi trong cùng giao dịch. Lượt và tiền xét riêng: số đếm vượt giới hạn của chương trình thì ghi bằng giới hạn, vẫn báo và lệnh vẫn kết thúc là lỗi. Ghi bằng giới hạn chỉ đóng chương trình **tạm thời**: lần thu lại hay hủy đơn sau đó trừ từ giới hạn, không phải từ số đã tặng thật, nên đơn mới lại dùng được chương trình, và lần thu lại hay hủy đơn kế tiếp có thể bị từ chối vì số đang ghi quá thấp. Vì vậy nhân viên **dừng chương trình** (giới hạn của chương trình đã duyệt không sửa được; muốn chạy tiếp thì lập chương trình mới), và chạy lại `--fix` sau mỗi lần như thế cho đến khi không còn báo. Lượt vượt giới hạn của đơn đã thanh toán không bao giờ trả lại, nên chương trình đó còn được báo mãi.
  - **Dữ liệu cho danh sách** (`PromotionBoard`): các tab, tìm theo tên hoặc mã, trạng thái suy ra từ ngày và bộ đếm, số lượt và số tiền đang giữ bởi đơn chưa thanh toán, và danh sách lượt dùng của một chương trình. Chỉ người có quyền quản lý thanh toán đọc được.
  - **Chưa có:** ô nhập mã và mọi màn hình (chưa nơi nào gửi mã vào đơn).

**13.13 Owner duyệt 11/12/2026 22:46 — «Chuyển và tối ưu website cũ» thay cách tính ở §13.12** (product-direction §4 cùng giờ). Dịch vụ `move` = phí khởi tạo (1.990.000 ₫; nguồn không phải WordPress 2.990.000 ₫) + đơn giá theo loại mục: trang 150.000, bài 120.000, sản phẩm 140.000; bản tiếng Anh +60.000/mục; bản Trung, Nhật, Hàn +140.000/trang hoặc bài, +90.000/sản phẩm; bài lưu trữ nguyên trạng 10.000/bài. Giảm theo tổng số mục của đơn (mỗi bản ngôn ngữ là một mục): từ 50 giảm 10%, từ 200 giảm 20%; trên 1.000 báo giá. Đơn đi kèm kỳ thuê website trả năm (đã thu) thì phí khởi tạo = 0; hoàn tiền kỳ trả năm thì trừ phí khởi tạo đã miễn. Cách lưu giống dịch vụ «Đăng bài và sản phẩm» (đơn giá theo loại × số lượng, giảm theo bậc số lượng) — không dùng đơn giá bậc theo mục của §13.12 nữa. Ưu đãi khách cũ (owner 22:52): chương trình khuyến mại áp cho danh sách tài khoản — phí khởi tạo = 0 (kể cả trả theo tháng) + giảm 20% phần nội dung, tính sau giảm theo số lượng; hạn 30/06/2027; một mã mỗi đơn, không cộng mã khác.

