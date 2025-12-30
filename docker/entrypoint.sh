#!/bin/bash
set -e

mkdir -p /var/www/html/data /var/www/html/logs /run/nginx
chown -R www-data:www-data /var/www/html/data /var/www/html/logs
chmod -R 775 /var/www/html/data /var/www/html/logs

if [ ! -f "/var/www/html/config/config.php" ]; then
  echo "错误: 未找到 /var/www/html/config/config.php"
  echo "提示: 复制 config/config.example.php 为 config/config.php 并填写配置"
  exit 1
fi

php-fpm -D
exec nginx -g 'daemon off;'

