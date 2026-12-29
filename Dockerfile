FROM php:8.2-apache

# Cài đặt extension PHP cần thiết (PDO MySQL, MySQLi) và bật module Apache (rewrite, headers)
RUN docker-php-ext-install pdo_mysql mysqli \
    && a2enmod rewrite headers

# Cấu hình Apache cho phép .htaccess (bảo vệ Data/, Src/Backend/config/, img/uploads/)
RUN printf '<Directory /var/www/html>\n\
    Options -Indexes +FollowSymLinks\n\
    AllowOverride All\n\
    Require all granted\n\
</Directory>\n' > /etc/apache2/conf-available/secondhome.conf \
    && a2enconf secondhome

# Cấu hình PHP phù hợp tải ảnh/video khu trọ và múi giờ Việt Nam
RUN printf 'date.timezone = Asia/Ho_Chi_Minh\n\
upload_max_filesize = 50M\n\
post_max_size = 55M\n\
memory_limit = 256M\n\
session.cookie_httponly = 1\n\
session.cookie_samesite = Lax\n' > /usr/local/etc/php/conf.d/secondhome.ini

WORKDIR /var/www/html

# Chép mã nguồn dự án vào thư mục web root
COPY . /var/www/html/

# Đảm bảo đầy đủ thư mục ghi dữ liệu & phân quyền chuẩn cho Apache (www-data)
RUN mkdir -p /var/www/html/Data/backups \
        /var/www/html/img/uploads/motels \
        /var/www/html/img/uploads/rooms \
        /var/www/html/img/uploads/cccd \
        /var/www/html/img/uploads/signatures \
        /var/www/html/img/uploads/tickets \
        /var/www/html/img/uploads/payouts \
    && chown -R www-data:www-data /var/www/html/Data /var/www/html/img/uploads \
    && chmod -R 775 /var/www/html/Data /var/www/html/img/uploads \
    && sed -i 's/\r$//' /var/www/html/docker-entrypoint.sh \
    && chmod +x /var/www/html/docker-entrypoint.sh

EXPOSE 8080

ENTRYPOINT ["/var/www/html/docker-entrypoint.sh"]
