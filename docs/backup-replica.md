# Sao lưu một chiều từ hoanglongtnt.com về app.com

Mọi thao tác bán hàng, giao hàng và kế toán được ghi nhận trên `hoanglongtnt.com`. Máy local chủ động kiểm tra và tải bản sao mã hóa qua HTTPS. Dữ liệu được lưu thành tệp để phục hồi; tác vụ tải không nhập dữ liệu vào cơ sở dữ liệu của `app.com`.

## Thành phần và mục đích

| Thành phần | Mục đích |
| --- | --- |
| Máy chủ chính, chế độ `publish` | Tạo snapshot MySQL/MariaDB nhất quán bằng `mysqldump --single-transaction`. Lịch mặc định chạy mỗi phút và chỉ đóng gói bản cơ sở dữ liệu mới nếu mã SHA-256 của nội dung SQL thay đổi. |
| Gói `full` | Chụp cơ sở dữ liệu kèm tài liệu vào 02:30 theo múi giờ ứng dụng. Gói gồm các thư mục của sao lưu hiện có và các thư mục nghiệp vụ trong `backup_replica.private_directories`, gồm dữ liệu Sheet, chứng từ công nợ và tài liệu tài sản. Các thư mục lưu bản sao .env và khóa SSH nằm ngoài danh sách này. Kiểm tra lại danh sách nếu tệp nghiệp vụ nằm trên disk khác. |
| API `GET /api/backup-replica/{kind}/latest` | Trả mã phiên bản, thời điểm chụp, thời điểm kiểm tra, kích thước và SHA-256 của gói mới nhất. `kind` là `database` hoặc `full`. |
| API `GET /api/backup-replica/{kind}/{id}` | Tải đúng gói đã công bố theo mã phiên bản. Cả hai API yêu cầu Bearer token riêng và có giới hạn tần suất. |
| Máy local, chế độ `pull` | Kiểm tra bản dữ liệu mỗi 30 giây và bản kèm tệp mỗi 5 phút. Tải vào tệp tạm và kiểm tra kích thước, SHA-256 trước khi chuyển vào kho sao lưu. Khi bật chế độ này, Laravel Scheduler ở local chỉ lên lịch nhận bản sao. |
| Khóa mã hóa | Gói dùng cùng định dạng `.hlbackup` của sao lưu hệ thống. Khóa giải mã được giữ riêng, cả ở ngoài hai máy nếu cần phục hồi khi mất máy. Bearer token chỉ dùng để truy cập API. |

## Cơ chế cập nhật

1. Máy chủ xuất SQL sau khi các giao dịch nghiệp vụ đã được ghi nhận. Snapshot chứa các bảng của cơ sở dữ liệu ứng dụng, gồm đơn hàng, giao hàng, đối soát và công nợ.
2. Sau khi đóng gói, mã hóa và kiểm tra giải mã thành công, máy chủ mới công bố mã phiên bản. Lần kiểm tra kế tiếp trả cùng mã nếu SQL của bản dữ liệu giống lần trước.
3. Local tải gói mới nhất, kiểm tra tệp rồi lưu theo mã phiên bản. Nếu tải dở, mất kết nối hoặc sai mã kiểm tra, bản đã lưu trước đó vẫn còn. Lần chạy sau kiểm tra và tải lại bản mới nhất. Máy nguồn giữ ba gói mỗi loại để một lượt tải có thể tiếp tục khi có thêm bản mới.
4. Dữ liệu cập nhật gần thời gian thực theo chu kỳ chụp và tải. Độ trễ gồm thời gian đợi lượt chụp, thời gian xuất SQL và thời gian truyền. Mỗi gói là một snapshot đầy đủ, nên nếu local ngắt mạng nhiều giờ, nó có thể lấy bản mới nhất nhưng có thể bỏ qua các phiên bản trung gian đã hết hạn lưu ở nguồn.
5. Điều chỉnh số lượng bản giữ lại theo dung lượng. Mặc định local giữ 120 bản dữ liệu và 14 bản đầy đủ. Mỗi bản dữ liệu mới vẫn truyền cả gói SQL đã nén và mã hóa. Theo dõi thời gian dump và dung lượng khi bật trên dữ liệu thật. Gói kèm tệp được chụp riêng nên thời điểm của ảnh và chứng từ có thể lệch bản SQL gần nhất.

## Triển khai trên hoanglongtnt.com

1. Triển khai cùng phiên bản mã nguồn. Máy chủ cần binary `mysqldump` tương thích, PHP ZIP và Sodium, cùng quyền đọc cơ sở dữ liệu như module [sao lưu hệ thống](system-backup.md). Dùng khóa sao lưu hiện có hoặc chạy `php artisan system-backup:key` nếu chưa có khóa. Giữ khóa ngoài thư mục public.
2. Tạo một token ngẫu nhiên bằng `openssl rand -hex 32`, lưu cùng một giá trị trong .env của hai máy và giữ riêng. Trên máy chính cấu hình:

   ```dotenv
   BACKUP_REPLICA_PUBLISH=true
   BACKUP_REPLICA_PULL=false
   BACKUP_REPLICA_TOKEN=<token-ngau-nhien>
   ```

3. Làm mới cache cấu hình và route theo quy trình triển khai, rồi tạo hai gói đầu:

   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan backup-replica:run publish database
   php artisan backup-replica:run publish full
   ```

4. Dùng user ứng dụng cho Cron và PHP web để cùng đọc được kho tệp private. Nếu Laravel Scheduler đã chạy mỗi phút thì tiếp tục dùng lịch đó. Ví dụ với đường dẫn đang triển khai:

   ```cron
   * * * * * cd /home/hoanglongtnt/web && php artisan schedule:run >> storage/logs/scheduler.log 2>&1
   ```

   Nếu có reverse proxy, giữ header `Authorization` đến Laravel. Dùng HTTPS công khai hợp lệ cho API, không mở cổng MySQL cho local. Biến `BACKUP_REPLICA_PATH` cho phép chọn ổ đĩa riêng, ngoài web root và ngoài các thư mục được sao lưu.

## Triển khai trên app.com

1. Triển khai mã và cấu hình:

   ```dotenv
   BACKUP_REPLICA_PUBLISH=false
   BACKUP_REPLICA_PULL=true
   BACKUP_REPLICA_SOURCE_URL=https://hoanglongtnt.com
   BACKUP_REPLICA_TOKEN=<cung-token-voi-may-chinh>
   BACKUP_REPLICA_DATABASE_KEEP=120
   BACKUP_REPLICA_FULL_KEEP=14
CACHE_STORE=file
   ```

2. Kiểm tra lượt chạy đầu:

   ```bash
   php artisan config:cache
   php artisan backup-replica:run pull database
   php artisan backup-replica:run pull full
   ```

3. Cho máy local chạy Scheduler mỗi phút. Chỉ cài một lịch cho ứng dụng trên máy này:

   ```cron
   * * * * * cd /var/www/app.com && php artisan schedule:run >> storage/logs/scheduler.log 2>&1
   ```

4. Mở `storage/app/backup-replica/pull/database/latest.json` và `pull/full/latest.json` để kiểm tra phiên bản. `captured_at` là thời điểm của bản đã chụp, `checked_at` là lần máy nguồn hoàn tất kiểm tra gần nhất. Nếu máy local bị tắt, phiên bản mới sẽ được tải sau khi Scheduler hoạt động trở lại. Lỗi tải ghi trong log Laravel. Điều chỉnh `BACKUP_REPLICA_TIMEOUT` nếu gói đầy đủ cần hơn 600 giây.

## Quản lý trong Admin

Mở **Admin → Đồng bộ sao lưu** tại `/admin/backups/replica` trên mỗi máy. Trang đọc vai trò từ cấu hình triển khai. Chỉ bật một trong hai biến `BACKUP_REPLICA_PUBLISH` và `BACKUP_REPLICA_PULL` trên mỗi máy. Sau khi chọn vai trò lần đầu và làm mới cấu hình, dùng nút trên Admin để tạm dừng hoặc bật lại mà không cần sửa .env. Trạng thái được lưu trong thư mục sao lưu riêng của máy. PHP web và Scheduler phải dùng cùng thư mục và cùng user hệ điều hành.

- **Tạm dừng trên máy local** dừng các lượt tải mới. Máy nguồn vẫn tạo bản.
- **Tạm dừng trên máy nguồn** dừng các lượt tạo bản mới và đóng API tải. Máy local có thể tiếp tục báo lỗi kiểm tra cho đến khi máy nguồn bật lại hoặc local cũng tạm dừng. Một lượt đang thực hiện có thể hoàn thành sau khi bấm tạm dừng.
- **Tạo bản sao ngay** hoặc **Kiểm tra và tải ngay** gửi yêu cầu cho Scheduler. Làm mới trang để xem kết quả. Khi Scheduler chưa chạy, yêu cầu vẫn hiện ở trạng thái chờ.
- Hai tab hiển thị lượt chạy gần nhất, mã bản chụp, danh sách tệp đang lưu và tối đa 100 sự kiện cho mỗi loại. Các lượt kiểm tra không phát sinh bản mới cập nhật trạng thái gần nhất. Chi tiết lỗi nằm trong log Laravel. Các tệp có từ trước khi thêm trang Admin xuất hiện trong danh sách bản sao nếu còn trên đĩa.

## Kiểm tra và phục hồi

Đối chiếu SHA-256 của tệp `.hlbackup` với `latest.json`. Kiểm thử phục hồi bằng khóa gốc và `BackupArchive::decrypt`, rồi dùng `BackupArchive::verify` đối chiếu `manifest.json` bên trong ZIP. Nhập `database.sql` vào cơ sở dữ liệu kiểm thử trống và kiểm tra một đơn qua các bước giao hàng, duyệt kế toán và đối soát. Với tệp nghiệp vụ, dùng bản `full` và phục hồi theo đường dẫn trong manifest. Giữ `APP_KEY` gốc riêng để giải mã các trường của ứng dụng nếu có. Xem thêm quy trình [phục hồi bản sao hiện có](system-backup.md#phục-hồi).

## Tra cứu đơn hàng trên máy lập trình

Chế độ tùy chọn này dùng riêng cho APP_ENV=local, BACKUP_REPLICA_PULL=true, BACKUP_REPLICA_PUBLISH=false và BACKUP_REPLICA_LOCAL_VIEW=true. Laravel vẫn kết nối database lập trình. Khi không bật LOCAL_VIEW, quy trình tải tệp thông thường giữ nguyên.

Trong Admin → Đồng bộ sao lưu, dùng **Chỉ kiểm tra API** để kiểm tra máy nguồn. Nếu trả 404, kiểm tra mã triển khai, vai trò publish, trạng thái tạm dừng và chạy `php artisan backup-replica:run publish database` trên máy nguồn. Token lấy từ .env nếu chưa lưu trên giao diện. Nhập khóa sao lưu base64 của máy nguồn qua kết nối tin cậy rồi chọn **Kiểm tra và lưu**. Thông tin được mã hóa bằng APP_KEY local trong connection.enc. Khi thay APP_KEY cần cấu hình lại. Khóa được kiểm tra khi giải mã gói mới. Chọn **Xem dữ liệu đồng bộ** sau lần nhập thành công để tìm đơn theo mã hoặc người nhận. Các trang nghiệp vụ khác vẫn dùng dữ liệu lập trình.

Trên máy hiện tại, MySQL ở 127.0.0.1:3306 có hai schema chuyên dụng app_replica_a và app_replica_b. Mỗi lần nhập sẽ xóa và tạo lại schema không hoạt động. Không dùng hai schema này cho dữ liệu khác. Tài khoản apprep_a và apprep_b chỉ có quyền trên schema tương ứng. apprep_read chỉ có SELECT trên hai schema. Mật khẩu riêng cho từng tài khoản nằm trong mysql.json ở thư mục BACKUP_REPLICA_PATH, dưới dạng đối tượng JSON với tên tài khoản làm khóa. Không đưa tệp này vào Git. Máy khác cần cấp riêng các tài khoản và quyền trước khi bật. MySQL client cần hỗ trợ --binary-mode. Chỉ dùng nguồn sao lưu tin cậy.

Scheduler kiểm tra SHA-256, giải mã, xác minh manifest, nhập database.sql rồi truy vấn thử bảng orders trước khi đổi current.json. Khi có lỗi, bản đang xem vẫn giữ nguyên. Lần sau sẽ thử nhập lại gói mới nhất. Tệp full chỉ được lưu trữ. Cần đủ dung lượng cho hai database, kho lưu trữ và tệp tạm. Dữ liệu MySQL đã nhập ở dạng rõ. Hạn chế quyền truy cập máy local. Chế độ này không tự chuyển giao hoạt động bán hàng.

Máy hiện tại dùng cron của huy và PHP-FPM www-data. Các thư mục backup-replica, control/pull và pull/{database,full} được chuẩn bị với nhóm www-data và quyền 2770. Cron chỉ gọi Scheduler khi connection.enc đã tồn tại. Khi chế độ pull được bật, lịch Laravel chỉ chạy các tác vụ nhận bản sao.
