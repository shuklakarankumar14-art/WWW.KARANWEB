FROM php:8.2-apache

# Python 3: Telegram bots चलाने के लिए
RUN apt-get update \
 && apt-get install -y --no-install-recommends python3 python3-pip ca-certificates \
 && rm -rf /var/lib/apt/lists/*

# PHP सीमाएँ, और Errors सीधे Railway Logs में
RUN printf "upload_max_filesize=50M\npost_max_size=55M\nmemory_limit=256M\nmax_execution_time=120\nexpose_php=Off\ndisplay_errors=Off\nlog_errors=On\nerror_log=/dev/stderr\nsession.use_only_cookies=1\nsession.cookie_httponly=1\n" \
    > /usr/local/etc/php/conf.d/app.ini \
 && a2enmod rewrite headers \
 && printf "<Directory /var/www/html>\n    Options -Indexes\n    AllowOverride All\n    Require all granted\n</Directory>\n" > /etc/apache2/conf-available/bothost.conf \
 && a2enconf bothost

ENV DATA_DIR=/data \
    DB_FILE=/data/database.db \
    KEYGATE_DB=/data/keygate.db \
    BOTDECK_DIR=/data/botdeck \
    BOTRUN_DIR=/data/botrun \
    WEBSITES_DIR=/data/websites

COPY web/ /var/www/html/
COPY supervisor.py /opt/botdeck/supervisor.py
COPY start.sh /start.sh
RUN sed -i 's/\r$//' /start.sh && chmod +x /start.sh \
 && chown -R www-data:www-data /var/www/html

EXPOSE 80
CMD ["/start.sh"]
