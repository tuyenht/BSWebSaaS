# Section Style System — Style-props token hoá + Preset Registry (ADR-04 mở rộng, v2.15)

> **Trạng thái:** CHỐT 12/07/2026 (owner duyệt sau 2 council hội tụ: audit ADR-04 style-props + audit catalog builder v3 `plans/reports/council-audit-260712-0001-builder-v3-section-catalog-report.md`).
> **Normative:** tài liệu này là spec đầy đủ cho dòng ADR-04 "Chốt (mở rộng)" + design.md §19/§E7 (changelog v2.15). Khi mâu thuẫn: design.md thắng về NGUYÊN TẮC, file này thắng về CHI TIẾT.
> **Grounded as-built @ main:** `ComponentRegistry` · `SectionComponent` · `ValidPageJson` · `BlockRenderer` · `ThemeResolver` · `Editor` (Livewire) · `themes/default/` · `resources/css/storefront.css`.
> **Bất biến tối cao (ADR-04):** trình bày = token/enum allow-list do PLATFORM đăng ký — **CẤM raw CSS/class tự nhập ở MỌI tầng tenant** (Page-JSON, menu meta, mọi chỗ khác).

> **v2.16 (03/11/2026 — AI quyết thay owner theo quy tắc 31/10 "tự chọn phương án tốt nhất", owner lật được; `plans/cho-ky.md` mục Đã quyết thay).** Thiết kế đã duyệt màn 27 (`plans/design-canvas/admin/project/27-trinh-dung-trang.dc.html`, bảng "Trình bày" của trình dựng) đi xa hơn bảng §2.1, nên code theo thiết kế ("Design leads, backend follows"):
> - **Màu của khối = "Bộ màu"** — prop mới `scheme` ∈ `light · soft · brand · dark` (+ `accent` khi site có màu thương hiệu thứ hai, Tầng 0) với nhãn Sáng · Nhạt · Thương hiệu · Tối · Màu phụ. Mỗi bộ là một **bộ vai trò đủ** (nền, tiêu đề, chữ, chữ phụ, liên kết, nút chính/phụ, thẻ, ô nhập, đường kẻ) do `ThemeResolver` tính sẵn theo màu site và **ép tương phản AA** (chữ ≥ 4.5:1, nút/đường viền ≥ 3:1) — người dùng chọn 1 thẻ, không phối 10 giá trị.
> - `bg` thu về `none · scheme · image`; giá trị cũ vẫn đọc được bằng bảng quy đổi của thiết kế (`surface`/`tint` → `soft`, `dark` → `dark`, `none` → `light`, riêng `hero`/`cta` → `brand`), nên dữ liệu đã lưu không cần migration. `brand-soft` và 3 `gradient-*` không còn trong bảng chọn (đọc quy đổi nếu gặp).
> - `overlay` ∈ `0 · 75 · 90`: `0` = **Tự động** = mức tối tối thiểu để chữ trắng đạt 4.5:1 trên mọi vùng ảnh (một hằng số tính một lần), 75 = Tối hơn, 90 = Rất tối.
> - Khoảng cách: thiếu prop = khoảng cách sẵn có của khối (trang cũ giữ nguyên); `none` = Sát. "Tách riêng trên/dưới" là trạng thái của trình soạn, suy ra từ `spacing_top ≠ spacing_bottom`, không lưu.
> - `hide_on` giữ giá trị lưu; nhãn theo thiết kế ("Hiện trên: Mọi nơi · Điện thoại · Máy tính" = `none · desktop · mobile`).
> - Tên cấm khai trong schema nội dung (§2.1 Reserved-names) thêm `scheme`, `ink`, `spacing_split` (21 tên).
> - `SectionPresetRegistry` (§3) hoãn: bảng "Trình bày" bản cuối không có ô kiểu có sẵn; chỉ khung "sửa trang mẫu" (WEB-5d) dùng — làm khi port khung đó.
> - Mã màu tuỳ chỉnh từng bộ ("schOv" trong thiết kế) là cài đặt cấp site (Tầng 0, màn Giao diện), không phải prop khối — biên cấm color-picker per-section (§5) giữ nguyên.

---

## 0. Kiến trúc 4 tầng + LUẬT THĂNG CẤP

"Phong phú" đạt bằng **nhân bản tổ hợp** (~18 trục × token per-site → hàng nghìn tổ hợp AA-safe/CWV-safe), KHÔNG bằng knob tự do.

| Nhu cầu trình bày | Vào tầng | Ví dụ |
|---|---|---|
| Áp toàn site, đổi 1 chỗ đổi mọi nơi | **Token site-level** (§1) | màu brand, cặp font, mật độ khoảng cách |
| Trục mà đa số section cần, trực giao nội dung | **Base style-prop** (§2) | nền, khoảng thở, khung, ẩn/hiện, chuyển động |
| Thay đổi CẤU TRÚC markup của riêng 1 loại | **`variant` per-section** | hero split vs minimal; grid vs carousel; hero full-screen |
| Tổ hợp thẩm mỹ đã vet sẵn | **Preset** (§3) | "Ảnh tràn tối", "Đậm thương hiệu" |
| Hiệu ứng cộng thêm hiếm dùng | **`extra_style`** (§4) | glass, pattern nền |
| Cả trang | **Template layer** (Đợt 1c, council catalog F2) | mẫu trang theo ngành |

**Luật:** prop mới muốn vào base = COUNCIL (chống phình knob — cùng tinh thần luật "tốt nghiệp" meta JSONB design.md §3). Giá trị enum mới trong prop sẵn có = **append-only**, thêm được không cần council; **bỏ/đổi tên giá trị = việc-có-kế-hoạch** (backfill body — như D13 varchar+CHECK).

---

## 1. TẦNG 0 — Theme token (Đợt 1a; mọi utility class tiêu thụ từ đây)

| Nhóm | Token | Ghi chú |
|---|---|---|
| Màu | `--brand-50..900` (palette generator từ **1 màu brand** — §E7 đã đặc tả) + vai trò `--color-surface / surface-tint / dark / on-dark / text / text-muted / accent` | Chữ trên nền tối/ảnh **tự đổi theo class nền** (CSS đi kèm `sec--bg-dark/image`) — KHÔNG có prop chọn màu chữ |
| Chữ | `--font-heading` + `--font-body` (nâng từ 1 `--font` hiện tại) + scale modular h1–h4/body/small | Font chọn từ danh sách Việt-subset — KHÔNG upload font tự do. `--font-body` mặc định Inter; `--font-heading` chỉ in khi website chọn cặp `bvp`/`lora` (token `fonts`): họ chữ tiêu đề rồi đến chuỗi chữ thân; `storefront.css` gán nó cho h1–h6, tên website dạng chữ và các tiêu đề không phải thẻ h, không in thì giữ nguyên |
| Khoảng cách | thang `--space-s/m/l/xl` × hệ số mật độ `--space-unit` (compact 0.85 · normal 1 · airy 1.2), mỗi giá trị làm tròn về bội số 4px (AI quyết thay owner 03/11/2026 theo quy tắc 31/10, owner lật được: giữ mật độ, làm tròn về 4) | 1 cài đặt site đổi "độ thở" mọi section |
| Bo & bóng | `--radius-soft/round` · `--shadow-soft/medium` · `--rc/rb/rl` | `rc` nút/chip/thẻ nhãn/phân trang · `rb` hộp đến 14px · `rl` hộp lớn hơn; chỉ in khi website chọn Vuông/Bo tròn (`corners`; Bo tròn không in `rl`). CSS đọc `var(--vai, <giá trị Bo nhẹ>)`; nút có chữ dài hay xuống dòng bọc `min(…, 1.75rem)` (không thành hình quả trứng), nút tự xuống dòng dùng `rb` |
| Gradient | `--gradient-1..3` sinh từ brand (brand→đậm · brand→accent, tạm thời brand→sáng cho tới khi có vai trò `--color-accent` · dark→brand) | |
| Motion | `--motion-duration` (tối đa 250ms — AI quyết thay owner 03/11/2026 theo chuẩn thiết kế 06–07/10, chặt hơn 0,5s của ADR-04; owner lật được) · `--motion-distance` (24px) | 1 công tắc site tắt toàn bộ motion: «Hiệu ứng chuyển động» (Cài đặt › Giao diện website, seed `motion: off`) ⇒ `<html data-motion="off">`, trang chạy như khách bật giảm chuyển động (một quy tắc CSS chung trong `storefront.css` + script tự kiểm thuộc tính); không in biến `--motion` |

> **Tên token (07/10/2026):** theo chuẩn chung `docs/notes/design-tokens.md`: giữ các tên vai trò trong bảng trên; `--brand-50..900` đổi thành `--color-brand-50..900` (bí danh tên cũ trong thời gian chuyển). Mật độ khoảng cách và thời lượng hiệu ứng đã được AI quyết thay owner 03/11/2026 (owner lật được, ghi ở `plans/cho-ky.md` mục Đã quyết thay) (làm tròn về bội số 4px; tối đa 250ms).

**Hai tầng token (chốt 23/09/2026 — khớp as-built `ThemeResolver`):**
- **Seed = giá trị LƯU per-site** (`site_settings` group `theme` key `tokens`) — contract bền: đổi tên seed = migrate data mọi tenant ⇒ tên giữ nguyên as-built: `primary` (màu thương hiệu — nguồn duy nhất của `--brand-50..900` + gradient) · `surface` (nền) · `ink` (gần-đen: heading, nền tối header/footer) · `body` (màu chữ nội dung dài, mềm hơn `ink`) · `font` (fallback cho tới khi thêm cặp seed `font-heading`/`font-body` — additive). Seed do operator/seeder hoặc panel "Giao diện" (5 quyết định bên dưới) ghi; KHÔNG phải knob per-section.
- **Role = tên trong bảng trên** (`--color-*`, `--brand-*`, `--space-*`, `--radius-*`…) — CSS nội bộ SINH từ seed (`color-mix()` / palette generator) ⇒ đổi tên tự do, KHÔNG đụng data. Utility class + preset CHỈ tiêu thụ role, không đọc seed trực tiếp (`storefront.css` chỉ đọc role từ 03/11/2026; `ThemeResolver` vẫn in seed cho `--page` và dữ liệu cũ).
- **✅ Role `--primary-text` (v2.24):** chữ màu thương hiệu trên nền sáng dùng `var(--primary-text)` — `ThemeResolver::cssVariables()` sinh từ seed `primary` bằng `ReadableColor::onAll()` (dịch dần về đen/trắng, giữ sắc, tới khi ≥4.5:1 so với `surface`, nền trang và dải nền nhạt `--color-surface-tint` (từ 08/12: hộp «Chuyên mục» ở cột bên bài viết); seed không phải hex ⇒ `var(--ink)`). Lý do phải ở PHP: brand là lựa chọn tự do của tenant và CSS không lặp tới ngưỡng. `--primary` giữ màu đã chọn. Nền, viền và điểm nhấn tô bằng `--color-primary`: là màu đã chọn, hoặc khi chữ trắng đạt 3:1 mà chưa đạt 4,5:1 thì màu đó được làm đậm (OKLCH, giữ sắc) tới khi trắng đạt 4,5:1; chữ trên nền này là `--color-on-primary`.
- Thêm seed = key + default ở `ThemeResolver::DEFAULTS` + **tự contrast-check với seed đã có** (chữ trên nền thương hiệu là `--color-on-primary`, PHP suy ra cùng nền được tô; seed mới không được giả định `ink` nằm trên `primary`). Default `text` (cũ, trùng `ink`, không CSS nào đọc) đã gỡ 03/11/2026.

**Cài đặt site-level mở cho tenant (panel "Giao diện" — ngôn ngữ đời thường §24, 5 quyết định):** màu thương hiệu (1 màu → cả palette) · cặp font · mật độ (thoáng/vừa/gọn) · kiểu bo mặc định · bật/tắt hiệu ứng chuyển động. Lưu `site_settings` group `theme` (đường `ThemeResolver` sẵn có; value validate allow-list `Rule::in` — đây là chỗ Rule::in đúng nghĩa, KHÔNG phải trong body).

**Trả nợ white-label:** ~~`storefront.css` hardcode palette An Vinh~~ — **phần MÀU đã xong 23/09** (`5f19003`+`4941016`: 15 hex/101 lần → `var()`/`color-mix()` từ seed; An Vinh giữ diện mạo nhờ seed `{primary,ink,body}` trên prod). CÒN của PR 1a.1: ~~palette generator `--brand-50..900`~~ ✅ 26/09 (`Theme\Theming\BrandPalette`, OKLCH: giữ sắc, bậc sáng đều, màu gốc nằm nguyên ở bậc gần nhất; `ThemeResolver::cssVariables()` in ra, chưa CSS nào dùng ⇒ An Vinh không đổi) + ✅ 03/11/2026: thang `--space-s/m/l/xl` × `--space-unit` (seed tùy chọn `density`: compact · normal · airy; làm tròn bội số 4px), `--radius-soft/round`, `--shadow-soft/medium`, `--gradient-1..3` (brand→đậm · brand→sáng · dark→brand, `color-mix()` nên chạy cả khi brand không phải hex), `--motion-duration` 250ms · `--motion-distance` 24px — `ThemeResolver::cssVariables()` sinh, không đọc từ settings; chưa CSS nào tiêu thụ thang (PR 1a.2) — và `storefront.css` đã chuyển hết sang tầng role (giao diện không đổi).

---

## 2. TẦNG 1 — Style-props per section

### 2.1 Bảng prop đầy đủ (18 tên reserved từ ngày 0; Đợt 1a build 12)

| # | Prop | Giá trị (enum trừ khi ghi khác) | Default | Đợt | Ràng buộc đã chốt |
|---|---|---|---|---|---|
| 1 | `bg` | `none · surface · tint · dark · brand · brand-soft · image · gradient-1 · gradient-2 · gradient-3` | `none` | **1a** | `image` render `<img>` + width/height, KHÔNG CSS-background (LCP); chữ tự đổi theo nền |
| 2 | `bg_image` | media_id (§E7 `image`, int>0) | null | **1a** | đi qua batch-resolve 2-pass sẵn có của BlockRenderer; chỉ hiệu lực khi `bg=image` (render fail-safe bỏ qua nếu lệch) |
| 3 | `overlay` | `0 · 20 · 40 · 60` | `0` | **1a** | chỉ hiệu lực với `bg=image`; AA đảm bảo qua preset + text-scrim tối thiểu của theme |
| 4 | `spacing_top` | `none · s · m · l · xl` | `m` | **1a** | theo thang token × mật độ site |
| 5 | `spacing_bottom` | `none · s · m · l · xl` | `m` | **1a** | |
| 6 | `width` | `contained · narrow · full` | `contained` | **1a** | wrapper mang bg full-bleed, container trong mang width |
| 7 | `align` | `left · center` | `left` | **1a** | section không áp dụng thì render bỏ qua (editor ẩn dần theo hint — UX polish sau) |
| 8 | `corner` | `none · soft` (Đợt 2 +`round`) | `none` | **1a** | |
| 9 | `shadow` | `none · soft` (Đợt 2 +`medium`) | `none` | **1a** | |
| 10 | `hide_on` | `none · mobile · desktop` | `none` | **1a** | CSS-only qua media query; nội dung VẪN trong DOM/index — label editor ghi trung thực; KHÔNG dùng cho nội dung khác nhau per device |
| 11 | `anchor_id` | text, `^[a-z0-9-]{1,64}$` | null | **1a** | sanitize KHI GHI (ValidPageJson) + `e()` KHI RENDER (2 lớp); editor warn trùng id trong trang (không block) |
| 12 | `motion` | `none · fade · rise · auto` (Đợt 2 +`zoom`) | `auto` <!-- owner 11/11/2026 ~20:15: "mọi thứ đều tự động mặc định … mặc định tự động tuỳ theo ngữ cảnh của mỗi loại" --> | **1a** | `auto` = theo loại khối (`StyleProps::AUTO_MOTION`): danh sách thẻ, số liệu, giới thiệu, kêu gọi → trượt lên; khối nhẹ → hiện dần; hero/dải tiêu đề, biểu mẫu, liên hệ, văn bản dài → đứng yên; khối ở khe quanh trang (cột bên dính) → đứng yên. Lựa chọn đã lưu (`none/fade/rise`) luôn thắng. transform/opacity-only (0 CLS); **renderer tự strip ở block đầu** (LCP); khối không in gì thì không bọc; gói `prefers-reduced-motion`; trigger = IO module trong `sections.js`; fail-safe: JS không tải → hiện tĩnh (chỉ khối còn dưới màn hình mới bị đặt lại) |
| 13 | `overlay_tone` | `dark · brand` | `dark` | 2 | overlay màu thương hiệu — look đặc trưng |
| 14 | `divider_top` | `none · slant · wave · curve` | `none` | 2 | SVG shape divider từ theme (inline/mask), height cố định = 0 CLS |
| 15 | `divider_bottom` | `none · slant · wave · curve` | `none` | 2 | |
| 16 | `border` | `none · line · accent-top` | `none` | 2 | chuẩn hóa look "accent section border" An Vinh đang có |
| 17 | `motion_stagger` | `off · on` | `off` | 2 | item con (features/team/stats…) hiện lần lượt — animation-delay CSS, cùng IO trigger |
| 18 | `extra_style` | `list(enum)` — §4 | `[]` | 2 | CHỈ class đã đăng ký trong theme; contract chốt ngay, build Đợt 2 |

**Reserved-names:** cả 18 tên bị cấm trong schema content của mọi section (drift-sentinel test — cùng lệ sink-test `PageJsonValidationTest`). Đặt chỗ đủ 18 NGAY từ Đợt 1a dù build 12.

### 2.2 Cơ chế kỹ thuật (đã chốt qua council — lý do trong report)

- **Khai báo:** style-props = **1 fragment §E7 dùng chung** (`App\Modules\Theme\Components\StyleProps::SCHEMA`, spec đánh dấu `group: style`), merge vào schema mọi type tại **`ComponentRegistry::schemaFor(type)`** — choke point duy nhất (3 consumer đã cầm registry: ValidPageJson / BlockRenderer / Editor). KHÔNG merge ở `SectionComponent` (4 component data-bound implement `Component` trực tiếp sẽ bị sót).
- **Validate:** leaf mới trong walk §E7 của `ValidPageJson`: `enum` (giá trị ∉ values → reject) + `list(enum)`. KHÔNG Rule::in trong body (không với tới). Nhắc: prop ngoài schema hiện PASS im lặng → style phải nằm TRONG schema mới được validate.
- **Render:** wrapper (1 chỗ trong `BlockRenderer`, CSS-safe — đã kiểm 0 direct-child selector, `main:has(.hero)` là descendant) đọc style props qua **bảng tra token→class fail-closed** (match có default; giá trị lạ trong body cũ/đường ghi khác → default, KHÔNG echo). **KHÔNG BAO GIỜ nội suy chuỗi đã lưu vào `class`/`style`.**
- **Ảnh nền:** `bg_image` hưởng batch 2-pass sẵn có (1 query media/trang — giữ contract anti-N+1).
- **Eager/lazy theo VỊ TRÍ:** BlockRenderer truyền index → chỉ block đầu eager/fetchpriority (bỏ hardcode eager theo type ở `about.blade.php`).
- **Storage:** editor lưu **sparse** (prop = default thì bỏ) → không phình trần 100 block/256KB.
- **i18n:** body per-locale ⇒ style theo locale (bản chất mô hình body phẳng, chấp nhận); tiện ích "chép bố cục từ locale mặc định" = backlog editor.
- **Mọi đường ghi qua CÙNG rule** (editor người + AI-gen ADR-08 + import — bài học ADR-19): style enums hưởng miễn phí khi nằm trong ValidPageJson.

---

## 3. TẦNG 2 — Preset Registry (điểm "Flatsome-like")

- **Vị trí:** `App\Modules\Theme\Components\SectionPresetRegistry` — **CODE registry platform-writable-only** (lệ role-template §15.2 — "CODE REGISTRY keyed by site_type, KHÔNG bảng"). Tenant READ-ONLY **by construction** (không tồn tại đường ghi). KHÔNG bảng DB: preset tham chiếu token/class → phải deploy atomic cùng theme CSS; DB-hóa chỉ khi tenant được tự tạo preset (không phải mô hình sản phẩm — platform-curated).
- **Shape:** `for(string $type): array<presetKey, {label: {vi,en,ja}, variant?: string, style: array<prop, value>}>` — 3–6 preset/loại.
- **Áp preset = expand-on-apply:** editor expand bundle thành props rồi lưu Page-JSON — **KHÔNG lưu tên preset** → platform đổi/xóa preset không phá trang cũ; preset chỉ là "bút" ở editor.
- **Checklist BẮT BUỘC mỗi preset khi đăng ký:** (1) cặp chữ/nền đạt **WCAG AA** (axe không đo được text-over-image — đây là curation duty); (2) KHÔNG set `motion` trong preset nhắm vị trí block đầu; (3) đẹp mobile-first trước.
- **AI-gen (ADR-08):** pipeline sinh trang ưu tiên **sinh preset key → server expand qua cùng registry** (không tự phối 12 prop) — giảm hallucination + thẩm mỹ curated by construction; backstop = ValidPageJson.
- **Ví dụ chuẩn `hero` (5):** *Tối giản sáng* (surface, spacing-l, center) · *Đậm thương hiệu* (gradient-1, on-dark) · *Ảnh tràn tối* (image + overlay-40, full) · *Chia đôi gọn* (variant split, tint) · *Băng hẹp* (spacing-s, narrow).

---

## 4. TẦNG 3 — `extra_style`: hiệu ứng đăng ký (build Đợt 2)

Cơ chế: `list(enum)` — chỉ nhận key đã đăng ký trong theme (`StyleProps::EXTRA_STYLES` map key→class); validate allow-list; render qua cùng bảng tra fail-closed. **Danh sách khởi điểm (7):**

| Key | Hiệu ứng | Ghi chú |
|---|---|---|
| `lift-hover` | card nâng nhẹ khi hover | desktop-only (hover-capable media query) |
| `border-accent` | viền accent | |
| `divider-accent` | gạch ngắn màu accent dưới heading | |
| `text-balance` | `text-wrap: balance` cho heading | |
| `glass` | card kính mờ trên nền ảnh | backdrop-filter, có fallback màu đặc |
| `pattern-dots` | họa tiết chấm mờ nền | CSS thuần từ token |
| `pattern-grid` | họa tiết lưới mờ nền | CSS thuần từ token |

**Đã dựng (một giá trị):** `pattern-cross` — họa tiết chữ thập mờ (CSS thuần, `currentColor` ở độ mờ 10%) sau dải kêu gọi hành động. `extra_style` là prop dành riêng ở mọi khối, đúng hợp đồng ở bảng trên (`list(enum)`, mặc định `[]`), khai một lần trong `StyleProps::SCHEMA`. `StyleProps::EXTRA_STYLES` là bảng tra giá trị → lớp (`pattern-cross` → `sf-s--x-pattern-cross`): `ValidPageJson` từ chối giá trị lạ lúc lưu; `StyleProps::wrapper()` chỉ in lớp của giá trị có trong bảng, bỏ qua giá trị lạ hoặc giá trị không phải danh sách lúc vẽ, và không bao giờ nối giá trị đã lưu vào markup. Thêm một hiệu ứng nữa = thêm vào bảng tra + `options` trong `SCHEMA` + CSS + 1 test (chỉ thêm, không đổi tên).

Thêm/bớt hiệu ứng = 1 entry registry + CSS + 1 test (append-only như mọi enum). Hoãn build tới Đợt 2 vì: cần theme utility layer (1a) ổn định trước + tránh chồng lấn `corner/shadow` ngày đầu (§24).

---

## 5. BIÊN CẤM — không bao giờ vào hệ thống (đóng biên Elementor-creep)

| Loại | Vì (1 câu) |
|---|---|
| Color-picker per-section | phá palette AA + re-theme; `brand-soft/tint/dark` phủ nhu cầu |
| Font/cỡ chữ per-section | phá hierarchy + CLS font-swap; token site lo |
| Padding/margin nhập số px | phá nhịp thang spacing, không migrate theme |
| `min_height`/full-screen ở base | chỉ hero/banner cần → `variant` của riêng chúng |
| Breakpoint tùy chỉnh | `hide_on` 2 giá trị đủ; thêm = ma trận QA nổ |
| position/z-index/absolute | vỡ layout mobile |
| Duration/easing per-section | token site + preset đủ; nhiều knob = §24 vỡ |
| Nested section/columns tự do | D1 body phẳng (columns = item-list, COUNCIL Đợt 3) |
| Raw class/CSS tự nhập | ADR-04 — bất biến (áp cả menu `css_class` meta §13 khi build) |

---

## 6. Trình tự build & DoD

- **Đợt 1a (NỀN — 2 PR tuần tự, cùng arc):**
  - **PR 1a.1 — token hóa `storefront.css`** (visual no-op): CSS custom properties + palette generator + thang spacing/radius/shadow/gradient; **invariant: An Vinh render giống hệt** (regression DOM/screenshot); gỡ hardcode brand.
  - **PR 1a.2 — style-props plumbing:** `StyleProps` fragment + `ComponentRegistry::schemaFor()` + leaf `enum`/`list(enum)` ValidPageJson + wrapper BlockRenderer + utility classes + eager-theo-vị-trí + panel "Trình bày" trong Editor (group=style) + `SectionPresetRegistry` + preset cho 11 type hiện có.
  - **Đã build trước một phần (02/11, website khách An Vinh):** leaf `enum` trong `ValidPageJson` (giá trị ∉ danh sách → từ chối khi lưu; lúc hiển thị rơi về mặc định) + ô chọn trong trình soạn; prop `variant` theo từng kiểu khối và tập con `bg ∈ none · surface · tint · dark` (cùng tên, cùng giá trị với prop #1, nên plumbing đầy đủ về sau dùng lại dữ liệu đã lưu, không cần migration) trên `entry_grid`, `product_grid`, `features`. Danh sách giá trị: `Theme\Components\SectionProps`. Chưa có: `list(enum)`, wrapper BlockRenderer, panel "Trình bày", `SectionPresetRegistry`.
  - **Đã build 03/11 (PR 1a.2a, theo v2.16):** `StyleProps` (12 prop + 21 tên cấm) gộp ở `ComponentRegistry::schemaFor()` cho mọi đường đọc (ValidPageJson, BlockRenderer, chỉ mục ảnh, ghi nội dung, nạp gói nội dung); leaf `pattern` cho `anchor_id`; wrapper `themes/default/partials/sf-section.blade.php` chỉ khi khối có trình bày (trang cũ y nguyên); bộ màu `sch-{soft,brand,dark}-*` ép AA trong `ThemeResolver`; CSS khối đọc `var(--sch-*, màu cũ)`; `resources/js/sections.js` (chỉ tải khi có khối chuyển động sau khối đầu). Khoảng cách theo thang: s 16 · m 32 · l 56 · xl 80 px (× mật độ). Chưa: panel "Trình bày" trong trình soạn (1a.2b, port `stylePanel` màn 27), eager theo vị trí, khoảng cách của `hero` (đệm nằm ở `.hero__content`, bước khoảng cách cộng thêm vào khối).
  - (Các hạng mục 1a khác của council catalog — §E7 `html/datetime/bool/file`, `sections.js` foundation + size-gate CI, srcset, ADR-19 — theo report catalog F3, plan riêng.)
- **Đợt 2:** +6 prop (`overlay_tone/divider×2/border/motion_stagger/extra_style`) + giá trị mở rộng (`corner:round`, `shadow:medium`, `motion:zoom`, cân nhắc `overlay:80`).
- **Phân loại:** base arc + preset content = **ACT** (contract đã chốt v2.15, guardrail §6 đầy đủ); mỗi WAVE section mới = **COUNCIL nhẹ theo nhóm**; `columns`/`embed`/`offer`/data-bound = **COUNCIL riêng** (giữ nguyên catalog Đợt 3).
- **DoD style-arc (Pest):** enum ngoài danh sách → reject · `anchor_id` bẩn → reject, render escape · reserved-name khai trùng → arch test đỏ · trang An Vinh cũ (không style key) render như trước (modulo wrapper) · block đầu bị strip motion · sink-test giữ xanh · Query Budget không tăng (bg_image đi batch chung).

## 7. Log quyết định (phương án bị loại — 1 câu)

Elementor raw-CSS/HTML per element (untrusted tenant 10k+ site, CWV, không migrate theme, phá ADR-08/export) · bảng DB `section_presets` (drift với CSS, cần gate platform-only thêm) · lưu preset-name trong body (đổi preset phá trang cũ) · style = object sibling ngoài props (mất batch-resolve media + 3 nhánh code mới) · bỏ `hide_on`/`motion` (nhu cầu thật, giữ với ràng buộc enforce) · per-element style (Elementor-creep, §24).

*Nguồn quyết định: council ADR-04 style-props 12/07 (session này) + council catalog 00:01 12/07 (`plans/reports/council-audit-260712-0001-…`) — 2 council hội tụ, owner chốt 12/07/2026.*
