#!/usr/bin/env bash
# Serves an install package through Apache with mod_php and the shipped
# .htaccess files (ADR-031), in three layouts:
#   8081  document root = public/ (the documented layout): the installer's
#         web-root check passes, the site works, PHP in media does not run;
#   8082  document root = the whole project, .htaccess honoured: every
#         private path is refused and the installer warns;
#   8083  document root = the whole project, .htaccess ignored: the
#         installer's HTTP probe finds storage/ served and refuses to install.
# Needs root, apache2 and libapache2-mod-php. Development and CI only.
#
#   sudo -E tools/ci/apache-check.sh UNPACKED_INSTALL_PACKAGE
set -euo pipefail

package=$(cd "$1" && pwd)
base=/srv/cms-apache-check
failures=0

check() { # description, expected, actual
    if [ "$2" = "$3" ]; then printf '  ok    %s (%s)\n' "$1" "$3"; else printf '  FAIL  %s: expected %s, got %s\n' "$1" "$2" "$3"; failures=$((failures + 1)); fi
}
status() { curl -s -o /dev/null -w '%{http_code}' "$1"; }
contains() { local body; body=$(curl -s "$1"); if [[ "$body" == *"$2"* ]]; then echo yes; else echo no; fi; }
served() { if [ "$(status "$1")" = 200 ]; then echo yes; else echo no; fi; }

rm -rf "$base"
for layout in good exposed ignored; do
    mkdir -p "$base/$layout"
    cp -a "$package/." "$base/$layout/"
done
chown -R www-data:www-data "$base"

cat > /etc/apache2/sites-available/cms-check.conf <<CONF
Listen 8081
Listen 8082
Listen 8083
<VirtualHost *:8081>
    DocumentRoot $base/good/public
    <Directory $base/good>
        AllowOverride All
    </Directory>
</VirtualHost>
<VirtualHost *:8082>
    DocumentRoot $base/exposed
    <Directory $base/exposed>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
<VirtualHost *:8083>
    DocumentRoot $base/ignored
    <Directory $base/ignored>
        AllowOverride None
        Require all granted
    </Directory>
</VirtualHost>
CONF
a2dismod -q mpm_event >/dev/null 2>&1 || true
a2enmod -q mpm_prefork php8.3 rewrite headers >/dev/null
a2ensite -q cms-check >/dev/null
apache2ctl configtest
apache2ctl restart 2>/dev/null || apache2ctl start
for _ in $(seq 1 30); do curl -s -o /dev/null http://127.0.0.1:8081/ && break; sleep 0.5; done

echo "Layout A: document root is public/"
check "visitors are sent to the installer" 302 "$(status http://127.0.0.1:8081/)"
check "the installer's web-root check passes" yes "$(contains http://127.0.0.1:8081/install 'Application files are outside the public web root.')"
check "the install token file is not served" no "$(served http://127.0.0.1:8081/storage/install-token.txt)"
check "dotfiles are refused" 403 "$(status http://127.0.0.1:8081/.htaccess)"

echo "Layout B: the whole project is the document root, .htaccess honoured"
for path in .htaccess composer.json composer.lock CHANGELOG.md bin/cms config/app.example.php config/defaults/app.php \
    src/Foundation/Version.php vendor/autoload.php database/.htaccess resources/lang/en/messages.php storage/.htaccess \
    storage/install-token.txt extensions/.htaccess bootstrap/paths.php; do
    check "/$path is refused" 403 "$(status "http://127.0.0.1:8082/$path")"
done
check "the installer warns that only .htaccess protects the files" yes "$(contains http://127.0.0.1:8082/public/install 'currently blocked by .htaccess')"

echo "Layout C: the whole project is the document root, .htaccess ignored"
check "the installer's probe finds storage/ served" yes "$(contains http://127.0.0.1:8083/public/index.php/install 'DANGER: private files')"
check "and offers no form" no "$(contains http://127.0.0.1:8083/public/index.php/install 'name="install_token"')"

echo "Installing layout A"
cat > "$base/site.json" <<JSON
{
  "database": {"host": "${CMS_TEST_DB_HOST:-127.0.0.1}", "port": ${CMS_TEST_DB_PORT:-3306}, "name": "${CMS_TEST_DB_DATABASE:-cms_test}", "user": "${CMS_TEST_DB_USERNAME:-root}", "password_env": "CMS_TEST_DB_PASSWORD", "prefix": "ap$(date +%s)_"},
  "site": {"name": "Apache check", "base_url": "http://127.0.0.1:8081", "default_language": "en", "languages": ["en", "ar"], "timezone": "UTC", "environment": "production"},
  "admin": {"email": "admin@example.test", "name": "Administrator", "password_env": "APACHE_CHECK_ADMIN_PASSWORD"}
}
JSON
APACHE_CHECK_ADMIN_PASSWORD="apache check lantern 2026" CMS_TEST_DB_PASSWORD="${CMS_TEST_DB_PASSWORD:-}" \
    runuser -u www-data -- php "$base/good/bin/cms" install --config="$base/site.json" --no-interaction > /dev/null
check "the front page answers" 200 "$(status http://127.0.0.1:8081/)"
check "the login page answers" 200 "$(status http://127.0.0.1:8081/login)"
check "the installer is closed" 404 "$(status http://127.0.0.1:8081/install)"
check "a missing page is the CMS's 404" 404 "$(status http://127.0.0.1:8081/no-such-page)"
check "the core assets are served" 200 "$(status http://127.0.0.1:8081/assets/core/admin/admin.css)"

echo "Uploaded files never execute"
for name in probe.php probe.phtml probe.php7 probe.phar; do
    printf '<?php echo "EXEC" . "UTED";\n' > "$base/good/public/media/$name"
    check "/media/$name does not run" no "$(contains "http://127.0.0.1:8081/media/$name" EXECUTED)"
done
printf 'plain text\n' > "$base/good/public/media/probe.txt"
check "/media/probe.txt is served" 200 "$(status http://127.0.0.1:8081/media/probe.txt)"
check "with nosniff" yes "$(headers=$(curl -sI http://127.0.0.1:8081/media/probe.txt); [[ "${headers,,}" == *"x-content-type-options: nosniff"* ]] && echo yes || echo no)"

if [ "$failures" -gt 0 ]; then
    echo "$failures check(s) failed"
    tail -n 30 /var/log/apache2/error.log || true
    exit 1
fi
echo "All Apache checks passed"
