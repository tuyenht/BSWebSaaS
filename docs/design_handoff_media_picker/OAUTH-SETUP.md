# Lấy ảnh từ Google Drive: cấu hình khoá Google

Ảnh được chọn ngay trên trang của Google. Mọi website dùng chung một ứng dụng Google của nền tảng và một địa
chỉ quay về, nên không phải khai từng tên miền của khách với Google. Không cần máy chủ trung gian, không cần
biến môi trường.

- **Google Drive**: cấu hình theo trang này.
- **Google Photos** và các nguồn khác: để sau. Không bật API và không xin quyền trước cho chúng.

## 1. Tạo ứng dụng ở Google

Dùng **chung dự án** Google Cloud với phần đăng nhập bằng Google, nhưng tạo một **Client ID riêng** cho việc lấy
ảnh: khoá đăng nhập và khoá lấy ảnh không thay cho nhau.

1. Vào `console.cloud.google.com`, mở dự án đang dùng cho đăng nhập bằng Google.
2. «APIs & Services → Library»: bật **Google Drive API** và **Google Picker API**.
3. «Google Auth Platform → Branding» (dùng chung với đăng nhập, chỉ kiểm lại): tên nền tảng, email hỗ trợ, trang giới thiệu, chính sách riêng tư, điều
   khoản. Trang giới thiệu và chính sách riêng tư phải cùng tên miền; trang giới thiệu không được chỉ là trang
   đăng nhập.
4. «Audience»: **External**. Khi dự án còn ở **Testing**, thêm email của người thử (tối đa 100).
5. «Data Access»: giữ các quyền của phần đăng nhập, thêm đúng một quyền `https://www.googleapis.com/auth/drive.file`. Quyền này chỉ mở những tệp
   người dùng tự chọn.
6. «Clients → Create client → **Web application**», một client mới, không sửa client đăng nhập:
   - Authorized redirect URIs: `https://<platform host>/oauth/callback`, đúng từng ký tự, không dấu `*`.
   - Authorized JavaScript origins: để trống.

> **Đã kiểm với Google thật** ngày 02/01/2027, Chrome trên máy tính: cửa sổ chọn ảnh mở bằng đường dẫn
> (`trigger_onepick`) đi cùng client loại Web application, một ảnh 1,6 MB vào được thư viện. Chưa kiểm trên trình
> duyệt khác và trên điện thoại.

## 2. Nhập khoá vào hệ thống

Chạy lệnh này trên máy chủ ứng dụng, trong một cửa sổ gõ được:

```
php artisan media:google-picture-keys
```

Lệnh hỏi Client ID, rồi hỏi Client secret (chữ không hiện khi gõ hoặc dán). Khoá được lưu dạng mã hoá trong cài
đặt nền tảng và Google Drive được bật luôn. Không gửi khoá qua chat, email hay issue, và không ghi vào kho mã.

| Lệnh | Việc |
|---|---|
| `php artisan media:google-picture-keys --show` | Xem đã có khoá chưa, đang bật hay tắt |
| `php artisan media:google-picture-keys --off` | Tắt Google Drive, giữ khoá |
| `php artisan media:google-picture-keys --on` | Bật lại với khoá đã có |

## 3. Mở cho mọi khách

1. Search Console: xác minh tên miền của nền tảng bằng tài khoản là chủ hoặc người sửa dự án.
2. Bấm **Publish app**, rồi **Verify Branding** để tên và logo của nền tảng hiện trên màn hình đồng ý của Google.
   Cả hai nút có hiệu lực cho cả phần đăng nhập, vì cùng một dự án.
3. Chính sách riêng tư nói rõ: lấy ảnh nào, để làm gì, lưu ở đâu, xoá thế nào.

Quyền `drive.file` thuộc nhóm không nhạy cảm, nên Google không bắt xét duyệt ứng dụng trước khi mở.
