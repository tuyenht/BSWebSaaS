# Brief Claude Design — «Chép / dán trình bày» trong Trình dựng trang (bảng 27)

> **Trạng thái:** ⏸ chờ thiết kế.
> - Phía máy chủ đã làm ở PR #1194 (`copyLook` / `pasteLook`). Giao diện chưa dựng, vì bảng 27 chỉ có logic `copyStyle` / `pasteStyle` mà không vẽ nút nào gọi tới.
> - Owner hoặc Design dán nguyên khối prompt dưới đây vào Claude Design. Kết quả vẽ thẳng vào bảng 27 trên canvas của owner, rồi Claude Code port 1:1.

```text
Bối cảnh
BSWebSaaS là nền tảng tạo website cho nhiều doanh nghiệp (đa tenant, đa ngôn ngữ vi/en/ja/zh), trang quản trị kiểu
Velzon (AdminKit). Màn hình cần thêm nằm trong «Trình dựng trang» toàn màn hình — bảng 27 «Trình dựng trang» trên
canvas thiết kế của owner. Bố cục hiện có của bảng 27:
- ngăn trái có hai thẻ «Thêm Khối» và «Bố cục»;
- giữa là khung xem trước trang thật;
- ngăn phải là bảng thuộc tính của khối đang chọn, gồm phần «Nội dung» và phần «Trình bày».
Đầu ngăn phải hiện có, từ trái sang phải: biểu tượng, tên khối, nút «Bỏ chọn», và nút biểu tượng «Sao chép khối — dán
được ở trang khác».

Việc cần thiết kế
Cho người sửa trang chép cách trình bày của một khối và dán sang khối khác, để nhiều khối trông giống nhau mà không phải
chỉnh lại từng mục. «Trình bày» gồm đúng 12 mục (tên thật trong mã):
- scheme: bảng màu;
- bg: nền;
- bg_image: ảnh nền;
- overlay: lớp phủ;
- spacing_top: khoảng cách trên;
- spacing_bottom: khoảng cách dưới;
- width: độ rộng;
- align: căn lề;
- corner: bo góc;
- shadow: bóng đổ;
- hide_on: ẩn trên điện thoại / máy tính;
- motion: hiệu ứng.
Dán chỉ đổi 12 mục này, không bao giờ đổi nội dung (chữ, ảnh, nút) của khối.

Hành vi đã có ở máy chủ (thiết kế phải khớp):
1. «Chép trình bày» lưu 12 mục của khối đang chọn ở máy chủ, riêng cho người này trên website này, giữ 24 giờ
   (dán được ở trang khác của cùng website). Không lưu gì ở trình duyệt.
   Báo: «Đã chép trình bày — chọn khối khác rồi bấm Dán».
2. «Dán trình bày» lên khối đang chọn:
   - Mỗi mục khối đó không có thì bỏ qua (ví dụ khối không nhận ảnh nền).
   - Ảnh nền chỉ được dán khi ảnh còn trong thư viện của website.
   - Báo: «Đã dán trình bày».
   - Nếu chưa chép gì, báo: «Chưa có trình bày nào được chép. Chọn một khối rồi chép trình bày của nó trước.»
3. Khối dùng chung giữ trình bày riêng của nó: không chép, không dán được ở đó.
4. Dán thì hoàn tác được (Ctrl+Z / nút Hoàn tác đang có).

Cần vẽ
- Chỗ đặt «Chép trình bày» và «Dán trình bày». Gợi ý: ở đầu phần «Trình bày» của ngăn phải, cạnh tiêu đề phần đó,
  thay vì thêm vào đầu ngăn vốn đã chật ở khổ hẹp.
- Trạng thái của nút «Dán»:
  - khi chưa chép gì (ẩn hay mờ kèm lý do?);
  - khi đã chép: có cho biết đã chép từ khối nào không?
- Trạng thái trên khối dùng chung (không có hai nút, hoặc có lời giải thích).
- Thông báo (toast) và trạng thái bận khi đang gửi.
- Khổ 320–1023px, nơi ngăn phải là ngăn trượt; cỡ chữ quản trị Lớn / Cực lớn; giao diện tối.

Ràng buộc cho người dùng không rành công nghệ, người lớn tuổi
- Chữ tiếng Việt dễ hiểu, không thuật ngữ; nút có biểu tượng thì kèm chữ (hoặc tooltip + tên đọc được nếu chỉ là
  biểu tượng quen thuộc).
- Vùng bấm 44×44px trên màn cảm ứng.
- Tương phản ≥ 4.5:1 cho chữ, ≥ 3:1 cho viền và biểu tượng.
- Lỗi nói rõ cách sửa; không ngõ cụt; dùng được hoàn toàn bằng bàn phím, có viền focus rõ.

Ràng buộc kỹ thuật
- Livewire 4 + Blade + Tailwind 4, component `<x-bs-admin::*>`, icon Remix inline-SVG; không Bootstrap/Flux.
- Chỉ dùng token AdminKit đang có của bảng 27.
- Không lộ id số.

Đầu ra
Vẽ vào bảng 27 trên canvas (tệp `project/27-trinh-dung-trang.dc.html`), giữ nguyên mọi phần khác của bảng. Ghi
trong README của bảng: các trạng thái đã vẽ và chữ hiển thị bằng bốn ngôn ngữ (vi/en/ja/zh).
```
