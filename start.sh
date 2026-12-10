#!/bin/sh
# BotHost boot: Railway का $PORT, /data की permissions, Bot supervisor, फिर Apache।
P="${PORT:-80}"
sed -i "s/Listen 80$/Listen ${P}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${P}>/" /etc/apache2/sites-available/000-default.conf
echo "ServerName localhost" > /etc/apache2/conf-enabled/servername.conf

mkdir -p /data/websites /data/botdeck /data/botrun

# /data: web (www-data) लिख सके; दूसरे लोग अंदर की फाइलों की सूची न देख सकें (711)
chown www-data:www-data /data
chmod 711 /data
chown -R www-data:www-data /data/websites /data/botdeck
chmod 755 /data/websites
chmod 750 /data/botdeck
# Bots की जगह: root का मालिकाना, हर Bot का अपना folder (supervisor बदलता है)
chown root:root /data/botrun
chmod 711 /data/botrun

# Database फाइलें सिर्फ़ web user पढ़े
for f in /data/*.db /data/*.db-wal /data/*.db-shm; do
  if [ -f "$f" ]; then chown www-data:www-data "$f"; chmod 600 "$f"; fi
done

# Bot supervisor: crash हो तो अपने-आप दोबारा चले
( while true; do python3 /opt/botdeck/supervisor.py; echo "[BotHost] supervisor restart हो रहा है"; sleep 2; done ) &

echo "[Boot] BotHost (Websites + Telegram Bots + KeyGate) port ${P} पर शुरू"
exec apache2-foreground
