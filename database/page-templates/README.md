# database/page-templates — Kho mẫu trang cho Trình dựng

Xuất ngày 30/11/2026 từ bản mẫu canvas (bảng 27 «Trình dựng trang»), đối chiếu với `main` 346004a.
Đây là **thư viện dùng chung cho mọi website**, không phải gói dựng một site: **không** thêm `pack.json`,
**không** cho `PackReader` / `content-pack:load` đọc thư mục này. Quy ước tệp giống `database/content-packs`.

## Tệp

| Tệp | Nội dung |
|---|---|
| `templates.json` | `{"items":[…]}` — 55 mẫu trang. Mỗi mẫu: `key` (`template:<slug>`), `group`, `label`, `desc`, `icon` (Remix Icon), `note?` (lưu ý pháp lý, hiện khi áp mẫu), `body.vi` = mảng khối Page-JSON đúng định dạng repo |
| `block-presets.json` | `{"items":[…]}` — 28 khối dựng sẵn (cụm khối chèn nhanh), cùng định dạng, có `hint` |
| `sample-registry.json` | Sổ nội dung mẫu: `err` (199 chuỗi), `warn` (503 chuỗi), `sig` (cặp số liệu/giá), `placeholders` (11 ô giữ chỗ) |
| `media.json` | `{"slots":[…]}` — 76 ảnh: `slot`, `file`, `alt.vi`, `decorative`, `license` |
| `media/` | Tệp ảnh (≈4,7 MB): 57 ảnh minh hoạ tự vẽ (51 .jpg + 6 logo mẫu .png, `decorative: true`, alt để trống), 19 ảnh Pexels (.webp, có alt, giấy phép Pexels — dùng thương mại không cần ghi nguồn) |

**Thương hiệu mẫu = `:brand`** (white-label, CLAUDE.md §0): mẫu không viết cứng tên thương hiệu nào. Khi áp mẫu, thay `:brand` bằng tên nền tảng do `Shared\Support\PlatformBrand` trả về (tên lưu ở «Cài đặt › Thông tin» của trang nền tảng; chưa lưu thì `ADMIN_BRAND_NAME`) — trong cả body lẫn các chuỗi của `sample-registry.json` trước khi so khớp, để «Cơ khí Chính xác :brand» vẫn bị chặn đăng tới khi khách đổi.

Ảnh trong khối ghi `{"media": "<slot>"}`. Khi áp mẫu: chép ảnh vào thư viện ảnh của website **một lần** (trùng tệp thì dùng lại), rồi thay `{"media": slot}` bằng ảnh thư viện theo cách repo đang làm với content-packs.

## Luật chặn khi đăng (bản mẫu đang chạy đúng như vậy)

Kiểm khi **đăng** (`PublishEntry`, kể cả `PublishScheduledEntry`), **không** kiểm khi lưu nháp (`ValidPageJson`) — nháp luôn lưu được.

1. **Nội dung mẫu chưa sửa — chặn.** Một ô văn bản trùng **nguyên văn cả ô** với một chuỗi trong `err` thì chặn; sửa một chữ là hết bị bắt. Chuỗi trong `warn` chỉ nhắc («giữ nếu đúng với doanh nghiệp»).
   Số liệu và giá so theo cặp: `stat|<nhãn>|<giá trị>` (khối số liệu: `label` + `value`), `price|<tên gói>|<giá>` (khối bảng giá) — còn nguyên cặp thì chặn.
2. **Ô giữ chỗ — chặn.** Chuỗi dạng `[…]` (2–60 ký tự, không xuống dòng) nằm trong `placeholders` (vd. `[Mã số doanh nghiệp]`) thì chặn.
3. **Chữ Việt ở bản ngôn ngữ khác — chặn** (mẫu chỉ có bản Tiếng Việt). Ở bản không phải `vi`:
   - đoạn văn trùng nguyên văn chữ của mẫu/khối dựng sẵn, dài ≥ 8 ký tự → chặn;
   - khối có ≥ 5 từ mà ≥ 25% là từ tiếng Việt → chặn; dưới 5 từ mà ≥ 50% → chỉ nhắc (tránh bắt nhầm tên riêng).
   «Từ tiếng Việt» = có chữ riêng `ă đ ơ ư` (cả hoa) hoặc ký tự U+1EA0–U+1EF9, hoặc thuộc nhóm từ chức năng: `và các cho của những với được là có không khách hàng năm theo trong một người phẩm công ty chúng tôi bạn nhà máy giá gói tư vấn`.
   Bỏ qua các trường kỹ thuật (khoá kết thúc bằng url, href, link, image, img, icon, id, key, kind, variant, bg, scheme, align, anchor, style, layout, source, columns, width, motion, corner, shadow, overlay).
4. **Liên kết tới trang chưa có — chỉ nhắc.** Giá trị trường `*url` bắt đầu bằng `/` mà không khớp trang, bài, chuyên mục của website (hoặc đường dẫn con của chúng).

Đăng hẹn giờ: kiểm lúc đặt lịch và lúc chạy; lúc chạy bị chặn thì giữ nháp, không đăng, báo người đặt lịch.

## Nguồn chuẩn và cách sửa
- Từ khi vào repo, **các tệp trong thư mục này là nguồn chuẩn** của kho mẫu. Sửa trực tiếp JSON và ảnh ở đây, qua PR như mọi thay đổi khác.
- Script đã xuất lần đầu từ canvas không lưu trong repo (chạy một lần, đường dẫn riêng của phiên làm việc). Khi bảng 27 trên canvas thêm hoặc đổi mẫu, chép phần đổi vào các tệp này theo đúng định dạng bên trên: `:brand` thay cho tên thương hiệu, ảnh là `{"media": "<slot>"}` có dòng trong `media.json`.
- Bộ kiểm giữ các quy tắc khi sửa: `tests/Feature/Admin/PageTemplateLibraryTest.php` (từ PR #1157) — mọi mẫu và khối qua `ValidPageJson`, không viết thẳng tên thương hiệu, mỗi slot có tệp, không có `pack.json`.

## Quy tắc nội dung đã áp (để giữ khi sửa gói)

- Không nhắc tên, số liệu, logo, ảnh, tệp của khách hàng thật. Thương hiệu mẫu là `:brand` theo ngành (vd. «Cơ khí Chính xác :brand»); mọi chuỗi chứa `:brand` nằm trong `err`. Pháp nhân, mã số doanh nghiệp, địa chỉ, email, số chứng nhận là ô giữ chỗ — **không** dùng pháp nhân thật của đơn vị vận hành nền tảng.
- Ảnh nền hero (chữ trái): vật trang trí nằm trong 22% bên phải. Ảnh nền băng chuyển ảnh (chữ giữa): cột giữa 13–87% ngang × 20–80% dọc để trơn (các ảnh `sl-*`, `food-hero*`, `city-hero*`, `sea-hero`, `farm`).
- Mẫu y tế, nha khoa, spa, chăm sóc người cao tuổi, điện mặt trời có `note` pháp lý.
