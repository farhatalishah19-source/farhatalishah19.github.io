#!/usr/bin/env bash
# Gulf Home Tutor - deploy to an Ubuntu server running Nginx.
# Run on the server as root:
#   curl -fsSL https://raw.githubusercontent.com/farhatalishah19-source/farhatalishah19.github.io/ccr-13ecad1b-kp0ooj/gulf-home-tutor/deploy.sh | bash
# What it does:
#   1. Backs up /var/www/gulfhometutor.com once (to gulfhometutor.com.bak-original)
#   2. Downloads index.html and send.php from GitHub into that folder
#   3. Makes sure PHP-FPM exists (send.php emails the forms)
#   4. Adds an Nginx site for gulfhometutor.com if there is none, and lets Nginx run send.php
#   5. Reloads Nginx and tests the site locally

D=/var/www/gulfhometutor.com
B=https://raw.githubusercontent.com/farhatalishah19-source/farhatalishah19.github.io/ccr-13ecad1b-kp0ooj/gulf-home-tutor

echo "== 1. Backup =="
mkdir -p "$D"
if [ -e "${D}.bak-original" ]; then echo "Backup already exists: ${D}.bak-original"; else cp -a "$D" "${D}.bak-original" && echo "Backup saved: ${D}.bak-original"; fi

echo "== 2. Download site =="
curl -fsSL -o "$D/index.html" "$B/index.html" && curl -fsSL -o "$D/send.php" "$B/send.php" || { echo "Download FAILED"; exit 1; }
chown www-data:www-data "$D/index.html" "$D/send.php"
ls -la "$D"

echo "== 3. PHP =="
command -v php >/dev/null || DEBIAN_FRONTEND=noninteractive apt-get install -y php-cli
ls /run/php/php*-fpm.sock >/dev/null 2>&1 || DEBIAN_FRONTEND=noninteractive apt-get install -y php-fpm
SOCK=$(ls /run/php/php*-fpm.sock 2>/dev/null | head -1)
echo "PHP-FPM socket: ${SOCK:-NOT FOUND}"

echo "== 4. Nginx =="
CONF=$(grep -RIl "server_name.*gulfhometutor.com" /etc/nginx/sites-enabled/ 2>/dev/null | head -1)
if [ -z "$CONF" ]; then
  CONF=/etc/nginx/sites-available/gulfhometutor.com
  cat > "$CONF" <<'EOF'
server {
    listen 80;
    listen [::]:80;
    server_name gulfhometutor.com www.gulfhometutor.com;
    root /var/www/gulfhometutor.com;
    index index.html;
    location / { try_files $uri $uri/ =404; }
}
EOF
  ln -sf "$CONF" /etc/nginx/sites-enabled/gulfhometutor.com
  echo "Created Nginx site: $CONF"
fi
CONF=$(readlink -f "$CONF")
echo "Nginx site file: $CONF"
if [ -n "$SOCK" ] && ! grep -q "send.php" "$CONF"; then
  cp -a "$CONF" "${CONF}.bak-before-php"
  sed -i "s|location / {|location = /send.php { include snippets/fastcgi-php.conf; fastcgi_pass unix:$SOCK; }\n    location / {|" "$CONF"
  echo "Added send.php (PHP) to Nginx site"
fi

echo "== 5. Reload & test =="
if nginx -t; then
  systemctl reload nginx
  echo "local test (site):     $(curl -s -o /dev/null -w '%{http_code}' -H 'Host: gulfhometutor.com' http://127.0.0.1/)"
  echo "local test (send.php): $(curl -s -o /dev/null -w '%{http_code}' -H 'Host: gulfhometutor.com' http://127.0.0.1/send.php)  (405 = working, POST only)"
else
  echo "Nginx config test FAILED - nothing was reloaded. Restoring the previous config."
  [ -e "${CONF}.bak-before-php" ] && cp -a "${CONF}.bak-before-php" "$CONF"
fi
echo "== Done =="
