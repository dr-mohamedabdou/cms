#!/usr/bin/env bash
# Sends mail from an installed site through a real SMTP server (Mailpit) and
# reads it back (ADR-031): an Arabic and an English invitation, checking the
# recipient, the encoded subject, the sender and the link. Development and
# CI only.
#
#   tools/ci/smtp-check.sh INSTALLED_SITE [SMTP_HOST:PORT] [MAILPIT_API_URL]
#
# Runs bin/cms as the owner of the site's files (sudo when needed).
set -euo pipefail

site=$(cd "$1" && pwd)
smtp=${2:-127.0.0.1:1025}
api=${3:-http://127.0.0.1:8025}
owner=$(stat -c '%U' "$site/config")
cms() {
    if [ "$(id -un)" = "$owner" ]; then php "$site/bin/cms" "$@"; else sudo -u "$owner" php "$site/bin/cms" "$@"; fi
}

cat > "$site/config/mail.php.new" <<PHP
<?php

return [
    'dsn' => 'smtp://$smtp',
    'from_address' => 'portal@example.test',
    'from_name' => 'بوابة الاختبار',
];
PHP
mv "$site/config/mail.php.new" "$site/config/mail.php"
chown "$owner" "$site/config/mail.php" 2>/dev/null || true

curl -sf -X DELETE "$api/api/v1/messages" > /dev/null
cms user:invite arabic.invitee@example.test --name="مستخدم تجريبي" --role=editor --locale=ar > /dev/null
cms user:invite english.invitee@example.test --name="Test User" --role=editor --locale=en > /dev/null

php -r '
    $api = $argv[1];
    $get = static function (string $url): array {
        $json = file_get_contents($url);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data)) { fwrite(STDERR, "Cannot read $url\n"); exit(1); }
        return $data;
    };
    $failures = 0;
    $check = static function (string $what, bool $ok) use (&$failures): void {
        printf("  %s  %s\n", $ok ? "ok  " : "FAIL", $what);
        $failures += $ok ? 0 : 1;
    };
    for ($i = 0; $i < 20; $i++) {
        $list = $get($api . "/api/v1/messages");
        if (count($list["messages"] ?? []) >= 2) { break; }
        usleep(250000);
    }
    $byRecipient = [];
    foreach ($list["messages"] ?? [] as $summary) {
        $byRecipient[$summary["To"][0]["Address"] ?? ""] = $get($api . "/api/v1/message/" . $summary["ID"]);
    }
    $check("two messages were delivered", count($byRecipient) === 2);
    foreach (["arabic.invitee@example.test" => "/\p{Arabic}/u", "english.invitee@example.test" => "/^[\x20-\x7E]+$/D"] as $to => $script) {
        $message = $byRecipient[$to] ?? null;
        $check("$to received an invitation", is_array($message));
        if (!is_array($message)) { continue; }
        $check("$to: the subject is decoded in the right script", preg_match($script, (string) $message["Subject"]) === 1);
        $check("$to: the sender is portal@example.test", ($message["From"]["Address"] ?? "") === "portal@example.test");
        $check("$to: the sender name survives encoding", ($message["From"]["Name"] ?? "") === "بوابة الاختبار");
        $text = (string) ($message["Text"] ?? "") . (string) ($message["HTML"] ?? "");
        $check("$to: the body links to the invitation on the site", preg_match("#https?://[^\s\"<]+/invite/[A-Za-z0-9_-]{20,}#", $text) === 1);
    }
    exit($failures === 0 ? 0 : 1);
' "$api"
echo "SMTP delivery checks passed"
