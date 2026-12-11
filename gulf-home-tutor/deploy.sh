#!/usr/bin/env bash
# Gulf Home Tutor - deploy to an Ubuntu server running Nginx + PHP-FPM.
# Run on the server as root (this form lets the script ask for passwords):
#   bash <(curl -fsSL https://raw.githubusercontent.com/farhatalishah19-source/farhatalishah19.github.io/ccr-13ecad1b-kp0ooj/gulf-home-tutor/deploy.sh)
#
# What it does:
#   1. Backs up /var/www/gulfhometutor.com once (to gulfhometutor.com.bak-original)
#   2. Downloads the site files from GitHub
#   3. Creates private folders outside the website for teacher data and documents
#   4. Makes sure PHP-FPM exists and allows 5 MB document uploads
#   5. Sets up Nginx: only send.php, api.php and admin.php run as PHP; /_lib/ and all other .php are blocked
#   6. Asks for an admin password (first run only) and, optionally, the email settings
#      and the Google Search Console / Bing Webmaster verification codes
#   7. Reloads and tests

D=/var/www/gulfhometutor.com
B=https://raw.githubusercontent.com/farhatalishah19-source/farhatalishah19.github.io/ccr-13ecad1b-kp0ooj/gulf-home-tutor
TARBALL=https://codeload.github.com/farhatalishah19-source/farhatalishah19.github.io/tar.gz/refs/heads/ccr-13ecad1b-kp0ooj
DATA=/var/lib/gulfhometutor
CONF_DIR=/etc/gulfhometutor

echo "== 1. Backup =="
mkdir -p "$D"
if [ -e "${D}.bak-original" ]; then echo "Backup already exists: ${D}.bak-original"; else cp -a "$D" "${D}.bak-original" && echo "Backup saved: ${D}.bak-original"; fi

echo "== 2. Download site =="
# Download the whole site folder (pages, blog, PHP) from GitHub in one go
TMPD=$(mktemp -d)
if ! curl -fsSL "$TARBALL" | tar -xz -C "$TMPD"; then echo "Download FAILED"; rm -rf "$TMPD"; exit 1; fi
SRC=$(find "$TMPD" -maxdepth 2 -type d -name gulf-home-tutor | head -1)
[ -f "$SRC/index.html" ] && [ -f "$SRC/api.php" ] || { echo "Download FAILED: site folder not found"; rm -rf "$TMPD"; exit 1; }
cp -a "$SRC"/. "$D"/
rm -rf "$TMPD"
# Old site files that the new site does not use (they are kept in the backup folder)
rm -f "$D/contact.php" "$D/settings.js" "$D/site.js" "$D/style.css"
chown -R www-data:www-data "$D"
ls -la "$D"

echo "== 3. Private data folders =="
mkdir -p "$DATA/teachers" "$DATA/students" "$DATA/uploads" "$DATA/ratelimit" "$DATA/bookings" "$DATA/reviews" "$DATA/invoices" "$DATA/resets" "$CONF_DIR"
chown -R www-data:www-data "$DATA"; chmod -R u+rwX,g-w,o-rwx "$DATA"
chown root:www-data "$CONF_DIR"; chmod 750 "$CONF_DIR"
echo "Teacher data: $DATA (not reachable from the web)"

echo "== 4. PHP =="
command -v php >/dev/null || DEBIAN_FRONTEND=noninteractive apt-get install -y php-cli
ls /run/php/php*-fpm.sock >/dev/null 2>&1 || DEBIAN_FRONTEND=noninteractive apt-get install -y php-fpm
SOCK=$(ls /run/php/php*-fpm.sock 2>/dev/null | head -1)
echo "PHP-FPM socket: ${SOCK:-NOT FOUND}"
PHPV=$(echo "$SOCK" | grep -o 'php[0-9.]*' | head -1 | sed 's/php//')
if [ -n "$PHPV" ] && [ -d "/etc/php/$PHPV/fpm/conf.d" ]; then
  printf 'upload_max_filesize = 6M\npost_max_size = 20M\nmax_file_uploads = 10\n' > "/etc/php/$PHPV/fpm/conf.d/99-gulfhometutor.ini"
  systemctl reload "php$PHPV-fpm" 2>/dev/null || systemctl restart "php$PHPV-fpm"
  echo "PHP $PHPV upload limit set to 6 MB per file"
fi

echo "== 5. Nginx =="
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
if [ -n "$SOCK" ] && ! grep -q "GHT-PHP" "$CONF"; then
  cp -a "$CONF" "${CONF}.bak-before-teachers"
  NGXPHP=$(mktemp)
  cat > "$NGXPHP" <<'PHP'
<?php
[$_, $f, $sock] = $argv;
$s = file_get_contents($f);
$blk = 'location ~ ^/(send|api|admin|invoice)\.php$ { include snippets/fastcgi-php.conf; fastcgi_pass unix:' . $sock . '; client_max_body_size 20m; } # GHT-PHP'
     . "\n    " . 'location ^~ /_lib/ { deny all; } # GHT-LIB'
     . "\n    " . 'location ~ \.php$ { deny all; } # GHT-DENY';
$n = 0;
$out = preg_replace_callback('~location = /send\.php \{[^}]*\}~', fn() => $blk, $s, -1, $n);
if ($n === 0) $out = str_replace('location / {', $blk . "\n    location / {", $s, $n);
if ($n === 0) { fwrite(STDERR, "Could not find where to add the PHP rules\n"); exit(1); }
file_put_contents($f, $out);
echo "Nginx: PHP enabled for send.php, api.php, admin.php; /_lib/ and other .php blocked ($n place(s))\n";
PHP
  php "$NGXPHP" "$CONF" "$SOCK"
  rm -f "$NGXPHP"
fi
# Older installs: also allow invoice.php
if grep -q "GHT-PHP" "$CONF" && ! grep -q "admin|invoice" "$CONF"; then
  cp -a "$CONF" "${CONF}.bak-before-invoice"
  php -r '$f=$argv[1];file_put_contents($f,str_replace("(send|api|admin)\\.php","(send|api|admin|invoice)\\.php",file_get_contents($f)));' "$CONF"
  grep -q "admin|invoice" "$CONF" && echo "Nginx: invoice.php enabled"
fi

echo "== 5b. Backups + class reminders =="
mkdir -p /var/backups/gulfhometutor && chmod 700 /var/backups/gulfhometutor
cat > /etc/cron.daily/gulfhometutor-backup <<'EOF'
#!/bin/sh
# Gulf Home Tutor: daily backup of teacher/student/booking data and settings, kept for 14 days
tar -czf /var/backups/gulfhometutor/ght-$(date +%Y%m%d).tar.gz /var/lib/gulfhometutor /etc/gulfhometutor 2>/dev/null
find /var/backups/gulfhometutor -name 'ght-*.tar.gz' -mtime +14 -delete
EOF
chmod 755 /etc/cron.daily/gulfhometutor-backup
/etc/cron.daily/gulfhometutor-backup && echo "Backup done: $(ls -1t /var/backups/gulfhometutor | head -1) (daily, kept 14 days, in /var/backups/gulfhometutor)"
printf '# Gulf Home Tutor: email class reminders 24 hours and 1 hour before each confirmed class\n*/15 * * * * www-data php %s/_lib/cron.php reminders >/dev/null 2>&1\n' "$D" > /etc/cron.d/gulfhometutor
chmod 644 /etc/cron.d/gulfhometutor
echo "Class reminders: every 15 minutes (needs the email settings)"

echo "== 6. Settings =="
if [ ! -s "$CONF_DIR/admin.php" ]; then
  if [ -t 0 ]; then
    echo "Create the admin login for https://gulfhometutor.com/admin.php"
    read -r -p "  Admin username [admin]: " AU; AU=${AU:-admin}
    while :; do
      read -r -s -p "  Admin password (at least 10 characters): " AP; echo
      [ ${#AP} -ge 10 ] && break; echo "  Too short, try again."
    done
    AU="$AU" AP="$AP" php -r 'file_put_contents("/etc/gulfhometutor/admin.php","<?php return ".var_export(["user"=>getenv("AU"),"hash"=>password_hash(getenv("AP"),PASSWORD_DEFAULT)],true).";\n");'
    unset AP
    chown root:www-data "$CONF_DIR/admin.php"; chmod 640 "$CONF_DIR/admin.php"
    echo "  Admin login saved."
  else
    echo "Admin login NOT set. Run this script again with: bash <(curl -fsSL $B/deploy.sh)"
  fi
else
  echo "Admin login already set."
fi
if [ ! -s "$CONF_DIR/mail.php" ] && [ -t 0 ]; then
  echo "Email notifications (optional, press Enter to skip)"
  read -r -p "  Sender Gmail address: " SU
  if [ -n "$SU" ]; then
    read -r -s -p "  Its Gmail App Password: " GP; echo
    read -r -p "  Send notifications to [zenbeg4@gmail.com]: " TO; TO=${TO:-zenbeg4@gmail.com}
    read -r -s -p "  Hidden copy (BCC) address, not shown (Enter for none): " BC; echo
    SU="$SU" GP="$GP" TO="$TO" BC="$BC" php -r '$c=["smtp_host"=>"ssl://smtp.gmail.com","smtp_port"=>465,"smtp_user"=>trim(getenv("SU")),"smtp_pass"=>str_replace(" ","",getenv("GP")),"to"=>trim(getenv("TO")),"bcc"=>trim(getenv("BC"))]; file_put_contents("/etc/gulfhometutor/mail.php","<?php return ".var_export($c,true).";\n");'
    unset GP BC
    chown root:www-data "$CONF_DIR/mail.php"; chmod 640 "$CONF_DIR/mail.php"
    echo "  Email settings saved."
  fi
fi

# Search engine verification (Google Search Console, Bing Webmaster Tools).
# Codes are kept in /etc/gulfhometutor/seo.conf and written into index.html on every deploy.
# To change them later: rm /etc/gulfhometutor/seo.conf and run this script again.
SEO="$CONF_DIR/seo.conf"
if [ ! -e "$SEO" ] && [ -t 0 ]; then
  echo "Search engine verification (optional, press Enter to skip)"
  echo "  Paste the code, or the whole <meta ...> tag, that Google / Bing gives you for the 'HTML tag' method."
  read -r -p "  Google Search Console code: " G
  read -r -p "  Bing Webmaster code: " BI
  pick() { local v="$1"; if echo "$v" | grep -q 'content='; then v=$(echo "$v" | sed -n 's/.*content="\([^"]*\)".*/\1/p'); fi; echo "$v" | tr -cd 'A-Za-z0-9_-' | cut -c1-120; }
  printf 'GOOGLE=%s\nBING=%s\n' "$(pick "$G")" "$(pick "$BI")" > "$SEO"
  chmod 640 "$SEO"
  echo "  Verification codes saved."
fi
if [ -e "$SEO" ]; then
  G=$(sed -n 's/^GOOGLE=//p' "$SEO" | tr -cd 'A-Za-z0-9_-'); BI=$(sed -n 's/^BING=//p' "$SEO" | tr -cd 'A-Za-z0-9_-')
  TAGS=""
  [ -n "$G" ] && TAGS="$TAGS<meta name=\"google-site-verification\" content=\"$G\">"
  [ -n "$BI" ] && TAGS="$TAGS<meta name=\"msvalidate.01\" content=\"$BI\">"
  if [ -n "$TAGS" ]; then sed -i "s|<!-- SEO-VERIFY -->|$TAGS|" "$D/index.html"; echo "Search engine verification tags added to index.html"; fi
fi

echo "== 7. Reload & test =="
if nginx -t; then
  systemctl reload nginx
  t() { curl -sk -o /dev/null -w '%{http_code}' --resolve gulfhometutor.com:443:127.0.0.1 "https://gulfhometutor.com$1"; }
  echo "site            $(t /)            (200 = ok)"
  echo "api.php         $(t '/api.php?action=public_teachers')     (200 = ok)"
  echo "admin.php       $(t /admin.php)            (200 = ok)"
  echo "send.php        $(t /send.php)            (405 = ok, POST only)"
  echo "_lib blocked    $(t /_lib/common.php)            (403 = ok)"
  echo "invoice.php     $(t '/invoice.php?id=x')            (404 = ok, needs a real invoice link)"
  echo "city page       $(t /o-level-igcse-tutors-dubai/)            (200 = ok)"
  echo "blog            $(t /blog/)            (200 = ok)"
  echo "privacy policy  $(t /privacy-policy/)            (200 = ok)"
  echo "robots.txt      $(t /robots.txt)            (200 = ok)"
  echo "sitemap.xml     $(t /sitemap.xml)            (200 = ok)"
  echo "llms.txt        $(t /llms.txt)            (200 = ok)"
else
  echo "Nginx config test FAILED - restoring the previous config, nothing was reloaded."
  [ -e "${CONF}.bak-before-teachers" ] && cp -a "${CONF}.bak-before-teachers" "$CONF"
fi
echo "== Done =="
